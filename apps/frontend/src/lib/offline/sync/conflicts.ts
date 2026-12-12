// Server-wins conflict reconciliation.
//
// When the server returns 409 + `error_code: 'version_conflict'` (or
// 'order_locked_paid' / 'idempotency_key_reused'), the engine calls
// `reconcileConflict()` which:
//   1. Drops the failing op from the outbox.
//   2. Replaces the local cache row with the canonical entity from the response.
//   3. Appends an audit row (`sync.conflict.server_won`).
//   4. Pushes a non-blocking toast: "Order already updated on another device".
//   5. Triggers a UI refresh (the cache write itself triggers Dexie liveQuery).
//
// This is a hard line: we NEVER prompt the user "do you want to retry?" — the
// remote side is canonical and we surrender immediately. Per the user's
// requirements, the only feedback is a non-blocking toast + auto-refresh.

import { writable } from 'svelte/store';

import { auditInTx } from '$lib/offline/audit';
import { db, type OutboxOp } from '$lib/offline/db';
import { upsertCachedOrder, refreshOrderFromApi } from '$lib/offline/repositories/orders.repo';
import { upsertCachedPayment } from '$lib/offline/repositories/payments.repo';
import { upsertCachedSession } from '$lib/offline/repositories/table_sessions.repo';
import { applyInventoryPushResponse } from '$lib/offline/repositories/inventory.repo';

/* ────────────────────────────────────────────────────────────────────────── */
/* Toast plumbing (decoupled from any UI library)                              */
/* ────────────────────────────────────────────────────────────────────────── */

export type ConflictToast = {
  id: string;
  kind: 'info' | 'warning' | 'error';
  text: string;
  durationMs: number;
  at: number;
};

/**
 * Live store of conflict toasts. The OfflineStatusBadge subscribes to this and
 * renders ephemeral notifications above the layout. Components that emit
 * toasts append; the renderer is responsible for pruning expired entries.
 */
export const conflictToasts = writable<ConflictToast[]>([]);

export function emitToast(toast: Omit<ConflictToast, 'id' | 'at'>): void {
  const entry: ConflictToast = {
    id: crypto.randomUUID(),
    at: Date.now(),
    ...toast,
  };
  conflictToasts.update((s) => [...s, entry]);
  // Self-prune after duration to keep the store small in long sessions.
  setTimeout(() => {
    conflictToasts.update((s) => s.filter((t) => t.id !== entry.id));
  }, toast.durationMs + 250);
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Reconciler                                                                  */
/* ────────────────────────────────────────────────────────────────────────── */

const FRIENDLY_MESSAGES: Record<string, (entity: string) => string> = {
  version_conflict: (e) => `${entityLabel(e)} was updated on another device — refreshed.`,
  order_locked_paid: () => `Order is already paid on another device — your change was dropped.`,
  idempotency_key_reused: () => `Duplicate request was ignored.`,
};

function entityLabel(entity: string): string {
  switch (entity) {
    case 'order':         return 'Order';
    case 'payment':       return 'Payment';
    case 'table_session': return 'Table session';
    case 'kds':           return 'KDS ticket';
    case 'inventory':     return 'Inventory';
    default:              return entity;
  }
}

/**
 * Apply the canonical entity to the local cache and drop the failing op.
 * Called by the engine for any 409 response that carries a `current` entity.
 */
export async function reconcileConflict(input: {
  op: OutboxOp;
  errorCode: string;
  current: Record<string, unknown> | null;
  user_id: string | null;
}): Promise<void> {
  await db.transaction(
    'rw',
    [
      db.orders, db.payments, db.table_sessions, db.outbox, db.audit,
      db.inventory_catalog, db.inventory_items, db.inventory_lots, db.stock_movements,
      db.stock_alerts, db.suppliers, db.purchase_orders, db.purchase_order_lines,
      db.stocktake_sessions, db.stocktake_lines, db.recipes, db.recipe_lines,
    ],
    async () => {
    if (input.current) {
      // Route the canonical payload to the right repo upsert. Server returns the
      // FULL entity on conflict so we replace whatever optimistic row we had.
      switch (input.op.entity) {
        case 'order':
        case 'kds':
          await upsertCachedOrder(input.current as Record<string, unknown> & { id: string; branch_id: string });
          break;
        case 'payment':
          await upsertCachedPayment(input.current as Record<string, unknown> & { id: string; order_id: string });
          break;
        case 'table_session':
          await upsertCachedSession(input.current as Record<string, unknown> & { id: string; branch_id: string });
          break;
        case 'inventory':
          await applyInventoryPushResponse(input.op.path, input.current);
          break;
      }
    }

    if (input.op.id !== undefined) {
      await db.outbox.delete(input.op.id);
    }

    await auditInTx({
      user_id: input.user_id,
      action: 'sync.conflict.server_won',
      entity: input.op.entity,
      entity_uuid: input.op.entity_uuid,
      detail: { error_code: input.errorCode, op_id: input.op.op_id },
    });
  });

  if (input.op.entity === 'payment' && input.current && typeof input.current.order_id === 'string') {
    void refreshOrderFromApi(String(input.current.order_id));
  }

  const friendly = FRIENDLY_MESSAGES[input.errorCode];
  emitToast({
    kind: 'info',
    text: friendly ? friendly(input.op.entity) : `Update was rejected by the server (${input.errorCode}).`,
    durationMs: 4000,
  });
}
