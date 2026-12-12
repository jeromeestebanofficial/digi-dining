/**
 * Breaks circular imports between `mutation-bus` and `lan/runtime`.
 * Runtime registers an implementation when LAN coordinator/client starts.
 */

import type { OfflineMutationEvent } from '$lib/offline/mutation-bus';

type Publisher = (evt: OfflineMutationEvent) => void;

let publisher: Publisher | null = null;

export function registerLanOfflineMutationPublisher(fn: Publisher | null): void {
  publisher = fn;
}

export function publishOfflineMutationToLanIfAvailable(evt: OfflineMutationEvent): void {
  publisher?.(evt);
}
