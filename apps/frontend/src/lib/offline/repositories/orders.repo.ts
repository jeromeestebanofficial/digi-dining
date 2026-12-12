// Orders repository — offline-first wrapper around `/v1/orders`.
//
// Read methods are cache-then-network: the UI gets an immediate result from
// IndexedDB and a fresh value from the server when reachable. Mutations are
// always atomic Dexie transactions: cache + outbox + audit commit together.
//
// The api.ts interceptor (Phase 1, fe_interceptor) routes legacy direct calls
// through here automatically when `navigator.onLine === false`. UI code should
// migrate to import these methods directly so behaviour is identical online
// and offline.

import { v4 as uuid } from 'uuid';

import { auditInTx } from '$lib/offline/audit';
import { db, type CachedOrder } from '$lib/offline/db';
import { triggerDrain } from '$lib/offline/sync/engine';

import { api } from '$lib/services/api';

import { upsertCachedOrderCanonical } from './cache-upsert';
import { assertOrderEditable } from './guards';
import { enqueueOp } from './outbox';
import { listPaymentsForOrder } from './payments.repo';
import { closeSessionsForOrderOffline, ensureActiveSessionOffline } from './table_sessions.repo';
import { OfflinePinError, verifyPinOffline } from '$lib/offline/pin/verify';
import { emitOfflineMutation } from '$lib/offline/mutation-bus';
import { currentUser } from '$lib/stores/auth.store';
import { get as getStore } from 'svelte/store';
import type { AuthUser } from '$lib/types';

/**
 * Verify a PIN locally before enqueueing a PIN-gated op. Throws
 * `OfflinePinError` (caller catches) when the PIN is wrong, locked, or the
 * device has not yet received verify material. Mirrors the server's
 * `PinController::verifyForAction` so offline UX matches online.
 */
async function assertPinAllowedOffline(
  actingUser: AuthUser | null | undefined,
  pin: string,
): Promise<void> {
  const user = actingUser ?? getStore(currentUser);
  const result = await verifyPinOffline(user, pin);
  if (!result.ok) throw new OfflinePinError(result);
}

function shortId(id: string): string {
  return id.replace(/-/g, '').slice(0, 6).toUpperCase();
}

function sumFromItems(items: Array<Record<string, unknown>>): number {
  return items.reduce((acc, it) => acc + Number(it.line_total ?? 0), 0);
}

function toMoneyString(n: number | string | null | undefined, fallback = '0.00'): string {
  const v = Number(n ?? NaN);
  return Number.isFinite(v) ? v.toFixed(2) : fallback;
}

function roundMoney2(n: number): number {
  return Math.round(Math.max(0, n) * 100) / 100;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Offline inventory deduction (BOM expansion)                                */
/* ────────────────────────────────────────────────────────────────────────── */
//
// Server truth: InventoryService::deductForOrder expands each order line via
//   recipes → recipe_lines → (nested recipes) → inventory_items
// and falls back to inventory_items.menu_item_id when no recipe exists.
//
// While offline we mirror that logic against Dexie so:
//   - POS / inventory dashboards show accurate stock immediately
//   - the kitchen can see `is_out_of_stock` flips without waiting for sync
//   - cancel/void offline restores the same quantities deterministically
//
// The server runs the authoritative deduction on replay; the subsequent pull
// overwrites `inventory_items` rows with server values (server is truth), so
// the offline delta never double-counts.

type Raw = Record<string, unknown>;
type Demand = Map<string, number>;

function addDemand(demands: Demand, invId: string, qty: number): void {
  if (!invId || !Number.isFinite(qty) || qty <= 0) return;
  const prev = demands.get(invId) ?? 0;
  demands.set(invId, Math.round((prev + qty) * 1000) / 1000);
}

async function recipeByMenuItemId(menuItemId: string): Promise<Raw | null> {
  const r = await db.recipes.where('menu_item_id').equals(menuItemId).first();
  return (r as Raw | undefined) ?? null;
}

async function recipeByCatalogItemId(catalogItemId: string): Promise<Raw | null> {
  if (!catalogItemId) return null;
  const r = await db.recipes.where('catalog_item_id').equals(catalogItemId).first();
  return (r as Raw | undefined) ?? null;
}

async function recipeLinesFor(recipeId: string): Promise<Raw[]> {
  if (!recipeId) return [];
  const rows = await db.recipe_lines.where('recipe_id').equals(recipeId).toArray();
  return rows as Raw[];
}

async function invItemByMenuItemId(branchId: string, menuItemId: string): Promise<Raw | null> {
  // Composite branch+menu_item is not an index, but branch_id and menu_item_id
  // are — pick the narrower table slice and finalize in memory.
  const rows = await db.inventory_items.where('menu_item_id').equals(menuItemId).toArray();
  const match = (rows as Raw[]).find((r) => String(r.branch_id ?? '') === branchId);
  return match ?? null;
}

async function invItemByCatalogItemId(branchId: string, catalogItemId: string): Promise<Raw | null> {
  if (!catalogItemId) return null;
  const rows = await db.inventory_items.where('catalog_item_id').equals(catalogItemId).toArray();
  const match = (rows as Raw[]).find((r) => String(r.branch_id ?? '') === branchId);
  return match ?? null;
}

// Recursively walk a recipe tree, accumulating leaf demand. Mirrors
// InventoryService::accumulateRecipeLeafDemands (PHP) 1:1 including yield_qty
// scaling, wastage_pct surcharge, and visited-set cycle protection.
async function accumulateRecipeLeafDemands(
  branchId: string,
  recipe: Raw,
  servings: number,
  demands: Demand,
  visited: Set<string>,
): Promise<void> {
  const recipeId = String(recipe.id ?? '');
  if (!recipeId || visited.has(recipeId)) return;
  visited.add(recipeId);

  const yieldQty = Number(recipe.yield_qty ?? 0) > 0 ? Number(recipe.yield_qty) : 1;
  const multiplier = servings / yieldQty;
  const lines = await recipeLinesFor(recipeId);

  for (const line of lines) {
    const wastage = Number(line.wastage_pct ?? 0);
    const rawAmount = Math.round(Number(line.quantity ?? 0) * multiplier * 1000) / 1000;
    const amount = wastage > 0 ? Math.round(rawAmount * (1 + wastage / 100) * 1000) / 1000 : rawAmount;
    if (amount <= 0) continue;

    const lineCatalogId = String(line.catalog_item_id ?? '');
    const subRecipe = await recipeByCatalogItemId(lineCatalogId);
    const subLines = subRecipe ? await recipeLinesFor(String(subRecipe.id ?? '')) : [];
    if (subRecipe && subLines.length > 0) {
      await accumulateRecipeLeafDemands(branchId, subRecipe, amount, demands, visited);
      continue;
    }

    const leafInv = await invItemByCatalogItemId(branchId, lineCatalogId);
    if (leafInv) addDemand(demands, String(leafInv.id ?? ''), amount);
  }
}

// Expand one menu_item_id × quantity into leaf-level inventory demand. Tries
// the recipe path first (authoritative), then the direct menu_item → inv
// mapping, then catalog_item on the inv row (also matching server fallback).
async function accumulateDemandsForMenuPortion(
  branchId: string,
  menuItemId: string,
  qty: number,
  demands: Demand,
  visited: Set<string> = new Set(),
): Promise<void> {
  if (!menuItemId || !Number.isFinite(qty) || qty <= 0) return;

  // 1) menu_item has its own recipe → recurse through it.
  const menuRecipe = await recipeByMenuItemId(menuItemId);
  if (menuRecipe) {
    await accumulateRecipeLeafDemands(branchId, menuRecipe, qty, demands, visited);
    return;
  }

  // 2) direct menu_item → inventory_item; if that inv has a catalog recipe,
  //    keep recursing, otherwise deduct against it directly.
  const directInv = await invItemByMenuItemId(branchId, menuItemId);
  if (directInv) {
    const catalogId = String(directInv.catalog_item_id ?? '');
    if (catalogId) {
      const catRecipe = await recipeByCatalogItemId(catalogId);
      const catLines = catRecipe ? await recipeLinesFor(String(catRecipe.id ?? '')) : [];
      if (catRecipe && catLines.length > 0) {
        await accumulateRecipeLeafDemands(branchId, catRecipe, qty, demands, visited);
        return;
      }
    }
    addDemand(demands, String(directInv.id ?? ''), qty);
  }
}

async function buildOrderDemand(
  branchId: string,
  orderItems: Array<{ menu_item_id?: string; quantity?: number }>,
): Promise<Demand> {
  const demands: Demand = new Map();
  for (const line of orderItems) {
    const mi = String(line.menu_item_id ?? '');
    const qty = Number(line.quantity ?? 0);
    if (!mi || qty <= 0) continue;
    await accumulateDemandsForMenuPortion(branchId, mi, qty, demands);
  }
  return demands;
}

/**
 * Adjust local `inventory_items.quantity` by the signed demand map.
 * Negative `sign` deducts (order create); positive restores (cancel/void).
 * Safe against missing rows — best-effort cache update.
 */
async function applyDemandDelta(demands: Demand, sign: -1 | 1): Promise<void> {
  for (const [invId, qty] of demands) {
    if (qty <= 0) continue;
    const row = await db.inventory_items.get(invId);
    if (!row) continue;
    const current = Number((row as Raw).quantity ?? 0);
    const next = Math.max(0, current + sign * qty);
    await db.inventory_items.put({ ...(row as Raw), quantity: next } as never);
  }
}

async function resolveMenuItemFields(
  menuItemId: string,
  branchId: string,
): Promise<{ name: string; basePrice: number }> {
  if (!menuItemId) return { name: 'Item', basePrice: 0 };
  const v1 = await db.menu.get(menuItemId);
  if (v1?.payload && typeof v1.payload === 'object') {
    const p = v1.payload as Record<string, unknown>;
    const b = p.branch_id != null ? String(p.branch_id) === branchId : true;
    if (b) {
      const name = String(p.name ?? 'Menu item').trim() || 'Menu item';
      const basePrice = Number(p.price ?? p.base_price ?? 0);
      return { name, basePrice: Number.isFinite(basePrice) ? basePrice : 0 };
    }
  }
  const v2 = await db.menu_items.get(menuItemId);
  if (v2 && v2.branch_id === branchId) {
    const basePrice = Number(v2.base_price ?? 0);
    return {
      name: (v2.name || 'Menu item').trim() || 'Menu item',
      basePrice: Number.isFinite(basePrice) ? basePrice : 0,
    };
  }
  return { name: 'Menu item', basePrice: 0 };
}

/** Rebuild API-shaped line items from Dexie `order_items` mirror (pull/bootstrap). */
async function buildItemsFromOrderItemsTable(
  orderUuid: string,
  branchId: string,
): Promise<Record<string, unknown>[]> {
  if (!orderUuid) return [];
  const rows = await db.order_items
    .where('order_uuid')
    .equals(orderUuid)
    .filter((i) => i.branch_id === branchId)
    .toArray();
  rows.sort((a, b) => String(a.updated_at ?? '').localeCompare(String(b.updated_at ?? '')));
  const out: Record<string, unknown>[] = [];
  for (const i of rows) {
    const mods = await db.order_item_modifiers.where('order_item_uuid').equals(i.uuid).toArray();
    const vars = await db.order_item_variants.where('order_item_uuid').equals(i.uuid).toArray();
    out.push({
      id: i.uuid,
      menu_item_id: i.menu_item_id,
      prep_station: null,
      name: i.name || (await resolveMenuItemFields(i.menu_item_id, branchId)).name,
      quantity: i.quantity,
      unit_price: String(i.unit_price ?? '0.00'),
      line_total: String(i.line_total ?? '0.00'),
      note: i.note ?? null,
      status: i.status,
      modifiers: mods.map((m) => ({
        id: m.uuid,
        name: m.name,
        price_adjustment: String(m.price_adjustment ?? 0),
      })),
      variants: vars.map((v) => ({
        id: v.uuid,
        name: v.name,
        price: String(v.price ?? '0.00'),
      })),
    });
  }
  return out;
}

async function hydrateNewOrderLine(branchId: string, l: NewOrderLineInput): Promise<Record<string, unknown>> {
  const lineId = uuid();
  const { name: baseName, basePrice } = await resolveMenuItemFields(l.menu_item_id, branchId);
  let unit = basePrice;
  const modifiers: Record<string, unknown>[] = [];
  let modAdj = 0;
  for (const mid of l.modifier_ids ?? []) {
    const m = await db.modifiers.get(String(mid));
    if (m) {
      modifiers.push({
        id: m.uuid,
        name: m.name,
        price_adjustment: String(m.price_adjustment ?? 0),
      });
      modAdj += Number(m.price_adjustment ?? 0);
    }
  }
  const variants: Record<string, unknown>[] = [];
  let displayName = baseName;
  if (l.variant_id) {
    const vrow = await db.menu_item_variants.get(String(l.variant_id));
    if (vrow) {
      variants.push({
        id: vrow.uuid,
        name: vrow.name,
        price: String(vrow.price ?? '0.00'),
      });
      const vp = Number(vrow.price ?? 0);
      const va = Number(vrow.price_adjustment ?? 0);
      unit = vp > 0 ? vp : basePrice + va;
      displayName = `${baseName} · ${vrow.name}`;
    }
  }
  unit += modAdj;
  const qty = Math.max(1, Math.floor(Number(l.quantity ?? 1)));
  const lineTotal = roundMoney2(unit * qty);
  unit = roundMoney2(unit);
  return {
    id: lineId,
    menu_item_id: l.menu_item_id,
    tax_rate_id: null,
    prep_station: null,
    name: displayName,
    quantity: qty,
    unit_price: String(unit.toFixed(2)),
    line_total: String(lineTotal.toFixed(2)),
    note: l.note ?? null,
    status: 'pending',
    modifiers,
    variants,
  };
}

async function hydrateExistingLineItem(
  branchId: string,
  line: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  let next: Record<string, unknown> = { ...line };
  const modIds = next.modifier_ids;
  if (
    Array.isArray(modIds) &&
    modIds.length > 0 &&
    (!Array.isArray(next.modifiers) || (next.modifiers as unknown[]).length === 0)
  ) {
    const modifiers: Record<string, unknown>[] = [];
    for (const mid of modIds) {
      const m = await db.modifiers.get(String(mid));
      if (m) {
        modifiers.push({
          id: m.uuid,
          name: m.name,
          price_adjustment: String(m.price_adjustment ?? 0),
        });
      }
    }
    next = { ...next, modifiers };
  }
  const nameStr = String(next.name ?? '').trim();
  if (nameStr) return next;
  const menuItemId = String(next.menu_item_id ?? '');
  const { name, basePrice } = await resolveMenuItemFields(menuItemId, branchId);
  let unit = Number(next.unit_price);
  if (!Number.isFinite(unit) || unit < 0) unit = basePrice;
  const qty = Math.max(1, Math.floor(Number(next.quantity ?? 1)));
  let lineTotal = Number(next.line_total);
  if (!Number.isFinite(lineTotal)) lineTotal = roundMoney2(unit * qty);
  return {
    ...next,
    name,
    unit_price: next.unit_price != null ? String(next.unit_price) : String(unit.toFixed(2)),
    line_total: next.line_total != null ? String(next.line_total) : String(lineTotal.toFixed(2)),
  };
}

function lineItemNeedsHydration(it: unknown): boolean {
  if (!it || typeof it !== 'object') return true;
  return !String((it as Record<string, unknown>).name ?? '').trim();
}

function displayMethodFromMethod(method: unknown): string {
  const m = String(method ?? '').toLowerCase();
  if (m === 'cash') return 'Cash';
  if (m === 'card') return 'Card';
  if (m === 'stripe' || m === 'card_present') return 'Card';
  if (!m) return 'Payment';
  return m.charAt(0).toUpperCase() + m.slice(1);
}

/**
 * Merge `order.payments[]` with rows in `db.payments` and normalize
 * `refundable_amount` / `display_method` so /orders and POS history can show
 * refunds offline (list payloads and synthetic cash tenders often omit them).
 */
async function ensureOrderPayloadPaymentsForDisplay(
  _branchId: string,
  payload: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const orderId = String(payload.id ?? '');
  if (!orderId) return payload;

  const fromPayload = Array.isArray(payload.payments)
    ? (payload.payments as Record<string, unknown>[])
    : [];

  let dbTenders: Record<string, unknown>[] = [];
  try {
    const rows = await listPaymentsForOrder(orderId);
    dbTenders = rows
      .map((row) => {
        const p = row.payload as Record<string, unknown> | null;
        if (!p || typeof p !== 'object') return null;
        const id = String(p.id ?? '');
        if (!id) return null;
        const amountNum = Number(p.amount ?? 0);
        const refundedNum = Number(p.refunded_amount ?? 0);
        const hasRefundable =
          p.refundable_amount != null && String(p.refundable_amount).trim() !== '';
        const refundableNum = hasRefundable
          ? Number(p.refundable_amount)
          : Math.max(0, roundMoney2(amountNum - refundedNum));
        return {
          ...p,
          id,
          amount: typeof p.amount === 'string' ? p.amount : toMoneyString(amountNum),
          refunded_amount:
            p.refunded_amount != null ? String(p.refunded_amount) : toMoneyString(refundedNum),
          refundable_amount: toMoneyString(refundableNum),
          display_method: String(p.display_method ?? '').trim() || displayMethodFromMethod(p.method),
          paid_at: p.paid_at ?? p.created_at ?? null,
          receipt_number: (p.receipt_number ??
            p.server_receipt_id ??
            p.temp_receipt_id ??
            null) as string | null,
        } as Record<string, unknown>;
      })
      .filter((x): x is Record<string, unknown> => x != null);
  } catch {
    dbTenders = [];
  }

  const byId = new Map<string, Record<string, unknown>>();
  for (const t of dbTenders) {
    const id = String(t.id ?? '');
    if (id) byId.set(id, { ...t });
  }
  for (const t of fromPayload) {
    const id = String(t.id ?? '');
    if (!id) continue;
    const existing = byId.get(id);
    byId.set(id, { ...(existing ?? {}), ...t });
  }

  const merged = [...byId.values()].map((t) => {
    const row = t as Record<string, unknown>;
    const amount = Number(row.amount ?? 0);
    const refunded = Number(row.refunded_amount ?? 0);
    const hasRefundable =
      row.refundable_amount != null && String(row.refundable_amount).trim() !== '';
    const refundableNum = hasRefundable
      ? Number(row.refundable_amount)
      : Math.max(0, roundMoney2(amount - refunded));
    const display_method =
      String(row.display_method ?? '').trim() || displayMethodFromMethod(row.method);
    return {
      ...row,
      amount: typeof row.amount === 'string' ? row.amount : toMoneyString(amount),
      refunded_amount:
        row.refunded_amount != null ? String(row.refunded_amount) : toMoneyString(refunded),
      refundable_amount: toMoneyString(refundableNum),
      display_method,
    } as Record<string, unknown>;
  });

  merged.sort((a, b) => {
    const ca =
      Date.parse(String(a.created_at ?? a.paid_at ?? '')) || 0;
    const cb =
      Date.parse(String(b.created_at ?? b.paid_at ?? '')) || 0;
    return ca - cb;
  });

  return { ...payload, payments: merged };
}

/**
 * Ensure cached order payloads have display-ready line items (`name`, money fields)
 * for KDS / orders / table-orders when offline. Safe to call on every cache read.
 */
export async function ensureOrderPayloadDisplayItems(
  branchId: string,
  payload: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  if (!branchId) return payload;
  const orderId = String(payload.id ?? '');
  let out: Record<string, unknown> = { ...payload };

  const items = payload.items;
  if (!Array.isArray(items) || items.length === 0) {
    if (orderId) {
      const built = await buildItemsFromOrderItemsTable(orderId, branchId);
      if (built.length) out = { ...out, items: built };
    }
  } else if (items.some(lineItemNeedsHydration)) {
    const hydrated = await Promise.all(
      items.map((it) => hydrateExistingLineItem(branchId, it as Record<string, unknown>)),
    );
    out = { ...out, items: hydrated };
  }

  return ensureOrderPayloadPaymentsForDisplay(branchId, out);
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Types                                                                      */
/* ────────────────────────────────────────────────────────────────────────── */

export interface NewOrderLineInput {
  menu_item_id: string;
  quantity: number;
  variant_id?: string | null;
  modifier_ids?: string[];
  note?: string | null;
}

export interface NewOrderTax {
  name: string;
  rate: string | number;
  amount: string | number;
  category?: 'tax' | 'service' | null;
}

export interface NewOrderInput {
  tenant_id: string;
  branch_id: string;
  user_id: string | null;
  user_name?: string | null;
  type: 'dine_in' | 'takeout';
  source: 'pos' | 'qr_customer' | 'kiosk';
  table_id?: string | null;
  session_id?: string | null;
  note?: string | null;
  discount_code?: string | null;
  manual_discount?: { type: 'percentage' | 'fixed'; value: number } | null;
  awaiting_counter_payment?: boolean;
  lines: NewOrderLineInput[];
  /* ─ Monetary snapshot the UI already computed ─
   *
   * These make cached orders indistinguishable from server payloads (POS
   * history, /orders, /table-orders, KDS all read `total_amount`, `subtotal`,
   * `tax_amount`, etc.). Fall back to sums over hydrated line items when
   * the caller doesn't supply them.
   */
  subtotal?: string | number | null;
  tax_amount?: string | number | null;
  discount_amount?: string | number | null;
  total_amount?: string | number | null;
  taxes?: NewOrderTax[] | null;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Read API                                                                   */
/* ────────────────────────────────────────────────────────────────────────── */

export async function getOrderCached(uuid: string): Promise<CachedOrder | undefined> {
  return db.orders.get(uuid);
}

export async function listOrdersCached(branchId: string): Promise<CachedOrder[]> {
  return db.orders.where('branch_id').equals(branchId).reverse().sortBy('updated_at');
}

/**
 * Upsert helper used by:
 *   - the sync engine after a successful pull/push
 *   - the bootstrap loader on app start
 *   - the conflict reconciler when applying server-wins
 */
export async function upsertCachedOrder(payload: Record<string, unknown> & { id: string; branch_id: string; version?: number }): Promise<void> {
  await upsertCachedOrderCanonical(payload, { dirty: false });
}

/**
 * Refresh a single order from the server into Dexie so `CachedOrder.version`
 * matches the backend (e.g. after cash payment bumps `orders.version`).
 */
export async function refreshOrderFromApi(orderId: string): Promise<void> {
  if (!orderId) return;
  try {
    const res = await api.get<{ data: Record<string, unknown> }>(`/v1/orders/${orderId}`);
    const data = res?.data;
    if (data && typeof data === 'object' && 'id' in data && 'branch_id' in data) {
      await upsertCachedOrder(data as Record<string, unknown> & { id: string; branch_id: string });
    }
  } catch (e) {
    console.warn('[orders.repo] refreshOrderFromApi failed', orderId, e);
  }
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Write API                                                                  */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Atomically create a new order locally and enqueue the POST /v1/orders op.
 * Returns the client-generated UUID — UI code can immediately navigate to it
 * because the cached row exists by the time the promise resolves.
 */
export async function createOrderOffline(input: NewOrderInput): Promise<string> {
  const orderUuid = uuid();
  const opId = uuid();
  const now = Date.now();

  const hydratedItems = await Promise.all(
    input.lines.map((l) => hydrateNewOrderLine(input.branch_id, l)),
  );

  // Ensure a local-only table session so /v1/tables cache reports the table
  // as occupied the instant the order is saved. Server will reconcile on
  // replay (it runs ensureActiveSession inside OrderService::create).
  let sessionId: string | null = input.session_id ?? null;
  if (
    !sessionId
    && input.type === 'dine_in'
    && input.table_id
    && input.source === 'pos'
  ) {
    try {
      sessionId = await ensureActiveSessionOffline({
        tenant_id: input.tenant_id,
        branch_id: input.branch_id,
        table_id: input.table_id,
        user_id: input.user_id,
      });
    } catch (e) {
      console.warn('[orders.repo] ensureActiveSessionOffline failed', e);
    }
  }

  // Compute monetary snapshot — prefer caller-supplied values (POS already
  // computed them reactively) and fall back to sums over hydrated lines.
  const computedSubtotal = sumFromItems(hydratedItems);
  const subtotal = input.subtotal != null ? Number(input.subtotal) : computedSubtotal;
  const tax = input.tax_amount != null ? Number(input.tax_amount) : 0;
  const discount = input.discount_amount != null ? Number(input.discount_amount) : 0;
  const total = input.total_amount != null
    ? Number(input.total_amount)
    : Math.max(0, subtotal + tax - discount);

  // Build the optimistic local payload — enriched from menu cache so KDS / lists show names offline.
  const optimistic: Record<string, unknown> = {
    id: orderUuid,
    branch_id: input.branch_id,
    table_id: input.table_id ?? null,
    table_label: null,
    session_id: sessionId,
    type: input.type,
    source: input.source,
    status: 'received',
    note: input.note ?? null,
    payment_status: null,
    payment_state: null,
    awaiting_counter_payment: !!input.awaiting_counter_payment,
    items: hydratedItems,
    // Monetary snapshot — matches OrderSerializer shape so KDS, /orders,
    // /table-orders and POS history render totals offline without special-casing.
    order_number: `OFFLINE-${shortId(orderUuid)}`,
    subtotal: toMoneyString(subtotal),
    tax_amount: toMoneyString(tax),
    discount_amount: toMoneyString(discount),
    total_amount: toMoneyString(total),
    amount_paid: '0.00',
    amount_due: toMoneyString(total),
    taxes: input.taxes ?? [],
    payments: [],
    discount: input.discount_code || input.manual_discount
      ? {
          type: input.manual_discount?.type ?? null,
          value: input.manual_discount?.value ?? null,
          amount_deducted: toMoneyString(discount),
          code: input.discount_code ?? null,
        }
      : null,
    created_by_name: input.user_name ?? null,
    version: 0,
    created_at: new Date(now).toISOString(),
    updated_at: new Date(now).toISOString(),
    kitchen_accepted_at: null,
    /** Marker so UI can show a "syncing…" badge until reconciled. */
    _local_only: true,
  };

  const body: Record<string, unknown> = {
    tenant_id: input.tenant_id,
    branch_id: input.branch_id,
    type: input.type,
    source: input.source,
    table_id: input.table_id ?? null,
    session_id: sessionId,
    note: input.note ?? null,
    awaiting_counter_payment: !!input.awaiting_counter_payment,
    discount_code: input.discount_code ?? null,
    manual_discount: input.manual_discount ?? null,
    items: input.lines,
    // The server's existing `idempotency_key` field is the legacy fallback;
    // op_id is also sent as the `Idempotency-Key` header by the engine.
    idempotency_key: opId,
    client_uuid: orderUuid,
  };

  // Compute BOM demand BEFORE the transaction so we can record it on the payload
  // (enables deterministic restore on cancel/void and post-sync audit).
  const demand = await buildOrderDemand(
    input.branch_id,
    hydratedItems.map((it) => ({
      menu_item_id: String((it as Record<string, unknown>).menu_item_id ?? ''),
      quantity: Number((it as Record<string, unknown>).quantity ?? 0),
    })),
  );
  optimistic._offline_inventory_demand = Object.fromEntries(demand);

  await db.transaction(
    'rw',
    [db.orders, db.outbox, db.audit, db.inventory_items],
    async () => {
      await db.orders.put({
        uuid: orderUuid,
        branch_id: input.branch_id,
        payload: optimistic,
        version: 0,
        updated_at: now,
        dirty: true,
      });

      // Pre-deduct local stock so POS / inventory dashboards reflect the order
      // immediately. Server is authoritative on replay + pull.
      await applyDemandDelta(demand, -1);

      await enqueueOp({
        op_id: opId,
        entity: 'order',
        entity_uuid: orderUuid,
        method: 'POST',
        path: '/v1/orders',
        body,
        expected_version: null,
        branch_id: input.branch_id,
        tenant_id: input.tenant_id,
        user_id: input.user_id != null ? String(input.user_id) : null,
      });

      await auditInTx({
        user_id: input.user_id,
        action: 'order.create.offline',
        entity: 'order',
        entity_uuid: orderUuid,
        detail: {
          type: input.type,
          source: input.source,
          line_count: input.lines.length,
          total_amount: total,
          table_id: input.table_id ?? null,
          session_id: sessionId,
          inventory_demand: Object.fromEntries(demand),
        },
      });
    },
  );

  emitOfflineMutation({
    kind: 'order.create',
    entity_uuid: orderUuid,
    branch_id: input.branch_id,
    table_id: input.table_id ?? null,
    status: 'received',
  });
  triggerDrain('repo:order.create');
  return orderUuid;
}

/**
 * Move an order along its KDS lifecycle (received → preparing → ready → served).
 * Allowed on paid orders (kitchen still needs to finish the cook).
 */
export async function transitionOrderOffline(input: {
  order_uuid: string;
  to_status: 'preparing' | 'ready' | 'served';
  branch_id: string;
  tenant_id: string;
  user_id: string;
}): Promise<void> {
  const opId = uuid();
  const now = Date.now();

  let servedTableId: string | null = null;

  await db.transaction('rw', [db.orders, db.table_sessions, db.outbox, db.audit], async () => {
    const cached = await db.orders.get(input.order_uuid);
    const localSnapshotVersion = cached?.version ?? null;

    if (cached) {
      const payload: Record<string, unknown> = {
        ...(cached.payload as Record<string, unknown>),
        status: input.to_status,
      };
      await db.orders.put({
        ...cached,
        payload,
        updated_at: now,
        dirty: true,
      });
      // Capture the table id before leaving the transaction — we need it for
      // the session-close pass immediately after.
      if (input.to_status === 'served') {
        servedTableId = (payload.table_id as string | null | undefined) ?? null;
      }
    }

    await enqueueOp({
      op_id: opId,
      entity: 'order',
      entity_uuid: input.order_uuid,
      method: 'PATCH',
      path: `/v1/orders/${input.order_uuid}/status`,
      body: { status: input.to_status, branch_id: input.branch_id },
      // Chained transitions (e.g. received→preparing→ready offline) must not
      // reuse the first snapshot's version — server increments every step.
      expected_version: null,
      branch_id: input.branch_id,
      tenant_id: input.tenant_id,
      user_id: input.user_id,
      dependsOnPriorForEntity: true,
    });

    await auditInTx({
      user_id: input.user_id,
      action: 'order.transition.offline',
      entity: 'order',
      entity_uuid: input.order_uuid,
      detail: { to_status: input.to_status, local_snapshot_version: localSnapshotVersion },
    });
  });

  // Free the table locally once this order reaches served (terminal). Runs
  // outside the main transaction because the helper does its own writes and
  // needs a consistent view of the just-updated order row.
  if (input.to_status === 'served' && servedTableId) {
    await closeSessionsForOrderOffline({
      order_uuid: input.order_uuid,
      branch_id: input.branch_id,
      table_id: servedTableId,
      user_id: input.user_id,
    }).catch(() => undefined);
  }

  emitOfflineMutation({
    kind: 'order.transition',
    entity_uuid: input.order_uuid,
    branch_id: input.branch_id,
    table_id: servedTableId,
    status: input.to_status,
  });
  triggerDrain('repo:order.transition');
}

/**
 * KDS one-tap "Advance" — server figures out the next status. Mirrors the
 * online behaviour of POST /v1/kds/orders/{id}/advance.
 */
export async function advanceOrderOffline(input: {
  order_uuid: string;
  branch_id: string;
  tenant_id: string;
  user_id: string;
}): Promise<void> {
  const opId = uuid();
  const now = Date.now();

  let advancedToServed = false;
  let servedTableId: string | null = null;

  await db.transaction('rw', [db.orders, db.table_sessions, db.outbox, db.audit], async () => {
    const cached = await db.orders.get(input.order_uuid);
    const snapshotVersion = cached?.version ?? null;

    // Optimistic local advance — match the server's FORWARD_STATUS map.
    if (cached) {
      const payload = cached.payload as Record<string, unknown>;
      const current = String(payload.status ?? '');
      const next = current === 'received' ? 'preparing'
                 : current === 'preparing' ? 'ready'
                 : current === 'ready'     ? 'served'
                 : current;
      await db.orders.put({
        ...cached,
        payload: { ...payload, status: next },
        updated_at: now,
        dirty: true,
      });
      if (next === 'served') {
        advancedToServed = true;
        servedTableId = (payload.table_id as string | null | undefined) ?? null;
      }
    }

    await enqueueOp({
      op_id: opId,
      entity: 'order',
      entity_uuid: input.order_uuid,
      method: 'POST',
      path: `/v1/kds/orders/${input.order_uuid}/advance`,
      body: { branch_id: input.branch_id },
      // Each replay advances from the server's *current* row; stale If-Match breaks chains.
      expected_version: null,
      branch_id: input.branch_id,
      tenant_id: input.tenant_id,
      user_id: input.user_id,
      dependsOnPriorForEntity: true,
    });

    await auditInTx({
      user_id: input.user_id,
      action: 'kds.advance.offline',
      entity: 'order',
      entity_uuid: input.order_uuid,
      detail: { local_snapshot_version: snapshotVersion },
    });
  });

  if (advancedToServed && servedTableId) {
    await closeSessionsForOrderOffline({
      order_uuid: input.order_uuid,
      branch_id: input.branch_id,
      table_id: servedTableId,
      user_id: input.user_id,
    }).catch(() => undefined);
  }

  emitOfflineMutation({
    kind: 'order.advance',
    entity_uuid: input.order_uuid,
    branch_id: input.branch_id,
    table_id: servedTableId,
    status: advancedToServed ? 'served' : null,
  });
  triggerDrain('repo:kds.advance');
}

/**
 * Cancel an unaccepted order. Refused locally if any payment has captured the
 * order (matches server-side PaidOrderGuard).
 */
export async function cancelOrderOffline(input: {
  order_uuid: string;
  branch_id: string;
  tenant_id: string;
  user_id: string;
  reason: string;
  pin: string;
  mark_as_wasted: boolean;
  /**
   * Authenticated user performing the cancel — required for offline PIN
   * verification (role + hash lookup). When omitted we fall back to
   * `currentUser` store. Always passed by the UI.
   */
  acting_user?: AuthUser | null;
}): Promise<void> {
  // Verify the manager PIN locally BEFORE any mutation or enqueue. A bad PIN
  // throws `OfflinePinError` so the caller can surface the same modal as the
  // server 403. The outbox op still carries the raw PIN — server remains
  // authoritative on replay.
  await assertPinAllowedOffline(input.acting_user, input.pin);

  const cached = await db.orders.get(input.order_uuid);
  if (cached) assertOrderEditable(cached); // throws OrderLockedError on paid

  const opId = uuid();
  const now = Date.now();
  const expectedVersion = cached?.version ?? null;

  // Reverse the offline inventory deduction (server does the same on its side).
  const cachedPayload = cached?.payload as Record<string, unknown> | undefined;
  const demandMap = (cachedPayload?._offline_inventory_demand ?? {}) as Record<string, number>;
  const restoreDemand: Demand = new Map(Object.entries(demandMap).map(([k, v]) => [k, Number(v)]));
  const canceledTableId =
    (cachedPayload?.table_id as string | null | undefined) ?? null;

  await db.transaction(
    'rw',
    [db.orders, db.table_sessions, db.outbox, db.audit, db.inventory_items],
    async () => {
      if (cached) {
        const payload = { ...(cached.payload as Record<string, unknown>), status: 'canceled' };
        await db.orders.put({ ...cached, payload, updated_at: now, dirty: true });
      }

      if (!input.mark_as_wasted) {
        await applyDemandDelta(restoreDemand, +1);
      }

      await enqueueOp({
        op_id: opId,
        entity: 'order',
        entity_uuid: input.order_uuid,
        method: 'POST',
        path: `/v1/orders/${input.order_uuid}/cancel`,
        body: {
          reason: input.reason,
          branch_id: input.branch_id,
          pin: input.pin,
          mark_as_wasted: input.mark_as_wasted,
        },
        expected_version: expectedVersion,
        branch_id: input.branch_id,
        tenant_id: input.tenant_id,
        user_id: input.user_id,
        dependsOnPriorForEntity: true,
      });

      await auditInTx({
        user_id: input.user_id,
        action: 'order.cancel.offline',
        entity: 'order',
        entity_uuid: input.order_uuid,
        detail: {
          reason: input.reason,
          mark_as_wasted: input.mark_as_wasted,
          expected_version: expectedVersion,
          ...(input.mark_as_wasted
            ? {}
            : { inventory_restored: Object.fromEntries(restoreDemand) }),
          offline_pin_verified_locally: true,
        },
      });
    },
  );

  if (canceledTableId) {
    await closeSessionsForOrderOffline({
      order_uuid: input.order_uuid,
      branch_id: input.branch_id,
      table_id: canceledTableId,
      user_id: input.user_id,
    }).catch(() => undefined);
  }

  emitOfflineMutation({
    kind: 'order.cancel',
    entity_uuid: input.order_uuid,
    branch_id: input.branch_id,
    table_id: canceledTableId,
    status: 'canceled',
  });
  triggerDrain('repo:order.cancel');
}

/**
 * Void after kitchen acceptance. Server still applies the strict refund-first
 * rule for partially refunded payments.
 */
export async function voidOrderOffline(input: {
  order_uuid: string;
  branch_id: string;
  tenant_id: string;
  user_id: string;
  reason: string;
  pin: string;
  mark_as_wasted: boolean;
  acting_user?: AuthUser | null;
}): Promise<void> {
  await assertPinAllowedOffline(input.acting_user, input.pin);

  const cached = await db.orders.get(input.order_uuid);
  if (cached) assertOrderEditable(cached);

  const opId = uuid();
  const now = Date.now();
  const expectedVersion = cached?.version ?? null;

  // Void mirrors cancel's inventory behaviour — restore the offline deduction.
  const cachedPayloadV = cached?.payload as Record<string, unknown> | undefined;
  const demandMapV = (cachedPayloadV?._offline_inventory_demand ?? {}) as Record<string, number>;
  const restoreDemandV: Demand = new Map(Object.entries(demandMapV).map(([k, v]) => [k, Number(v)]));
  const voidedTableId =
    (cachedPayloadV?.table_id as string | null | undefined) ?? null;

  await db.transaction(
    'rw',
    [db.orders, db.table_sessions, db.outbox, db.audit, db.inventory_items],
    async () => {
      if (cached) {
        const payload = { ...(cached.payload as Record<string, unknown>), status: 'voided' };
        await db.orders.put({ ...cached, payload, updated_at: now, dirty: true });
      }

      if (!input.mark_as_wasted) {
        await applyDemandDelta(restoreDemandV, +1);
      }

      await enqueueOp({
        op_id: opId,
        entity: 'order',
        entity_uuid: input.order_uuid,
        method: 'POST',
        path: `/v1/orders/${input.order_uuid}/void`,
        body: {
          reason: input.reason,
          branch_id: input.branch_id,
          pin: input.pin,
          mark_as_wasted: input.mark_as_wasted,
        },
        expected_version: expectedVersion,
        branch_id: input.branch_id,
        tenant_id: input.tenant_id,
        user_id: input.user_id,
        dependsOnPriorForEntity: true,
      });

      await auditInTx({
        user_id: input.user_id,
        action: 'order.void.offline',
        entity: 'order',
        entity_uuid: input.order_uuid,
        detail: {
          reason: input.reason,
          mark_as_wasted: input.mark_as_wasted,
          expected_version: expectedVersion,
          ...(input.mark_as_wasted
            ? {}
            : { inventory_restored: Object.fromEntries(restoreDemandV) }),
          offline_pin_verified_locally: true,
        },
      });
    },
  );

  if (voidedTableId) {
    await closeSessionsForOrderOffline({
      order_uuid: input.order_uuid,
      branch_id: input.branch_id,
      table_id: voidedTableId,
      user_id: input.user_id,
    }).catch(() => undefined);
  }

  emitOfflineMutation({
    kind: 'order.void',
    entity_uuid: input.order_uuid,
    branch_id: input.branch_id,
    table_id: voidedTableId,
    status: 'voided',
  });
  triggerDrain('repo:order.void');
}
