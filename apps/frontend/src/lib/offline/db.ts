// Dexie schema for the offline-first cache + outbox.
//
// Version 1 tables (kept intact for backward compat):
//   outbox, orders, table_sessions, payments, menu, meta, audit
//
// Version 2 tables (complete MySQL mirror — implementation_offline.md):
//   order_items, order_item_modifiers, order_item_variants,
//   order_status_history, kds_bump_log, menu_categories, menu_items,
//   menu_item_variants, modifier_groups, modifiers, tax_rates, tax_groups,
//   discount_codes, users, branch, tenant, branch_settings,
//   tenant_settings, dead_letter
//
// All writes through repositories MUST happen inside db.transaction('rw', ...)
// so the outbox row, the cache write, and the audit row all commit atomically.

import Dexie, { type Table } from 'dexie';

/* ────────────────────────────────────────────────────────────────────────── */
/* V1 types (kept for backward compatibility)                                 */
/* ────────────────────────────────────────────────────────────────────────── */

export type OutboxStatus = 'pending' | 'inflight' | 'failed' | 'conflict';
export type OutboxEntity = 'order' | 'payment' | 'table_session' | 'kds' | 'inventory';

export interface OutboxOp {
  id?: number;
  op_id: string;
  entity: OutboxEntity;
  entity_uuid: string;
  method: 'POST' | 'PATCH' | 'PUT' | 'DELETE';
  path: string;
  body: unknown;
  expected_version: number | null;
  branch_id: string;
  tenant_id: string;
  created_at: number;
  attempts: number;
  next_attempt_at: number;
  status: OutboxStatus;
  last_error?: string;
  causal_after?: string;
  /** If true, drainer waits for all prior ops on the same entity_uuid to complete first. */
  dependsOnPriorForEntity?: boolean;
  /** User who created this op — populated at enqueue time for audit attribution. */
  user_id?: string | null;
}

export interface CachedEntity<TPayload = unknown> {
  uuid: string;
  branch_id: string;
  payload: TPayload;
  version: number;
  updated_at: number;
  dirty?: boolean;
}

export type CachedOrder = CachedEntity;
export type CachedTableSession = CachedEntity;
export type CachedPayment = CachedEntity;
export type CachedMenuItem = CachedEntity;

export interface SyncMeta {
  key: string;
  value: unknown;
  updated_at: number;
}

export interface AuditEntry {
  id?: number;
  at: number;
  user_id: string | null;
  action: string;
  entity: string;
  entity_uuid: string;
  detail: unknown;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* V2 types — direct mirrors of MySQL tables                                  */
/* ────────────────────────────────────────────────────────────────────────── */

export type PaymentState =
  | 'pending' | 'processing' | 'paid'
  | 'failed' | 'refunding' | 'refunded' | 'canceled';

export type SyncState = 'uninitialized' | 'syncing' | 'ready' | 'stale';

export interface DOrderItem {
  uuid: string; order_uuid: string; branch_id: string; tenant_id?: string;
  menu_item_id: string; name: string; unit_price: number;
  quantity: number; line_total: number; status: string;
  note?: string; tax_rate_id?: string; prep_station?: string;
  version: number; sync_seq?: number; created_at?: string; updated_at: string; dirty: boolean;
}
export interface DOrderItemModifier {
  uuid: string; order_item_uuid: string; branch_id: string; tenant_id?: string;
  modifier_id: string; name: string; price_adjustment: number;
}
export interface DOrderItemVariant {
  uuid: string; order_item_uuid: string; branch_id: string; tenant_id?: string;
  variant_id: string; name: string; price: number;
}
export interface DOrderStatusHistory {
  uuid: string; order_uuid: string; branch_id: string; tenant_id?: string;
  from_status: string; to_status: string;
  reason?: string; changed_by?: string;
  /** Server sends this as `created_at`; use `created_at` for display. */
  created_at: string;
}
export interface DKdsBump {
  uuid: string; order_uuid: string; order_item_uuid?: string;
  branch_id: string; tenant_id?: string; bumped_by: string; bumped_at: string;
  version?: number; sync_seq?: number; updated_at?: string;
}
export interface DMenuCategory {
  uuid: string; branch_id: string; tenant_id?: string; name: string;
  sort_order: number; is_active: boolean;
  version?: number; sync_seq?: number; created_at?: string; updated_at: string;
  /** Local-only: cleared when row is synced from server cache. */
  dirty?: boolean;
}
export interface DMenuItem {
  uuid: string; branch_id: string; tenant_id?: string;
  /** FK to menu_categories; stored as `category_uuid` via mapRowsForTable alias. */
  category_uuid: string;
  name: string;
  /** Primary price field — server sends as `base_price`. Alias `price` does NOT exist. */
  base_price: number;
  description?: string; image_path?: string; prep_station?: string;
  is_active: boolean; is_out_of_stock: boolean;
  tax_rate_id?: string; tax_group_id?: string; sort_order?: number;
  version?: number; sync_seq?: number; created_at?: string; updated_at: string;
  dirty?: boolean;
}
export interface DMenuItemVariant {
  uuid: string; menu_item_uuid: string; branch_id: string; tenant_id?: string;
  name: string;
  price: number;
  /** Addon to parent menu item base; optional on older cached rows. */
  price_adjustment?: number;
  is_active: boolean; sort_order?: number; created_at?: string; updated_at: string;
}
export interface DModifierGroup {
  uuid: string; branch_id: string; tenant_id?: string; name: string;
  is_required: boolean; min_selections: number; max_selections?: number;
  sort_order?: number; created_at?: string; updated_at: string;
}
export interface DModifier {
  uuid: string; modifier_group_uuid: string; branch_id: string; tenant_id?: string;
  name: string; price_adjustment: number; is_active: boolean;
  sort_order?: number; created_at?: string; updated_at: string;
}
export interface DTaxRate {
  uuid: string; branch_id: string; tenant_id?: string; name: string; rate: number;
  type: string; category?: string; application: string; is_active: boolean;
  sort_order?: number; created_at?: string; updated_at?: string;
}
export interface DTaxGroup {
  uuid: string; branch_id: string; tenant_id?: string; name: string; is_active: boolean;
  created_at?: string; updated_at?: string;
}
export interface DDiscountCode {
  uuid: string; branch_id: string; code: string; type: string;
  value: number; min_order_amount: number; max_uses: number;
  uses_count: number; is_active: boolean;
  valid_from?: string; valid_until?: string; updated_at: string;
}
export interface DRestaurantTable {
  uuid: string; branch_id: string; tenant_id: string;
  name: string; capacity: number; is_active: boolean; updated_at: string;
}
export interface DUser {
  uuid: string; branch_id: string; name: string;
  email: string; role: string; is_active: boolean;
}
export interface DBranch {
  uuid: string; name: string; menu_version: number;
  [k: string]: unknown;
}
export interface DTenant {
  uuid: string; name: string; currency: string; timezone: string;
  [k: string]: unknown;
}
export interface DSetting { key: string; value: unknown; }

/** MySQL-shaped inventory row: `id` is the server UUID primary key. */
export type DInventoryMirrorRow = Record<string, unknown> & { id: string };

export interface DOutboxEntry {
  id?: number;
  entity: 'order' | 'order_item' | 'payment' | 'table_session' | 'kds_bump' | 'menu_item';
  method: 'POST' | 'PATCH' | 'PUT' | 'DELETE';
  path: string; body: unknown; branch_id: string;
  created_at: number; attempts: number; last_error?: string;
}
export interface DDeadLetter extends DOutboxEntry { failed_at: number; }

/* ────────────────────────────────────────────────────────────────────────── */
/* Database                                                                   */
/* ────────────────────────────────────────────────────────────────────────── */

export class DigiDB extends Dexie {
  // ── V1 tables (backward compat) ──────────────────────────────────────────
  outbox!: Table<OutboxOp, number>;
  orders!: Table<CachedOrder, string>;
  table_sessions!: Table<CachedTableSession, string>;
  payments!: Table<CachedPayment, string>;
  menu!: Table<CachedMenuItem, string>;
  meta!: Table<SyncMeta, string>;
  audit!: Table<AuditEntry, number>;

  // ── V2 tables (complete MySQL mirror) ────────────────────────────────────
  restaurant_tables!: Table<DRestaurantTable, string>;
  order_items!: Table<DOrderItem, string>;
  order_item_modifiers!: Table<DOrderItemModifier, string>;
  order_item_variants!: Table<DOrderItemVariant, string>;
  order_status_history!: Table<DOrderStatusHistory, string>;
  kds_bump_log!: Table<DKdsBump, string>;
  menu_categories!: Table<DMenuCategory, string>;
  menu_items!: Table<DMenuItem, string>;
  menu_item_variants!: Table<DMenuItemVariant, string>;
  modifier_groups!: Table<DModifierGroup, string>;
  modifiers!: Table<DModifier, string>;
  tax_rates!: Table<DTaxRate, string>;
  tax_groups!: Table<DTaxGroup, string>;
  discount_codes!: Table<DDiscountCode, string>;
  users!: Table<DUser, string>;
  branch!: Table<DBranch, string>;
  tenant!: Table<DTenant, string>;
  branch_settings!: Table<DSetting, string>;
  tenant_settings!: Table<DSetting, string>;
  dead_letter!: Table<DDeadLetter, number>;

  // ── V4 — inventory / procurement (id = MySQL PK) ─────────────────────────
  inventory_catalog!: Table<DInventoryMirrorRow, string>;
  inventory_items!: Table<DInventoryMirrorRow, string>;
  inventory_lots!: Table<DInventoryMirrorRow, string>;
  stock_movements!: Table<DInventoryMirrorRow, string>;
  stock_alerts!: Table<DInventoryMirrorRow, string>;
  daily_inventory_snapshots!: Table<DInventoryMirrorRow, string>;
  suppliers!: Table<DInventoryMirrorRow, string>;
  purchase_orders!: Table<DInventoryMirrorRow, string>;
  purchase_order_lines!: Table<DInventoryMirrorRow, string>;
  delivery_discrepancies!: Table<DInventoryMirrorRow, string>;
  stocktake_sessions!: Table<DInventoryMirrorRow, string>;
  stocktake_lines!: Table<DInventoryMirrorRow, string>;
  recipes!: Table<DInventoryMirrorRow, string>;
  recipe_lines!: Table<DInventoryMirrorRow, string>;

  constructor() {
    super('digidining');

    // V1 — keep unchanged so existing cached data survives the upgrade.
    this.version(1).stores({
      outbox:
        '++id, op_id, entity, entity_uuid, status, next_attempt_at, [entity+entity_uuid], [status+next_attempt_at]',
      orders:         'uuid, branch_id, updated_at, dirty',
      table_sessions: 'uuid, branch_id, updated_at, dirty',
      payments:       'uuid, branch_id, updated_at, dirty',
      menu:           'uuid, branch_id, updated_at',
      meta:           'key',
      audit:          '++id, at, entity, entity_uuid, action',
    });

    // V2 — complete MySQL mirror tables (all additive).
    this.version(2).stores({
      restaurant_tables:    'uuid, branch_id, is_active',
      order_items:          'uuid, order_uuid, branch_id, updated_at, dirty',
      order_item_modifiers: 'uuid, order_item_uuid, branch_id',
      order_item_variants:  'uuid, order_item_uuid, branch_id',
      order_status_history: 'uuid, order_uuid, branch_id',
      kds_bump_log:         'uuid, order_uuid, branch_id',
      menu_categories:      'uuid, branch_id, updated_at',
      menu_items:           'uuid, branch_id, category_uuid, updated_at',
      menu_item_variants:   'uuid, menu_item_uuid, branch_id, updated_at',
      modifier_groups:      'uuid, branch_id, updated_at',
      modifiers:            'uuid, modifier_group_uuid, branch_id, updated_at',
      tax_rates:            'uuid, branch_id, is_active',
      tax_groups:           'uuid, branch_id, is_active',
      discount_codes:       'uuid, branch_id, code, updated_at',
      users:                'uuid, branch_id, role',
      branch:               'uuid',
      tenant:               'uuid',
      branch_settings:      'key',
      tenant_settings:      'key',
      dead_letter:          '++id, entity, branch_id, failed_at',
    });

    // V3 — data cleanup only (schema unchanged): dedupe logical order rows.
    this.version(3).upgrade(async (trans) => {
      const tbl = trans.table('orders');
      const all = (await tbl.toArray()) as CachedOrder[];
      const byLogical = new Map<string, CachedOrder[]>();
      for (const row of all) {
        const p = row.payload as Record<string, unknown> | undefined;
        const key = String(p?.id ?? row.uuid);
        const list = byLogical.get(key) ?? [];
        list.push(row);
        byLogical.set(key, list);
      }
      for (const [, list] of byLogical) {
        if (list.length <= 1) continue;
        list.sort((a, b) => (b.version - a.version) || (b.updated_at - a.updated_at));
        const [, ...dupes] = list;
        for (const d of dupes) {
          await tbl.delete(d.uuid);
        }
      }
    });

    // V4 — inventory domain mirrors (additive stores only).
    this.version(4).stores({
      inventory_catalog:             'id, tenant_id, supplier_id',
      inventory_items:               'id, branch_id, tenant_id, catalog_item_id, menu_item_id',
      inventory_lots:                'id, inventory_item_id',
      stock_movements:               'id, branch_id, tenant_id, inventory_item_id, lot_id',
      stock_alerts:                  'id, branch_id, tenant_id, inventory_item_id',
      daily_inventory_snapshots:     'id, branch_id, tenant_id, inventory_item_id, snapshot_date',
      suppliers:                     'id, tenant_id',
      purchase_orders:               'id, branch_id, tenant_id, supplier_id',
      purchase_order_lines:          'id, purchase_order_id, catalog_item_id',
      delivery_discrepancies:        'id, tenant_id, purchase_order_id',
      stocktake_sessions:            'id, branch_id, tenant_id',
      stocktake_lines:               'id, stocktake_session_id, inventory_item_id',
      recipes:                       'id, tenant_id, catalog_item_id, menu_item_id',
      recipe_lines:                  'id, recipe_id, catalog_item_id',
    });

    // V5 — outbox rows carry branch_id/tenant_id; indexing enables scoped queries (.dg export, etc.).
    this.version(5).stores({
      outbox:
        '++id, op_id, entity, entity_uuid, status, next_attempt_at, branch_id, tenant_id, [entity+entity_uuid], [status+next_attempt_at]',
    });
  }

  async pruneAudit(maxRows = 5000): Promise<void> {
    const total = await this.audit.count();
    if (total <= maxRows) return;
    const deleteCount = total - maxRows;
    const oldest = await this.audit.orderBy('at').limit(deleteCount).primaryKeys();
    if (oldest.length > 0) await this.audit.bulkDelete(oldest);
  }
}

export const db = new DigiDB();

/* ────────────────────────────────────────────────────────────────────────── */
/* Meta accessors                                                              */
/* ────────────────────────────────────────────────────────────────────────── */

export const META_KEYS = {
  DEVICE_ID:              'device_id',
  SYNC_STATE:             'sync_state',
  CURSORS:                'cursors',
  MENU_VERSION:           'menu_version',
  LAST_PULL:              'last_pull',
  LAST_PUSH:              'last_push',
  LAST_BOOTSTRAP:         'last_bootstrap',
  LAST_ORPHAN_CLEANUP:    'last_orphan_cleanup',
  STORAGE_PERSIST_DENIED: 'storage_persist_denied',
  CURSOR_ORDERS:          'cursor:orders',
  CURSOR_TABLE_SESSIONS:  'cursor:table_sessions',
  CURSOR_PAYMENTS:        'cursor:payments',
  CURSOR_KDS_BUMP_LOG:    'cursor:kds_bump_log',
  CURSOR_MENU_ITEMS:      'cursor:menu_items',
  LAST_BOOTSTRAP_AT:      'last_bootstrap_at',
  LAST_DRAIN_AT:          'last_drain_at',
  /** Global high-water mark for `/v1/sync/pull?last_sync_seq=` (max of per-entity sync_seqs). */
  LAST_SYNC_SEQ:          'last_sync_seq',
  /** Offline PIN verification material (bcrypt hash + flags + lockout counters).
   *  Scoped to the active `user_id` — cleared on logout / tenant switch. */
  PIN_VERIFY_MATERIAL:    'pin_verify_material',
  /** Local failure counter / lockout state for offline PIN attempts. Mirrors
   *  server pin_failed_attempts + pin_locked_until so offline behaviour matches. */
  PIN_OFFLINE_STATE:      'pin_offline_state',
  /** Owner/manager PIN hashes for walk-over offline verification (`verify-material/managers`). */
  PIN_MANAGER_BUNDLE:     'pin_manager_bundle',
} as const;

export type MetaKey = (typeof META_KEYS)[keyof typeof META_KEYS];

export async function getMeta<T = unknown>(key: MetaKey | string, fallback: T): Promise<T> {
  const row = await db.meta.get(key);
  return row ? (row.value as T) : fallback;
}

export async function setMeta(key: MetaKey | string, value: unknown): Promise<void> {
  await db.meta.put({ key, value, updated_at: Date.now() });
}
