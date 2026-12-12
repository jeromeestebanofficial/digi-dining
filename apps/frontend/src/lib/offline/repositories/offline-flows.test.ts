// @vitest-environment jsdom
//
// Integration tests for the offline repositories that back the behavior-
// parity fixes on /orders, /point-of-sale, /table-orders, and
// /point-of-sale/history.
//
// Uses a real Dexie instance via fake-indexeddb so queries, indexes, and
// transaction semantics behave exactly as they do in the browser.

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
vi.mock('$lib/offline/sync/engine', () => ({
  triggerDrain: vi.fn(),
}));

import { db } from '$lib/offline/db';
import { recordCashOffline } from './payments.repo';
import {
  closeSessionsForOrderOffline,
  endSessionForTableOffline,
  ensureActiveSessionOffline,
} from './table_sessions.repo';
import {
  cancelOrderOffline,
  transitionOrderOffline,
  voidOrderOffline,
} from './orders.repo';

/* ────────────────────────────────────────────────────────────────────────── */
/* Helpers                                                                     */
/* ────────────────────────────────────────────────────────────────────────── */

async function seedOrder(opts: {
  id: string;
  branch_id: string;
  table_id?: string | null;
  total: number;
  amount_paid?: number;
  status?: string;
}): Promise<void> {
  const total = opts.total;
  const paid = opts.amount_paid ?? 0;
  await db.orders.put({
    uuid: opts.id,
    branch_id: opts.branch_id,
    payload: {
      id: opts.id,
      branch_id: opts.branch_id,
      table_id: opts.table_id ?? null,
      status: opts.status ?? 'received',
      total_amount: total.toFixed(2),
      amount_paid: paid.toFixed(2),
      amount_due: (total - paid).toFixed(2),
      subtotal: total.toFixed(2),
      tax_amount: '0.00',
      discount_amount: '0.00',
      version: 0,
      payments: [],
      items: [],
      order_number: 'T-1',
      created_at: new Date().toISOString(),
    },
    version: 0,
    updated_at: Date.now(),
    dirty: false,
  });
}

async function mockPinMaterial(userId: number): Promise<void> {
  // Seed verify-material for an "owner" role so offline PIN gating passes.
  // Using bcrypt from verify.ts keeps the test self-contained.
  const bcrypt = await import('bcryptjs');
  const stdHash = await bcrypt.hash('123456', 10);
  const laravelHash = `$2y$${stdHash.slice(4)}`;

  await db.meta.put({
    key: 'pin_verify_material',
    value: {
      user_id: userId,
      pin_hash: laravelHash,
      pin_must_change: false,
      pin_locked: false,
      pin_locked_until: null,
      hash_updated_at: new Date().toISOString(),
      max_failed: 5,
      lockout_minutes: 15,
      issued_at: new Date().toISOString(),
      cached_at: Date.now(),
    },
    updated_at: Date.now(),
  });
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Setup                                                                       */
/* ────────────────────────────────────────────────────────────────────────── */

beforeEach(async () => {
  await db.orders.clear();
  await db.payments.clear();
  await db.table_sessions.clear();
  await db.outbox.clear();
  await db.audit.clear();
  await db.meta.clear();
  await db.inventory_items.clear();
});

afterEach(() => {
  vi.restoreAllMocks();
});

/* ────────────────────────────────────────────────────────────────────────── */
/* recordCashOffline cache shape                                               */
/* ────────────────────────────────────────────────────────────────────────── */

describe('recordCashOffline — cached order shape', () => {
  it('writes a local payment row, updates order amounts, and appends a payments[] entry', async () => {
    const orderId = 'order-1';
    await seedOrder({ id: orderId, branch_id: 'branch-1', total: 20 });

    const { paymentUuid, tempReceiptId } = await recordCashOffline({
      order_uuid: orderId,
      amount: 20,
      branch_id: 'branch-1',
      tenant_id: 'tenant-1',
      user_id: 'user-1',
    });

    // Payment row
    const pay = await db.payments.get(paymentUuid);
    expect(pay).toBeTruthy();
    expect((pay?.payload as Record<string, unknown>).temp_receipt_id).toBe(tempReceiptId);

    // Order cache mutated
    const updated = await db.orders.get(orderId);
    const payload = updated?.payload as Record<string, unknown>;
    expect(payload.payment_state).toBe('paid_pending');
    expect(payload.payment_status).toBe('paid_pending');
    expect(payload.amount_paid).toBe('20.00');
    expect(payload.amount_due).toBe('0.00');

    // Synthetic payments[] entry for receipts / tender chips offline
    const payments = payload.payments as Record<string, unknown>[];
    expect(payments).toHaveLength(1);
    expect(payments[0].method).toBe('cash');
    expect(payments[0].amount).toBe('20.00');
    expect(payments[0]._local_only).toBe(true);
    expect(payments[0].temp_receipt_id).toBe(tempReceiptId);

    // Outbox op enqueued at the canonical server path
    const ops = await db.outbox.toArray();
    expect(ops).toHaveLength(1);
    expect(ops[0].method).toBe('POST');
    expect(ops[0].path).toBe('/v1/payments/cash');
  });

  it('keeps payment_status as partially_paid when tender is less than total', async () => {
    await seedOrder({ id: 'order-2', branch_id: 'branch-1', total: 50 });

    await recordCashOffline({
      order_uuid: 'order-2',
      amount: 20,
      branch_id: 'branch-1',
      tenant_id: 'tenant-1',
      user_id: 'user-1',
    });

    const row = await db.orders.get('order-2');
    const payload = row?.payload as Record<string, unknown>;
    expect(payload.amount_paid).toBe('20.00');
    expect(payload.amount_due).toBe('30.00');
    // payment_state remains paid_pending while any tender exists, but
    // payment_status should NOT be paid_pending when still partially paid.
    expect(payload.payment_state).toBe('paid_pending');
    expect(payload.payment_status).not.toBe('paid_pending');
  });
});

/* ────────────────────────────────────────────────────────────────────────── */
/* Table session closing on terminal order transitions                        */
/* ────────────────────────────────────────────────────────────────────────── */

describe('closeSessionsForOrderOffline', () => {
  it('marks the active session closed when the order reaches a terminal state', async () => {
    await seedOrder({ id: 'order-3', branch_id: 'branch-1', table_id: 'tbl-1', total: 10 });
    const sessionId = await ensureActiveSessionOffline({
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      table_id: 'tbl-1',
      user_id: 'user-1',
    });

    await closeSessionsForOrderOffline({
      order_uuid: 'order-3',
      branch_id: 'branch-1',
      table_id: 'tbl-1',
      user_id: 'user-1',
    });

    const row = await db.table_sessions.get(sessionId);
    expect(row).toBeTruthy();
    const payload = row!.payload as Record<string, unknown>;
    expect(payload.status).toBe('closed');
    expect(payload.closed_at).toBeTypeOf('string');
  });

  it('keeps the session active when another non-terminal order still uses the same table', async () => {
    await seedOrder({ id: 'order-A', branch_id: 'branch-1', table_id: 'tbl-1', total: 10 });
    await seedOrder({
      id: 'order-B',
      branch_id: 'branch-1',
      table_id: 'tbl-1',
      total: 15,
      status: 'preparing',
    });
    const sessionId = await ensureActiveSessionOffline({
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      table_id: 'tbl-1',
      user_id: 'user-1',
    });

    // Order A is being canceled — session should stay active because B is still open.
    await db.orders.update('order-A', {
      payload: { ...((await db.orders.get('order-A'))!.payload as Record<string, unknown>), status: 'canceled' },
    });
    await closeSessionsForOrderOffline({
      order_uuid: 'order-A',
      branch_id: 'branch-1',
      table_id: 'tbl-1',
      user_id: 'user-1',
    });

    const row = await db.table_sessions.get(sessionId);
    const payload = row!.payload as Record<string, unknown>;
    expect(payload.status).toBe('active');
  });
});

describe('transitionOrderOffline(served) → closes table session', () => {
  it('frees the table locally once the only order moves to served', async () => {
    await seedOrder({ id: 'order-4', branch_id: 'branch-1', table_id: 'tbl-2', total: 10, status: 'ready' });
    const sessionId = await ensureActiveSessionOffline({
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      table_id: 'tbl-2',
      user_id: 'user-1',
    });

    await transitionOrderOffline({
      order_uuid: 'order-4',
      to_status: 'served',
      branch_id: 'branch-1',
      tenant_id: 'tenant-1',
      user_id: 'user-1',
    });

    const session = await db.table_sessions.get(sessionId);
    expect((session!.payload as Record<string, unknown>).status).toBe('closed');
    const order = await db.orders.get('order-4');
    expect((order!.payload as Record<string, unknown>).status).toBe('served');
  });
});

describe('cancelOrderOffline / voidOrderOffline → close table session', () => {
  it('closes the session when an order is canceled offline', async () => {
    await mockPinMaterial(42);
    await seedOrder({ id: 'order-5', branch_id: 'branch-1', table_id: 'tbl-3', total: 10 });
    const sessionId = await ensureActiveSessionOffline({
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      table_id: 'tbl-3',
      user_id: 'user-1',
    });

    await cancelOrderOffline({
      order_uuid: 'order-5',
      branch_id: 'branch-1',
      tenant_id: 'tenant-1',
      user_id: 'user-1',
      reason: 'customer left',
      pin: '123456',
      mark_as_wasted: false,
      acting_user: {
        id: 42,
        name: 'M',
        email: 'm@test',
        role: 'manager',
        tenant_id: 'tenant-1',
        branch_id: 'branch-1',
        email_verified_at: new Date().toISOString(),
        is_active: true,
      },
    });

    const session = await db.table_sessions.get(sessionId);
    expect((session!.payload as Record<string, unknown>).status).toBe('closed');
  });

  it('closes the session when an order is voided offline', async () => {
    await mockPinMaterial(42);
    await seedOrder({ id: 'order-6', branch_id: 'branch-1', table_id: 'tbl-4', total: 10 });
    const sessionId = await ensureActiveSessionOffline({
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      table_id: 'tbl-4',
      user_id: 'user-1',
    });

    await voidOrderOffline({
      order_uuid: 'order-6',
      branch_id: 'branch-1',
      tenant_id: 'tenant-1',
      user_id: 'user-1',
      reason: 'kitchen error',
      pin: '123456',
      mark_as_wasted: false,
      acting_user: {
        id: 42,
        name: 'M',
        email: 'm@test',
        role: 'manager',
        tenant_id: 'tenant-1',
        branch_id: 'branch-1',
        email_verified_at: new Date().toISOString(),
        is_active: true,
      },
    });

    const session = await db.table_sessions.get(sessionId);
    expect((session!.payload as Record<string, unknown>).status).toBe('closed');
  });
});

/* ────────────────────────────────────────────────────────────────────────── */
/* endSessionForTableOffline                                                  */
/* ────────────────────────────────────────────────────────────────────────── */

describe('endSessionForTableOffline', () => {
  it('closes all active sessions for the table and enqueues POST /v1/tables/{id}/session/end', async () => {
    await ensureActiveSessionOffline({
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      table_id: 'tbl-5',
      user_id: 'user-1',
    });

    const result = await endSessionForTableOffline({
      table_id: 'tbl-5',
      branch_id: 'branch-1',
      tenant_id: 'tenant-1',
      user_id: 'user-1',
    });

    expect(result.closed).toBe(1);
    const ops = await db.outbox.toArray();
    expect(ops).toHaveLength(1);
    expect(ops[0].path).toBe('/v1/tables/tbl-5/session/end');
    expect(ops[0].method).toBe('POST');
  });

  it('refuses when a non-terminal order is still on the table', async () => {
    await seedOrder({ id: 'order-7', branch_id: 'branch-1', table_id: 'tbl-6', total: 10, status: 'preparing' });
    await ensureActiveSessionOffline({
      tenant_id: 'tenant-1',
      branch_id: 'branch-1',
      table_id: 'tbl-6',
      user_id: 'user-1',
    });

    await expect(
      endSessionForTableOffline({
        table_id: 'tbl-6',
        branch_id: 'branch-1',
        tenant_id: 'tenant-1',
        user_id: 'user-1',
      }),
    ).rejects.toThrow(/open orders/i);
  });
});
