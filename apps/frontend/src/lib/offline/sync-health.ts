/**
 * Sync health store (Fix 15).
 *
 * Provides a reactive Svelte store that the SyncStatusBar (and any other UI)
 * can subscribe to. Values are refreshed:
 *   - On demand via refreshSyncHealth()
 *   - After every successful push / pull cycle (called from sync-lifecycle)
 *   - On a 5-minute timer wired in +layout.svelte
 */

import { writable, derived, get } from 'svelte/store';
import { db, META_KEYS } from './db';
import type { SyncState } from './db';
import { APP_CONFIG } from '$lib/config/app.config';

export interface SyncHealth {
  syncState:        SyncState;
  outboxCount:      number;
  deadLetterCount:  number;
  lastPullAt:       number | null;   // epoch ms
  lastPushAt:       number | null;   // epoch ms
  lastBootstrapAt:  number | null;
  /** Browser `navigator.onLine` — physical link/Wi‑Fi, not API liveness. */
  isOnline:         boolean;
  /** Last `/v1/sync/health` result: false after network/5xx until a probe succeeds. */
  serverReachable:  boolean;
  hasDeadLetters:   boolean;
  hasPendingOps:    boolean;
}

const DEFAULT: SyncHealth = {
  syncState:        'uninitialized',
  outboxCount:      0,
  deadLetterCount:  0,
  lastPullAt:       null,
  lastPushAt:       null,
  lastBootstrapAt:  null,
  isOnline:         true,
  serverReachable:  true,
  hasDeadLetters:   false,
  hasPendingOps:    false,
};

export const syncHealth = writable<SyncHealth>({ ...DEFAULT });

/** Human-readable label for the current sync state. */
export const syncStateLabel = derived(syncHealth, ($h) => {
  if (!$h.isOnline || !$h.serverReachable) return 'Offline';
  switch ($h.syncState) {
    case 'uninitialized': return 'Not synced';
    case 'syncing':       return 'Syncing…';
    case 'ready':         return 'Up to date';
    case 'stale':         return 'Stale';
    default:              return 'Unknown';
  }
});

/** True when the app should use offline-first behaviour (no live API). */
export const effectiveOffline = derived(
  syncHealth,
  ($h) => !$h.isOnline || !$h.serverReachable,
);

/** True when user attention is needed (dead letters or stuck outbox). */
export const needsAttention = derived(syncHealth, ($h) =>
  $h.hasDeadLetters || ($h.outboxCount > 0 && (!$h.isOnline || !$h.serverReachable))
);

/** Use from non-Svelte modules (e.g. `api.ts`). */
export function isEffectiveOffline(): boolean {
  if (typeof navigator !== 'undefined' && !navigator.onLine) return true;
  return get(syncHealth).serverReachable === false;
}

/**
 * Browser has no network link. Unlike `isEffectiveOffline()`, this ignores the
 * sync health probe so staff-initiated actions (e.g. clearing a table) still
 * hit the live API when Wi‑Fi/cellular is up even if `/v1/sync/health` failed.
 */
export function isBrowserOffline(): boolean {
  return typeof navigator !== 'undefined' && navigator.onLine === false;
}

export async function refreshSyncHealth(): Promise<void> {
  const [
    syncStateRow,
    lastPullRow,
    lastPushRow,
    lastBootstrapRow,
    outboxCount,
    deadLetterCount,
  ] = await Promise.all([
    db.meta.get(META_KEYS.SYNC_STATE),
    db.meta.get(META_KEYS.LAST_PULL),
    db.meta.get(META_KEYS.LAST_PUSH),
    db.meta.get(META_KEYS.LAST_BOOTSTRAP),
    db.outbox.where('status').anyOf(['pending', 'inflight', 'failed']).count(),
    db.dead_letter.count(),
  ]);

  const isOnline = typeof navigator !== 'undefined' ? navigator.onLine : true;

  syncHealth.update((prev) => ({
    syncState:       (syncStateRow?.value as SyncState) ?? 'uninitialized',
    outboxCount,
    deadLetterCount,
    lastPullAt:      lastPullRow       ? (lastPullRow.value as number)      : null,
    lastPushAt:      lastPushRow       ? (lastPushRow.value as number)      : null,
    lastBootstrapAt: lastBootstrapRow  ? (lastBootstrapRow.value as number) : null,
    isOnline,
    serverReachable: prev.serverReachable,
    hasDeadLetters:  deadLetterCount > 0,
    hasPendingOps:   outboxCount > 0,
  }));
}

/** Patch only the browser online flag (called from navigator event listeners). */
export function setOnlineStatus(online: boolean): void {
  syncHealth.update((h) => ({ ...h, isOnline: online }));
}

/**
 * Poll the server health endpoint and update the store.
 * Best-effort — never throws.
 */
let lastServerReachable: boolean | null = null;

export async function checkServerHealth(): Promise<void> {
  try {
    const token    = typeof localStorage !== 'undefined' ? localStorage.getItem('dd_token') : null;
    const branchId = typeof localStorage !== 'undefined' ? localStorage.getItem('dd_active_branch_id') : null;

    const headers: Record<string, string> = { Accept: 'application/json' };
    if (token)    headers['Authorization'] = `Bearer ${token}`;
    if (branchId) headers['X-Branch-ID']   = branchId;

    const url = `${APP_CONFIG.apiBaseUrl}/v1/sync/health`;
    const res = await fetch(url, { headers });
    if (res.ok) {
      const browserOn = typeof navigator !== 'undefined' ? navigator.onLine : true;
      const recovered = lastServerReachable === false;
      lastServerReachable = true;
      syncHealth.update((h) => ({ ...h, serverReachable: true, isOnline: browserOn }));
      if (recovered) {
        queueMicrotask(() => {
          import('./sync/engine')
            .then((m) => m.triggerDrain('health:recovered'))
            .catch(() => undefined);
        });
      }
    } else {
      lastServerReachable = false;
      syncHealth.update((h) => ({ ...h, serverReachable: false }));
    }
  } catch {
    lastServerReachable = false;
    syncHealth.update((h) => ({ ...h, serverReachable: false }));
  }
}
