// @vitest-environment jsdom
//
// Chaos tests for the sync engine.
//
// These exercise the engine against a real Dexie instance backed by
// fake-indexeddb so we get the actual transaction semantics, query chains,
// and `liveQuery` behaviour — not a hand-rolled mock that drifts from reality.
//
// Scenarios covered:
//   1. Network drop mid-drain — first op succeeds, second throws; remaining
//      ops stay in the outbox with incremented attempt count and a future
//      next_attempt_at.
//   2. Concurrent drain (no Web Locks fallback) — a second drainOnce() while
//      one is in-flight returns immediately with `{ processed: 0 }`.
//   3. 4xx / version conflict → `reconcileConflict` (server wins).
//   4. Cloud → LAN fallback — cloud throws, LAN client connected; engine
//      routes the op through LAN and succeeds.
//   5. Double coordinator — two LAN clients both connected; the engine uses
//      whichever was registered last via `setLanClient`.
//   6. FIFO causality — `causal_after` blocks a successor op until the
//      predecessor resolves.
//   7. Backoff cap — after MAX_ATTEMPTS failures, the op transitions to
//      `failed` and stops being retried.

import 'fake-indexeddb/auto';

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('$app/environment', () => ({ browser: true }));
vi.mock('$lib/config/app.config', () => ({
  APP_CONFIG: { apiBaseUrl: 'https://api.test' },
}));
vi.mock('$lib/offline/sync-health', async () => {
  const { writable } = await import('svelte/store');
  return {
    syncHealth: writable({ serverReachable: true, isOnline: true }),
    effectiveOffline: writable(false),
    isEffectiveOffline: () => false,
  };
});

// Real Dexie instance (uses fake-indexeddb when running in node-jsdom).
import { db, type OutboxOp } from '$lib/offline/db';
import { drainOnce, triggerDrain } from './engine';
import { setLanClient } from './transport';
import { MAX_ATTEMPTS } from './backoff';
import type { LanClient } from '$lib/lan/client';

/* ────────────────────────────────────────────────────────────────────────── */
/* Helpers                                                                    */
/* ────────────────────────────────────────────────────────────────────────── */

let opSeq = 0;
function makeOp(overrides: Partial<OutboxOp> = {}): OutboxOp {
  opSeq += 1;
  const id = opSeq;
  return {
    op_id: `op-${id}`,
    entity: 'order',
    entity_uuid: `entity-${id}`,
    method: 'POST',
    path: '/v1/orders',
    body: { name: 'test' },
    expected_version: null,
    branch_id: 'branch-1',
    tenant_id: 'tenant-1',
    created_at: Date.now(),
    attempts: 0,
    next_attempt_at: Date.now() - 1, // due now
    status: 'pending',
    ...overrides,
  };
}

async function enqueue(op: OutboxOp): Promise<number> {
  return (await db.outbox.add(op)) as number;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Setup / teardown                                                           */
/* ────────────────────────────────────────────────────────────────────────── */

beforeEach(async () => {
  // Wipe outbox + audit between tests so state is fresh.
  await db.outbox.clear();
  await db.audit.clear();
  await db.orders.clear();
  await db.payments.clear();
  await db.table_sessions.clear();
  await db.inventory_catalog.clear();
  await db.inventory_items.clear();
  await db.inventory_lots.clear();
  await db.stock_movements.clear();
  await db.stock_alerts.clear();
  await db.suppliers.clear();
  await db.purchase_orders.clear();
  await db.purchase_order_lines.clear();

  Object.defineProperty(navigator, 'onLine', { value: true, writable: true, configurable: true });
  setLanClient(null);
  opSeq = 0;
});

afterEach(() => {
  vi.restoreAllMocks();
});

/* ────────────────────────────────────────────────────────────────────────── */
/* Tests                                                                      */
/* ────────────────────────────────────────────────────────────────────────── */

describe('chaos: network drop mid-drain', () => {
  it('succeeds the first op and reschedules the failed second op with backoff', async () => {
    await enqueue(makeOp());
    await enqueue(makeOp());

    let calls = 0;
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => {
      calls += 1;
      if (calls === 1) {
        return new Response(JSON.stringify({ data: { id: 'entity-1', branch_id: 'b' } }), { status: 201 });
      }
      throw new TypeError('Failed to fetch');
    });

    const result = await drainOnce({ maxOps: 10 });

    expect(result.processed).toBe(2);
    expect(result.succeeded).toBe(1);
    expect(result.failed).toBe(1);

    // Survivor: op_id 'op-2' is back to pending with attempts=1 and a future
    // next_attempt_at.
    const remaining = await db.outbox.toArray();
    expect(remaining).toHaveLength(1);
    expect(remaining[0].op_id).toBe('op-2');
    expect(remaining[0].status).toBe('pending');
    expect(remaining[0].attempts).toBe(1);
    expect(remaining[0].next_attempt_at).toBeGreaterThan(Date.now());
  });
});

describe('chaos: offline + no LAN', () => {
  it('skips draining entirely and does not call fetch', async () => {
    await enqueue(makeOp());

    Object.defineProperty(navigator, 'onLine', { value: false, configurable: true });
    const fetchSpy = vi.spyOn(globalThis, 'fetch');

    const result = await drainOnce();

    expect(result.processed).toBe(0);
    expect(fetchSpy).not.toHaveBeenCalled();
    // Op is untouched.
    expect((await db.outbox.toArray())[0].attempts).toBe(0);
  });
});

describe('chaos: 4xx → fatal path (dead-letter, keep local)', () => {
  it('dead-letters a 422 so the offline action is NOT silently lost', async () => {
    // Pre-seed an optimistic order row (the local cache the user created).
    const orderId = 'entity-1';
    await db.orders.put({
      uuid: orderId,
      branch_id: 'branch-1',
      payload: { id: orderId, branch_id: 'branch-1', status: 'preparing' },
      version: 3,
      updated_at: Date.now(),
      dirty: true,
    });
    await enqueue(makeOp({ method: 'POST', entity: 'order', entity_uuid: orderId }));

    vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      new Response(
        JSON.stringify({ error_code: 'validation_failed', message: 'Invalid status transition.' }),
        { status: 422 },
      ),
    );

    const result = await drainOnce({ maxOps: 1 });

    expect(result.failed).toBe(1);
    // Op is preserved as `failed` so the user can inspect + re-submit from
    // the audit drawer — it MUST NOT disappear silently.
    const remaining = await db.outbox.toArray();
    expect(remaining).toHaveLength(1);
    expect(remaining[0].status).toBe('failed');
    expect(remaining[0].last_error).toContain('422');

    // Local optimistic state is preserved so the cashier doesn't see the
    // order "revert" just because the server rejected the replay.
    const cached = await db.orders.get(orderId);
    expect((cached?.payload as { status?: string })?.status).toBe('preparing');

    const audit = await db.audit.toArray();
    expect(audit.some((a) => a.action === 'sync.op.fatal')).toBe(true);
  });
});

describe('chaos: 409 version conflict', () => {
  it('reconciles with the server entity and removes the op', async () => {
    await enqueue(makeOp({ method: 'PATCH', entity: 'order', entity_uuid: 'order-abc' }));

    const serverEntity = { id: 'order-abc', branch_id: 'b', version: 5, status: 'ready' };
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      new Response(JSON.stringify({ error_code: 'version_conflict', current: serverEntity }), { status: 409 }),
    );

    await drainOnce({ maxOps: 1 });

    expect(await db.outbox.count()).toBe(0);
    // Cached order is updated to server's version.
    const cached = await db.orders.get('order-abc');
    expect(cached?.version).toBe(5);
  });
});

describe('chaos: cloud → LAN fallback', () => {
  it('retries via LAN when cloud throws a network error', async () => {
    await enqueue(makeOp());

    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'));

    const lanSendOp = vi.fn().mockResolvedValue({
      kind: 'success',
      body: { data: { id: 'entity-1', branch_id: 'b' } },
    });
    setLanClient({ connected: true, sendOp: lanSendOp } as unknown as LanClient);

    const result = await drainOnce({ maxOps: 1 });

    expect(lanSendOp).toHaveBeenCalledWith(expect.objectContaining({ op_id: 'op-1' }));
    expect(result.succeeded).toBe(1);
    expect(await db.outbox.count()).toBe(0);
  });

  it('falls back to outbox backoff when both cloud and LAN are transient', async () => {
    await enqueue(makeOp());

    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'));

    const lanSendOp = vi.fn().mockResolvedValue({ kind: 'transient', message: 'LAN timeout' });
    setLanClient({ connected: true, sendOp: lanSendOp } as unknown as LanClient);

    const result = await drainOnce({ maxOps: 1 });

    expect(result.failed).toBe(1);
    const op = await db.outbox.toArray();
    expect(op).toHaveLength(1);
    expect(op[0].attempts).toBe(1);
    expect(op[0].next_attempt_at).toBeGreaterThan(Date.now());
  });
});

describe('chaos: double coordinator', () => {
  it('routes through the LAST coordinator registered via setLanClient', async () => {
    await enqueue(makeOp());

    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'));

    const oldClient = {
      connected: true,
      sendOp: vi.fn().mockResolvedValue({ kind: 'success', body: { data: { id: 'entity-1', branch_id: 'b' } } }),
    };
    const newClient = {
      connected: true,
      sendOp: vi.fn().mockResolvedValue({ kind: 'success', body: { data: { id: 'entity-1', branch_id: 'b' } } }),
    };

    setLanClient(oldClient as unknown as LanClient);
    setLanClient(newClient as unknown as LanClient);

    await drainOnce({ maxOps: 1 });

    expect(newClient.sendOp).toHaveBeenCalledTimes(1);
    expect(oldClient.sendOp).not.toHaveBeenCalled();
  });
});

describe('chaos: drain priority (order before payment)', () => {
  it('runs POST /v1/orders before payment even when payment row has a lower id', async () => {
    const orderUuid = '00000000-0000-4000-8000-0000000000aa';
    await enqueue(
      makeOp({
        op_id: 'pay-first',
        entity: 'payment',
        entity_uuid: 'pay-uuid-1',
        method: 'POST',
        path: '/v1/payments/cash',
        body: { order_id: orderUuid, branch_id: 'branch-1' },
      }),
    );
    await enqueue(
      makeOp({
        op_id: 'ord-second',
        entity: 'order',
        entity_uuid: orderUuid,
        method: 'POST',
        path: '/v1/orders',
        body: { client_uuid: orderUuid },
      }),
    );

    const paths: string[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const u = typeof input === 'string' ? input : String((input as Request).url);
      paths.push(u);
      if (u.includes('/v1/orders')) {
        return new Response(JSON.stringify({ data: { id: orderUuid, branch_id: 'branch-1' } }), { status: 201 });
      }
      return new Response(JSON.stringify({ data: { id: 'p1', order_id: orderUuid } }), { status: 201 });
    });

    await drainOnce({ maxOps: 2 });

    const main = paths.filter((p) => p.includes('/v1/orders') || p.includes('/v1/payments/cash'));
    expect(main.length).toBeGreaterThanOrEqual(2);
    expect(main[0]).toContain('/v1/orders');
    expect(main[1]).toContain('/v1/payments/cash');
  });
});

describe('chaos: payment 404 deferred when order create still in outbox', () => {
  it('does not attempt payment while POST /v1/orders is still pending (even if not due yet)', async () => {
    const orderUuid = '00000000-0000-4000-8000-0000000000bb';
    await enqueue(
      makeOp({
        op_id: 'ord-backoff',
        entity: 'order',
        entity_uuid: orderUuid,
        method: 'POST',
        path: '/v1/orders',
        body: {},
        next_attempt_at: Date.now() + 3_600_000,
      }),
    );
    await enqueue(
      makeOp({
        op_id: 'pay-retry',
        entity: 'payment',
        entity_uuid: 'pay-uuid-retry',
        method: 'POST',
        path: '/v1/payments/cash',
        body: { order_id: orderUuid },
      }),
    );

    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      new Response(JSON.stringify({ message: 'No query results for model [Order]' }), { status: 404 }),
    );

    const summary = await drainOnce({ maxOps: 1 });
    expect(summary.processed).toBe(0);
    expect(fetchSpy).not.toHaveBeenCalled();

    const pay = await db.outbox.where('op_id').equals('pay-retry').first();
    expect(pay?.status).toBe('pending');
    expect(pay?.attempts).toBe(0);

    const ord = await db.outbox.where('op_id').equals('ord-backoff').first();
    expect(ord?.attempts).toBe(0);
  });

  it('dead-letters payment 404 when no matching pending order create', async () => {
    await enqueue(
      makeOp({
        op_id: 'pay-orphan',
        entity: 'payment',
        entity_uuid: 'pay-orphan-id',
        method: 'POST',
        path: '/v1/payments/cash',
        body: { order_id: '00000000-0000-4000-8000-000000009999' },
      }),
    );

    vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      new Response(JSON.stringify({ message: 'Order not found', error_code: 'not_found' }), { status: 404 }),
    );

    await drainOnce({ maxOps: 1 });

    const pay = await db.outbox.where('op_id').equals('pay-orphan').first();
    expect(pay?.status).toBe('failed');
    expect(pay?.last_error).toContain('404');
  });
});

describe('chaos: FIFO causality (causal_after)', () => {
  it('skips a successor op while its predecessor is still pending in the outbox', async () => {
    // Predecessor still queued (unresolved); successor causally depends on it.
    await enqueue(makeOp({ op_id: 'op-A' }));
    await enqueue(makeOp({ op_id: 'op-B', causal_after: 'op-A' }));

    // Make the predecessor look like it's still inflight: fail every attempt
    // so it stays in the outbox after this drain — but stop the loop at maxOps=1
    // so the successor would otherwise be picked next time.
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('boom'));

    await drainOnce({ maxOps: 5 });

    // The predecessor op-A failed (attempt=1) and stayed pending.
    const opA = await db.outbox.where('op_id').equals('op-A').first();
    expect(opA?.status).toBe('pending');
    expect(opA?.attempts).toBe(1);

    // The successor op-B should have been SKIPPED (never sent) because op-A is still pending.
    const opB = await db.outbox.where('op_id').equals('op-B').first();
    expect(opB?.attempts).toBe(0);

    // Fetch was only called once (for op-A).
    expect(fetchSpy).toHaveBeenCalledTimes(1);
  });
});

describe('chaos: max attempts → permanent failure', () => {
  it('transitions to "failed" after MAX_ATTEMPTS transient errors', async () => {
    const id = await enqueue(makeOp({ attempts: MAX_ATTEMPTS - 1, next_attempt_at: 0 }));

    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('boom'));

    await drainOnce({ maxOps: 1 });

    const op = await db.outbox.get(id);
    expect(op?.status).toBe('failed');
    expect(op?.attempts).toBe(MAX_ATTEMPTS);
  });
});

describe('chaos: inventory push success', () => {
  it('applies movement + inventory quantity from server envelope', async () => {
    const invId = '00000000-0000-4000-8000-000000000001';
    await db.inventory_items.put({
      id: invId,
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      quantity: 10,
      unit: 'pcs',
    });

    await enqueue(
      makeOp({
        entity: 'inventory',
        entity_uuid: invId,
        method: 'POST',
        path: `/v1/inventory/${invId}/adjust`,
        body: { delta: -1 },
      }),
    );

    vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      new Response(
        JSON.stringify({
          data: {
            id: 'mov-1',
            tenant_id: 'tenant-1',
            branch_id: 'branch-1',
            inventory_item_id: invId,
            quantity_change: -1,
            quantity_after: 9,
            type: 'manual_adjustment',
            created_at: new Date().toISOString(),
          },
        }),
        { status: 200 },
      ),
    );

    await drainOnce({ maxOps: 1 });

    expect(await db.outbox.count()).toBe(0);
    const mov = await db.stock_movements.get('mov-1');
    expect(mov?.quantity_after).toBe(9);
    const inv = await db.inventory_items.get(invId);
    expect(Number(inv?.quantity)).toBe(9);
  });
});

describe('triggerDrain', () => {
  it('does not throw when called offline', () => {
    Object.defineProperty(navigator, 'onLine', { value: false, configurable: true });
    expect(() => triggerDrain('test')).not.toThrow();
  });
});
