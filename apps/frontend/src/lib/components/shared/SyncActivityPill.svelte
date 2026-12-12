<script lang="ts">
  import { goto } from '$app/navigation';
  import { syncHealth } from '$lib/offline/sync-health';

  export let className = '';
  export let title = 'View sync activity';

  $: pillState = (() => {
    const h = $syncHealth;
    if (!h.isOnline || !h.serverReachable) return { label: 'OFFLINE', kind: 'off' as const };
    if (h.hasDeadLetters || (h.outboxCount > 0 && h.syncState === 'stale')) {
      return { label: `${h.deadLetterCount + h.outboxCount} failed`, kind: 'attn' as const };
    }
    if (h.outboxCount > 0) return { label: `${h.outboxCount} pending`, kind: 'busy' as const };
    return { label: 'LIVE', kind: 'ok' as const };
  })();
</script>

<button
  type="button"
  class={`sync-activity-pill sync-activity-pill--${pillState.kind} ${className}`.trim()}
  on:click={() => goto('/sync-activity')}
  title={title}
  aria-label={`Sync status: ${pillState.label}`}
>
  <span class="sync-activity-pill__dot" aria-hidden="true"></span>
  <span class="sync-activity-pill__label">{pillState.label}</span>
</button>

<style>
  .sync-activity-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border-radius: 999px;
    border: 1px solid transparent;
    padding: 4px 10px;
    min-height: 28px;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    white-space: nowrap;
    background: rgba(16, 185, 129, 0.15);
    border-color: rgba(16, 185, 129, 0.28);
    color: #86efac;
    cursor: pointer;
    font-family: inherit;
    transition: opacity 0.15s ease;
    touch-action: manipulation;
  }

  .sync-activity-pill:hover {
    opacity: 0.85;
  }

  .sync-activity-pill__dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #4ade80;
    flex-shrink: 0;
    animation: sync-activity-pill-pulse 2s infinite;
  }

  .sync-activity-pill--busy {
    background: rgba(245, 158, 11, 0.15);
    border-color: rgba(245, 158, 11, 0.35);
    color: #fcd34d;
  }

  .sync-activity-pill--busy .sync-activity-pill__dot {
    background: #f59e0b;
  }

  .sync-activity-pill--attn {
    background: rgba(220, 38, 38, 0.15);
    border-color: rgba(220, 38, 38, 0.35);
    color: #fca5a5;
  }

  .sync-activity-pill--attn .sync-activity-pill__dot {
    background: #ef4444;
    animation: none;
  }

  .sync-activity-pill--off {
    background: rgba(107, 114, 128, 0.15);
    border-color: rgba(107, 114, 128, 0.35);
    color: #d1d5db;
  }

  .sync-activity-pill--off .sync-activity-pill__dot {
    background: #9ca3af;
    animation: none;
  }

  @keyframes sync-activity-pill-pulse {
    0%,
    100% {
      transform: scale(1);
      opacity: 1;
    }
    50% {
      transform: scale(1.3);
      opacity: 0.6;
    }
  }
</style>
