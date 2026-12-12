/**
 * Canonical Dexie cache writes for server-shaped entities.
 * Every path that mirrors an order (bootstrap, pull, GET mirror, sync onSuccess,
 * conflict 409 `current`, batch-push mirror) should go through these helpers so
 * `CachedEntity.version` stays aligned with `payload.version` and duplicate
 * row shapes are not written.
 */

import { db, type CachedOrder, type CachedPayment, type CachedTableSession } from '$lib/offline/db';

export function orderPayloadFromUnknown(row: Record<string, unknown>): Record<string, unknown> & { id: string; branch_id: string; version?: number } {
  const id = String(row.id ?? '');
  const branch_id = String(row.branch_id ?? '');
  if (!id || !branch_id) {
    throw new Error('cache-upsert: order row missing id or branch_id');
  }
  return row as Record<string, unknown> & { id: string; branch_id: string; version?: number };
}

/** Normalized `orders` table row (Dexie key = server order id). */
export function toCachedOrderRow(
  payload: Record<string, unknown> & { id: string; branch_id: string; version?: number },
  opts: { dirty?: boolean } = {},
): CachedOrder {
  const ver = Number(payload.version ?? 0);
  return {
    uuid: String(payload.id),
    branch_id: String(payload.branch_id),
    payload,
    version: ver,
    updated_at: Date.now(),
    dirty: opts.dirty ?? false,
  };
}

export async function upsertCachedOrderCanonical(
  payload: Record<string, unknown> & { id: string; branch_id: string; version?: number },
  opts: { dirty?: boolean } = {},
): Promise<void> {
  const existing = await db.orders.get(String(payload.id));
  await db.orders.put(toCachedOrderRow(payload, opts));

  // Server has now assigned a canonical `session_id` (and possibly a table
  // assignment) — purge any local `_local_only` session stubs we created
  // optimistically so the table-occupation count doesn't double-report.
  // Only do this on server-wins writes (dirty === false).
  if (opts.dirty === false) {
    const serverSessionId = payload.session_id ? String(payload.session_id) : null;
    const prevSessionId = existing
      ? String(((existing.payload as Record<string, unknown> | undefined)?.session_id) ?? '')
      : '';
    const tableId = payload.table_id ? String(payload.table_id) : null;
    const branchId = String(payload.branch_id);

    // If the local order had a session_id and the server either returned a
    // different one OR the local one was a local-only stub, drop the stub(s).
    if (tableId && branchId && (prevSessionId || serverSessionId)) {
      const rows = await db.table_sessions.where('branch_id').equals(branchId).toArray();
      const toDelete: string[] = [];
      for (const s of rows) {
        if (s.uuid === serverSessionId) continue;
        const p = s.payload as Record<string, unknown> | null;
        if (!p || !p._local_only) continue;
        if (String(p.table_id ?? '') !== tableId) continue;
        toDelete.push(s.uuid);
      }
      if (toDelete.length) await db.table_sessions.bulkDelete(toDelete);
    }
  }
}

export async function upsertCachedPaymentCanonical(
  payload: Record<string, unknown> & { id: string; order_id: string; version?: number },
): Promise<void> {
  const order = await db.orders.get(String(payload.order_id));
  const ver = Number(payload.version ?? 0);
  await db.payments.put({
    uuid: String(payload.id),
    branch_id: order?.branch_id ?? '',
    payload,
    version: ver,
    updated_at: Date.now(),
    dirty: false,
  });
}

export async function upsertCachedSessionCanonical(
  payload: Record<string, unknown> & { id: string; branch_id: string; version?: number },
): Promise<void> {
  const ver = Number(payload.version ?? 0);
  await db.table_sessions.put({
    uuid: String(payload.id),
    branch_id: String(payload.branch_id),
    payload,
    version: ver,
    updated_at: Date.now(),
    dirty: false,
  });
}
