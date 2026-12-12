// Menu repository — read-only cache. The POS NEEDS the full active menu
// available offline; the bootstrap endpoint loads it on first launch and the
// pull endpoint refreshes any items the staff have toggled.
//
// Many screens call `GET /v1/menu/items` *without* `full=1` (list-only rows).
// Mirroring those responses used to replace the Dexie payload wholesale and
// strip eager-loaded `variants` / `modifier_groups` from a prior full POS
// fetch — after offline → online → refresh, POS thought every item was "plain"
// and skipped the customize modal. We merge: only fill nested relations from
// the previous row when the incoming JSON omits those keys entirely (Laravel
// leaves them out on slim index responses).

import { db, type CachedMenuItem } from '$lib/offline/db';

/** Preserve nested menu relations when a slim network row omits those keys. */
function mergeMenuItemPayload(
  incoming: Record<string, unknown> & { id: string; branch_id: string },
  prevPayload: Record<string, unknown> | undefined,
): Record<string, unknown> & { id: string; branch_id: string } {
  if (!prevPayload) return incoming;
  const out = { ...incoming } as Record<string, unknown> & { id: string; branch_id: string };
  if (!('variants' in out) && 'variants' in prevPayload) {
    out.variants = prevPayload.variants;
  }
  if (!('modifier_groups' in out)) {
    if ('modifier_groups' in prevPayload) {
      out.modifier_groups = prevPayload.modifier_groups;
    } else if ('modifierGroups' in prevPayload) {
      out.modifier_groups = prevPayload.modifierGroups;
    }
  }
  return out;
}

export async function listMenuItemsCached(branchId: string): Promise<CachedMenuItem[]> {
  return db.menu.where('branch_id').equals(branchId).toArray();
}

export async function getMenuItemCached(uuid: string): Promise<CachedMenuItem | undefined> {
  return db.menu.get(uuid);
}

export async function upsertCachedMenuItem(payload: Record<string, unknown> & { id: string; branch_id: string; version?: number }): Promise<void> {
  const existing = await db.menu.get(String(payload.id));
  const merged = mergeMenuItemPayload(payload, existing?.payload as Record<string, unknown> | undefined);
  await db.menu.put({
    uuid: String(merged.id),
    branch_id: String(merged.branch_id),
    payload: merged,
    version: Number((merged as { version?: unknown }).version ?? payload.version ?? 0),
    updated_at: Date.now(),
  });
}

export async function bulkUpsertCachedMenu(rows: Array<Record<string, unknown> & { id: string; branch_id: string; version?: number }>): Promise<void> {
  const now = Date.now();
  if (rows.length === 0) return;
  const ids = rows.map((r) => String(r.id));
  const existingRows = await db.menu.bulkGet(ids);
  const putRows = rows.map((r, i) => {
    const prev = existingRows[i]?.payload as Record<string, unknown> | undefined;
    const merged = mergeMenuItemPayload(r, prev);
    return {
      uuid: String(merged.id),
      branch_id: String(merged.branch_id),
      payload: merged,
      version: Number((merged as { version?: unknown }).version ?? r.version ?? 0),
      updated_at: now,
    };
  });
  await db.menu.bulkPut(putRows);
}
