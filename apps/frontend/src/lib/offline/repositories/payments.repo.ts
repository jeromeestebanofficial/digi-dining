// Payments repository — handles offline cash payments per the user's
// requirements:
//   1. Cash payment recorded offline gets a `temp_receipt_id` (TMP-YYYYMMDD-XXXX)
//      and `confirmation_status: 'pending_confirmation'`.
//   2. The order is locked locally (`payment_state: 'paid_pending'`) so the
//      paid-order guard refuses any subsequent edit/cancel/void.
//   3. Once the sync engine confirms the payment, the temp receipt id is
//      replaced with the canonical server receipt number and the order's
//      payment_state is updated.
//   4. Server returns 409 + canonical entity if the order was already paid by
//      another device — the engine drops our op and toasts the cashier.

import { v4 as uuid } from 'uuid';

import { auditInTx } from '$lib/offline/audit';
import { db, type CachedPayment } from '$lib/offline/db';
import { emitOfflineMutation } from '$lib/offline/mutation-bus';
import { triggerDrain } from '$lib/offline/sync/engine';
import { OfflinePinError, verifyPinOffline } from '$lib/offline/pin/verify';
import { currentUser } from '$lib/stores/auth.store';
import { get as getStore } from 'svelte/store';
import type { AuthUser } from '$lib/types';

import { upsertCachedPaymentCanonical } from './cache-upsert';
import { enqueueOp } from './outbox';

async function assertPinAllowedOffline(
  actingUser: AuthUser | null | undefined,
  pin: string,
): Promise<void> {
  const user = actingUser ?? getStore(currentUser);
  const result = await verifyPinOffline(user, pin);
  if (!result.ok) throw new OfflinePinError(result);
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Types                                                                      */
/* ────────────────────────────────────────────────────────────────────────── */

export type ConfirmationStatus = 'pending_confirmation' | 'confirmed' | 'failed' | 'void';

export interface LocalPayment {
  id: string;
  order_id: string;
  method: 'cash';
  status: 'pending';
  confirmation_status: ConfirmationStatus;
  amount: number;
  currency?: string | null;
  temp_receipt_id?: string;
  server_receipt_id?: string;
  created_at: string;
  paid_at?: string | null;
  version: 0;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Helpers                                                                    */
/* ────────────────────────────────────────────────────────────────────────── */

const REFUND_MONEY_EPSILON = 0.001;

/**
 * Remaining refundable balance for a serializer-shaped tender (`order.payments[]`).
 */
export function refundableCeilingFromTenderRow(tender: Record<string, unknown>): number {
  const raw = tender.refundable_amount;
  if (raw != null && String(raw).trim() !== '') {
    const n = Number(raw);
    if (Number.isFinite(n) && n >= 0) return Math.round(n * 100) / 100;
  }
  const amount = Number(tender.amount ?? 0);
  const refunded = Number(tender.refunded_amount ?? 0);
  return Math.max(0, Math.round((amount - refunded) * 100) / 100);
}

/**
 * Clamp a requested refund to `[0, ceiling]` (2 dp). `null`/`undefined` request → full ceiling.
 */
export function clampRefundAmountToCeiling(
  requested: number | null | undefined,
  ceiling: number,
): number {
  const c = Math.max(0, Math.round(ceiling * 100) / 100);
  if (requested == null || !Number.isFinite(requested)) return c;
  const r = Math.round(Math.max(0, requested) * 100) / 100;
  return Math.min(r, c);
}

/**
 * Generates a temporary receipt id of the form `TMP-YYYYMMDD-XXXX` where the
 * suffix is 4 lowercase base36 characters from the op uuid. Globally unique
 * within the device for any reasonable shift volume.
 */
export function makeTempReceiptId(now: Date = new Date()): string {
  const yyyy = now.getFullYear();
  const mm = String(now.getMonth() + 1).padStart(2, '0');
  const dd = String(now.getDate()).padStart(2, '0');
  // 16^4 ≈ 65k unique suffixes / day / device. Plenty.
  const suffix = Math.floor(Math.random() * 0xffff)
    .toString(16)
    .padStart(4, '0')
    .toUpperCase();
  return `TMP-${yyyy}${mm}${dd}-${suffix}`;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Read API                                                                   */
/* ────────────────────────────────────────────────────────────────────────── */

export async function getPaymentCached(uuidVal: string): Promise<CachedPayment | undefined> {
  return db.payments.get(uuidVal);
}

export async function listPaymentsForOrder(orderUuid: string): Promise<CachedPayment[]> {
  // Linear scan acceptable: payments table is small and pinned to the active
  // session window; we don't need a compound index for this access pattern yet.
  return db.payments
    .filter((p) => {
      const payload = p.payload as Record<string, unknown> | null;
      return payload?.order_id === orderUuid;
    })
    .toArray();
}

export async function upsertCachedPayment(payload: Record<string, unknown> & { id: string; order_id: string; version?: number }): Promise<void> {
  await upsertCachedPaymentCanonical(payload);
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Write API                                                                  */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Record a cash payment offline. Returns the local payment uuid + the
 * generated temporary receipt id (used for the printed slip until the server
 * confirms).
 */
export async function recordCashOffline(input: {
  order_uuid: string;
  amount: number;
  branch_id: string;
  tenant_id: string;
  user_id: string;
  /** Optional partial — when null, server interprets as "remaining due". */
  exact_amount?: number | null;
}): Promise<{ paymentUuid: string; tempReceiptId: string }> {
  const paymentUuid = uuid();
  const opId = uuid();
  const tempReceiptId = makeTempReceiptId();
  const now = Date.now();
  const nowIso = new Date(now).toISOString();

  const localPayment: LocalPayment = {
    id: paymentUuid,
    order_id: input.order_uuid,
    method: 'cash',
    status: 'pending',
    confirmation_status: 'pending_confirmation',
    amount: input.amount,
    temp_receipt_id: tempReceiptId,
    created_at: nowIso,
    paid_at: null,
    version: 0,
  };

  await db.transaction('rw', db.orders, db.payments, db.outbox, db.audit, async () => {
    await db.payments.put({
      uuid: paymentUuid,
      branch_id: input.branch_id,
      payload: localPayment,
      version: 0,
      updated_at: now,
      dirty: true,
    });

    // Lock the order so no further offline edits/cancels are allowed.
    const cachedOrder = await db.orders.get(input.order_uuid);
    if (cachedOrder) {
      const payload = { ...(cachedOrder.payload as Record<string, unknown>) };
      const prevPaid = Number(payload.amount_paid ?? 0);
      const total = Number(payload.total_amount ?? 0);
      const newPaid = prevPaid + input.amount;
      const newDue = Math.max(0, total - newPaid);
      // Promote to `paid_pending` explicitly once the full due is met so
      // downstream UIs (orders list filters, POS history, table-orders pay
      // chip) show the order as awaiting server confirmation — matching the
      // online response shape after `paymentService.recordCash`.
      const fullyPaid = newDue <= 0.009;
      payload.payment_state = 'paid_pending';
      payload.payment_status = fullyPaid
        ? 'paid_pending'
        : (payload.payment_status ?? 'partially_paid');
      payload.amount_paid = newPaid.toFixed(2);
      payload.amount_due = newDue.toFixed(2);

      // Append a synthetic payments[] entry so any UI that iterates
      // `order.payments` (receipts, tender badges, totals breakdown) renders
      // the cash tender offline. The server-issued entry will replace this
      // when `applyConfirmedCashPayment` runs after sync.
      const existingPayments = Array.isArray(payload.payments)
        ? (payload.payments as Record<string, unknown>[])
        : [];
      const syntheticPayment: Record<string, unknown> = {
        id: paymentUuid,
        order_id: input.order_uuid,
        method: 'cash',
        display_method: 'Cash',
        status: 'paid_pending',
        amount: input.amount.toFixed(2),
        refunded_amount: '0.00',
        refundable_amount: input.amount.toFixed(2),
        tendered_amount: (input.exact_amount ?? input.amount).toFixed(2),
        temp_receipt_id: tempReceiptId,
        created_at: nowIso,
        _local_only: true,
      };
      payload.payments = [...existingPayments, syntheticPayment];

      await db.orders.put({ ...cachedOrder, payload, updated_at: now, dirty: true });
    }

    await enqueueOp({
      op_id: opId,
      entity: 'payment',
      entity_uuid: paymentUuid,
      method: 'POST',
      path: '/v1/payments/cash',
      body: {
        order_id: input.order_uuid,
        idempotency_key: opId,
        amount: input.exact_amount ?? input.amount,
        branch_id: input.branch_id,
        client_payment_uuid: paymentUuid,
        client_temp_receipt_id: tempReceiptId,
      },
      expected_version: cachedOrder?.version ?? null,
      branch_id: input.branch_id,
      tenant_id: input.tenant_id,
      user_id: input.user_id,
      dependsOnPriorForEntity: true,
    });

    await auditInTx({
      user_id: input.user_id,
      action: 'payment.cash.offline',
      entity: 'payment',
      entity_uuid: paymentUuid,
      detail: {
        order_uuid: input.order_uuid,
        amount: input.amount,
        temp_receipt_id: tempReceiptId,
      },
    });
  });

  // Notify other pages in this tab (and sibling tabs) that a cash tender
  // was taken so /orders, /table-orders, /point-of-sale/history, and /kds
  // refresh their caches and immediately show the order as paid.
  emitOfflineMutation({
    kind: 'payment.cash',
    entity_uuid: input.order_uuid,
    branch_id: input.branch_id,
  });
  triggerDrain('repo:payment.cash');
  return { paymentUuid, tempReceiptId };
}

/**
 * Apply a confirmed server payment over the local pending row. Called by the
 * sync engine in the success branch for `payment.cash`. Replaces the temp
 * receipt with the canonical receipt and flips the order's payment_state.
 */
export async function applyConfirmedCashPayment(input: {
  client_payment_uuid: string;
  server_payment: Record<string, unknown> & { id: string; order_id: string };
  receipt_number?: string | null;
  user_id: string | null;
}): Promise<void> {
  const now = Date.now();
  const serverPayId = String(input.server_payment.id);
  const clientPayId = input.client_payment_uuid;

  await db.transaction('rw', db.payments, db.orders, db.outbox, db.audit, async () => {
    const existing = await db.payments.get(input.client_payment_uuid);
    const merged = {
      ...(existing?.payload as Record<string, unknown> | undefined),
      ...input.server_payment,
      confirmation_status: 'confirmed' as const,
      server_receipt_id: input.receipt_number ?? null,
      synced_at: now,
    };

    await db.payments.put({
      uuid: String(input.server_payment.id ?? input.client_payment_uuid),
      branch_id: existing?.branch_id ?? '',
      payload: merged,
      version: Number(input.server_payment.version ?? 0),
      updated_at: now,
      dirty: false,
    });

    // If the server returned a different canonical id, drop the temp local row.
    if (input.server_payment.id && input.server_payment.id !== input.client_payment_uuid) {
      await db.payments.delete(input.client_payment_uuid);
    }

    const orderUuid = String(input.server_payment.order_id);
    const cachedOrder = await db.orders.get(orderUuid);
    if (cachedOrder) {
      const payload = { ...(cachedOrder.payload as Record<string, unknown>) };
      // Server is authoritative for payment_status — reflect whatever it said.
      const serverStatus = (input.server_payment as Record<string, unknown>).status;
      payload.payment_state = serverStatus === 'paid' ? 'paid' : 'partially_refunded';
      payload.payment_status = String(serverStatus ?? 'paid');

      // Server cash POST assigns its own Payment UUID (HasUuids), ignoring client_payment_uuid.
      // Keep nested tenders aligned so queued `/payments/{id}/refund` ops hit the real row.
      const payments = Array.isArray(payload.payments)
        ? ([...(payload.payments as Record<string, unknown>[])] as Record<string, unknown>[])
        : [];
      const tenderIdx = payments.findIndex((p) => String(p.id) === clientPayId);
      if (tenderIdx !== -1) {
        const prev = payments[tenderIdx];
        const upgraded =
          prev.status === 'paid_pending'
            ? { status: String(serverStatus ?? 'paid') }
            : {};
        payments[tenderIdx] = {
          ...prev,
          ...upgraded,
          id: serverPayId,
          confirmation_status: 'confirmed',
          _local_only: undefined,
          ...(input.receipt_number ? { server_receipt_id: input.receipt_number } : {}),
        };
      }
      payload.payments = payments;

      await db.orders.put({ ...cachedOrder, payload, updated_at: now, dirty: false });
    }

    // Remap pending refund outbox rows that still target the client-generated id.
    if (serverPayId !== clientPayId) {
      const refundRows = await db.outbox
        .where('entity')
        .equals('payment')
        .filter(
          (row) =>
            row.path === `/v1/payments/${clientPayId}/refund` &&
            (row.status === 'pending' || row.status === 'inflight'),
        )
        .toArray();
      for (const row of refundRows) {
        if (row.id !== undefined) {
          await db.outbox.update(row.id, {
            entity_uuid: serverPayId,
            path: `/v1/payments/${serverPayId}/refund`,
          });
        }
      }
    }

    await auditInTx({
      user_id: input.user_id,
      action: 'payment.cash.confirmed',
      entity: 'payment',
      entity_uuid: input.client_payment_uuid,
      detail: {
        server_payment_id: input.server_payment.id,
        receipt_number: input.receipt_number,
      },
    });
  });
}

/**
 * Offline-first refund. Optimistically marks the tender as refunded in the
 * local order cache and enqueues the refund POST. The sync engine replays it
 * against the server and refreshes the order on success.
 */
export async function refundPaymentOffline(input: {
  payment_id: string;
  order_uuid: string;
  reason: string;
  amount?: number | null;
  branch_id: string;
  tenant_id: string;
  user_id: string;
  pin: string;
  acting_user?: AuthUser | null;
}): Promise<void> {
  await assertPinAllowedOffline(input.acting_user, input.pin);

  const opId = uuid();
  const now = Date.now();

  await db.transaction('rw', [db.orders, db.payments, db.outbox, db.audit], async () => {
    const cachedOrder = await db.orders.get(input.order_uuid);
    let refundAmount = 0;

    if (cachedOrder) {
      const payload = { ...(cachedOrder.payload as Record<string, unknown>) };
      const existingPayments = Array.isArray(payload.payments)
        ? (payload.payments as Record<string, unknown>[])
        : [];

      const tender = existingPayments.find((p) => p.id === input.payment_id);
      const tenderRow =
        tender && typeof tender === 'object' ? (tender as Record<string, unknown>) : null;
      const refundableNow = tenderRow ? refundableCeilingFromTenderRow(tenderRow) : 0;
      refundAmount = clampRefundAmountToCeiling(input.amount, refundableNow);

      if (!(refundAmount > REFUND_MONEY_EPSILON)) {
        throw new Error('Refund amount must be greater than zero.');
      }

      const updatedPayments = existingPayments.map((p) => {
        if (p.id !== input.payment_id) return p;
        const pr = p as Record<string, unknown>;
        const prevRef = refundableCeilingFromTenderRow(pr);
        const newRefundable = Math.max(0, Math.round((prevRef - refundAmount) * 100) / 100);
        const newRefunded = Number(pr.refunded_amount ?? 0) + refundAmount;
        return {
          ...p,
          refundable_amount: newRefundable.toFixed(2),
          refunded_amount: newRefunded.toFixed(2),
          status: newRefundable < REFUND_MONEY_EPSILON ? 'refunded' : 'partially_refunded',
        };
      });

      const allRefunded = updatedPayments.every(
        (p) => p.status === 'refunded' || p.status === 'voided' || p.status === 'canceled',
      );
      payload.payments = updatedPayments;
      payload.payment_status = allRefunded ? 'refunded' : 'partially_refunded';
      payload.payment_state = allRefunded ? 'refunded' : 'partially_refunded';

      await db.orders.put({ ...cachedOrder, payload, updated_at: now, dirty: true });
    } else {
      refundAmount = clampRefundAmountToCeiling(input.amount, Number.POSITIVE_INFINITY);
      if (!(refundAmount > REFUND_MONEY_EPSILON)) {
        throw new Error('Refund amount must be greater than zero.');
      }
    }

    await enqueueOp({
      op_id: opId,
      entity: 'payment',
      entity_uuid: input.payment_id,
      method: 'POST',
      path: `/v1/payments/${input.payment_id}/refund`,
      body: {
        branch_id: input.branch_id,
        reason: input.reason,
        amount: refundAmount,
        pin: input.pin,
        _order_uuid: input.order_uuid,
      },
      expected_version: null,
      branch_id: input.branch_id,
      tenant_id: input.tenant_id,
      user_id: input.user_id,
      dependsOnPriorForEntity: true,
    });

    await auditInTx({
      user_id: input.user_id,
      action: 'payment.refund.offline',
      entity: 'payment',
      entity_uuid: input.payment_id,
      detail: {
        order_uuid: input.order_uuid,
        reason: input.reason,
        amount: refundAmount,
        offline_pin_verified_locally: true,
      },
    });
  });

  emitOfflineMutation({
    kind: 'payment.refund',
    entity_uuid: input.order_uuid,
    branch_id: input.branch_id,
  });
  triggerDrain('repo:payment.refund');
}
