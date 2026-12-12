import { v4 as uuid } from 'uuid';
import { browser } from '$app/environment';
import { get } from 'svelte/store';

import { auditInTx } from '$lib/offline/audit';
import { db, type DInventoryMirrorRow } from '$lib/offline/db';
import type { NormalizedPaginated } from '$lib/services/pagination';
import { activeBranchId } from '$lib/stores/branch.store';
import { currentUser } from '$lib/stores/auth.store';

import { enqueueOp } from './outbox';

function triggerDrainLazy(reason: string): void {
  if (!browser) return;
  queueMicrotask(() => {
    void import('$lib/offline/sync/engine').then((m) => m.triggerDrain(reason)).catch(() => undefined);
  });
}

type Raw = Record<string, unknown>;

function asMirrorRow(r: Raw): DInventoryMirrorRow {
  return { ...r, id: String(r.id) };
}

function unwrapList(x: unknown): Raw[] {
  if (Array.isArray(x)) return x as Raw[];
  if (x && typeof x === 'object' && Array.isArray((x as { data?: unknown }).data)) {
    return (x as { data: Raw[] }).data;
  }
  if (x && typeof x === 'object' && 'id' in (x as object)) return [x as Raw];
  return [];
}

function unwrapSingle(x: unknown): Raw | null {
  if (!x || typeof x !== 'object') return null;
  const o = x as { data?: unknown };
  if ('data' in o && o.data && typeof o.data === 'object' && !Array.isArray(o.data)) {
    return o.data as Raw;
  }
  if ('id' in (x as object)) return x as Raw;
  return null;
}

/** Mirror successful GET responses into Dexie (online path). */
export async function mirrorInventoryGet(path: string, body: unknown): Promise<void> {
  const just = path.split('?')[0];
  const data = body && typeof body === 'object' ? (body as { data?: unknown }).data : undefined;
  if (data === undefined || data === null) return;

  if (just === '/v1/inventory' || just === '/v1/inventory/') {
    const rows = unwrapList(data);
    if (rows.length) await db.inventory_items.bulkPut(rows.map(asMirrorRow));
    return;
  }

  if (just.startsWith('/v1/inventory/') && !just.includes('/stocktake-sessions')) {
    const parts = just.replace(/^\/v1\/inventory\//, '').split('/');
    const first = parts[0] ?? '';
    if (
      first &&
      !['stats', 'alerts', 'variance-report', 'expiry-report', 'expiring-lots', 'waste-analytics',
        'waste-movements', 'snapshot', 'analytics', 'waste-forecast', 'bulk-count', 'reorder', 'waste-log', 'units'].includes(first)
      && parts.length === 1
    ) {
      const one = unwrapSingle({ data });
      if (one) await db.inventory_items.put(asMirrorRow(one));
      return;
    }
  }

  if (just.startsWith('/v1/inventory/alerts')) {
    const rows = unwrapList(data);
    if (rows.length) await db.stock_alerts.bulkPut(rows.map(asMirrorRow));
    return;
  }

  if (just.startsWith('/v1/inventory/stocktake-sessions')) {
    const rows = unwrapList(data);
    const one = !rows.length ? unwrapSingle({ data }) : null;
    if (rows.length) {
      await db.stocktake_sessions.bulkPut(rows.map(asMirrorRow));
      for (const s of rows) {
        const lines = s.lines;
        if (Array.isArray(lines)) {
          await db.stocktake_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
        }
      }
    } else if (one) {
      await db.stocktake_sessions.put(asMirrorRow(one));
      const lines = one.lines;
      if (Array.isArray(lines)) {
        await db.stocktake_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
      }
    }
    return;
  }

  if (just.startsWith('/v1/inventory-catalog')) {
    const rows = unwrapList(data);
    const one = !rows.length ? unwrapSingle({ data }) : null;
    if (rows.length) await db.inventory_catalog.bulkPut(rows.map(asMirrorRow));
    else if (one) await db.inventory_catalog.put(asMirrorRow(one));
    return;
  }

  if (just.startsWith('/v1/suppliers')) {
    const rows = unwrapList(data);
    const one = !rows.length ? unwrapSingle({ data }) : null;
    if (rows.length) await db.suppliers.bulkPut(rows.map(asMirrorRow));
    else if (one) await db.suppliers.put(asMirrorRow(one));
    return;
  }

  if (just.startsWith('/v1/purchase-orders')) {
    const rows = unwrapList(data);
    const one = !rows.length ? unwrapSingle({ data }) : null;
    if (rows.length) {
      await db.purchase_orders.bulkPut(rows.map(asMirrorRow));
      for (const po of rows) {
        const lines = po.lines;
        if (Array.isArray(lines)) {
          await db.purchase_order_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
        }
      }
    } else if (one) {
      await db.purchase_orders.put(asMirrorRow(one));
      const lines = one.lines;
      if (Array.isArray(lines)) {
        await db.purchase_order_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
      }
    }
    return;
  }

  if (just.startsWith('/v1/recipes')) {
    const rows = unwrapList(data);
    const one = !rows.length ? unwrapSingle({ data }) : null;
    if (rows.length) {
      await db.recipes.bulkPut(rows.map(asMirrorRow));
      for (const r of rows) {
        const lines = r.lines;
        if (Array.isArray(lines)) {
          await db.recipe_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
        }
      }
    } else if (one) {
      await db.recipes.put(asMirrorRow(one));
      const lines = one.lines;
      if (Array.isArray(lines)) {
        await db.recipe_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
      }
    }
  }
}

/** After successful outbox push: upsert canonical rows from API envelope. */
export async function applyInventoryPushResponse(
  path: string,
  data: Record<string, unknown> | null,
): Promise<void> {
  if (!data || typeof data !== 'object') return;
  const just = path.split('?')[0];

  if (just.includes('/inventory-catalog') || just.startsWith('/v1/inventory-catalog')) {
    if ('id' in data) await db.inventory_catalog.put(asMirrorRow(data as Raw));
    return;
  }
  if (just.startsWith('/v1/suppliers') && 'id' in data) {
    await db.suppliers.put(asMirrorRow(data as Raw));
    return;
  }
  if (just.startsWith('/v1/purchase-orders') && 'id' in data) {
    await db.purchase_orders.put(asMirrorRow(data as Raw));
    const lines = data.lines;
    if (Array.isArray(lines)) {
      await db.purchase_order_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
    }
    return;
  }
  if (just.startsWith('/v1/recipes') && 'id' in data) {
    await db.recipes.put(asMirrorRow(data as Raw));
    const lines = data.lines;
    if (Array.isArray(lines)) {
      await db.recipe_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
    }
    return;
  }
  if (just.includes('/stocktake-sessions') && 'id' in data) {
    await db.stocktake_sessions.put(asMirrorRow(data as Raw));
    const lines = data.lines;
    if (Array.isArray(lines)) {
      await db.stocktake_lines.bulkPut(lines.map((l) => asMirrorRow(l as Raw)));
    }
    return;
  }

  // Stock movements / inventory item mutations
  if ('inventory_item_id' in data && 'id' in data) {
    await db.stock_movements.put(asMirrorRow(data as Raw));
    const iid = String(data.inventory_item_id);
    const qAfter = data.quantity_after;
    if (qAfter !== undefined) {
      const inv = await db.inventory_items.get(iid);
      if (inv) {
        await db.inventory_items.put({ ...inv, quantity: qAfter } as DInventoryMirrorRow);
      }
    }
    return;
  }
  if ('quantity' in data && 'branch_id' in data && 'id' in data) {
    await db.inventory_items.put(asMirrorRow(data as Raw));
    return;
  }
  if ('type' in data && 'inventory_item_id' in data && 'id' in data) {
    await db.stock_alerts.put(asMirrorRow(data as Raw));
  }
}

function tenantAndBranch(): { tenant_id: string; branch_id: string } {
  const branch_id = get(activeBranchId) ?? '';
  const tenant_id = get(currentUser)?.tenant_id ?? '';
  return { tenant_id, branch_id };
}

/** Offline: optimistic quantity adjust + queue POST /v1/inventory/:id/adjust */
export async function offlineAdjustStock(input: {
  inventoryItemId: string;
  delta: number;
  note?: string;
  lotId?: string | null;
  user_id?: string | null;
}): Promise<{ data: Raw }> {
  const { tenant_id, branch_id } = tenantAndBranch();
  const opId = uuid();
  let movement: Raw = {};

  await db.transaction(
    'rw',
    [db.inventory_items, db.stock_movements, db.outbox, db.audit],
    async () => {
      const row = await db.inventory_items.get(input.inventoryItemId);
      if (!row) throw new Error('inventory_item_not_cached');
      const q = Number(row.quantity ?? 0);
      const next = q + input.delta;
      await db.inventory_items.put({ ...row, quantity: next } as DInventoryMirrorRow);

      const movId = uuid();
      const nowIso = new Date().toISOString();
      movement = {
        id: movId,
        tenant_id: row.tenant_id ?? tenant_id,
        branch_id: row.branch_id ?? branch_id,
        inventory_item_id: input.inventoryItemId,
        lot_id: input.lotId ?? null,
        type: 'adjustment',
        quantity_change: input.delta,
        quantity_after: next,
        note: input.note ?? null,
        created_at: nowIso,
      };
      await db.stock_movements.put(movement as DInventoryMirrorRow);

      await enqueueOp({
        op_id: opId,
        entity: 'inventory',
        entity_uuid: input.inventoryItemId,
        method: 'POST',
        path: `/v1/inventory/${input.inventoryItemId}/adjust`,
        body: { delta: input.delta, note: input.note, ...(input.lotId ? { lot_id: input.lotId } : {}) },
        expected_version: null,
        branch_id,
        tenant_id,
        user_id: input.user_id ?? null,
        dependsOnPriorForEntity: true,
      });
      await auditInTx({
        user_id: input.user_id ?? null,
        action: 'inventory.adjust.enqueued',
        entity: 'inventory',
        entity_uuid: input.inventoryItemId,
        detail: { op_id: opId, delta: input.delta },
      });
    },
  );

  triggerDrainLazy('inventory:offline-adjust');
  return { data: { ...movement, _op_id: opId } as Raw };
}

/** Offline: restock (simplified optimistic bump); queues POST restock. */
export async function offlineRestock(input: {
  inventoryItemId: string;
  qty: number;
  note?: string;
  lotData?: Record<string, unknown>;
  user_id?: string | null;
}): Promise<{ data: Raw }> {
  const { tenant_id, branch_id } = tenantAndBranch();
  const opId = uuid();
  let movement: Raw = {};

  await db.transaction(
    'rw',
    [db.inventory_items, db.stock_movements, db.outbox, db.audit],
    async () => {
      const row = await db.inventory_items.get(input.inventoryItemId);
      if (!row) throw new Error('inventory_item_not_cached');
      const q = Number(row.quantity ?? 0);
      const next = q + input.qty;
      await db.inventory_items.put({ ...row, quantity: next } as DInventoryMirrorRow);

      const movId = uuid();
      const nowIso = new Date().toISOString();
      movement = {
        id: movId,
        tenant_id: row.tenant_id ?? tenant_id,
        branch_id: row.branch_id ?? branch_id,
        inventory_item_id: input.inventoryItemId,
        type: 'restock',
        quantity_change: input.qty,
        quantity_after: next,
        note: input.note ?? null,
        created_at: nowIso,
      };
      await db.stock_movements.put(movement as DInventoryMirrorRow);

      await enqueueOp({
        op_id: opId,
        entity: 'inventory',
        entity_uuid: input.inventoryItemId,
        method: 'POST',
        path: `/v1/inventory/${input.inventoryItemId}/restock`,
        body: { qty: input.qty, note: input.note, ...input.lotData },
        expected_version: null,
        branch_id,
        tenant_id,
        user_id: input.user_id ?? null,
        dependsOnPriorForEntity: true,
      });
      await auditInTx({
        user_id: input.user_id ?? null,
        action: 'inventory.restock.enqueued',
        entity: 'inventory',
        entity_uuid: input.inventoryItemId,
        detail: { op_id: opId, qty: input.qty },
      });
    },
  );

  triggerDrainLazy('inventory:offline-restock');
  return { data: { ...movement, _op_id: opId } as Raw };
}

/** Offline: waste log */
export async function offlineWaste(input: {
  inventoryItemId: string;
  qty: number;
  reason: string;
  user_id?: string | null;
}): Promise<{ data: Raw }> {
  const { tenant_id, branch_id } = tenantAndBranch();
  const opId = uuid();
  let movement: Raw = {};

  await db.transaction(
    'rw',
    [db.inventory_items, db.stock_movements, db.outbox, db.audit],
    async () => {
      const row = await db.inventory_items.get(input.inventoryItemId);
      if (!row) throw new Error('inventory_item_not_cached');
      const q = Number(row.quantity ?? 0);
      const next = Math.max(0, q - input.qty);
      await db.inventory_items.put({ ...row, quantity: next } as DInventoryMirrorRow);

      const movId = uuid();
      const nowIso = new Date().toISOString();
      movement = {
        id: movId,
        tenant_id: row.tenant_id ?? tenant_id,
        branch_id: row.branch_id ?? branch_id,
        inventory_item_id: input.inventoryItemId,
        type: 'waste',
        quantity_change: -input.qty,
        quantity_after: next,
        note: input.reason,
        created_at: nowIso,
      };
      await db.stock_movements.put(movement as DInventoryMirrorRow);

      await enqueueOp({
        op_id: opId,
        entity: 'inventory',
        entity_uuid: input.inventoryItemId,
        method: 'POST',
        path: `/v1/inventory/${input.inventoryItemId}/waste`,
        body: { qty: input.qty, reason: input.reason },
        expected_version: null,
        branch_id,
        tenant_id,
        user_id: input.user_id ?? null,
        dependsOnPriorForEntity: true,
      });
      await auditInTx({
        user_id: input.user_id ?? null,
        action: 'inventory.waste.enqueued',
        entity: 'inventory',
        entity_uuid: input.inventoryItemId,
        detail: { op_id: opId },
      });
    },
  );

  triggerDrainLazy('inventory:offline-waste');
  return { data: { ...movement, _op_id: opId } as Raw };
}

export async function offlineEnqueueInventoryMutation(input: {
  path: string;
  method: 'POST' | 'PATCH' | 'PUT' | 'DELETE';
  body: unknown;
  entityUuid: string;
  user_id?: string | null;
}): Promise<void> {
  const { tenant_id, branch_id } = tenantAndBranch();
  const opId = uuid();
  await db.transaction('rw', [db.outbox, db.audit], async () => {
    await enqueueOp({
      op_id: opId,
      entity: 'inventory',
      entity_uuid: input.entityUuid,
      method: input.method,
      path: input.path.split('?')[0],
      body: input.body,
      expected_version: null,
      branch_id,
      tenant_id,
      user_id: input.user_id ?? null,
      dependsOnPriorForEntity: true,
    });
    await auditInTx({
      user_id: input.user_id ?? null,
      action: 'inventory.mutation.enqueued',
      entity: 'inventory',
      entity_uuid: input.entityUuid,
      detail: { op_id: opId, path: input.path, method: input.method },
    });
  });
  triggerDrainLazy('inventory:offline-generic');
}

export async function readCachedInventoryStats(branchId: string): Promise<{ data: { total: number; lowStock: number; oos: number; expiring: number } }> {
  const items = await db.inventory_items.where('branch_id').equals(branchId).toArray() as Raw[];
  let lowStock = 0;
  let oos = 0;
  let expiring = 0;
  const now = Date.now();
  const week = 7 * 24 * 60 * 60 * 1000;
  for (const i of items) {
    const q = Number(i.quantity ?? 0);
    const thr = Number(i.low_stock_threshold ?? 0);
    if (q <= 0) oos++;
    else if (thr > 0 && q <= thr) lowStock++;
    const bbd = i.best_before_date ? Date.parse(String(i.best_before_date)) : NaN;
    if (!Number.isNaN(bbd) && bbd <= now + week && bbd >= now) expiring++;
  }
  return { data: { total: items.length, lowStock, oos, expiring } };
}

/** Read helpers for interceptor / services (branch-scoped list + client-side pagination). */
export async function readCachedInventoryItems(params: {
  branchId: string;
  filter?: string;
  search?: string;
  page: number;
  perPage: number;
}): Promise<NormalizedPaginated<Raw>> {
  let rows = await db.inventory_items.where('branch_id').equals(params.branchId).toArray() as Raw[];
  if (params.filter && params.filter !== 'all') {
    // Best-effort filter tags from server — keep rows if unknown
    rows = rows.filter(() => true);
  }
  if (params.search?.trim()) {
    const s = params.search.trim().toLowerCase();
    rows = rows.filter((r) =>
      String(r.display_name ?? r.name ?? '').toLowerCase().includes(s)
      || String(r.batch_number ?? '').toLowerCase().includes(s),
    );
  }
  const total = rows.length;
  const perPage = Math.max(1, params.perPage);
  const last_page = Math.max(1, Math.ceil(total / perPage));
  const page = Math.min(Math.max(1, params.page), last_page);
  const slice = rows.slice((page - 1) * perPage, page * perPage);
  return { data: slice, current_page: page, last_page, per_page: perPage, total };
}

export async function readCachedInventoryItem(id: string): Promise<Raw | null> {
  const row = await db.inventory_items.get(id);
  return row ? { ...(row as object) as Raw } : null;
}

export async function readCachedStockAlerts(branchId: string): Promise<Raw[]> {
  return db.stock_alerts.where('branch_id').equals(branchId).toArray() as Promise<Raw[]>;
}

export async function readCachedCatalogPage(params: {
  tenantId: string;
  page: number;
  perPage: number;
  search?: string;
}): Promise<NormalizedPaginated<Raw>> {
  let rows = await db.inventory_catalog.where('tenant_id').equals(params.tenantId).toArray() as Raw[];
  if (params.search?.trim()) {
    const s = params.search.trim().toLowerCase();
    rows = rows.filter((r) => String(r.name ?? r.sku ?? '').toLowerCase().includes(s));
  }
  const total = rows.length;
  const perPage = Math.max(1, params.perPage);
  const last_page = Math.max(1, Math.ceil(total / perPage));
  const page = Math.min(Math.max(1, params.page), last_page);
  const slice = rows.slice((page - 1) * perPage, page * perPage);
  return { data: slice, current_page: page, last_page, per_page: perPage, total };
}

export async function readCachedCatalogItem(id: string): Promise<Raw | null> {
  const row = await db.inventory_catalog.get(id);
  return row ? { ...(row as object) as Raw } : null;
}

export async function readCachedSuppliersPage(params: {
  tenantId: string;
  page: number;
  perPage: number;
  search?: string;
}): Promise<NormalizedPaginated<Raw>> {
  let rows = await db.suppliers.where('tenant_id').equals(params.tenantId).toArray() as Raw[];
  if (params.search?.trim()) {
    const s = params.search.trim().toLowerCase();
    rows = rows.filter((r) => String(r.name ?? '').toLowerCase().includes(s));
  }
  const total = rows.length;
  const perPage = Math.max(1, params.perPage);
  const last_page = Math.max(1, Math.ceil(total / perPage));
  const page = Math.min(Math.max(1, params.page), last_page);
  const slice = rows.slice((page - 1) * perPage, page * perPage);
  return { data: slice, current_page: page, last_page, per_page: perPage, total };
}

export async function readCachedSupplier(id: string): Promise<Raw | null> {
  const row = await db.suppliers.get(id);
  return row ? { ...(row as object) as Raw } : null;
}

export async function readCachedPurchaseOrdersPage(params: {
  branchId: string;
  page: number;
  perPage: number;
  status?: string;
}): Promise<NormalizedPaginated<Raw>> {
  let rows = await db.purchase_orders.where('branch_id').equals(params.branchId).toArray() as Raw[];
  if (params.status) {
    rows = rows.filter((r) => String(r.status ?? '') === params.status);
  }
  const total = rows.length;
  const perPage = Math.max(1, params.perPage);
  const last_page = Math.max(1, Math.ceil(total / perPage));
  const page = Math.min(Math.max(1, params.page), last_page);
  const slice = rows.slice((page - 1) * perPage, page * perPage);
  return { data: slice, current_page: page, last_page, per_page: perPage, total };
}

export async function readCachedPurchaseOrder(id: string): Promise<Raw | null> {
  const row = await db.purchase_orders.get(id);
  if (!row) return null;
  const lines = await db.purchase_order_lines.where('purchase_order_id').equals(id).toArray();
  return { ...(row as object) as Raw, lines };
}

export async function readCachedStocktakeSessions(branchId: string, status?: string): Promise<Raw[]> {
  let rows = await db.stocktake_sessions.where('branch_id').equals(branchId).toArray() as Raw[];
  if (status) rows = rows.filter((r) => String(r.status ?? '') === status);
  return rows;
}

export async function readCachedStocktakeSession(id: string): Promise<Raw | null> {
  const row = await db.stocktake_sessions.get(id);
  if (!row) return null;
  const lines = await db.stocktake_lines.where('stocktake_session_id').equals(id).toArray();
  return { ...(row as object) as Raw, lines };
}

export async function readCachedRecipes(search?: string): Promise<Raw[]> {
  const tenantId = get(currentUser)?.tenant_id ?? '';
  let rows = await db.recipes.where('tenant_id').equals(tenantId).toArray() as Raw[];
  if (search?.trim()) {
    const s = search.trim().toLowerCase();
    rows = rows.filter((r) => String(r.instructions ?? '').toLowerCase().includes(s));
  }
  return rows;
}

export async function readCachedRecipe(id: string): Promise<Raw | null> {
  const row = await db.recipes.get(id);
  if (!row) return null;
  const lines = await db.recipe_lines.where('recipe_id').equals(id).toArray();
  return { ...(row as object) as Raw, lines };
}
