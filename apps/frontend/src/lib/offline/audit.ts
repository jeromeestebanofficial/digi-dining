// Local audit log helper. Append-only ring buffer (pruned to ~5k rows) so we
// can show a forensic AuditDrawer to managers without growing IndexedDB.
//
// The audit log is intentionally write-only from the application's POV: nothing
// reads from it for behavioural decisions, only for human inspection.

import { db, type AuditEntry } from './db';

export async function audit(entry: Omit<AuditEntry, 'id' | 'at'> & { at?: number }): Promise<void> {
  await db.audit.add({
    at: entry.at ?? Date.now(),
    user_id: entry.user_id,
    action: entry.action,
    entity: entry.entity,
    entity_uuid: entry.entity_uuid,
    detail: entry.detail,
  });
}

/**
 * Same as `audit()` but accepts a Dexie transaction context — call this when
 * you're already inside a `db.transaction('rw', ...)` so the audit row is
 * part of the same atomic commit as the cache + outbox writes.
 */
export async function auditInTx(entry: Omit<AuditEntry, 'id' | 'at'> & { at?: number }): Promise<void> {
  // Inside an active Dexie transaction `db.audit.add` automatically participates.
  await db.audit.add({
    at: entry.at ?? Date.now(),
    user_id: entry.user_id,
    action: entry.action,
    entity: entry.entity,
    entity_uuid: entry.entity_uuid,
    detail: entry.detail,
  });
}

export async function recentAuditEntries(limit = 100): Promise<AuditEntry[]> {
  return db.audit.orderBy('at').reverse().limit(limit).toArray();
}
