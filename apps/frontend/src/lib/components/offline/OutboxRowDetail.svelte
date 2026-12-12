<!--
  OutboxRowDetail — human-readable modal for a single outbox operation.

  Staff audience: sees action label, status, timing, device, impact.
  Owner audience: additionally sees collapsible raw payload JSON.
  Anyone: can report an issue (attaches diagnostic context, no PII).
-->
<script lang="ts">
  import { getMeta, setMeta } from '$lib/offline/db';
  import { db, type OutboxOp } from '$lib/offline/db';
  import { triggerDrain } from '$lib/offline/sync/engine';
  import { feedbackReportService } from '$lib/services/feedback-report.service';
  import { currentUser } from '$lib/stores/auth.store';
  import { get } from 'svelte/store';

  let { op, onClose }: { op: OutboxOp; onClose: () => void } = $props();

  let showRaw    = $state(false);
  let retrying   = $state(false);
  let reported   = $state(false);
  let reporting  = $state(false);

  const isOwner = $derived(get(currentUser)?.role === 'owner');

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

  function fmtTime(ms: number): string {
    return new Date(ms).toLocaleString(undefined, {
      month: 'short', day: 'numeric',
      hour: '2-digit', minute: '2-digit',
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
      case 'pending':  return 'Waiting to sync';
      case 'inflight': return 'Syncing now…';
      case 'failed':   return 'Sync failed';
      case 'conflict': return 'Conflict — needs review';
      default:         return status;
    }
  }

  const humanAction = $derived(`${methodVerb(op.method)} ${entityLabel(op.entity)}`);
  const deviceShort = $derived(typeof localStorage !== 'undefined'
    ? (localStorage.getItem('dd_device_id') ?? 'unknown').slice(0, 8)
    : 'unknown');

  async function handleRetry() {
    if (op.id === undefined) return;
    retrying = true;
    try {
      await db.outbox.update(op.id, {
        status: 'pending',
        attempts: 0,
        next_attempt_at: Date.now(),
        last_error: undefined,
      });
      triggerDrain('detail:retry');
      onClose();
    } finally {
      retrying = false;
    }
  }

  async function handleReport() {
    if (reporting || reported) return;
    reporting = true;
    try {
      const queueSnap = await db.outbox.toArray().then((rows) => ({
        total: rows.length,
        by_status: {
          pending:  rows.filter((r) => r.status === 'pending').length,
          inflight: rows.filter((r) => r.status === 'inflight').length,
          failed:   rows.filter((r) => r.status === 'failed').length,
          conflict: rows.filter((r) => r.status === 'conflict').length,
        },
      }));

      await feedbackReportService.submit({
        type: 'bug',
        description: `Sync op failed: ${op.method} ${op.path} — ${op.last_error ?? 'unknown error'}`,
        severity: 'medium',
        metadata: {
          op_id:       op.op_id,
          path:        op.path,
          method:      op.method,
          entity:      op.entity,
          attempts:    op.attempts,
          last_error:  op.last_error ?? null,
          created_at:  new Date(op.created_at).toISOString(),
          queue_snap:  queueSnap,
        },
      });

      // Persist dedup key so button stays disabled after reload
      const stored = await getMeta<string[]>('reported_sync_ops', []);
      await setMeta('reported_sync_ops', Array.from(new Set([...stored, op.op_id])).slice(-200));
      reported = true;
    } catch {
      // silent — let user try again later
    } finally {
      reporting = false;
    }
  }
</script>

<div class="backdrop" onclick={onClose} role="presentation"></div>

<div class="modal" role="dialog" aria-label="Sync operation detail" aria-modal="true">
  <header class="modal-head">
    <div class="modal-head-left">
      <span class="kicker">Sync detail</span>
      <h2 class="modal-title">{humanAction}</h2>
    </div>
    <button class="close-btn" type="button" onclick={onClose} aria-label="Close">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
        <path d="M18 6L6 18M6 6l12 12"/>
      </svg>
    </button>
  </header>

  <div class="modal-body">
    <!-- Status row -->
    <div class="detail-row">
      <span class="detail-label">Status</span>
      <span class="status-pill" style:background="{statusColor(op.status)}22" style:color={statusColor(op.status)}>
        {statusLabel(op.status)}
      </span>
    </div>

    <!-- What happened -->
    <div class="detail-row">
      <span class="detail-label">What happened</span>
      <span class="detail-value">{humanAction} (attempt {op.attempts + 1})</span>
    </div>

    <!-- When -->
    <div class="detail-row">
      <span class="detail-label">When</span>
      <span class="detail-value">{fmtTime(op.created_at)}</span>
    </div>

    <!-- Impact -->
    <div class="detail-row">
      <span class="detail-label">Affects</span>
      <span class="detail-value">{entityLabel(op.entity)} · {op.entity_uuid.slice(0, 8)}…</span>
    </div>

    <!-- Device -->
    <div class="detail-row">
      <span class="detail-label">From device</span>
      <span class="detail-value mono">{deviceShort}…</span>
    </div>

    {#if op.last_error}
      <div class="error-box">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>
        </svg>
        <span>{op.last_error}</span>
      </div>
    {/if}

    <!-- Raw payload — owner only, collapsible -->
    {#if isOwner}
      <button class="raw-toggle" type="button" onclick={() => (showRaw = !showRaw)}>
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"
          style:transform={showRaw ? 'rotate(90deg)' : 'none'} style:transition="transform 0.15s">
          <path d="M9 18l6-6-6-6"/>
        </svg>
        {showRaw ? 'Hide' : 'Show'} raw payload
      </button>
      {#if showRaw}
        <pre class="raw-payload">{JSON.stringify(op.body, null, 2)}</pre>
      {/if}
    {/if}
  </div>

  <footer class="modal-foot">
    {#if op.status === 'failed' || op.status === 'conflict'}
      <button class="btn-primary" type="button" disabled={retrying} onclick={handleRetry}>
        {retrying ? 'Retrying…' : 'Retry sync'}
      </button>
    {/if}

    <button
      class="btn-ghost"
      type="button"
      disabled={reporting || reported}
      onclick={handleReport}
    >
      {#if reported}
        Reported
      {:else if reporting}
        Reporting…
      {:else}
        Report issue
      {/if}
    </button>

    <div style:flex="1"></div>
    <button class="btn-outline" type="button" onclick={onClose}>Close</button>
  </footer>
</div>

<style>
  .backdrop {
    position: fixed; inset: 0;
    background: rgba(0,0,0,0.45);
    backdrop-filter: blur(2px);
    z-index: 80;
  }

  .modal {
    position: fixed;
    top: 50%; left: 50%;
    transform: translate(-50%, -50%);
    width: min(520px, 96vw);
    background: white;
    border-radius: 20px;
    box-shadow: 0 24px 64px rgba(0,0,0,0.18);
    z-index: 81;
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }

  .modal-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    padding: 20px 22px 16px;
    border-bottom: 1px solid var(--color-stroke-sand, #e5e7eb);
  }
  .modal-head-left { display: flex; flex-direction: column; gap: 2px; }
  .kicker {
    font-size: 10px; font-weight: 900; text-transform: uppercase;
    letter-spacing: 0.1em; color: var(--color-text-pebble, #6b7280);
  }
  .modal-title {
    margin: 0;
    font-size: 17px; font-weight: 900; letter-spacing: -0.02em;
    color: var(--color-text-ink, #1a1a1a);
  }
  .close-btn {
    background: none; border: none; cursor: pointer; padding: 4px;
    color: var(--color-text-pebble, #6b7280); border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    transition: background 0.13s;
  }
  .close-btn:hover { background: var(--color-field-mist, #f3f4f6); }

  .modal-body {
    padding: 18px 22px;
    display: flex;
    flex-direction: column;
    gap: 12px;
    overflow-y: auto;
    max-height: 60vh;
  }

  .detail-row {
    display: flex;
    align-items: center;
    gap: 12px;
  }
  .detail-label {
    width: 120px;
    flex-shrink: 0;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble, #6b7280);
  }
  .detail-value {
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-ink, #1a1a1a);
  }
  .mono { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; }

  .status-pill {
    display: inline-flex;
    align-items: center;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.03em;
  }

  .error-box {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-radius: 10px;
    padding: 10px 14px;
    font-size: 12px;
    font-weight: 600;
    color: #b91c1c;
    line-height: 1.5;
  }

  .raw-toggle {
    display: flex;
    align-items: center;
    gap: 6px;
    background: none;
    border: none;
    cursor: pointer;
    font-family: inherit;
    font-size: 11px;
    font-weight: 800;
    color: var(--color-text-pebble, #6b7280);
    padding: 0;
    transition: color 0.13s;
  }
  .raw-toggle:hover { color: var(--color-text-ink, #1a1a1a); }

  .raw-payload {
    background: var(--color-field-mist, #f8f7f4);
    border: 1px solid var(--color-stroke-sand, #e5e7eb);
    border-radius: 10px;
    padding: 12px;
    font-family: ui-monospace, Menlo, Consolas, monospace;
    font-size: 11px;
    color: var(--color-text-ink, #1a1a1a);
    overflow-x: auto;
    white-space: pre-wrap;
    word-break: break-all;
    margin: 0;
  }

  .modal-foot {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 14px 22px;
    border-top: 1px solid var(--color-stroke-sand, #e5e7eb);
    background: #fafafa;
  }

  .btn-primary {
    padding: 8px 18px;
    background: #e34234;
    color: white;
    border: none;
    border-radius: 10px;
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: background 0.13s;
  }
  .btn-primary:hover:not(:disabled) { background: #cf3a2e; }
  .btn-primary:disabled { opacity: 0.55; cursor: not-allowed; }

  .btn-ghost {
    padding: 8px 14px;
    background: none;
    border: none;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    color: var(--color-text-pebble, #6b7280);
    cursor: pointer;
    border-radius: 8px;
    transition: background 0.13s, color 0.13s;
  }
  .btn-ghost:hover:not(:disabled) {
    background: var(--color-field-mist, #f3f4f6);
    color: var(--color-text-ink, #1a1a1a);
  }
  .btn-ghost:disabled { opacity: 0.45; cursor: not-allowed; }

  .btn-outline {
    padding: 8px 18px;
    background: white;
    border: 1px solid var(--color-stroke-sand, #e5e7eb);
    border-radius: 10px;
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    color: var(--color-text-ink, #1a1a1a);
    transition: border-color 0.13s;
  }
  .btn-outline:hover { border-color: #9ca3af; }
</style>
