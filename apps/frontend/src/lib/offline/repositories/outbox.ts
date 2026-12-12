// Outbox helpers shared by every repository. Centralises the FIFO causality
// rules and the default scheduling of pending ops.
//
// ALL outbox writes MUST happen inside a `db.transaction('rw', ...)` that also
// updates the cache and (typically) appends an audit row. Writes outside a
// transaction risk leaving the local cache and outbox in inconsistent states
// across crashes.

import { db, type OutboxEntity, type OutboxOp } from '$lib/offline/db';

/**
 * Append a new op to the outbox. The drainer picks it up on next tick.
 *
 * @param dependsOnPriorForEntity When true, the op_id of the most-recent
 *   pending op for the same (entity, entity_uuid) is recorded as `causal_after`
 *   so the drainer waits for the predecessor before sending. Use for things
 *   like cancel-after-create where order matters.
 */
export async function enqueueOp(
  op: Omit<OutboxOp, 'id' | 'attempts' | 'next_attempt_at' | 'status' | 'created_at'> & {
    created_at?: number;
    dependsOnPriorForEntity?: boolean;
  },
): Promise<number> {
  const now = Date.now();

  let causalAfter: string | undefined;
  if (op.dependsOnPriorForEntity) {
    const prior = await db.outbox
      .where('[entity+entity_uuid]')
      .equals([op.entity, op.entity_uuid])
      .filter((row) => row.status === 'pending' || row.status === 'inflight')
      .last();
    causalAfter = prior?.op_id;
  }

  return db.outbox.add({
    op_id: op.op_id,
    entity: op.entity,
    entity_uuid: op.entity_uuid,
    method: op.method,
    path: op.path,
    body: op.body,
    expected_version: op.expected_version,
    branch_id: op.branch_id,
    tenant_id: op.tenant_id,
    user_id: op.user_id ?? null,
    created_at: op.created_at ?? now,
    attempts: 0,
    next_attempt_at: now,
    status: 'pending',
    causal_after: causalAfter,
  });
}

/**
 * Quick counters for the OfflineStatusBadge — `pending+inflight` is what we
 * surface as "syncing", `failed+conflict` is what needs human attention.
 */
export async function outboxCounters(): Promise<{ pending: number; inflight: number; failed: number; conflict: number }> {
  const [pending, inflight, failed, conflict] = await Promise.all([
    db.outbox.where('status').equals('pending').count(),
    db.outbox.where('status').equals('inflight').count(),
    db.outbox.where('status').equals('failed').count(),
    db.outbox.where('status').equals('conflict').count(),
  ]);
  return { pending, inflight, failed, conflict };
}

/**
 * Look up pending ops for a single entity. Used by the conflict reconciler to
 * drop stale ops on top of the freshly-pulled server entity.
 */
export async function pendingForEntity(entity: OutboxEntity, entity_uuid: string): Promise<OutboxOp[]> {
  return db.outbox
    .where('[entity+entity_uuid]')
    .equals([entity, entity_uuid])
    .toArray();
}
