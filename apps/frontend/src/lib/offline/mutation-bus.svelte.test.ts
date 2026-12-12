/**
 * Client-env tests for the offline mutation bus. We only exercise the
 * in-process Svelte store surface — the cross-tab BroadcastChannel side
 * is an opportunistic mirror and may or may not exist depending on the
 * test runner, so we don't assert on it here.
 */

import { describe, it, expect } from 'vitest';
import { get } from 'svelte/store';

import {
  emitOfflineMutation,
  offlineMutationBus,
  type OfflineMutationEvent,
} from './mutation-bus';

function capture() {
  const log: OfflineMutationEvent[] = [];
  const unsub = offlineMutationBus.subscribe((evt) => {
    if (evt) log.push(evt);
  });
  return { log, unsub };
}

describe('offline mutation bus', () => {
  it('publishes emitted events to current-tab subscribers', () => {
    const { log, unsub } = capture();
    try {
      emitOfflineMutation({
        kind: 'payment.cash',
        entity_uuid: 'order-1',
        branch_id: 'branch-1',
      });
      const last = log[log.length - 1];
      expect(last.kind).toBe('payment.cash');
      expect(last.entity_uuid).toBe('order-1');
      expect(last.branch_id).toBe('branch-1');
      expect(last.origin).toBe('local');
      expect(typeof last.at).toBe('number');
    } finally {
      unsub();
    }
  });

  it('carries optional table_id for table-aware events', () => {
    emitOfflineMutation({
      kind: 'order.create',
      entity_uuid: 'order-2',
      branch_id: 'branch-1',
      table_id: 'tbl-42',
      status: 'received',
    });
    const evt = get(offlineMutationBus);
    expect(evt?.table_id).toBe('tbl-42');
    expect(evt?.status).toBe('received');
  });

  it('sets origin="local" for direct emissions', () => {
    emitOfflineMutation({
      kind: 'table_session.end',
      entity_uuid: 'tbl-7',
      branch_id: 'branch-1',
      table_id: 'tbl-7',
    });
    const evt = get(offlineMutationBus);
    expect(evt?.origin).toBe('local');
  });
});
