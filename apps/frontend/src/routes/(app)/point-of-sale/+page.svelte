<script lang="ts">
  import { onDestroy, onMount, tick } from 'svelte';
  import { get } from 'svelte/store';
  import { fade, fly, slide } from 'svelte/transition';
  import { browser } from '$app/environment';
  import { afterNavigate, goto, replaceState } from '$app/navigation';
  import { page } from '$app/stores';
  import { activeBranch } from '$lib/stores/branch.store';
  import {
    menuService,
    type MenuCategory,
    type MenuItem,
    type Modifier,
    type ModifierGroup,
  } from '$lib/services/menu.service';
  import { orderService } from '$lib/services/order.service';
  import { paymentService } from '$lib/services/payment.service';
  import { tableService } from '$lib/services/table.service';
  import { branchService } from '$lib/services/branch.service';
  import { discountService, type DiscountValidation } from '$lib/services/discount.service';
  import { taxService, taxAppliesTo, type TaxRate, type TaxGroup } from '$lib/services/tax.service';
  import { connectBranchEcho, disconnectBranchEcho } from '$lib/realtime/branch-echo';
  import { resolveMenuImageUrl } from '$lib/utils/menu-image';
  import { parseLaravelApiError, type ParsedApiError } from '$lib/utils/api-validation-errors';
  import { swrFetch, swrGet, swrInvalidate } from '$lib/utils/swr-cache';
  import {
    mergeTablesListWithOccupancyIntents,
    recordTableOccupancyIntent,
  } from '$lib/tables/table-occupancy-intent';
  import { offlineMutationBus } from '$lib/offline/mutation-bus';
  import { getOutboxDraining, shouldIgnoreStaleLifecycle } from '$lib/offline/sync/drain-ui';
  import { dedup } from '$lib/utils/request-dedup';
  import type { ApiOrder } from '$lib/types/order.types';
  import type { RestaurantTable } from '$lib/types/table.types';
  import { currentUser } from '$lib/stores/auth.store';
  import { createOrderOffline } from '$lib/offline/repositories/orders.repo';
  import { recordCashOffline } from '$lib/offline/repositories/payments.repo';
  import { db } from '$lib/offline/db';
  import { isEffectiveOffline } from '$lib/offline/sync-health';
  import { validateTender } from '$lib/pos/validate-tender';
  import { ROUTES } from '$lib/utils/constants';
  import { isPaymentSettled } from '$lib/utils/payment-status';
  import type { ApiOrderTender } from '$lib/types/order.types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import OrderReceipt from '$lib/components/print/OrderReceipt.svelte';
  import { runPrintLifecycle } from '$lib/print/printLifecycle';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';

  /* ── State ─────────────────────────────────────────────────── */
  let searchQuery = '';
  let activeCategoryId: string | 'all' = 'all';
  let orderType: 'dine_in' | 'takeout' = 'dine_in';
  let selectedTableId: string | null = null;
  let selectedTableName = '';
  let showTableModal = false;
  let realTables: RestaurantTable[] = [];
  let tablesLoading = false;

  let categories: MenuCategory[] = [];
  let itemsByCategory: Map<string, MenuItem[]> = new Map();
  let allItems: MenuItem[] = [];
  let loadError = '';
  let menuLoading = true;
  let submitting = false;

  /** Max units per cart line (matches API `items.*.quantity` max:255) */
  const MAX_LINE_QTY = 255;

  let checkoutError: ParsedApiError | null = null;
  let paymentError: ParsedApiError | null = null;
  let modifierChoiceError = '';

  // Config modal
  let showConfigModal = false;
  let pendingItem: MenuItem | null = null;
  let pendingDetail: MenuItem | null = null;
  let configQty = 1;
  let selectedVariantId: string | null = null;
  let selectedModifierIds: Set<string> = new Set();
  let specialInstructions = '';

  // Cart
  type CartLine = {
    key: string;
    menuItemId: string;
    variantId: string | null;
    modifierIds: string[];
    note: string;
    qty: number;
    displayName: string;
    unitEstimate: number;
  };
  let cart: CartLine[] = [];

  // Checkout
  let showCheckoutModal = false;
  let discountCodeInput = '';
  let discountValidation: DiscountValidation | null = null;
  let discountValidating = false;
  let manualDiscountType: 'percentage' | 'fixed' = 'percentage';
  let manualDiscountValue = 0;
  let discountMode: 'none' | 'code' | 'manual' = 'none';

  // Payment
  let paymentStep: 'checkout' | 'payment' = 'checkout';
  let cashAmount = 0;
  let paymentBusy = false;
  let showReceipt = false;
  let receiptHeader = '';
  let receiptFooter = '';
  let receiptPaperSize: '58mm' | '80mm' | '88mm' = '80mm';
  let receiptSettingsBranchId = '';

  // Sent
  let showSentModal = false;
  let sentOrder: ApiOrder | null = null;
  /** Set when cart + payment modal are driven by a scanned guest QR order (not a new POS ticket). */
  let guestLoadOrderId: string | null = null;

  // Scan guest QR (pay-at-counter flow)
  let showScanModal = false;
  /** Optional paste of legacy URL or raw id (advanced). */
  let scanPasteInput = '';
  let orderNumberInput = '';
  let scanBusy = false;
  let scanError = '';
  let guestOrderUrlHandled = '';
  let scanCameraActive = false;
  /** html5-qrcode instance — typed loosely (dynamic import). */
  let qrReader: { stop: () => Promise<void>; clear?: () => void } | null = null;

  // Live
  let liveOrders: ApiOrder[] = [];
  let branchLoadSeq = 0;
  let lastLoadedBranchId: string | null = null;
  let mutationUnsub: (() => void) | null = null;
  let tablesPollInterval: ReturnType<typeof setInterval> | null = null;

  // Tax
  let branchTaxRates: TaxRate[] = [];
  let branchTaxGroups: TaxGroup[] = [];
  /** Per-rate breakdown shown in checkout modal: [{name, amount}] */
  let taxLines: { name: string; amount: number }[] = [];
  let taxEstimate = 0;
  let totalEstimate = 0;

  // Order note
  let orderNote = '';

  /* ── Helpers ───────────────────────────────────────────────── */
  function toArray<T>(value: unknown): T[] {
    return Array.isArray(value) ? (value as T[]) : [];
  }

  function parsePrice(s: string | number): number {
    return parseFloat(String(s)) || 0;
  }

  function variantUnitPrice(
    baseItem: { base_price: string | number },
    v: { price?: string | number; price_adjustment?: string | number | null },
  ): number {
    const adjRaw = v.price_adjustment;
    if (adjRaw !== undefined && adjRaw !== null && String(adjRaw) !== '') {
      return Math.round((parsePrice(baseItem.base_price) + parsePrice(adjRaw)) * 100) / 100;
    }
    return parsePrice(v.price ?? 0);
  }

  function itemImageUrl(item: MenuItem): string | null {
    return resolveMenuImageUrl(item.image_path);
  }

  /** When `<img>` fails (404, expired URL), fall back to the same placeholder as menus. */
  let brokenPosItemImages: Record<string, true> = {};
  function markPosItemImageBroken(id: string) {
    brokenPosItemImages = { ...brokenPosItemImages, [id]: true };
  }

  function hasModifiersOrVariants(item: MenuItem): boolean {
    const variants = toArray<any>(item.variants);
    const groups = toArray<ModifierGroup>(item.modifier_groups as any);
    return variants.length >= 1 || groups.length >= 1;
  }

  /* ── Reactives ─────────────────────────────────────────────── */
  $: branch = $activeBranch;
  $: branchCurrency = resolveBranchCurrency(branch);

  $: guestOrderFromUrl = $page.url.searchParams.get('guest_order');

  /** Set by table-orders before navigating so POS can read table id even if $page lags the URL (same key as table-orders). */
  const POS_TABLE_PREF_KEY = 'dd_pos_table_id';

  function readPendingPosTableId(): string | null {
    const fromStore = get(page).url.searchParams.get('table');
    if (fromStore) return fromStore;
    if (browser) {
      try {
        const fromWin = new URL(window.location.href).searchParams.get('table');
        if (fromWin) return fromWin;
      } catch {
        /* ignore */
      }
      try {
        const sid = sessionStorage.getItem(POS_TABLE_PREF_KEY);
        if (sid) return sid;
      } catch {
        /* ignore */
      }
    }
    return null;
  }

  /** Use SvelteKit `replaceState` — raw `history.replaceState` conflicts with the client router. */
  function stripTableQueryFromUrl(): void {
    if (!browser) return;
    try {
      const url = new URL(window.location.href);
      if (!url.searchParams.has('table')) return;
      url.searchParams.delete('table');
      const q = url.searchParams.toString();
      const next = url.pathname + (q ? `?${q}` : '') + url.hash;
      replaceState(next, get(page).state ?? {});
    } catch {
      /* ignore */
    }
  }

  /** Table Orders: ?table= + sessionStorage. Apply after tables load / navigation settles. */
  function applyTablePrefFromUrl(): void {
    if (!browser) return;
    const tableId = readPendingPosTableId();
    if (!tableId || !get(activeBranch)?.id) return;
    const t = realTables.find((x) => x.id === tableId);
    if (t) {
      // URL may still carry ?table= after apply (we avoid replaceState on success). Don't override
      // a table the user picked manually in the modal.
      if (selectedTableId != null && selectedTableId !== tableId) {
        return;
      }
      // Already applied — avoid re-running side effects (multiple afterNavigate / SWR updates).
      if (selectedTableId === t.id && orderType === 'dine_in') {
        try {
          sessionStorage.removeItem(POS_TABLE_PREF_KEY);
        } catch {
          /* ignore */
        }
        return;
      }
      orderType = 'dine_in';
      selectedTableId = t.id;
      selectedTableName = t.name;
      try {
        sessionStorage.removeItem(POS_TABLE_PREF_KEY);
      } catch {
        /* ignore */
      }
      // Do not strip `?table=` here. SvelteKit `replaceState` syncs the client router and can
      // reset +page local state, clearing the table we just set. Leaving the query is harmless.
    } else if (realTables.length > 0) {
      try {
        sessionStorage.removeItem(POS_TABLE_PREF_KEY);
      } catch {
        /* ignore */
      }
      stripTableQueryFromUrl();
    }
  }

  $: if (branch?.id && guestOrderFromUrl && guestOrderFromUrl !== guestOrderUrlHandled) {
    guestOrderUrlHandled = guestOrderFromUrl;
    void loadGuestOrderFromScan(guestOrderFromUrl);
  }

  $: filteredItems = (() => {
    let list = activeCategoryId === 'all' ? allItems : itemsByCategory.get(activeCategoryId) ?? [];
    const q = searchQuery.trim().toLowerCase();
    if (q) list = list.filter((i) => i.name.toLowerCase().includes(q));
    return list.filter((i) => i.is_active);
  })();

  $: subtotalEst = cart.reduce((a, l) => a + l.unitEstimate * l.qty, 0);
  $: cartCount = cart.reduce((a, l) => a + l.qty, 0);

  $: appliedDiscount = (() => {
    if (discountMode === 'code' && discountValidation?.valid && discountValidation.data) {
      return discountValidation.data.deduction;
    }
    if (discountMode === 'manual' && manualDiscountValue > 0) {
      if (manualDiscountType === 'percentage') return Math.round(subtotalEst * manualDiscountValue) / 100;
      return Math.min(manualDiscountValue, subtotalEst);
    }
    return 0;
  })();

  /**
   * Mirrors OrderService tax engine:
   *   - If any cart item has tax_group_id or tax_rate_id → per-item mode
   *   - Otherwise → branch-wide rates apply to the whole order
   * Uses taxAppliesTo() instead of name string-matching.
   */
  $: {
    const base = Math.max(0, subtotalEst - appliedDiscount);
    const rateById  = new Map(branchTaxRates.map((t) => [t.id, t]));
    const groupById = new Map(branchTaxGroups.map((g) => [g.id, g]));

    const cartUsesMenuTax = cart.some((l) => {
      const mi = allItems.find((i) => i.id === l.menuItemId);
      return !!(mi?.tax_group_id || mi?.tax_rate_id);
    });

    // Accumulate per-rate amounts keyed by rate name (for breakdown display)
    const lineAmts = new Map<string, number>();

    function accumulateRate(tr: TaxRate, taxable: number) {
      if (!taxAppliesTo(tr.application ?? 'all', orderType)) return;
      const r = parseFloat(tr.rate);
      const amt = tr.type === 'exclusive' ? taxable * r : taxable - taxable / (1 + r);
      lineAmts.set(tr.name, (lineAmts.get(tr.name) ?? 0) + amt);
    }

    if (cartUsesMenuTax) {
      for (const l of cart) {
        const mi = allItems.find((i) => i.id === l.menuItemId);
        if (!mi) continue;
        const lineTot  = l.unitEstimate * l.qty;
        const lineDisc = subtotalEst > 0 ? (lineTot / subtotalEst) * appliedDiscount : 0;
        const taxable  = Math.max(0, lineTot - lineDisc);

        let rates: TaxRate[] = [];
        if (mi.tax_group_id) {
          rates = groupById.get(mi.tax_group_id)?.rates ?? [];
        } else if (mi.tax_rate_id) {
          const tr = rateById.get(mi.tax_rate_id);
          if (tr) rates = [tr];
        }
        for (const tr of rates) accumulateRate(tr, taxable);
      }
    } else {
      // Branch-wide: apply all active branch rates to post-discount base
      for (const tr of branchTaxRates) accumulateRate(tr, base);
    }

    // Compute totals from per-rate map
    let exSum = 0;
    let incSum = 0;
    const breakdown: { name: string; amount: number }[] = [];
    for (const [name, rawAmt] of lineAmts) {
      const amt = Math.round(rawAmt * 100) / 100;
      breakdown.push({ name, amount: amt });
      // Determine if this rate is exclusive by checking its type
      const tr = branchTaxRates.find((r) => r.name === name)
        ?? [...(branchTaxGroups.flatMap((g) => g.rates))].find((r) => r.name === name);
      if (tr?.type === 'exclusive') exSum += amt;
      else incSum += amt;
    }

    taxLines    = breakdown;
    taxEstimate = Math.round((exSum + incSum) * 100) / 100;
    totalEstimate = Math.round((base + exSum) * 100) / 100;
  }

  /** Remaining balance for the active order — uses server total when order is sent, estimate before. */
  $: remainingDue = sentOrder
    ? (parseFloat(sentOrder.amount_due ?? sentOrder.total_amount) || 0)
    : totalEstimate;

  $: changeAmount = cashAmount > remainingDue ? Math.round((cashAmount - remainingDue) * 100) / 100 : 0;

  /* ── Data Loading ──────────────────────────────────────────── */
  type MenuPayload = { cats: MenuCategory[]; items: MenuItem[] };

  function applyMenuPayload(payload: MenuPayload) {
    categories = payload.cats;
    allItems = payload.items;
    const m = new Map<string, MenuItem[]>();
    for (const it of payload.items) {
      const arr = m.get(it.category_id) ?? [];
      arr.push(it);
      m.set(it.category_id, arr);
    }
    itemsByCategory = m;

    // If the variant/customize modal is open, rehydrate `pendingDetail` from
    // the freshly loaded menu (same id) so the modal's `{@const base}` keeps
    // pointing at a real item even after a reconnect-triggered menu refresh.
    // Previously, `applyMenuPayload` replaced `allItems` wholesale, leaving
    // the modal with a stale reference that the evaluate block could treat as
    // falsy, closing the modal unexpectedly.
    if (showConfigModal && pendingItem) {
      const refreshed = payload.items.find((it) => it.id === pendingItem!.id);
      if (refreshed) pendingDetail = refreshed;
    }
  }

  function resetPosBranchState() {
    // Guard: if the user is mid-customize (variant/modifier modal open),
    // don't wipe the menu data those selectors depend on. The reconnect path
    // can re-fire `activeBranch.subscribe` on the *same* branch id, and even
    // though `branchChanged` is false in that case, a defensive callsite in
    // the future could still call this — bail early so we don't drop
    // `categories`/`allItems`/`itemsByCategory` out from under an open modal.
    if (showConfigModal) return;

    activeCategoryId = 'all';
    selectedTableId = null;
    selectedTableName = '';
    showTableModal = false;
    categories = [];
    itemsByCategory = new Map();
    allItems = [];
    realTables = [];
    cart = [];
    checkoutError = null;
    paymentError = null;
    discountValidation = null;
    discountCodeInput = '';
    discountMode = 'none';
    liveOrders = [];
    branchTaxRates = [];
    branchTaxGroups = [];
    receiptHeader = '';
    receiptFooter = '';
    receiptPaperSize = '80mm';
    receiptSettingsBranchId = '';
  }

  async function loadMenu(branchId: string, seq = branchLoadSeq) {
    const cacheKey = `pos_menu_${branchId}`;
    // Only show skeleton when there is no cached data to display immediately
    if (!swrGet(cacheKey)) menuLoading = true;
    loadError = '';
    try {
      const { data } = await swrFetch<MenuPayload>(
        cacheKey,
        async () => {
          const [catRes, itemRes] = await Promise.all([
            menuService.getCategories(branchId),
            menuService.getItems({ branchId, full: true }),
          ]);
          return {
            cats: toArray<MenuCategory>(catRes?.data).filter((c) => c.is_active).sort((a, b) => a.sort_order - b.sort_order),
            items: toArray<MenuItem>(itemRes?.data).filter((i) => i.is_active),
          };
        },
        { ttl: 5 * 60_000, staleTtl: 30 * 60_000, onUpdate: (payload) => { if (seq === branchLoadSeq) applyMenuPayload(payload); } },
      );
      if (seq !== branchLoadSeq) return;
      applyMenuPayload(data);
    } catch (e: unknown) {
      loadError = e instanceof Error ? e.message : 'Failed to load menu';
    } finally {
      menuLoading = false;
    }
  }

  async function loadTables(branchId: string, seq = branchLoadSeq, opts?: { quiet?: boolean }) {
    const quiet = opts?.quiet === true;
    if (!quiet) tablesLoading = true;
    const cacheKey = `pos_tables_${branchId}`;
    try {
      const { data } = await swrFetch<RestaurantTable[]>(
        cacheKey,
        async () => {
          const res = await tableService.getAll(branchId);
          // Match table-orders: include inactive tables so deep-links (?table=) always resolve.
          return res.data ?? [];
        },
        {
          ttl: 2 * 60_000,
          staleTtl: 10 * 60_000,
          onUpdate: (tablesRaw) => {
            void (async () => {
              if (seq !== branchLoadSeq) return;
              const merged = await mergeTablesListWithOccupancyIntents(branchId, tablesRaw);
              if (seq !== branchLoadSeq) return;
              realTables = merged;
              void tick().then(() => applyTablePrefFromUrl());
            })();
          },
        },
      );
      if (seq !== branchLoadSeq) return;
      realTables = await mergeTablesListWithOccupancyIntents(branchId, data);
    } catch { realTables = []; }
    finally {
      if (!quiet) tablesLoading = false;
      if (seq === branchLoadSeq) void tick().then(() => applyTablePrefFromUrl());
    }
  }

  /** Bypass SWR so occupancy matches table-orders / other devices between polls. */
  async function refreshPosTables() {
    const branchId = lastLoadedBranchId ?? get(activeBranch)?.id;
    if (!branchId) return;
    swrInvalidate(`pos_tables_${branchId}`);
    await loadTables(branchId, branchLoadSeq, { quiet: true });
  }

  function openTablePicker() {
    showTableModal = true;
    void refreshPosTables();
  }

  type TaxPayload = { rates: TaxRate[]; groups: TaxGroup[] };

  async function loadTaxRates(branchId: string, seq = branchLoadSeq) {
    const cacheKey = `pos_tax_${branchId}`;
    try {
      const { data } = await swrFetch<TaxPayload>(
        cacheKey,
        async () => {
          const [rateRes, groupRes] = await Promise.all([
            taxService.getActive(branchId),
            taxService.getGroups(branchId),
          ]);
          return { rates: rateRes.data ?? [], groups: groupRes.data ?? [] };
        },
        { ttl: 5 * 60_000, staleTtl: 30 * 60_000, onUpdate: (p) => { if (seq === branchLoadSeq) { branchTaxRates = p.rates; branchTaxGroups = p.groups; } } },
      );
      if (seq !== branchLoadSeq) return;
      branchTaxRates  = data.rates;
      branchTaxGroups = data.groups;
    } catch {
      branchTaxRates  = [];
      branchTaxGroups = [];
    }
  }

  /* ── Quick Add / Config Modal ──────────────────────────────── */
  function quickAddItem(item: MenuItem) {
    if (item.is_out_of_stock) return;
    const key = item.id + '||';
    const idx = cart.findIndex((c) => c.key === key);
    const unit = parsePrice(item.base_price);
    if (idx >= 0) {
      if (cart[idx].qty >= MAX_LINE_QTY) return;
      cart[idx].qty++;
      cart = [...cart];
    } else {
      cart = [...cart, { key, menuItemId: item.id, variantId: null, modifierIds: [], note: '', qty: 1, displayName: item.name, unitEstimate: unit }];
    }
  }

  function handleItemClick(item: MenuItem) {
    if (item.is_out_of_stock) return;
    if (hasModifiersOrVariants(item)) {
      openConfigModal(item);
    } else {
      quickAddItem(item);
    }
  }

  async function openConfigModal(item: MenuItem) {
    pendingItem = item;
    modifierChoiceError = '';
    configQty = 1;
    selectedVariantId = null;
    selectedModifierIds = new Set();
    specialInstructions = '';
    showConfigModal = true;
    // List rows from `GET /v1/menu/items?full=1` include both keys. Slim index
    // rows omit one or both — we must hit `getItem` to hydrate. Requiring BOTH
    // `variants` and `modifier_groups` *keys* (not truthy values) was too
    // strict for items that only have sizes *or* only have add-ons.
    const hasListDetail =
      item != null && 'variants' in item && 'modifier_groups' in item;
    if (hasListDetail) {
      pendingDetail = item;
    } else {
      // Capture the requested id so an in-flight getItem that resolves
      // AFTER the user has opened a different item (or closed the modal)
      // doesn't clobber the current `pendingDetail`.
      const requestedId = item.id;
      try {
        const res = await menuService.getItem(item.id);
        if (showConfigModal && pendingItem?.id === requestedId) {
          pendingDetail = res.data ?? item;
        }
      } catch {
        if (showConfigModal && pendingItem?.id === requestedId) {
          pendingDetail = item;
        }
      }
    }
  }

  function toggleModifier(mod: Modifier, group: ModifierGroup) {
    const base = pendingDetail ?? pendingItem;
    const groups = toArray<ModifierGroup>(base ? (base as any).modifier_groups : undefined);
    if (!groups.length) return;
    const next = new Set(selectedModifierIds);
    if (next.has(mod.id)) { next.delete(mod.id); }
    else {
      const inGroup = groups.find((g) => g.id === group.id);
      const groupMods = toArray<Modifier>(inGroup ? (inGroup as any).modifiers : undefined);
      const selectedInGroup = groupMods.filter((m) => next.has(m.id)).length;
      if (group.max_selections > 0 && selectedInGroup >= group.max_selections) {
        const first = groupMods.find((m) => next.has(m.id));
        if (first) next.delete(first.id);
      }
      next.add(mod.id);
    }
    selectedModifierIds = next;
  }

  function unitPriceForConfig(): number {
    const base = pendingDetail ?? pendingItem;
    if (!base) return 0;
    let unit = parsePrice(base.base_price);
    if (selectedVariantId) {
      const v = toArray<any>((base as any).variants).find((x: any) => x.id === selectedVariantId);
      if (v) unit = variantUnitPrice(base as any, v);
    }
    let adj = 0;
    for (const g of toArray<ModifierGroup>((base as any).modifier_groups)) {
      for (const m of toArray<Modifier>((g as any).modifiers)) {
        if (selectedModifierIds.has(m.id)) adj += parsePrice(m.price_adjustment);
      }
    }
    return Math.round((unit + adj) * 100) / 100;
  }

  function confirmAddToCart() {
    const base = pendingDetail ?? pendingItem;
    if (!base) return;
    modifierChoiceError = '';
    for (const g of toArray<ModifierGroup>((base as any).modifier_groups)) {
      if (!g.is_required) continue;
      const n = toArray<Modifier>((g as any).modifiers).filter((m) => selectedModifierIds.has(m.id)).length;
      if (n < g.min_selections) {
        modifierChoiceError = `Select at least ${g.min_selections} option(s) for “${g.name}”.`;
        return;
      }
    }
    const variantLabel = selectedVariantId ? toArray<any>((base as any).variants).find((v: any) => v.id === selectedVariantId)?.name ?? '' : '';
    const modLabels: string[] = [];
    for (const g of toArray<ModifierGroup>((base as any).modifier_groups)) {
      for (const m of toArray<Modifier>((g as any).modifiers)) { if (selectedModifierIds.has(m.id)) modLabels.push(m.name); }
    }
    const noteTxt = specialInstructions.trim();
    let display = base.name;
    if (variantLabel) display += ` (${variantLabel})`;
    if (modLabels.length) display += ` + ${modLabels.join(', ')}`;
    const key = [base.id, selectedVariantId ?? '', [...selectedModifierIds].sort().join(','), noteTxt].join('|');
    const idx = cart.findIndex((c) => c.key === key);
    const unit = unitPriceForConfig();
    if (idx >= 0) {
      const next = cart[idx].qty + configQty;
      if (next > MAX_LINE_QTY) {
        modifierChoiceError = `This line can’t go above ${MAX_LINE_QTY} each. Add the item again as a new line or lower quantity.`;
        return;
      }
      cart[idx].qty = next;
      cart = [...cart];
    } else {
      const q = Math.min(configQty, MAX_LINE_QTY);
      cart = [
        ...cart,
        {
          key,
          menuItemId: base.id,
          variantId: selectedVariantId,
          modifierIds: [...selectedModifierIds],
          note: noteTxt,
          qty: q,
          displayName: display,
          unitEstimate: unit,
        },
      ];
    }
    showConfigModal = false;
  }

  /* ── Cart Actions ──────────────────────────────────────────── */
  function removeFromCart(i: number) { cart = cart.filter((_, j) => j !== i); }
  function incrementQty(i: number) {
    if (cart[i].qty >= MAX_LINE_QTY) return;
    cart[i].qty++;
    cart = [...cart];
  }
  function decrementQty(i: number) {
    if (cart[i].qty <= 1) { removeFromCart(i); return; }
    cart[i].qty--;
    cart = [...cart];
  }
  function clearCart() {
    cart = [];
    guestLoadOrderId = null;
  }

  /* ── Discount ──────────────────────────────────────────────── */
  async function validateDiscount() {
    const code = discountCodeInput.trim();
    if (!code || !branch?.id) return;
    discountValidating = true;
    try {
      const res = await dedup(`discount_${branch.id}_${code}`, () =>
        discountService.validate(code, branch!.id, subtotalEst),
      );
      discountValidation = res;
    } catch { discountValidation = { valid: false, message: 'Failed to validate code.' }; }
    finally { discountValidating = false; }
  }

  function clearDiscount() {
    discountMode = 'none';
    discountCodeInput = '';
    discountValidation = null;
    manualDiscountValue = 0;
  }

  /* ── Checkout & Payment ────────────────────────────────────── */
  function openCheckout() {
    if (guestLoadOrderId) return;
    if (cart.length === 0) return;
    checkoutError = null;
    clearDiscount();
    paymentStep = 'checkout';
    cashAmount = 0;
    orderNote = '';
    showCheckoutModal = true;
  }

  type PosGuestPayload =
    | { kind: 'order_id'; id: string }
    | { kind: 'order_number'; num: string };

  /** Normalizes `YYYYMMDD-NNNN` from messy input (spaces, en-dash, extra text). */
  function normalizeGuestTicketNumber(raw: string): string | null {
    const compact = raw.replace(/^#/, '').replace(/\s+/g, '').replace(/[\u2013\u2014]/g, '-');
    const m = /(\d{8})-(\d{4})/.exec(compact);
    if (m) return `${m[1]}-${m[2]}`;
    return null;
  }

  /** Parses compact `ddpay:uuid`, legacy `guest_order=` URLs, bare UUID, or `YYYYMMDD-####` ticket numbers. */
  function extractPosGuestPayload(raw: string): PosGuestPayload | null {
    const t = raw.trim();
    if (!t) return null;
    const ddpay = /^ddpay:([0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})$/i.exec(t);
    if (ddpay) return { kind: 'order_id', id: ddpay[1] };
    const g = /[?&]guest_order=([0-9a-f-]{36})/i.exec(t);
    if (g) return { kind: 'order_id', id: g[1] };
    if (
      /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(t)
    ) {
      return { kind: 'order_id', id: t };
    }
    const num = t.replace(/^#/, '').trim();
    if (/^\d{8}-\d{4}$/.test(num)) return { kind: 'order_number', num };
    const extracted = normalizeGuestTicketNumber(t);
    if (extracted) return { kind: 'order_number', num: extracted };
    return null;
  }

  function mapApiOrderToCart(o: ApiOrder): CartLine[] {
    const items = Array.isArray(o.items) ? o.items : [];
    return items.map((line) => ({
      key: `guest-${line.id}`,
      menuItemId: line.menu_item_id,
      variantId: line.variants?.[0]?.id ?? null,
      modifierIds: (line.modifiers ?? [])
        .map((m) => m.id)
        .filter((id): id is string => typeof id === 'string' && id.length > 0),
      note: line.note ?? '',
      qty: typeof line.quantity === 'number' ? line.quantity : parseInt(String(line.quantity), 10) || 1,
      displayName: line.name,
      unitEstimate: parseFloat(String(line.unit_price)) || 0,
    }));
  }

  function applyGuestPosOrder(order: ApiOrder): boolean {
    if (isPaymentSettled(order.payment_status)) {
      scanError = 'This order is already paid.';
      guestOrderUrlHandled = '';
      return false;
    }
    guestLoadOrderId = order.id;
    sentOrder = order;
    cart = [...mapApiOrderToCart(order)];
    orderType = order.type;
    if (order.table_id) {
      selectedTableId = order.table_id;
      selectedTableName = realTables.find((x) => x.id === order.table_id)?.name ?? '—';
    } else {
      selectedTableId = null;
      selectedTableName = '';
    }
    orderNote = order.note ?? '';
    paymentStep = 'payment';
    cashAmount = parseFloat(order.total_amount) || 0;
    showCheckoutModal = false;
    showScanModal = false;
    scanPasteInput = '';
    orderNumberInput = '';
    showSentModal = true;
    return true;
  }

  /**
   * Strip `?guest_order=` from the URL without `goto()` (remount clears cart). Uses SvelteKit `replaceState`.
   */
  function stripGuestOrderQueryFromUrl() {
    if (!browser) return;
    try {
      const url = new URL(window.location.href);
      if (!url.searchParams.has('guest_order')) return;
      url.searchParams.delete('guest_order');
      const q = url.searchParams.toString();
      const next = url.pathname + (q ? `?${q}` : '') + url.hash;
      replaceState(next, get(page).state ?? {});
    } catch {
      /* ignore */
    }
  }

  async function loadGuestOrderFromScan(orderId: string) {
    const b = get(activeBranch);
    if (!b?.id) return;
    scanBusy = true;
    scanError = '';
    try {
      const res = await orderService.get(orderId, b.id);
      if (!applyGuestPosOrder(res.data)) return;
      stripGuestOrderQueryFromUrl();
    } catch (e: unknown) {
      scanError = parseLaravelApiError(e, 'order').title ?? 'Could not load order.';
      guestOrderUrlHandled = '';
    } finally {
      scanBusy = false;
    }
  }

  async function loadGuestOrderByOrderNumber(orderNumber: string) {
    const b = get(activeBranch);
    if (!b?.id) return;
    scanBusy = true;
    scanError = '';
    try {
      const res = await orderService.lookupByOrderNumber(orderNumber, b.id);
      // Match scan flow: reload by id so payload matches GET /orders/{id} (same as QR `ddpay:` path).
      const fresh = await orderService.get(res.data.id, b.id);
      if (!applyGuestPosOrder(fresh.data)) return;
      stripGuestOrderQueryFromUrl();
    } catch (e: unknown) {
      scanError = parseLaravelApiError(e, 'order').title ?? 'Could not load order.';
      guestOrderUrlHandled = '';
    } finally {
      scanBusy = false;
    }
  }

  async function loadGuestOrderByOrderNumberField() {
    const normalized = normalizeGuestTicketNumber(orderNumberInput);
    if (!normalized) {
      scanError = 'Enter the ticket number from the customer’s screen (e.g. 20260412-0001). Spaces and dashes are OK.';
      return;
    }
    await stopGuestCamera();
    await loadGuestOrderByOrderNumber(normalized);
  }

  async function applyPasteFallback() {
    const t = scanPasteInput.trim();
    if (!t) {
      scanError = 'Paste a value or use order number / camera above.';
      return;
    }
    const p = extractPosGuestPayload(t);
    if (!p) {
      scanError = 'Could not read that. Enter the order number, or scan the customer QR.';
      return;
    }
    await stopGuestCamera();
    if (p.kind === 'order_id') await loadGuestOrderFromScan(p.id);
    else await loadGuestOrderByOrderNumber(p.num);
  }

  async function stopGuestCamera() {
    if (qrReader) {
      try {
        await qrReader.stop();
      } catch {
        /* already stopped */
      }
      try {
        qrReader.clear?.();
      } catch {
        /* ignore */
      }
      qrReader = null;
    }
    scanCameraActive = false;
  }

  async function startGuestCameraScan() {
    scanError = '';
    if (scanCameraActive) {
      await stopGuestCamera();
      return;
    }
    scanCameraActive = true;
    await tick();
    try {
      const { Html5Qrcode } = await import('html5-qrcode');
      const reader = new Html5Qrcode('pos-guest-qr-reader');
      qrReader = reader;
      await reader.start(
        { facingMode: 'environment' },
        { fps: 8, qrbox: { width: 260, height: 260 } },
        async (decoded: string) => {
          await stopGuestCamera();
          const p = extractPosGuestPayload(decoded);
          if (!p) {
            scanError = 'Unrecognized QR. Enter the order number instead.';
            return;
          }
          if (p.kind === 'order_id') await loadGuestOrderFromScan(p.id);
          else await loadGuestOrderByOrderNumber(p.num);
        },
        () => {},
      );
    } catch {
      await stopGuestCamera();
      scanError = 'Camera unavailable. Enter the order number, or allow camera access.';
    }
  }

  function openScanGuestOrderModal() {
    scanError = '';
    scanPasteInput = '';
    orderNumberInput = '';
    void stopGuestCamera();
    showScanModal = true;
  }

  function closeScanGuestOrderModal() {
    void stopGuestCamera();
    showScanModal = false;
  }

  async function sendOrder() {
    const b = branch;
    if (guestLoadOrderId) {
      checkoutError = {
        title: 'Guest order loaded',
        lines: ['Collect payment for the scanned order, or close the payment dialog to clear the cart.'],
      };
      return;
    }
    if (orderType === 'dine_in' && !selectedTableId) {
      checkoutError = {
        title: 'Select a table',
        lines: [
          'For Dine in, choose a table on the right (Select Table), or use Takeout if there is no table.',
        ],
      };
      return;
    }
    if (!b?.id || cart.length === 0) return;
    submitting = true;
    checkoutError = null;

    // Same rule the rest of the app uses: `navigator.onLine` alone misses the
    // "server is unreachable on a live network" case. `isEffectiveOffline`
    // checks both signals so order creation behaves identically to cash
    // payment and status transitions.
    const offline = isEffectiveOffline();

    try {
      if (offline) {
        // Offline path: create a local optimistic order via the repo and build a
        // synthetic sentOrder so the payment step has the correct total_amount.
        const user = get(currentUser);
        const orderUuid = await createOrderOffline({
          tenant_id: user?.tenant_id ?? '',
          branch_id: b.id,
          user_id: user?.id?.toString() ?? null,
          user_name: user?.name ?? null,
          type: orderType,
          source: 'pos',
          table_id: orderType === 'dine_in' ? selectedTableId : null,
          note: orderNote || null,
          discount_code: discountMode === 'code' && discountValidation?.valid ? discountCodeInput.trim() : null,
          manual_discount: discountMode === 'manual' && manualDiscountValue > 0
            ? { type: manualDiscountType, value: manualDiscountValue }
            : null,
          lines: cart.map((l) => ({
            menu_item_id: l.menuItemId,
            quantity: l.qty,
            variant_id: l.variantId,
            modifier_ids: l.modifierIds,
            note: l.note || null,
          })),
          // Pass the POS-computed monetary snapshot so the cached order payload
          // has real totals (KDS / orders / table-orders / POS history all
          // render these fields directly).
          subtotal: subtotalEst,
          tax_amount: taxEstimate,
          discount_amount: appliedDiscount,
          total_amount: totalEstimate,
          taxes: taxLines.map((t) => ({
            name: t.name,
            rate: branchTaxRates.find((r) => r.name === t.name)?.rate
              ?? branchTaxGroups.flatMap((g) => g.rates).find((r) => r.name === t.name)?.rate
              ?? '0',
            amount: String(t.amount.toFixed(2)),
            category: 'tax',
          })),
        });

        // Re-read the cached payload so the payment modal gets the canonical
        // totals + order_number we just stored. Falls back to a synthetic shape
        // if the cache read somehow fails (shouldn't happen — we just wrote it).
        const cached = await db.orders.get(orderUuid);
        const cachedPayload = cached?.payload as Record<string, unknown> | undefined;
        sentOrder = (cachedPayload ?? {
          id: orderUuid,
          order_number: 'OFFLINE',
          type: orderType,
          status: 'received',
          table_id: orderType === 'dine_in' ? selectedTableId : null,
          note: orderNote || null,
          total_amount: String(totalEstimate),
          amount_due: String(totalEstimate),
          amount_paid: '0.00',
          payment_status: null,
          payments: [],
          items: [],
          _local_only: true,
        }) as unknown as ApiOrder;
      } else {
        const payload: Parameters<typeof orderService.create>[0] = {
          branch_id: b.id,
          type: orderType,
          table_id: orderType === 'dine_in' ? selectedTableId : null,
          note: orderNote || null,
          idempotency_key: crypto.randomUUID(),
          items: cart.map((l) => ({ menu_item_id: l.menuItemId, quantity: l.qty, variant_id: l.variantId, modifier_ids: l.modifierIds, note: l.note || null })),
        };
        if (discountMode === 'code' && discountValidation?.valid) {
          payload.discount_code = discountCodeInput.trim();
        } else if (discountMode === 'manual' && manualDiscountValue > 0) {
          payload.manual_discount = { type: manualDiscountType, value: manualDiscountValue };
        }
        const res = await orderService.create(payload);
        sentOrder = res.data;
      }

      if (sentOrder) mergeLiveOrder(sentOrder);

      showCheckoutModal = false;
      paymentStep = 'payment';
      showSentModal = true;
      cart = [];
      selectedTableId = null;
      selectedTableName = '';
      clearDiscount();
    } catch (e: unknown) {
      checkoutError = parseLaravelApiError(e, 'order');
    } finally { submitting = false; }
  }

  async function handleCashPayment() {
    if (!sentOrder || !branch?.id) return;

    // Policy: Amount Tendered is required and must cover the full remaining
    // due. Partial cash tenders are rejected at the UI layer. Overtender is
    // fine — `changeAmount` already displays the difference back.
    const check = validateTender(cashAmount, remainingDue);
    if (!check.ok) {
      paymentError = { title: 'Payment', lines: [check.message] };
      return;
    }
    const tenderAmount = Math.min(check.tender, remainingDue);

    paymentBusy = true;
    paymentError = null;

    // Use the offline repo when the order hasn't reached the server yet
    // (_local_only) or when the device is effectively offline — prevents a
    // 404 against an unsynced order. `isEffectiveOffline` covers both
    // `navigator.onLine === false` and "server unreachable" so the two
    // cash paths (online / offline) stay in sync with the rest of the app.
    const localOnly = !!(sentOrder as unknown as Record<string, unknown>)._local_only;
    const offline = isEffectiveOffline();

    try {
      if (localOnly || offline) {
        const user = get(currentUser);
        await recordCashOffline({
          order_uuid: sentOrder.id,
          amount: tenderAmount,
          branch_id: branch.id,
          tenant_id: user?.tenant_id ?? '',
          user_id: user?.id?.toString() ?? '',
          exact_amount: check.tender,
        });

        // Rehydrate `sentOrder` from Dexie so we reflect the same
        // server-shaped payload (payments[], amount_paid, amount_due,
        // payment_state) that `recordCashOffline` wrote to the cache.
        const fresh = await db.orders.get(sentOrder.id);
        if (fresh?.payload) {
          sentOrder = fresh.payload as typeof sentOrder;
        } else {
          const newPaid = parseFloat(sentOrder.amount_paid ?? '0') + tenderAmount;
          const newDue  = Math.max(0, parseFloat(sentOrder.total_amount ?? '0') - newPaid);
          sentOrder = {
            ...sentOrder,
            amount_paid: newPaid.toFixed(2),
            amount_due: newDue.toFixed(2),
            payments: [
              ...(sentOrder.payments ?? []),
              {
                id: crypto.randomUUID(),
                method: 'cash',
                display_method: 'Cash',
                amount: String(tenderAmount),
                status: 'pending',
                paid_at: null,
                receipt_number: null,
              } as ApiOrderTender,
            ],
          };
        }
        cashAmount = 0;
      } else {
        await paymentService.recordCash({
          order_id: sentOrder.id,
          branch_id: branch.id,
          idempotency_key: crypto.randomUUID(),
          amount: tenderAmount,
        });

        // Reload order to get authoritative amount_paid / amount_due
        const refreshed = await orderService.get(sentOrder.id, branch.id);
        sentOrder = refreshed.data;

        // Stay open so staff can print the receipt; Close button dismisses.
        cashAmount = 0;
      }
    } catch (e: unknown) {
      paymentError = parseLaravelApiError(e, 'payment');
    } finally { paymentBusy = false; }
  }

  function closeSentModal() {
    const wasPaid = sentOrder ? parseFloat(sentOrder.amount_due ?? sentOrder.total_amount) <= 0.009 : false;
    showSentModal = false;
    sentOrder = null;
    paymentError = null;
    cashAmount = 0;
    if (guestLoadOrderId || wasPaid) {
      cart = [];
      guestLoadOrderId = null;
    }
  }

  async function printReceipt() {
    const printWidth =
      receiptPaperSize === '58mm' ? '50mm' : receiptPaperSize === '88mm' ? '80mm' : '72mm';
    document.documentElement.style.setProperty('--dd-print-width', printWidth);
    showReceipt = true;
    await tick();
    await runPrintLifecycle();
    showReceipt = false;
    document.documentElement.style.removeProperty('--dd-print-width');
  }

  async function loadReceiptSettings(branchId: string, seq = branchLoadSeq) {
    if (!branchId || receiptSettingsBranchId === branchId) return;
    try {
      const res = await branchService.getSettings(branchId);
      if (seq !== branchLoadSeq) return;
      const settings = res.data ?? {};
      receiptHeader = settings['receipt_header'] ?? '';
      receiptFooter = settings['receipt_footer'] ?? '';
      receiptPaperSize =
        settings['receipt_paper_size'] === '58mm' || settings['receipt_paper_size'] === '88mm'
          ? settings['receipt_paper_size']
          : '80mm';
      receiptSettingsBranchId = branchId;
    } catch {
      receiptHeader = '';
      receiptFooter = '';
      receiptPaperSize = '80mm';
      receiptSettingsBranchId = branchId;
    }
  }

  /* ── Live orders ───────────────────────────────────────────── */
  /** Same notion as GET /orders?active=1 (kitchen / open tickets). */
  function orderEligibleForLiveStrip(o: ApiOrder): boolean {
    const s = (o.status ?? '').toLowerCase();
    return s !== 'served' && s !== 'canceled' && s !== 'voided';
  }

  function liveStripTicket(o: ApiOrder): string {
    const num = (o.order_number ?? '').trim();
    if (num !== '') return num.split('-').pop() ?? num;
    const id = o.id ?? '';
    return id ? id.slice(0, 8) : '—';
  }

  function mergeLiveOrder(order: ApiOrder) {
    const i = liveOrders.findIndex((o) => o.id === order.id);
    const prev = i >= 0 ? liveOrders[i] : undefined;
    if (shouldIgnoreStaleLifecycle(prev, order)) return;
    if (i >= 0) {
      liveOrders = [...liveOrders.slice(0, i), order, ...liveOrders.slice(i + 1)];
    } else {
      liveOrders = [order, ...liveOrders].slice(0, 25);
    }
  }

  /**
   * Echo/mutations only populate the strip after load — full page refresh left it empty.
   * Seed from API (online) or Dexie (offline) so the first five chips appear immediately.
   */
  async function loadLiveOrdersStrip(branchId: string, seq: number) {
    try {
      let fetched: ApiOrder[] = [];
      if (isEffectiveOffline()) {
        const cached = await db.orders.where('branch_id').equals(branchId).toArray();
        fetched = cached
          .map((r) => r.payload as ApiOrder)
          .filter((o) => Boolean(o?.id) && orderEligibleForLiveStrip(o));
      } else {
        const res = await orderService.list({ branch_id: branchId, active: '1' });
        fetched = res.data ?? [];
      }
      if (seq !== branchLoadSeq) return;

      const byId = new Map<string, ApiOrder>();
      for (const o of fetched) {
        if (o?.id && orderEligibleForLiveStrip(o)) byId.set(o.id, o);
      }
      for (const o of liveOrders) {
        if (o?.id) byId.set(o.id, o);
      }

      liveOrders = [...byId.values()]
        .sort((a, b) => {
          const ta = new Date(a.created_at ?? 0).getTime();
          const tb = new Date(b.created_at ?? 0).getTime();
          return tb - ta;
        })
        .slice(0, 25);
    } catch {
      /* Strip stays echo-driven only */
    }
  }

  /* ── Lifecycle ─────────────────────────────────────────────── */
  onDestroy(() => {
    void stopGuestCamera();
  });

  afterNavigate(() => {
    void tick().then(() => applyTablePrefFromUrl());
  });

  onMount(() => {
    const unsub = activeBranch.subscribe((b) => {
      const nextBranchId = b?.id ?? null;
      const branchChanged = nextBranchId !== lastLoadedBranchId;
      if (branchChanged) {
        lastLoadedBranchId = nextBranchId;
        branchLoadSeq += 1;
        resetPosBranchState();
      } else if (showConfigModal) {
        // Same branch (e.g. reconnect re-fired the activeBranch store) AND
        // the cashier is mid-customize. Skip the redundant menu/tables/tax
        // reloads so we don't race the `swrFetch.onUpdate` callback against
        // the open modal and trigger a subtree rebuild that closes it.
        return;
      }
      if (!b?.id) { menuLoading = false; loadError = 'Select a branch first.'; disconnectBranchEcho(); return; }
      const seq = branchLoadSeq;
      loadError = '';
      loadMenu(b.id, seq);
      loadTables(b.id, seq);
      loadTaxRates(b.id, seq);
      void loadReceiptSettings(b.id, seq);
      const tok = typeof localStorage !== 'undefined' ? localStorage.getItem('dd_token') : null;
      disconnectBranchEcho();
      if (tok) connectBranchEcho(tok, b.id, mergeLiveOrder);
      void loadLiveOrdersStrip(b.id, seq);
    });

    mutationUnsub = offlineMutationBus.subscribe((evt) => {
      if (!evt) return;
      const bid = lastLoadedBranchId;
      if (!bid || evt.branch_id !== bid) return;
      if (getOutboxDraining() && evt.origin === 'broadcast') return;

      const liveStripKick =
        evt.kind === 'order.create' ||
        evt.kind === 'order.transition' ||
        evt.kind === 'order.advance';
      if (liveStripKick) {
        void (async () => {
          const row = await db.orders.get(evt.entity_uuid);
          const payload = row?.payload as unknown as ApiOrder | undefined;
          if (payload?.id) mergeLiveOrder(payload);
        })();
      }

      if (
        evt.kind === 'order.create' ||
        evt.kind === 'order.transition' ||
        evt.kind === 'order.advance' ||
        evt.kind === 'order.cancel' ||
        evt.kind === 'order.void' ||
        evt.kind === 'payment.cash' ||
        evt.kind === 'table_session.ensure' ||
        evt.kind === 'table_session.end'
      ) {
        void (async () => {
          if (evt.kind === 'table_session.ensure' && evt.table_id) {
            await recordTableOccupancyIntent(evt.branch_id, evt.table_id, 'occupied');
          } else if (evt.kind === 'table_session.end' && evt.table_id) {
            await recordTableOccupancyIntent(evt.branch_id, evt.table_id, 'available');
          }
          swrInvalidate(`pos_tables_${evt.branch_id}`);
          const branchId = lastLoadedBranchId;
          if (!branchId) return;
          await loadTables(branchId, branchLoadSeq, { quiet: true });
        })();
      }
    });

    tablesPollInterval = setInterval(() => {
      if (!browser || document.visibilityState !== 'visible') return;
      const b = lastLoadedBranchId ?? get(activeBranch)?.id;
      if (!b) return;
      void refreshPosTables();
    }, 20_000);

    return () => {
      unsub();
      mutationUnsub?.();
      disconnectBranchEcho();
      if (tablesPollInterval) {
        clearInterval(tablesPollInterval);
        tablesPollInterval = null;
      }
    };
  });
</script>

<div class="pos-container">
  <!-- ═══════════════ LEFT: MENU PANEL ═══════════════ -->
  <main class="menu-panel">
    <div class="top-bar">
      <button type="button" class="icon-btn" on:click={() => goto('/dashboard')} title="Back">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M15 18l-6-6 6-6"/></svg>
      </button>
      <div class="search-field">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
        <input type="text" placeholder="Search menu..." bind:value={searchQuery} />
      </div>
      <button type="button" class="scan-action-btn" data-requires-online on:click={openScanGuestOrderModal} aria-label="Scan guest QR" title="Scan guest QR">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25">
          <path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/>
          <path d="M14 14h2v2h-2zM18 14h2v6h-6v-2M14 18h2"/>
        </svg>
      </button>
    </div>

    {#if loadError}
      <p class="load-err">{loadError}</p>
    {/if}

    <div class="live-strip">
      <span class="live-dot"></span>
      <span class="live-label">LIVE</span>
      {#each liveOrders.slice(0, 5) as o (o.id)}
        <span class="live-chip" class:chip-ready={o.status === 'ready'} class:chip-prep={o.status === 'preparing'}>
          #{liveStripTicket(o)} · {(o.status ?? '').toUpperCase()}
        </span>
      {/each}
      <a href={ROUTES.POS_HISTORY} class="live-strip__history">Show history</a>
    </div>

    {#if menuLoading}
      <div class="menu-skel" aria-hidden="true">
        <div class="cat-card-strip cat-card-strip--skel">
          {#each { length: 6 } as _, i (i)}
            <div class="skel-cat-card skel-shine"></div>
          {/each}
        </div>
        <div class="product-grid product-grid--skel">
          {#each { length: 10 } as _, i (i)}
            <div class="skel-product-tile">
              <div class="skel-product-tile__img skel-shine"></div>
              <div class="skel-product-tile__body">
                <div class="skel-line skel-line--title skel-shine"></div>
                <div class="skel-line skel-line--price skel-shine"></div>
              </div>
            </div>
          {/each}
        </div>
      </div>
    {:else}
      <nav class="cat-card-strip" aria-label="Menu categories">
        <button
          type="button"
          class="cat-card"
          class:cat-card--active={activeCategoryId === 'all'}
          on:click={() => (activeCategoryId = 'all')}
          aria-current={activeCategoryId === 'all' ? 'true' : undefined}
        >
          <span class="cat-card__content">
            <span class="cat-card__name">All items</span>
            <span class="cat-card__desc">Browse every available menu item.</span>
            <span class="cat-card__count">{allItems.length}</span>
          </span>
        </button>
        {#each categories as cat (cat.id)}
          {@const count = itemsByCategory.get(cat.id)?.length ?? 0}
          <button
            type="button"
            class="cat-card"
            class:cat-card--active={activeCategoryId === cat.id}
            on:click={() => (activeCategoryId = cat.id)}
            aria-current={activeCategoryId === cat.id ? 'true' : undefined}
          >
            <span class="cat-card__content">
              <span class="cat-card__name">{cat.name}</span>
              <span class="cat-card__desc">{cat.description || 'No description provided.'}</span>
              <span class="cat-card__count">{count}</span>
            </span>
          </button>
        {/each}
      </nav>

      {#if filteredItems.length === 0}
        {#if allItems.length === 0 && !searchQuery.trim()}
          <section class="empty-state empty-state--menu" aria-live="polite">
            <div class="empty-state__art" aria-hidden="true">
              <svg viewBox="0 0 240 160" fill="none">
                <rect x="28" y="24" width="184" height="112" rx="18" fill="var(--color-surface-pure)" stroke="var(--color-stroke-sand)" stroke-width="2" />
                <rect x="44" y="42" width="112" height="14" rx="7" fill="var(--color-field-mist)" />
                <rect x="44" y="66" width="148" height="10" rx="5" fill="var(--color-field-mist)" />
                <rect x="44" y="82" width="128" height="10" rx="5" fill="var(--color-field-mist)" />
                <circle cx="179" cy="98" r="22" fill="#fef4f2" stroke="var(--color-brand-persimmon)" stroke-width="2" />
                <path d="M179 88v20M169 98h20" stroke="var(--color-brand-persimmon)" stroke-width="3" stroke-linecap="round" />
              </svg>
            </div>
            <h3 class="empty-state__title">Menu is not set up yet</h3>
            <p class="empty-state__desc">Create your first menu item to start taking POS orders.</p>
            <button type="button" class="empty-state__cta" on:click={() => goto('/menus/create')}>
              <span class="empty-state__cta-icon" aria-hidden="true">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4">
                  <path d="M12 5v14M5 12h14" stroke-linecap="round" />
                </svg>
              </span>
              Create Menu
            </button>
          </section>
        {:else}
          <div class="empty-state">No items found.</div>
        {/if}
      {:else}
        <div class="product-grid">
          {#each filteredItems as p (p.id)}
            <button type="button" class="product-tile" class:oos={p.is_out_of_stock} on:click={() => handleItemClick(p)} transition:fade={{ duration: 120 }}>
              {#if p.is_out_of_stock}<div class="oos-badge">SOLD OUT</div>{/if}
              <div class="tile-img">
                {#if itemImageUrl(p) && !brokenPosItemImages[p.id]}
                  <img
                    src={itemImageUrl(p)!}
                    alt={p.name}
                    loading="lazy"
                    on:error={() => markPosItemImageBroken(p.id)}
                  />
                {:else}
                  <div class="tile-img-placeholder" aria-hidden="true">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2" /><circle cx="8.5" cy="8.5" r="1.5" /><polyline points="21 15 16 10 5 21" /></svg>
                  </div>
                {/if}
              </div>
              <div class="tile-body">
                <span class="tile-name">{p.name}</span>
                <span class="tile-price">{$moneyDisplay.format(parsePrice(p.base_price))}</span>
              </div>
              {#if hasModifiersOrVariants(p)}
                <div class="tile-badge">Customize</div>
              {/if}
            </button>
          {/each}
        </div>
      {/if}
    {/if}
  </main>

  <!-- ═══════════════ RIGHT: ORDER PANEL ═══════════════ -->
  <aside class="order-panel">
    <div class="op-header">
      <h2>Current Order</h2>
      <div class="order-type-toggle">
          <button type="button" class:active={orderType === 'dine_in'} on:click={() => (orderType = 'dine_in')}>
            <span class="order-type-btn-inner">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25">
                <rect x="3" y="3" width="18" height="18" rx="3"/><path d="M3 9h18M9 3v18"/>
              </svg>
              Dine In
            </span>
          </button>
          <button type="button" class:active={orderType === 'takeout'} on:click={() => (orderType = 'takeout')}>
            <span class="order-type-btn-inner"><AppStrokeIcon name="shopping-bag" size={15} strokeWidth={2.25} /> Takeout</span>
          </button>
      </div>
    </div>

    {#if orderType === 'dine_in'}
      <button type="button" class="table-pick" on:click={openTablePicker} transition:slide>
        <div class="tp-left">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M3 9h18M9 3v18"/></svg>
          <span>{selectedTableName || 'Select Table'}</span>
        </div>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M19 9l-7 7-7-7"/></svg>
      </button>
    {/if}

    <div class="cart-scroll">
      {#if cart.length === 0}
        <div class="cart-empty">
          <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="var(--color-stroke-sand)" stroke-width="1.5"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
          <p>Tap items to start an order</p>
        </div>
      {:else}
        {#each cart as line, i (line.key)}
          <div class="cart-line" transition:slide={{ duration: 150 }}>
            <div class="cl-qty-controls">
              <button type="button" on:click={() => decrementQty(i)}>−</button>
              <span class="cl-qty">{line.qty}</span>
              <button
                type="button"
                on:click={() => incrementQty(i)}
                disabled={line.qty >= MAX_LINE_QTY}
                title={line.qty >= MAX_LINE_QTY ? `Max ${MAX_LINE_QTY} per line` : ''}
              >+</button>
            </div>
            <div class="cl-info">
              <span class="cl-name">{line.displayName}</span>
              {#if line.note}<span class="cl-note">{line.note}</span>{/if}
            </div>
            <div class="cl-right">
              <span class="cl-price">{$moneyDisplay.format(line.unitEstimate * line.qty)}</span>
              <button type="button" class="cl-del" on:click={() => removeFromCart(i)} title="Remove">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
          </div>
        {/each}
        <button type="button" class="clear-cart-btn" on:click={clearCart}>Clear all</button>
      {/if}
    </div>

    <div class="op-footer">
      <div class="summary-lines">
        <div class="s-line"><span>Subtotal ({cartCount} items)</span><span>{$moneyDisplay.format(subtotalEst)}</span></div>
        {#if appliedDiscount > 0}
          <div class="s-line s-discount"><span>Discount</span><span>-{$moneyDisplay.format(appliedDiscount)}</span></div>
        {/if}
        {#each taxLines as tl (tl.name)}
          <div class="s-line"><span>{tl.name}</span><span>{$moneyDisplay.format(tl.amount)}</span></div>
        {/each}
        <div class="s-line s-total"><span>Total</span><span>{$moneyDisplay.format(totalEstimate)}</span></div>
      </div>
      <button type="button" class="checkout-btn" disabled={cart.length === 0 || submitting} on:click={openCheckout}>
        Charge {$moneyDisplay.format(totalEstimate)}
      </button>
    </div>
  </aside>

  <!-- ═══════════════ MODALS ═══════════════ -->

  <!-- Config Modal (Modifiers / Variants) -->
  {#if showConfigModal && (pendingDetail ?? pendingItem)}
    {@const base = pendingDetail ?? pendingItem}
    <div class="modal-bg" transition:fade={{ duration: 150 }} role="presentation">
      <div class="config-modal" in:fly={{ y: 40, duration: 250 }}>
        <div class="cm-hero">
          {#if itemImageUrl(base!) && !brokenPosItemImages[base!.id]}
            <img
              src={itemImageUrl(base!)!}
              alt={base!.name}
              on:error={() => markPosItemImageBroken(base!.id)}
            />
          {:else}
            <div class="cm-hero-placeholder" aria-hidden="true">
              <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2" /><circle cx="8.5" cy="8.5" r="1.5" /><polyline points="21 15 16 10 5 21" /></svg>
            </div>
          {/if}
          <button type="button" class="cm-close" aria-label="Close" on:click={() => (showConfigModal = false)}>
            <AppStrokeIcon name="close" size={20} strokeWidth={2.25} />
          </button>
        </div>
        <div class="cm-body">
          <div class="cm-header">
            <div><h3>{base!.name}</h3>{#if base!.description}<p class="cm-desc">{base!.description}</p>{/if}</div>
            <div class="cm-price">{$moneyDisplay.format(unitPriceForConfig())}</div>
          </div>

          {#if toArray<any>(base!.variants).length > 0}
            <div class="cm-section">
              <span class="section-label">SIZE / VARIANT</span>
              <div class="option-grid">
                <button
                  type="button"
                  class="option-chip"
                  class:selected={selectedVariantId === null}
                  on:click={() => (selectedVariantId = null)}
                >
                  <span class="oc-name">Original</span>
                  <span class="oc-price">{$moneyDisplay.format(parsePrice(base!.base_price))}</span>
                </button>
                {#each toArray<any>(base!.variants) as v (v.id)}
                  {@const vUnit = variantUnitPrice(base!, v)}
                  <button type="button" class="option-chip" class:selected={selectedVariantId === v.id} on:click={() => (selectedVariantId = v.id)}>
                    <span class="oc-name">{v.name}</span>
                    <span class="oc-price">{$moneyDisplay.format(vUnit)}</span>
                  </button>
                {/each}
              </div>
            </div>
          {/if}

          {#each base!.modifier_groups ?? [] as g (g.id)}
            <div class="cm-section">
              <span class="section-label">{g.name}{g.is_required ? ' *' : ''} <span class="label-hint">(pick {g.min_selections}–{g.max_selections})</span></span>
              <div class="option-grid">
                {#each g.modifiers ?? [] as mod (mod.id)}
                  <button type="button" class="option-chip" class:selected={selectedModifierIds.has(mod.id)} on:click={() => toggleModifier(mod, g)}>
                    {mod.name} <span class="oc-price">+{$moneyDisplay.format(parsePrice(mod.price_adjustment))}</span>
                  </button>
                {/each}
              </div>
            </div>
          {/each}

          <div class="cm-section">
            <label for="pos-instr">SPECIAL INSTRUCTIONS</label>
            <textarea id="pos-instr" bind:value={specialInstructions} placeholder="E.g. No salt, extra spicy…" rows="2"></textarea>
          </div>

          {#if modifierChoiceError}
            <p class="modifier-inline-err" role="status">{modifierChoiceError}</p>
          {/if}

          <div class="cm-footer">
            <div class="qty-stepper">
              <button type="button" on:click={() => (configQty = Math.max(1, configQty - 1))}>−</button>
              <span>{configQty}</span>
              <button
                type="button"
                on:click={() => (configQty = Math.min(MAX_LINE_QTY, configQty + 1))}
                disabled={configQty >= MAX_LINE_QTY}
              >+</button>
            </div>
            <button type="button" class="add-btn" on:click={confirmAddToCart}>
              Add to order — {$moneyDisplay.format(unitPriceForConfig() * configQty)}
            </button>
          </div>
        </div>
      </div>
    </div>
  {/if}

  <!-- Table Selector Modal -->
  {#if showTableModal}
    <div class="modal-bg" transition:fade={{ duration: 150 }} role="presentation">
      <div class="table-modal" in:fly={{ y: 20, duration: 200 }}>
        <div class="tm-header">
          <h3>Select Table</h3>
          <button type="button" class="cm-close" aria-label="Close" on:click={() => (showTableModal = false)}>
            <AppStrokeIcon name="close" size={20} strokeWidth={2.25} />
          </button>
        </div>
        {#if tablesLoading}
          <p class="tm-loading">Loading tables…</p>
        {:else if realTables.length === 0}
          <p class="tm-loading">No tables available.</p>
        {:else}
          <div class="table-map">
            {#each realTables as t (t.id)}
              {@const occ = t.active_session_count > 0}
              <button type="button" class="table-cell" class:selected={selectedTableId === t.id} class:occupied={occ}
                on:click={() => { selectedTableId = t.id; selectedTableName = t.name; showTableModal = false; }}>
                <span class="tc-name">{t.name}</span>
                <span class="tc-cap">{t.capacity ?? '–'} seats</span>
                {#if occ}<span class="tc-status occ">Occupied</span>{:else}<span class="tc-status open">Open</span>{/if}
              </button>
            {/each}
          </div>
        {/if}
        <button type="button" class="link-btn" on:click={() => { selectedTableId = null; selectedTableName = ''; showTableModal = false; }}>No table (counter)</button>
      </div>
    </div>
  {/if}

  <!-- Checkout Modal -->
  {#if showCheckoutModal}
    <div class="modal-bg" transition:fade={{ duration: 150 }} role="presentation">
      <div class="checkout-modal" in:fly={{ y: 30, duration: 250 }}>
        <div class="ck-header">
          <div class="ck-header-copy">
            <h3>Checkout</h3>
            <p>Review items, discounts, and taxes before sending.</p>
          </div>
          <button type="button" class="cm-close" aria-label="Close" on:click={() => (showCheckoutModal = false)}>
            <AppStrokeIcon name="close" size={20} strokeWidth={2.25} />
          </button>
        </div>

        <div class="ck-body">
          <!-- Order summary -->
          <div class="ck-summary">
            {#each cart as line (line.key)}
              <div class="ck-line">
                <span class="ck-qty">{line.qty}×</span>
                <span class="ck-item">{line.displayName}</span>
                <span class="ck-lp">{$moneyDisplay.format(line.unitEstimate * line.qty)}</span>
              </div>
            {/each}
          </div>

          {#if orderType === 'dine_in'}
            <div class="ck-section">
              <span class="section-label">Table</span>
              <p class="ck-table-summary">
                {selectedTableName || 'Not selected'}
              </p>
              <button
                type="button"
                class="link-btn ck-table-change"
                on:click={() => {
                  showCheckoutModal = false;
                  openTablePicker();
                }}
              >
                {selectedTableName ? 'Change table' : 'Select table'}
              </button>
            </div>
          {/if}

          <!-- Discount section -->
          <div class="ck-section">
            <span class="section-label">Discount</span>
            <div class="discount-tabs">
              <button type="button" class:active={discountMode === 'none'} on:click={() => { clearDiscount(); }}>None</button>
              <button type="button" class:active={discountMode === 'code'} on:click={() => { discountMode = 'code'; manualDiscountValue = 0; }}>Code</button>
              <button type="button" class:active={discountMode === 'manual'} on:click={() => { discountMode = 'manual'; discountCodeInput = ''; discountValidation = null; }}>Manual</button>
            </div>

            {#if discountMode === 'code'}
              <div class="discount-code-row" transition:slide={{ duration: 150 }}>
                <input type="text" bind:value={discountCodeInput} placeholder="Enter code" on:keydown={(e) => e.key === 'Enter' && validateDiscount()} />
                <button type="button" class="apply-btn" disabled={discountValidating || !discountCodeInput.trim()} on:click={validateDiscount}>
                  {discountValidating ? '…' : 'Apply'}
                </button>
              </div>
              {#if discountValidation}
                {#if discountValidation.valid}
                  <div class="discount-msg valid">
                    {discountValidation.data?.type === 'percentage' ? `${discountValidation.data.value}% off` : `${$moneyDisplay.format(Number(discountValidation.data?.value))} off`}
                    — saves {$moneyDisplay.format(discountValidation.data?.deduction ?? 0)}
                  </div>
                {:else}
                  <div class="discount-msg invalid">{discountValidation.message}</div>
                {/if}
              {/if}
            {/if}

            {#if discountMode === 'manual'}
              <div class="manual-discount-row" transition:slide={{ duration: 150 }}>
                <select bind:value={manualDiscountType}>
                  <option value="percentage">%</option>
                  <option value="fixed">Amount</option>
                </select>
                <input type="number" step="0.01" min="0" bind:value={manualDiscountValue} placeholder="0" />
              </div>
            {/if}
          </div>

          <!-- Order note -->
          <div class="ck-section">
            <label for="pos-note">Order Note</label>
            <input id="pos-note" type="text" bind:value={orderNote} placeholder="E.g. Customer name, special request…" class="note-input" />
          </div>

          <!-- Totals -->
          <div class="ck-totals">
            <div class="ct-row"><span>Subtotal</span><span>{$moneyDisplay.format(subtotalEst)}</span></div>
            {#if appliedDiscount > 0}
              <div class="ct-row ct-discount"><span>Discount</span><span>-{$moneyDisplay.format(appliedDiscount)}</span></div>
            {/if}
            {#each taxLines as tl (tl.name)}
              <div class="ct-row ct-tax">
                <span>{tl.name}</span>
                <span>{$moneyDisplay.format(tl.amount)}</span>
              </div>
            {/each}
            <div class="ct-row ct-total"><span>Total</span><span>{$moneyDisplay.format(totalEstimate)}</span></div>
          </div>

          {#if checkoutError}
            <div class="pos-alert pos-alert--error" role="alert" transition:slide={{ duration: 180 }}>
              <div class="pos-alert__top">
                <span class="pos-alert__badge" aria-hidden="true">!</span>
                <div class="pos-alert__copy">
                  <p class="pos-alert__title">{checkoutError.title}</p>
                  <ul class="pos-alert__list">
                    {#each checkoutError.lines as line}
                      <li>{line}</li>
                    {/each}
                  </ul>
                </div>
                <button type="button" class="pos-alert__dismiss" on:click={() => (checkoutError = null)} aria-label="Dismiss">
                  <AppStrokeIcon name="close" size={18} strokeWidth={2.25} />
                </button>
              </div>
            </div>
          {/if}

          <button
            type="button"
            class="send-btn"
            disabled={submitting || (orderType === 'dine_in' && !selectedTableId)}
            on:click={sendOrder}
          >
            {submitting ? 'Sending…' : 'Send to Kitchen'}
          </button>
        </div>
      </div>
    </div>
  {/if}

  {#if showScanModal}
    <div class="modal-bg" transition:fade={{ duration: 150 }}>
      <div class="sent-modal scan-guest-modal" in:fly={{ y: 20, duration: 250 }}>
        <button type="button" class="scan-dismiss" on:click={closeScanGuestOrderModal} aria-label="Close">
          <AppStrokeIcon name="close" size={22} strokeWidth={2.25} />
        </button>
        <h3>Guest pay order</h3>
        <p class="scan-hint">Enter the order number from the customer’s screen, or scan their QR.</p>

        <label class="scan-label" for="pos-guest-order-num">Order number</label>
        <input
          id="pos-guest-order-num"
          class="scan-order-input"
          type="text"
          bind:value={orderNumberInput}
          placeholder="e.g. 20260412-0001"
          autocomplete="off"
          on:keydown={(e) => e.key === 'Enter' && loadGuestOrderByOrderNumberField()}
        />
        <button type="button" class="send-btn" disabled={scanBusy} on:click={loadGuestOrderByOrderNumberField}>
          {scanBusy ? 'Loading…' : 'Load order'}
        </button>

        <div class="scan-divider"><span>or</span></div>

        <button type="button" class="scan-cam-btn" disabled={scanBusy} on:click={startGuestCameraScan}>
          {scanCameraActive ? 'Stop camera' : 'Scan QR code'}
        </button>
        {#if scanCameraActive}
          <div id="pos-guest-qr-reader" class="scan-reader"></div>
        {/if}

        <details class="scan-advanced">
          <summary>Paste URL or code</summary>
          <textarea class="scan-input" bind:value={scanPasteInput} rows="2" placeholder="Legacy link or ddpay:…"></textarea>
          <button type="button" class="scan-paste-btn" disabled={scanBusy} on:click={applyPasteFallback}>
            Parse and load
          </button>
        </details>

        {#if scanError}
          <p class="scan-err" role="alert">{scanError}</p>
        {/if}
      </div>
    </div>
  {/if}

  <!-- Order Sent + Payment Modal -->
  {#if showSentModal && sentOrder}
    <div class="modal-bg" transition:fade={{ duration: 150 }}>
      <div class="sent-modal" in:fly={{ y: 20, duration: 250 }}>
        <button type="button" class="sent-close" aria-label="Close payment modal" on:click={closeSentModal}>
          <AppStrokeIcon name="close" size={20} strokeWidth={2.25} />
        </button>

        {#if guestLoadOrderId}
          <div class="sent-icon sent-icon--guest" aria-hidden="true">
            <AppStrokeIcon name="link" size={36} strokeWidth={1.75} />
          </div>
          <h3>Guest order #{sentOrder.order_number}</h3>
          <p class="sent-guest-hint">Collect payment — the order goes to the kitchen after cash is recorded.</p>
        {:else if (sentOrder as unknown as Record<string, unknown>)._local_only}
          <div class="sent-icon" aria-hidden="true">
            <AppStrokeIcon name="check" size={36} strokeWidth={2.5} />
          </div>
          <h3>Order queued <span class="offline-pill">Pending sync</span></h3>
          <p class="sent-guest-hint">You're offline — the order is saved locally and will sync when connection returns.</p>
        {:else}
          <div class="sent-icon" aria-hidden="true">
            <AppStrokeIcon name="check" size={36} strokeWidth={2.5} />
          </div>
          <h3>Order #{sentOrder.order_number}</h3>
        {/if}
        <p class="sent-total">Total: <strong>{$moneyDisplay.format(sentOrder.total_amount)}</strong></p>

        {#if sentOrder.payments && sentOrder.payments.length > 0}
          <div class="tenders-list">
            {#each sentOrder.payments as t (t.id)}
              <div class="tender-row">
                <span class="tender-method">{t.method === 'cash' ? 'Cash' : t.method === 'stripe' ? 'Card' : t.method}</span>
                <span class="tender-amount">+{$moneyDisplay.format(t.amount)}</span>
              </div>
            {/each}
          </div>
        {/if}

        {#if remainingDue > 0.009}
          <div class="remaining-row" transition:slide={{ duration: 150 }}>
            Remaining: <strong>{$moneyDisplay.format(remainingDue)}</strong>
          </div>
        {/if}

        <div class="payment-section">
          <p class="pay-label">{(sentOrder.payments?.length ?? 0) > 0 ? 'Add Tender' : 'Collect Payment'}</p>

          {#if paymentError}
            <div class="pos-alert pos-alert--error pos-alert--compact" role="alert">
              <div class="pos-alert__top">
                <span class="pos-alert__badge" aria-hidden="true">!</span>
                <div class="pos-alert__copy">
                  <p class="pos-alert__title">{paymentError.title}</p>
                  <ul class="pos-alert__list">
                    {#each paymentError.lines as line}
                      <li>{line}</li>
                    {/each}
                  </ul>
                </div>
                <button type="button" class="pos-alert__dismiss" on:click={() => (paymentError = null)} aria-label="Dismiss">
                  <AppStrokeIcon name="close" size={18} strokeWidth={2.25} />
                </button>
              </div>
            </div>
          {/if}

          {#if remainingDue > 0.009}
            <div class="cash-row">
              <label for="pos-cash">Amount tendered <span class="required" aria-hidden="true">*</span></label>
              <input
                id="pos-cash"
                type="number"
                step="0.01"
                min={remainingDue.toFixed(2)}
                required
                aria-invalid={cashAmount > 0 && cashAmount + 0.009 < remainingDue}
                bind:value={cashAmount}
                placeholder={remainingDue.toFixed(2)}
              />
            </div>
            {#if cashAmount > 0 && cashAmount + 0.009 < remainingDue}
              <p class="cash-hint cash-hint--error" role="alert">
                Amount tendered must be at least {$moneyDisplay.format(remainingDue)}.
              </p>
            {:else if cashAmount > 0 && changeAmount > 0}
              <div class="change-display" transition:slide={{ duration: 150 }}>
                Change: <strong>{$moneyDisplay.format(changeAmount)}</strong>
              </div>
            {/if}

            <div class="pay-btns">
              <button
                type="button"
                class="pay-btn cash"
                disabled={paymentBusy || cashAmount <= 0 || cashAmount + 0.009 < remainingDue}
                on:click={handleCashPayment}
              >
                {#if paymentBusy}
                  Processing…
                {:else}
                  <span class="pay-btn__inner"><AppStrokeIcon name="banknotes" size={18} strokeWidth={2} /> Cash</span>
                {/if}
              </button>
              <button type="button" class="pay-btn card" disabled title="Card payments coming soon">
                <span class="pay-btn__inner"><AppStrokeIcon name="credit-card" size={18} strokeWidth={2} /> Card</span>
              </button>
            </div>
            <button type="button" class="skip-btn" on:click={closeSentModal}>Skip — Pay Later</button>
          {:else}
            <div class="paid-badge">Paid in full</div>
            <button type="button" class="pay-btn print-btn" on:click={printReceipt}>
              <span class="pay-btn__inner">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                Print Receipt
              </span>
            </button>
            <button type="button" class="skip-btn" on:click={closeSentModal}>Close</button>
          {/if}
        </div>
      </div>
    </div>
  {/if}
</div>

<!-- ═══ THERMAL RECEIPT — rendered via shared component, print-only ═══ -->
{#if showReceipt && sentOrder}
  <OrderReceipt
    order={sentOrder}
    branchName={branch?.name ?? ''}
    branchAddress={branch?.address ?? ''}
    branchCity={branch?.city ?? ''}
    currency={branchCurrency}
    receiptHeader={receiptHeader}
    receiptFooter={receiptFooter}
  />
{/if}

<style>
  /* ═══════════════ LAYOUT ═══════════════ */
  .pos-container { position: fixed; inset: 0; background: var(--color-canvas-bone); display: flex; font-family: inherit; overflow: hidden; }

  /* ═══════════════ MENU PANEL ═══════════════ */
  .menu-panel { flex: 1; display: flex; flex-direction: column; padding: 20px 22px; overflow: hidden; min-width: 0; gap: 12px; }

  .top-bar { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
  .icon-btn {
    width: 42px; height: 42px; border-radius: 12px;
    background: var(--color-nav-slate); border: none;
    cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    color: var(--color-text-inverse);
    box-shadow: 0 4px 14px rgba(15, 23, 42, 0.22);
    transition: background 0.15s, box-shadow 0.15s;
  }
  .icon-btn:hover { background: var(--color-nav-slate-deep); box-shadow: 0 8px 22px rgba(15, 23, 42, 0.32); }
  .search-field {
    flex: 1; min-width: 0; display: flex; align-items: center; gap: 8px;
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: 12px; padding: 0 14px; height: 42px;
    transition: border-color 0.15s, box-shadow 0.15s;
  }
  .search-field:focus-within {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 3px rgba(227, 66, 52, 0.08);
  }
  .search-field svg { color: var(--color-text-pebble); flex-shrink: 0; }
  .search-field input { border: none; outline: none; flex: 1; font-weight: 600; font-size: 14px; background: transparent; font-family: inherit; color: var(--color-text-ink); }
  .search-field input::placeholder { color: var(--color-text-pebble); }
  .scan-action-btn {
    width: 42px; height: 42px;
    border-radius: 12px; border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure); color: var(--color-text-ink);
    cursor: pointer; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
    transition: border-color 0.15s, box-shadow 0.15s;
  }
  .scan-action-btn:hover {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 3px 10px rgba(227, 66, 52, 0.12);
    color: var(--color-brand-persimmon);
  }

  .load-err { color: var(--color-error-fg); font-weight: 700; padding: 10px 14px; background: var(--color-error-bg); border-radius: 12px; font-size: 13px; border: 1px solid rgba(220, 38, 38, 0.18); }

  .live-strip {
    display: flex; flex-wrap: nowrap; gap: 6px; align-items: center;
    padding: 8px 14px;
    background: var(--color-nav-slate); border-radius: 12px;
    overflow-x: auto; overflow-y: hidden; scrollbar-width: none; -ms-overflow-style: none; -webkit-overflow-scrolling: touch;
    flex-shrink: 0;
  }
  .live-strip::-webkit-scrollbar { display: none; }
  .live-dot { width: 6px; height: 6px; border-radius: 50%; background: #22c55e; animation: pulse 2s infinite; flex-shrink: 0; }
  @keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.4; } }
  .live-label { font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.1em; color: rgba(255,255,255,0.5); flex-shrink: 0; }
  .live-chip { font-size: 10px; font-weight: 900; padding: 3px 10px; border-radius: 999px; white-space: nowrap; flex-shrink: 0; color: var(--color-text-pebble); background: var(--color-field-mist); }
  .chip-ready { background: #dcfce7; color: #059669; }
  .chip-prep { background: #FFF7ED; color: #ca8a04; }
  .live-strip__history {
    margin-left: auto;
    flex-shrink: 0;
    font-size: 11px;
    font-weight: 800;
    color: rgba(255, 255, 255, 0.65);
    text-decoration: none;
    white-space: nowrap;
  }
  .live-strip__history:hover {
    color: #fff;
    text-decoration: underline;
  }

  /* ── Skeleton ── */
  .menu-skel { display: flex; flex-direction: column; gap: 14px; flex: 1; min-height: 0; }
  @keyframes skel-flow {
    0% { background-position: 120% 0; }
    100% { background-position: -120% 0; }
  }
  .skel-shine {
    background: linear-gradient(
      105deg,
      var(--color-field-mist) 0%, var(--color-field-mist) 34%,
      color-mix(in srgb, var(--color-surface-pure) 88%, var(--color-field-mist)) 50%,
      var(--color-field-mist) 66%, var(--color-field-mist) 100%
    );
    background-size: 220% 100%;
    animation: skel-flow 1.35s ease-in-out infinite;
  }
  @media (prefers-reduced-motion: reduce) { .skel-shine { animation: none; opacity: 0.92; } }
  .cat-card-strip--skel { display: flex; gap: 10px; overflow: hidden; flex-shrink: 0; padding-bottom: 2px; }
  .skel-cat-card { flex: 0 0 auto; width: 136px; height: 90px; border-radius: 14px; }
  .product-grid--skel { overflow-y: auto; flex: 1; padding-bottom: 8px; }
  .skel-product-tile {
    background: var(--color-surface-pure); border-radius: 18px;
    border: 1.5px solid var(--color-stroke-sand); overflow: hidden; display: flex; flex-direction: column;
  }
  .skel-product-tile__img { height: 86px; width: 100%; }
  .skel-product-tile__body { padding: 12px 12px 14px; display: flex; flex-direction: column; gap: 8px; }
  .skel-line { height: 12px; border-radius: 6px; }
  .skel-line--title { width: 88%; }
  .skel-line--price { width: 42%; height: 14px; }

  /* ── Category cards ── */
  .cat-card-strip {
    display: flex; gap: 8px; overflow-x: auto; padding-bottom: 4px;
    flex-shrink: 0; scrollbar-width: none; -ms-overflow-style: none;
  }
  .cat-card-strip::-webkit-scrollbar { display: none; }
  .cat-card {
    flex: 0 0 auto; min-width: 90px; max-width: 130px; height: 60px;
    border-radius: 14px; border: 2px solid var(--color-stroke-sand);
    cursor: pointer; padding: 8px 12px;
    font-family: inherit; text-align: center; background: var(--color-surface-pure);
    transition: border-color 0.15s, background 0.15s;
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px;
  }
  .cat-card:hover { border-color: var(--color-brand-persimmon); }
  .cat-card:focus-visible { outline: 2.5px solid var(--color-brand-persimmon); outline-offset: 2px; }
  .cat-card--active {
    border-color: var(--color-brand-persimmon);
    background: #fef4f2;
  }
  .cat-card__content { display: flex; flex-direction: column; align-items: center; gap: 2px; }
  .cat-card__name {
    font-size: 13px; font-weight: 800; color: var(--color-text-ink); line-height: 1.2;
  }
  .cat-card--active .cat-card__name { color: var(--color-brand-persimmon); }
  .cat-card__desc { display: none; }
  .cat-card__count {
    font-size: 10px; font-weight: 700; color: var(--color-text-pebble);
  }
  .cat-card--active .cat-card__count { color: var(--color-brand-persimmon); }

  .empty-state { text-align: center; color: var(--color-text-pebble); padding: 60px 20px; font-weight: 600; font-size: 14px; }
  .empty-state--menu {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    padding: 28px 18px 24px;
  }
  .empty-state__art {
    width: min(100%, 280px);
    color: var(--color-brand-persimmon);
  }
  .empty-state__art svg {
    width: 100%;
    height: auto;
    display: block;
  }
  .empty-state__title {
    margin: 2px 0 0;
    font-size: 18px;
    font-weight: 900;
    letter-spacing: -0.01em;
    color: var(--color-text-ink);
  }
  .empty-state__desc {
    margin: 0;
    max-width: 320px;
    font-size: 13px;
    line-height: 1.5;
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .empty-state__cta {
    margin-top: 6px;
    border: none;
    border-radius: 12px;
    background: var(--color-brand-persimmon);
    color: #fff;
    min-height: 42px;
    padding: 10px 16px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-family: inherit;
    font-size: 13px;
    font-weight: 900;
    letter-spacing: 0.01em;
    cursor: pointer;
    transition: transform 0.16s ease, box-shadow 0.16s ease, opacity 0.16s ease;
  }
  .empty-state__cta:hover {
    transform: translateY(-1px);
    box-shadow: 0 10px 18px rgba(227, 66, 52, 0.25);
  }
  .empty-state__cta:active { transform: translateY(0); }
  .empty-state__cta:focus-visible { outline: 2.5px solid var(--color-brand-persimmon); outline-offset: 2px; }
  .empty-state__cta-icon {
    width: 22px;
    height: 22px;
    border-radius: 999px;
    background: rgba(255,255,255,0.2);
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }

  /* ── Product Grid ── */
  .product-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 10px; overflow-y: auto; flex: 1; padding-bottom: 14px; align-content: start; scrollbar-width: none; -ms-overflow-style: none; }
  .product-grid::-webkit-scrollbar { display: none; }
  .product-tile {
    background: var(--color-surface-pure);
    border-radius: 18px;
    border: 1px solid var(--color-stroke-sand);
    cursor: pointer; position: relative; text-align: left;
    transition: border-color 0.15s ease, transform 0.15s ease, box-shadow 0.15s ease;
    font-family: inherit; overflow: hidden;
    display: flex; flex-direction: column;
  }
  .product-tile:hover {
    border-color: var(--color-brand-persimmon);
    transform: translateY(-2px);
    box-shadow: 0 10px 28px rgba(15, 23, 42, 0.1);
  }
  .product-tile:active { transform: scale(0.98); }
  .product-tile:focus-visible { outline: 2.5px solid var(--color-brand-persimmon); outline-offset: 2px; }
  .tile-img { height: 86px; overflow: hidden; background: var(--color-field-mist); position: relative; flex-shrink: 0; }
  .tile-img img { width: 100%; height: 100%; object-fit: cover; }
  .tile-img-placeholder {
    height: 100%; display: flex; align-items: center; justify-content: center;
    color: var(--color-text-pebble); opacity: 0.35;
  }
  .tile-body {
    padding: 11px 12px 13px; flex: 1;
    display: flex; flex-direction: column; justify-content: space-between; gap: 6px;
  }
  .tile-name {
    display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
    font-weight: 800; font-size: 13px; color: var(--color-text-ink);
    line-height: 1.28; margin: 0; word-break: break-word; min-height: calc(1.28em * 2);
    letter-spacing: -0.01em;
  }
  .tile-price {
    display: inline-block; font-weight: 900; font-size: 14.5px;
    color: var(--color-brand-persimmon); line-height: 1.2; letter-spacing: -0.02em;
  }
  .oos { opacity: 0.38; filter: grayscale(0.85); pointer-events: none; }
  .oos-badge {
    position: absolute; top: 8px; right: 8px;
    background: rgba(15, 23, 42, 0.80); backdrop-filter: blur(8px);
    color: white; padding: 3px 9px; border-radius: 8px; font-size: 9.5px; font-weight: 900; letter-spacing: 0.05em; z-index: 2;
  }
  .tile-badge {
    position: absolute; bottom: 9px; right: 9px;
    background: rgba(124, 58, 237, 0.10); color: #7c3aed;
    border: 1px solid rgba(124, 58, 237, 0.18); padding: 3px 8px; border-radius: 8px; font-size: 9.5px; font-weight: 800;
  }

  /* ═══════════════ ORDER PANEL ═══════════════ */
  .order-panel { width: 300px; background: var(--color-surface-pure); border-left: 1.5px solid var(--color-stroke-sand); display: flex; flex-direction: column; box-shadow: -3px 0 18px rgba(15, 23, 42, 0.04); }
  .op-header { padding: 14px 16px 12px; border-bottom: 1px solid var(--color-stroke-sand); flex-shrink: 0; }
  .op-header h2 { font-size: 14px; font-weight: 900; margin: 0 0 10px; letter-spacing: -0.01em; color: var(--color-text-ink); }
  .order-type-toggle { display: grid; grid-template-columns: 1fr 1fr; background: var(--color-field-mist); padding: 3px; border-radius: 13px; margin-bottom: 16px; gap: 3px; }
  .order-type-toggle button { border: none; padding: 10px; border-radius: 11px; font-weight: 700; cursor: pointer; background: transparent; font-family: inherit; font-size: 13px; color: var(--color-text-pebble); transition: background 0.18s, color 0.18s, box-shadow 0.18s; }
  .order-type-toggle button.active { background: var(--color-surface-pure); color: var(--color-brand-persimmon); box-shadow: 0 2px 10px rgba(0,0,0,0.08), 0 1px 3px rgba(0,0,0,0.06); }
  .order-type-btn-inner { display: inline-flex; align-items: center; justify-content: center; gap: 6px; }

  .table-pick {
    display: flex; align-items: center; justify-content: space-between;
    margin: 15px 20px 10px; width: calc(100% - 40px); padding: 12px 16px;
    border: 2px dashed var(--color-stroke-sand); border-radius: 14px;
    cursor: pointer; background: transparent; font-family: inherit;
    transition: border-color 0.15s, background 0.15s;
  }
  .table-pick:hover { border-color: color-mix(in srgb, var(--color-brand-persimmon) 50%, var(--color-stroke-sand)); background: rgba(227, 66, 52, 0.02); }
  .tp-left { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 14px; color: var(--color-text-ink); }

  .cart-scroll { flex: 1; overflow-y: auto; padding: 6px 12px; scrollbar-width: none; -ms-overflow-style: none; }
  .cart-scroll::-webkit-scrollbar { display: none; }
  .cart-empty { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 14px; height: 100%; color: var(--color-text-pebble); }
  .cart-empty p { font-weight: 600; font-size: 13px; }

  .cart-line { display: flex; align-items: center; gap: 8px; padding: 9px 0; border-bottom: 1px solid var(--color-canvas-bone); }
  .cl-qty-controls { display: flex; align-items: center; background: var(--color-field-mist); border-radius: 7px; overflow: hidden; flex-shrink: 0; }
  .cl-qty-controls button { border: none; background: transparent; width: 26px; height: 26px; font-weight: 800; font-size: 14px; cursor: pointer; font-family: inherit; color: var(--color-text-ink); transition: background 0.12s; }
  .cl-qty-controls button:hover:not(:disabled) { background: rgba(0,0,0,0.07); }
  .cl-qty-controls button:disabled { opacity: 0.3; cursor: not-allowed; }
  .cl-qty { font-weight: 900; font-size: 13px; min-width: 22px; text-align: center; }
  .cl-info { flex: 1; min-width: 0; }
  .cl-name { display: block; font-weight: 700; font-size: 13px; line-height: 1.3; overflow: hidden; text-overflow: ellipsis; color: var(--color-text-ink); }
  .cl-note { display: block; font-size: 11px; color: var(--color-text-pebble); font-style: italic; margin-top: 2px; }
  .cl-right { display: flex; align-items: center; gap: 6px; flex-shrink: 0; }
  .cl-price { font-weight: 800; font-size: 13px; color: var(--color-text-ink); }
  .cl-del { background: none; border: none; color: var(--color-text-pebble); cursor: pointer; padding: 4px; border-radius: 7px; display: flex; transition: background 0.12s, color 0.12s; }
  .cl-del:hover { background: var(--color-error-bg); color: var(--color-error-fg); }
  .clear-cart-btn { border: none; background: none; color: var(--color-text-pebble); font-size: 12px; font-weight: 700; cursor: pointer; text-decoration: underline; margin-top: 10px; font-family: inherit; padding: 4px 0; }

  .op-footer { padding: 12px 16px 16px; border-top: 1px solid var(--color-stroke-sand); flex-shrink: 0; }
  .summary-lines { margin-bottom: 12px; }
  .s-line { display: flex; justify-content: space-between; font-size: 12px; color: var(--color-text-pebble); padding: 3px 0; margin-bottom: 5px; font-weight: 600; }
  .s-discount { color: #16a34a; font-weight: 700; }
  .s-total { font-weight: 900; font-size: 16px; color: var(--color-text-ink); padding-top: 8px; border-top: 1px solid var(--color-stroke-sand); margin-top: 4px; letter-spacing: -0.02em; }
  .checkout-btn {
    width: 100%; background: var(--color-brand-persimmon); color: white; border: none;
    padding: 13px; border-radius: 12px; font-weight: 900; font-size: 13px; cursor: pointer;
    box-shadow: 0 8px 24px rgba(227,66,52,0.28), 0 2px 6px rgba(227,66,52,0.16);
    font-family: inherit; letter-spacing: -0.01em;
    transition: transform 0.15s, box-shadow 0.15s;
  }
  .checkout-btn:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 12px 32px rgba(227,66,52,0.34), 0 3px 8px rgba(227,66,52,0.18); }
  .checkout-btn:active:not(:disabled) { transform: scale(0.99); }
  .checkout-btn:disabled { opacity: 0.38; cursor: not-allowed; }

  /* ═══════════════ MODALS ═══════════════ */
  .modal-bg { position: fixed; inset: 0; background: rgba(15,23,42,0.52); backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px); display: flex; align-items: center; justify-content: center; z-index: 1000; padding: 24px; }

  /* Config modal */
  .config-modal { background: var(--color-surface-pure); width: 100%; max-width: 560px; border-radius: 24px; overflow: hidden; display: flex; flex-direction: column; max-height: 90vh; box-shadow: 0 30px 70px rgba(15, 23, 42, 0.22); }
  .cm-hero { height: 190px; position: relative; flex-shrink: 0; background: var(--color-field-mist); }
  .cm-hero img { width: 100%; height: 100%; object-fit: cover; }
  .cm-hero-placeholder {
    width: 100%; height: 100%;
    display: flex; align-items: center; justify-content: center;
    color: var(--color-text-pebble); opacity: 0.35;
  }
  .cm-close {
    position: absolute;
    top: 12px;
    right: 12px;
    width: 36px;
    height: 36px;
    border-radius: 12px;
    background: rgba(255,255,255,0.92);
    backdrop-filter: blur(6px);
    border: 1.5px solid var(--color-stroke-sand);
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 5;
    color: var(--color-text-pebble);
    transition: background 0.14s, color 0.14s, box-shadow 0.14s;
    box-shadow: var(--shadow-xs);
  }
  .cm-close:hover { background: white; color: var(--color-text-ink); box-shadow: var(--shadow-sm); }
  .cm-body { padding: 22px; overflow-y: auto; }
  .cm-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; gap: 12px; }
  .cm-header h3 { font-size: 20px; font-weight: 900; margin: 0; letter-spacing: -0.02em; }
  .cm-desc { color: var(--color-text-pebble); font-size: 13px; margin-top: 4px; line-height: 1.45; }
  .cm-price { font-size: 21px; font-weight: 900; color: var(--color-brand-persimmon); flex-shrink: 0; letter-spacing: -0.02em; }
  .cm-section { margin-bottom: 20px; }
  .cm-section label, .cm-section .section-label { display: block; font-size: 10.5px; font-weight: 900; color: var(--color-text-pebble); margin-bottom: 8px; letter-spacing: 0.07em; text-transform: uppercase; }
  .label-hint { font-weight: 600; text-transform: none; letter-spacing: 0; }
  .option-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
  .option-chip {
    background: var(--color-surface-pure); border: 2px solid var(--color-stroke-sand);
    padding: 11px 14px; border-radius: 13px; cursor: pointer; text-align: left;
    font-weight: 700; font-size: 13px; font-family: inherit;
    transition: border-color 0.14s, background 0.14s, box-shadow 0.14s;
    box-shadow: var(--shadow-xs);
  }
  .option-chip:hover { border-color: var(--color-brand-persimmon); box-shadow: 0 3px 10px rgba(227,66,52,0.08); }
  .option-chip.selected { border-color: var(--color-brand-persimmon); background: color-mix(in srgb, var(--color-brand-persimmon) 6%, var(--color-surface-pure)); box-shadow: 0 4px 14px rgba(227,66,52,0.12); }
  .oc-name { display: block; }
  .cm-section textarea {
    width: 100%; border: 2px solid var(--color-stroke-sand); border-radius: 13px;
    padding: 11px 14px; font-family: inherit; font-weight: 600; font-size: 13px;
    outline: none; box-sizing: border-box; resize: none; background: var(--color-surface-pure);
    transition: border-color 0.14s, box-shadow 0.14s; color: var(--color-text-ink);
  }
  .cm-section textarea:focus { border-color: var(--color-brand-persimmon); box-shadow: 0 0 0 3px rgba(227,66,52,0.08); }
  .cm-footer { display: flex; gap: 12px; align-items: center; margin-top: 10px; padding-top: 16px; border-top: 1.5px solid var(--color-field-mist); }
  .qty-stepper { display: flex; align-items: center; background: var(--color-field-mist); border-radius: 13px; overflow: hidden; border: 1.5px solid var(--color-stroke-sand); }
  .qty-stepper button { border: none; background: none; width: 42px; height: 46px; font-size: 18px; font-weight: 800; cursor: pointer; font-family: inherit; color: var(--color-text-ink); transition: background 0.12s; }
  .qty-stepper button:hover:not(:disabled) { background: rgba(0,0,0,0.06); }
  .qty-stepper button:disabled { opacity: 0.35; cursor: not-allowed; }
  .qty-stepper span { font-size: 16px; font-weight: 900; min-width: 30px; text-align: center; color: var(--color-text-ink); }
  .add-btn {
    flex: 1; background: var(--color-brand-persimmon); color: white; border: none;
    padding: 14px; border-radius: 14px; font-weight: 900; font-size: 14px;
    cursor: pointer; font-family: inherit; letter-spacing: -0.01em;
    box-shadow: 0 6px 20px rgba(227,66,52,0.26); transition: transform 0.14s, box-shadow 0.14s;
  }
  .add-btn:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 10px 28px rgba(227,66,52,0.32); }
  .add-btn:active { transform: scale(0.98); }
  .add-btn:disabled { opacity: 0.38; cursor: not-allowed; box-shadow: none; }

  /* Table Modal */
  .table-modal {
    background: var(--color-surface-pure);
    padding: 24px;
    border-radius: 24px;
    width: min(580px, 100%);
    max-width: 100%;
    max-height: 86vh;
    overflow-y: auto;
    scrollbar-width: none;
    -ms-overflow-style: none;
    box-sizing: border-box;
    box-shadow: 0 30px 70px rgba(15, 23, 42, 0.22);
  }
  .table-modal::-webkit-scrollbar { display: none; }
  .tm-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
  .tm-header h3 { margin: 0; font-size: 19px; font-weight: 900; letter-spacing: -0.02em; }
  .tm-loading { text-align: center; color: var(--color-text-pebble); padding: 30px; }
  .table-map { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
  .table-cell {
    border: 2px solid var(--color-stroke-sand);
    border-radius: 16px;
    padding: 16px 12px;
    cursor: pointer;
    text-align: center;
    background: var(--color-surface-pure);
    font-family: inherit;
    transition: border-color 0.15s, transform 0.15s, box-shadow 0.15s, background 0.15s;
    min-height: 96px;
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 3px;
    box-shadow: var(--shadow-xs);
  }
  .table-cell:hover { border-color: var(--color-brand-persimmon); transform: translateY(-2px); box-shadow: 0 6px 18px rgba(227, 66, 52, 0.12); }
  .table-cell.selected { background: var(--color-brand-persimmon); color: white; border-color: var(--color-brand-persimmon); box-shadow: 0 10px 28px rgba(227, 66, 52, 0.32); }
  .table-cell.selected .tc-status { color: rgba(255,255,255,0.8); }
  .tc-name { display: block; font-weight: 900; font-size: 15px; letter-spacing: -0.02em; }
  .tc-cap { display: block; font-size: 11px; color: var(--color-text-pebble); margin: 2px 0; }
  .table-cell.selected .tc-cap { color: rgba(255,255,255,0.7); }
  .tc-status { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; }
  .tc-status.occ { color: var(--color-brand-persimmon); }
  .tc-status.open { color: var(--color-success-fg); }
  .table-cell.occupied { border-style: dashed; opacity: 0.85; }
  .link-btn { display: block; margin: 18px auto 0; background: none; border: none; color: var(--color-text-pebble); font-weight: 700; cursor: pointer; text-decoration: underline; font-family: inherit; font-size: 13px; transition: color 0.12s; }
  .link-btn:hover { color: var(--color-text-ink); }

  /* Checkout Modal */
  .checkout-modal {
    background: var(--color-surface-pure); border-radius: 24px;
    width: min(560px, 100%); max-width: 100%; max-height: 90vh;
    overflow-y: auto; box-shadow: 0 30px 70px rgba(15, 23, 42, 0.22);
  }
  .ck-header { display: flex; justify-content: space-between; align-items: flex-start; padding: 22px 24px 0; gap: 12px; }
  .ck-header-copy h3 { margin: 0; font-size: 20px; font-weight: 900; letter-spacing: -0.02em; }
  .ck-header-copy p { margin: 5px 0 0; font-size: 12px; font-weight: 600; color: var(--color-text-pebble); }
  .ck-body { padding: 16px 24px 24px; }

  .ck-summary { margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1.5px solid var(--color-field-mist); max-height: 160px; overflow-y: auto; scrollbar-width: none; -ms-overflow-style: none; }
  .ck-summary::-webkit-scrollbar { display: none; }
  .ck-line { display: flex; align-items: center; gap: 8px; padding: 4px 0; font-size: 13px; }
  .ck-qty { font-weight: 800; color: var(--color-text-pebble); width: 28px; flex-shrink: 0; }
  .ck-item { flex: 1; font-weight: 600; }
  .ck-lp { font-weight: 800; }

  .ck-section { margin-bottom: 18px; }
  .ck-section label, .ck-section .section-label { display: block; font-size: 10.5px; font-weight: 900; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.07em; margin-bottom: 10px; }
  .ck-table-summary { margin: 0 0 4px; font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .ck-table-change { margin-top: 4px !important; margin-left: 0 !important; text-align: left; }

  .discount-tabs { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 6px; margin-bottom: 12px; }
  .discount-tabs button { border: 2px solid var(--color-stroke-sand); background: var(--color-surface-pure); padding: 9px; border-radius: 11px; font-weight: 700; font-size: 12px; cursor: pointer; font-family: inherit; transition: border-color 0.14s, background 0.14s, color 0.14s; }
  .discount-tabs button.active { border-color: var(--color-brand-persimmon); background: rgba(227,66,52,0.06); color: var(--color-brand-persimmon); font-weight: 800; }

  .discount-code-row { display: flex; gap: 8px; }
  .discount-code-row input { flex: 1; border: 2px solid var(--color-field-mist); border-radius: 11px; padding: 10px 14px; font-weight: 700; font-size: 13px; font-family: inherit; outline: none; text-transform: uppercase; transition: border-color 0.14s; }
  .discount-code-row input:focus { border-color: var(--color-brand-persimmon); }
  .apply-btn { background: var(--color-nav-slate); color: white; border: none; padding: 10px 18px; border-radius: 11px; font-weight: 800; font-size: 12px; cursor: pointer; font-family: inherit; transition: background 0.14s; }
  .apply-btn:hover:not(:disabled) { background: var(--color-nav-slate-deep); }
  .apply-btn:disabled { opacity: 0.4; }

  .discount-msg { font-size: 12px; font-weight: 700; padding: 8px 12px; border-radius: 9px; margin-top: 8px; }
  .discount-msg.valid { background: #dcfce7; color: #166534; }
  .discount-msg.invalid { background: var(--color-error-bg); color: var(--color-error-fg); }

  .modifier-inline-err {
    margin: 0 0 14px; padding: 11px 14px; border-radius: 13px;
    font-size: 13px; font-weight: 700;
    background: var(--color-error-bg); color: var(--color-error-fg);
    border: 1px solid rgba(220, 38, 38, 0.18);
  }

  .pos-alert { margin-bottom: 16px; border-radius: 14px; overflow: hidden; border: 1px solid rgba(220, 38, 38, 0.22); background: linear-gradient(180deg, #fff5f5 0%, #fff 100%); box-shadow: 0 4px 16px rgba(15, 23, 42, 0.06); }
  .pos-alert--compact { margin-bottom: 12px; }
  .pos-alert__top { display: flex; align-items: flex-start; gap: 10px; padding: 14px 14px 14px 16px; }
  .pos-alert__badge { flex-shrink: 0; width: 28px; height: 28px; border-radius: 50%; background: var(--color-brand-persimmon); color: white; font-weight: 900; font-size: 14px; display: flex; align-items: center; justify-content: center; line-height: 1; }
  .pos-alert__copy { flex: 1; min-width: 0; text-align: left; }
  .pos-alert__title { margin: 0 0 6px; font-size: 14px; font-weight: 900; color: var(--color-text-ink); }
  .pos-alert__list { margin: 0; padding-left: 18px; font-size: 13px; font-weight: 600; color: var(--color-text-ink); line-height: 1.45; }
  .pos-alert__list li + li { margin-top: 4px; }
  .pos-alert__dismiss {
    flex-shrink: 0;
    border: none;
    background: transparent;
    color: var(--color-text-pebble);
    cursor: pointer;
    padding: 4px;
    font-family: inherit;
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
  .pos-alert__dismiss:hover { background: var(--color-field-mist); color: var(--color-text-ink); }

  .manual-discount-row { display: flex; gap: 8px; }
  .manual-discount-row select {
    border: 2px solid var(--color-stroke-sand); border-radius: 12px;
    padding: 9px 12px; font-weight: 800; font-size: 14px; font-family: inherit;
    width: 74px; outline: none; background: var(--color-surface-pure);
    color: var(--color-text-ink); transition: border-color 0.14s;
  }
  .manual-discount-row select:focus { border-color: var(--color-brand-persimmon); }
  .manual-discount-row input {
    flex: 1; border: 2px solid var(--color-stroke-sand); border-radius: 12px;
    padding: 9px 13px; font-weight: 700; font-size: 14px; font-family: inherit;
    outline: none; color: var(--color-text-ink); background: var(--color-surface-pure);
    transition: border-color 0.14s, box-shadow 0.14s;
  }
  .manual-discount-row input:focus { border-color: var(--color-brand-persimmon); box-shadow: 0 0 0 3px rgba(227,66,52,0.08); }

  .note-input {
    width: 100%; border: 2px solid var(--color-stroke-sand); border-radius: 12px;
    padding: 11px 14px; font-weight: 600; font-size: 13px; font-family: inherit;
    outline: none; box-sizing: border-box; color: var(--color-text-ink);
    background: var(--color-surface-pure); transition: border-color 0.14s, box-shadow 0.14s;
  }
  .note-input:focus { border-color: var(--color-brand-persimmon); box-shadow: 0 0 0 3px rgba(227,66,52,0.08); }

  .ck-totals { border-top: 1.5px solid var(--color-field-mist); padding-top: 14px; margin-bottom: 18px; }
  .ct-row { display: flex; justify-content: space-between; font-size: 13px; padding: 3.5px 0; color: var(--color-text-pebble); font-weight: 600; }
  .ct-discount { color: var(--color-success-fg); font-weight: 700; }
  .ct-total { font-weight: 900; font-size: 19px; color: var(--color-text-ink); padding-top: 10px; border-top: 1.5px solid var(--color-stroke-sand); margin-top: 8px; letter-spacing: -0.02em; display: flex; justify-content: space-between; }

  .send-btn {
    width: 100%; background: var(--color-brand-persimmon); color: white; border: none;
    padding: 16px; border-radius: 15px; font-weight: 900; font-size: 15px;
    cursor: pointer; font-family: inherit; letter-spacing: -0.01em;
    box-shadow: 0 8px 24px rgba(227,66,52,0.26), 0 2px 6px rgba(227,66,52,0.14);
    transition: transform 0.15s, box-shadow 0.15s;
  }
  .send-btn:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 12px 30px rgba(227,66,52,0.32), 0 3px 8px rgba(227,66,52,0.16); }
  .send-btn:active:not(:disabled) { transform: scale(0.99); }
  .send-btn:disabled { opacity: 0.4; cursor: not-allowed; box-shadow: none; }

  /* Sent + Payment Modal */
  .sent-modal {
    background: var(--color-surface-pure); padding: 28px 24px 22px;
    border-radius: 24px; width: min(440px, 100%); max-width: 100%;
    text-align: center; box-shadow: 0 30px 70px rgba(15, 23, 42, 0.22); position: relative;
  }
  .sent-close {
    position: absolute; top: 14px; right: 14px; width: 36px; height: 36px;
    border-radius: 10px; border: none; background: var(--color-field-mist);
    color: var(--color-text-pebble); cursor: pointer;
    display: inline-flex; align-items: center; justify-content: center; font-family: inherit;
    transition: background 0.14s, color 0.14s;
  }
  .sent-close:hover { background: var(--color-error-bg); color: var(--color-error-fg); }
  .sent-icon { display: flex; align-items: center; justify-content: center; margin-bottom: 10px; color: #16a34a; }
  .sent-modal h3 { font-size: 21px; font-weight: 900; margin: 2px 0 4px; letter-spacing: -0.02em; }
  .sent-total { color: var(--color-text-pebble); font-size: 15px; margin: 8px 0 14px; }

  .tenders-list { background: var(--color-field-mist); border-radius: 12px; padding: 10px 14px; margin-bottom: 10px; }
  .tender-row { display: flex; justify-content: space-between; font-size: 13px; font-weight: 700; padding: 3px 0; }
  .tender-method { text-transform: capitalize; color: var(--color-text-pebble); }
  .tender-amount { color: #16a34a; }

  .remaining-row {
    text-align: center; font-size: 15px; color: var(--color-text-ink);
    margin-bottom: 16px; padding: 12px 14px; border-radius: 13px; background: var(--color-field-mist);
  }
  .remaining-row strong { font-size: 22px; color: var(--color-brand-persimmon); letter-spacing: -0.02em; }

  .paid-badge { text-align: center; font-size: 15px; font-weight: 800; color: #16a34a; background: #dcfce7; border-radius: 12px; padding: 14px; margin-bottom: 14px; }
  .sent-icon--guest { color: var(--color-brand-persimmon); }
  .sent-guest-hint { font-size: 13px; font-weight: 600; color: var(--color-text-pebble); margin: 0 0 14px; line-height: 1.4; }
  .offline-pill { display: inline-block; font-size: 11px; font-weight: 800; padding: 2px 8px; border-radius: 999px; background: #fef4f2; color: var(--color-brand-persimmon); border: 1px solid var(--color-brand-persimmon); letter-spacing: 0.02em; vertical-align: middle; margin-left: 6px; }

  .scan-guest-modal { position: relative; text-align: left; }
  .scan-dismiss {
    position: absolute;
    top: 12px;
    right: 14px;
    border: none;
    background: var(--color-field-mist);
    cursor: pointer;
    color: var(--color-text-pebble);
    font-family: inherit;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 6px;
    border-radius: 10px;
    transition: background 0.14s, color 0.14s;
  }
  .scan-dismiss:hover { background: var(--color-field-deep); color: var(--color-text-ink); }
  .scan-hint { font-size: 13px; font-weight: 600; color: var(--color-text-pebble); margin: 0 0 14px; line-height: 1.45; }
  .scan-input {
    width: 100%; box-sizing: border-box; border: 2px solid var(--color-stroke-sand);
    border-radius: 13px; padding: 11px 13px; font-family: inherit; font-size: 13px;
    font-weight: 600; resize: vertical; margin-bottom: 12px; outline: none;
    transition: border-color 0.14s, box-shadow 0.14s; color: var(--color-text-ink);
    background: var(--color-surface-pure);
  }
  .scan-input:focus { border-color: var(--color-brand-persimmon); box-shadow: 0 0 0 3px rgba(227,66,52,0.08); }
  .scan-err { color: var(--color-error-fg); font-weight: 700; font-size: 13px; margin: 12px 0 0; background: var(--color-error-bg); padding: 8px 12px; border-radius: 10px; }

  .scan-label {
    display: block;
    font-size: 10.5px;
    font-weight: 900;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.07em;
    margin-bottom: 7px;
  }
  .scan-order-input {
    width: 100%;
    box-sizing: border-box;
    border: 2px solid var(--color-stroke-sand);
    border-radius: 13px;
    padding: 13px 15px;
    font-weight: 800;
    font-size: 16px;
    font-family: ui-monospace, monospace;
    margin-bottom: 10px;
    outline: none;
    transition: border-color 0.14s, box-shadow 0.14s;
    color: var(--color-text-ink);
    background: var(--color-surface-pure);
    letter-spacing: 0.02em;
  }
  .scan-order-input:focus {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 3px rgba(227,66,52,0.08);
  }
  .scan-divider {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 18px 0;
    color: var(--color-text-muted);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.07em;
  }
  .scan-divider::before,
  .scan-divider::after {
    content: '';
    flex: 1;
    height: 1px;
    background: var(--color-stroke-sand);
  }
  .scan-cam-btn {
    width: 100%;
    padding: 13px 14px;
    border-radius: 13px;
    border: 2px solid var(--color-stroke-medium);
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
    font-weight: 800;
    font-size: 14px;
    cursor: pointer;
    font-family: inherit;
    margin-bottom: 10px;
    transition: border-color 0.14s, background 0.14s, box-shadow 0.14s;
    box-shadow: var(--shadow-xs);
  }
  .scan-cam-btn:hover:not(:disabled) { border-color: var(--color-text-charcoal); box-shadow: var(--shadow-sm); background: var(--color-surface-raised); }
  .scan-cam-btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }
  .scan-reader {
    width: 100%;
    min-height: 260px;
    border-radius: 16px;
    overflow: hidden;
    background: var(--color-kds-bg);
    margin-bottom: 10px;
    box-shadow: var(--shadow-sm);
  }
  .scan-advanced {
    margin-top: 10px;
    font-size: 13px;
    color: var(--color-text-pebble);
  }
  .scan-advanced summary {
    cursor: pointer;
    font-weight: 800;
    padding: 6px 0;
    color: var(--color-text-pebble);
    transition: color 0.12s;
  }
  .scan-advanced summary:hover { color: var(--color-text-ink); }
  .scan-paste-btn {
    width: 100%;
    margin-top: 8px;
    padding: 11px;
    border-radius: 11px;
    border: 1.5px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    font-weight: 800;
    font-size: 13px;
    cursor: pointer;
    font-family: inherit;
    transition: background 0.14s, border-color 0.14s;
    color: var(--color-text-ink);
  }
  .scan-paste-btn:hover:not(:disabled) { background: var(--color-field-deep); border-color: var(--color-stroke-medium); }
  .scan-paste-btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .payment-section { text-align: left; }
  .pay-label {
    font-weight: 900;
    font-size: 11px;
    margin-bottom: 12px;
    text-align: center;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
  }
  .cash-row { margin-bottom: 12px; }
  .cash-row label { display: block; font-size: 10.5px; font-weight: 900; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.07em; margin-bottom: 6px; }
  .cash-row label .required { color: var(--color-error-fg); margin-left: 2px; }
  .cash-row input {
    width: 100%; border: 2px solid var(--color-stroke-sand); border-radius: 14px;
    padding: 14px 16px; font-weight: 800; font-size: 20px; font-family: inherit;
    outline: none; text-align: center; box-sizing: border-box; color: var(--color-text-ink);
    background: var(--color-surface-pure); transition: border-color 0.14s, box-shadow 0.14s;
    letter-spacing: -0.01em;
  }
  .cash-row input:focus { border-color: var(--color-brand-persimmon); box-shadow: 0 0 0 3px rgba(227,66,52,0.08); }
  .cash-row input[aria-invalid='true'] { border-color: var(--color-error-fg); }
  .cash-hint {
    font-size: 12px; font-weight: 700; margin: 4px 0 10px;
    color: var(--color-text-pebble); letter-spacing: -0.01em;
  }
  .cash-hint--error {
    color: var(--color-error-fg);
    background: var(--color-error-bg);
    padding: 8px 12px; border-radius: 10px;
  }
  .change-display {
    text-align: center; font-size: 15px; font-weight: 800;
    color: var(--color-success-fg); padding: 12px 16px;
    background: var(--color-success-bg); border-radius: 12px;
    margin-bottom: 14px; border: 1.5px solid var(--color-success-border);
    letter-spacing: -0.01em;
  }

  .pay-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 12px; }
  .pay-btn {
    padding: 15px;
    border: none;
    border-radius: 15px;
    font-weight: 900;
    font-size: 15px;
    cursor: pointer;
    font-family: inherit;
    letter-spacing: -0.01em;
    transition: transform 0.14s, box-shadow 0.14s, opacity 0.14s;
  }
  .pay-btn:hover:not(:disabled) { transform: translateY(-1px); }
  .pay-btn:active:not(:disabled) { transform: scale(0.98); }
  .pay-btn__inner {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
  }
  .pay-btn.cash { background: #16a34a; color: white; box-shadow: 0 6px 18px rgba(22,163,74,0.30); }
  .pay-btn.cash:hover:not(:disabled) { box-shadow: 0 10px 24px rgba(22,163,74,0.36); }
  .pay-btn.card { background: #635bff; color: white; box-shadow: 0 6px 18px rgba(99,91,255,0.28); }
  .pay-btn.card:hover:not(:disabled) { box-shadow: 0 10px 24px rgba(99,91,255,0.34); }
  .pay-btn.print-btn { background: var(--color-nav-slate); color: white; margin-bottom: 8px; box-shadow: 0 4px 14px rgba(30,41,59,0.22); }
  .pay-btn.print-btn:hover:not(:disabled) { box-shadow: 0 8px 20px rgba(30,41,59,0.28); }
  .pay-btn:disabled { opacity: 0.35; cursor: not-allowed; box-shadow: none; }

  .skip-btn {
    width: 100%; background: none; border: none; color: var(--color-text-pebble);
    font-weight: 700; font-size: 13px; cursor: pointer; text-decoration: underline;
    padding: 8px; font-family: inherit; transition: color 0.12s;
  }
  .skip-btn:hover { color: var(--color-text-ink); }

  /* ═══════════════ RESPONSIVE ═══════════════ */
  @media (max-width: 1100px) {
    .menu-panel { padding: 14px 14px; }
    .order-panel { width: 280px; }
    .product-grid { grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); }
    .tile-img { height: 86px; }
  }
  @media (max-width: 900px) { .order-panel { width: 260px; } }
  @media (max-width: 768px) {
    .pos-container { flex-direction: column; }
    .menu-panel { padding: 12px 10px 8px; }
    .top-bar { gap: 8px; margin-bottom: 10px; }
    .icon-btn,
    .scan-action-btn { width: 40px; height: 40px; border-radius: 10px; }
    .search-field { height: 40px; padding: 0 10px; }
    .search-field input { font-size: 13px; }
    .live-strip { padding: 8px 10px; margin-bottom: 10px; }
    .order-panel { width: 100%; border-left: none; border-top: 1px solid var(--color-stroke-sand); max-height: 48vh; border-radius: 16px 16px 0 0; }
    .product-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
    .cat-card,
    .skel-cat-card { width: 162px; height: 80px; }
    .cat-card__name { font-size: 11px; }
    .cat-card__desc { font-size: 10px; }
    .cat-card__count { font-size: 8px; padding: 2px 6px; }
    .tile-img { height: 84px; }
    .tile-body {
      padding: 9px 8px 10px;
      gap: 5px;
    }
    .tile-name {
      font-size: 12px;
      line-height: 1.25;
    }
    .tile-price { font-size: 13px; }
    .tile-badge { font-size: 8px; }

    .modal-bg {
      align-items: flex-end;
      padding: 10px;
    }
    .table-modal {
      width: 100%;
      border-radius: 16px;
      padding: 14px;
      max-height: 84vh;
    }
    .tm-header {
      margin-bottom: 12px;
    }
    .tm-header h3 {
      font-size: 17px;
    }
    .table-map {
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 8px;
    }
    .table-cell {
      min-height: 86px;
      border-radius: 12px;
      padding: 10px 8px;
    }
    .tc-name { font-size: 14px; }
    .tc-cap { font-size: 10px; }
    .tc-status { font-size: 9px; }
    .table-modal .link-btn {
      margin-top: 12px;
      font-size: 13px;
      min-height: 40px;
    }
    .checkout-modal {
      width: 100%;
      border-radius: 16px;
      max-height: 88vh;
    }
    .ck-header {
      padding: 14px 14px 0;
    }
    .ck-header-copy h3 {
      font-size: 18px;
    }
    .ck-header-copy p {
      font-size: 11px;
    }
    .ck-body {
      padding: 12px 14px 14px;
    }
    .ck-summary {
      max-height: 130px;
    }
    .discount-tabs button {
      min-height: 40px;
    }
    .send-btn {
      min-height: 46px;
    }

    .sent-modal {
      width: 100%;
      padding: 22px 14px 14px;
      border-radius: 16px;
      text-align: left;
    }
    .sent-modal h3,
    .sent-total,
    .remaining-row,
    .pay-label,
    .paid-badge {
      text-align: left;
    }
    .pay-btns {
      grid-template-columns: 1fr;
      gap: 8px;
    }
    .pay-btn,
    .skip-btn {
      min-height: 44px;
    }
  }
  @media (max-width: 520px) {
    .checkout-modal {
      border-radius: 14px;
    }
    .ck-summary {
      max-height: 116px;
    }
    .sent-modal {
      border-radius: 14px;
      padding: 20px 12px 12px;
    }
    .sent-modal h3 {
      font-size: 18px;
    }
    .sent-total {
      font-size: 14px;
    }
    .remaining-row {
      font-size: 14px;
      padding: 9px 10px;
    }
    .product-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .cat-card-strip { padding-bottom: 8px; }
    .cat-card,
    .skel-cat-card { width: 148px; height: 74px; }
    .order-panel { max-height: 52vh; }
    .op-header { padding: 14px 14px 0; }
    .table-pick { margin: 0 14px 8px; width: calc(100% - 28px); padding: 10px 12px; }
    .cart-scroll { padding: 8px 14px; }
    .op-footer { padding: 14px; }
    .checkout-btn { padding: 14px; font-size: 15px; }
    .tile-img { height: 78px; }
    .tile-body {
      min-height: 66px;
      padding: 8px 8px 9px;
    }
    .tile-name {
      font-size: 11px;
      line-height: 1.22;
    }
    .tile-price {
      font-size: 12px;
    }

    .table-modal {
      padding: 12px;
      border-radius: 14px;
      max-height: 86vh;
    }
    .table-map {
      grid-template-columns: 1fr;
      gap: 8px;
    }
    .table-cell {
      min-height: 78px;
      align-items: flex-start;
      text-align: left;
      padding: 10px 12px;
    }
    .tc-name { font-size: 15px; }
    .tc-cap { font-size: 11px; }
    .tc-status { font-size: 10px; }
  }

  @media print {
    .pos-container { display: none !important; }
    .modal-bg      { display: none !important; }
  }
</style>
