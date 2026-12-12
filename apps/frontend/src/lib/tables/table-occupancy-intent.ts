/**
 * Tracks the cashier's latest "mark occupied / mark available" intent per
 * table so the UI does not flicker when:
 *   - SWR serves a stale tables snapshot from localStorage, then catches up
 *     seconds later in the background, or
 *   - Dexie `table_sessions` and GET `/v1/tables` briefly disagree after sync.
 *
 * Intent is merged on top of the server list until the server matches the
 * desired occupancy, then the entry is pruned. Frontend wins for a bounded
 * window (`INTENT_TTL_MS`), then we trust the server again.
 */

import type { RestaurantTable } from '$lib/types/table.types';
import { getMeta, setMeta } from '$lib/offline/db';

const META_PREFIX = 'table_occ_intents:';

/** Long enough to survive slow 3G + background SWR revalidation; bounded to avoid stale forever. */
const INTENT_TTL_MS = 25 * 60 * 1000;

/**
 * How long an **`occupied`** intent may override a disagreeing server (stale
 * list still showing "available" right after we open a session).
 */
const SERVER_CATCH_UP_MS = 30_000;

/**
 * How long an **`available`** intent may override a server row that still
 * shows occupied — only covers read lag / SWR right after `session/end`.
 * After this, if the API still reports occupied, we trust it (re-seat, QR,
 * another device) and stop hiding a real session.
 */
const AVAILABLE_AFTER_END_GRACE_MS = 15_000;

export type TableOccDesired = 'occupied' | 'available';

type OccIntent = { desired: TableOccDesired; at: number };

function expireOld(all: Record<string, OccIntent>): Record<string, OccIntent> {
  const now = Date.now();
  const out: Record<string, OccIntent> = {};
  for (const [id, v] of Object.entries(all)) {
    if (now - v.at <= INTENT_TTL_MS) out[id] = v;
  }
  return out;
}

function metaKey(branchId: string): string {
  return META_PREFIX + branchId;
}

export async function recordTableOccupancyIntent(
  branchId: string,
  tableId: string,
  desired: TableOccDesired,
): Promise<void> {
  const key = metaKey(branchId);
  const all = expireOld(await getMeta<Record<string, OccIntent>>(key, {}));
  all[tableId] = { desired, at: Date.now() };
  await setMeta(key, all);
}

/**
 * Remove intents where the server list already matches what the user asked for.
 */
export async function pruneResolvedTableOccupancyIntents(
  branchId: string,
  serverTables: RestaurantTable[],
): Promise<void> {
  const key = metaKey(branchId);
  let all = expireOld(await getMeta<Record<string, OccIntent>>(key, {}));
  let changed = false;
  const now = Date.now();
  for (const t of serverTables) {
    const intent = all[t.id];
    if (!intent) continue;
    const serverOcc = (t.active_session_count ?? 0) > 0;
    const intentOcc = intent.desired === 'occupied';
    const age = now - intent.at;
    const availableVersusOccupied =
      intent.desired === 'available' && serverOcc && age > AVAILABLE_AFTER_END_GRACE_MS;
    // Prune when server already reflects our intent (normal fast-path), OR when
    // the intent is too old to legitimately override the server, OR when a
    // stale "available" intent would hide a session the server already has again.
    if (intentOcc === serverOcc || age > SERVER_CATCH_UP_MS || availableVersusOccupied) {
      delete all[t.id];
      changed = true;
    }
  }
  if (changed) await setMeta(key, all);
}

/** Apply a single intent row on top of the API shape (read-time merge). */
export function applyOccupancyIntentToTable(
  t: RestaurantTable,
  intent: OccIntent | undefined,
): RestaurantTable {
  if (!intent) return t;
  const age = Date.now() - intent.at;
  if (age > INTENT_TTL_MS) return t;
  // Once the catch-up window passes, trust the server over our intent. Prune
  // should have already removed the entry but this is a read-time safety guard.
  if (age > SERVER_CATCH_UP_MS) return t;
  const serverOcc = (t.active_session_count ?? 0) > 0;
  if (intent.desired === 'occupied' && !serverOcc) {
    return {
      ...t,
      active_session_count: Math.max(t.active_session_count ?? 0, 1),
      active_session: t.active_session ?? {
        id: '',
        status: 'active',
        opened_at: new Date(intent.at).toISOString(),
        seat_timer_started_at: null,
        seat_timer_deadline_at: null,
      },
    };
  }
  if (intent.desired === 'available' && serverOcc) {
    if (age > AVAILABLE_AFTER_END_GRACE_MS) return t;
    return { ...t, active_session_count: 0, active_session: null };
  }
  return t;
}

/**
 * Prune resolved intents, then merge remaining intents into the server list.
 */
export async function mergeTablesListWithOccupancyIntents(
  branchId: string | null | undefined,
  serverTables: RestaurantTable[],
): Promise<RestaurantTable[]> {
  if (!branchId || serverTables.length === 0) return serverTables;
  await pruneResolvedTableOccupancyIntents(branchId, serverTables);
  const intents = expireOld(await getMeta<Record<string, OccIntent>>(metaKey(branchId), {}));
  return serverTables.map((t) => applyOccupancyIntentToTable(t, intents[t.id]));
}

export async function mergeSingleTableWithOccupancyIntents(
  branchId: string | null | undefined,
  table: RestaurantTable,
): Promise<RestaurantTable> {
  if (!branchId) return table;
  const [out] = await mergeTablesListWithOccupancyIntents(branchId, [table]);
  return out ?? table;
}
