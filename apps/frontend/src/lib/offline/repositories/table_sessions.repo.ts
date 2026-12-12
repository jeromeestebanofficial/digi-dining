// Table sessions repository — read-mostly. Sessions are typically opened by
// the server (when a guest scans a QR or staff seats a party); offline we
// cache them and let the engine pull updates. The only offline write we
// support is closing a session (e.g. mark table free) which is idempotent.

import { v4 as uuid } from 'uuid';

import { auditInTx } from '$lib/offline/audit';
import { db, type CachedTableSession } from '$lib/offline/db';
import { emitOfflineMutation } from '$lib/offline/mutation-bus';
import { triggerDrain } from '$lib/offline/sync/engine';

import { enqueueOp } from './outbox';

export async function getSessionCached(uuidVal: string): Promise<CachedTableSession | undefined> {
  return db.table_sessions.get(uuidVal);
}

export async function listActiveSessions(branchId: string): Promise<CachedTableSession[]> {
  const all = await db.table_sessions.where('branch_id').equals(branchId).toArray();
  return all.filter((s) => {
    const status = (s.payload as Record<string, unknown> | null)?.status;
    return status === 'active';
  });
}

export async function upsertCachedSession(payload: Record<string, unknown> & { id: string; branch_id: string; version?: number }): Promise<void> {
  // Defensive: reject payloads that clearly do not describe a session (the
  // server's /v1/tables/{id}/session/end endpoint returns the parent table
  // row, not a session row — upserting that would create a rogue entry keyed
  // by the table uuid). Real session rows always carry at least `status`
  // and `table_id`.
  const hasSessionShape =
    'status' in payload || 'table_id' in payload || 'opened_at' in payload;
  if (!hasSessionShape) return;

  await db.table_sessions.put({
    uuid: String(payload.id),
    branch_id: String(payload.branch_id),
    payload,
    version: Number(payload.version ?? 0),
    updated_at: Date.now(),
    dirty: false,
  });
}

function isPlainObject(v: unknown): v is Record<string, unknown> {
  return typeof v === 'object' && v !== null && !Array.isArray(v);
}

/**
 * After a successful GET /v1/tables (list or single row), keep Dexie
 * `table_sessions` aligned with `formatTable()` so offline GET /v1/tables
 * sees the same `active_session_count` / `active_session` as the server.
 */
export async function mirrorTableOccupancyFromTablesApiResponse(rows: unknown[]): Promise<void> {
  for (const raw of rows) {
    if (!isPlainObject(raw) || !('id' in raw) || !('branch_id' in raw)) continue;
    const tableId = String(raw.id);
    const branchId = String(raw.branch_id);
    if (!tableId || !branchId) continue;

    const count = Number(raw.active_session_count ?? 0);
    const activeSessionRaw = raw.active_session;

    if (isPlainObject(activeSessionRaw) && String(activeSessionRaw.id ?? '')) {
      const sid = String(activeSessionRaw.id);
      const cached = await db.table_sessions.where('branch_id').equals(branchId).toArray();
      for (const s of cached) {
        const p = s.payload as Record<string, unknown> | null;
        if (!p) continue;
        if (String(p.table_id ?? '') !== tableId) continue;
        if (String(p.status ?? '') !== 'active') continue;
        if (p._local_only === true) continue;
        if (s.uuid === sid) continue;
        await db.table_sessions.delete(s.uuid);
      }

      const merged: Record<string, unknown> = {
        ...activeSessionRaw,
        id: sid,
        branch_id: branchId,
        table_id: String(activeSessionRaw.table_id ?? tableId),
      };
      if (raw.tenant_id != null) merged.tenant_id = raw.tenant_id;
      if (merged.status == null || merged.status === '') merged.status = 'active';
      await upsertCachedSession(
        merged as Parameters<typeof upsertCachedSession>[0],
      );
      continue;
    }

    if (count !== 0) continue;

    const cached = await db.table_sessions.where('branch_id').equals(branchId).toArray();
    for (const s of cached) {
      const p = s.payload as Record<string, unknown> | null;
      if (!p) continue;
      if (String(p.table_id ?? '') !== tableId) continue;
      if (String(p.status ?? '') !== 'active') continue;
      if (p._local_only === true) continue;
      await db.table_sessions.delete(s.uuid);
    }
  }
}

/**
 * Close all locally-cached active sessions for a table. Used after the
 * server confirms a `session/end` op so the interceptor stops reporting the
 * table as occupied. Does not enqueue another op — the server is the source
 * of truth here.
 */
export async function markAllLocalSessionsClosedForTable(
  branchId: string,
  tableId: string,
): Promise<void> {
  if (!tableId) return;
  const rows = await db.table_sessions.where('branch_id').equals(branchId).toArray();
  const nowIso = new Date().toISOString();
  const now = Date.now();
  for (const s of rows) {
    const p = s.payload as Record<string, unknown> | null;
    if (!p) continue;
    if (String(p.table_id ?? '') !== tableId) continue;
    if (String(p.status ?? '') !== 'active') continue;
    await db.table_sessions.put({
      ...s,
      payload: { ...p, status: 'closed', closed_at: nowIso },
      updated_at: now,
      dirty: false,
    });
  }
}

/**
 * Return the currently-active session for a table if one exists (local or synced),
 * otherwise create a local offline session row so `/v1/tables` cache reports the
 * table as occupied immediately. We do NOT enqueue a server POST: the subsequent
 * POST /v1/orders carries the local session_id and the server's
 * `TableSessionService::ensureActiveSession` will either adopt it (if the schema
 * allows client UUIDs) or create its own canonical session. On pull-back the
 * local stub is superseded by the server row — we then purge the stub so the
 * two don't coexist.
 */
export async function ensureActiveSessionOffline(input: {
  tenant_id: string;
  branch_id: string;
  table_id: string;
  user_id: string | null;
}): Promise<string> {
  const now = Date.now();
  const nowIso = new Date(now).toISOString();

  const existing = (await db.table_sessions
    .where('branch_id').equals(input.branch_id)
    .toArray())
    .find((s) => {
      const p = s.payload as Record<string, unknown> | null;
      if (!p) return false;
      return String(p.table_id ?? '') === input.table_id && String(p.status ?? '') === 'active';
    });

  if (existing) return existing.uuid;

  const sessionUuid = uuid();
  const payload: Record<string, unknown> = {
    id: sessionUuid,
    tenant_id: input.tenant_id,
    branch_id: input.branch_id,
    table_id: input.table_id,
    status: 'active',
    opened_at: nowIso,
    opened_by: input.user_id,
    version: 0,
    _local_only: true,
  };

  await db.table_sessions.put({
    uuid: sessionUuid,
    branch_id: input.branch_id,
    payload,
    version: 0,
    updated_at: now,
    dirty: true,
  });

  emitOfflineMutation({
    kind: 'table_session.ensure',
    entity_uuid: sessionUuid,
    branch_id: input.branch_id,
    table_id: input.table_id,
  });

  return sessionUuid;
}

/**
 * Remove any local-only session stubs for a table once the server returns the
 * canonical session row on pull. Called by the orders repo after it observes a
 * synced order whose server session_id differs from its local stub.
 */
export async function purgeLocalOnlySessionsForTable(
  branchId: string,
  tableId: string,
  keepSessionId: string,
): Promise<void> {
  const rows = await db.table_sessions.where('branch_id').equals(branchId).toArray();
  const toDelete: string[] = [];
  for (const s of rows) {
    if (s.uuid === keepSessionId) continue;
    const p = s.payload as Record<string, unknown> | null;
    if (!p || !p._local_only) continue;
    if (String(p.table_id ?? '') !== tableId) continue;
    toDelete.push(s.uuid);
  }
  if (toDelete.length) await db.table_sessions.bulkDelete(toDelete);
}

/**
 * Mark any active local `table_sessions` rows attached to this order as
 * closed, but do NOT enqueue a server op — the authoritative order
 * transition (served / canceled / voided) already being enqueued is what
 * the server uses to decide whether the table can be freed. Local close is
 * purely optimistic so `/v1/tables` cache shows `active_session_count = 0`
 * until the server pulls back the canonical state.
 *
 * Scope: only closes the session whose `order_id` equals this order. If the
 * same session is shared with another non-terminal local order (split
 * check, open tab), we leave it active.
 */
export async function closeSessionsForOrderOffline(input: {
  order_uuid: string;
  branch_id: string;
  table_id: string | null;
  user_id: string | null;
}): Promise<void> {
  if (!input.table_id) return;
  const now = Date.now();
  const nowIso = new Date(now).toISOString();

  const sessions = await db.table_sessions
    .where('branch_id').equals(input.branch_id)
    .toArray();

  const tableId = input.table_id;

  // Candidate sessions: active, same table. We only close them if no OTHER
  // order on the same table is still non-terminal.
  const candidates = sessions.filter((s) => {
    const p = s.payload as Record<string, unknown> | null;
    if (!p) return false;
    if (String(p.status ?? '') !== 'active') return false;
    return String(p.table_id ?? '') === tableId;
  });

  if (!candidates.length) return;

  const TERMINAL = new Set(['served', 'canceled', 'voided']);
  const orders = await db.orders
    .where('branch_id').equals(input.branch_id)
    .toArray();
  const otherOpenOnTable = orders.some((o) => {
    const p = o.payload as Record<string, unknown> | null;
    if (!p) return false;
    if (String(p.id ?? '') === input.order_uuid) return false;
    if (String(p.table_id ?? '') !== tableId) return false;
    return !TERMINAL.has(String(p.status ?? ''));
  });
  if (otherOpenOnTable) return;

  let closed = 0;
  for (const s of candidates) {
    const payload = {
      ...(s.payload as Record<string, unknown>),
      status: 'closed',
      closed_at: nowIso,
      closed_by: input.user_id,
    };
    await db.table_sessions.put({ ...s, payload, updated_at: now, dirty: true });
    closed += 1;
  }

  if (closed > 0) {
    emitOfflineMutation({
      kind: 'table_session.end',
      entity_uuid: tableId,
      branch_id: input.branch_id,
      table_id: tableId,
    });
  }
}

/**
 * End all active sessions for a table (staff "mark available" button).
 * Mirrors `POST /v1/tables/{id}/session/end` (`TableController::endSessions`).
 * The server refuses if non-terminal orders exist; we mirror that check
 * locally before enqueueing.
 */
export async function endSessionForTableOffline(input: {
  table_id: string;
  branch_id: string;
  tenant_id: string;
  user_id: string | null;
}): Promise<{ closed: number }> {
  const opId = uuid();
  const now = Date.now();
  const nowIso = new Date(now).toISOString();

  let closed = 0;

  await db.transaction('rw', db.table_sessions, db.orders, db.outbox, db.audit, async () => {
    // Server parity: refuse if there are non-terminal orders on this table.
    const TERMINAL = new Set(['served', 'canceled', 'voided']);
    const orders = await db.orders
      .where('branch_id').equals(input.branch_id)
      .toArray();
    const hasOpen = orders.some((o) => {
      const p = o.payload as Record<string, unknown> | null;
      if (!p) return false;
      if (String(p.table_id ?? '') !== input.table_id) return false;
      return !TERMINAL.has(String(p.status ?? ''));
    });
    if (hasOpen) {
      throw new Error(
        'Complete or cancel open orders for this table before marking it available.',
      );
    }

    const sessions = await db.table_sessions
      .where('branch_id').equals(input.branch_id)
      .toArray();
    const active = sessions.filter((s) => {
      const p = s.payload as Record<string, unknown> | null;
      if (!p) return false;
      return (
        String(p.status ?? '') === 'active' &&
        String(p.table_id ?? '') === input.table_id
      );
    });

    for (const s of active) {
      const payload = {
        ...(s.payload as Record<string, unknown>),
        status: 'closed',
        closed_at: nowIso,
        closed_by: input.user_id,
      };
      await db.table_sessions.put({ ...s, payload, updated_at: now, dirty: true });
      closed += 1;
    }

    await enqueueOp({
      op_id: opId,
      entity: 'table_session',
      entity_uuid: input.table_id,
      method: 'POST',
      path: `/v1/tables/${input.table_id}/session/end`,
      body: { branch_id: input.branch_id },
      expected_version: null,
      branch_id: input.branch_id,
      tenant_id: input.tenant_id,
      user_id: input.user_id ?? null,
      dependsOnPriorForEntity: true,
    });

    await auditInTx({
      user_id: input.user_id,
      action: 'table_session.end.offline',
      entity: 'table_session',
      entity_uuid: input.table_id,
      detail: { table_id: input.table_id, closed },
    });
  });

  emitOfflineMutation({
    kind: 'table_session.end',
    entity_uuid: input.table_id,
    branch_id: input.branch_id,
    table_id: input.table_id,
  });
  triggerDrain('repo:table_session.end');
  return { closed };
}
