<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { liveQuery } from 'dexie';
  import { currentUser } from '$lib/stores/auth.store';
  import { activeBranchId } from '$lib/stores/branch.store';
  import { db } from '$lib/offline/db';
  import { syncHealth, effectiveOffline } from '$lib/offline/sync-health';
  import { triggerDrain } from '$lib/offline/sync/engine';
  import { getMeta, setMeta } from '$lib/offline/db';
  import { clearSyncNotifDedup } from '$lib/offline/sync-notifications';
  import OutboxRowDetail from '$lib/components/offline/OutboxRowDetail.svelte';
  import ConflictResolver from '$lib/components/offline/ConflictResolver.svelte';
  import type { OutboxOp, AuditEntry } from '$lib/offline/db';
  import { feedbackReportService } from '$lib/services/feedback-report.service';

  // ── Icon paths ─────────────────────────────────────────────────────────────
  const I = {
    refresh: 'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15',
    eye:      'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8zM12 9a3 3 0 100 6 3 3 0 000-6z',
    warn:     'M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0zM12 9v4M12 17h.01',
    wifi_off: 'M1 1l22 22M16.72 11.06A10.94 10.94 0 0119 12.55M5 12.55a10.94 10.94 0 015.17-2.39M10.71 5.05A16 16 0 0122.56 9M1.42 9a15.91 15.91 0 014.7-2.88M8.53 16.11a6 6 0 016.95 0M12 20h.01',
    inbox:    'M22 12h-6l-2 3h-4l-2-3H2M5.45 5.11L2 12v6a2 2 0 002 2h16a2 2 0 002-2v-6l-3.45-6.89A2 2 0 0016.76 4H7.24a2 2 0 00-1.79 1.11z',
    log:      'M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zM14 2v6h6M16 13H8M16 17H8M10 9H8',
    conflict: 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
    close:    'M18 6L6 18M6 6l12 12',
    retry:    'M1 4v6h6M23 20v-6h-6M20.49 9A9 9 0 005.64 5.64L1 10M23 14l-4.64 4.36A9 9 0 013.51 15',
    discard:  'M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6',
  };

  // ── Roles ─────────────────────────────────────────────────────────────────
  $: user = $currentUser;
  $: canImportExport = user?.role === 'owner' || user?.role === 'manager';

  // ── Tab ───────────────────────────────────────────────────────────────────
  let tab: 'outbox' | 'log' | 'conflicts' = 'outbox';

  // ── Outbox filter ─────────────────────────────────────────────────────────
  type OutboxFilter = 'all' | 'pending' | 'inflight' | 'failed' | 'conflict';
  let outboxFilter: OutboxFilter = 'all';

  // ── Live Dexie queries ────────────────────────────────────────────────────
  const outboxRows = liveQuery(() =>
    db.outbox.orderBy('id').reverse().limit(200).toArray()
  );

  const auditRows = liveQuery(() =>
    db.audit.orderBy('at').reverse().limit(200).toArray()
  );

  $: conflictRows = ($outboxRows ?? []).filter(r => r.status === 'conflict');
  $: conflictCount = conflictRows.length;

  $: statusCounts = (() => {
    const rows = $outboxRows ?? [];
    return {
      all:      rows.length,
      pending:  rows.filter(r => r.status === 'pending').length,
      inflight: rows.filter(r => r.status === 'inflight').length,
      failed:   rows.filter(r => r.status === 'failed').length,
      conflict: rows.filter(r => r.status === 'conflict').length,
    };
  })();

  $: visibleOutbox = (() => {
    const rows = $outboxRows ?? [];
    return outboxFilter === 'all' ? rows : rows.filter(r => r.status === outboxFilter);
  })();

  // ── Row detail modal ──────────────────────────────────────────────────────
  let detailOp: OutboxOp | null = null;
  let conflictOp: OutboxOp | null = null;

  let offlineBannerDismissed = false;

  // ── Reported ops dedup ────────────────────────────────────────────────────
  let reportedIds: Set<string> = new Set();

  onMount(async () => {
    const stored = await getMeta<string[]>('reported_sync_ops', []);
    reportedIds = new Set(stored);
  });

  // ── Helpers ───────────────────────────────────────────────────────────────

  function entityLabel(entity: string): string {
    switch (entity) {
      case 'order':         return 'Order';
      case 'payment':       return 'Payment';
      case 'table_session': return 'Table session';
      case 'kds':           return 'Kitchen ticket';
      case 'inventory':     return 'Inventory item';
      default:              return entity;
    }
  }

  function methodVerb(method: string): string {
    switch (method) {
      case 'POST':   return 'Created';
      case 'PATCH':
      case 'PUT':    return 'Updated';
      case 'DELETE': return 'Deleted';
      default:       return 'Modified';
    }
  }

  function humanAction(op: OutboxOp): string {
    return `${methodVerb(op.method)} ${entityLabel(op.entity)}`;
  }

  function fmtTime(ms: number): string {
    const d = new Date(ms);
    const now = new Date();
    const diffH = (now.getTime() - d.getTime()) / 3600000;
    if (diffH < 1)   return `${Math.floor(diffH * 60)}m ago`;
    if (diffH < 24)  return `${Math.floor(diffH)}h ago`;
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
  }

  function fmtAuditTime(ms: number): string {
    return new Date(ms).toLocaleString(undefined, {
      month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit',
    });
  }

  function statusColor(status: string): string {
    switch (status) {
      case 'pending':  return '#6366f1';
      case 'inflight': return '#f59e0b';
      case 'failed':   return '#dc2626';
      case 'conflict': return '#d97706';
      default:         return '#6b7280';
    }
  }

  function statusLabel(status: string): string {
    switch (status) {
      case 'pending':  return 'Pending';
      case 'inflight': return 'Syncing';
      case 'failed':   return 'Failed';
      case 'conflict': return 'Conflict';
      default:         return status;
    }
  }

  function auditActionLabel(action: string): string {
    const map: Record<string, string> = {
      'order.created':               'Order created',
      'order.status.updated':        'Order status updated',
      'payment.recorded':            'Payment recorded',
      'payment.refunded':            'Payment refunded',
      'table_session.updated':       'Table session updated',
      'kds.bumped':                  'Kitchen ticket bumped',
      'inventory.adjusted':          'Inventory adjusted',
      'sync.conflict.server_won':    'Sync conflict — server version applied',
      'sync.conflict.client_won':    'Sync conflict — your version kept',
      'sync.push.failed':            'Sync push failed',
    };
    return map[action] ?? action.replace(/\./g, ' ');
  }

  // ── Outbox actions ────────────────────────────────────────────────────────

  async function retryOp(op: OutboxOp) {
    if (op.id === undefined) return;
    await db.outbox.update(op.id, {
      status: 'pending', attempts: 0, next_attempt_at: Date.now(), last_error: undefined,
    });
    triggerDrain('page:retry');
  }

  async function discardOp(op: OutboxOp) {
    if (op.id === undefined) return;
    if (!confirm('Discard this operation? The change will NOT sync to the server.')) return;
    await db.outbox.delete(op.id);
  }

  async function retryAllStuck() {
    const stuck = await db.outbox.where('status').anyOf(['failed', 'conflict']).toArray();
    if (stuck.length === 0) return;
    if (!confirm(`Retry all ${stuck.length} stuck operation${stuck.length !== 1 ? 's' : ''}?`)) return;
    const now = Date.now();
    await db.transaction('rw', db.outbox, async () => {
      for (const op of stuck) {
        if (op.id === undefined) continue;
        await db.outbox.update(op.id, {
          status: 'pending', attempts: 0, next_attempt_at: now, last_error: undefined,
        });
      }
    });
    clearSyncNotifDedup($activeBranchId ?? '');
    triggerDrain('page:retry-all');
  }

  async function handleReportOp(op: OutboxOp) {
    if (reportedIds.has(op.op_id)) return;
    const queueSnap = await db.outbox.toArray().then(rows => ({
      total: rows.length,
      by_status: {
        pending: rows.filter(r => r.status === 'pending').length,
        inflight: rows.filter(r => r.status === 'inflight').length,
        failed:   rows.filter(r => r.status === 'failed').length,
        conflict: rows.filter(r => r.status === 'conflict').length,
      },
    }));
    try {
      await feedbackReportService.submit({
        type: 'bug',
        description: `Sync op failed: ${op.method} ${op.path} — ${op.last_error ?? 'unknown error'}`,
        severity: 'medium',
        metadata: { op_id: op.op_id, path: op.path, method: op.method, entity: op.entity, attempts: op.attempts, last_error: op.last_error ?? null, queue_snap: queueSnap },
      });
      const stored = await getMeta<string[]>('reported_sync_ops', []);
      await setMeta('reported_sync_ops', Array.from(new Set([...stored, op.op_id])).slice(-200));
      reportedIds = new Set([...reportedIds, op.op_id]);
    } catch { /* let user try again */ }
  }
</script>

<svelte:head>
  <title>Sync Activity | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" on:click={() => goto('/dashboard')} aria-label="Back to dashboard">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <div class="page-canvas sync-canvas">

      <!-- Offline banner -->
      {#if $effectiveOffline && !offlineBannerDismissed}
        <div class="offline-banner" role="status">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#92400e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d={I.wifi_off}/>
          </svg>
          <span>You're offline — showing last cached sync state. Some data may be stale.</span>
          <button class="offline-dismiss" type="button" on:click={() => (offlineBannerDismissed = true)} aria-label="Dismiss">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
              <path d={I.close}/>
            </svg>
          </button>
        </div>
      {/if}

      <!-- Page header -->
      <div class="page-header">
        <div class="page-header-left">
          <span class="kicker">System</span>
          <div class="page-title-row">
            <h1 class="page-h1">Sync Activity</h1>
            {#if statusCounts.failed + statusCounts.conflict > 0}
              <span class="attn-badge">{statusCounts.failed + statusCounts.conflict}</span>
            {/if}
          </div>
          <p class="page-sub">Outbox queue, conflict resolution, and sync audit log.</p>
        </div>

        <div class="page-header-actions">
          <!-- Sync now -->
          <button
            type="button"
            class="btn-sync"
            disabled={$effectiveOffline}
            on:click={() => triggerDrain('page:manual')}
            title={$effectiveOffline ? 'Offline' : 'Sync now'}
          >
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
              <path d={I.refresh}/>
            </svg>
            Sync now
          </button>

          <!-- Retry all stuck -->
          {#if statusCounts.failed + statusCounts.conflict > 0}
            <button type="button" class="btn-retry-all" on:click={retryAllStuck}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <path d={I.retry}/>
              </svg>
              Retry all ({statusCounts.failed + statusCounts.conflict})
            </button>
          {/if}
        </div>
      </div>

      <!-- Sync health summary bar -->
      <div class="health-bar">
        <div class="health-stat">
          <span class="health-val" class:health-val--warn={statusCounts.pending > 0}>{statusCounts.pending}</span>
          <span class="health-label">Pending</span>
        </div>
        <div class="health-divider"></div>
        <div class="health-stat">
          <span class="health-val">{statusCounts.inflight}</span>
          <span class="health-label">Syncing</span>
        </div>
        <div class="health-divider"></div>
        <div class="health-stat">
          <span class="health-val" class:health-val--err={statusCounts.failed > 0}>{statusCounts.failed}</span>
          <span class="health-label">Failed</span>
        </div>
        <div class="health-divider"></div>
        <div class="health-stat">
          <span class="health-val" class:health-val--warn={statusCounts.conflict > 0}>{statusCounts.conflict}</span>
          <span class="health-label">Conflicts</span>
        </div>
        <div class="health-spacer"></div>
        {#if $syncHealth.lastPushAt}
          <span class="health-ts">Last push {fmtTime($syncHealth.lastPushAt)}</span>
        {/if}
        {#if $syncHealth.lastPullAt}
          <span class="health-ts">Last pull {fmtTime($syncHealth.lastPullAt)}</span>
        {/if}
      </div>

      <!-- Tab group -->
      <div class="tab-group">
        <button class="tab-pill" class:tab-pill--active={tab === 'outbox'} on:click={() => (tab = 'outbox')}>
          Outbox
          {#if statusCounts.all > 0}<span class="tab-badge">{statusCounts.all}</span>{/if}
        </button>
        <button class="tab-pill" class:tab-pill--active={tab === 'conflicts'} on:click={() => (tab = 'conflicts')}>
          Conflicts
          {#if conflictCount > 0}<span class="tab-badge tab-badge--err">{conflictCount}</span>{/if}
        </button>
        <button class="tab-pill" class:tab-pill--active={tab === 'log'} on:click={() => (tab = 'log')}>
          Sync Log
        </button>
      </div>

      <!-- ── Outbox tab ─────────────────────────────────────────────────── -->
      {#if tab === 'outbox'}
        <!-- Filter chips -->
        <div class="filter-chips">
          {#each (['all', 'pending', 'inflight', 'failed', 'conflict'] as const) as f}
            <button
              type="button"
              class="chip"
              class:chip--active={outboxFilter === f}
              class:chip--failed={f === 'failed' && outboxFilter === f}
              class:chip--conflict={f === 'conflict' && outboxFilter === f}
              on:click={() => (outboxFilter = f)}
            >
              {f === 'all' ? 'All' : f.charAt(0).toUpperCase() + f.slice(1)}
              <span class="chip-count">{statusCounts[f]}</span>
            </button>
          {/each}
        </div>

        <div class="feed-card">
          {#if visibleOutbox.length === 0}
            <div class="empty-state">
              <div class="empty-ico">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#B0ADA8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                  <path d={I.inbox}/>
                </svg>
              </div>
              <p class="empty-title">All clear</p>
              <p class="empty-sub">
                {outboxFilter === 'all' ? 'No operations queued — everything is in sync.' : `No ${outboxFilter} operations.`}
              </p>
            </div>
          {:else}
            {#each visibleOutbox as op (op.id)}
              <div class="op-row" class:op-row--failed={op.status === 'failed'} class:op-row--conflict={op.status === 'conflict'}>
                <div class="op-row-main">
                  <div class="op-entity-ico">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke={statusColor(op.status)} stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d={I.inbox}/>
                    </svg>
                  </div>

                  <div class="op-content">
                    <div class="op-action">{humanAction(op)}</div>
                    <div class="op-meta">
                      <span class="op-entity-id">{op.entity_uuid.slice(0, 8)}…</span>
                      <span class="op-sep">·</span>
                      <span class="op-time">{fmtTime(op.created_at)}</span>
                      {#if op.attempts > 0}
                        <span class="op-sep">·</span>
                        <span class="op-attempts">{op.attempts} attempt{op.attempts !== 1 ? 's' : ''}</span>
                      {/if}
                    </div>
                    {#if op.last_error}
                      <div class="op-error">{op.last_error}</div>
                    {/if}
                  </div>

                  <span class="status-pill" style:background="{statusColor(op.status)}18" style:color={statusColor(op.status)}>
                    {statusLabel(op.status)}
                  </span>
                </div>

                <div class="op-actions">
                  <button class="op-btn" type="button" on:click={() => (detailOp = op)}>
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d={I.eye}/>
                    </svg>
                    View
                  </button>

                  {#if op.status === 'failed' || op.status === 'conflict'}
                    {#if op.status === 'conflict'}
                      <button class="op-btn op-btn--warn" type="button" on:click={() => (conflictOp = op)}>
                        Resolve
                      </button>
                    {:else}
                      <button class="op-btn op-btn--primary" type="button" on:click={() => retryOp(op)}>
                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                          <path d={I.retry}/>
                        </svg>
                        Retry
                      </button>
                    {/if}
                    <button class="op-btn op-btn--danger" type="button" on:click={() => discardOp(op)}>
                      Discard
                    </button>
                    <button
                      class="op-btn"
                      type="button"
                      disabled={reportedIds.has(op.op_id)}
                      on:click={() => handleReportOp(op)}
                    >
                      {reportedIds.has(op.op_id) ? 'Reported' : 'Report'}
                    </button>
                  {/if}
                </div>
              </div>
            {/each}
          {/if}
        </div>

      <!-- ── Conflicts tab ───────────────────────────────────────────────── -->
      {:else if tab === 'conflicts'}
        <div class="feed-card">
          {#if conflictRows.length === 0}
            <div class="empty-state">
              <div class="empty-ico">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#B0ADA8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                  <path d={I.conflict}/>
                </svg>
              </div>
              <p class="empty-title">No conflicts</p>
              <p class="empty-sub">All operations synced without conflicts.</p>
            </div>
          {:else}
            <div class="section-intro">
              <p class="section-intro-text">
                These operations conflicted with changes made on another device.
                Choose how to resolve each one.
              </p>
            </div>
            {#each conflictRows as op (op.id)}
              <div class="op-row op-row--conflict">
                <div class="op-row-main">
                  <div class="op-entity-ico">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d={I.warn}/>
                    </svg>
                  </div>
                  <div class="op-content">
                    <div class="op-action">{humanAction(op)}</div>
                    <div class="op-meta">
                      <span class="op-entity-id">{op.entity_uuid.slice(0, 8)}…</span>
                      <span class="op-sep">·</span>
                      <span class="op-time">{fmtTime(op.created_at)}</span>
                    </div>
                    {#if op.last_error}
                      <div class="op-error">{op.last_error}</div>
                    {/if}
                  </div>
                  <span class="status-pill" style:background="#d9740618" style:color="#d97706">Conflict</span>
                </div>
                <div class="op-actions">
                  <button class="op-btn op-btn--warn" type="button" on:click={() => (conflictOp = op)}>
                    Resolve conflict
                  </button>
                  <button class="op-btn" type="button" on:click={() => (detailOp = op)}>
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d={I.eye}/>
                    </svg>
                    View details
                  </button>
                </div>
              </div>
            {/each}
          {/if}
        </div>

      <!-- ── Sync log tab ────────────────────────────────────────────────── -->
      {:else}
        <div class="feed-card">
          {#if ($auditRows ?? []).length === 0}
            <div class="empty-state">
              <div class="empty-ico">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#B0ADA8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                  <path d={I.log}/>
                </svg>
              </div>
              <p class="empty-title">No activity yet</p>
              <p class="empty-sub">Local operations and sync events will appear here.</p>
            </div>
          {:else}
            {#each ($auditRows ?? []) as row (row.id)}
              {@const isConflict = row.action.includes('conflict')}
              {@const isFail = row.action.includes('failed')}
              <div class="log-row" class:log-row--conflict={isConflict} class:log-row--fail={isFail}>
                <div class="log-dot" class:log-dot--conflict={isConflict} class:log-dot--fail={isFail}></div>
                <div class="log-content">
                  <div class="log-action">{auditActionLabel(row.action)}</div>
                  <div class="log-meta">
                    <span class="log-entity">{entityLabel(row.entity)}</span>
                    {#if row.entity_uuid}
                      <span class="op-sep">·</span>
                      <span class="log-uuid">{row.entity_uuid.slice(0, 8)}…</span>
                    {/if}
                    {#if row.user_id}
                      <span class="op-sep">·</span>
                      <span class="log-user">user:{row.user_id.slice(0, 6)}…</span>
                    {/if}
                  </div>
                </div>
                <span class="log-time">{fmtAuditTime(row.at)}</span>
              </div>
            {/each}
          {/if}
        </div>
      {/if}

      <!-- ── Sync data file (.dg) — coming soon (owner + manager only) ─── -->
      {#if canImportExport}
        <div class="dg-section">
          <div class="dg-section-head">
            <div class="dg-soon-bar" aria-hidden="true">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
              Coming soon
            </div>
            <h2 class="dg-section-title">Sync data file (.dg)</h2>
            <p class="dg-section-sub">Export and import for encrypted sync backups are not available yet. When released, you will be able to download your outbox and audit trail, and merge .dg files from another device for this branch.</p>
          </div>

          <div class="dg-actions dg-actions-soon">
            <div class="dg-action-card">
              <div class="dg-action-icon dg-action-icon--muted">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M7 10l5 5 5-5M12 15V3"/>
                </svg>
              </div>
              <div class="dg-action-info">
                <div class="dg-action-label">Export</div>
                <div class="dg-action-sub">Download current outbox and audit trail as an encrypted .dg file.</div>
              </div>
              <button
                type="button"
                class="btn-dg-export"
                disabled
                title="Export .dg — coming soon"
              >
                Coming soon
              </button>
            </div>

            <div class="dg-action-card">
              <div class="dg-action-icon dg-action-icon--muted">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v12"/>
                </svg>
              </div>
              <div class="dg-action-info">
                <div class="dg-action-label">Import</div>
                <div class="dg-action-sub">Merge sync data from a .dg file. Only files matching this branch are accepted.</div>
              </div>
              <button
                type="button"
                class="btn-dg-import"
                disabled
                title="Import .dg — coming soon"
              >
                Coming soon
              </button>
            </div>
          </div>
        </div>
      {/if}

    </div>
  </div>
</div>

<!-- Modals -->
{#if detailOp}
  <OutboxRowDetail op={detailOp} onClose={() => (detailOp = null)} />
{/if}

{#if conflictOp}
  <ConflictResolver
    op={conflictOp}
    onClose={() => (conflictOp = null)}
    onResolved={() => { conflictOp = null; clearSyncNotifDedup($activeBranchId ?? ''); }}
  />
{/if}

<style>
  /* ── Layout ─────────────────────────────────────────────────────────────── */
  .sync-canvas { max-width: 960px !important; }

  /* ── Offline banner ──────────────────────────────────────────────────────── */
  .offline-banner {
    display: flex; align-items: center; gap: 10px;
    background: #fffbeb; border: 1px solid #fde68a; border-radius: 12px;
    padding: 12px 16px; margin-bottom: 20px;
    font-size: 13px; font-weight: 600; color: #92400e;
  }
  .offline-dismiss {
    margin-left: auto; background: none; border: none; cursor: pointer;
    padding: 2px; color: #92400e; opacity: 0.6; display: flex;
  }
  .offline-dismiss:hover { opacity: 1; }

  /* ── Page header ─────────────────────────────────────────────────────────── */
  .page-header {
    display: flex; align-items: flex-end; justify-content: space-between;
    flex-wrap: wrap; gap: 14px; margin-bottom: 20px; padding-top: 4px;
  }
  .page-header-left { display: flex; flex-direction: column; gap: 2px; }
  .kicker { font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.1em; color: var(--color-text-pebble); }
  .page-title-row { display: flex; align-items: center; gap: 10px; }
  .page-h1 { margin: 0; font-size: clamp(1.5rem, 1.2rem + 1.2vw, 2rem); font-weight: 900; letter-spacing: -0.03em; color: var(--color-text-ink); }
  .page-sub { margin: 4px 0 0; font-size: 13px; font-weight: 600; color: var(--color-text-pebble); }
  .attn-badge { background: #dc2626; color: white; border-radius: 999px; font-size: 11px; font-weight: 900; min-width: 22px; height: 22px; display: flex; align-items: center; justify-content: center; padding: 0 6px; box-shadow: 0 2px 8px rgba(220,38,38,0.4); }

  .page-header-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

  .btn-sync {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 9px 16px; border-radius: 12px;
    border: 1px solid var(--color-stroke-sand); background: white;
    font-family: inherit; font-size: 12px; font-weight: 800;
    color: var(--color-text-ink); cursor: pointer;
    transition: border-color 0.13s, background 0.13s;
  }
  .btn-sync:hover:not(:disabled) { border-color: #10b981; color: #10b981; }
  .btn-sync:disabled { opacity: 0.45; cursor: not-allowed; }

  .btn-retry-all {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 9px 16px; border-radius: 12px;
    border: 1px solid #fecaca; background: #fef2f2;
    font-family: inherit; font-size: 12px; font-weight: 800;
    color: #b91c1c; cursor: pointer;
    transition: border-color 0.13s, background 0.13s;
  }
  .btn-retry-all:hover { background: #fee2e2; border-color: #fca5a5; }

  /* ── Health bar ──────────────────────────────────────────────────────────── */
  .health-bar {
    display: flex; align-items: center; gap: 16px;
    background: white; border: 1px solid var(--color-stroke-sand);
    border-radius: 16px; padding: 14px 20px; margin-bottom: 20px;
    box-shadow: var(--shadow-organic);
  }
  .health-stat { display: flex; flex-direction: column; align-items: center; gap: 2px; }
  .health-val { font-size: 20px; font-weight: 900; letter-spacing: -0.03em; color: var(--color-text-ink); font-variant-numeric: tabular-nums; }
  .health-val--warn { color: #d97706; }
  .health-val--err  { color: #dc2626; }
  .health-label { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--color-text-pebble); }
  .health-divider { width: 1px; height: 32px; background: var(--color-stroke-sand); }
  .health-spacer { flex: 1; }
  .health-ts { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); white-space: nowrap; }

  /* ── Tabs ────────────────────────────────────────────────────────────────── */
  .tab-group { display: flex; gap: 4px; background: var(--color-field-mist); border-radius: 999px; padding: 4px; margin-bottom: 16px; width: fit-content; }
  .tab-pill { padding: 8px 18px; border: none; border-radius: 999px; font-family: inherit; font-size: 13px; font-weight: 800; cursor: pointer; transition: background 0.15s, color 0.15s, box-shadow 0.15s; background: transparent; color: var(--color-text-pebble); display: inline-flex; align-items: center; gap: 7px; }
  .tab-pill:hover:not(.tab-pill--active) { background: var(--color-stroke-sand); color: var(--color-text-ink); }
  .tab-pill--active { background: var(--color-text-ink); color: white; box-shadow: 0 4px 12px rgba(26,26,26,0.15); }
  .tab-badge { background: #e34234; color: white; border-radius: 999px; font-size: 10px; font-weight: 900; min-width: 18px; height: 18px; display: flex; align-items: center; justify-content: center; padding: 0 5px; }
  .tab-badge--err { background: #dc2626; }
  .tab-pill--active .tab-badge { background: rgba(255,255,255,0.3); }

  /* ── Filter chips ────────────────────────────────────────────────────────── */
  .filter-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
  .chip { padding: 5px 12px; border: 1px solid var(--color-stroke-sand); background: white; border-radius: 999px; font-family: inherit; font-size: 12px; font-weight: 700; color: var(--color-text-pebble); cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: border-color 0.13s, background 0.13s, color 0.13s; }
  .chip:hover { border-color: #9ca3af; color: var(--color-text-ink); }
  .chip--active { background: var(--color-text-ink); color: white; border-color: var(--color-text-ink); }
  .chip--failed.chip--active  { background: #b91c1c; border-color: #b91c1c; }
  .chip--conflict.chip--active { background: #b45309; border-color: #b45309; }
  .chip-count { background: rgba(0,0,0,0.08); border-radius: 999px; padding: 0 6px; font-size: 10px; font-weight: 900; min-width: 16px; height: 16px; display: flex; align-items: center; justify-content: center; }
  .chip--active .chip-count { background: rgba(255,255,255,0.2); }

  /* ── Feed card ───────────────────────────────────────────────────────────── */
  .feed-card { background: white; border-radius: 20px; border: 1px solid var(--color-stroke-sand); box-shadow: var(--shadow-organic); overflow: hidden; margin-bottom: 24px; }

  /* ── Empty state ─────────────────────────────────────────────────────────── */
  .empty-state { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 56px 24px; gap: 10px; }
  .empty-ico { width: 52px; height: 52px; border-radius: 16px; background: #F8F7F4; display: flex; align-items: center; justify-content: center; }
  .empty-title { margin: 0; font-size: 15px; font-weight: 800; color: var(--color-text-ink); }
  .empty-sub { margin: 0; font-size: 13px; font-weight: 600; color: var(--color-text-pebble); text-align: center; max-width: 260px; line-height: 1.5; }

  /* ── Outbox op row ───────────────────────────────────────────────────────── */
  .op-row { padding: 14px 18px; border-bottom: 1px solid var(--color-stroke-sand); transition: background 0.12s; }
  .op-row:last-child { border-bottom: none; }
  .op-row:hover { background: #fafafa; }
  .op-row--failed   { background: #fef2f2; }
  .op-row--conflict { background: #fffbeb; }
  .op-row--failed:hover   { background: #fee2e2; }
  .op-row--conflict:hover { background: #fef3c7; }

  .op-row-main { display: flex; align-items: center; gap: 12px; margin-bottom: 8px; }
  .op-entity-ico { width: 32px; height: 32px; border-radius: 9px; background: var(--color-field-mist); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
  .op-content { flex: 1; min-width: 0; }
  .op-action { font-size: 13px; font-weight: 800; color: var(--color-text-ink); margin-bottom: 3px; }
  .op-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 5px; font-size: 11px; font-weight: 600; color: var(--color-text-pebble); }
  .op-entity-id { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 11px; }
  .op-sep { color: #d1d5db; }
  .op-error { margin-top: 5px; font-size: 12px; font-weight: 600; color: #b91c1c; line-height: 1.4; }

  .status-pill { display: inline-flex; align-items: center; padding: 3px 9px; border-radius: 999px; font-size: 10px; font-weight: 800; letter-spacing: 0.04em; flex-shrink: 0; }

  .op-actions { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; padding-left: 44px; }
  .op-btn {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 5px 11px; border: 1px solid var(--color-stroke-sand);
    background: white; border-radius: 8px; font-family: inherit;
    font-size: 11px; font-weight: 800; color: var(--color-text-ink);
    cursor: pointer; transition: border-color 0.13s, background 0.13s;
  }
  .op-btn:hover:not(:disabled) { background: var(--color-field-mist); }
  .op-btn:disabled { opacity: 0.45; cursor: not-allowed; }
  .op-btn--primary { color: #1d4ed8; border-color: #bfdbfe; background: #eff6ff; }
  .op-btn--primary:hover { background: #dbeafe; }
  .op-btn--warn    { color: #b45309; border-color: #fde68a; background: #fffbeb; }
  .op-btn--warn:hover { background: #fef3c7; }
  .op-btn--danger  { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
  .op-btn--danger:hover { background: #fee2e2; }

  /* ── Section intro ───────────────────────────────────────────────────────── */
  .section-intro { padding: 14px 18px; border-bottom: 1px solid var(--color-stroke-sand); background: #fffbeb; }
  .section-intro-text { margin: 0; font-size: 13px; font-weight: 600; color: #92400e; line-height: 1.5; }

  /* ── Sync log ────────────────────────────────────────────────────────────── */
  .log-row { display: flex; align-items: flex-start; gap: 12px; padding: 12px 18px; border-bottom: 1px solid var(--color-stroke-sand); }
  .log-row:last-child { border-bottom: none; }
  .log-dot { width: 8px; height: 8px; border-radius: 50%; background: #d1d5db; flex-shrink: 0; margin-top: 4px; }
  .log-dot--conflict { background: #d97706; }
  .log-dot--fail     { background: #dc2626; }
  .log-content { flex: 1; min-width: 0; }
  .log-action { font-size: 13px; font-weight: 700; color: var(--color-text-ink); margin-bottom: 3px; }
  .log-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 5px; font-size: 11px; font-weight: 600; color: var(--color-text-pebble); }
  .log-uuid { font-family: ui-monospace, Menlo, Consolas, monospace; }
  .log-user { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 10px; }
  .log-time { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); white-space: nowrap; flex-shrink: 0; }

  /* ── Import / Export section ─────────────────────────────────────────────── */
  .dg-section { background: white; border: 1px solid var(--color-stroke-sand); border-radius: 20px; box-shadow: var(--shadow-organic); overflow: hidden; margin-bottom: 24px; }
  .dg-section-head { padding: 18px 22px 14px; border-bottom: 1px solid var(--color-stroke-sand); }
  .dg-soon-bar {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-warning-fg);
    background: var(--color-warning-bg);
    padding: 5px 12px;
    border-radius: 999px;
    width: fit-content;
    margin-bottom: 12px;
  }
  .dg-section-title { margin: 0 0 6px; font-size: 15px; font-weight: 900; letter-spacing: -0.02em; color: var(--color-text-ink); }
  .dg-section-sub { margin: 0; font-size: 12px; font-weight: 600; color: var(--color-text-pebble); line-height: 1.5; }
  .dg-actions { padding: 14px 22px; display: flex; flex-direction: column; gap: 12px; }
  .dg-actions-soon .dg-action-card { opacity: 0.92; }

  .dg-action-card { display: flex; align-items: center; gap: 14px; padding: 14px 16px; border: 1px solid var(--color-stroke-sand); border-radius: 14px; background: #fafafa; }
  .dg-action-icon { width: 40px; height: 40px; border-radius: 12px; background: white; border: 1px solid var(--color-stroke-sand); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
  .dg-action-icon--muted { color: var(--color-text-pebble); }
  .dg-action-info { flex: 1; min-width: 0; }
  .dg-action-label { font-size: 13px; font-weight: 800; color: var(--color-text-ink); margin-bottom: 3px; }
  .dg-action-sub { font-size: 12px; font-weight: 600; color: var(--color-text-pebble); line-height: 1.4; }

  .btn-dg-export {
    padding: 9px 18px; border-radius: 12px; font-family: inherit;
    font-size: 12px; font-weight: 800; cursor: pointer; flex-shrink: 0;
    background: #f0fdf4; color: #16a34a; border: 1px solid #bbf7d0;
    transition: background 0.13s;
  }
  .btn-dg-export:hover:not(:disabled) { background: #dcfce7; }
  .btn-dg-export:disabled { opacity: 0.55; cursor: not-allowed; }

  .btn-dg-import {
    padding: 9px 18px; border-radius: 12px; font-family: inherit;
    font-size: 12px; font-weight: 800; cursor: pointer; flex-shrink: 0;
    background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe;
    transition: background 0.13s;
  }
  .btn-dg-import:hover:not(:disabled) { background: #e0e7ff; }
  .btn-dg-import:disabled { opacity: 0.55; cursor: not-allowed; }

  /* ── Back nav / responsive ───────────────────────────────────────────────── */
  @media (max-width: 768px) {
    .health-bar { flex-wrap: wrap; gap: 12px; }
    .health-ts  { width: 100%; text-align: center; }
    .page-header { flex-direction: column; align-items: flex-start; }
    .dg-action-card { flex-wrap: wrap; }
  }
</style>
