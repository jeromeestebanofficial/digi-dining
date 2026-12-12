import { get } from 'svelte/store';

import { outboxDrainActive } from '$lib/offline/sync/engine';

export function getOutboxDraining(): boolean {
  return get(outboxDrainActive);
}

/** Kitchen queue progression for monotonic echo / lifecycle merge guards. */
export function kitchenLifecycleRank(status: string | null | undefined): number | null {
  const s = (status ?? '').toLowerCase();
  switch (s) {
    case 'received':
      return 0;
    case 'preparing':
      return 1;
    case 'ready':
      return 2;
    case 'served':
      return 3;
    case 'canceled':
    case 'voided':
      return 100;
    default:
      return null;
  }
}

/**
 * Ignore Reverb / stale echoes that would regress the visible kitchen step or
 * duplicate an older snapshot (same status, not newer version).
 */
export function shouldIgnoreStaleLifecycle(
  prev: { status?: string | null; version?: number | string | null } | null | undefined,
  incoming: { status?: string | null; version?: number | string | null },
): boolean {
  if (!prev) return false;

  const ps = String(prev.status ?? '').toLowerCase();
  const is = String(incoming.status ?? '').toLowerCase();
  if (ps === is) {
    const pv = Number(prev.version ?? 0);
    const iv = Number(incoming.version ?? 0);
    return iv <= pv;
  }

  const rp = kitchenLifecycleRank(prev.status);
  const ri = kitchenLifecycleRank(incoming.status);
  if (rp === null || ri === null) return false;

  // Local already left the active pipeline — ignore lagging pipeline echoes.
  if ((rp === 3 || rp >= 100) && ri <= 2) return true;

  // Accept terminal transitions from the pipeline.
  if (ri >= 100 || ri === 3) return false;

  if (ri < rp && rp <= 2 && ri <= 2) return true;

  return false;
}
