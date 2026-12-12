// Offline interceptor for the legacy `lib/services/api.ts` request pipeline.
//
// Two responsibilities:
//   1. When offline and the request mutates an offline-eligible resource, queue
//      the mutation in the outbox and return a placeholder shape that satisfies
//      the existing service signatures (so legacy code paths don't crash).
//   2. When online, transparently mirror responses for offline-eligible GETs
//      into the local cache so the next offline launch has fresh data.
//
// The repositories (orders.repo.ts etc.) are the PREFERRED way for new code to
// interact with offline-eligible resources because they give the UI an
// optimistic local entity to render. This interceptor exists so existing
// service.* call sites keep working without immediate refactor.

import { v4 as uuid } from 'uuid';
import { get } from 'svelte/store';

import { auditInTx } from '$lib/offline/audit';
import { db, type OutboxEntity } from '$lib/offline/db';
import { currentUser } from '$lib/stores/auth.store';

import { enqueueOp } from '$lib/offline/repositories/outbox';
import { upsertCachedOrder, ensureOrderPayloadDisplayItems } from '$lib/offline/repositories/orders.repo';
import { upsertCachedPayment } from '$lib/offline/repositories/payments.repo';
import { mirrorTableOccupancyFromTablesApiResponse, upsertCachedSession } from '$lib/offline/repositories/table_sessions.repo';
import { mirrorInventoryGet, readCachedCatalogItem, readCachedCatalogPage, readCachedInventoryItem, readCachedInventoryItems, readCachedInventoryStats, readCachedPurchaseOrder, readCachedPurchaseOrdersPage, readCachedRecipe, readCachedRecipes, readCachedStockAlerts, readCachedStocktakeSession, readCachedStocktakeSessions, readCachedSupplier, readCachedSuppliersPage } from '$lib/offline/repositories/inventory.repo';
import { bulkUpsertCachedMenu } from '$lib/offline/repositories/menu.repo';
import { triggerDrain } from '$lib/offline/sync/engine';

type Raw = Record<string, unknown>;

/* ────────────────────────────────────────────────────────────────────────── */
/* Allowlist                                                                  */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Path prefixes that the interceptor handles offline. Anything outside this
 * list passes through to the original network call (which will fail when
 * offline — that's the expected behaviour for non-critical surfaces).
 */
export const OFFLINE_ELIGIBLE_PREFIXES = [
  '/v1/orders',
  '/v1/kds',
  '/v1/payments/cash',
  '/v1/payments/order/',
  '/v1/tables/sessions',
  '/v1/tables',
  '/v1/menu/items',
  '/v1/menu/categories',
  '/v1/inventory',
  '/v1/inventory-catalog',
  '/v1/suppliers',
  '/v1/purchase-orders',
  '/v1/recipes',
] as const;

export function isOfflineEligible(path: string): boolean {
  // Strip query string for prefix matching.
  const justPath = path.split('?')[0];
  return OFFLINE_ELIGIBLE_PREFIXES.some((p) => justPath.startsWith(p));
}

/** GET-only paths that may be served from Dexie but are not in OFFLINE_ELIGIBLE_PREFIXES. */
export function isOfflineGetExtra(path: string): boolean {
  const p = path.split('?')[0];
  if (p === '/v1/payments') return true;
  if (/^\/v1\/payments\/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/.test(p)) return true;
  return false;
}

/** Keep a single KDS row per server order id (avoids duplicate cards after overlapping sync paths). */
function dedupeStableOrderRows<T extends Record<string, unknown>>(rows: T[]): T[] {
  const m = new Map<string, T>();
  for (const r of rows) {
    const id = String(r.id ?? '');
    if (!id) continue;
    const ex = m.get(id);
    if (!ex) {
      m.set(id, r);
      continue;
    }
    const vn = Number(r.version ?? 0);
    const vo = Number(ex.version ?? 0);
    m.set(id, vn >= vo ? r : ex);
  }
  return [...m.values()];
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Entity inference                                                            */
/* ────────────────────────────────────────────────────────────────────────── */

function inferEntity(path: string): OutboxEntity {
  if (path.startsWith('/v1/payments')) return 'payment';
  if (path.startsWith('/v1/kds'))      return 'kds';
  if (path.includes('/session/end') || path.includes('/session/start')) return 'table_session';
  if (path.startsWith('/v1/tables/sessions')) return 'table_session';
  if (
    path.startsWith('/v1/inventory') ||
    path.startsWith('/v1/inventory-catalog') ||
    path.startsWith('/v1/suppliers') ||
    path.startsWith('/v1/purchase-orders') ||
    path.startsWith('/v1/recipes')
  ) return 'inventory';
  return 'order';
}

/**
 * Best-effort UUID extraction from URL like `/v1/orders/{uuid}/cancel` →
 * the {uuid} part. Returns null when path doesn't look entity-scoped.
 */
function inferEntityUuid(path: string): string | null {
  const justPath = path.split('?')[0];
  // Match a UUID v4-ish 36-char string segment.
  const match = justPath.match(/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/);
  return match ? match[0] : null;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Offline mutation enqueue                                                   */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Queue a mutation to be drained later. Returns an enqueue receipt — callers
 * that expected a fully-populated server response will get back a placeholder
 * with the op_id. UI code that needs the canonical entity should be migrated
 * to call the repository functions directly (which give it back an
 * optimistic local row immediately).
 */
export async function enqueueMutationOffline<T>(input: {
  path: string;
  method: 'POST' | 'PATCH' | 'PUT' | 'DELETE';
  body: unknown;
  branch_id: string;
  tenant_id: string;
  expected_version?: number | null;
  user_id?: string | null;
}): Promise<T> {
  const opId = uuid();
  const entity = inferEntity(input.path);
  const entityUuid = inferEntityUuid(input.path) ?? opId;

  const actorId =
    input.user_id ?? (get(currentUser)?.id != null ? String(get(currentUser)!.id) : null);

  await db.transaction('rw', db.outbox, db.audit, async () => {
    await enqueueOp({
      op_id: opId,
      entity,
      entity_uuid: entityUuid,
      method: input.method,
      path: input.path,
      body: input.body,
      expected_version: input.expected_version ?? null,
      branch_id: input.branch_id,
      tenant_id: input.tenant_id,
      user_id: actorId,
      dependsOnPriorForEntity: true,
    });
    await auditInTx({
      user_id: actorId,
      action: `interceptor.${entity}.enqueued`,
      entity,
      entity_uuid: entityUuid,
      detail: { method: input.method, path: input.path, op_id: opId },
    });
  });

  triggerDrain('interceptor:offline-mutation');

  // Return a shape that satisfies the existing `{ data: ... }` contract used by
  // most services. UI code that depends on the full entity will see an empty
  // payload and should migrate to the repository functions for optimistic UI.
  return { data: { _enqueued: true, _op_id: opId } } as unknown as T;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Cache mirroring on successful network responses                             */
/* ────────────────────────────────────────────────────────────────────────── */

type WithIdAndBranch = Record<string, unknown> & { id: string; branch_id: string };
type WithIdAndOrder = Record<string, unknown> & { id: string; order_id: string };

function isWithIdAndBranch(x: unknown): x is WithIdAndBranch {
  return typeof x === 'object' && x !== null && 'id' in x && 'branch_id' in x;
}

function isWithIdAndOrder(x: unknown): x is WithIdAndOrder {
  return typeof x === 'object' && x !== null && 'id' in x && 'order_id' in x;
}

/**
 * Best-effort: write any well-shaped entity from a successful network
 * response into the local cache, so the next offline launch has it.
 */
export async function mirrorResponseToCache(path: string, body: unknown): Promise<void> {
  if (!body || typeof body !== 'object') return;
  const data = (body as Record<string, unknown>).data;
  if (data === undefined || data === null) return;

  // Single entity envelope: { data: { id, branch_id, ... } }
  if (path.startsWith('/v1/orders')) {
    if (Array.isArray(data)) {
      const list = dedupeStableOrderRows(data.filter(isWithIdAndBranch));
      for (const item of list) await upsertCachedOrder(item);
    } else if (isWithIdAndBranch(data)) {
      await upsertCachedOrder(data);
    }
    return;
  }
  if (path.startsWith('/v1/kds/queue')) {
    if (Array.isArray(data)) {
      const list = dedupeStableOrderRows(data.filter(isWithIdAndBranch));
      for (const item of list) await upsertCachedOrder(item);
    }
    return;
  }
  if (path.startsWith('/v1/payments')) {
    if (Array.isArray(data)) {
      for (const item of data) {
        if (isWithIdAndOrder(item)) await upsertCachedPayment(item);
      }
    } else if (isWithIdAndOrder(data)) {
      await upsertCachedPayment(data);
    }
    return;
  }
  if (path.startsWith('/v1/tables/sessions')) {
    if (Array.isArray(data)) {
      for (const item of data) {
        if (isWithIdAndBranch(item)) await upsertCachedSession(item);
      }
    } else if (isWithIdAndBranch(data)) {
      await upsertCachedSession(data);
    }
    return;
  }
  if (path.startsWith('/v1/menu/categories')) {
    if (Array.isArray(data)) {
      for (const c of data) {
        if (isWithIdAndBranch(c)) {
          await db.menu_categories.put({
            uuid: String(c.id),
            branch_id: String(c.branch_id),
            name: String((c as { name?: string }).name ?? ''),
            sort_order: Number((c as { sort_order?: number }).sort_order ?? 0),
            is_active: Boolean((c as { is_active?: boolean }).is_active ?? true),
            updated_at: String((c as { updated_at?: string }).updated_at ?? new Date().toISOString()),
            dirty: false,
          });
        }
      }
    } else if (isWithIdAndBranch(data)) {
      const c = data;
      await db.menu_categories.put({
        uuid: String(c.id),
        branch_id: String(c.branch_id),
        name: String((c as { name?: string }).name ?? ''),
        sort_order: Number((c as { sort_order?: number }).sort_order ?? 0),
        is_active: Boolean((c as { is_active?: boolean }).is_active ?? true),
        updated_at: String((c as { updated_at?: string }).updated_at ?? new Date().toISOString()),
        dirty: false,
      });
    }
    return;
  }
  if (path.startsWith('/v1/menu/items')) {
    if (Array.isArray(data)) {
      const valid = data.filter(isWithIdAndBranch);
      if (valid.length > 0) await bulkUpsertCachedMenu(valid);
    } else if (isWithIdAndBranch(data)) {
      await bulkUpsertCachedMenu([data]);
    }
    return;
  }

  if (
    path.startsWith('/v1/inventory') ||
    path.startsWith('/v1/inventory-catalog') ||
    path.startsWith('/v1/suppliers') ||
    path.startsWith('/v1/purchase-orders') ||
    path.startsWith('/v1/recipes')
  ) {
    await mirrorInventoryGet(path, body);
    return;
  }

  if (path.startsWith('/v1/tables')) {
    const arr = Array.isArray(data) ? data : [data];
    const valid = arr.filter(isWithIdAndBranch);
    const tables = valid.map((t) => ({
      uuid: String(t.id),
      branch_id: String(t.branch_id),
      tenant_id: String((t as { tenant_id?: string }).tenant_id ?? ''),
      name: String((t as { name?: string }).name ?? ''),
      capacity: Number((t as { capacity?: number }).capacity ?? 0),
      is_active: Boolean((t as { is_active?: boolean }).is_active ?? true),
      updated_at: String((t as { updated_at?: string }).updated_at ?? new Date().toISOString()),
    }));
    if (tables.length) await db.restaurant_tables.bulkPut(tables);
    if (valid.length) await mirrorTableOccupancyFromTablesApiResponse(valid as unknown[]);
  }
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Cache lookup for offline GETs                                              */
/* ────────────────────────────────────────────────────────────────────────── */

/** Mirrors `OrderController::applyOrderListFilters` for cached order rows. */
function filterCachedOrderListPayloads(
  payloads: Record<string, unknown>[],
  params: URLSearchParams,
): Record<string, unknown>[] {
  let rows = payloads;
  const status = params.get('status');
  if (status) rows = rows.filter((p) => String(p.status ?? '') === status);
  const type = params.get('type');
  if (type) rows = rows.filter((p) => String(p.type ?? '') === type);
  const tableId = params.get('table_id');
  if (tableId) rows = rows.filter((p) => String(p.table_id ?? '') === tableId);
  if (params.get('active') === '1') {
    rows = rows.filter((p) => !['served', 'canceled', 'voided'].includes(String(p.status ?? '')));
  }
  const q = params.get('q')?.trim();
  if (q) {
    const ql = q.toLowerCase();
    rows = rows.filter((p) => String(p.order_number ?? '').toLowerCase().includes(ql));
  }
  const from = params.get('from');
  const to = params.get('to');
  if (from && to) {
    const fromMs = Date.parse(from);
    const toEndMs = Date.parse(`${to}T23:59:59`);
    if (!Number.isNaN(fromMs) && !Number.isNaN(toEndMs)) {
      rows = rows.filter((p) => {
        const raw = p.created_at ?? p.placed_at;
        const t = typeof raw === 'string' || typeof raw === 'number' ? Date.parse(String(raw)) : NaN;
        if (Number.isNaN(t)) return false;
        return t >= fromMs && t <= toEndMs;
      });
    }
  }
  return rows;
}

/**
 * Resolve an offline GET from the local cache. Returns a `{ data: ... }`
 * envelope matching the existing service contract. `null` means we couldn't
 * service the request from cache — caller should fail (we're offline).
 */
export async function lookupCachedForGet<T>(path: string, branchId: string | null): Promise<T | null> {
  const qs = path.includes('?') ? path.split('?')[1] ?? '' : '';
  const params = new URLSearchParams(qs);
  const justPath = path.split('?')[0];

  if (justPath === '/v1/payments' || /^\/v1\/payments\/[0-9a-fA-F-]{36}$/.test(justPath)) {
    const all = await db.payments.toArray();
    if (justPath === '/v1/payments') {
      const bid = branchId ?? params.get('branch_id') ?? '';
      const list = bid
        ? all.filter((p) => (p.payload as Raw)?.branch_id === bid || (p.payload as Raw)?.branch_id == null)
        : all;
      return { data: list.map((p) => p.payload) } as unknown as T;
    }
    const id = justPath.replace('/v1/payments/', '');
    const row = await db.payments.get(id);
    return row ? ({ data: row.payload } as unknown as T) : null;
  }

  if (justPath.startsWith('/v1/tables')) {
    if (!branchId) return null;

    // Build a live occupation index from `table_sessions` so offline-created
    // POS orders (which spawn a local `_local_only` session) mark the target
    // table occupied immediately — `tableStatus()` on /table-orders reads
    // `active_session_count > 0`. Without this, the online-only code path
    // would always see 0 and the table stayed "available" while a cashier
    // had already rung up food on it.
    const sessions = await db.table_sessions.where('branch_id').equals(branchId).toArray();
    const occByTable = new Map<string, { count: number; session: Record<string, unknown> | null }>();
    for (const s of sessions) {
      const p = s.payload as Record<string, unknown> | null;
      if (!p) continue;
      if (String(p.status ?? '') !== 'active') continue;
      const tid = String(p.table_id ?? '');
      if (!tid) continue;
      const prev = occByTable.get(tid) ?? { count: 0, session: null };
      prev.count += 1;
      if (!prev.session) prev.session = p;
      occByTable.set(tid, prev);
    }

    const enrich = (t: Record<string, unknown>) => {
      const occ = occByTable.get(String(t.uuid ?? t.id ?? ''));
      return {
        id: t.uuid,
        ...t,
        active_session_count: occ?.count ?? 0,
        active_session: occ?.session ?? null,
      };
    };

    // `GET /v1/tables/{id}/session` → returns the active session row (not the
    // parent table). Handle this BEFORE the single-table branch so the split
    // `split('/')[0]` path doesn't treat the trailing path segment as the id
    // and return the wrong shape.
    const sessionMatch = justPath.match(/^\/v1\/tables\/([^/]+)\/session\/?$/);
    if (sessionMatch) {
      const tableId = sessionMatch[1];
      const occ = occByTable.get(tableId);
      return (occ?.session ? { data: occ.session } : { data: null }) as unknown as T;
    }

    if (justPath === '/v1/tables' || justPath === '/v1/tables/') {
      const rows = await db.restaurant_tables.where('branch_id').equals(branchId).filter((t) => t.is_active !== false).toArray();
      return { data: rows.map((r) => enrich(r as unknown as Record<string, unknown>)) } as unknown as T;
    }
    const id = justPath.replace('/v1/tables/', '').split('/')[0];
    const row = await db.restaurant_tables.get(id);
    return row ? ({ data: enrich(row as unknown as Record<string, unknown>) } as unknown as T) : null;
  }

  if (justPath === '/v1/inventory' || justPath === '/v1/inventory/') {
    if (!branchId) return null;
    const page = Number(params.get('page') ?? 1);
    const perPage = Number(params.get('per_page') ?? 25);
    const filter = (params.get('filter') ?? 'all') as string;
    const search = params.get('search') ?? undefined;
    const paginated = await readCachedInventoryItems({ branchId, filter, search, page, perPage });
    return paginated as unknown as T;
  }

  if (justPath.startsWith('/v1/inventory/stats')) {
    if (!branchId) return null;
    return (await readCachedInventoryStats(branchId)) as unknown as T;
  }

  if (justPath.startsWith('/v1/inventory/alerts')) {
    if (!branchId) return null;
    const rows = await readCachedStockAlerts(branchId);
    return { data: rows } as unknown as T;
  }

  if (justPath.startsWith('/v1/inventory/stocktake-sessions/pending') && branchId) {
    const rows = await readCachedStocktakeSessions(branchId, 'pending_approval');
    return { data: rows } as unknown as T;
  }

  if (justPath.startsWith('/v1/inventory/stocktake-sessions') && !justPath.includes('/submit') && !justPath.includes('/approve') && !justPath.includes('/reject')) {
    if (justPath.endsWith('/stocktake-sessions') || justPath.endsWith('/stocktake-sessions/')) {
      if (!branchId) return null;
      const status = params.get('status') ?? undefined;
      const rows = await readCachedStocktakeSessions(branchId, status);
      return { data: rows } as unknown as T;
    }
    const id = justPath.replace('/v1/inventory/stocktake-sessions/', '').split('/')[0];
    const one = await readCachedStocktakeSession(id);
    return one ? ({ data: one } as unknown as T) : null;
  }

  if (
    justPath.startsWith('/v1/inventory/') &&
    !justPath.includes('/adjust') && !justPath.includes('/restock') && !justPath.includes('/waste') &&
    !justPath.includes('/count') && !justPath.includes('/movements') && !justPath.includes('/lots') &&
    !justPath.includes('/qr-label') && !justPath.includes('/stocktake-sessions')
  ) {
    const id = justPath.replace('/v1/inventory/', '').split('/')[0];
    if (!/^[0-9a-fA-F-]{36}$/.test(id)) return null;
    const one = await readCachedInventoryItem(id);
    return one ? ({ data: one } as unknown as T) : null;
  }

  if (justPath === '/v1/inventory-catalog' || justPath === '/v1/inventory-catalog/') {
    const tenantId = params.get('tenant_id') ?? get(currentUser)?.tenant_id ?? '';
    if (!tenantId) return null;
    const page = Number(params.get('page') ?? 1);
    const perPage = Number(params.get('per_page') ?? 25);
    const search = params.get('search') ?? undefined;
    const paginated = await readCachedCatalogPage({ tenantId, page, perPage, search });
    return paginated as unknown as T;
  }

  if (justPath.startsWith('/v1/inventory-catalog/') && !justPath.includes('/conversions') && !justPath.includes('/cost')) {
    const id = justPath.replace('/v1/inventory-catalog/', '').split('/')[0];
    const one = await readCachedCatalogItem(id);
    return one ? ({ data: one } as unknown as T) : null;
  }

  if (justPath === '/v1/suppliers' || justPath === '/v1/suppliers/') {
    const tenantId = params.get('tenant_id') ?? get(currentUser)?.tenant_id ?? '';
    if (!tenantId) return null;
    const page = Number(params.get('page') ?? 1);
    const perPage = Number(params.get('per_page') ?? 25);
    const search = params.get('search') ?? undefined;
    const paginated = await readCachedSuppliersPage({ tenantId, page, perPage, search });
    return paginated as unknown as T;
  }

  if (/^\/v1\/suppliers\/[0-9a-fA-F-]{36}$/.test(justPath)) {
    const id = justPath.replace('/v1/suppliers/', '');
    const one = await readCachedSupplier(id);
    return one ? ({ data: one } as unknown as T) : null;
  }

  if (justPath === '/v1/purchase-orders' || justPath === '/v1/purchase-orders/') {
    if (!branchId) return null;
    const page = Number(params.get('page') ?? 1);
    const perPage = Number(params.get('per_page') ?? 25);
    const status = params.get('status') ?? undefined;
    const paginated = await readCachedPurchaseOrdersPage({ branchId, page, perPage, status: status ?? undefined });
    return paginated as unknown as T;
  }

  if (/^\/v1\/purchase-orders\/[0-9a-fA-F-]{36}$/.test(justPath)) {
    const id = justPath.replace('/v1/purchase-orders/', '');
    const one = await readCachedPurchaseOrder(id);
    return one ? ({ data: one } as unknown as T) : null;
  }

  if (justPath === '/v1/recipes' || justPath === '/v1/recipes/') {
    const search = params.get('search') ?? undefined;
    const rows = await readCachedRecipes(search);
    return { data: rows } as unknown as T;
  }

  if (/^\/v1\/recipes\/[0-9a-fA-F-]{36}$/.test(justPath)) {
    const id = justPath.replace('/v1/recipes/', '');
    const one = await readCachedRecipe(id);
    return one ? ({ data: one } as unknown as T) : null;
  }

  if (justPath === '/v1/orders' || justPath === '/v1/orders/') {
    if (!branchId) return null;
    const rows = await db.orders.where('branch_id').equals(branchId).reverse().sortBy('updated_at');
    const payloads = rows.map((r) => r.payload as Record<string, unknown>);
    // Tie-breaker: new offline-created orders can share the same
    // `updated_at` bucket with older ones (coarse clock). Sort by
    // `created_at` descending within stable buckets so brand-new POS rings
    // appear at the top of /orders and /point-of-sale/history.
    payloads.sort((a, b) => {
      const ca = Date.parse(String(a.created_at ?? '')) || 0;
      const cb = Date.parse(String(b.created_at ?? '')) || 0;
      return cb - ca;
    });
    const filtered = filterCachedOrderListPayloads(payloads, params);
    const enriched = await Promise.all(
      filtered.map((p) => ensureOrderPayloadDisplayItems(branchId, p)),
    );
    return { data: enriched } as unknown as T;
  }

  if (justPath.startsWith('/v1/orders/') && !justPath.includes('/lookup') && !justPath.includes('/export') && !justPath.includes('/summary')) {
    const id = justPath.replace('/v1/orders/', '').split('/')[0];
    const row = await db.orders.get(id);
    if (!row) return null;
    const bid = branchId ?? row.branch_id;
    const data = await ensureOrderPayloadDisplayItems(bid, row.payload as Record<string, unknown>);
    return { data } as unknown as T;
  }

  if (justPath === '/v1/kds/queue') {
    if (!branchId) return null;
    const rows = await db.orders.where('branch_id').equals(branchId).toArray();
    const queue = dedupeStableOrderRows(
      rows.map((r) => r.payload as Record<string, unknown>),
    ).filter((p) => ['received', 'preparing', 'ready'].includes(String(p.status)));
    const enriched = await Promise.all(queue.map((p) => ensureOrderPayloadDisplayItems(branchId, p)));
    return { data: enriched } as unknown as T;
  }

  if (justPath.startsWith('/v1/payments/order/')) {
    const orderId = justPath.replace('/v1/payments/order/', '');
    const all = await db.payments.toArray();
    const match = all.find((p) => (p.payload as Record<string, unknown>)?.order_id === orderId) ?? null;
    return { data: match?.payload ?? null } as unknown as T;
  }

  // Single menu item — same shape as `MenuItemController::show` (used by POS
  // `openConfigModal` when list rows are slim). Without this branch an
  // offline getItem fell through to `null` and broke customize after a
  // refresh in airplane mode.
  const menuItemMatch = justPath.match(/^\/v1\/menu\/items\/([^/]+)\/?$/);
  if (menuItemMatch) {
    const id = menuItemMatch[1];
    if (id === 'bulk-toggle') return null;
    const row = await db.menu.get(id);
    return row ? ({ data: row.payload } as unknown as T) : null;
  }

  if (justPath === '/v1/menu/items') {
    if (!branchId) return null;
    const rows = await db.menu.where('branch_id').equals(branchId).toArray();
    return { data: rows.map((r) => r.payload) } as unknown as T;
  }

  if (justPath === '/v1/menu/categories') {
    if (!branchId) return null;
    const rows = await db.menu_categories.where('branch_id').equals(branchId).filter((c) => c.is_active !== false).toArray();
    return { data: rows.map((c) => ({
      id: c.uuid,
      branch_id: c.branch_id,
      name: c.name,
      sort_order: c.sort_order,
      is_active: c.is_active,
    })) } as unknown as T;
  }

  return null;
}
