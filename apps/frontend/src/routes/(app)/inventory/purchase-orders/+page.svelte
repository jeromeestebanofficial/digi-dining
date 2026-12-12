<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { purchaseOrderService } from '$lib/services/purchaseOrder.service';
  import { supplierService } from '$lib/services/supplier.service';
  import { catalogService } from '$lib/services/catalog.service';
  import { menuService, type MenuItem } from '$lib/services/menu.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { poMovWarning } from '$lib/stores/po-mov.store';
  import type {
    PurchaseOrder,
    PurchaseOrderLine,
    POStatus,
    Supplier,
    SuggestedOrderItem,
    CatalogItem,
    WeekdayKey,
    SmartSuggestPayload,
    SmartSuggestGroup,
    SmartSuggestLine,
    MenuOrderPreviewPayload,
    MenuOrderMergedLine,
  } from '$lib/types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';

  const DAY_LABEL: Record<WeekdayKey, string> = {
    sun: 'Sun', mon: 'Mon', tue: 'Tue', wed: 'Wed', thu: 'Thu', fri: 'Fri', sat: 'Sat',
  };

  function weekdayKeyFromISODate(iso: string): WeekdayKey {
    const d = new Date(`${iso}T12:00:00`);
    const keys: WeekdayKey[] = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
    return keys[d.getDay()];
  }

  let orders: PurchaseOrder[] = [];
  let isLoading = true;
  let activeStatus: POStatus | '' = '';
  let currentPage = 1;
  let lastPage = 1;
  let total = 0;

  let branchId: string | undefined;

  /** `par` = reorder-point table; `smart` = forecast + BOM engine; `menu` = portions × recipe BOM. */
  let suggestTab: 'par' | 'smart' | 'menu' = 'par';
  let smartPayload: SmartSuggestPayload | null = null;
  let loadingSmart = false;
  let smartError = '';
  /** Par suggestions: preferred supplier per catalog id (defaults from catalog). */
  let parSupplierByCatalog: Record<string, string> = {};
  /** Smart Suggest: override supplier per catalog id (UI regroups rows by vendor). */
  let smartSupplierByCatalog: Record<string, string> = {};
  /** Rows removed from the suggestion list (not included in draft create). */
  let excludedParInventoryId: Record<string, true> = {};
  let excludedSmartCatalogId: Record<string, true> = {};
  let selectedParRow: Record<string, boolean> = {};
  let selectedSmartCatalog: Record<string, boolean> = {};
  let suggestionSort: 'default' | 'qty_desc' | 'name' = 'qty_desc';
  let bulkSuggestionSupplier = '';
  let showDraftConfirmModal = false;

  let menuItemsForBranch: MenuItem[] = [];
  let loadingMenuItems = false;
  /** Suggestions → Menu order tab */
  let suggestMenuRows: { rowId: string; menu_item_id: string; menu_item_variant_id: string; quantity: number }[] = [];
  let suggestMenuPreview: MenuOrderPreviewPayload | null = null;
  let loadingSuggestMenuPreview = false;
  /** New PO modal → order from menu */
  let createMenuRows: { rowId: string; menu_item_id: string; menu_item_variant_id: string; quantity: number }[] = [];
  let createMenuPreview: MenuOrderPreviewPayload | null = null;
  let loadingCreateMenuPreview = false;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  const unsub = activeBranch.subscribe((b) => {
    branchId = b?.id;
    smartPayload = null;
    parSupplierByCatalog = {};
    smartSupplierByCatalog = {};
    excludedParInventoryId = {};
    excludedSmartCatalogId = {};
    selectedParRow = {};
    selectedSmartCatalog = {};
    bulkSuggestionSupplier = '';
    menuItemsForBranch = [];
    suggestMenuRows = [];
    suggestMenuPreview = null;
    createMenuRows = [];
    createMenuPreview = null;
  });

  let suppliers: Supplier[] = [];
  let catalogItems: CatalogItem[] = [];

  let showCreateModal = false;
  let showSuggestedPanel = false;

  let saving = false;
  let formError = '';

  let createForm = { supplier_id: '', supplier_invoice_ref: '', order_date: '', expected_date: '', notes: '', tax_exempt: false };
  let createLines: {
    catalog_item_id: string;
    quantity: number;
    unit: string;
    unit_cost: number;
    is_taxable: boolean;
    name?: string;
    /** PO header supplier is the default when adding lines; each line can override. */
    supplier_id?: string;
  }[] = [];
  let lineSearch = '';
  let lineResults: CatalogItem[] = [];

  let suggestedItems: SuggestedOrderItem[] = [];
  let loadingSuggested = false;

  const STATUS_OPTIONS: { value: POStatus | ''; label: string }[] = [
    { value: '', label: 'All' },
    { value: 'draft', label: 'Draft' },
    { value: 'sent', label: 'Sent' },
    { value: 'partial', label: 'Partial' },
    { value: 'received', label: 'Received' },
    { value: 'cancelled', label: 'Cancelled' },
  ];

  function statusBadge(s: POStatus): { label: string; cls: string } {
    const map: Record<string, { label: string; cls: string }> = {
      draft: { label: 'Draft', cls: 'badge--neutral' },
      submitted: { label: 'Sent', cls: 'badge--info' },
      sent: { label: 'Sent', cls: 'badge--info' },
      partial: { label: 'Partial', cls: 'badge--warning' },
      received: { label: 'Received', cls: 'badge--success' },
      cancelled: { label: 'Cancelled', cls: 'badge--error' },
    };
    return map[s] ?? { label: s, cls: 'badge--neutral' };
  }

  function poLabel(po: PurchaseOrder): string {
    return po.po_number?.trim() || po.id.slice(0, 8).toUpperCase();
  }

  onMount(() => {
    loadAll();
    void loadSuppliers();
    return unsub;
  });

  async function loadAll() {
    isLoading = true;
    try {
      const res = await purchaseOrderService.getAll(branchId, activeStatus || undefined, currentPage);
      orders = res.data ?? [];
      currentPage = res.current_page;
      lastPage = res.last_page;
      total = res.total;
    } catch (e: any) {
      console.error('PO load error:', e);
    } finally {
      isLoading = false;
    }
  }

  function setStatus(s: POStatus | '') { activeStatus = s; currentPage = 1; loadAll(); }
  function goPage(p: number) { if (p < 1 || p > lastPage) return; currentPage = p; loadAll(); }

  async function loadSuppliers() {
    try {
      const res = await supplierService.getAll(undefined, 1, 200);
      suppliers = res.data ?? [];
    } catch {
      /* ignore */
    }
  }

  async function loadCatalogItems() {
    if (catalogItems.length) return;
    try {
      const res = await catalogService.getAll(undefined, undefined, 1, 500);
      catalogItems = res.data ?? [];
    } catch { /* ignore */ }
  }

  function newMenuRowId(): string {
    return typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : `r-${Date.now()}-${Math.random()}`;
  }

  async function loadMenuItemsWithRecipes() {
    if (!branchId) return;
    loadingMenuItems = true;
    try {
      const res = await menuService.getItems({ branchId, include: 'recipes' });
      const raw = res.data ?? [];
      menuItemsForBranch = [...raw].sort((a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }));
    } catch {
      menuItemsForBranch = [];
    } finally {
      loadingMenuItems = false;
    }
  }

  function addSuggestMenuRow() {
    suggestMenuRows = [...suggestMenuRows, { rowId: newMenuRowId(), menu_item_id: '', menu_item_variant_id: '', quantity: 1 }];
  }

  function removeSuggestMenuRow(rowId: string) {
    suggestMenuRows = suggestMenuRows.filter((r) => r.rowId !== rowId);
  }

  function addCreateMenuRow() {
    createMenuRows = [...createMenuRows, { rowId: newMenuRowId(), menu_item_id: '', menu_item_variant_id: '', quantity: 1 }];
  }

  function removeCreateMenuRow(rowId: string) {
    createMenuRows = createMenuRows.filter((r) => r.rowId !== rowId);
  }

  function toMenuOrderPayload(
    rows: { menu_item_id: string; menu_item_variant_id: string; quantity: number }[],
  ): { menu_item_id: string; quantity: number; menu_item_variant_id?: string | null }[] {
    return rows
      .filter((r) => r.menu_item_id && Number(r.quantity) > 0)
      .map((r) => ({
        menu_item_id: r.menu_item_id,
        quantity: Number(r.quantity),
        menu_item_variant_id: r.menu_item_variant_id?.trim() ? r.menu_item_variant_id : undefined,
      }));
  }

  async function refreshSuggestMenuPreview() {
    if (!branchId) {
      suggestMenuPreview = null;
      return;
    }
    const payload = toMenuOrderPayload(suggestMenuRows);
    if (payload.length === 0) {
      suggestMenuPreview = null;
      return;
    }
    loadingSuggestMenuPreview = true;
    try {
      const res = await purchaseOrderService.previewFromMenu(branchId, payload);
      suggestMenuPreview = res.data ?? null;
    } catch {
      suggestMenuPreview = null;
    } finally {
      loadingSuggestMenuPreview = false;
    }
  }

  async function refreshCreateMenuPreview() {
    if (!branchId) {
      createMenuPreview = null;
      return;
    }
    const payload = toMenuOrderPayload(createMenuRows);
    if (payload.length === 0) {
      createMenuPreview = null;
      return;
    }
    loadingCreateMenuPreview = true;
    try {
      const res = await purchaseOrderService.previewFromMenu(branchId, payload);
      createMenuPreview = res.data ?? null;
    } catch {
      createMenuPreview = null;
    } finally {
      loadingCreateMenuPreview = false;
    }
  }

  function mergeMergedLineIntoCreateLines(ml: MenuOrderMergedLine) {
    const sid = (ml.catalog_item.supplier_id ?? ml.supplier_id ?? '').trim();
    const idx = createLines.findIndex(
      (l) => l.catalog_item_id === ml.catalog_item_id && (l.supplier_id ?? '').trim() === sid,
    );
    if (idx >= 0) {
      createLines[idx].quantity = Number(createLines[idx].quantity) + Number(ml.quantity);
      createLines = [...createLines];
    } else {
      createLines = [
        ...createLines,
        {
          catalog_item_id: ml.catalog_item_id,
          quantity: ml.quantity,
          unit: ml.unit,
          unit_cost: ml.unit_cost,
          is_taxable: ml.is_taxable,
          name: ml.catalog_item.name,
          supplier_id: sid || createForm.supplier_id || '',
        },
      ];
    }
  }

  function applyCreateMenuPreviewToLines() {
    if (!createMenuPreview?.merged_lines?.length) return;
    for (const ml of createMenuPreview.merged_lines) {
      mergeMergedLineIntoCreateLines(ml);
    }
  }

  function consolidateCreateLines() {
    const m = new Map<string, (typeof createLines)[0]>();
    for (const l of createLines) {
      const sup = (l.supplier_id ?? '').trim();
      const k = `${l.catalog_item_id}::${sup}`;
      if (!m.has(k)) {
        m.set(k, { ...l, quantity: Number(l.quantity) });
      } else {
        const prev = m.get(k)!;
        prev.quantity = Number(prev.quantity) + Number(l.quantity);
      }
    }
    createLines = [...m.values()];
  }

  function openCreate() {
    createForm = {
      supplier_id: '',
      supplier_invoice_ref: '',
      order_date: new Date().toISOString().split('T')[0],
      expected_date: '',
      notes: '',
      tax_exempt: false,
    };
    createLines = [];
    createMenuRows = [];
    createMenuPreview = null;
    formError = '';
    showCreateModal = true;
    loadSuppliers();
    loadCatalogItems();
    void loadMenuItemsWithRecipes();
  }

  function searchCreateLines() {
    if (lineSearch.length === 0) { lineResults = []; return; }
    lineResults = catalogItems.filter((ci) =>
      ci.name.toLowerCase().includes(lineSearch.toLowerCase()) ||
      (ci.sku?.toLowerCase().includes(lineSearch.toLowerCase()) ?? false)
    ).slice(0, 6);
  }

  function addCreateLine(ci: CatalogItem) {
    if (createLines.find((l) => l.catalog_item_id === ci.id)) return;
    createLines = [...createLines, {
      catalog_item_id: ci.id, quantity: 1,
      unit: ci.purchase_unit ?? 'pcs',
      unit_cost: ci.cost_per_purchase_unit ?? 0,
      is_taxable: true,
      name: ci.name,
      supplier_id: ci.supplier_id ?? createForm.supplier_id ?? '',
    }];
    lineSearch = '';
    lineResults = [];
  }

  function removeCreateLine(idx: number) { createLines = createLines.filter((_, i) => i !== idx); }

  async function handleCreate() {
    if (!branchId) {
      formError = 'No active branch selected.';
      return;
    }
    if (createLines.length === 0) {
      formError = 'Add at least one catalog line.';
      return;
    }
    saving = true;
    formError = '';
    try {
      consolidateCreateLines();
      const buckets = new Map<string, typeof createLines>();
      for (const line of createLines) {
        const k = line.supplier_id ?? '';
        if (!buckets.has(k)) buckets.set(k, []);
        buckets.get(k)!.push(line);
      }
      let n = 0;
      for (const [, lines] of buckets) {
        await purchaseOrderService.create({
          branch_id: branchId,
          supplier_id: lines[0].supplier_id || undefined,
          supplier_invoice_ref: createForm.supplier_invoice_ref || undefined,
          order_date: createForm.order_date || undefined,
          expected_date: createForm.expected_date || undefined,
          notes: createForm.notes || undefined,
          tax_exempt: createForm.tax_exempt,
          lines: lines.map((l) => ({
            catalog_item_id: l.catalog_item_id,
            quantity: l.quantity,
            unit: l.unit,
            unit_cost: l.unit_cost,
            is_taxable: l.is_taxable,
          })),
        });
        n += 1;
      }
      showCreateModal = false;
      currentPage = 1;
      await loadAll();
      if (n > 1) {
        alert(`Created ${n} draft purchase orders (one per supplier). Review and Send each when ready.`);
      }
    } catch (e: any) {
      formError = e?.body?.message ?? e.message ?? 'Failed to create PO.';
    } finally {
      saving = false;
    }
  }

  async function updateStatus(po: PurchaseOrder, newStatus: POStatus) {
    try {
      await purchaseOrderService.updateStatus(po.id, newStatus);
      await loadAll();
    } catch (e: any) {
      alert(e?.body?.message ?? e.message ?? 'Status update failed.');
    }
  }

  function canSendPoEmail(po: PurchaseOrder): boolean {
    return !!(po.supplier_id && (po.supplier?.email ?? '').trim());
  }

  function supplierMissingEmail(po: PurchaseOrder): boolean {
    return !!(po.supplier_id && !(po.supplier?.email ?? '').trim());
  }

  let showSupplierModal = false;
  let supplierModalPo: PurchaseOrder | null = null;
  let supplierModalPick = '';
  let supplierModalSaving = false;
  let supplierModalError = '';

  function openSupplierModal(po: PurchaseOrder) {
    supplierModalPo = po;
    supplierModalPick = po.supplier_id ?? '';
    supplierModalError = '';
    showSupplierModal = true;
    void loadSuppliers();
  }

  function closeSupplierModal() {
    showSupplierModal = false;
    supplierModalPo = null;
    supplierModalPick = '';
    supplierModalError = '';
  }

  async function saveSupplierOnPo() {
    if (!supplierModalPo) return;
    supplierModalSaving = true;
    supplierModalError = '';
    try {
      await purchaseOrderService.updateDraft(supplierModalPo.id, {
        supplier_id: supplierModalPick.trim() ? supplierModalPick : null,
      });
      closeSupplierModal();
      await loadAll();
    } catch (e: any) {
      const msg = e?.body?.message;
      const errs = e?.body?.errors;
      supplierModalError =
        typeof msg === 'string'
          ? msg
          : errs && typeof errs === 'object'
            ? Object.values(errs).flat().join(' ')
            : e?.message ?? 'Could not update supplier.';
    } finally {
      supplierModalSaving = false;
    }
  }

  let emailReceiptModal: {
    message: string;
    po: PurchaseOrder;
    receipt: { sent_to: string; sent_at: string; subject: string };
  } | null = null;

  function closeEmailReceiptModal() {
    emailReceiptModal = null;
  }

  async function sendEmailToSupplier(po: PurchaseOrder) {
    try {
      const res = await purchaseOrderService.notifySupplier(po.id);
      const r = res.receipt;
      emailReceiptModal = {
        message: res.message,
        po: res.data,
        receipt: r ?? {
          sent_to: (po.supplier?.email ?? '').trim(),
          sent_at: new Date().toISOString(),
          subject: '',
        },
      };
      await loadAll();
    } catch (e: any) {
      alert(e?.body?.message ?? e.message ?? 'Could not send email.');
    }
  }

  function startReceiving(po: PurchaseOrder) {
    void goto(`/inventory/purchase-orders/${po.id}/receive`);
  }

  let showOrderedModal = false;
  let orderedModalPo: PurchaseOrder | null = null;
  let orderedModalLines: PurchaseOrderLine[] = [];
  let orderedModalLoading = false;
  let orderedModalError = '';

  function closeOrderedModal() {
    showOrderedModal = false;
    orderedModalPo = null;
    orderedModalLines = [];
    orderedModalError = '';
  }

  async function openOrderedHistory(po: PurchaseOrder) {
    orderedModalError = '';
    orderedModalPo = po;
    orderedModalLines = po.lines ?? [];
    showOrderedModal = true;
    if (orderedModalLines.length > 0) return;
    orderedModalLoading = true;
    try {
      const res = await purchaseOrderService.getById(po.id);
      orderedModalPo = res.data;
      orderedModalLines = res.data?.lines ?? [];
    } catch (e: unknown) {
      orderedModalError = e instanceof Error ? e.message : 'Could not load ordered items.';
    } finally {
      orderedModalLoading = false;
    }
  }

  async function openParSuggest() {
    if (!branchId) {
      alert('Select a branch first (use the branch switcher), then try again.');
      return;
    }
    void loadSuppliers();
    suggestTab = 'par';
    showSuggestedPanel = true;
    excludedParInventoryId = {};
    selectedParRow = {};
    loadingSuggested = true;
    try {
      const res = await purchaseOrderService.getSuggested(branchId);
      suggestedItems = res.data ?? [];
      seedParSupplierDefaults();
    } catch {
      suggestedItems = [];
    } finally {
      loadingSuggested = false;
    }
  }

  async function openSmartSuggest() {
    if (!branchId) {
      alert('Select a branch first (use the branch switcher), then try again.');
      return;
    }
    void loadSuppliers();
    suggestTab = 'smart';
    showSuggestedPanel = true;
    smartError = '';
    excludedSmartCatalogId = {};
    selectedSmartCatalog = {};
    loadingSmart = true;
    try {
      const res = await purchaseOrderService.getSmartSuggest(branchId);
      smartPayload = res.data ?? null;
      smartSupplierByCatalog = {};
      seedSmartSupplierDefaults();
    } catch (e: any) {
      smartPayload = null;
      smartError = e?.body?.message ?? e?.message ?? 'Could not load Smart Suggest.';
    } finally {
      loadingSmart = false;
    }
  }

  async function openMenuSuggest() {
    if (!branchId) {
      alert('Select a branch first (use the branch switcher), then try again.');
      return;
    }
    void loadSuppliers();
    suggestTab = 'menu';
    showSuggestedPanel = true;
    suggestMenuPreview = null;
    if (suggestMenuRows.length === 0) {
      suggestMenuRows = [{ rowId: newMenuRowId(), menu_item_id: '', menu_item_variant_id: '', quantity: 1 }];
    }
    await loadMenuItemsWithRecipes();
  }

  async function switchSuggestTab(tab: 'par' | 'smart' | 'menu') {
    suggestTab = tab;
    if (!branchId) return;
    if (tab === 'menu') {
      suggestMenuPreview = null;
      if (menuItemsForBranch.length === 0 && !loadingMenuItems) {
        await loadMenuItemsWithRecipes();
      }
      if (suggestMenuRows.length === 0) {
        suggestMenuRows = [{ rowId: newMenuRowId(), menu_item_id: '', menu_item_variant_id: '', quantity: 1 }];
      }
      return;
    }
    if (tab === 'smart' && !smartPayload && !loadingSmart) {
      loadingSmart = true;
      smartError = '';
      try {
        const res = await purchaseOrderService.getSmartSuggest(branchId);
        smartPayload = res.data ?? null;
        smartSupplierByCatalog = {};
        seedSmartSupplierDefaults();
      } catch (e: any) {
        smartPayload = null;
        smartError = e?.body?.message ?? e?.message ?? 'Could not load Smart Suggest.';
      } finally {
        loadingSmart = false;
      }
    }
    if (tab === 'par' && suggestedItems.length === 0 && !loadingSuggested) {
      loadingSuggested = true;
      try {
        const res = await purchaseOrderService.getSuggested(branchId);
        suggestedItems = res.data ?? [];
        seedParSupplierDefaults();
      } catch {
        suggestedItems = [];
      } finally {
        loadingSuggested = false;
      }
    }
  }

  /** Catalog may appear on the row or only under inventory_item (API shape). */
  function suggestedCatalog(si: SuggestedOrderItem): CatalogItem | undefined {
    return si.catalog_item ?? si.inventory_item?.catalog_item;
  }

  /** Par-reorder row title: linked catalog, then API display_name, then menu (aligned with InventoryItem::display_name). */
  function suggestedRowLabel(si: SuggestedOrderItem): string {
    const fromCat = suggestedCatalog(si)?.name?.trim();
    if (fromCat) return fromCat;
    const dn = si.inventory_item?.display_name?.trim();
    if (dn) return dn;
    const menu = si.inventory_item?.menu_item?.name?.trim();
    if (menu) return menu;
    return 'Unknown item';
  }

  function rowHasCatalog(si: SuggestedOrderItem): boolean {
    if (suggestedCatalog(si)) return true;
    if (si.has_catalog === false) return false;
    return !!(si.inventory_item?.catalog_item_id && String(si.inventory_item.catalog_item_id).length > 0);
  }

  function unitCostForRow(si: SuggestedOrderItem): number {
    const u = si.unit_cost;
    if (u != null && !Number.isNaN(Number(u))) return Number(u);
    const cat = suggestedCatalog(si);
    const raw = cat?.cost_per_purchase_unit;
    return raw != null && !Number.isNaN(Number(raw)) ? Number(raw) : 0;
  }

  function lineEstimate(si: SuggestedOrderItem): number {
    const est = si.estimated_line_total;
    if (est != null && !Number.isNaN(Number(est))) return Number(est);
    return Number(si.suggested_qty) * unitCostForRow(si);
  }

  $: visibleParItems = suggestedItems.filter((si) => !excludedParInventoryId[si.inventory_item.id]);

  function sortParItemsForDisplay(list: SuggestedOrderItem[]): SuggestedOrderItem[] {
    const arr = [...list];
    if (suggestionSort === 'qty_desc') {
      arr.sort((a, b) => Number(b.suggested_qty) - Number(a.suggested_qty));
    } else if (suggestionSort === 'name') {
      arr.sort((a, b) => suggestedRowLabel(a).localeCompare(suggestedRowLabel(b)));
    }
    return arr;
  }

  $: sortedVisibleParItems = sortParItemsForDisplay(visibleParItems);

  function sortSmartLines(lines: SmartSuggestLine[]): SmartSuggestLine[] {
    const arr = [...lines];
    if (suggestionSort === 'qty_desc') {
      arr.sort((a, b) => Number(b.suggested_qty) - Number(a.suggested_qty));
    } else if (suggestionSort === 'name') {
      arr.sort((a, b) => (a.catalog_item.name ?? '').localeCompare(b.catalog_item.name ?? ''));
    }
    return arr;
  }

  $: canCreateFromSuggested = visibleParItems.some(
    (si) => rowHasCatalog(si) && Number(si.suggested_qty) > 0.0001,
  );
  $: suggestedEstTotal = visibleParItems.reduce((sum, si) => sum + lineEstimate(si), 0);

  $: poLineSubtotal = createLines.reduce((s, l) => s + Number(l.quantity) * Number(l.unit_cost), 0);
  $: poTaxEstimated = (() => {
    if (createForm.tax_exempt) return 0;
    let tax = 0;
    for (const l of createLines) {
      if (!l.is_taxable) continue;
      const sid = l.supplier_id || createForm.supplier_id;
      const sup = suppliers.find((x) => x.id === sid);
      const rate = Number(sup?.default_tax_rate ?? 0);
      if (!rate) continue;
      tax += Number(l.quantity) * Number(l.unit_cost) * (rate / 100);
    }
    return Math.round(tax * 100) / 100;
  })();
  $: poGrandTotal = poLineSubtotal + poTaxEstimated;
  $: {
    const supIds = createLines.map((l) => (l.supplier_id || createForm.supplier_id || '').trim()).filter(Boolean);
    const distinct = new Set(supIds);
    const mixed = supIds.length > 0 && distinct.size > 1;
    const supId = supIds[0] || createForm.supplier_id;
    const supForMov = suppliers.find((x) => x.id === supId);
    const min = Number(supForMov?.min_order_value ?? 0);
    const t = poGrandTotal;
    if (!mixed && supId && min > 0 && t < min) {
      poMovWarning.set({ active: true, shortfall: min - t, min, total: t });
    } else {
      poMovWarning.set({ active: false, shortfall: 0, min: 0, total: t });
    }
  }

  $: deliveryDayNotice = ((): string => {
    if (!createForm.expected_date) return '';
    const sup = suppliers.find(
      (x) => x.id === (createLines[0]?.supplier_id || createForm.supplier_id),
    );
    if (!sup?.delivery_days?.length) return '';
    const k = weekdayKeyFromISODate(createForm.expected_date);
    if (sup.delivery_days.includes(k)) return '';
    const nice = sup.delivery_days.map((d) => DAY_LABEL[d] ?? d).join(', ');
    return `Note: This supplier typically delivers on ${nice}.`;
  })();

  /** Regroup Smart Suggest lines when per-catalog supplier overrides change. */
  function regroupSmartForUi(
    payload: SmartSuggestPayload | null,
    overrides: Record<string, string>,
    supplierList: Supplier[],
    excluded: Record<string, true>,
  ): SmartSuggestGroup[] {
    if (!payload?.groups?.length) return [];
    const m = new Map<string, SmartSuggestLine[]>();
    for (const g of payload.groups) {
      for (const line of g.lines) {
        const cid = line.catalog_item.id;
        if (excluded[cid]) continue;
        const raw =
          overrides[cid] !== undefined ? overrides[cid] : (line.catalog_item.supplier_id ?? '');
        const key = raw === '' ? '__none__' : raw;
        if (!m.has(key)) m.set(key, []);
        m.get(key)!.push(line);
      }
    }
    return Array.from(m.entries()).map(([key, lines]) => {
      const supplier_id = key === '__none__' ? null : key;
      const embedded = lines[0]?.catalog_item?.supplier;
      const sup: Supplier | null =
        supplier_id && supplierList.length
          ? supplierList.find((s) => s.id === supplier_id) ??
            (embedded
              ? ({
                  id: embedded.id,
                  name: embedded.name,
                  supplier_code: embedded.supplier_code ?? null,
                } as Supplier)
              : null)
          : null;
      return { supplier_id, supplier: sup, lines: sortSmartLines(lines) };
    });
  }

  $: smartDisplayGroups = regroupSmartForUi(
    smartPayload,
    smartSupplierByCatalog,
    suppliers,
    excludedSmartCatalogId,
  );

  $: canCreateFromSmartSuggest = smartDisplayGroups.some((g) => g.lines.length > 0);

  function buildParBuckets(items: SuggestedOrderItem[]) {
    type Acc = { quantity: number; unit: string; unit_cost: number; is_taxable: boolean };
    const byVendor = new Map<string, Map<string, Acc>>();
    for (const si of items) {
      if (!rowHasCatalog(si)) continue;
      const qty = Number(si.suggested_qty);
      if (qty <= 0.0001) continue;
      const cat = suggestedCatalog(si)!;
      const cid = cat.id;
      const supKey = (parSupplierByCatalog[cid] ?? cat.supplier_id ?? '').trim();
      const bucketKey = supKey || '__none__';
      if (!byVendor.has(bucketKey)) byVendor.set(bucketKey, new Map());
      const inner = byVendor.get(bucketKey)!;
      const unit = (cat.purchase_unit ?? si.unit) as string;
      const uc = Number(cat.cost_per_purchase_unit ?? 0);
      if (inner.has(cid)) {
        inner.get(cid)!.quantity += qty;
      } else {
        inner.set(cid, { quantity: qty, unit, unit_cost: uc, is_taxable: true });
      }
    }
    return byVendor;
  }

  function countDraftPoFromPar(items: SuggestedOrderItem[]): number {
    let n = 0;
    for (const [, catMap] of buildParBuckets(items)) {
      if (catMap.size > 0) n += 1;
    }
    return n;
  }

  function countDraftPoFromSmart(groups: SmartSuggestGroup[]): number {
    return groups.filter((g) => g.lines.length > 0).length;
  }

  function countDraftPoFromMenuPreview(payload: MenuOrderPreviewPayload | null): number {
    if (!payload?.merged_lines?.length) return 0;
    const keys = new Set<string>();
    for (const l of payload.merged_lines) {
      keys.add((l.supplier_id ?? l.catalog_item?.supplier_id ?? '').trim() || '__none__');
    }
    return keys.size;
  }

  $: canSubmitMenuSuggestRows = suggestMenuRows.some(
    (r) => r.menu_item_id && Number(r.quantity) > 0.0001,
  );

  async function openDraftConfirmModal() {
    if (!branchId) return;
    if (suggestTab === 'par') {
      if (!canCreateFromSuggested) return;
    } else if (suggestTab === 'smart') {
      if (!canCreateFromSmartSuggest) return;
    } else {
      if (!canSubmitMenuSuggestRows) return;
      await refreshSuggestMenuPreview();
      if (!suggestMenuPreview?.merged_lines?.length) {
        alert(
          'No ingredients to order — add menu items with quantities and ensure each has a recipe (BOM) on the menu item.',
        );
        return;
      }
    }
    showDraftConfirmModal = true;
  }

  function previewDraftPoCount(): number {
    if (suggestTab === 'par') return countDraftPoFromPar(visibleParItems);
    if (suggestTab === 'smart') return countDraftPoFromSmart(smartDisplayGroups);
    return countDraftPoFromMenuPreview(suggestMenuPreview);
  }

  async function executeConfirmedDraftCreate() {
    showDraftConfirmModal = false;
    if (!branchId) return;
    saving = true;
    try {
      if (suggestTab === 'par') {
        await runParDraftCreate(visibleParItems);
      } else if (suggestTab === 'smart') {
        await runSmartDraftCreate(smartDisplayGroups);
      } else {
        await runMenuDraftCreate();
      }
    } catch (e: any) {
      const msg =
        e?.body?.errors?.items?.[0] ??
        e?.body?.errors?.menu_rows?.[0] ??
        e?.body?.message ??
        e?.message ??
        'Could not create draft purchase order(s).';
      alert(typeof msg === 'string' ? msg : 'Could not create draft purchase order(s).');
    } finally {
      saving = false;
    }
  }

  async function runParDraftCreate(items: SuggestedOrderItem[]) {
    const byVendor = buildParBuckets(items);
    let created = 0;
    for (const [bucketKey, catMap] of byVendor) {
      const lines = Array.from(catMap.entries()).map(([catalog_item_id, v]) => ({
        catalog_item_id,
        quantity: Math.round(v.quantity * 1000) / 1000,
        unit: v.unit,
        unit_cost: v.unit_cost,
        is_taxable: v.is_taxable,
      }));
      if (lines.length === 0) continue;
      await purchaseOrderService.create({
        branch_id: branchId!,
        supplier_id: bucketKey === '__none__' ? undefined : bucketKey,
        notes: 'Par-level suggestions (draft)',
        lines,
      });
      created += 1;
    }
    if (created === 0) {
      alert('Nothing to create — link catalog items and set quantities.');
      return;
    }
    showSuggestedPanel = false;
    excludedParInventoryId = {};
    selectedParRow = {};
    currentPage = 1;
    await loadAll();
    alert(
      created > 1
        ? `Created ${created} draft purchase orders (grouped by supplier). Use Send Email on each when ready.`
        : 'Draft purchase order created. Use Send Email when ready.',
    );
  }

  async function runSmartDraftCreate(groups: SmartSuggestGroup[]) {
    let created = 0;
    for (const g of groups) {
      if (g.lines.length === 0) continue;
      await purchaseOrderService.create({
        branch_id: branchId!,
        supplier_id: g.supplier_id ?? undefined,
        notes: 'Smart Suggest (draft)',
        lines: g.lines.map((line) => ({
          catalog_item_id: line.catalog_item.id,
          quantity: line.suggested_qty,
          unit: line.catalog_item.purchase_unit ?? 'unit',
          unit_cost: line.unit_cost,
          is_taxable: true,
        })),
      });
      created += 1;
    }
    if (created === 0) {
      alert('Nothing to create.');
      return;
    }
    showSuggestedPanel = false;
    excludedSmartCatalogId = {};
    selectedSmartCatalog = {};
    currentPage = 1;
    await loadAll();
    alert(
      created > 1
        ? `Created ${created} draft purchase orders. Use Send Email on each when ready.`
        : 'Draft purchase order created. Use Send Email when ready.',
    );
  }

  async function runMenuDraftCreate() {
    const rows = toMenuOrderPayload(suggestMenuRows);
    if (rows.length === 0 || !branchId) {
      alert('Add at least one menu line with quantity.');
      return;
    }
    const res = await purchaseOrderService.createFromMenuOrder(branchId, rows);
    const n = res.data?.length ?? 0;
    const warn = res.warnings?.filter(Boolean) ?? [];
    showSuggestedPanel = false;
    suggestMenuRows = [];
    suggestMenuPreview = null;
    currentPage = 1;
    await loadAll();
    const msg =
      (n > 1
        ? `Created ${n} draft purchase orders from menu (recipe BOM). Use Send Email on each when ready.`
        : 'Draft purchase order created from menu. Use Send Email when ready.') +
      (warn.length ? `\n\nNote: ${warn.join(' ')}` : '');
    alert(msg);
  }

  function toggleSelectAllPar(checked: boolean) {
    const next = { ...selectedParRow };
    for (const si of sortedVisibleParItems) {
      next[si.inventory_item.id] = checked;
    }
    selectedParRow = next;
  }

  function applyBulkParSupplier() {
    if (!bulkSuggestionSupplier) return;
    const next = { ...parSupplierByCatalog };
    for (const si of sortedVisibleParItems) {
      if (!selectedParRow[si.inventory_item.id]) continue;
      const cat = suggestedCatalog(si);
      if (cat?.id) next[cat.id] = bulkSuggestionSupplier;
    }
    parSupplierByCatalog = next;
  }

  function removeSelectedParFromList() {
    const next = { ...excludedParInventoryId };
    for (const si of sortedVisibleParItems) {
      if (selectedParRow[si.inventory_item.id]) next[si.inventory_item.id] = true;
    }
    excludedParInventoryId = next;
    selectedParRow = {};
  }

  function applyBulkSmartSupplier() {
    if (!bulkSuggestionSupplier) return;
    const next = { ...smartSupplierByCatalog };
    for (const cid of Object.keys(selectedSmartCatalog)) {
      if (selectedSmartCatalog[cid]) next[cid] = bulkSuggestionSupplier;
    }
    smartSupplierByCatalog = next;
  }

  function removeSelectedSmartFromList() {
    const next = { ...excludedSmartCatalogId };
    for (const cid of Object.keys(selectedSmartCatalog)) {
      if (selectedSmartCatalog[cid]) next[cid] = true;
    }
    excludedSmartCatalogId = next;
    selectedSmartCatalog = {};
  }

  function toggleSelectAllSmartOnPage(checked: boolean) {
    const next = { ...selectedSmartCatalog };
    for (const g of smartDisplayGroups) {
      for (const line of g.lines) {
        next[line.catalog_item.id] = checked;
      }
    }
    selectedSmartCatalog = next;
  }

  function seedParSupplierDefaults() {
    const next = { ...parSupplierByCatalog };
    for (const si of suggestedItems) {
      const cat = suggestedCatalog(si);
      if (cat?.id && next[cat.id] === undefined) {
        next[cat.id] = cat.supplier_id ?? '';
      }
    }
    parSupplierByCatalog = next;
  }

  function seedSmartSupplierDefaults() {
    if (!smartPayload) return;
    const next = { ...smartSupplierByCatalog };
    for (const g of smartPayload.groups) {
      for (const line of g.lines) {
        const id = line.catalog_item.id;
        if (next[id] === undefined) {
          next[id] = line.catalog_item.supplier_id ?? '';
        }
      }
    }
    smartSupplierByCatalog = next;
  }
</script>

<svelte:head>
  <title>Purchase Orders | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button class="nav-back" aria-label="Back to inventory" on:click={() => goto('/inventory')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <section class="hero bento-item" in:fly={{ y: 20, duration: 500 }}>
      <div class="hero-left">
        <span class="kicker">Inventory</span>
        <h1 class="hero-title">Purchase Orders</h1>
        <p class="hero-sub">Create and track orders from suppliers. Receive deliveries with batch tracking and auto-restock inventory.</p>
      </div>
      <div class="hero-stats">
        <div class="stat-block">
          <span class="stat-num">{total}</span>
          <span class="stat-lbl">Total POs</span>
        </div>
      </div>
    </section>

    <section class="toolbar-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
      <div class="filter-tabs">
        {#each STATUS_OPTIONS as opt}
          <button class:active={activeStatus === opt.value} on:click={() => setStatus(opt.value)}>{opt.label}</button>
        {/each}
      </div>
      <div class="toolbar-actions">
        <button class="btn-outline" type="button" on:click={openParSuggest}>Par reorder</button>
        <button class="btn-outline" type="button" on:click={openSmartSuggest}>Smart Suggest</button>
        <button class="btn-outline" type="button" on:click={openMenuSuggest}>Menu order</button>
        <button class="btn-primary" type="button" on:click={openCreate}>+ New PO</button>
      </div>
    </section>

    {#if isLoading}
      <div class="sk-root" in:fade>
        <div class="sk sk-card" style="height:48px;margin-bottom:8px;"></div>
        {#each Array(4) as _}
          <div class="sk sk-card" style="height:52px;margin-bottom:4px;"></div>
        {/each}
      </div>
    {:else if orders.length === 0}
      <div class="items-empty bento-item" in:fly={{ y: 15, duration: 400 }}>
        <span class="po-empty-ico" aria-hidden="true"><AppStrokeIcon name="cube" size={48} strokeWidth={1.5} /></span>
        <h3>No purchase orders</h3>
        <p>Create a PO or use Par reorder / Smart Suggest to generate drafts from stock and demand signals.</p>
      </div>
    {:else}
      <div class="table-wrap" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        <table class="table-recipes">
          <thead>
            <tr>
              <th>PO #</th>
              <th>Supplier</th>
              <th>Status</th>
              <th>Order Date</th>
              <th>Expected</th>
              <th>Items</th>
              <th>Total</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            {#each orders as po (po.id)}
              <tr in:fade={{ duration: 150 }}>
                <td class="td-mono">{poLabel(po)}</td>
                <td class="td-name">{po.supplier?.name ?? '—'}</td>
                <td><span class="badge {statusBadge(po.status).cls}">{statusBadge(po.status).label}</span></td>
                <td class="td-date">{po.order_date ? new Date(po.order_date).toLocaleDateString() : '—'}</td>
                <td class="td-date">{po.expected_date ? new Date(po.expected_date).toLocaleDateString() : '—'}</td>
                <td>{po.lines?.length ?? 0}</td>
                <td class="td-cost">{$moneyDisplay.format(po.total_amount)}</td>
                <td class="td-actions" on:click|stopPropagation>
                  <button
                    class="action-btn action-btn--lines"
                    type="button"
                    aria-label="View ordered items for {poLabel(po)}"
                    title="Everything ordered on this PO"
                    on:click={() => openOrderedHistory(po)}
                  >
                    Ordered items
                  </button>
                  {#if po.status === 'draft'}
                    <button
                      class="action-btn action-btn--supplier"
                      type="button"
                      aria-label={po.supplier_id ? 'Change supplier for this draft PO' : 'Assign supplier for this draft PO'}
                      title={po.supplier_id ? 'Change which supplier receives the PO email' : 'Choose a supplier before Send Email'}
                      on:click={() => openSupplierModal(po)}
                    >
                      {po.supplier_id ? 'Supplier' : 'Set supplier'}
                    </button>
                    <button
                      class="action-btn"
                      type="button"
                      disabled={!canSendPoEmail(po)}
                      on:click={() => sendEmailToSupplier(po)}
                      title={!po.supplier_id
                        ? 'Assign a supplier first'
                        : supplierMissingEmail(po)
                          ? 'Add an email on this supplier in Suppliers'
                          : 'Email PO to supplier'}
                    >
                      Send Email
                    </button>
                  {/if}
                  {#if po.status === 'submitted' || po.status === 'sent'}
                    <button class="action-btn action-btn--receive" on:click={() => startReceiving(po)} title="Receive">Start receiving</button>
                  {/if}
                  {#if po.status !== 'received' && po.status !== 'cancelled'}
                    <button class="action-btn action-btn--cancel" on:click={() => updateStatus(po, 'cancelled')} title="Cancel">Cancel</button>
                  {/if}
                </td>
              </tr>
            {/each}
          </tbody>
        </table>
      </div>

      {#if lastPage > 1}
        <div class="pagination-row">
          <button class="btn-outline btn--sm" disabled={currentPage <= 1} on:click={() => goPage(currentPage - 1)}>Prev</button>
          <span class="pg-info">Page {currentPage} of {lastPage} ({total} orders)</span>
          <button class="btn-outline btn--sm" disabled={currentPage >= lastPage} on:click={() => goPage(currentPage + 1)}>Next</button>
        </div>
      {/if}
    {/if}

    {#if showSuggestedPanel}
      <section class="suggested-section" in:fly={{ y: 15, duration: 400 }}>
        <div class="suggested-header">
          <div>
            <h3>Suggestions</h3>
            <p class="suggested-desc">
              {#if suggestTab === 'par'}
                Branch stock at or below reorder (par). Pick a supplier per catalog item (defaults from catalog). Creates one draft PO per supplier; use Send Email on each PO when ready.
              {:else if suggestTab === 'smart'}
                <strong>Reduced waste:</strong> combines par-level restock with a 3-day demand outlook from recent menu sales exploded through recipe BOMs — order what you need for upcoming demand, not guesswork.
              {:else}
                Enter how many portions you plan to sell; we explode each menu item’s recipe (BOM) into catalog purchase quantities (same rules as inventory costing). Creates one draft PO per supplier.
              {/if}
            </p>
            <div class="suggest-tabs" role="tablist">
              <button
                type="button"
                class="suggest-tab"
                class:suggest-tab--on={suggestTab === 'par'}
                role="tab"
                aria-selected={suggestTab === 'par'}
                on:click={() => switchSuggestTab('par')}
              >
                Par level
              </button>
              <button
                type="button"
                class="suggest-tab"
                class:suggest-tab--on={suggestTab === 'smart'}
                role="tab"
                aria-selected={suggestTab === 'smart'}
                on:click={() => switchSuggestTab('smart')}
              >
                Smart Suggest
              </button>
              <button
                type="button"
                class="suggest-tab"
                class:suggest-tab--on={suggestTab === 'menu'}
                role="tab"
                aria-selected={suggestTab === 'menu'}
                on:click={() => switchSuggestTab('menu')}
              >
                Menu order
              </button>
            </div>
            {#if suggestTab !== 'menu'}
            <div class="suggest-toolbar">
              <label class="suggest-sort">
                <span>Sort</span>
                <select bind:value={suggestionSort} class="po-inline-select suggest-sort-select">
                  <option value="qty_desc">Qty (high → low)</option>
                  <option value="name">Name (A–Z)</option>
                  <option value="default">API order</option>
                </select>
              </label>
            </div>
            {/if}
          </div>
          <div class="suggested-actions">
            <button
              class="btn-primary btn--sm"
              type="button"
              on:click={openDraftConfirmModal}
              disabled={saving ||
                (suggestTab === 'par'
                  ? !canCreateFromSuggested
                  : suggestTab === 'smart'
                    ? !canCreateFromSmartSuggest
                    : !canSubmitMenuSuggestRows)}
              title="Review in the confirmation dialog, then create draft POs grouped by supplier."
            >
              {saving ? 'Creating…' : 'Create draft PO(s)'}
            </button>
            <button class="btn-outline btn--sm" type="button" on:click={() => (showSuggestedPanel = false)}>Close</button>
          </div>
        </div>

        {#if suggestTab === 'par' || suggestTab === 'smart'}
        <div class="suggest-bulk-bar">
          <span class="suggest-bulk-label">Bulk</span>
          <select class="po-inline-select suggest-bulk-sup" bind:value={bulkSuggestionSupplier}>
            <option value="">Supplier for selected rows…</option>
            {#each suppliers as s}
              <option value={s.id}>{s.name}</option>
            {/each}
          </select>
          {#if suggestTab === 'par'}
            <button
              type="button"
              class="btn-outline btn--sm"
              disabled={!bulkSuggestionSupplier}
              on:click={applyBulkParSupplier}>Apply supplier</button>
            <button type="button" class="btn-outline btn--sm" on:click={removeSelectedParFromList}>Remove selected</button>
          {:else}
            <button type="button" class="btn-outline btn--sm" on:click={() => toggleSelectAllSmartOnPage(true)}>Select all</button>
            <button type="button" class="btn-outline btn--sm" on:click={() => toggleSelectAllSmartOnPage(false)}>Clear</button>
            <button
              type="button"
              class="btn-outline btn--sm"
              disabled={!bulkSuggestionSupplier}
              on:click={applyBulkSmartSupplier}>Apply supplier</button>
            <button type="button" class="btn-outline btn--sm" on:click={removeSelectedSmartFromList}>Remove selected</button>
          {/if}
        </div>
        {/if}

        {#if suggestTab === 'par'}
          {#if loadingSuggested}
            <div class="app-state loading">Loading suggestions…</div>
          {:else if suggestedItems.length === 0}
            <div class="app-state empty">All items are above reorder point. Nothing to suggest.</div>
          {:else}
            <div class="suggested-table-wrap">
              <table class="suggested-table table-recipes">
                <thead>
                  <tr>
                    <th class="td-check">
                      <input
                        type="checkbox"
                        aria-label="Select all visible"
                        on:change={(e) => toggleSelectAllPar(e.currentTarget.checked)}
                      />
                    </th>
                    <th>Item</th>
                    <th>Supplier</th>
                    <th class="td-num">Current</th>
                    <th class="td-num">Reorder at</th>
                    <th class="td-num">Suggested qty</th>
                    <th>Unit</th>
                    <th class="td-num">Unit cost (est.)</th>
                    <th class="td-num">Line (est.)</th>
                    <th>Note</th>
                  </tr>
                </thead>
                <tbody>
                  {#each sortedVisibleParItems as si (si.inventory_item.id)}
                    <tr class:suggested-row--warn={!rowHasCatalog(si)} in:fade={{ duration: 120 }}>
                      <td class="td-check">
                        <input type="checkbox" bind:checked={selectedParRow[si.inventory_item.id]} />
                      </td>
                      <td class="td-item">
                        {suggestedRowLabel(si)}
                        {#if si.catalog_item?.sku}
                          <span class="sku-pill">{si.catalog_item.sku}</span>
                        {/if}
                      </td>
                      <td class="td-supplier">
                        {#if suggestedCatalog(si)?.id}
                          <select
                            class="po-inline-select"
                            bind:value={parSupplierByCatalog[suggestedCatalog(si)!.id]}
                          >
                            <option value="">Assign later</option>
                            {#each suppliers as s}
                              <option value={s.id}>{s.name}</option>
                            {/each}
                          </select>
                        {:else}
                          <span class="note-badge">—</span>
                        {/if}
                      </td>
                      <td class="td-num">{si.current_qty.toFixed(2)}</td>
                      <td class="td-num">{Number(si.reorder_point).toFixed(2)}</td>
                      <td class="td-num td-strong">{si.suggested_qty.toFixed(2)}</td>
                      <td>{si.catalog_item?.purchase_unit ?? si.unit}</td>
                      <td class="td-num">
                        {#if unitCostForRow(si) > 0}
                          {$moneyDisplay.format(unitCostForRow(si))}
                        {:else}
                          <span class="cost-missing" title="Set “cost per purchase unit” on this item in Catalog">—</span>
                        {/if}
                      </td>
                      <td class="td-num td-strong">{$moneyDisplay.format(lineEstimate(si))}</td>
                      <td class="td-note">
                        {#if !rowHasCatalog(si)}
                          <span class="note-badge note-badge--bad">No catalog link</span>
                        {:else if Number(si.suggested_qty) <= 0}
                          <span class="note-badge">Qty 0</span>
                        {:else}
                          <span class="note-badge note-badge--ok">OK</span>
                        {/if}
                      </td>
                    </tr>
                  {/each}
                </tbody>
                <tfoot>
                  <tr>
                    <td colspan="8" class="td-foot-label">Estimated subtotal (uses catalog unit cost; — means cost not set)</td>
                    <td class="td-num td-foot-total">{$moneyDisplay.format(suggestedEstTotal)}</td>
                    <td></td>
                  </tr>
                </tfoot>
              </table>
            </div>
          {/if}
        {:else if suggestTab === 'smart'}
          {#if loadingSmart}
            <div class="app-state loading">Running Smart Suggest…</div>
          {:else if smartError}
            <div class="app-state empty" role="alert">{smartError}</div>
          {:else if !smartPayload || smartPayload.groups.length === 0}
            <div class="app-state empty">No suggestions yet. Add recipes to menu items, record sales, and set reorder points — or link catalog suppliers for grouping.</div>
          {:else}
            {#if smartPayload.meta}
              <p class="smart-meta">
                Forecast uses the last {smartPayload.meta.sales_window_days} days of sales, projected {smartPayload.meta.forecast_horizon_days} days ahead via BOM.
              </p>
            {/if}
            {#each smartDisplayGroups as g, gi (g.supplier_id ?? `none-${gi}`)}
              <div class="smart-group" in:fade={{ duration: 150 }}>
                <div class="smart-group-head">
                  <h4 class="smart-group-title">{g.supplier?.name ?? 'No supplier assigned'}</h4>
                  <span class="smart-group-meta">{g.lines.length} line{g.lines.length === 1 ? '' : 's'}</span>
                </div>
                <div class="suggested-table-wrap">
                  <table class="suggested-table table-recipes">
                    <thead>
                      <tr>
                        <th class="td-check"></th>
                        <th>Item</th>
                        <th>Supplier</th>
                        <th class="td-num">Par</th>
                        <th class="td-num">Current</th>
                        <th class="td-num">From par</th>
                        <th class="td-num">From forecast</th>
                        <th class="td-num">Suggest</th>
                        <th>Unit</th>
                        <th class="td-num">Line (est.)</th>
                        <th>Reason</th>
                      </tr>
                    </thead>
                    <tbody>
                      {#each g.lines as line (line.catalog_item.id)}
                        <tr in:fade={{ duration: 100 }}>
                          <td class="td-check">
                            <input type="checkbox" bind:checked={selectedSmartCatalog[line.catalog_item.id]} />
                          </td>
                          <td class="td-item">
                            {line.catalog_item.name}
                            {#if line.catalog_item.sku}
                              <span class="sku-pill">{line.catalog_item.sku}</span>
                            {/if}
                          </td>
                          <td class="td-supplier">
                            <select
                              class="po-inline-select"
                              bind:value={smartSupplierByCatalog[line.catalog_item.id]}
                            >
                              <option value="">Assign later</option>
                              {#each suppliers as s}
                                <option value={s.id}>{s.name}</option>
                              {/each}
                            </select>
                          </td>
                          <td class="td-num">{line.par_level != null ? Number(line.par_level).toFixed(2) : '—'}</td>
                          <td class="td-num">{line.current_qty != null ? Number(line.current_qty).toFixed(2) : '—'}</td>
                          <td class="td-num">{line.qty_from_par.toFixed(2)}</td>
                          <td class="td-num">{line.qty_from_forecast.toFixed(2)}</td>
                          <td class="td-num td-strong">{line.suggested_qty.toFixed(2)}</td>
                          <td>{line.catalog_item.purchase_unit ?? '—'}</td>
                          <td class="td-num td-strong">{$moneyDisplay.format(line.estimated_line_total)}</td>
                          <td class="td-reasons">
                            {#each line.reasons as r (r.code)}
                              <span
                                class="reason-badge"
                                class:reason-badge--low={r.code === 'low_stock'}
                                class:reason-badge--fc={r.code === 'forecast'}
                              >{r.label}</span>
                            {/each}
                          </td>
                        </tr>
                      {/each}
                    </tbody>
                  </table>
                </div>
              </div>
            {/each}
          {/if}
        {:else if suggestTab === 'menu'}
          {#if loadingMenuItems}
            <div class="app-state loading">Loading menu…</div>
          {:else if menuItemsForBranch.length === 0}
            <div class="app-state empty">No menu items for this branch.</div>
          {:else}
            <div class="menu-order-panel">
              <div class="menu-order-actions">
                <button type="button" class="btn-outline btn--sm" on:click={addSuggestMenuRow}>Add menu line</button>
                <button
                  type="button"
                  class="btn-primary btn--sm"
                  disabled={!canSubmitMenuSuggestRows || loadingSuggestMenuPreview}
                  on:click={refreshSuggestMenuPreview}
                >
                  {loadingSuggestMenuPreview ? 'Previewing…' : 'Preview BOM'}
                </button>
              </div>
              {#each suggestMenuRows as row (row.rowId)}
                <div class="menu-order-row">
                  <select
                    class="po-inline-select menu-order-select"
                    bind:value={row.menu_item_id}
                    aria-label="Menu item"
                  >
                    <option value="">Select menu item…</option>
                    {#each menuItemsForBranch as mi (mi.id)}
                      <option value={mi.id}>{mi.name}</option>
                    {/each}
                  </select>
                  <select
                    class="po-inline-select menu-order-select"
                    bind:value={row.menu_item_variant_id}
                    disabled={!row.menu_item_id ||
                      !(menuItemsForBranch.find((m) => m.id === row.menu_item_id)?.variants?.length)}
                    aria-label="Size / variant"
                  >
                    <option value="">Base recipe</option>
                    {#each menuItemsForBranch.find((m) => m.id === row.menu_item_id)?.variants ?? [] as v (v.id)}
                      <option value={v.id}>{v.name}</option>
                    {/each}
                  </select>
                  <label class="menu-qty-label">
                    Portions
                    <input type="number" step="0.01" min="0.01" class="menu-qty-input" bind:value={row.quantity} />
                  </label>
                  <button type="button" class="btn-soft btn--sm" on:click={() => removeSuggestMenuRow(row.rowId)}>Remove</button>
                </div>
              {/each}
              {#if suggestMenuPreview?.warnings?.length}
                <div class="menu-warn" role="status">
                  {#each suggestMenuPreview.warnings as w}
                    <p>{w}</p>
                  {/each}
                </div>
              {/if}
              {#if suggestMenuPreview?.menu_explosion?.length}
                {#each suggestMenuPreview.menu_explosion as me, mei (mei)}
                  <div class="menu-explosion-card">
                    <div class="menu-explosion-head">
                      <strong>{me.menu_item_name}</strong>
                      {#if me.variant_label}
                        <span class="sku-pill">{me.variant_label}</span>
                      {/if}
                      <span class="menu-explosion-meta"
                        >× {me.portion_qty} portion{me.portion_qty === 1 ? '' : 's'} (yield {me.yield_qty ?? 1} {me.yield_unit ?? 'ea'})</span
                      >
                      {#if me.used_base_recipe_fallback}
                        <span class="note-badge note-badge--bad">Base recipe</span>
                      {/if}
                      {#if me.recipe_missing}
                        <span class="note-badge note-badge--bad">No BOM</span>
                      {/if}
                    </div>
                    {#if me.catalog_lines.length > 0}
                      <table class="suggested-table menu-bom-table table-recipes">
                        <thead>
                          <tr>
                            <th>Ingredient (catalog)</th>
                            <th class="td-num">BOM qty</th>
                            <th>Unit</th>
                            <th class="td-num">Need (purchase)</th>
                            <th>Unit</th>
                          </tr>
                        </thead>
                        <tbody>
                          {#each me.catalog_lines as cl (cl.catalog_item_id)}
                            <tr>
                              <td class="td-item">
                                {cl.catalog_item.name}
                                {#if cl.catalog_item.sku}
                                  <span class="sku-pill">{cl.catalog_item.sku}</span>
                                {/if}
                              </td>
                              <td class="td-num">{cl.bom_line_quantity}</td>
                              <td>{cl.bom_line_unit}</td>
                              <td class="td-num td-strong">{cl.need_qty_purchase.toFixed(3)}</td>
                              <td>{cl.unit}</td>
                            </tr>
                          {/each}
                        </tbody>
                      </table>
                    {/if}
                  </div>
                {/each}
              {/if}
              {#if suggestMenuPreview?.merged_lines?.length}
                <div class="suggested-table-wrap menu-merged-wrap">
                  <span class="section-label">Merged catalog order (by supplier)</span>
                  <table class="suggested-table table-recipes">
                    <thead>
                      <tr>
                        <th>Catalog item</th>
                        <th class="td-num">Qty</th>
                        <th>Unit</th>
                        <th class="td-num">Est. line</th>
                      </tr>
                    </thead>
                    <tbody>
                      {#each suggestMenuPreview.merged_lines as ml (ml.catalog_item_id)}
                        <tr>
                          <td class="td-item">{ml.catalog_item.name}</td>
                          <td class="td-num td-strong">{ml.quantity.toFixed(3)}</td>
                          <td>{ml.unit}</td>
                          <td class="td-num">{$moneyDisplay.format(ml.quantity * ml.unit_cost)}</td>
                        </tr>
                      {/each}
                    </tbody>
                  </table>
                </div>
              {/if}
            </div>
          {/if}
        {/if}
      </section>
    {/if}
  </div>
</div>

{#if showOrderedModal && orderedModalPo}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="ordered-modal-title"
    tabindex="-1"
    transition:fade={{ duration: 200 }}
  >
    <div class="modal-card bento-item ordered-modal-card" role="document" in:fly={{ y: 24, duration: 300 }} on:pointerdown|stopPropagation>
      <div class="modal-header">
        <div>
          <h2 id="ordered-modal-title">Ordered items</h2>
          <p class="modal-sub">
            {poLabel(orderedModalPo)}
            {#if orderedModalPo.supplier?.name}
              · {orderedModalPo.supplier.name}
            {/if}
          </p>
        </div>
        <button type="button" class="modal-close" aria-label="Close" on:click={closeOrderedModal}>&times;</button>
      </div>
      {#if orderedModalLoading}
        <div class="ordered-modal-body app-state loading">Loading line items…</div>
      {:else if orderedModalError}
        <div class="ordered-modal-body alert-error">{orderedModalError}</div>
      {:else if orderedModalLines.length === 0}
        <div class="ordered-modal-body app-state empty">No line items on this purchase order.</div>
      {:else}
        <div class="ordered-modal-body">
          <div class="table-wrap ordered-lines-wrap">
            <table class="ordered-lines-table table-recipes">
              <thead>
                <tr>
                  <th>Item</th>
                  <th class="td-num">Qty</th>
                  <th>Unit</th>
                  <th class="td-num">Unit cost</th>
                  <th class="td-num">Line total</th>
                  <th class="td-num">Received</th>
                </tr>
              </thead>
              <tbody>
                {#each orderedModalLines as line (line.id)}
                  <tr>
                    <td class="td-name">{line.catalog_item?.name ?? `${line.catalog_item_id.slice(0, 8)}…`}</td>
                    <td class="td-num">{Number(line.quantity).toLocaleString(undefined, { maximumFractionDigits: 3 })}</td>
                    <td>{line.unit}</td>
                    <td class="td-num">{$moneyDisplay.format(line.unit_cost)}</td>
                    <td class="td-num">{$moneyDisplay.format(line.total_cost)}</td>
                    <td class="td-num">{Number(line.received_qty).toLocaleString(undefined, { maximumFractionDigits: 3 })}</td>
                  </tr>
                {/each}
              </tbody>
            </table>
          </div>
        </div>
      {/if}
      <div class="modal-footer">
        <button type="button" class="btn-soft" on:click={closeOrderedModal}>Close</button>
      </div>
    </div>
  </div>
{/if}

{#if showSupplierModal && supplierModalPo}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="supplier-modal-title"
    tabindex="-1"
    transition:fade={{ duration: 200 }}
  >
    <div class="modal-card bento-item supplier-modal-card" role="document" in:fly={{ y: 24, duration: 300 }} on:pointerdown|stopPropagation>
      <div class="modal-header">
        <div>
          <h2 id="supplier-modal-title">Supplier for this PO</h2>
          <p class="modal-sub">{poLabel(supplierModalPo)}</p>
        </div>
        <button type="button" class="modal-close" aria-label="Close" on:click={closeSupplierModal}>&times;</button>
      </div>
      <div class="supplier-modal-body">
        <label class="supplier-modal-label" for="po-supplier-select">Supplier</label>
        <select id="po-supplier-select" class="po-inline-select supplier-modal-select" bind:value={supplierModalPick}>
          <option value="">— None —</option>
          {#each suppliers as s (s.id)}
            <option value={s.id}>{s.name}{s.email ? ` (${s.email})` : ''}</option>
          {/each}
        </select>
        <p class="supplier-modal-hint">
          Send Email uses the supplier’s email from your directory.
          <button type="button" class="supplier-modal-link" on:click={() => { closeSupplierModal(); void goto('/inventory/suppliers'); }}>
            Open Suppliers
          </button>
        </p>
        {#if supplierModalError}
          <div class="alert-error supplier-modal-err">{supplierModalError}</div>
        {/if}
      </div>
      <div class="modal-footer">
        <button type="button" class="btn-soft" on:click={closeSupplierModal} disabled={supplierModalSaving}>Cancel</button>
        <button type="button" class="btn-primary" on:click={saveSupplierOnPo} disabled={supplierModalSaving}>
          {supplierModalSaving ? 'Saving…' : 'Save'}
        </button>
      </div>
    </div>
  </div>
{/if}

{#if emailReceiptModal}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="email-receipt-title"
    tabindex="-1"
    transition:fade={{ duration: 200 }}
  >
    <div class="modal-card bento-item email-receipt-card" role="document" in:fly={{ y: 24, duration: 300 }} on:pointerdown|stopPropagation>
      <div class="modal-header">
        <div>
          <h2 id="email-receipt-title">Email sent</h2>
          <p class="modal-sub">{poLabel(emailReceiptModal.po)}</p>
        </div>
        <button type="button" class="modal-close" aria-label="Close" on:click={closeEmailReceiptModal}>&times;</button>
      </div>
      <div class="email-receipt-body">
        <p class="email-receipt-msg">{emailReceiptModal.message}</p>
        <dl class="email-receipt-dl">
          <div>
            <dt>To</dt>
            <dd>{emailReceiptModal.receipt.sent_to}</dd>
          </div>
          {#if emailReceiptModal.receipt.subject}
            <div>
              <dt>Subject</dt>
              <dd>{emailReceiptModal.receipt.subject}</dd>
            </div>
          {/if}
          <div>
            <dt>Sent at</dt>
            <dd>{new Date(emailReceiptModal.receipt.sent_at).toLocaleString()}</dd>
          </div>
        </dl>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn-primary" on:click={closeEmailReceiptModal}>Done</button>
      </div>
    </div>
  </div>
{/if}

{#if showDraftConfirmModal}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="draft-confirm-title"
    tabindex="-1"
    transition:fade={{ duration: 200 }}
  >
    <div class="modal-card bento-item draft-confirm-card" in:fly={{ y: 24, duration: 300 }}>
      <div class="modal-header">
        <div>
          <h2 id="draft-confirm-title">Create draft purchase order(s)?</h2>
          <p class="modal-sub draft-confirm-copy">
            {#if suggestTab === 'par'}
              You are about to create <strong>{previewDraftPoCount()}</strong> draft PO(s), grouped by supplier from the
              visible list (removed rows are excluded).
            {:else if suggestTab === 'smart'}
              You are about to create <strong>{previewDraftPoCount()}</strong> draft PO(s) from Smart Suggest — one per
              supplier group, using your supplier overrides below.
            {:else}
              You are about to create <strong>{previewDraftPoCount()}</strong> draft PO(s) from your menu portions and
              recipe BOMs — one draft per supplier.
            {/if}
          </p>
        </div>
        <button type="button" class="modal-close" on:click={() => (showDraftConfirmModal = false)}>&times;</button>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn-soft" on:click={() => (showDraftConfirmModal = false)}>Cancel</button>
        <button type="button" class="btn-primary" disabled={saving} on:click={executeConfirmedDraftCreate}>
          {saving ? 'Creating…' : 'Confirm and create'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- Create PO Modal -->
{#if showCreateModal}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" transition:fade={{ duration: 200 }}>
    <div class="modal-card bento-item" in:fly={{ y: 30, duration: 350 }}>
      <div class="modal-header">
        <div>
          <h2>New Purchase Order</h2>
          <p class="modal-sub">PO number is assigned automatically when you save (e.g. PO-2026-001).</p>
        </div>
        <button class="modal-close" on:click={() => (showCreateModal = false)}>&times;</button>
      </div>
      <form on:submit|preventDefault={handleCreate} class="page-form modal-form">
        {#if formError}
          <div class="alert-error">{formError}</div>
        {/if}
        <div class="field">
          <label for="po-supplier">Default supplier</label>
          <select id="po-supplier" bind:value={createForm.supplier_id}>
            <option value="">Assign later (or set per line)</option>
            {#each suppliers as s}
              <option value={s.id}>{s.name}</option>
            {/each}
          </select>
          <span class="field-hint-sub">Each line can use a different supplier; saving creates one draft PO per supplier.</span>
        </div>
        <div class="field">
          <label for="po-inv-ref">Supplier invoice / reference #</label>
          <input id="po-inv-ref" type="text" bind:value={createForm.supplier_invoice_ref} placeholder="From supplier paperwork (optional)" />
        </div>
        <div class="input-group">
          <div class="field">
            <label for="po-order-date">Order Date</label>
            <input id="po-order-date" type="date" bind:value={createForm.order_date} />
          </div>
          <div class="field">
            <label for="po-expected">Expected Delivery</label>
            <input id="po-expected" type="date" bind:value={createForm.expected_date} title={deliveryDayNotice || undefined} />
            {#if deliveryDayNotice}
              <span class="field-hint field-hint--delivery">{deliveryDayNotice}</span>
            {/if}
          </div>
        </div>
        <div class="field">
          <label for="po-notes">Notes</label>
          <input id="po-notes" type="text" bind:value={createForm.notes} placeholder="Internal notes..." />
        </div>
        <label class="tax-exempt-row">
          <input type="checkbox" bind:checked={createForm.tax_exempt} />
          <span>Tax exempt (no tax on this PO)</span>
        </label>

        <div class="lines-section menu-from-section">
          <span class="section-label">Order from menu (recipe BOM)</span>
          <p class="field-hint-sub">
            Set portions per menu item; Preview BOM converts recipes to catalog purchase quantities. Apply adds lines below (suppliers from catalog).
          </p>
          {#if loadingMenuItems}
            <div class="app-state loading">Loading menu…</div>
          {:else if menuItemsForBranch.length === 0}
            <p class="lines-empty">No menu items for this branch.</p>
          {:else}
            <div class="menu-order-actions">
              <button type="button" class="btn-outline btn--sm" on:click={addCreateMenuRow}>Add menu line</button>
              <button
                type="button"
                class="btn-primary btn--sm"
                disabled={!createMenuRows.some((r) => r.menu_item_id && Number(r.quantity) > 0) || loadingCreateMenuPreview}
                on:click={refreshCreateMenuPreview}
              >
                {loadingCreateMenuPreview ? 'Previewing…' : 'Preview BOM'}
              </button>
              <button
                type="button"
                class="btn-outline btn--sm"
                disabled={!createMenuPreview?.merged_lines?.length}
                on:click={applyCreateMenuPreviewToLines}
              >
                Apply ingredients to order lines
              </button>
            </div>
            {#each createMenuRows as row (row.rowId)}
              <div class="menu-order-row">
                <select class="po-inline-select menu-order-select" bind:value={row.menu_item_id} aria-label="Menu item">
                  <option value="">Select menu item…</option>
                  {#each menuItemsForBranch as mi (mi.id)}
                    <option value={mi.id}>{mi.name}</option>
                  {/each}
                </select>
                <select
                  class="po-inline-select menu-order-select"
                  bind:value={row.menu_item_variant_id}
                  disabled={!row.menu_item_id || !(menuItemsForBranch.find((m) => m.id === row.menu_item_id)?.variants?.length)}
                  aria-label="Size / variant"
                >
                  <option value="">Base recipe</option>
                  {#each menuItemsForBranch.find((m) => m.id === row.menu_item_id)?.variants ?? [] as v (v.id)}
                    <option value={v.id}>{v.name}</option>
                  {/each}
                </select>
                <label class="menu-qty-label">
                  Portions
                  <input type="number" step="0.01" min="0.01" class="menu-qty-input" bind:value={row.quantity} />
                </label>
                <button type="button" class="btn-soft btn--sm" on:click={() => removeCreateMenuRow(row.rowId)}>Remove</button>
              </div>
            {/each}
            {#if createMenuPreview?.warnings?.length}
              <div class="menu-warn" role="status">
                {#each createMenuPreview.warnings as w}
                  <p>{w}</p>
                {/each}
              </div>
            {/if}
            {#if createMenuPreview?.menu_explosion?.length}
              {#each createMenuPreview.menu_explosion as me, mei (me.menu_item_id + '-' + mei)}
                <div class="menu-explosion-card menu-explosion-card--compact">
                  <div class="menu-explosion-head">
                    <strong>{me.menu_item_name}</strong>
                    {#if me.variant_label}
                      <span class="sku-pill">{me.variant_label}</span>
                    {/if}
                    <span class="menu-explosion-meta">× {me.portion_qty} · yield {me.yield_qty ?? 1} {me.yield_unit ?? 'ea'}</span>
                  </div>
                  {#if me.catalog_lines.length > 0}
                    <table class="suggested-table menu-bom-table table-recipes">
                      <thead>
                        <tr>
                          <th>Ingredient</th>
                          <th class="td-num">Need</th>
                          <th>Unit</th>
                        </tr>
                      </thead>
                      <tbody>
                        {#each me.catalog_lines as cl (cl.catalog_item_id)}
                          <tr>
                            <td class="td-item">{cl.catalog_item.name}</td>
                            <td class="td-num td-strong">{cl.need_qty_purchase.toFixed(3)}</td>
                            <td>{cl.unit}</td>
                          </tr>
                        {/each}
                      </tbody>
                    </table>
                  {/if}
                </div>
              {/each}
            {/if}
          {/if}
        </div>

        <div class="lines-section">
          <span class="section-label">Order Lines</span>
          <div class="line-search-wrap">
            <input type="text" placeholder="Search catalog items to add..." bind:value={lineSearch} on:input={searchCreateLines} />
            {#if lineResults.length > 0}
              <ul class="line-dropdown">
                {#each lineResults as ci (ci.id)}
                  <li><button type="button" on:click={() => addCreateLine(ci)}>{ci.name} <span class="ld-meta">{ci.purchase_unit ?? ''} · {$moneyDisplay.format(ci.cost_per_purchase_unit ?? 0)}</span></button></li>
                {/each}
              </ul>
            {/if}
          </div>
          {#if createLines.length > 0}
            <div class="lines-table-head">
              <span>Item</span>
              <span>Supplier</span>
              <span>Qty</span>
              <span>Unit</span>
              <span>Unit cost</span>
              <span>Line</span>
              <span>Tax</span>
              <span></span>
            </div>
            <div class="lines-list">
              {#each createLines as line, i}
                <div class="line-row">
                  <span class="lr-name" title={line.name}>{line.name}</span>
                  <select class="lr-supplier-select" bind:value={line.supplier_id} aria-label="Line supplier">
                    <option value="">Default / later</option>
                    {#each suppliers as s}
                      <option value={s.id}>{s.name}</option>
                    {/each}
                  </select>
                  <input type="number" step="0.01" min="0.01" class="lr-qty" bind:value={line.quantity} aria-label="Quantity" />
                  <span class="lr-unit-ro" title="From catalog">{line.unit}</span>
                  <input type="number" step="0.01" min="0" class="lr-cost" bind:value={line.unit_cost} aria-label="Unit cost" />
                  <span class="lr-line-total">{$moneyDisplay.format(Number(line.quantity) * Number(line.unit_cost))}</span>
                  <label class="lr-tax">
                    <input type="checkbox" bind:checked={line.is_taxable} title="Taxable line" />
                  </label>
                  <button type="button" class="lr-remove" on:click={() => removeCreateLine(i)} aria-label="Remove line">&times;</button>
                </div>
              {/each}
            </div>
          {:else}
            <p class="lines-empty">No items added. Search above to add order lines.</p>
          {/if}
        </div>

        <div class="po-total-bar" aria-live="polite">
          <div class="po-total-stack">
            <div class="po-total-row">
              <span class="po-total-label">Subtotal</span>
              <span class="po-total-value po-total-value--sm">{$moneyDisplay.format(poLineSubtotal)}</span>
            </div>
            <div class="po-total-row">
              <span class="po-total-label">Tax (est.)</span>
              <span class="po-total-value po-total-value--sm">{$moneyDisplay.format(poTaxEstimated)}</span>
            </div>
            <div class="po-total-row po-total-row--grand">
              <span class="po-total-label">Grand total</span>
              <span class="po-total-value">{$moneyDisplay.format(poGrandTotal)}</span>
            </div>
          </div>
          {#if $poMovWarning.active}
            <div class="mov-badge" title="Supplier minimum order value not met">
              <span class="mov-ico" aria-hidden="true"><AppStrokeIcon name="warning" size={16} strokeWidth={2.25} /></span>
              Below Min. Order ({$moneyDisplay.format($poMovWarning.shortfall)} more needed)
            </div>
          {/if}
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-soft" on:click={() => (showCreateModal = false)}>Cancel</button>
          <button type="submit" class="btn-primary" disabled={saving}>
            {saving ? 'Creating...' : 'Create PO'}
          </button>
        </div>
      </form>
    </div>
  </div>
{/if}

<style>
  .hero {
    display: flex; justify-content: space-between; align-items: center;
    gap: var(--space-xl);
    background: linear-gradient(135deg, var(--color-nav-slate) 0%, #1e293b 100%);
    color: var(--color-text-inverse); border: none;
    padding: var(--space-xl) var(--space-2xl); border-radius: 24px;
    box-shadow: 0 8px 32px rgba(15, 23, 42, 0.18); margin-bottom: var(--space-lg);
  }
  .hero .kicker { color: rgba(255,255,255,0.5); }
  .hero-title { font-size: clamp(24px, 2.5vw, 34px); font-weight: 900; margin: var(--space-xs) 0; letter-spacing: -1px; }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.55; font-weight: 600; max-width: 440px; line-height: 1.6; }
  .hero-stats { display: flex; align-items: center; gap: 28px; }
  .stat-block { text-align: center; }
  .stat-num { display: block; font-size: 28px; font-weight: 900; line-height: 1.2; }
  .stat-lbl { font-size: var(--text-xs); font-weight: 700; text-transform: uppercase; letter-spacing: 1px; opacity: 0.5; margin-top: 2px; }

  .toolbar-row { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-bottom: var(--space-lg); }
  .filter-tabs { display: flex; gap: var(--space-xs); border-bottom: 2px solid rgba(26,26,26,0.06); overflow-x: auto; }
  .filter-tabs button { padding: 10px 16px; border: none; background: none; font-size: var(--text-sm); font-weight: 700; font-family: inherit; color: rgba(26,26,26,0.45); cursor: pointer; border-bottom: 2px solid transparent; margin-bottom: -2px; transition: all 0.2s; min-height: 44px; white-space: nowrap; }
  .filter-tabs button:hover { color: var(--color-text-ink); }
  .filter-tabs button.active { color: var(--color-brand-persimmon); border-bottom-color: var(--color-brand-persimmon); }
  .toolbar-actions { display: flex; align-items: center; gap: 10px; margin-left: auto; flex-wrap: wrap; }

  .table-wrap { overflow-x: auto; border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-md); background: var(--color-surface-pure); }
  table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  th { text-align: left; padding: 12px var(--space-md); font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: rgba(26,26,26,0.4); border-bottom: 1px solid rgba(26,26,26,0.06); }
  td { padding: 14px var(--space-md); border-bottom: 1px solid rgba(26,26,26,0.04); }
  tbody tr { transition: background 0.12s; }
  tbody tr:hover { background: var(--color-field-mist); }
  .td-name { font-weight: 700; }
  .td-mono { font-family: monospace; font-size: var(--text-xs); color: var(--color-text-pebble); }
  .td-date { font-size: var(--text-xs); color: var(--color-text-pebble); white-space: nowrap; }
  .td-cost { font-weight: 800; font-variant-numeric: tabular-nums; }
  .td-actions { text-align: right; white-space: nowrap; }

  .badge { display: inline-flex; align-items: center; gap: 4px; padding: 4px 10px; border-radius: 8px; font-weight: 900; font-size: var(--text-xs); text-transform: uppercase; letter-spacing: 0.04em; }
  .badge--success { background: var(--color-success-bg); color: var(--color-success-fg); }
  .badge--warning { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .badge--error { background: var(--color-error-bg); color: var(--color-error-fg); }
  .badge--info { background: var(--color-info-bg); color: var(--color-info-fg); }
  .badge--neutral { background: var(--color-field-mist); color: var(--color-text-pebble); }

  .action-btn { padding: 5px 10px; border: 1px solid rgba(26,26,26,0.1); border-radius: 8px; background: var(--color-surface-pure); font-size: var(--text-xs); font-weight: 800; font-family: inherit; cursor: pointer; transition: all 0.15s; min-height: 32px; margin-left: 4px; }
  .action-btn:first-child { margin-left: 0; }
  .action-btn:hover { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); }
  .action-btn:disabled { opacity: 0.48; cursor: not-allowed; }
  .action-btn:disabled:hover { border-color: rgba(26,26,26,0.1); color: inherit; }
  .action-btn--lines { color: var(--color-nav-slate); }
  .action-btn--supplier { color: var(--color-nav-slate); }
  .action-btn--receive { color: var(--color-success-fg); border-color: var(--color-success-fg); }
  .action-btn--receive:hover { background: var(--color-success-bg); }
  .action-btn--cancel { color: var(--color-text-pebble); }
  .action-btn--cancel:hover { border-color: var(--color-error-fg); color: var(--color-error-fg); }

  .pagination-row { display: flex; align-items: center; justify-content: center; gap: var(--space-md); margin-top: var(--space-lg); padding: var(--space-sm) 0; }
  .pg-info { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 700; }

  .po-empty-ico {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 4px;
    color: rgba(26, 26, 26, 0.28);
  }
  .items-empty { text-align: center; padding: 60px var(--space-2xl); }
  .items-empty h3 { font-size: 22px; font-weight: 900; margin: var(--space-md) 0 var(--space-sm); }
  .items-empty p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }

  .suggested-section { margin-top: var(--space-xl); }
  .suggested-header { display: flex; justify-content: space-between; align-items: flex-start; gap: var(--space-md); margin-bottom: var(--space-md); flex-wrap: wrap; }
  .suggested-header h3 { font-size: var(--text-lg); font-weight: 900; margin: 0; }
  .suggested-desc { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; margin: var(--space-xs) 0 0; max-width: 52rem; line-height: 1.45; }
  .suggest-tabs { display: flex; gap: 6px; flex-wrap: wrap; margin-top: var(--space-sm); }
  .suggest-tab {
    padding: 8px 14px;
    border-radius: 999px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    cursor: pointer;
    transition: background 0.15s, border-color 0.15s, color 0.15s;
  }
  .suggest-tab:hover { border-color: rgba(227, 66, 52, 0.35); color: var(--color-text-ink); }
  .suggest-tab--on {
    border-color: var(--color-brand-persimmon);
    background: rgba(227, 66, 52, 0.08);
    color: var(--color-brand-persimmon);
  }
  .suggest-toolbar { margin-top: var(--space-sm); display: flex; flex-wrap: wrap; gap: var(--space-sm); align-items: center; }
  .suggest-sort { display: inline-flex; align-items: center; gap: 8px; font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.04em; }
  .suggest-sort-select { max-width: 200px; }
  .suggest-bulk-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-bottom: var(--space-md);
    padding: 12px 14px;
    border-radius: var(--radius-bento-md);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
  }
  .suggest-bulk-label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
  }
  .suggest-bulk-sup { flex: 1 1 180px; min-width: 140px; max-width: 280px; }
  .smart-meta {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin: 0 0 var(--space-md);
    line-height: 1.45;
  }
  .smart-group { margin-bottom: var(--space-lg); }
  .smart-group-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-md);
    margin-bottom: var(--space-sm);
    flex-wrap: wrap;
  }
  .smart-group-title {
    margin: 0;
    font-size: var(--text-base);
    font-weight: 900;
    color: var(--color-nav-slate-deep);
    letter-spacing: -0.02em;
  }
  .smart-group-meta {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    padding: 4px 10px;
    border-radius: 999px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
  }
  .td-check {
    width: 40px;
    text-align: center;
    vertical-align: middle;
    padding-left: 8px;
    padding-right: 8px;
  }
  .td-check input { width: 16px; height: 16px; accent-color: var(--color-brand-persimmon); cursor: pointer; }
  .td-reasons { display: flex; flex-wrap: wrap; gap: 4px; align-items: center; }
  .reason-badge {
    display: inline-flex;
    align-items: center;
    padding: 3px 8px;
    border-radius: 6px;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.02em;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .reason-badge--low { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .reason-badge--fc { background: var(--color-info-bg); color: var(--color-info-fg); }
  .draft-confirm-card { max-width: 480px; }
  .draft-confirm-copy { max-width: none; }
  .suggested-actions { display: flex; gap: 8px; flex-shrink: 0; align-items: center; }
  .suggested-table-wrap {
    overflow-x: auto;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
  }
  .suggested-table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  .suggested-table th {
    text-align: left;
    padding: 10px 12px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    border-bottom: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    white-space: nowrap;
  }
  .suggested-table td {
    padding: 10px 12px;
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
    vertical-align: top;
  }
  .suggested-table tbody tr:hover { background: var(--color-field-mist); }
  .suggested-row--warn { background: color-mix(in srgb, var(--color-warning-bg) 45%, var(--color-surface-pure)); }
  .suggested-row--warn:hover { background: color-mix(in srgb, var(--color-warning-bg) 55%, var(--color-surface-pure)); }
  .td-item { font-weight: 700; color: var(--color-text-ink); min-width: 140px; }
  .sku-pill {
    display: inline-block;
    margin-left: 6px;
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    font-family: ui-monospace, monospace;
  }
  .td-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  .td-strong { font-weight: 800; color: var(--color-nav-slate-deep); }
  .td-supplier { min-width: 120px; vertical-align: middle; }
  .po-inline-select {
    width: 100%;
    max-width: 220px;
    padding: 8px 10px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 8px;
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 700;
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
  }
  .td-note { font-size: var(--text-xs); }
  .note-badge {
    display: inline-flex;
    align-items: center;
    padding: 3px 8px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .note-badge--ok { background: var(--color-success-bg); color: var(--color-success-fg); }
  .note-badge--bad { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .suggested-table tfoot td {
    border-bottom: none;
    padding-top: 12px;
    padding-bottom: 12px;
    font-weight: 800;
  }
  .td-foot-label {
    text-align: right;
    font-size: var(--text-xs);
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .td-foot-total { font-size: var(--text-base); color: var(--color-nav-slate-deep); }
  .cost-missing {
    color: var(--color-text-pebble);
    font-weight: 800;
    cursor: help;
  }
  .text-warn { color: var(--color-warning-fg) !important; }
  .text-success { color: var(--color-success-fg) !important; }
  .app-state { padding: var(--space-md); border-radius: var(--radius-bento-sm); font-weight: 700; font-size: var(--text-sm); border: 1px solid var(--color-stroke-sand); }
  .app-state.loading { background: #f6f4ef; color: var(--color-text-pebble); }
  .app-state.empty { background: #f8f6f1; color: var(--color-text-pebble); }

  .btn-primary, .btn-outline, .btn-soft { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 12px 24px; border-radius: 14px; border: 2px solid transparent; font-family: inherit; font-size: var(--text-sm); font-weight: 800; cursor: pointer; transition: all 0.2s ease; min-height: 44px; white-space: nowrap; }
  .btn-primary { background: var(--color-brand-persimmon); color: var(--color-text-inverse); border-color: var(--color-brand-persimmon); }
  .btn-primary:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 8px 24px rgba(227,66,52,0.35); }
  .btn-primary:disabled { opacity: 0.45; pointer-events: none; }
  .btn-outline { background: transparent; border-color: var(--color-stroke-sand); color: var(--color-text-ink); }
  .btn-outline:hover:not(:disabled) { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); background: rgba(227,66,52,0.04); }
  .btn-outline:disabled { opacity: 0.45; pointer-events: none; }
  .btn-soft { background: var(--color-field-mist); color: var(--color-text-ink); border-color: transparent; }
  .btn-soft:hover { background: var(--color-stroke-sand); }
  .btn--sm { padding: 8px 16px; font-size: var(--text-xs); min-height: 36px; }

  .modal-overlay { position: fixed; inset: 0; background: rgba(15,23,42,0.6); backdrop-filter: blur(12px); display: flex; align-items: center; justify-content: center; z-index: 1000; padding: 20px; }
  .modal-card { width: 100%; max-width: 640px; box-shadow: 0 32px 80px rgba(0,0,0,0.18); padding: var(--space-xl); max-height: 90vh; overflow-y: auto; }
  .modal-header { display: flex; justify-content: space-between; align-items: flex-start; gap: var(--space-md); margin-bottom: var(--space-lg); }
  .modal-header h2 { margin: 0; font-size: var(--text-xl); font-weight: 900; letter-spacing: -0.5px; }
  .modal-sub { margin: 6px 0 0; font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; line-height: 1.4; max-width: 420px; }
  .tax-exempt-row {
    display: flex; align-items: center; gap: 10px;
    font-size: var(--text-sm); font-weight: 700;
    cursor: pointer; user-select: none; color: var(--color-text-ink);
  }
  .tax-exempt-row input { width: 18px; height: 18px; accent-color: var(--color-brand-persimmon); }
  .modal-close { background: var(--color-field-mist); border: none; width: 40px; height: 40px; border-radius: 12px; font-size: var(--text-lg); cursor: pointer; display: flex; align-items: center; justify-content: center; font-family: inherit; color: var(--color-text-ink); transition: all 0.15s; }
  .modal-close:hover { background: var(--color-error-bg); color: var(--color-error-fg); }
  .modal-form { margin-bottom: var(--space-lg); }
  .modal-footer { display: flex; justify-content: flex-end; gap: 10px; }
  .alert-error { background: var(--color-error-bg); border: 1px solid #fecaca; color: var(--color-error-fg); padding: 12px var(--space-md); border-radius: var(--radius-bento-sm); font-size: var(--text-sm); font-weight: 700; }
  .page-form { display: flex; flex-direction: column; gap: var(--space-lg); }
  .field { display: flex; flex-direction: column; gap: 6px; }
  .field label { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.06em; }
  .field input, .field select { background: var(--color-field-mist); border: 2px solid transparent; padding: 14px 18px; border-radius: 16px; font-family: inherit; font-size: var(--text-base); font-weight: 700; color: var(--color-text-ink); outline: none; transition: border-color 0.15s, background 0.15s; min-height: 48px; width: 100%; box-sizing: border-box; }
  .field input:focus, .field select:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .input-group { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-md); }

  .lines-section { display: flex; flex-direction: column; gap: var(--space-sm); }
  .menu-from-section { padding-bottom: var(--space-md); margin-bottom: var(--space-md); border-bottom: 1px dashed var(--color-stroke-sand); }
  .menu-order-panel { display: flex; flex-direction: column; gap: var(--space-md); }
  .menu-order-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .menu-order-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    padding: 10px 12px;
    background: var(--color-field-mist);
    border-radius: 12px;
    border: 1px solid var(--color-stroke-sand);
  }
  .menu-order-select { flex: 1 1 160px; min-width: 140px; max-width: 280px; }
  .menu-qty-label {
    display: inline-flex;
    flex-direction: column;
    gap: 4px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--color-text-pebble);
  }
  .menu-qty-input {
    width: 88px;
    padding: 8px 10px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 8px;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 700;
    background: var(--color-surface-pure);
  }
  .menu-warn {
    padding: 10px 12px;
    border-radius: var(--radius-bento-sm);
    background: var(--color-warning-bg);
    color: var(--color-warning-fg);
    font-size: var(--text-xs);
    font-weight: 700;
    line-height: 1.4;
  }
  .menu-warn p { margin: 0 0 4px; }
  .menu-explosion-card {
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
    padding: var(--space-sm) var(--space-md);
  }
  .menu-explosion-card--compact { margin-top: var(--space-xs); }
  .menu-explosion-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: var(--space-sm);
    font-size: var(--text-sm);
  }
  .menu-explosion-meta {
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .menu-bom-table { margin-top: 0; }
  .menu-merged-wrap { margin-top: var(--space-md); }
  .menu-merged-wrap .section-label { display: block; margin-bottom: var(--space-sm); }
  .section-label { font-size: var(--text-xs); font-weight: 900; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.1em; }
  .line-search-wrap { position: relative; }
  .line-search-wrap input { width: 100%; background: var(--color-field-mist); border: 2px solid transparent; padding: 12px 18px; border-radius: 16px; font-family: inherit; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink); outline: none; transition: border-color 0.15s; box-sizing: border-box; }
  .line-search-wrap input:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .line-dropdown { position: absolute; top: 100%; left: 0; right: 0; z-index: 10; list-style: none; margin: 4px 0 0; padding: 0; background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-sm); max-height: 200px; overflow-y: auto; box-shadow: var(--shadow-organic); }
  .line-dropdown li button { width: 100%; text-align: left; display: flex; justify-content: space-between; align-items: center; padding: 10px var(--space-md); border: none; background: none; cursor: pointer; transition: background 0.12s; font-family: inherit; font-size: var(--text-sm); font-weight: 700; }
  .line-dropdown li button:hover { background: var(--color-field-mist); }
  .ld-meta { font-size: var(--text-xs); color: var(--color-text-pebble); }
  .lines-table-head {
    display: grid;
    grid-template-columns: minmax(0, 1.2fr) minmax(96px, 1fr) 56px 52px 68px 64px 36px 28px;
    gap: 6px;
    align-items: center;
    padding: 0 8px 4px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--color-text-pebble);
  }
  .lines-list { display: flex; flex-direction: column; gap: 6px; }
  .line-row {
    display: grid;
    grid-template-columns: minmax(0, 1.2fr) minmax(96px, 1fr) 56px 52px 68px 64px 36px 28px;
    gap: 6px;
    align-items: center;
    padding: 10px 10px;
    background: var(--color-field-mist);
    border-radius: 12px;
  }
  .lr-supplier-select {
    width: 100%;
    min-width: 0;
    padding: 8px 6px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 8px;
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 700;
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
  }
  .lr-name { font-weight: 700; font-size: var(--text-xs); min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .lr-qty { width: 100%; text-align: center; padding: 8px 4px; border: 1px solid var(--color-stroke-sand); border-radius: 8px; font-family: inherit; font-size: var(--text-xs); font-weight: 700; background: var(--color-surface-pure); box-sizing: border-box; }
  .lr-unit-ro { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-align: center; }
  .lr-cost { width: 100%; text-align: center; padding: 8px 4px; border: 1px solid var(--color-stroke-sand); border-radius: 8px; font-family: inherit; font-size: var(--text-xs); font-weight: 700; background: var(--color-surface-pure); box-sizing: border-box; }
  .lr-line-total { font-weight: 800; font-variant-numeric: tabular-nums; font-size: var(--text-xs); text-align: right; color: var(--color-text-ink); }
  .lr-tax { display: flex; justify-content: center; align-items: center; margin: 0; }
  .lr-tax input { width: 16px; height: 16px; accent-color: var(--color-brand-persimmon); }
  .lr-remove { background: none; border: none; cursor: pointer; font-size: var(--text-lg); color: var(--color-text-pebble); transition: color 0.15s; padding: 4px; line-height: 1; }
  .lr-remove:hover { color: var(--color-error-fg); }
  .lines-empty { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; margin: 0; text-align: center; padding: var(--space-md); }

  .field-hint-sub { display: block; font-size: 11px; font-weight: 600; color: var(--color-text-pebble); margin-top: 4px; line-height: 1.35; }
  .field-hint--delivery { color: #b45309; font-weight: 700; font-size: 11px; margin-top: 4px; line-height: 1.35; }
  .po-total-bar { margin-top: var(--space-md); padding: 14px 16px; border-radius: 14px; background: var(--color-field-mist); border: 1px solid var(--color-stroke-sand); }
  .po-total-stack { display: flex; flex-direction: column; gap: 6px; }
  .po-total-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
  .po-total-row--grand { padding-top: 6px; margin-top: 4px; border-top: 1px dashed var(--color-stroke-sand); }
  .po-total-label { font-size: var(--text-xs); font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); }
  .po-total-value { font-size: var(--text-xl); font-weight: 900; font-variant-numeric: tabular-nums; color: var(--color-text-ink); }
  .po-total-value--sm { font-size: var(--text-lg); font-weight: 800; }
  .mov-badge { margin-top: 10px; display: inline-flex; align-items: center; gap: 8px; padding: 8px 12px; border-radius: 10px; background: #fef3c7; color: #92400e; font-size: 12px; font-weight: 800; border: 1px solid #fbbf24; }
  .mov-ico {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: var(--color-status-terracotta, #d97706);
    vertical-align: middle;
  }

  .sk-root { padding: var(--space-md) 0; }
  .sk { background: var(--color-field-mist); border-radius: var(--radius-bento-sm); animation: sk-shimmer 1.8s ease-in-out infinite; }
  .sk-card { border-radius: var(--radius-bento-md); }
  @keyframes sk-shimmer { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

  .ordered-modal-card { max-width: 720px; width: calc(100vw - 48px); }
  .supplier-modal-card,
  .email-receipt-card { max-width: 480px; width: calc(100vw - 48px); }
  .supplier-modal-body { padding: 0 var(--space-lg) var(--space-md); }
  .supplier-modal-label { display: block; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-pebble); margin-bottom: 8px; }
  .supplier-modal-select { width: 100%; max-width: 100%; box-sizing: border-box; }
  .supplier-modal-hint { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; margin: 12px 0 0; line-height: 1.45; }
  .supplier-modal-link {
    display: inline;
    margin: 0;
    padding: 0;
    border: none;
    background: none;
    font: inherit;
    font-weight: 800;
    color: var(--color-brand-persimmon);
    cursor: pointer;
    text-decoration: underline;
    text-underline-offset: 2px;
  }
  .supplier-modal-link:hover { color: var(--color-text-ink); }
  .supplier-modal-err { margin-top: 12px; }
  .email-receipt-body { padding: 0 var(--space-lg) var(--space-md); }
  .email-receipt-msg { font-size: var(--text-sm); font-weight: 600; color: var(--color-text-ink); margin: 0 0 var(--space-md); line-height: 1.45; }
  .email-receipt-dl { margin: 0; display: flex; flex-direction: column; gap: 12px; }
  .email-receipt-dl > div { margin: 0; }
  .email-receipt-dl dt {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--color-text-pebble);
    margin: 0 0 4px;
  }
  .email-receipt-dl dd { margin: 0; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink); word-break: break-word; }
  .ordered-modal-body { padding: 0 var(--space-lg) var(--space-md); max-height: min(60vh, 420px); overflow: auto; }
  .ordered-lines-wrap { margin: 0; }
  .ordered-lines-table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  .ordered-lines-table th {
    text-align: left;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--color-text-pebble);
    padding: 8px 10px;
    border-bottom: 2px solid var(--color-stroke-sand);
  }
  .ordered-lines-table th.td-num,
  .ordered-lines-table td.td-num { text-align: right; }
  .ordered-lines-table td { padding: 10px; border-bottom: 1px solid var(--color-stroke-sand); font-weight: 600; }

  @media (max-width: 768px) {
    .hero { padding: var(--space-lg); flex-direction: column; align-items: flex-start; }
    .toolbar-row { flex-direction: column; align-items: stretch; }
    .filter-tabs { flex-wrap: wrap; }
    .input-group { grid-template-columns: 1fr; }
    .lines-table-head { display: none; }
    .line-row {
      grid-template-columns: 1fr 1fr;
      grid-template-areas:
        'name name'
        'sup sup'
        'qty unit'
        'cost line'
        'tax rm';
    }
    .line-row .lr-name { grid-area: name; }
    .line-row .lr-supplier-select { grid-area: sup; }
    .line-row .lr-qty { grid-area: qty; }
    .line-row .lr-unit-ro { grid-area: unit; }
    .line-row .lr-cost { grid-area: cost; }
    .line-row .lr-line-total { grid-area: line; text-align: left; }
    .line-row .lr-tax { grid-area: tax; }
    .line-row .lr-remove { grid-area: rm; justify-self: end; }
  }
</style>
