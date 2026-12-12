// Offline sync engine. Drains the outbox FIFO-per-entity, with exponential
// backoff, server-wins reconciliation, and per-op audit. Designed to run from:
//   - The browser tab (online/visibility/network listeners trigger a drain).
//   - A Service Worker periodicSync wake-up (calls drainOnce()).
//   - Capacitor BackgroundFetch (calls drainOnce({ budgetMs })).
//
// Concurrency model: a single in-flight drain at a time per tab. Multiple tabs
// would race; we de-dup with a Web Lock when available so only one tab drains
// at a time across the whole origin. (Falls back to a flag in single-tab
// environments.)

import { browser } from '$app/environment';
import { writable } from 'svelte/store';

import { auditInTx } from '$lib/offline/audit';
import { db, type OutboxOp } from '$lib/offline/db';
import { applyConfirmedCashPayment, upsertCachedPayment } from '$lib/offline/repositories/payments.repo';
import { refreshOrderFromApi, upsertCachedOrder } from '$lib/offline/repositories/orders.repo';
import { applyInventoryPushResponse } from '$lib/offline/repositories/inventory.repo';
import {
  markAllLocalSessionsClosedForTable,
  upsertCachedSession,
} from '$lib/offline/repositories/table_sessions.repo';

import { APP_CONFIG } from '$lib/config/app.config';
import { MAX_ATTEMPTS, nextAttemptAt } from './backoff';
import { reconcileConflict, emitToast } from './conflicts';
import { getLanClient, isPaymentsOutboxPath, resultForHttp404, sendOpViaTransport, type SendResult } from './transport';

// Inter-op delay during burst drains. Paces reconnect flushes to ~75 req/min
// so AWS WAF behavioral analysis does not flag the burst as suspicious.
const INTER_OP_DELAY_MS = 600;
const INTER_OP_JITTER_MS = 200;
/** When payment 404 is deferred until order POST lands, avoid hammering the server. */
const PAYMENT_DEFER_FOR_ORDER_CREATE_MS = 2_000;

// Batch push mode: used when the pending queue is large (e.g. reconnect after a
// long offline period with 100s of transactions). Instead of one request per op
// at 700ms each (11+ minutes for 1000 ops), we POST up to BATCH_SIZE ops at once
// to /v1/sync/push. The backend processes them sequentially and returns per-op
// results. Sub-requests on the server are exempt from rate limiting (sync_push_sub
// attribute), so the only throttle cost is the batch call itself (~1 per 50 ops).
const BATCH_THRESHOLD = 10;   // use batch mode when this many ops are pending
const BATCH_SIZE = 50;         // must match backend PUSH_MAX_OPS
const INTER_BATCH_DELAY_MS = 400; // small pause between batch calls

/* ────────────────────────────────────────────────────────────────────────── */
/* Public API                                                                 */
/* ────────────────────────────────────────────────────────────────────────── */

/** True while this tab holds the sync lock and is iterating outbox ops (FIFO drain). */
export const outboxDrainActive = writable(false);

/**
 * Trigger a non-blocking drain. Safe to call from anywhere — repository writes
 * call this immediately after committing a new outbox row.
 */
export function triggerDrain(reason: string = 'unspecified'): void {
  if (!browser) return;
  // Microtask defer so we don't hold up the calling tx.
  queueMicrotask(() => {
    void drainOnce({ reason }).catch((err) => {
      console.warn('[sync.engine] drainOnce failed', err);
    });
  });
}

/**
 * Drain pending outbox ops once. Idempotent and bounded by `maxOps` / `budgetMs`
 * so callers (e.g. BackgroundFetch with a 30s budget) can scope work.
 */
export async function drainOnce(opts: {
  reason?: string;
  maxOps?: number;
  budgetMs?: number;
  /** When set, only ops for this branch are considered (e.g. layout push/pull). */
  branchId?: string;
} = {}): Promise<{ processed: number; succeeded: number; failed: number }> {
  if (!browser) return { processed: 0, succeeded: 0, failed: 0 };
  // Short-circuit ONLY when we truly have no transport: the browser itself
  // reports offline AND there's no LAN coordinator. We deliberately DO NOT
  // key off `syncHealth.serverReachable` here — that flag can linger as
  // `false` for up to 5 minutes (the refresh interval) after the server
  // becomes reachable again, which caused every drain attempt to silently
  // exit and left offline-created orders / KDS transitions / cash payments
  // stuck in the outbox. If the network is actually broken, the per-op
  // attempt will fail with a 'transient' error and back off — that's cheap
  // and self-correcting, and cannot swallow user actions.
  const lanReady = getLanClient()?.connected === true;
  const browserOnline = typeof navigator === 'undefined' || navigator.onLine;
  if (!browserOnline && !lanReady) return { processed: 0, succeeded: 0, failed: 0 };

  const acquireLock = async (work: () => Promise<{ processed: number; succeeded: number; failed: number }>) => {
    if ('locks' in navigator && typeof (navigator as Navigator).locks?.request === 'function') {
      return new Promise<{ processed: number; succeeded: number; failed: number }>((resolve) => {
        (navigator as Navigator).locks.request('digidining:sync', { ifAvailable: true }, async (lock) => {
          if (!lock) {
            // Another tab is already draining — yield to it.
            resolve({ processed: 0, succeeded: 0, failed: 0 });
            return;
          }
          resolve(await work());
        });
      });
    }
    if (inflightDrain) return inflightDrain;
    inflightDrain = work().finally(() => { inflightDrain = null; });
    return inflightDrain;
  };

  return acquireLock(async () => {
    const startedAt = performance.now();
    const maxOps = opts.maxOps ?? 1000;
    const budgetMs = opts.budgetMs ?? Infinity;
    let processed = 0;
    let succeeded = 0;
    let failed = 0;

    outboxDrainActive.set(true);
    try {
      // Count how many ops are currently pending to decide the drain strategy.
      const pendingCount = await db.outbox.where('status').equals('pending').count();
      const useBatch = pendingCount >= BATCH_THRESHOLD && !opts.branchId;

      if (useBatch) {
        // Batch mode: collect BATCH_SIZE ops per round, POST to /v1/sync/push.
        // Reduces 1000 ops from ~11 minutes (one-at-a-time) to ~20 batch calls.
        while (processed < maxOps && performance.now() - startedAt < budgetMs) {
          const batch = await pickBatch(BATCH_SIZE, opts.branchId);
          if (batch.length === 0) break;

          if (processed > 0) {
            await new Promise((r) => setTimeout(r, INTER_BATCH_DELAY_MS));
          }

          const batchResults = await sendBatch(batch);
          for (const [op, result] of batchResults) {
            processed++;
            if (result.kind === 'success') {
              await onSuccess(op, result.body);
              succeeded++;
            } else if (result.kind === 'conflict') {
              await reconcileConflict({ op, errorCode: result.errorCode, current: result.current, user_id: op.user_id ?? null });
              succeeded++;
            } else if (result.kind === 'fatal') {
              if (await paymentFatal404DeferForPendingOrderCreate(op, result)) {
                await onTransientError(op, 'HTTP 404 — order create still in outbox; will retry after order syncs', PAYMENT_DEFER_FOR_ORDER_CREATE_MS);
              } else {
                await onFatalError(op, result);
              }
              failed++;
            } else {
              await onTransientError(op, result.message, (result as { retryAfterMs?: number }).retryAfterMs);
              failed++;
            }
          }
        }
      } else {
        // One-at-a-time mode: used for small queues during normal online operation.
        // Keeps the 700ms inter-op pacing to avoid WAF flags on regular usage.
        while (processed < maxOps && performance.now() - startedAt < budgetMs) {
          const op = await pickNextDrainable(opts.branchId);
          if (!op || op.id === undefined) break;

          if (processed > 0) {
            await new Promise((r) => setTimeout(r, INTER_OP_DELAY_MS + Math.random() * INTER_OP_JITTER_MS));
          }

          processed++;
          try {
            await db.outbox.update(op.id, { status: 'inflight', attempts: op.attempts + 1 });
            const result = await sendOp(op);
            if (result.kind === 'success') {
              await onSuccess(op, result.body);
              succeeded++;
            } else if (result.kind === 'conflict') {
              await reconcileConflict({ op, errorCode: result.errorCode, current: result.current, user_id: op.user_id ?? null });
              succeeded++;
            } else if (result.kind === 'fatal') {
              if (await paymentFatal404DeferForPendingOrderCreate(op, result)) {
                await onTransientError(op, 'HTTP 404 — order create still in outbox; will retry payment after the order syncs', PAYMENT_DEFER_FOR_ORDER_CREATE_MS);
              } else {
                await onFatalError(op, result);
              }
              failed++;
            } else {
              await onTransientError(op, result.message, result.retryAfterMs);
              failed++;
            }
          } catch (err) {
            await onTransientError(op, err instanceof Error ? err.message : String(err));
            failed++;
          }
        }
      }
    } finally {
      outboxDrainActive.set(false);
    }

    void db.pruneAudit().catch(() => undefined);
    return { processed, succeeded, failed };
  });
}

let inflightDrain: Promise<{ processed: number; succeeded: number; failed: number }> | null = null;

/* ────────────────────────────────────────────────────────────────────────── */
/* Internals                                                                  */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Pick the next op that:
 *   - has status 'pending' (NOT inflight — that's a peer drain)
 *   - is past its next_attempt_at
 *   - has no unresolved causal_after dependency in the outbox
 *
 * Reads candidates due now, then applies **drain priority** so
 * `POST /v1/orders` always runs before payment ops. That keeps payment `cash`
 * from being attempted (and 404ing) while the matching order create is still
 * queued or backed off — without per-op causal links between entities.
 * Within the same priority tier, preserves ascending `id` (enqueue order).
 */
async function pickNextDrainable(branchId?: string): Promise<OutboxOp | undefined> {
  const now = Date.now();
  // Use the compound index [status+next_attempt_at] to avoid a full table scan.
  let candidates = await db.outbox
    .where('[status+next_attempt_at]')
    .between(['pending', 0], ['pending', now], true, true)
    .toArray();

  if (branchId !== undefined) {
    candidates = candidates.filter((op) => op.branch_id === branchId);
  }

  candidates.sort((a, b) => {
    const d = outboxDrainPriority(a) - outboxDrainPriority(b);
    if (d !== 0) return d;
    return (a.id ?? 0) - (b.id ?? 0);
  });

  for (const op of candidates) {
    if (op.causal_after) {
      const dep = await db.outbox.where('op_id').equals(op.causal_after).first();
      if (dep && dep.status !== undefined) {
        // Predecessor still queued or inflight — skip until it resolves.
        if (dep.status === 'pending' || dep.status === 'inflight' || dep.status === 'failed') {
          continue;
        }
      }
    }
    // Don't attempt a payment op while the parent order create is still queued
    // or in-flight. Avoids the 404 retry cycle and eliminates the need for the
    // deferred-404 path entirely for this common case.
    if (op.entity === 'payment' && op.method === 'POST') {
      const orderId = orderIdFromPaymentOutboxOp(op);
      if (orderId && await hasPendingOrderCreateOutbox(orderId)) {
        continue;
      }
    }
    return op;
  }
  return undefined;
}

/** Lower = drain sooner. New orders must sync before payments on those orders. */
function outboxDrainPriority(op: OutboxOp): number {
  if (op.entity === 'order' && op.method === 'POST' && op.path === '/v1/orders') return 0;
  return 1;
}

/**
 * Collect up to `limit` pending ops for a single batch push call.
 * Respects priority ordering (orders before payments) and causal_after chains.
 * Payment ops whose parent order is still pending are excluded — they'll be
 * picked in a subsequent batch once the order create has synced.
 */
async function pickBatch(limit: number, branchId?: string): Promise<OutboxOp[]> {
  const now = Date.now();
  let candidates = await db.outbox
    .where('[status+next_attempt_at]')
    .between(['pending', 0], ['pending', now], true, true)
    .toArray();

  if (branchId !== undefined) {
    candidates = candidates.filter((op) => op.branch_id === branchId);
  }

  candidates.sort((a, b) => {
    const d = outboxDrainPriority(a) - outboxDrainPriority(b);
    if (d !== 0) return d;
    return (a.id ?? 0) - (b.id ?? 0);
  });

  const batch: OutboxOp[] = [];
  // Track order UUIDs that are in this batch so we can skip payments for them.
  const orderUuidsInBatch = new Set<string>();

  for (const op of candidates) {
    if (batch.length >= limit) break;

    // Skip if causal predecessor is still queued.
    if (op.causal_after) {
      const dep = await db.outbox.where('op_id').equals(op.causal_after).first();
      if (dep && (dep.status === 'pending' || dep.status === 'inflight' || dep.status === 'failed')) continue;
    }

    // Skip payment if its parent order is still pending in the outbox OR in this batch.
    if (op.entity === 'payment' && op.method === 'POST') {
      const orderId = orderIdFromPaymentOutboxOp(op);
      if (orderId) {
        if (orderUuidsInBatch.has(orderId)) continue;
        if (await hasPendingOrderCreateOutbox(orderId)) continue;
      }
    }

    if (op.entity === 'order' && op.method === 'POST') {
      orderUuidsInBatch.add(op.entity_uuid);
    }

    batch.push(op);
  }

  // Mark all as inflight before returning so a concurrent drain (another tab)
  // doesn't attempt the same ops.
  await Promise.all(
    batch
      .filter((op) => op.id !== undefined)
      .map((op) => db.outbox.update(op.id!, { status: 'inflight', attempts: op.attempts + 1 })),
  );

  return batch;
}

/**
 * POST a batch of ops to /v1/sync/push and return per-op SendResult pairs.
 * If the outer HTTP call itself fails (network error, outer 429), all ops
 * are returned as transient so they stay in the outbox and retry.
 */
async function sendBatch(ops: OutboxOp[]): Promise<Array<[OutboxOp, SendResult]>> {
  const token = typeof window !== 'undefined' ? window.localStorage?.getItem('dd_token') : null;
  const branchId = ops[0]?.branch_id ?? '';

  const payload = {
    ops: ops.map((op) => ({
      op_id: op.op_id,
      method: op.method,
      path: op.path,   // server's buildSubRequest prepends /api if missing
      body: op.body ?? null,
      expected_version: op.expected_version ?? null,
    })),
  };

  let res: Response;
  try {
    res = await fetch(`${APP_CONFIG.apiBaseUrl}/v1/sync/push`, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        ...(token ? { 'Authorization': `Bearer ${token}` } : {}),
        'X-Branch-ID': branchId,
      },
      body: JSON.stringify(payload),
    });
  } catch (err) {
    // Network failure — mark all ops transient so they retry.
    const msg = err instanceof Error ? err.message : String(err);
    return ops.map((op) => [op, { kind: 'transient', message: msg }]);
  }

  if (res.status === 429 || res.status === 503) {
    const retryAfter = res.headers.get('Retry-After');
    const parsed = retryAfter ? parseInt(retryAfter, 10) : NaN;
    const retryAfterMs = Number.isFinite(parsed) && parsed > 0 ? Math.min(parsed * 1_000, 30 * 60_000) : 0;
    return ops.map((op) => [op, { kind: 'transient', message: `HTTP ${res.status}`, retryAfterMs }]);
  }

  if (!res.ok) {
    return ops.map((op) => [op, { kind: 'transient', message: `HTTP ${res.status} on batch push` }]);
  }

  let json: { results: Array<{ op_id: string; status: number; body: unknown }> };
  try {
    json = await res.json();
  } catch {
    return ops.map((op) => [op, { kind: 'transient', message: 'batch push: invalid JSON response' }]);
  }

  const resultMap = new Map(json.results.map((r) => [r.op_id, r]));

  return ops.map((op): [OutboxOp, SendResult] => {
    const r = resultMap.get(op.op_id);
    if (!r) return [op, { kind: 'transient', message: 'batch push: op_id missing in response' }];

    const body = r.body as Record<string, unknown> | null ?? null;

    if (r.status === 409) {
      const errorCode = String((body as Record<string, unknown>)?.error_code ?? 'version_conflict');
      const current = (body as Record<string, unknown>)?.current as Record<string, unknown> | null ?? null;
      return [op, { kind: 'conflict', errorCode, current }];
    }
    if (r.status === 401) {
      return [op, { kind: 'fatal', errorCode: 'unauthorized', httpStatus: 401, message: String(body?.message ?? 'Unauthorized') }];
    }
    if (r.status === 404) {
      return [op, resultForHttp404(op.path, body)];
    }
    if (r.status >= 400 && r.status < 500) {
      const b4xx = body as Record<string, unknown> | null;
      const errorCode = String(b4xx?.error_code ?? `http_${r.status}`);
      const message = String(b4xx?.message ?? `HTTP ${r.status}`);
      return [op, { kind: 'fatal', errorCode, httpStatus: r.status, message }];
    }
    if (r.status >= 500 || r.status === 0) {
      return [op, { kind: 'transient', message: `HTTP ${r.status}` }];
    }
    return [op, { kind: 'success', body }];
  });
}

function orderIdFromPaymentOutboxOp(op: OutboxOp): string | null {
  if (op.entity !== 'payment') return null;
  const b = op.body;
  if (!b || typeof b !== 'object') return null;
  const oid = (b as Record<string, unknown>).order_id;
  return typeof oid === 'string' ? oid : null;
}

/** True if a POST /v1/orders for this `orderId` is still queued or in flight. */
async function hasPendingOrderCreateOutbox(orderId: string): Promise<boolean> {
  const rows = await db.outbox
    .where('[entity+entity_uuid]')
    .equals(['order', orderId])
    .filter(
      (r) =>
        (r.status === 'pending' || r.status === 'inflight') &&
        r.method === 'POST' &&
        r.path === '/v1/orders',
    )
    .toArray();
  return rows.length > 0;
}

/**
 * Transport maps payment 404 → fatal. If the parent order create is still in
 * the outbox, treat as transient so the order can land first (see
 * `outboxDrainPriority`).
 */
async function paymentFatal404DeferForPendingOrderCreate(
  op: OutboxOp,
  fatal: { httpStatus: number; errorCode: string; message: string },
): Promise<boolean> {
  if (fatal.httpStatus !== 404 || !isPaymentsOutboxPath(op.path)) return false;
  const orderId = orderIdFromPaymentOutboxOp(op);
  if (!orderId) return false;
  return hasPendingOrderCreateOutbox(orderId);
}

// Transport-aware sender. Implementation lives in `./transport.ts` so the
// engine stays a pure consumer of the result contract — see §6.3 for the
// cloud → LAN → outbox precedence.
const sendOp = sendOpViaTransport;


async function onSuccess(op: OutboxOp, body: Record<string, unknown> | null): Promise<void> {
  const data = body && typeof body === 'object' && 'data' in body ? (body as Record<string, unknown>).data as Record<string, unknown> : null;

  await db.transaction(
    'rw',
    [
      db.outbox, db.orders, db.payments, db.table_sessions, db.audit,
      db.inventory_catalog, db.inventory_items, db.inventory_lots, db.stock_movements,
      db.stock_alerts, db.daily_inventory_snapshots, db.suppliers, db.purchase_orders,
      db.purchase_order_lines, db.delivery_discrepancies, db.stocktake_sessions,
      db.stocktake_lines, db.recipes, db.recipe_lines,
    ],
    async () => {
    // Apply the canonical server entity to the local cache.
    if (data && typeof data === 'object') {
      switch (op.entity) {
        case 'order':
        case 'kds':
          if ('id' in data && 'branch_id' in data) {
            await upsertCachedOrder(data as Record<string, unknown> & { id: string; branch_id: string });
          }
          break;
        case 'payment': {
          // Cash payment success — promote pending → confirmed and update order.
          if ('id' in data && 'order_id' in data) {
            const receipt = data.receipt as Record<string, unknown> | null | undefined;
            await applyConfirmedCashPayment({
              client_payment_uuid: op.entity_uuid,
              server_payment: data as Record<string, unknown> & { id: string; order_id: string },
              receipt_number: receipt && typeof receipt === 'object' ? (receipt.receipt_number as string | undefined) ?? null : null,
              user_id: op.user_id ?? null,
            });
          } else if ('id' in data && 'order_id' in data) {
            await upsertCachedPayment(data as Record<string, unknown> & { id: string; order_id: string });
          }
          break;
        }
        case 'table_session': {
          // The server has two `table_session` response shapes:
          //   POST /v1/tables/sessions           → session row  (id = session uuid)
          //   POST /v1/tables/{id}/session/end   → parent table (id = table uuid, no `status`/`table_id`)
          // Route each to the appropriate cache so we don't pollute
          // `table_sessions` with table rows (which previously slipped past
          // the `active_session_count` filter but still cluttered the store).
          const isSessionEnd = /\/v1\/tables\/[^/]+\/session\/end$/.test(op.path);
          if (isSessionEnd && 'id' in data) {
            await markAllLocalSessionsClosedForTable(String(op.branch_id), String((data as Record<string, unknown>).id));
          } else if ('id' in data && 'branch_id' in data) {
            await upsertCachedSession(data as Record<string, unknown> & { id: string; branch_id: string });
          }
          break;
        }
        case 'inventory':
          await applyInventoryPushResponse(op.path, data);
          break;
      }
    }

    if (op.id !== undefined) {
      await db.outbox.delete(op.id);
    }

    await auditInTx({
      user_id: op.user_id ?? null,
      action: `sync.${op.entity}.synced`,
      entity: op.entity,
      entity_uuid: op.entity_uuid,
      detail: { op_id: op.op_id, attempts: op.attempts + 1 },
    });
  });

  if (op.entity === 'payment' && data && typeof data === 'object' && 'order_id' in data) {
    void refreshOrderFromApi(String((data as Record<string, unknown>).order_id));
  }
  // Refund success: server returns { id, amount, payment_id } without order_id.
  // Extract the order_uuid we stored in the op body and refresh.
  if (op.entity === 'payment' && /\/refund$/.test(op.path)) {
    const b = op.body as Record<string, unknown> | null;
    const orderUuid = b?._order_uuid as string | undefined;
    if (orderUuid) void refreshOrderFromApi(orderUuid);
  }

  // Pleasant feedback for cash payments — the cashier knows the temp slip is now real.
  if (op.entity === 'payment' && data && typeof data === 'object') {
    const receipt = data.receipt as Record<string, unknown> | null | undefined;
    const receiptNumber = receipt && typeof receipt === 'object' ? receipt.receipt_number : null;
    if (receiptNumber) {
      emitToast({
        kind: 'info',
        text: `Cash receipt confirmed: ${receiptNumber}`,
        durationMs: 3000,
      });
    }
  }
}

/**
 * Terminal 4xx (validation/forbidden/unauthorized) — the op will NEVER succeed
 * as-is. We MUST NOT silently drop it like we used to (that is what caused
 * offline KDS / order / inventory actions to silently revert on reconnect):
 *
 *   - Move the op to `failed` so the audit drawer can surface it.
 *   - Leave the optimistic local cache untouched so the user doesn't lose the
 *     visual/state they created offline (the cashier can still see what they
 *     did, and re-submit from the drawer).
 *   - Emit a toast with the server's message.
 */
async function onFatalError(
  op: OutboxOp,
  result: { errorCode: string; httpStatus: number; message: string },
): Promise<void> {
  if (op.id === undefined) return;

  await db.transaction('rw', [db.outbox, db.audit], async () => {
    await db.outbox.update(op.id!, {
      status: 'failed',
      last_error: `${result.httpStatus} ${result.errorCode}: ${result.message}`,
    });
    await auditInTx({
      user_id: op.user_id ?? null,
      action: 'sync.op.fatal',
      entity: op.entity,
      entity_uuid: op.entity_uuid,
      detail: {
        op_id: op.op_id,
        http_status: result.httpStatus,
        error_code: result.errorCode,
        message: result.message,
        path: op.path,
        method: op.method,
      },
    });
  });

  emitToast({
    kind: 'warning',
    text:
      result.httpStatus === 401
        ? 'Session expired — please sign in again to resubmit pending changes.'
        : `Server rejected a pending change: ${result.message}. Open the sync tray to review.`,
    durationMs: 6000,
  });
}

async function onTransientError(op: OutboxOp, message: string, retryAfterMs?: number): Promise<void> {
  if (op.id === undefined) return;
  const attempts = op.attempts + 1;
  if (attempts >= MAX_ATTEMPTS) {
    await db.outbox.update(op.id, {
      status: 'failed',
      last_error: message,
    });
    await auditInTx({
      user_id: op.user_id ?? null,
      action: 'sync.op.failed',
      entity: op.entity,
      entity_uuid: op.entity_uuid,
      detail: { op_id: op.op_id, error: message, attempts },
    });
    emitToast({
      kind: 'warning',
      text: `Sync failed after ${attempts} attempts. Tap the badge to review.`,
      durationMs: 6000,
    });
    return;
  }

  const base = nextAttemptAt(attempts);
  const notBefore = retryAfterMs ? Date.now() + retryAfterMs : 0;
  const next_attempt_at = Math.max(base, notBefore);

  await db.outbox.update(op.id, {
    status: 'pending',
    attempts,
    next_attempt_at,
    last_error: message,
  });
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Lifecycle wiring                                                           */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Wires up the standard browser triggers (online, visibilitychange,
 * focus, periodic timer fallback). Safe to call multiple times — it
 * de-dupes via a module-level flag.
 */
export function startEngine(): void {
  if (!browser || engineStarted) return;
  engineStarted = true;

  // Reset any ops that were left in `inflight` by a previous session that crashed
  // or was hard-reloaded. Without this they are invisible to pickNextDrainable
  // (which only reads `pending`) and block all causal dependents forever.
  void db.outbox
    .where('status').equals('inflight')
    .modify({ status: 'pending', next_attempt_at: Date.now() })
    .catch(() => undefined);

  // The `online` listener is the critical one for offline→online recovery —
  // as soon as the browser's network stack reconnects, we push the outbox so
  // offline-created orders, KDS transitions, and cash payments stop lagging
  // behind the 5-minute health-poll interval. Duplicate of the listener in
  // +layout.svelte; wired here too so the engine is self-contained even when
  // the layout isn't mounted (service-worker / background fetch paths).
  window.addEventListener('online', () => triggerDrain('event:online'));
  window.addEventListener('focus', () => triggerDrain('event:focus'));
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') triggerDrain('event:visible');
  });

  // Periodic safety net — every 60s, attempt to drain anything stuck in
  // backoff. Cheap (no-ops if nothing is due).
  setInterval(() => triggerDrain('interval:60s'), 60_000);

  // Best-effort: kick once on startup in case there are pre-existing pending ops.
  triggerDrain('startup');
}

let engineStarted = false;
