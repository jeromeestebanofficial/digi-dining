<!--
  OfflineStatusBadge — single-glance sync indicator for the app shell.

  Displays one of three states:
    - "Online" with a tiny green dot when navigator.onLine and zero outbox rows
    - "Syncing N…" with a pulsing amber dot while pending or inflight ops exist
    - "Offline (N queued)" with a red dot when navigator.onLine is false

  Clicking the badge opens the AuditDrawer with a list of recent ops + audit
  rows so managers can see exactly what's queued and what failed.

  Live data comes from Dexie via Dexie's `liveQuery` helper, wrapped in
  Svelte's readable store contract.
-->
<script lang="ts">
  import { liveQuery } from 'dexie';
  import { goto } from '$app/navigation';

  import { db } from '$lib/offline/db';
  import { conflictToasts } from '$lib/offline/sync/conflicts';
  import { triggerDrain } from '$lib/offline/sync/engine';
  import { syncHealth } from '$lib/offline/sync-health';

  const counters = liveQuery(async () => {
    const [pending, inflight, failed, conflict] = await Promise.all([
      db.outbox.where('status').equals('pending').count(),
      db.outbox.where('status').equals('inflight').count(),
      db.outbox.where('status').equals('failed').count(),
      db.outbox.where('status').equals('conflict').count(),
    ]);
    return { pending, inflight, failed, conflict };
  });

  function statusLabel(c: { pending: number; inflight: number; failed: number; conflict: number } | undefined, h: { isOnline: boolean; serverReachable: boolean }): string {
    const offline = !h.isOnline || !h.serverReachable;
    if (offline) {
      const queued = (c?.pending ?? 0) + (c?.inflight ?? 0);
      return queued > 0 ? `Offline (${queued} queued)` : 'Offline';
    }
    if (!c) return 'Online';
    const inflightOrPending = c.pending + c.inflight;
    if (inflightOrPending > 0) return `Syncing ${inflightOrPending}…`;
    if (c.failed > 0 || c.conflict > 0) return `${c.failed + c.conflict} need review`;
    return 'Online';
  }

  function statusKind(c: { pending: number; inflight: number; failed: number; conflict: number } | undefined, h: { isOnline: boolean; serverReachable: boolean }): 'ok' | 'busy' | 'attn' | 'off' {
    const offline = !h.isOnline || !h.serverReachable;
    if (offline) return 'off';
    if (!c) return 'ok';
    if (c.failed > 0 || c.conflict > 0) return 'attn';
    if (c.pending > 0 || c.inflight > 0) return 'busy';
    return 'ok';
  }

  function handleClick() {
    triggerDrain('badge:click');
    goto('/sync-activity');
  }
</script>

<button
  type="button"
  class="osb osb-{statusKind($counters, $syncHealth)}"
  onclick={handleClick}
  aria-label={statusLabel($counters, $syncHealth)}
  title={statusLabel($counters, $syncHealth)}
>
  <span class="dot" aria-hidden="true"></span>
  <span class="label">{statusLabel($counters, $syncHealth)}</span>
</button>

{#if $conflictToasts.length > 0}
  <div class="osb-toasts" role="status" aria-live="polite">
    {#each $conflictToasts as toast (toast.id)}
      <div class="osb-toast osb-toast-{toast.kind}">{toast.text}</div>
    {/each}
  </div>
{/if}

<style>
  .osb {
    position: fixed;
    right: 12px;
    bottom: 12px;
    z-index: 60;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 12px;
    border-radius: 999px;
    border: 1px solid rgba(0, 0, 0, 0.08);
    background: #fff;
    color: #1a1a1a;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.08);
    font-family: inherit;
  }
  .osb:hover { background: #fafafa; }
  .dot { width: 8px; height: 8px; border-radius: 999px; background: #999; display: inline-block; }
  .osb-ok    .dot { background: #16a34a; }
  .osb-busy  .dot { background: #f59e0b; animation: pulse 1.2s ease-in-out infinite; }
  .osb-attn  .dot { background: #dc2626; }
  .osb-off   .dot { background: #6b7280; }
  .osb-attn .label { color: #b91c1c; }
  .osb-off  .label { color: #4b5563; }
  @keyframes pulse {
    0%, 100% { transform: scale(1); opacity: 1; }
    50%      { transform: scale(1.4); opacity: 0.6; }
  }

  .osb-toasts {
    position: fixed;
    right: 12px;
    bottom: 56px;
    z-index: 60;
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-width: 320px;
  }
  .osb-toast {
    background: #fff;
    border: 1px solid rgba(0, 0, 0, 0.08);
    border-left-width: 4px;
    border-radius: 10px;
    padding: 10px 14px;
    font-size: 13px;
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.1);
  }
  .osb-toast-info    { border-left-color: #2563eb; }
  .osb-toast-warning { border-left-color: #d97706; }
  .osb-toast-error   { border-left-color: #dc2626; }
</style>
