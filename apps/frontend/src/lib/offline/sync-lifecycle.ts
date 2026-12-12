// Offline sync lifecycle — bootstrap, delta pull, push orchestration.
//
// Responsibilities:
//   initializeOffline()       Bootstrap state machine (Fix 18)
//   bootstrapFullDatabase()   Chunked full snapshot (Fix 19)
//   pullFromServer()          Delta sync for ALL tables (Fix 3, Fix 21)
//   pushToServer()            Outbox drain + pull after push (Fix 5)
//   periodicOrphanCleanup()   Referential integrity sweep (Fix 17)
//   acquireEditLock()         Optimistic edit lock per order (Fix 20)
//   requestPersistentStorage() Prevent iOS/Android eviction (Fix 22)
//   ensureDeviceId()          Dexie-backed device id shim (Fix 10)
//
// The legacy sync/engine.ts continues to power the per-op FIFO outbox drainer.

import { writable } from 'svelte/store';
import { browser } from '$app/environment';
import { APP_CONFIG } from '$lib/config/app.config';
import { db, type SyncState, META_KEYS } from '$lib/offline/db';
import { get } from 'svelte/store';
import { activeBranchId } from '$lib/stores/branch.store';
import { orderPayloadFromUnknown, toCachedOrderRow } from '$lib/offline/repositories/cache-upsert';
import { drainOnce, outboxDrainActive } from '$lib/offline/sync/engine';
import { isEffectiveOffline } from '$lib/offline/sync-health';
import { getDeviceId, deviceIdSync } from '$lib/offline/device';

export { drainOnce, outboxDrainActive };

/* ────────────────────────────────────────────────────────────────────────── */
/* Public stores                                                               */
/* ────────────────────────────────────────────────────────────────────────── */

export const syncState = writable<SyncState>('uninitialized');
export const bootstrapProgress = writable<{ table: string; pct: number } | null>(null);
export const syncConflicts = writable<{ entry: unknown; result: unknown }[]>([]);

/* ────────────────────────────────────────────────────────────────────────── */
/* Device ID (Fix 10)                                                         */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Synchronous compat shim — returns the Dexie-cached device ID if already
 * loaded, empty string otherwise. Prefer `await getDeviceId()` from
 * `$lib/offline/device` for any call site that can be async.
 */
export function ensureDeviceId(): string {
  return deviceIdSync() ?? '';
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Persistent storage (Fix 22)                                                */
/* ────────────────────────────────────────────────────────────────────────── */

async function requestPersistentStorage(): Promise<void> {
  if (!browser) return;
  try {
    if (navigator.storage?.persist) {
      const granted = await navigator.storage.persist();
      if (!granted) {
        await db.meta.put({ key: META_KEYS.STORAGE_PERSIST_DENIED, value: true, updated_at: Date.now() });
      }
    }
  } catch {
    // Best-effort — never block init.
  }
  // Capacitor native path: the platform module handles filesystem mkdir.
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Internal fetch helper                                                       */
/* ────────────────────────────────────────────────────────────────────────── */

async function apiFetch(path: string, init?: RequestInit): Promise<Record<string, unknown>> {
  const token = browser ? localStorage.getItem('dd_token') : null;
  const branchId = browser ? get(activeBranchId) : null;
  const deviceId = await getDeviceId();

  const url = `${APP_CONFIG.apiBaseUrl}${path}`;
  const res = await fetch(url, {
    ...init,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(branchId ? { 'X-Branch-ID': branchId } : {}),
      'X-Device-ID': deviceId,
      ...(init?.headers as Record<string, string> | undefined),
    },
    body: init?.body ? (typeof init.body === 'string' ? init.body : JSON.stringify(init.body)) : undefined,
  });

  if (!res.ok) {
    const err = await res.json().catch(() => ({})) as Record<string, unknown>;
    throw Object.assign(new Error(String(err.message ?? `HTTP ${res.status}`)), { status: res.status, body: err });
  }
  return res.json() as Promise<Record<string, unknown>>;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Bootstrap state machine (Fix 18)                                           */
/* ────────────────────────────────────────────────────────────────────────── */

export async function initializeOffline(branchId: string): Promise<void> {
  if (!browser) return;
  await requestPersistentStorage();
  await getDeviceId();

  const meta = await db.meta.get(META_KEYS.SYNC_STATE);
  // Treat 'syncing' the same as 'uninitialized': a previous bootstrap that
  // crashed leaves state as 'syncing' in Dexie. Without this check the else
  // branch would set state to 'ready' on the next launch even though the
  // database is empty, causing every offline read to silently return nothing.
  if (!meta || meta.value === 'uninitialized' || meta.value === 'syncing') {
    await bootstrapFullDatabase(branchId);
  } else if (meta.value === 'stale') {
    // 'stale' is set when a menu version change was detected mid-session but
    // local mutations still blocked a full re-bootstrap.
    const blocked = await menuBootstrapBlocked();
    if (!blocked) {
      await bootstrapFullDatabase(branchId);
    } else {
      syncState.set('stale');
      void pullFromServer(branchId);
    }
  } else {
    syncState.set('ready');
    void pullFromServer(branchId); // background refresh
  }
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Chunked bootstrap (Fix 19)                                                 */
/* ────────────────────────────────────────────────────────────────────────── */

type RawRow = Record<string, unknown>;

const INV_TABLES = [
  'inventory_catalog',
  'inventory_items',
  'inventory_lots',
  'stock_movements',
  'stock_alerts',
  'daily_inventory_snapshots',
  'suppliers',
  'purchase_orders',
  'purchase_order_lines',
  'delivery_discrepancies',
  'stocktake_sessions',
  'stocktake_lines',
  'recipes',
  'recipe_lines',
] as const;

function asIdMirrorRow(r: RawRow): RawRow {
  return { ...r, id: String(r.id) };
}

/**
 * Transforms raw server rows (which use `id` as PK) into the shape each Dexie
 * table expects (key path `uuid`, plus renamed FK index fields).
 * V1 tables (orders, payments, table_sessions) also get the CachedEntity envelope.
 */
function mapRowsForTable(table: string, rows: RawRow[]): RawRow[] {
  const withUuid = (r: RawRow): RawRow => ({ ...r, uuid: String(r.id) });
  switch (table) {
    case 'orders':
      return rows.map((o) =>
        toCachedOrderRow(orderPayloadFromUnknown(o as RawRow), { dirty: false }) as unknown as RawRow,
      );
    case 'payments':
      return rows.map(p => ({
        uuid: String(p.id), branch_id: String(p.branch_id ?? ''),
        payload: p, version: Number(p.version ?? 0), updated_at: Date.now(), dirty: false,
      }));
    case 'table_sessions':
      return rows.map(s => ({
        uuid: String(s.id), branch_id: String(s.branch_id ?? ''),
        payload: s, version: Number(s.version ?? 0), updated_at: Date.now(), dirty: false,
      }));
    case 'order_items':
      return rows.map(i => ({ ...i, uuid: String(i.id), order_uuid: String(i.order_id) }));
    case 'order_item_modifiers':
      return rows.map(m => ({ ...m, uuid: String(m.id), order_item_uuid: String(m.order_item_id) }));
    case 'order_item_variants':
      return rows.map(v => ({ ...v, uuid: String(v.id), order_item_uuid: String(v.order_item_id) }));
    case 'order_status_history':
      return rows.map(h => ({ ...h, uuid: String(h.id), order_uuid: String(h.order_id) }));
    case 'kds_bump_log':
      return rows.map(k => ({ ...k, uuid: String(k.id), order_uuid: String(k.order_id) }));
    case 'menu_items':
      return rows.map(m => ({ ...m, uuid: String(m.id), category_uuid: String(m.category_id ?? '') }));
    case 'menu_item_variants':
      return rows.map(v => ({ ...v, uuid: String(v.id), menu_item_uuid: String(v.menu_item_id) }));
    case 'modifiers':
      return rows.map(m => ({ ...m, uuid: String(m.id), modifier_group_uuid: String(m.modifier_group_id) }));
    default:
      if ((INV_TABLES as readonly string[]).includes(table)) {
        return rows.map(asIdMirrorRow);
      }
      // tenant, branch, users, restaurant_tables, menu_categories, modifier_groups,
      // tax_rates, tax_groups, discount_codes — simple id → uuid rename
      return rows.map(withUuid);
  }
}

const BOOTSTRAP_TABLES = [
  'tenant', 'branch', 'users', 'restaurant_tables', 'tax_rates', 'tax_groups',
  'discount_codes', 'menu_categories', 'menu_items', 'menu_item_variants',
  'modifier_groups', 'modifiers', 'orders', 'order_items',
  'order_item_modifiers', 'order_item_variants', 'order_status_history',
  'payments', 'kds_bump_log', 'table_sessions',
  ...INV_TABLES,
] as const;

export async function bootstrapFullDatabase(branchId: string): Promise<void> {
  syncState.set('syncing');
  await db.meta.put({ key: META_KEYS.SYNC_STATE, value: 'syncing', updated_at: Date.now() });
  bootstrapProgress.set({ table: 'starting', pct: 0 });

  let page = 1;
  let cursors: Record<string, number | string> = {};
  let hasMore = true;
  let menuVersion = 0;

  try {
    while (hasMore) {
      const branchQ = branchId ? `&branch_id=${encodeURIComponent(branchId)}` : '';
      const deviceId = await getDeviceId();
      const chunk = await apiFetch(
        `/v1/sync/bootstrap?page=${page}&per_page=500${branchQ}&device_id=${deviceId}`
      );

      await db.transaction(
        'rw',
        [
          db.orders, db.order_items, db.order_item_modifiers, db.order_item_variants,
          db.order_status_history, db.payments, db.kds_bump_log, db.table_sessions,
          db.menu_categories, db.menu_items, db.menu_item_variants,
          db.modifier_groups, db.modifiers, db.tax_rates, db.tax_groups,
          db.discount_codes, db.users, db.branch, db.tenant,
          db.branch_settings, db.tenant_settings, db.restaurant_tables,
          db.inventory_catalog, db.inventory_items, db.inventory_lots, db.stock_movements,
          db.stock_alerts, db.daily_inventory_snapshots, db.suppliers, db.purchase_orders,
          db.purchase_order_lines, db.delivery_discrepancies, db.stocktake_sessions,
          db.stocktake_lines, db.recipes, db.recipe_lines,
        ],
        async () => {
          for (const table of BOOTSTRAP_TABLES) {
            const raw = (chunk as Record<string, unknown>)[table];
            const rows = Array.isArray(raw) ? raw : (raw && typeof raw === 'object' ? [raw] : []);
            if (rows.length > 0) {
              const mapped = mapRowsForTable(table, rows as RawRow[]);
              await (db as unknown as Record<string, { bulkPut: (rows: unknown[]) => Promise<unknown> }>)[table].bulkPut(mapped);
            }
          }

          // branch_settings and tenant_settings are key→value maps
          const bs = (chunk as Record<string, unknown>).branch_settings;
          if (bs && typeof bs === 'object' && !Array.isArray(bs)) {
            await db.branch_settings.bulkPut(
              Object.entries(bs as Record<string, unknown>).map(([key, value]) => ({ key, value }))
            );
          }
          const ts = (chunk as Record<string, unknown>).tenant_settings;
          if (ts && typeof ts === 'object' && !Array.isArray(ts)) {
            await db.tenant_settings.bulkPut(
              Object.entries(ts as Record<string, unknown>).map(([key, value]) => ({ key, value }))
            );
          }
        }
      );

      cursors = { ...cursors, ...((chunk as Record<string, unknown>).cursors as Record<string, number | string> ?? {}) };
      menuVersion = Number((chunk as Record<string, unknown>).menu_version ?? menuVersion);
      hasMore = Boolean((chunk as Record<string, unknown>).has_more);
      page++;
      bootstrapProgress.set({ table: 'all', pct: hasMore ? Math.min(95, (page - 1) * 20) : 100 });
    }

    await db.meta.bulkPut([
      { key: META_KEYS.SYNC_STATE,   value: 'ready',      updated_at: Date.now() },
      { key: META_KEYS.CURSORS,      value: cursors,       updated_at: Date.now() },
      { key: META_KEYS.MENU_VERSION, value: menuVersion,   updated_at: Date.now() },
      { key: META_KEYS.LAST_BOOTSTRAP, value: Date.now(), updated_at: Date.now() },
    ]);
    await db.meta.delete(META_KEYS.LAST_SYNC_SEQ);
    syncState.set('ready');
    bootstrapProgress.set(null);
  } catch (err) {
    console.error('[sync-lifecycle] bootstrap failed', err);
    // Leave state as 'syncing' so next launch retries.
    bootstrapProgress.set(null);
    throw err;
  }
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Delta pull — all tables + cascading deletes + menu version check            */
/* (Fix 3, Fix 4, Fix 17, Fix 21)                                             */
/* ────────────────────────────────────────────────────────────────────────── */

interface DeltaResponse {
  deltas: {
    orders?: unknown[];
    order_items?: unknown[];
    order_item_modifiers?: unknown[];
    order_item_variants?: unknown[];
    order_status_history?: unknown[];
    payments?: unknown[];
    kds_bump_log?: unknown[];
    menu_items?: unknown[];
    menu_item_variants?: unknown[];
    modifier_groups?: unknown[];
    modifiers?: unknown[];
    tax_rates?: unknown[];
    tax_groups?: unknown[];
    discount_codes?: unknown[];
    users?: unknown[];
    inventory_catalog?: unknown[];
    inventory_items?: unknown[];
    inventory_lots?: unknown[];
    stock_movements?: unknown[];
    stock_alerts?: unknown[];
    daily_inventory_snapshots?: unknown[];
    suppliers?: unknown[];
    purchase_orders?: unknown[];
    purchase_order_lines?: unknown[];
    delivery_discrepancies?: unknown[];
    stocktake_sessions?: unknown[];
    stocktake_lines?: unknown[];
    recipes?: unknown[];
    recipe_lines?: unknown[];
  };
  // Top-level deleted IDs (server returns these outside deltas)
  deleted_orders?: string[];
  deleted_menu_items?: string[];
  deleted_menu_categories?: string[];
  deleted_inventory_catalog?: string[];
  deleted_suppliers?: string[];
  cursors: Record<string, number | string>;
  /** High-water `sync_seq` marks per entity — used to seed `last_sync_seq` on the next pull. */
  sync_seqs?: Record<string, number>;
  menu_version: number;
  has_more?: boolean;
}

/**
 * Build the set of entity UUIDs that MUST be protected from pull overwrite
 * because the device still has unsent mutations for them. Without this guard,
 * a pull that lands between an offline click and its outbox drain would
 * replace the optimistic status (preparing/ready/served) with the server's
 * stale row — which is exactly what made offline KDS / order / inventory
 * actions look like they "reverted" on reconnect.
 */
async function protectedEntityUuids(): Promise<{
  orders: Set<string>;
  payments: Set<string>;
  sessions: Set<string>;
}> {
  const [dirtyOrders, dirtyPayments, dirtySessions, pendingOps] = await Promise.all([
    db.orders.filter((r) => r.dirty === true).primaryKeys() as Promise<string[]>,
    db.payments.filter((r) => r.dirty === true).primaryKeys() as Promise<string[]>,
    db.table_sessions.filter((r) => r.dirty === true).primaryKeys() as Promise<string[]>,
    db.outbox.where('status').anyOf(['pending', 'inflight']).toArray(),
  ]);
  const o = new Set<string>(dirtyOrders ?? []);
  const p = new Set<string>(dirtyPayments ?? []);
  const s = new Set<string>(dirtySessions ?? []);
  for (const op of pendingOps) {
    if (op.entity === 'order' || op.entity === 'kds') o.add(op.entity_uuid);
    else if (op.entity === 'payment')               p.add(op.entity_uuid);
    else if (op.entity === 'table_session')         s.add(op.entity_uuid);
  }
  return { orders: o, payments: p, sessions: s };
}

/** True while menu re-bootstrap would risk overwriting dirty financial/session rows. */
async function menuBootstrapBlocked(): Promise<boolean> {
  const pendingCount = await db.outbox.where('status').anyOf(['pending', 'inflight']).count();
  if (pendingCount > 0) return true;
  const prot = await protectedEntityUuids();
  return prot.orders.size > 0 || prot.payments.size > 0 || prot.sessions.size > 0;
}

export async function pullFromServer(branchId: string, _depth = 0): Promise<void> {
  if (!browser || isEffectiveOffline()) return;

  const cursors = ((await db.meta.get(META_KEYS.CURSORS))?.value ?? {}) as Record<string, number | string>;
  const since   = ((await db.meta.get(META_KEYS.LAST_PULL))?.value ?? new Date(0).toISOString()) as string;
  const lastSeqRow = await db.meta.get(META_KEYS.LAST_SYNC_SEQ);
  const lastSyncSeq = lastSeqRow?.value != null && Number(lastSeqRow.value) > 0 ? Number(lastSeqRow.value) : null;
  const deviceId = await getDeviceId();

  const cursorQs = Object.entries(cursors)
    .map(([k, v]) => `cursors[${encodeURIComponent(k)}]=${encodeURIComponent(String(v))}`)
    .join('&');

  const branchQ = branchId ? `&branch_id=${encodeURIComponent(branchId)}` : '';
  const seqQ = lastSyncSeq != null ? `&last_sync_seq=${encodeURIComponent(String(lastSyncSeq))}` : '';

  const delta = await apiFetch(
    `/v1/sync/pull?since=${encodeURIComponent(since)}${branchQ}&device_id=${deviceId}${seqQ}${cursorQs ? `&${cursorQs}` : ''}`
  ) as unknown as DeltaResponse;

  const protectedIds = await protectedEntityUuids();
  const keepOrderIds = protectedIds.orders;
  const keepPaymentIds = protectedIds.payments;
  const keepSessionIds = protectedIds.sessions;
  const filterOut = <T extends { id?: unknown; order_id?: unknown }>(
    rows: T[] | undefined,
    pick: (r: T) => string,
    keep: Set<string>,
  ): T[] | undefined => (rows && keep.size ? rows.filter((r) => !keep.has(pick(r))) : rows);

  await db.transaction(
    'rw',
    [
      db.orders, db.order_items, db.order_item_modifiers, db.order_item_variants,
      db.order_status_history, db.payments, db.kds_bump_log, db.menu_items,
      db.menu_item_variants, db.modifier_groups, db.modifiers,
      db.tax_rates, db.tax_groups, db.discount_codes,
      db.users, db.meta,
      db.inventory_catalog, db.inventory_items, db.inventory_lots, db.stock_movements,
      db.stock_alerts, db.daily_inventory_snapshots, db.suppliers, db.purchase_orders,
      db.purchase_order_lines, db.delivery_discrepancies, db.stocktake_sessions,
      db.stocktake_lines, db.recipes, db.recipe_lines,
    ],
    async () => {
      const d = delta.deltas;
      const mp = (t: string, rows: unknown[]) => mapRowsForTable(t, rows as RawRow[]);

      // Drop server rows for entities that still have unsent local mutations —
      // the outbox drainer will reconcile them with `onSuccess` once pushed.
      const safeOrders = filterOut(d.orders as Array<Record<string, unknown>> | undefined, (r) => String(r.id ?? ''), keepOrderIds);
      const safeItems = filterOut(d.order_items as Array<Record<string, unknown>> | undefined, (r) => String(r.order_id ?? ''), keepOrderIds);
      const safeItemMods = filterOut(d.order_item_modifiers as Array<Record<string, unknown>> | undefined, (r) => String(r.order_id ?? ''), keepOrderIds);
      const safeItemVars = filterOut(d.order_item_variants as Array<Record<string, unknown>> | undefined, (r) => String(r.order_id ?? ''), keepOrderIds);
      const safeHistory = filterOut(d.order_status_history as Array<Record<string, unknown>> | undefined, (r) => String(r.order_id ?? ''), keepOrderIds);
      const safePayments = filterOut(d.payments as Array<Record<string, unknown>> | undefined, (r) => String(r.id ?? ''), keepPaymentIds);

      if (safeOrders?.length)        await db.orders.bulkPut(mp('orders', safeOrders) as unknown as Parameters<typeof db.orders.bulkPut>[0]);
      if (safeItems?.length)         await db.order_items.bulkPut(mp('order_items', safeItems) as unknown as Parameters<typeof db.order_items.bulkPut>[0]);
      if (safeItemMods?.length)      await db.order_item_modifiers.bulkPut(mp('order_item_modifiers', safeItemMods) as unknown as Parameters<typeof db.order_item_modifiers.bulkPut>[0]);
      if (safeItemVars?.length)      await db.order_item_variants.bulkPut(mp('order_item_variants', safeItemVars) as unknown as Parameters<typeof db.order_item_variants.bulkPut>[0]);
      if (safeHistory?.length)       await db.order_status_history.bulkPut(mp('order_status_history', safeHistory) as unknown as Parameters<typeof db.order_status_history.bulkPut>[0]);
      if (safePayments?.length)      await db.payments.bulkPut(mp('payments', safePayments) as unknown as Parameters<typeof db.payments.bulkPut>[0]);
      if (d.kds_bump_log?.length)         await db.kds_bump_log.bulkPut(mp('kds_bump_log', d.kds_bump_log) as unknown as Parameters<typeof db.kds_bump_log.bulkPut>[0]);
      if (d.menu_items?.length)           await db.menu_items.bulkPut(mp('menu_items', d.menu_items) as unknown as Parameters<typeof db.menu_items.bulkPut>[0]);
      if (d.menu_item_variants?.length)   await db.menu_item_variants.bulkPut(mp('menu_item_variants', d.menu_item_variants) as unknown as Parameters<typeof db.menu_item_variants.bulkPut>[0]);
      if (d.modifier_groups?.length)      await db.modifier_groups.bulkPut(mp('modifier_groups', d.modifier_groups) as unknown as Parameters<typeof db.modifier_groups.bulkPut>[0]);
      if (d.modifiers?.length)            await db.modifiers.bulkPut(mp('modifiers', d.modifiers) as unknown as Parameters<typeof db.modifiers.bulkPut>[0]);
      if (d.tax_rates?.length)            await db.tax_rates.bulkPut(mp('tax_rates', d.tax_rates) as unknown as Parameters<typeof db.tax_rates.bulkPut>[0]);
      if (d.tax_groups?.length)           await db.tax_groups.bulkPut(mp('tax_groups', d.tax_groups) as unknown as Parameters<typeof db.tax_groups.bulkPut>[0]);
      if (d.discount_codes?.length)       await db.discount_codes.bulkPut(mp('discount_codes', d.discount_codes) as unknown as Parameters<typeof db.discount_codes.bulkPut>[0]);
      if (d.users?.length)                await db.users.bulkPut(mp('users', d.users) as unknown as Parameters<typeof db.users.bulkPut>[0]);

      const putInv = async (name: typeof INV_TABLES[number], rows: unknown[] | undefined) => {
        if (!rows?.length) return;
        const mapped = mapRowsForTable(name, rows as RawRow[]);
        await (db as unknown as Record<string, { bulkPut: (rows: unknown[]) => Promise<unknown> }>)[name].bulkPut(mapped);
      };
      await putInv('inventory_catalog', d.inventory_catalog);
      await putInv('inventory_items', d.inventory_items);
      await putInv('inventory_lots', d.inventory_lots);
      await putInv('stock_movements', d.stock_movements);
      await putInv('stock_alerts', d.stock_alerts);
      await putInv('daily_inventory_snapshots', d.daily_inventory_snapshots);
      await putInv('suppliers', d.suppliers);
      await putInv('purchase_orders', d.purchase_orders);
      await putInv('purchase_order_lines', d.purchase_order_lines);
      await putInv('delivery_discrepancies', d.delivery_discrepancies);
      await putInv('stocktake_sessions', d.stocktake_sessions);
      await putInv('stocktake_lines', d.stocktake_lines);
      await putInv('recipes', d.recipes);
      await putInv('recipe_lines', d.recipe_lines);

      // Cascading deletes — deleted_* are top-level in the server response (Fix 9, Fix 17)
      await applyDeletedIds({
        deleted_orders:                delta.deleted_orders,
        deleted_menu_items:            delta.deleted_menu_items,
        deleted_menu_categories:       delta.deleted_menu_categories,
        deleted_inventory_catalog:     delta.deleted_inventory_catalog,
        deleted_suppliers:             delta.deleted_suppliers,
      });

      await db.meta.put({ key: META_KEYS.CURSORS,  value: delta.cursors,             updated_at: Date.now() });
      await db.meta.put({ key: META_KEYS.LAST_PULL, value: new Date().toISOString(), updated_at: Date.now() });

      const seqs = delta.sync_seqs ?? {};
      const maxSeq = Math.max(0, ...Object.values(seqs).map((v) => Number(v)));
      if (maxSeq > 0) {
        await db.meta.put({ key: META_KEYS.LAST_SYNC_SEQ, value: maxSeq, updated_at: Date.now() });
      }
    }
  );

  // Menu version check (Fix 4) — must happen OUTSIDE the transaction above so
  // bootstrapFullDatabase (which opens its own transaction) can proceed.
  const storedVersion = ((await db.meta.get(META_KEYS.MENU_VERSION))?.value ?? 0) as number;
  if (delta.menu_version !== undefined && delta.menu_version !== storedVersion) {
    const blocked = await menuBootstrapBlocked();
    if (!blocked) {
      await db.meta.put({ key: META_KEYS.MENU_VERSION, value: delta.menu_version, updated_at: Date.now() });
      await bootstrapFullDatabase(branchId);
    } else {
      await db.meta.put({ key: META_KEYS.SYNC_STATE, value: 'stale', updated_at: Date.now() });
      syncState.set('stale');
    }
  }

  if (delta.has_more) {
    if (_depth < 20) {
      await pullFromServer(branchId, _depth + 1);
    } else {
      console.warn('[sync-lifecycle] pullFromServer: max pagination depth (20) reached — aborting to prevent infinite recursion');
    }
  }
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Cascading deletes helper (Fix 9, Fix 17)                                   */
/* ────────────────────────────────────────────────────────────────────────── */

interface DeletedIds {
  deleted_orders?: string[];
  deleted_menu_items?: string[];
  deleted_menu_categories?: string[];
  deleted_inventory_catalog?: string[];
  deleted_suppliers?: string[];
}

async function applyDeletedIds(d: DeletedIds): Promise<void> {
  if (d.deleted_orders?.length) {
    for (const id of d.deleted_orders) {
      await db.orders.delete(id);
      const itemKeys = await db.order_items.where('order_uuid').equals(id).primaryKeys();
      if (itemKeys.length) {
        await db.order_item_modifiers.where('order_item_uuid').anyOf(itemKeys as string[]).delete();
        await db.order_item_variants.where('order_item_uuid').anyOf(itemKeys as string[]).delete();
      }
      await db.order_items.where('order_uuid').equals(id).delete();
      await db.payments.where('order_uuid' as never).equals(id).delete();
      await db.kds_bump_log.where('order_uuid').equals(id).delete();
      await db.order_status_history.where('order_uuid').equals(id).delete();
    }
  }
  if (d.deleted_menu_items?.length) {
    for (const id of d.deleted_menu_items) {
      await db.menu_items.delete(id);
      await db.menu_item_variants.where('menu_item_uuid').equals(id).delete();
    }
  }
  if (d.deleted_menu_categories?.length) {
    await db.menu_categories.bulkDelete(d.deleted_menu_categories);
  }
  if (d.deleted_inventory_catalog?.length) {
    await db.inventory_catalog.bulkDelete(d.deleted_inventory_catalog);
  }
  if (d.deleted_suppliers?.length) {
    await db.suppliers.bulkDelete(d.deleted_suppliers);
  }
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Push — FIFO drain via sync/engine.ts, then pull (Fix 5)                  */
/* ────────────────────────────────────────────────────────────────────────── */

export async function pushToServer(branchId: string, budgetMs = 120_000): Promise<void> {
  if (!browser) return;

  const deadline = Date.now() + budgetMs;
  let rounds = 0;
  const MAX_ROUNDS = 20;
  while (rounds < MAX_ROUNDS && Date.now() < deadline) {
    const remaining = deadline - Date.now();
    const { processed } = await drainOnce({
      branchId,
      reason: 'sync-lifecycle:pushToServer',
      maxOps: 100,
      budgetMs: remaining,
    });
    rounds += 1;
    if (processed === 0) break;
  }

  await db.meta.put({ key: META_KEYS.LAST_PUSH, value: Date.now(), updated_at: Date.now() });
  await pullFromServer(branchId);
}
/* ────────────────────────────────────────────────────────────────────────── */
/* Orphan cleanup — runs every 24h (Fix 17)                                   */
/* ────────────────────────────────────────────────────────────────────────── */

export async function periodicOrphanCleanup(): Promise<void> {
  const INTERVAL_MS = 24 * 60 * 60 * 1000;
  const last = ((await db.meta.get(META_KEYS.LAST_ORPHAN_CLEANUP))?.value ?? 0) as number;
  if (Date.now() - last < INTERVAL_MS) return;

  const orderUuids = new Set((await db.orders.toArray()).map((o) => (o as unknown as { uuid: string }).uuid));

  const orphanItems  = await db.order_items.filter((i) => !orderUuids.has(i.order_uuid)).toArray();
  const orphanPay    = await db.payments.filter((p) => !orderUuids.has((p as unknown as Record<string, string>).order_uuid ?? '')).toArray();
  const orphanKds    = await db.kds_bump_log.filter((k) => !orderUuids.has(k.order_uuid)).toArray();
  const orphanHist   = await db.order_status_history.filter((h) => !orderUuids.has(h.order_uuid)).toArray();

  if (orphanItems.length || orphanPay.length || orphanKds.length || orphanHist.length) {
    await db.order_items.bulkDelete(orphanItems.map((i) => i.uuid));
    await db.payments.bulkDelete((orphanPay as unknown as Array<{ uuid: string }>).map((p) => p.uuid));
    await db.kds_bump_log.bulkDelete(orphanKds.map((k) => k.uuid));
    await db.order_status_history.bulkDelete(orphanHist.map((h) => h.uuid));
  }

  await db.meta.put({ key: META_KEYS.LAST_ORPHAN_CLEANUP, value: Date.now(), updated_at: Date.now() });
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Order edit lock (Fix 20)                                                   */
/* ────────────────────────────────────────────────────────────────────────── */

export async function acquireEditLock(orderUuid: string, ttlMs = 30_000): Promise<void> {
  const lockKey = `lock:${orderUuid}`;
  const lock = await db.meta.get(lockKey);
  // Use elapsed time from lock.updated_at rather than a stored future timestamp.
  // Comparing a stored future value against Date.now() breaks under NTP jumps:
  // a forward correction by > ttlMs expires the lock instantly; a backward jump
  // makes it never expire. Elapsed-time comparison is monotone under both cases.
  if (lock && lock.updated_at && (Date.now() - lock.updated_at) < ttlMs) {
    throw new Error('ORDER_LOCKED');
  }
  await db.meta.put({ key: lockKey, value: ttlMs, updated_at: Date.now() });
}

export async function releaseEditLock(orderUuid: string): Promise<void> {
  await db.meta.delete(`lock:${orderUuid}`);
}
