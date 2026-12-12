/**
 * Cross-page / cross-tab event bus for offline repository mutations.
 *
 * Why:
 *   - When the cashier creates / pays / transitions an order offline,
 *     other open pages (/table-orders, /orders, /kds, /point-of-sale/history)
 *     have no way of knowing that Dexie just changed unless they refetch.
 *   - Online, the server echoes via Reverb/WebSocket; offline, there is no
 *     network, so we broadcast locally instead.
 *
 * Mechanism:
 *   - An in-memory svelte `writable` carries the latest event for the
 *     current tab. Pages subscribe and react to each new event.
 *   - A `BroadcastChannel('dd_offline_mutations')` mirrors events across
 *     tabs in the same origin (same branch, same device).
 *   - Both channels are best-effort. Pages should treat an event as a cue
 *     to refetch from Dexie via the existing api/interceptor pipeline —
 *     never as a source of truth for the payload itself.
 */

import { writable } from 'svelte/store';
import { browser } from '$app/environment';

import { publishOfflineMutationToLanIfAvailable } from '$lib/lan/offline-mutation-bridge';

export type OfflineMutationKind =
  | 'order.create'
  | 'order.transition'
  | 'order.advance'
  | 'order.cancel'
  | 'order.void'
  | 'payment.cash'
  | 'payment.refund'
  | 'table_session.ensure'
  | 'table_session.end';

export interface OfflineMutationEvent {
  kind: OfflineMutationKind;
  /** UUID of the primary entity touched (order / payment / table / session). */
  entity_uuid: string;
  /** Branch scope — subscribers filter by this. */
  branch_id: string;
  /** Table id if the mutation affects table occupancy. */
  table_id?: string | null;
  /** Server-shaped status if the mutation advanced order state. */
  status?: string | null;
  /** Origin tag for diagnostics / cycle-prevention. */
  origin: 'local' | 'broadcast';
  /** Millisecond timestamp; lets subscribers debounce cheaply. */
  at: number;
}

const BROADCAST_NAME = 'dd_offline_mutations';

let channel: BroadcastChannel | null = null;
if (browser && typeof BroadcastChannel !== 'undefined') {
  try {
    channel = new BroadcastChannel(BROADCAST_NAME);
  } catch {
    channel = null;
  }
}

/**
 * Emitted events for reactive consumers in the current tab. Holds only the
 * last event — subscribers should react to each update rather than querying
 * the store retroactively.
 */
export const offlineMutationBus = writable<OfflineMutationEvent | null>(null);

if (channel) {
  channel.addEventListener('message', (e: MessageEvent<OfflineMutationEvent>) => {
    if (!e.data || typeof e.data !== 'object') return;
    offlineMutationBus.set({ ...e.data, origin: 'broadcast' });
  });
}

/** Apply a peer LAN fan-out without re-broadcasting (avoids loops). */
export function notifyOfflineMutationFromLan(
  data: Pick<OfflineMutationEvent, 'kind' | 'entity_uuid' | 'branch_id' | 'table_id' | 'status'>,
): void {
  offlineMutationBus.set({
    ...data,
    origin: 'broadcast',
    at: Date.now(),
  });
}

/**
 * Announce an offline mutation. Called by the offline repos immediately
 * after committing a Dexie transaction. Never throws.
 */
export function emitOfflineMutation(
  input: Omit<OfflineMutationEvent, 'origin' | 'at'>,
): void {
  if (!browser) return;
  const evt: OfflineMutationEvent = {
    ...input,
    origin: 'local',
    at: Date.now(),
  };
  try {
    offlineMutationBus.set(evt);
  } catch {
    // svelte store operations should not throw; defensive no-op.
  }
  if (channel) {
    try {
      channel.postMessage(evt);
    } catch {
      // BroadcastChannel rejects non-serialisable messages. Our event is
      // plain JSON, so this only happens during teardown — safe to ignore.
    }
  }
  publishOfflineMutationToLanIfAvailable(evt);
}
