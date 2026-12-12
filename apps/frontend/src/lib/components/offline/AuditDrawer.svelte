<!--
  AuditDrawer — slide-in panel showing the local audit log + outbox state.

  Two tabs:
    - Outbox: lists pending / inflight / failed / conflict ops with their
      method, path, attempts, and last error. Manager can tap "Retry" on
      failed ops which resets attempts + status to pending.
    - Audit: append-only forensic log (last ~100 entries) so the cashier or
      the manager can see exactly what happened (e.g. cash recorded,
      conflict resolved, etc.).
-->
<script lang="ts">
  import { liveQuery } from 'dexie';

  import { db, getMeta, setMeta } from '$lib/offline/db';
  import { triggerDrain } from '$lib/offline/sync/engine';
  import { feedbackReportService } from '$lib/services/feedback-report.service';

  let { onClose }: { onClose: () => void } = $props();

  type OutboxFilter = 'all' | 'pending' | 'inflight' | 'failed' | 'conflict';

  let tab: 'outbox' | 'audit' = $state('outbox');
  let filter: OutboxFilter = $state('all');

  const outboxRows = liveQuery(async () => {
    return db.outbox.orderBy('id').reverse().limit(100).toArray();
  });

  const auditRows = liveQuery(async () => {
    return db.audit.orderBy('at').reverse().limit(100).toArray();
  });

  const visibleOps = $derived.by(() => {
    const rows = $outboxRows ?? [];
    return filter === 'all' ? rows : rows.filter((r) => r.status === filter);
  });

  const statusCounts = $derived.by(() => {
    const rows = $outboxRows ?? [];
    return {
      all: rows.length,
      pending: rows.filter((r) => r.status === 'pending').length,
      inflight: rows.filter((r) => r.status === 'inflight').length,
      failed: rows.filter((r) => r.status === 'failed').length,
      conflict: rows.filter((r) => r.status === 'conflict').length,
    };
  });

  const hasStuck = $derived(
    (statusCounts.failed ?? 0) + (statusCounts.conflict ?? 0) > 0,
  );

  async function retry(id: number | undefined) {
    if (id === undefined) return;
    await db.outbox.update(id, { status: 'pending', attempts: 0, next_attempt_at: Date.now(), last_error: undefined });
    triggerDrain('drawer:retry');
  }

  async function discard(id: number | undefined) {
    if (id === undefined) return;
    if (!confirm('Discard this queued operation? This cannot be undone.')) return;
    await db.outbox.delete(id);
  }

  async function retryAllStuck() {
    const stuck = await db.outbox.where('status').anyOf(['failed', 'conflict']).toArray();
    if (stuck.length === 0) return;
    if (!confirm(`Retry ${stuck.length} stuck operation${stuck.length === 1 ? '' : 's'}?`)) return;
    const now = Date.now();
    await db.transaction('rw', db.outbox, async () => {
      for (const op of stuck) {
        if (op.id === undefined) continue;
        await db.outbox.update(op.id, {
          status: 'pending',
          attempts: 0,
          next_attempt_at: now,
          last_error: undefined,
        });
      }
    });
    triggerDrain('drawer:retry-all');
  }

  async function discardAllStuck() {
    const stuck = await db.outbox.where('status').anyOf(['failed', 'conflict']).toArray();
    if (stuck.length === 0) return;
    if (
      !confirm(
        `Permanently discard ${stuck.length} stuck operation${stuck.length === 1 ? '' : 's'}? This cannot be undone — changes will NOT sync.`,
      )
    )
      return;
    const ids = stuck.map((op) => op.id).filter((id): id is number => id !== undefined);
    await db.outbox.bulkDelete(ids);
  }

  function fmtTime(ms: number): string {
    return new Date(ms).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  }

  // Track which op+error combos have already been reported this session so
  // the button becomes disabled immediately after a successful submission.
  // Persisted via Dexie meta so dedup survives a page reload.
  let reportedIds = $state<Set<string>>(new Set());

  async function loadReportedIds() {
    const stored = await getMeta<string[]>('reported_sync_ops', []);
    reportedIds = new Set(stored);
  }
  loadReportedIds();

  function reportKey(op: { op_id: string; last_error?: string }): string {
    return `${op.op_id}|${op.last_error ?? ''}`;
  }

  async function reportIssue(op: { id?: number; op_id: string; path: string; method: string; attempts: number; created_at: number; last_error?: string; entity?: string }) {
    const key = reportKey(op);
    if (reportedIds.has(key)) return;

    // Sanitized snapshot: include queue counts but no full bodies/card data.
    const queueSnapshot = await db.outbox.toArray().then((rows) => ({
      total: rows.length,
      by_status: {
        pending: rows.filter((r) => r.status === 'pending').length,
        inflight: rows.filter((r) => r.status === 'inflight').length,
        failed: rows.filter((r) => r.status === 'failed').length,
        conflict: rows.filter((r) => r.status === 'conflict').length,
      },
      failed_ids: rows.filter((r) => r.status === 'failed').map((r) => r.op_id),
    }));

    try {
      await feedbackReportService.submit({
        type: 'bug',
        description: `Sync op failed: ${op.method} ${op.path} — ${op.last_error ?? 'unknown error'}`,
        severity: 'medium',
        metadata: {
          op_id: op.op_id,
          path: op.path,
          method: op.method,
          entity: op.entity ?? null,
          attempts: op.attempts,
          last_error: op.last_error ?? null,
          created_at: new Date(op.created_at).toISOString(),
          reported_at: new Date().toISOString(),
          queue_snapshot: queueSnapshot,
        },
      });

      // Persist dedup key so button stays disabled after reload.
      const stored = await getMeta<string[]>('reported_sync_ops', []);
      const next = Array.from(new Set([...stored, key])).slice(-200);
      await setMeta('reported_sync_ops', next);
      reportedIds = new Set(next);
    } catch {
      // Network may be down; let the user try again later.
    }
  }
</script>

<div class="audit-drawer-backdrop" onclick={onClose} role="presentation"></div>

<div class="audit-drawer" role="dialog" aria-label="Sync activity" aria-modal="true">
  <header class="ad-header">
    <h2 class="ad-title">Sync Activity</h2>
    <button class="ad-close" type="button" onclick={onClose} aria-label="Close">×</button>
  </header>

  <div class="ad-tabs" role="tablist" aria-label="Sync sections">
    <button
      type="button"
      class="ad-tab {tab === 'outbox' ? 'is-active' : ''}"
      role="tab"
      aria-selected={tab === 'outbox'}
      onclick={() => (tab = 'outbox')}
    >Outbox</button>
    <button
      type="button"
      class="ad-tab {tab === 'audit' ? 'is-active' : ''}"
      role="tab"
      aria-selected={tab === 'audit'}
      onclick={() => (tab = 'audit')}
    >Audit log</button>
  </div>

  {#if tab === 'outbox'}
    {#if hasStuck}
      <div class="ad-bulk-bar" role="region" aria-label="Bulk actions">
        <span class="ad-bulk-label">
          {statusCounts.failed + statusCounts.conflict} stuck op{statusCounts.failed + statusCounts.conflict === 1 ? '' : 's'}
        </span>
        <button type="button" class="ad-btn" onclick={retryAllStuck}>Retry all</button>
        <button type="button" class="ad-btn ad-btn-danger" onclick={discardAllStuck}>Discard all</button>
      </div>
    {/if}

    <div class="ad-chips" role="tablist" aria-label="Filter by status">
      <button
        type="button"
        class="ad-chip {filter === 'all' ? 'is-active' : ''}"
        role="tab"
        aria-selected={filter === 'all'}
        onclick={() => (filter = 'all')}
      >All <span class="ad-chip-count">{statusCounts.all}</span></button>
      <button
        type="button"
        class="ad-chip {filter === 'pending' ? 'is-active' : ''}"
        role="tab"
        aria-selected={filter === 'pending'}
        onclick={() => (filter = 'pending')}
      >Pending <span class="ad-chip-count">{statusCounts.pending}</span></button>
      <button
        type="button"
        class="ad-chip {filter === 'inflight' ? 'is-active' : ''}"
        role="tab"
        aria-selected={filter === 'inflight'}
        onclick={() => (filter = 'inflight')}
      >In flight <span class="ad-chip-count">{statusCounts.inflight}</span></button>
      <button
        type="button"
        class="ad-chip ad-chip-failed {filter === 'failed' ? 'is-active' : ''}"
        role="tab"
        aria-selected={filter === 'failed'}
        onclick={() => (filter = 'failed')}
      >Failed <span class="ad-chip-count">{statusCounts.failed}</span></button>
      <button
        type="button"
        class="ad-chip ad-chip-conflict {filter === 'conflict' ? 'is-active' : ''}"
        role="tab"
        aria-selected={filter === 'conflict'}
        onclick={() => (filter = 'conflict')}
      >Conflict <span class="ad-chip-count">{statusCounts.conflict}</span></button>
    </div>

    <ul class="ad-list">
      {#each visibleOps as op (op.id)}
        <li class="ad-item ad-status-{op.status}">
          <div class="ad-item-row">
            <span class="ad-method ad-method-{op.method.toLowerCase()}">{op.method}</span>
            <span class="ad-path">{op.path}</span>
            <span class="ad-status">{op.status}</span>
          </div>
          <div class="ad-item-meta">
            <span>attempts: {op.attempts}</span>
            <span>created: {fmtTime(op.created_at)}</span>
            {#if op.last_error}<span class="ad-error">{op.last_error}</span>{/if}
          </div>
          {#if op.status === 'failed' || op.status === 'conflict'}
            <div class="ad-item-actions">
              <button type="button" class="ad-btn" onclick={() => retry(op.id)}>Retry</button>
              <button type="button" class="ad-btn ad-btn-danger" onclick={() => discard(op.id)}>Discard</button>
              <button
                type="button"
                class="ad-btn ad-btn-report"
                disabled={reportedIds.has(reportKey(op))}
                onclick={() => reportIssue(op)}
              >{reportedIds.has(reportKey(op)) ? 'Reported' : 'Report issue'}</button>
            </div>
          {/if}
        </li>
      {/each}
      {#if visibleOps.length === 0}
        <li class="ad-empty">
          {#if filter === 'all'}
            Nothing queued — everything is in sync.
          {:else}
            No {filter} operations.
          {/if}
        </li>
      {/if}
    </ul>
  {:else}
    <ul class="ad-list">
      {#each $auditRows ?? [] as row (row.id)}
        <li class="ad-item">
          <div class="ad-item-row">
            <span class="ad-action">{row.action}</span>
            <span class="ad-time">{fmtTime(row.at)}</span>
          </div>
          <div class="ad-item-meta">
            <span>{row.entity}</span>
            <span class="ad-uuid">{row.entity_uuid?.slice(0, 8)}</span>
          </div>
        </li>
      {/each}
      {#if ($auditRows ?? []).length === 0}
        <li class="ad-empty">No activity yet.</li>
      {/if}
    </ul>
  {/if}
</div>

<style>
  .audit-drawer-backdrop {
    position: fixed; inset: 0; background: rgba(0, 0, 0, 0.4); z-index: 70;
  }
  .audit-drawer {
    position: fixed; right: 0; top: 0; bottom: 0;
    width: 360px; max-width: 92vw;
    background: #fff;
    box-shadow: -8px 0 24px rgba(0, 0, 0, 0.12);
    z-index: 71;
    display: flex; flex-direction: column;
  }
  .ad-header { display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; border-bottom: 1px solid #e5e7eb; }
  .ad-title { margin: 0; font-size: 16px; font-weight: 800; }
  .ad-close { background: none; border: 0; font-size: 28px; line-height: 1; cursor: pointer; color: #4b5563; }
  .ad-tabs { display: flex; gap: 4px; padding: 8px 12px; border-bottom: 1px solid #e5e7eb; }
  .ad-tab { background: none; border: 0; padding: 8px 12px; font-weight: 700; color: #6b7280; cursor: pointer; border-radius: 8px; font-family: inherit; }
  .ad-tab.is-active { background: #f3f4f6; color: #111827; }
  .ad-bulk-bar {
    display: flex; align-items: center; gap: 8px;
    padding: 10px 16px;
    background: #fef3c7;
    border-bottom: 1px solid #fde68a;
  }
  .ad-bulk-label { flex: 1; font-size: 12px; font-weight: 700; color: #92400e; }
  .ad-chips {
    display: flex; flex-wrap: wrap; gap: 6px;
    padding: 10px 12px;
    border-bottom: 1px solid #e5e7eb;
  }
  .ad-chip {
    padding: 4px 10px;
    border: 1px solid #e5e7eb;
    background: #fff;
    border-radius: 999px;
    font-size: 11px; font-weight: 700; color: #6b7280;
    cursor: pointer;
    font-family: inherit;
    display: inline-flex; align-items: center; gap: 6px;
  }
  .ad-chip.is-active { background: #111827; color: #fff; border-color: #111827; }
  .ad-chip-failed.is-active { background: #b91c1c; border-color: #b91c1c; }
  .ad-chip-conflict.is-active { background: #b45309; border-color: #b45309; }
  .ad-chip-count {
    display: inline-flex; align-items: center; justify-content: center;
    min-width: 16px; height: 16px; padding: 0 4px;
    border-radius: 8px;
    background: #f3f4f6; color: #374151;
    font-size: 10px; font-weight: 800;
  }
  .ad-chip.is-active .ad-chip-count { background: rgba(255, 255, 255, 0.25); color: #fff; }
  .ad-list { list-style: none; margin: 0; padding: 8px 12px; overflow-y: auto; flex: 1; }
  .ad-item { padding: 10px 12px; border-radius: 10px; margin-bottom: 6px; background: #f9fafb; }
  .ad-status-failed   { background: #fef2f2; }
  .ad-status-conflict { background: #fffbeb; }
  .ad-item-row { display: flex; gap: 8px; align-items: center; font-size: 12px; font-weight: 700; color: #111827; }
  .ad-method { padding: 2px 6px; border-radius: 6px; font-size: 10px; }
  .ad-method-post   { background: #dbeafe; color: #1e3a8a; }
  .ad-method-patch  { background: #fef3c7; color: #92400e; }
  .ad-method-delete { background: #fee2e2; color: #991b1b; }
  .ad-method-put    { background: #e0e7ff; color: #3730a3; }
  .ad-path { flex: 1; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 11px; color: #4b5563; word-break: break-all; }
  .ad-status { font-size: 10px; text-transform: uppercase; letter-spacing: 0.05em; color: #6b7280; }
  .ad-item-meta { display: flex; gap: 12px; margin-top: 6px; font-size: 11px; color: #6b7280; }
  .ad-error { color: #b91c1c; flex: 1; }
  .ad-item-actions { margin-top: 8px; display: flex; gap: 6px; }
  .ad-btn { padding: 4px 10px; border: 1px solid #d1d5db; background: #fff; border-radius: 6px; font-weight: 700; font-size: 12px; cursor: pointer; font-family: inherit; }
  .ad-btn-danger { color: #b91c1c; border-color: #fecaca; }
  .ad-btn-report { color: #6b7280; border-color: #e5e7eb; }
  .ad-btn-report:disabled { opacity: 0.5; cursor: default; }
  .ad-action { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; }
  .ad-time { color: #6b7280; font-size: 11px; }
  .ad-uuid { font-family: ui-monospace, Menlo, Consolas, monospace; }
  .ad-empty { padding: 20px; text-align: center; color: #9ca3af; font-size: 13px; }
</style>
