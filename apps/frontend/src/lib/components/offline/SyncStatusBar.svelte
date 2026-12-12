<!--
  SyncStatusBar — detailed sync health panel for settings / admin drawers.

  Shows: sync state, outbox count, dead letter count, last pull/push timestamps,
  and action buttons to manually trigger a sync or clear dead letters.

  Uses syncHealth store from sync-health.ts (refreshed every 5 min by layout).
-->
<script lang="ts">
  import { onMount } from 'svelte';
  import { get } from 'svelte/store';
  import { syncHealth, syncStateLabel, needsAttention, refreshSyncHealth, effectiveOffline } from '$lib/offline/sync-health';
  import { pushToServer } from '$lib/offline/sync-lifecycle';
  import { activeBranchId } from '$lib/stores/branch.store';
  import { db } from '$lib/offline/db';

  let syncing = $state(false);
  let clearing = $state(false);

  async function manualSync() {
    const branchId = get(activeBranchId);
    if (!branchId) return;
    syncing = true;
    try {
      await pushToServer(branchId);
      await refreshSyncHealth();
    } finally {
      syncing = false;
    }
  }

  async function clearDeadLetters() {
    clearing = true;
    try {
      await db.dead_letter.clear();
      await refreshSyncHealth();
    } finally {
      clearing = false;
    }
  }

  onMount(() => {
    refreshSyncHealth();
  });

  function formatTs(ms: number | null): string {
    if (!ms) return 'Never';
    const d = new Date(ms);
    const diff = Date.now() - ms;
    if (diff < 60_000) return 'Just now';
    if (diff < 3_600_000) return `${Math.floor(diff / 60_000)}m ago`;
    return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }
</script>

<div class="ssb" class:ssb-attention={$needsAttention}>
  <div class="ssb-header">
    <span class="ssb-dot ssb-dot-{$syncHealth.syncState}" aria-hidden="true"></span>
    <span class="ssb-state">{$syncStateLabel}</span>
    {#if $effectiveOffline}
      <span class="ssb-pill ssb-pill-offline">No server</span>
    {:else if !$syncHealth.isOnline}
      <span class="ssb-pill ssb-pill-offline">Offline</span>
    {/if}
  </div>

  <dl class="ssb-grid">
    <dt>Queued ops</dt>
    <dd class:ssb-warn={$syncHealth.hasPendingOps}>{$syncHealth.outboxCount}</dd>

    <dt>Dead letters</dt>
    <dd class:ssb-danger={$syncHealth.hasDeadLetters}>{$syncHealth.deadLetterCount}</dd>

    <dt>Last pull</dt>
    <dd>{formatTs($syncHealth.lastPullAt)}</dd>

    <dt>Last push</dt>
    <dd>{formatTs($syncHealth.lastPushAt)}</dd>
  </dl>

  <div class="ssb-actions">
    <button
      class="ssb-btn ssb-btn-primary"
      onclick={manualSync}
      disabled={syncing || $effectiveOffline}
      title={$effectiveOffline ? 'Reconnect to sync.' : ''}
    >
      {#if syncing}Syncing…{:else}Sync now{/if}
    </button>

    {#if $syncHealth.hasDeadLetters}
      <button
        class="ssb-btn ssb-btn-danger"
        onclick={clearDeadLetters}
        disabled={clearing}
      >
        {#if clearing}Clearing…{:else}Clear dead letters{/if}
      </button>
    {/if}
  </div>
</div>

<style>
  .ssb {
    background: #f9fafb;
    border: 1px solid #e5e7eb;
    border-radius: 10px;
    padding: 14px 16px;
    font-size: 13px;
    color: #374151;
  }
  .ssb-attention {
    border-color: #fbbf24;
    background: #fffbeb;
  }

  .ssb-header {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
    font-weight: 600;
    font-size: 14px;
  }

  .ssb-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    flex-shrink: 0;
  }
  .ssb-dot-uninitialized { background: #9ca3af; }
  .ssb-dot-syncing       { background: #3b82f6; animation: pulse 1.2s ease-in-out infinite; }
  .ssb-dot-ready         { background: #16a34a; }
  .ssb-dot-stale         { background: #f59e0b; }

  .ssb-pill {
    font-size: 11px;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 999px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .ssb-pill-offline { background: #fee2e2; color: #b91c1c; }

  .ssb-grid {
    display: grid;
    grid-template-columns: auto 1fr;
    column-gap: 16px;
    row-gap: 4px;
    margin: 0 0 14px;
  }
  dt { color: #6b7280; }
  dd { margin: 0; font-variant-numeric: tabular-nums; }
  .ssb-warn   { color: #d97706; font-weight: 600; }
  .ssb-danger { color: #dc2626; font-weight: 600; }

  .ssb-actions { display: flex; gap: 8px; flex-wrap: wrap; }
  .ssb-btn {
    padding: 6px 14px;
    border-radius: 6px;
    border: 1px solid transparent;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    font-family: inherit;
    transition: opacity 0.15s;
  }
  .ssb-btn:disabled { opacity: 0.5; cursor: not-allowed; }
  .ssb-btn-primary { background: #1d4ed8; color: #fff; }
  .ssb-btn-primary:hover:not(:disabled) { background: #1e40af; }
  .ssb-btn-danger  { background: #dc2626; color: #fff; }
  .ssb-btn-danger:hover:not(:disabled)  { background: #b91c1c; }

  @keyframes pulse {
    0%, 100% { transform: scale(1); opacity: 1; }
    50%       { transform: scale(1.35); opacity: 0.6; }
  }
</style>
