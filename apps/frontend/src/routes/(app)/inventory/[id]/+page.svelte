<script lang="ts">
  import { fade, fly, slide } from 'svelte/transition';
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import { inventoryService } from '$lib/services/inventory.service';
  import LabelPrintPanel from '$lib/components/inventory/LabelPrintPanel.svelte';
  import { activeBranch, branches } from '$lib/stores/branch.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { InventoryItem, StockMovement, InventoryLot } from '$lib/types';

  let itemId = '';
  let item: InventoryItem | null = null;
  let movements: StockMovement[] = [];
  let movPage = 1;
  let movLastPage = 1;
  let movLoading = false;
  let isLoading = true;
  let activeTab: 'overview' | 'movements' | 'batches' = 'overview';
  let showItemSettings = false;

  /* ── Batch state ── */
  let lots: InventoryLot[] = [];
  let lotsLoading = false;
  let lotsLoaded = false;
  let activeLot: InventoryLot | null = null;
  let lotMovements: StockMovement[] = [];
  let lotMovPage = 1;
  let lotMovLastPage = 1;
  let lotMovLoading = false;
  let lotDetailTab: 'overview' | 'settings' | 'movements' | 'labels' = 'overview';

  let showAddLot = false;
  let addLotForm = { quantity: 0, batch_number: '', received_at: '', prep_date: '', best_before_date: '', note: '' };
  let addingLot = false;
  let addLotMsg = '';

  let editLotForm = { batch_number: '', received_at: '', prep_date: '', best_before_date: '', is_active: true };
  let savingLot = false;
  let saveLotMsg = '';

  /* ── Quick actions ── */
  let adjustDelta = 0;
  let adjustNote = '';
  let adjusting = false;
  let restockQty = 0;
  let restockNote = '';
  let restockBatch = '';
  let restockBestBefore = '';
  let restockPrepDate = '';
  /** Empty = create a new batch; otherwise add quantity to that lot. */
  let restockLotId = '';
  /** Empty = adjust whole item; otherwise adjust that batch only. */
  let adjustLotId = '';
  let restocking = false;

  /* ── Settings form ── */
  let settingsForm = {
    low_stock_threshold: 0,
    reorder_point: 0,
    yield_percentage: 100,
    portion_size: 0,
    portion_unit: '',
    best_before_date: '',
    prep_date: '',
    batch_number: '',
    unit: '',
  };
  let saving = false;
  let saveMsg = '';

  /* ── Helpers ── */
  function errMsg(e: unknown): string {
    if (e && typeof e === 'object' && 'body' in e) {
      const b = (e as { body?: { message?: string } }).body;
      if (b?.message && typeof b.message === 'string') return b.message;
    }
    return e instanceof Error ? e.message : 'Request failed.';
  }

  function emptyDateToNull(v: string): string | null {
    return v === '' ? null : v;
  }

  function toDateInputValue(v: string | null | undefined): string {
    if (v == null || v === '') return '';
    const s = v.trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(s)) return s;
    const d = new Date(s);
    if (Number.isNaN(d.getTime())) return '';
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  }

  function formatDisplayDate(v: string | null | undefined): string {
    if (v == null || v === '') return '—';
    const d = new Date(v);
    if (Number.isNaN(d.getTime())) return '—';
    return d.toLocaleDateString(undefined, { dateStyle: 'medium' });
  }

  function daysUntil(dateStr: string | null | undefined): number | null {
    if (!dateStr) return null;
    const diff = new Date(dateStr).getTime() - Date.now();
    return Math.ceil(diff / (1000 * 60 * 60 * 24));
  }

  function expiryInfo(lot: InventoryLot): { label: string; cls: string } {
    const d = daysUntil(lot.best_before_date);
    if (!lot.is_active) return { label: 'Depleted', cls: 'status-depleted' };
    if (d === null) return { label: 'No expiry', cls: 'status-ok' };
    if (d < 0) return { label: 'Expired', cls: 'status-expired' };
    if (d === 0) return { label: 'Expires today', cls: 'status-urgent' };
    if (d <= 3) return { label: `${d}d left`, cls: 'status-urgent' };
    if (d <= 7) return { label: `${d}d left`, cls: 'status-warn' };
    return { label: `${d}d left`, cls: 'status-ok' };
  }

  function syncSettingsFromItem(it: InventoryItem) {
    settingsForm = {
      low_stock_threshold: it.low_stock_threshold ?? 0,
      reorder_point: it.reorder_point ?? 0,
      yield_percentage: it.yield_percentage ?? 100,
      portion_size: it.portion_size ?? 0,
      portion_unit: it.portion_unit ?? '',
      best_before_date: toDateInputValue(it.best_before_date),
      prep_date: toDateInputValue(it.prep_date),
      batch_number: it.batch_number ?? '',
      unit: it.unit ?? '',
    };
  }

  function buildUpdatePayload(): Parameters<typeof inventoryService.update>[1] {
    return {
      low_stock_threshold: settingsForm.low_stock_threshold,
      reorder_point: settingsForm.reorder_point,
      yield_percentage: settingsForm.yield_percentage,
      portion_size: settingsForm.portion_size,
      portion_unit: settingsForm.portion_unit?.trim() || null,
      best_before_date: emptyDateToNull(settingsForm.best_before_date),
      prep_date: emptyDateToNull(settingsForm.prep_date),
      batch_number: settingsForm.batch_number?.trim() || null,
      unit: settingsForm.unit,
    };
  }

  const UNIT_OPTIONS = ['pcs', 'kg', 'g', 'litre', 'ml', 'box', 'bottle', 'can', 'tray', 'portion'];
  $: unitSelectOptions = (() => {
    const u = settingsForm.unit?.trim() || '';
    const set = new Set(UNIT_OPTIONS);
    if (u) set.add(u);
    return [...set];
  })();

  /* ── Routing ── */
  $: {
    const pid = $page.params.id ?? '';
    if (pid !== itemId) {
      itemId = pid;
      activeTab = 'overview';
      lotsLoaded = false;
      activeLot = null;
      if (pid) void loadItem();
      else { item = null; isLoading = false; }
    }
  }

  /* ── Data loaders ── */
  async function loadItem() {
    if (!itemId) return;
    isLoading = true;
    movPage = 1;
    try {
      const res = await inventoryService.getById(itemId);
      item = res.data;
      syncSettingsFromItem(item);
      await loadMovements();
    } catch (e) {
      console.error(e);
      item = null;
    } finally {
      isLoading = false;
    }
  }

  async function loadMovements() {
    movLoading = true;
    try {
      const res = await inventoryService.getMovements(itemId, movPage);
      movements = res.data ?? [];
      movPage = res.current_page;
      movLastPage = res.last_page;
    } catch (e) {
      console.error(e);
    } finally {
      movLoading = false;
    }
  }

  async function loadLots() {
    if (!itemId) return;
    lotsLoading = true;
    try {
      const res = await inventoryService.getLots(itemId);
      lots = res.data ?? [];
      lotsLoaded = true;
    } catch (e) {
      console.error(e);
    } finally {
      lotsLoading = false;
    }
  }

  $: if (activeTab === 'batches' && !lotsLoaded) {
    void loadLots();
  }

  /* ── Batch detail ── */
  async function openLotDetail(lot: InventoryLot) {
    activeLot = lot;
    lotDetailTab = 'overview';
    restockLotId = lot.id;
    adjustLotId = lot.id;
    editLotForm = {
      batch_number: lot.batch_number ?? '',
      received_at: toDateInputValue(lot.received_at),
      prep_date: toDateInputValue(lot.prep_date ?? ''),
      best_before_date: toDateInputValue(lot.best_before_date ?? ''),
      is_active: lot.is_active,
    };
    saveLotMsg = '';
    lotMovPage = 1;
    lotMovements = [];
  }

  function closeLotDetail() {
    activeLot = null;
    restockLotId = '';
    adjustLotId = '';
  }

  async function loadLotMovements() {
    if (!activeLot) return;
    lotMovLoading = true;
    try {
      const res = await inventoryService.getLotMovements(itemId, activeLot.id, lotMovPage);
      lotMovements = res.data ?? [];
      lotMovPage = res.current_page;
      lotMovLastPage = res.last_page;
    } catch (e) {
      console.error(e);
    } finally {
      lotMovLoading = false;
    }
  }

  async function handleSaveLot() {
    if (!activeLot) return;
    savingLot = true;
    saveLotMsg = '';
    try {
      const res = await inventoryService.updateLot(itemId, activeLot.id, {
        batch_number: editLotForm.batch_number || null,
        received_at: editLotForm.received_at || undefined,
        prep_date: editLotForm.prep_date || null,
        best_before_date: editLotForm.best_before_date || null,
        is_active: editLotForm.is_active,
      });
      activeLot = res.data;
      lots = lots.map(l => l.id === activeLot!.id ? activeLot! : l);
      saveLotMsg = 'Saved.';
      setTimeout(() => (saveLotMsg = ''), 2500);
    } catch (e) {
      saveLotMsg = errMsg(e);
    } finally {
      savingLot = false;
    }
  }

  /* ── Add lot ── */
  async function handleAddLot() {
    if (addLotForm.quantity <= 0) { addLotMsg = 'Quantity must be positive.'; return; }
    addingLot = true;
    addLotMsg = '';
    try {
      await inventoryService.createLot(itemId, {
        quantity: addLotForm.quantity,
        batch_number: addLotForm.batch_number || undefined,
        received_at: addLotForm.received_at || undefined,
        prep_date: addLotForm.prep_date || undefined,
        best_before_date: addLotForm.best_before_date || undefined,
        note: addLotForm.note || undefined,
      });
      showAddLot = false;
      addLotForm = { quantity: 0, batch_number: '', received_at: '', prep_date: '', best_before_date: '', note: '' };
      await Promise.all([loadItem(), loadLots()]);
    } catch (e) {
      addLotMsg = errMsg(e);
    } finally {
      addingLot = false;
    }
  }

  /* ── Stock actions ── */
  async function handleAdjust() {
    if (adjustDelta === 0) return;
    adjusting = true;
    try {
      await inventoryService.adjust(
        itemId,
        adjustDelta,
        adjustNote || undefined,
        adjustLotId.trim() ? adjustLotId : undefined,
      );
      adjustDelta = 0;
      adjustNote = '';
      lotsLoaded = false;
      await Promise.all([loadItem(), loadLots()]);
    } catch (e) {
      alert(errMsg(e));
    } finally {
      adjusting = false;
    }
  }

  async function handleRestock() {
    if (restockQty <= 0) return;
    restocking = true;
    try {
      if (restockLotId.trim()) {
        await inventoryService.restock(itemId, restockQty, restockNote || undefined, {
          lot_id: restockLotId.trim(),
        });
      } else {
        await inventoryService.restock(itemId, restockQty, restockNote || undefined, {
          batch_number: restockBatch || undefined,
          best_before_date: restockBestBefore || undefined,
          prep_date: restockPrepDate || undefined,
        });
      }
      restockQty = 0;
      restockNote = '';
      restockBatch = '';
      restockBestBefore = '';
      restockPrepDate = '';
      lotsLoaded = false;
      await Promise.all([loadItem(), loadLots()]);
    } catch (e) {
      alert(errMsg(e));
    } finally {
      restocking = false;
    }
  }

  async function handleSaveSettings() {
    saving = true;
    saveMsg = '';
    try {
      const res = await inventoryService.update(itemId, buildUpdatePayload());
      item = res.data;
      syncSettingsFromItem(item);
      saveMsg = 'Saved.';
      setTimeout(() => (saveMsg = ''), 2500);
    } catch (e) {
      saveMsg = errMsg(e);
    } finally {
      saving = false;
    }
  }

  /* ── Display helpers ── */
  function movType(t: string): string {
    const map: Record<string, string> = {
      initial_balance: 'Initial',
      restock: 'Restock',
      sale: 'Sale',
      void: 'Void',
      manual_adjustment: 'Adjust',
      waste: 'Waste',
    };
    return map[t] ?? t;
  }

  function movTypeClass(t: string): string {
    if (t === 'initial_balance') return 'tag-initial';
    if (t === 'restock') return 'tag-restock';
    if (t === 'waste') return 'tag-waste';
    if (t === 'sale') return 'tag-sale';
    if (t === 'void') return 'tag-void';
    return 'tag-adjust';
  }

  $: branchLabel = (() => {
    if (!item) return '';
    return $branches.find(b => b.id === item!.branch_id)?.name ?? item!.branch_id;
  })();

  $: itemTitleName = item?.display_name?.trim() || item?.menu_item?.name || item?.catalog_item?.name || 'Item';
  $: sourceKind = item?.menu_item_id ? 'menu' : item?.catalog_item_id ? 'catalog' : null;
  $: headerImg = item?.menu_item?.image_path || item?.catalog_item?.image_path || '';

  $: stockStatus = (() => {
    if (!item) return { label: '', cls: '' };
    if (item.quantity <= 0) return { label: 'Out of Stock', cls: 'st-oos' };
    if (item.low_stock_threshold != null && item.low_stock_threshold > 0 && item.quantity <= item.low_stock_threshold)
      return { label: 'Low Stock', cls: 'st-low' };
    return { label: 'In Stock', cls: 'st-ok' };
  })();

  $: activeLots = lots.filter(l => l.is_active && Number(l.quantity) > 0);
  $: lotsByFefo = [...lots].sort((a, b) => {
    if (!a.best_before_date && !b.best_before_date) return 0;
    if (!a.best_before_date) return 1;
    if (!b.best_before_date) return -1;
    return new Date(a.best_before_date).getTime() - new Date(b.best_before_date).getTime();
  });
</script>

<svelte:head>
  <title>{item ? itemTitleName : 'Item'} — Inventory | DigiDining</title>
</svelte:head>

<div class="page-viewport inv-detail-viewport">
  <button type="button" class="nav-back" aria-label="Back" on:click={() => goto('/inventory')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area inv-detail-scroll">
    {#if isLoading}
      <div class="sk-root" in:fade>
        <div class="sk" style="height:120px;border-radius:20px;"></div>
        <div class="sk" style="height:44px;width:340px;border-radius:12px;margin-top:16px;"></div>
        <div class="sk" style="height:260px;border-radius:20px;margin-top:8px;"></div>
      </div>

    {:else if !item}
      <div class="empty-state" in:fly={{ y: 15, duration: 300 }}>
        <p>Item not found.</p>
        <button type="button" class="btn-primary" on:click={() => goto('/inventory')}>Back to Inventory</button>
      </div>

    {:else}
      <!-- ═══ HEADER ═══ -->
      <section class="inv-header-wrap" aria-labelledby="inv-item-title" in:fly={{ y: 20, duration: 400 }}>
        <div class="header-card inv-header-card">
          <div class="hc-top">
            <div class="hc-identity">
              {#if headerImg}
                <img src={headerImg} alt="" class="hc-avatar" />
              {:else}
                <div class="hc-avatar hc-avatar--placeholder" aria-hidden="true">
                  <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/>
                  </svg>
                </div>
              {/if}
              <div class="hc-meta">
                <div class="hc-kicker">
                  <span class="kicker-sku">{item.catalog_item?.sku ?? item.menu_item?.sku ?? 'No SKU'}</span>
                  {#if sourceKind === 'menu'}
                    <span class="pill pill--menu">Menu Item</span>
                  {:else if sourceKind === 'catalog'}
                    <span class="pill pill--catalog">Catalog</span>
                  {/if}
                </div>
                <h1 class="hc-name" id="inv-item-title">{itemTitleName}</h1>
                <p class="hc-branch">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/></svg>
                  {branchLabel || item.branch_id}
                  {#if item.catalog_item?.storage_location?.trim()}
                    <span class="hc-sep">·</span>
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
                    {item.catalog_item.storage_location.trim()}
                  {/if}
                </p>
              </div>
            </div>
            <div class="hc-status-block">
              <p class="hc-status-label">On hand</p>
              <div class="hc-qty" class:qty-oos={item.quantity <= 0} class:qty-low={stockStatus.cls === 'st-low'}>
                {Number(item.quantity).toFixed(3)}
                <span class="hc-unit">{item.unit}</span>
              </div>
              <span class="st-badge {stockStatus.cls}">{stockStatus.label}</span>
            </div>
          </div>

        <div class="hc-stats">
          <div class="hc-stat">
            <span class="hc-stat-icon">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/></svg>
            </span>
            <span class="hc-stat-val">{activeLots.length || lots.length}</span>
            <span class="hc-stat-lbl">Active Batches</span>
          </div>
          <div class="hc-stat-sep"></div>
          <div class="hc-stat">
            <span class="hc-stat-icon">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
            </span>
            <span class="hc-stat-val">{item.low_stock_threshold ?? '—'}</span>
            <span class="hc-stat-lbl">Low Stock Alert</span>
          </div>
          <div class="hc-stat-sep"></div>
          <div class="hc-stat">
            <span class="hc-stat-icon">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
            </span>
            <span class="hc-stat-val">{item.last_restocked_at ? new Date(item.last_restocked_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : '—'}</span>
            <span class="hc-stat-lbl">Last Restocked</span>
          </div>
          <div class="hc-stat-sep"></div>
          <div class="hc-stat">
            <span class="hc-stat-icon">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/></svg>
            </span>
            <span class="hc-stat-val">{item.reorder_point ?? '—'}</span>
            <span class="hc-stat-lbl">Reorder Point</span>
          </div>
        </div>
        </div>
      </section>

      <!-- ═══ TABS ═══ -->
      <div class="tabs" role="tablist" aria-label="Inventory item" in:fly={{ y: 10, duration: 300, delay: 60 }}>
        {#each [['overview', 'Overview'], ['movements', 'Movements'], ['batches', 'Batches']] as [t, label] (t)}
          <button
            type="button"
            role="tab"
            class:active={activeTab === t}
            aria-selected={activeTab === t}
            on:click={() => (activeTab = t as typeof activeTab)}
          >
            {label}
          </button>
        {/each}
      </div>

      <!-- ═══ OVERVIEW ═══ -->
      {#if activeTab === 'overview'}
        <div class="tab-content" in:fade={{ duration: 180 }}>
          <p class="tab-lead">
            Product snapshot for this stock line. Use <strong>Batches</strong> to receive stock, correct quantities, and open each batch’s label and history.
          </p>

          <div class="product-grid">
            <div class="product-card">
              <h3 class="pc-title">Details</h3>
              <dl class="pc-dl">
                <div><dt>Unit of measure</dt><dd>{item.unit}</dd></div>
                <div><dt>On hand</dt><dd>{Number(item.quantity).toFixed(3)} {item.unit}</dd></div>
                {#if item.menu_item?.category?.name}
                  <div><dt>Menu category</dt><dd>{item.menu_item.category.name}</dd></div>
                {/if}
                {#if item.catalog_item?.category}
                  <div><dt>Catalog category</dt><dd>{item.catalog_item.category}</dd></div>
                {/if}
                {#if item.catalog_item?.item_type}
                  <div><dt>Item type</dt><dd>{item.catalog_item.item_type}</dd></div>
                {/if}
                {#if item.catalog_item?.description?.trim()}
                  <div class="pc-span"><dt>Description</dt><dd>{item.catalog_item.description.trim()}</dd></div>
                {/if}
                {#if item.catalog_item?.purchase_unit || item.catalog_item?.usage_unit}
                  <div><dt>Units</dt><dd>
                    {#if item.catalog_item?.purchase_unit}Purchase: {item.catalog_item.purchase_unit}{/if}
                    {#if item.catalog_item?.purchase_unit && item.catalog_item?.usage_unit} · {/if}
                    {#if item.catalog_item?.usage_unit}Usage: {item.catalog_item.usage_unit}{/if}
                  </dd></div>
                {/if}
                {#if item.catalog_item?.cost_per_purchase_unit != null}
                  <div><dt>Cost / purchase unit</dt><dd>{$moneyDisplay.format(item.catalog_item.cost_per_purchase_unit)}</dd></div>
                {/if}
              </dl>
            </div>

            <div class="product-card">
              <h3 class="pc-title">Servings &amp; planning</h3>
              <dl class="pc-dl">
                <div><dt>Portions available</dt><dd>{item.portions_available ?? '—'}</dd></div>
                <div><dt>Yield</dt><dd>{item.yield_percentage != null ? `${item.yield_percentage}%` : '—'}</dd></div>
                <div><dt>Portion size</dt><dd>{item.portion_size ? `${item.portion_size} ${item.portion_unit ?? ''}`.trim() : '—'}</dd></div>
                <div><dt>Low stock alert</dt><dd>{item.low_stock_threshold ?? '—'}</dd></div>
                <div><dt>Reorder point</dt><dd>{item.reorder_point ?? '—'}</dd></div>
              </dl>
            </div>
          </div>

          <div class="labels-card-inline">
            <h3 class="pc-title">Item label (QR)</h3>
            <p class="labels-hint">Print a shelf label for this stock line. For batch-specific labels, open a row under <strong>Batches</strong>.</p>
            <LabelPrintPanel inventoryItemId={itemId} />
          </div>

          <div class="settings-accordion">
            <button
              type="button"
              class="settings-accordion-btn"
              aria-expanded={showItemSettings}
              on:click={() => (showItemSettings = !showItemSettings)}
            >
              <span>Item defaults &amp; alerts</span>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" class:rot={showItemSettings}>
                <path d="M6 9l6 6 6-6"/>
              </svg>
            </button>
            {#if showItemSettings}
              <div class="settings-accordion-body" transition:slide={{ duration: 200 }}>
                <form class="settings-card-inner" on:submit|preventDefault={handleSaveSettings}>
                  <div class="settings-section">
                    <h4 class="settings-section-title">Stock thresholds</h4>
                    <p class="settings-section-desc">Alert when on-hand quantity crosses these levels.</p>
                    <div class="form-row-3">
                      <div class="field">
                        <label for="sf-unit">Unit of measure</label>
                        <select id="sf-unit" bind:value={settingsForm.unit}>
                          {#each unitSelectOptions as u (u)}<option value={u}>{u}</option>{/each}
                        </select>
                      </div>
                      <div class="field">
                        <label for="sf-thresh">Low stock alert</label>
                        <input id="sf-thresh" type="number" step="0.001" min="0" bind:value={settingsForm.low_stock_threshold} />
                      </div>
                      <div class="field">
                        <label for="sf-reorder">Reorder point</label>
                        <input id="sf-reorder" type="number" step="0.001" min="0" bind:value={settingsForm.reorder_point} />
                      </div>
                    </div>
                  </div>
                  <div class="settings-divider"></div>
                  <div class="settings-section">
                    <h4 class="settings-section-title">Yield &amp; portions</h4>
                    <div class="form-row-3">
                      <div class="field">
                        <label for="sf-yield">Yield %</label>
                        <input id="sf-yield" type="number" step="0.01" min="0" max="100" bind:value={settingsForm.yield_percentage} />
                      </div>
                      <div class="field">
                        <label for="sf-portion-size">Portion size</label>
                        <input id="sf-portion-size" type="number" step="0.001" min="0" bind:value={settingsForm.portion_size} />
                      </div>
                      <div class="field">
                        <label for="sf-portion-unit">Portion unit</label>
                        <input id="sf-portion-unit" type="text" maxlength="20" bind:value={settingsForm.portion_unit} placeholder="g, pcs…" />
                      </div>
                    </div>
                  </div>
                  <div class="settings-divider"></div>
                  <div class="settings-section">
                    <h4 class="settings-section-title">Default label dates</h4>
                    <p class="settings-section-desc">Defaults for this item — override per batch in Batches.</p>
                    <div class="form-row-3">
                      <div class="field">
                        <label for="sf-prep">Default prep</label>
                        <input id="sf-prep" type="date" bind:value={settingsForm.prep_date} />
                      </div>
                      <div class="field">
                        <label for="sf-exp">Default best before</label>
                        <input id="sf-exp" type="date" bind:value={settingsForm.best_before_date} />
                      </div>
                      <div class="field">
                        <label for="sf-batch">Default batch #</label>
                        <input id="sf-batch" type="text" maxlength="100" bind:value={settingsForm.batch_number} />
                      </div>
                    </div>
                  </div>
                  <div class="settings-actions">
                    {#if saveMsg}
                      <span class="save-msg" class:save-msg--err={saveMsg !== 'Saved.'}>{saveMsg}</span>
                    {/if}
                    <button type="submit" class="btn-primary" disabled={saving}>{saving ? 'Saving…' : 'Save item settings'}</button>
                  </div>
                </form>
              </div>
            {/if}
          </div>

          <!-- Recent movements preview -->
          {#if movements.length > 0}
            <div class="recent-mov-card">
              <div class="rmc-header">
                <span class="rmc-title">Recent Movements</span>
                <button type="button" class="btn-link" on:click={() => (activeTab = 'movements')}>View all →</button>
              </div>
              {#each movements.slice(0, 5) as m (m.id)}
                <div class="rmc-row">
                  <span class="mov-tag {movTypeClass(m.type)}">{movType(m.type)}</span>
                  <span class="rmc-note">{m.note ?? '—'}</span>
                  <span class="rmc-delta" class:pos={m.quantity_change > 0} class:neg={m.quantity_change < 0}>
                    {m.quantity_change > 0 ? '+' : ''}{Number(m.quantity_change).toFixed(3)}
                  </span>
                  <span class="rmc-date">{new Date(m.created_at).toLocaleDateString()}</span>
                </div>
              {/each}
            </div>
          {/if}
        </div>

      <!-- ═══ MOVEMENTS ═══ -->
      {:else if activeTab === 'movements'}
        <div class="tab-content" in:fade={{ duration: 180 }}>
          <div class="section-header">
            <div>
              <h2 class="section-title">All Stock Movements</h2>
              <p class="section-desc">Every quantity change recorded for this item across all batches.</p>
            </div>
          </div>

          {#if movLoading}
            <div class="sk-root"><div class="sk" style="height:200px;border-radius:16px;"></div></div>
          {:else if movements.length === 0}
            <div class="empty-state-inner">
              <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M9 17H7A5 5 0 017 7h10a5 5 0 010 10h-2M12 12v6M9 15l3 3 3-3"/></svg>
              <p>No movements recorded yet.</p>
            </div>
          {:else}
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Date &amp; Time</th>
                    <th>Type</th>
                    <th>Change</th>
                    <th>Balance After</th>
                    <th>Batch</th>
                    <th>Note</th>
                    <th>By</th>
                  </tr>
                </thead>
                <tbody>
                  {#each movements as m (m.id)}
                    <tr in:fade={{ duration: 120 }}>
                      <td class="td-date">
                        <span class="td-date-main">{new Date(m.created_at).toLocaleDateString()}</span>
                        <span class="td-date-time">{new Date(m.created_at).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })}</span>
                      </td>
                      <td><span class="mov-tag {movTypeClass(m.type)}">{movType(m.type)}</span></td>
                      <td class="td-delta" class:pos={m.quantity_change > 0} class:neg={m.quantity_change < 0}>
                        {m.quantity_change > 0 ? '+' : ''}{Number(m.quantity_change).toFixed(3)}
                      </td>
                      <td class="td-mono">{Number(m.quantity_after).toFixed(3)}</td>
                      <td>
                        {#if m.lot_id}
                          <span class="lot-ref" title={m.lot_id}>Batch</span>
                        {:else}
                          <span class="td-muted">—</span>
                        {/if}
                      </td>
                      <td class="td-note">{m.note ?? '—'}</td>
                      <td class="td-actor">{m.actor_type === 'user' ? 'User' : m.actor_type === 'system' ? 'System' : 'Admin'}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
            {#if movLastPage > 1}
              <div class="pagination-row">
                <button type="button" class="btn-outline btn--sm" disabled={movPage <= 1}
                  on:click={() => { movPage--; void loadMovements(); }}>← Prev</button>
                <span class="pg-info">Page {movPage} of {movLastPage}</span>
                <button type="button" class="btn-outline btn--sm" disabled={movPage >= movLastPage}
                  on:click={() => { movPage++; void loadMovements(); }}>Next →</button>
              </div>
            {/if}
          {/if}
        </div>

      <!-- ═══ BATCHES ═══ -->
      {:else if activeTab === 'batches'}
        <div class="tab-content" in:fade={{ duration: 180 }}>
          <p class="tab-lead">
            Receive into an existing batch or create a new one. Adjustments can target a single batch or the whole line. Open a row for that batch’s movements, dates, and label.
          </p>

          <div class="stock-actions-panel">
            <div class="sap-card">
              <div class="sap-head">
                <span class="sap-badge sap-badge--in">Receive</span>
                <h3 class="sap-title">Restock</h3>
                <p class="sap-desc">Adds quantity in <strong>{item.unit}</strong>. Pick a batch to top it up, or create a new batch with dates below.</p>
              </div>
              <form class="sap-form" on:submit|preventDefault={handleRestock}>
                <div class="field">
                  <label for="sap-rs-lot">Batch</label>
                  <select id="sap-rs-lot" bind:value={restockLotId} class="field-select">
                    <option value="">+ New batch (enter batch # &amp; dates)</option>
                    {#each lotsByFefo as l (l.id)}
                      <option value={l.id}>
                        Add to: {l.batch_number?.trim() || `Lot ${l.id.slice(0, 8)}`} — {Number(l.quantity).toFixed(3)} {item.unit}
                      </option>
                    {/each}
                  </select>
                </div>
                <div class="form-row-2">
                  <div class="field">
                    <label for="sap-rs-qty">Quantity ({item.unit}) *</label>
                    <input id="sap-rs-qty" type="number" step="0.001" min="0.001" bind:value={restockQty} required />
                  </div>
                  {#if !restockLotId.trim()}
                    <div class="field">
                      <label for="sap-rs-batch">Batch #</label>
                      <input id="sap-rs-batch" type="text" maxlength="100" bind:value={restockBatch} placeholder="Optional" />
                    </div>
                  {:else}
                    <div class="field field--muted">
                      <span class="faux-label">Selected batch</span>
                      <p class="field-hint">Quantity is added to this batch’s balance.</p>
                    </div>
                  {/if}
                </div>
                {#if !restockLotId.trim()}
                  <div class="form-row-2">
                    <div class="field">
                      <label for="sap-rs-prep">Prep date</label>
                      <input id="sap-rs-prep" type="date" bind:value={restockPrepDate} />
                    </div>
                    <div class="field">
                      <label for="sap-rs-exp">Best before</label>
                      <input id="sap-rs-exp" type="date" bind:value={restockBestBefore} />
                    </div>
                  </div>
                {/if}
                <div class="field">
                  <label for="sap-rs-note">Note</label>
                  <input id="sap-rs-note" type="text" bind:value={restockNote} placeholder="Supplier, invoice #, delivery note…" />
                </div>
                <button type="submit" class="btn-primary w-full" disabled={restocking || restockQty <= 0}>
                  {restocking ? 'Applying…' : 'Apply restock'}
                </button>
              </form>
            </div>

            <div class="sap-card">
              <div class="sap-head">
                <span class="sap-badge sap-badge--adj">Adjust</span>
                <h3 class="sap-title">Quantity adjustment</h3>
                <p class="sap-desc">Positive or negative change in <strong>{item.unit}</strong>. Choose a batch to correct that line only, or the whole stock record.</p>
              </div>
              <form class="sap-form" on:submit|preventDefault={handleAdjust}>
                <div class="field">
                  <label for="sap-ad-lot">Apply to</label>
                  <select id="sap-ad-lot" bind:value={adjustLotId} class="field-select">
                    <option value="">Whole stock line (not tied to one batch)</option>
                    {#each lotsByFefo as l (l.id)}
                      <option value={l.id}>
                        {l.batch_number?.trim() || `Lot ${l.id.slice(0, 8)}`} — {Number(l.quantity).toFixed(3)} {item.unit}
                      </option>
                    {/each}
                  </select>
                </div>
                <div class="field">
                  <label for="sap-ad-qty">Change ({item.unit})</label>
                  <input id="sap-ad-qty" type="number" step="0.001" bind:value={adjustDelta} placeholder="+2.000 or −1.500" />
                </div>
                <div class="field">
                  <label for="sap-ad-note">Reason</label>
                  <input id="sap-ad-note" type="text" bind:value={adjustNote} placeholder="Count variance, spoilage, etc." />
                </div>
                <button type="submit" class="btn-outline w-full" disabled={adjusting || adjustDelta === 0}>
                  {adjusting ? 'Applying…' : 'Apply adjustment'}
                </button>
              </form>
            </div>
          </div>

          <div class="section-header">
            <div>
              <h2 class="section-title">All batches</h2>
              <p class="section-desc">
                FEFO pick order is by expiry. Click a row for overview, movements, batch settings, and a batch label.
              </p>
            </div>
            <button type="button" class="btn-primary btn--sm" on:click={() => { showAddLot = true; addLotMsg = ''; }}>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M12 5v14M5 12h14"/></svg>
              Add Batch
            </button>
          </div>

          {#if lotsLoading}
            <div class="sk-root">
              <div class="sk" style="height:72px;border-radius:16px;"></div>
              <div class="sk" style="height:72px;border-radius:16px;"></div>
              <div class="sk" style="height:72px;border-radius:16px;"></div>
            </div>
          {:else if lotsByFefo.length === 0}
            <div class="empty-state-inner">
              <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/></svg>
              <p>No batches yet.</p>
              <p class="empty-hint">Use <strong>Restock</strong> above to create your first batch, or <strong>Add Batch</strong>.</p>
            </div>
          {:else}
            <div class="batch-table-wrap">
              <table class="batch-table table-recipes">
                <thead>
                  <tr>
                    <th class="th-order">#</th>
                    <th>Batch</th>
                    <th>Quantity</th>
                    <th>Received</th>
                    <th>Prep Date</th>
                    <th>Best Before</th>
                    <th>Status</th>
                    <th class="th-arrow"></th>
                  </tr>
                </thead>
                <tbody>
                  {#each lotsByFefo as lot, i (lot.id)}
                    {@const info = expiryInfo(lot)}
                    {@const isSelected = activeLot?.id === lot.id}
                    <tr
                      class="batch-row"
                      class:batch-row--selected={isSelected}
                      class:batch-row--depleted={!lot.is_active}
                      class:batch-row--urgent={info.cls === 'status-urgent'}
                      on:click={() => activeLot?.id === lot.id ? closeLotDetail() : openLotDetail(lot)}
                      role="button"
                      tabindex="0"
                      aria-expanded={isSelected}
                      on:keydown={(e) => (e.key === 'Enter' || e.key === ' ') && (activeLot?.id === lot.id ? closeLotDetail() : openLotDetail(lot))}
                    >
                      <td class="td-order">
                        {#if lot.is_active && Number(lot.quantity) > 0}
                          <span class="fefo-num">{activeLots.findIndex(l => l.id === lot.id) + 1 || '—'}</span>
                        {:else}
                          <span class="fefo-num fefo-num--dim">—</span>
                        {/if}
                      </td>
                      <td class="td-batch-id">
                        <span class="batch-name">{lot.batch_number || 'Batch ' + lot.id.slice(0, 6)}</span>
                        <span class="batch-id-sub">ID: {lot.id.slice(0, 8)}…</span>
                      </td>
                      <td class="td-qty-cell">
                        <span class="qty-big">{Number(lot.quantity).toFixed(3)}</span>
                        <span class="qty-unit">{item.unit}</span>
                      </td>
                      <td class="td-date-cell">{formatDisplayDate(lot.received_at)}</td>
                      <td class="td-date-cell">{formatDisplayDate(lot.prep_date)}</td>
                      <td class="td-date-cell">{formatDisplayDate(lot.best_before_date)}</td>
                      <td><span class="expiry-badge {info.cls}">{info.label}</span></td>
                      <td class="td-arrow-cell">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                          class="row-arrow" class:row-arrow--open={isSelected}>
                          <path d="M6 9l6 6 6-6"/>
                        </svg>
                      </td>
                    </tr>

                    <!-- Inline detail panel -->
                    {#if isSelected && activeLot}
                      <tr class="detail-row">
                        <td colspan="8" class="detail-cell">
                          <div class="detail-panel" transition:slide={{ duration: 250 }}>
                            <!-- Detail tabs -->
                            <div class="detail-tabs">
                              <button type="button" class:active={lotDetailTab === 'overview'}
                                on:click={() => (lotDetailTab = 'overview')}>Overview</button>
                              <button type="button" class:active={lotDetailTab === 'movements'}
                                on:click={() => { lotDetailTab = 'movements'; void loadLotMovements(); }}>Movements</button>
                              <button type="button" class:active={lotDetailTab === 'settings'}
                                on:click={() => (lotDetailTab = 'settings')}>Settings</button>
                              <button type="button" class:active={lotDetailTab === 'labels'}
                                on:click={() => (lotDetailTab = 'labels')}>Label</button>
                            </div>

                            <!-- Overview -->
                            {#if lotDetailTab === 'overview'}
                              <div class="detail-body" in:fade={{ duration: 150 }}>
                                <div class="lot-overview-grid">
                                  <div class="lot-stat">
                                    <span class="lot-stat-label">Current Qty</span>
                                    <span class="lot-stat-val">{Number(activeLot.quantity).toFixed(3)} {item.unit}</span>
                                  </div>
                                  <div class="lot-stat">
                                    <span class="lot-stat-label">Received</span>
                                    <span class="lot-stat-val">{formatDisplayDate(activeLot.received_at)}</span>
                                  </div>
                                  <div class="lot-stat">
                                    <span class="lot-stat-label">Prep Date</span>
                                    <span class="lot-stat-val">{formatDisplayDate(activeLot.prep_date)}</span>
                                  </div>
                                  <div class="lot-stat">
                                    <span class="lot-stat-label">Best Before</span>
                                    <span class="lot-stat-val">{formatDisplayDate(activeLot.best_before_date)}</span>
                                  </div>
                                  <div class="lot-stat">
                                    <span class="lot-stat-label">Batch Number</span>
                                    <span class="lot-stat-val">{activeLot.batch_number || '—'}</span>
                                  </div>
                                  <div class="lot-stat">
                                    <span class="lot-stat-label">Status</span>
                                    <span class="expiry-badge {expiryInfo(activeLot).cls}">{expiryInfo(activeLot).label}</span>
                                  </div>
                                </div>
                              </div>

                            <!-- Movements -->
                            {:else if lotDetailTab === 'movements'}
                              <div class="detail-body" in:fade={{ duration: 150 }}>
                                {#if lotMovLoading}
                                  <div class="sk-root"><div class="sk" style="height:80px;border-radius:12px;"></div></div>
                                {:else if lotMovements.length === 0}
                                  <div class="detail-empty">
                                    <p>No movements for this batch yet.</p>
                                    <button type="button" class="btn-outline btn--sm" on:click={loadLotMovements}>Refresh</button>
                                  </div>
                                {:else}
                                  <div class="table-wrap table-wrap--compact">
                                    <table class="table-recipes">
                                      <thead>
                                        <tr>
                                          <th>Date</th><th>Type</th><th>Change</th><th>Balance After</th><th>Note</th>
                                        </tr>
                                      </thead>
                                      <tbody>
                                        {#each lotMovements as m (m.id)}
                                          <tr>
                                            <td class="td-date">
                                              <span class="td-date-main">{new Date(m.created_at).toLocaleDateString()}</span>
                                              <span class="td-date-time">{new Date(m.created_at).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })}</span>
                                            </td>
                                            <td><span class="mov-tag {movTypeClass(m.type)}">{movType(m.type)}</span></td>
                                            <td class:pos={m.quantity_change > 0} class:neg={m.quantity_change < 0} class="td-delta">
                                              {m.quantity_change > 0 ? '+' : ''}{Number(m.quantity_change).toFixed(3)}
                                            </td>
                                            <td class="td-mono">{Number(m.quantity_after).toFixed(3)}</td>
                                            <td class="td-note">{m.note ?? '—'}</td>
                                          </tr>
                                        {/each}
                                      </tbody>
                                    </table>
                                  </div>
                                  {#if lotMovLastPage > 1}
                                    <div class="pagination-row">
                                      <button type="button" class="btn-outline btn--sm" disabled={lotMovPage <= 1}
                                        on:click={() => { lotMovPage--; void loadLotMovements(); }}>← Prev</button>
                                      <span class="pg-info">Page {lotMovPage} of {lotMovLastPage}</span>
                                      <button type="button" class="btn-outline btn--sm" disabled={lotMovPage >= lotMovLastPage}
                                        on:click={() => { lotMovPage++; void loadLotMovements(); }}>Next →</button>
                                    </div>
                                  {/if}
                                {/if}
                              </div>

                            <!-- Settings -->
                            {:else if lotDetailTab === 'settings'}
                              <div class="detail-body detail-body--lot-settings" in:fade={{ duration: 150 }}>
                                <form class="lot-settings-form" on:submit|preventDefault={handleSaveLot}>
                                  <div class="lot-settings-card">
                                    <p class="lot-settings-lead">
                                      Labels and dates for <strong>this batch only</strong>. Inactive batches stay in history but are ignored for FEFO picks.
                                    </p>

                                    <div class="lot-settings-section">
                                      <h4 class="lot-settings-h">Batch label</h4>
                                      <div class="field">
                                        <label for="le-batch">Batch number</label>
                                        <input id="le-batch" type="text" maxlength="100" bind:value={editLotForm.batch_number} placeholder="e.g. PO-2024-0412" />
                                      </div>
                                    </div>

                                    <div class="lot-settings-section">
                                      <h4 class="lot-settings-h">Dates</h4>
                                      <div class="lot-settings-date-grid">
                                        <div class="field">
                                          <label for="le-received">Received</label>
                                          <input id="le-received" type="date" bind:value={editLotForm.received_at} />
                                        </div>
                                        <div class="field">
                                          <label for="le-prep">Prep</label>
                                          <input id="le-prep" type="date" bind:value={editLotForm.prep_date} />
                                        </div>
                                        <div class="field">
                                          <label for="le-exp">Best before</label>
                                          <input id="le-exp" type="date" bind:value={editLotForm.best_before_date} />
                                        </div>
                                      </div>
                                    </div>

                                    <div class="lot-settings-active">
                                      <div class="lot-settings-active-copy">
                                        <span class="lot-settings-active-title">Batch status</span>
                                        <span class="lot-settings-active-hint">Turn off when this batch is fully depleted or should not be picked (FEFO).</span>
                                      </div>
                                      <label class="toggle-label lot-settings-toggle" for="le-active">
                                        <input id="le-active" type="checkbox" bind:checked={editLotForm.is_active} />
                                        <span class="lot-settings-toggle-text">{editLotForm.is_active ? 'Active' : 'Inactive'}</span>
                                      </label>
                                    </div>

                                    <div class="lot-settings-actions">
                                      {#if saveLotMsg}
                                        <span class="save-msg" class:save-msg--err={saveLotMsg !== 'Saved.'}>{saveLotMsg}</span>
                                      {/if}
                                      <button type="submit" class="btn-primary" disabled={savingLot}>{savingLot ? 'Saving…' : 'Save batch'}</button>
                                    </div>
                                  </div>
                                </form>
                              </div>

                            <!-- Label -->
                            {:else if lotDetailTab === 'labels'}
                              <div class="detail-body" in:fade={{ duration: 150 }}>
                                <LabelPrintPanel inventoryItemId={itemId} lotId={activeLot.id} />
                              </div>
                            {/if}
                          </div>
                        </td>
                      </tr>
                    {/if}
                  {/each}
                </tbody>
              </table>
            </div>
          {/if}
        </div>

      {/if}
    {/if}
  </div>
</div>

<!-- ══════════ ADD BATCH MODAL ══════════ -->
{#if showAddLot}
  <div class="modal-overlay"
    role="dialog" aria-modal="true" aria-label="Add Batch" tabindex="-1"
    in:fade={{ duration: 150 }}>
    <div class="modal-box" in:fly={{ y: 20, duration: 250 }}>
      <div class="modal-header">
        <h2 class="modal-title">Add New Batch</h2>
        <button type="button" class="modal-close" on:click={() => (showAddLot = false)} aria-label="Close">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 6L6 18M6 6l12 12"/></svg>
        </button>
      </div>
      <div class="modal-body">
        <form class="lot-form" on:submit|preventDefault={handleAddLot}>
          <div class="form-row-2">
            <div class="field">
              <label for="al-qty">Quantity *</label>
              <input id="al-qty" type="number" step="0.001" min="0.001" bind:value={addLotForm.quantity} required />
            </div>
            <div class="field">
              <label for="al-batch">Batch Number</label>
              <input id="al-batch" type="text" maxlength="100" bind:value={addLotForm.batch_number} placeholder="Optional" />
            </div>
          </div>
          <div class="form-row-3">
            <div class="field">
              <label for="al-received">Received</label>
              <input id="al-received" type="date" bind:value={addLotForm.received_at} />
            </div>
            <div class="field">
              <label for="al-prep">Prep Date</label>
              <input id="al-prep" type="date" bind:value={addLotForm.prep_date} />
            </div>
            <div class="field">
              <label for="al-exp">Best Before</label>
              <input id="al-exp" type="date" bind:value={addLotForm.best_before_date} />
            </div>
          </div>
          <div class="field">
            <label for="al-note">Note</label>
            <input id="al-note" type="text" maxlength="500" bind:value={addLotForm.note} placeholder="Optional" />
          </div>
          <div class="modal-actions">
            {#if addLotMsg}
              <span class="save-msg save-msg--err">{addLotMsg}</span>
            {/if}
            <button type="button" class="btn-outline" on:click={() => (showAddLot = false)}>Cancel</button>
            <button type="submit" class="btn-primary" disabled={addingLot}>{addingLot ? 'Adding…' : 'Add Batch'}</button>
          </div>
        </form>
      </div>
    </div>
  </div>
{/if}

<style>
  /* ─── Layout: safe space for fixed .nav-back + no horizontal clip ─── */
  :global(.inv-detail-viewport.page-viewport) {
    min-height: 100%;
    height: 100%;
  }
  .inv-detail-scroll.page-scroll-area {
    display: flex;
    flex-direction: column;
    gap: clamp(var(--space-sm), 1.2vw, var(--space-lg));
    min-width: 0;
    width: 100%;
    box-sizing: border-box;
    /* Clear fixed back button + safe area — keeps header fully visible */
    padding-top: clamp(6rem, 5rem + 4.5vw, 8.25rem);
    scroll-padding-top: clamp(6rem, 5rem + 4.5vw, 8.25rem);
    padding-bottom: calc(96px + env(safe-area-inset-bottom, 0px));
  }
  @media (max-width: 1024px) {
    .inv-detail-scroll.page-scroll-area {
      padding-left: max(var(--space-md), calc(env(safe-area-inset-left, 0px) + 4.25rem));
      padding-right: max(var(--space-md), env(safe-area-inset-right, 0px));
    }
  }
  @media (min-width: 1025px) {
    .inv-detail-scroll.page-scroll-area {
      padding-left: var(--space-2xl);
      padding-right: var(--space-2xl);
    }
  }

  .tab-content {
    display: flex;
    flex-direction: column;
    gap: var(--space-lg);
    min-height: 100%;
    animation: fadeUp 0.22s ease;
    width: 100%;
  }
  @keyframes fadeUp { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: none; } }

  /* ─── Header Card ─── */
  .inv-header-wrap {
    position: relative;
    z-index: 2;
    scroll-margin-top: 1.5rem;
    min-width: 0;
    width: 100%;
  }
  .header-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    overflow: hidden;
    box-shadow: 0 4px 28px rgba(26, 26, 26, 0.06);
    min-width: 0;
  }
  .inv-header-card {
    position: relative;
    isolation: isolate;
  }
  .inv-header-card::before {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    top: 0;
    height: 4px;
    background: linear-gradient(
      90deg,
      var(--color-brand-persimmon) 0%,
      rgba(227, 66, 52, 0.45) 45%,
      rgba(227, 66, 52, 0.12) 100%
    );
    border-radius: var(--radius-bento-lg) var(--radius-bento-lg) 0 0;
    pointer-events: none;
    z-index: 1;
  }
  .hc-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: clamp(var(--space-sm), 1.2vw, var(--space-lg));
    padding: clamp(var(--space-md), 2vw, var(--space-xl)) clamp(var(--space-md), 2vw, var(--space-xl)) var(--space-lg);
    flex-wrap: wrap;
  }
  .hc-identity {
    display: flex;
    align-items: flex-start;
    gap: var(--space-md);
    min-width: 0;
    flex: 1 1 220px;
  }
  .hc-avatar {
    width: 60px; height: 60px; border-radius: 14px;
    object-fit: cover; flex-shrink: 0;
    border: 1px solid var(--color-stroke-sand);
  }
  .hc-avatar--placeholder {
    display: flex; align-items: center; justify-content: center;
    background: var(--color-field-mist); color: rgba(26,26,26,0.3);
  }
  .hc-meta { flex: 1; min-width: 0; }
  .hc-kicker { display: flex; align-items: center; gap: 8px; margin-bottom: 4px; flex-wrap: wrap; }
  .kicker-sku {
    font-size: 11px; font-weight: 800; letter-spacing: 0.08em;
    text-transform: uppercase; color: var(--color-text-pebble);
  }
  .pill {
    display: inline-flex; align-items: center;
    padding: 2px 9px; border-radius: 999px;
    font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em;
  }
  .pill--menu { background: #ede9fe; color: #7c3aed; }
  .pill--catalog { background: var(--color-field-mist); color: var(--color-text-pebble); }
  .hc-name {
    margin: 0 0 2px; font-size: clamp(1.15rem, 1rem + 0.5vw, 1.4rem);
    font-weight: 900; color: var(--color-text-ink); letter-spacing: -0.02em;
    line-height: 1.25;
    word-break: break-word;
  }
  .hc-branch {
    display: flex; align-items: center; gap: 5px; flex-wrap: wrap;
    margin: 0; font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600;
  }
  .hc-sep { color: rgba(26,26,26,0.25); }
  .hc-status-label {
    margin: 0 0 4px;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--color-text-pebble);
    text-align: inherit;
  }
  .hc-status-block {
    text-align: right;
    flex-shrink: 0;
    min-width: min(100%, 9.5rem);
    padding: var(--space-md) var(--space-lg);
    border-radius: var(--radius-bento-md);
    background: linear-gradient(165deg, rgba(227, 66, 52, 0.07) 0%, var(--color-field-mist) 100%);
    border: 1px solid rgba(227, 66, 52, 0.14);
    box-sizing: border-box;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
  }
  .hc-qty {
    font-size: 2rem; font-weight: 900; color: var(--color-text-ink);
    line-height: 1; letter-spacing: -0.03em;
  }
  .hc-qty.qty-oos { color: var(--color-error-fg); }
  .hc-qty.qty-low { color: var(--color-warning-fg); }
  .hc-unit { font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble); margin-left: 4px; }
  .st-badge {
    display: inline-flex; align-items: center; margin-top: 6px;
    padding: 4px 12px; border-radius: 999px;
    font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.04em;
  }
  .st-ok { background: var(--color-success-bg); color: var(--color-success-fg); }
  .st-low { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .st-oos { background: var(--color-error-bg); color: var(--color-error-fg); }

  /* ─── Stat Strip ─── */
  .hc-stats {
    width: 100%;
    display: flex;
    align-items: stretch;
    border-top: 1px solid rgba(26,26,26,0.07);
    background: var(--color-field-mist);
    padding: var(--space-sm) var(--space-md) var(--space-sm) var(--space-xl);
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
    gap: 0;
    justify-content: space-evenly;
  }
  .hc-stat {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
    gap: 2px;
    padding: 12px 0;
    flex-shrink: 0;
    min-width: 5.5rem;
  }
  .hc-stat-icon { color: var(--color-text-pebble); display: flex; margin-bottom: 2px; }
  .hc-stat-val { font-size: var(--text-sm); font-weight: 900; color: var(--color-text-ink); line-height: 1.2; }
  .hc-stat-lbl {
    font-size: 10px;
    color: var(--color-text-pebble);
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    line-height: 1.3;
    max-width: 9rem;
  }
  .hc-stat-sep {
    width: 1px;
    background: rgba(26,26,26,0.1);
    align-self: stretch;
    min-height: 44px;
    margin: 10px var(--space-md) 10px 0;
    flex-shrink: 0;
  }

  /* ─── Tabs ─── */
  .tabs {
    display: flex;
    gap: 0;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
    padding: 4px;
    box-shadow: 0 2px 12px rgba(26, 26, 26, 0.04);
    min-width: 0;
  }
  .tabs button {
    padding: 10px 16px; border: none; background: transparent;
    font-size: var(--text-sm); font-weight: 700; font-family: inherit;
    color: rgba(26,26,26,0.42); cursor: pointer; white-space: nowrap;
    border-radius: calc(var(--radius-bento-md) - 4px);
    transition: color 0.18s, background 0.18s; min-height: 44px;
    flex-shrink: 0;
  }
  .tabs button:hover { color: var(--color-text-ink); background: rgba(227,66,52,0.06); }
  .tabs button.active {
    color: var(--color-brand-persimmon);
    background: rgba(227,66,52,0.1);
    font-weight: 800;
  }

  /* ─── Section header ─── */
  .section-header {
    display: flex; align-items: flex-start; justify-content: space-between;
    gap: var(--space-lg); flex-wrap: wrap;
  }
  .section-title { margin: 0 0 2px; font-size: var(--text-lg); font-weight: 900; color: var(--color-text-ink); }
  .section-desc { margin: 0; font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; line-height: 1.5; }

  /* ─── Overview action cards ─── */
  .action-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: var(--space-md); }
  .action-card {
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md); padding: var(--space-lg);
    display: flex; flex-direction: column; gap: var(--space-md);
  }
  .ac-header { display: flex; align-items: flex-start; gap: var(--space-md); }
  .ac-icon {
    width: 38px; height: 38px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
  }
  .ac-icon--green { background: #d1fae5; color: #065f46; }
  .ac-icon--blue { background: #dbeafe; color: #1d4ed8; }
  .ac-title { margin: 0 0 2px; font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); }
  .ac-desc { margin: 0; font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; line-height: 1.45; }
  .ac-form { display: flex; flex-direction: column; gap: var(--space-sm); }

  /* ─── Info snapshot ─── */
  .info-snapshot {
    border-top: 1px solid rgba(26,26,26,0.06);
    padding-top: var(--space-md);
    display: flex; flex-direction: column; gap: 6px;
  }
  .snap-row { display: flex; justify-content: space-between; align-items: center; }
  .snap-label { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }
  .snap-value { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }

  /* ─── Recent movements card ─── */
  .recent-mov-card {
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md); overflow: hidden;
  }
  .rmc-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: var(--space-md) var(--space-lg);
    border-bottom: 1px solid rgba(26,26,26,0.06);
  }
  .rmc-title { font-size: var(--text-sm); font-weight: 900; color: var(--color-text-ink); }
  .btn-link {
    background: none; border: none; padding: 0; cursor: pointer;
    font-size: var(--text-xs); font-weight: 700; color: var(--color-brand-persimmon);
    font-family: inherit;
  }
  .rmc-row {
    display: grid; grid-template-columns: auto 1fr auto auto;
    align-items: center; gap: var(--space-md);
    padding: 10px var(--space-lg);
    border-bottom: 1px solid rgba(26,26,26,0.04);
  }
  .rmc-row:last-child { border-bottom: none; }
  .rmc-note { font-size: var(--text-xs); color: var(--color-text-pebble); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .rmc-delta { font-size: var(--text-sm); font-weight: 900; font-variant-numeric: tabular-nums; }
  .rmc-date { font-size: var(--text-xs); color: var(--color-text-pebble); white-space: nowrap; }
  .rmc-delta.pos { color: var(--color-success-fg); }
  .rmc-delta.neg { color: var(--color-error-fg); }

  /* ─── Table ─── */
  .table-wrap {
    overflow-x: auto; border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md); background: var(--color-surface-pure);
  }
  .table-wrap { max-width: 100%; min-width: 0; }
  .table-wrap--compact table { font-size: var(--text-xs); }
  table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  th {
    text-align: left; padding: 10px var(--space-md);
    font-size: 10px; font-weight: 900; text-transform: uppercase;
    letter-spacing: 0.07em; color: rgba(26,26,26,0.38);
    border-bottom: 1px solid rgba(26,26,26,0.07); background: var(--color-field-mist);
    white-space: nowrap;
  }
  td { padding: 12px var(--space-md); border-bottom: 1px solid rgba(26,26,26,0.04); }
  tr:last-child td { border-bottom: none; }

  .td-date { white-space: nowrap; }
  .td-date-main { display: block; font-weight: 700; font-size: var(--text-xs); color: var(--color-text-ink); }
  .td-date-time { display: block; font-size: 10px; color: var(--color-text-pebble); margin-top: 1px; }
  .td-muted { color: var(--color-text-pebble); }
  .td-note { max-width: 180px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--text-xs); color: var(--color-text-pebble); }
  .td-actor { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }
  .td-mono { font-variant-numeric: tabular-nums; font-weight: 700; }
  .td-delta { font-weight: 900; font-variant-numeric: tabular-nums; }
  .td-delta.pos, .pos { color: var(--color-success-fg); }
  .td-delta.neg, .neg { color: var(--color-error-fg); }

  .lot-ref {
    display: inline-flex; align-items: center;
    background: #ede9fe; color: #7c3aed;
    font-size: 10px; font-weight: 900; text-transform: uppercase;
    padding: 2px 7px; border-radius: 6px; letter-spacing: 0.04em;
  }

  /* ─── Movement type tags ─── */
  .mov-tag {
    display: inline-block; padding: 3px 9px; border-radius: 8px;
    font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.04em;
    white-space: nowrap;
  }
  .tag-initial { background: #ede9fe; color: #7c3aed; }
  .tag-restock { background: #d1fae5; color: #065f46; }
  .tag-waste { background: var(--color-error-bg); color: var(--color-error-fg); }
  .tag-sale { background: #dbeafe; color: #1d4ed8; }
  .tag-void { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .tag-adjust { background: var(--color-field-mist); color: var(--color-text-pebble); }

  /* ─── Batch table ─── */
  .batch-table-wrap {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
    max-width: 100%;
    min-width: 0;
  }
  .batch-table { width: 100%; border-collapse: collapse; }
  .batch-table th,
  .batch-table td { white-space: nowrap; }
  .batch-table th { background: var(--color-field-mist); }
  .th-order, .th-arrow { width: 40px; }

  .batch-row {
    cursor: pointer; transition: background 0.15s;
  }
  .batch-row:hover td { background: rgba(227,66,52,0.03); }
  .batch-row--selected td { background: rgba(227,66,52,0.05); }
  .batch-row--depleted { opacity: 0.5; }
  .batch-row--urgent td { background: rgba(239,68,68,0.04); }
  .batch-row--urgent:hover td { background: rgba(239,68,68,0.08); }

  .td-order { text-align: center; }
  .fefo-num {
    display: inline-flex; align-items: center; justify-content: center;
    width: 24px; height: 24px; border-radius: 50%;
    background: var(--color-brand-persimmon); color: white;
    font-size: 11px; font-weight: 900;
  }
  .fefo-num--dim { background: var(--color-field-mist); color: var(--color-text-pebble); }

  .td-batch-id { vertical-align: middle; }
  .batch-name { display: block; font-weight: 800; font-size: var(--text-sm); color: var(--color-text-ink); }
  .batch-id-sub { display: block; font-size: 10px; color: var(--color-text-pebble); margin-top: 1px; }
  .td-qty-cell { white-space: nowrap; }
  .qty-big { font-size: var(--text-base); font-weight: 900; font-variant-numeric: tabular-nums; color: var(--color-text-ink); }
  .qty-unit { font-size: var(--text-xs); color: var(--color-text-pebble); margin-left: 3px; }
  .td-date-cell { font-size: var(--text-xs); color: var(--color-text-pebble); white-space: nowrap; }
  .td-arrow-cell { text-align: center; }
  .row-arrow { color: var(--color-text-pebble); transition: transform 0.2s; }
  .row-arrow--open { transform: rotate(180deg); }

  /* ─── Expiry badges ─── */
  .expiry-badge {
    display: inline-flex; align-items: center;
    padding: 3px 10px; border-radius: 999px;
    font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.04em;
    white-space: nowrap;
  }
  .status-ok { background: #d1fae5; color: #065f46; }
  .status-warn { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .status-urgent { background: var(--color-error-bg); color: var(--color-error-fg); }
  .status-expired { background: #fee2e2; color: #991b1b; }
  .status-depleted { background: var(--color-field-mist); color: var(--color-text-pebble); }

  /* ─── Batch detail panel ─── */
  .detail-row td { padding: 0; }
  .detail-cell { padding: 0 !important; border-bottom: 2px solid var(--color-brand-persimmon) !important; }
  .detail-panel {
    background: var(--color-field-mist);
    border-top: 1px solid rgba(227,66,52,0.2);
  }
  .detail-tabs {
    display: flex;
    gap: 4px;
    padding: 8px 10px;
    flex-wrap: nowrap;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
    border-bottom: 1px solid rgba(26,26,26,0.08);
    background: var(--color-surface-pure);
  }
  .detail-tabs button {
    background: rgba(26,26,26,0.04);
    border: none;
    border-radius: 10px;
    padding: 10px 14px;
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 800;
    color: rgba(26,26,26,0.5);
    cursor: pointer;
    transition: color 0.15s, background 0.15s;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    min-height: 40px;
    flex-shrink: 0;
  }
  .detail-tabs button.active {
    color: var(--color-brand-persimmon);
    background: rgba(227,66,52,0.12);
  }
  .detail-body { padding: var(--space-lg); }
  .detail-body--lot-settings {
    padding: var(--space-md);
    background: transparent;
  }

  .lot-settings-form {
    display: flex;
    flex-direction: column;
    gap: 0;
    margin: 0;
    min-width: 0;
  }
  .lot-settings-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    overflow: hidden;
    box-shadow: 0 2px 14px rgba(26, 26, 26, 0.05);
  }
  .lot-settings-lead {
    margin: 0;
    padding: var(--space-md) var(--space-lg);
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.55;
    background: var(--color-field-mist);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  .lot-settings-lead strong {
    color: var(--color-text-ink);
    font-weight: 800;
  }
  .lot-settings-section {
    padding: var(--space-lg);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  .lot-settings-section:last-of-type {
    border-bottom: none;
  }
  .lot-settings-h {
    margin: 0 0 var(--space-md);
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
  }
  .lot-settings-date-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--space-md);
  }
  .lot-settings-active {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-lg);
    flex-wrap: wrap;
    padding: var(--space-lg);
    background: linear-gradient(180deg, rgba(227, 66, 52, 0.06) 0%, var(--color-field-mist) 100%);
    border-top: 1px solid rgba(26, 26, 26, 0.06);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  .lot-settings-active-copy {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: min(100%, 280px);
  }
  .lot-settings-active-title {
    font-size: var(--text-sm);
    font-weight: 900;
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
  }
  .lot-settings-active-hint {
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.45;
  }
  .lot-settings-toggle {
    flex-shrink: 0;
    padding: 10px 14px;
    background: var(--color-surface-pure);
    border-radius: 12px;
    border: 1px solid var(--color-stroke-sand);
    margin: 0;
  }
  .lot-settings-toggle-text {
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .lot-settings-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: var(--space-md);
    padding: var(--space-md) var(--space-lg);
    background: var(--color-field-mist);
  }

  .lot-overview-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: var(--space-sm);
  }
  .lot-stat {
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: 12px; padding: 12px 14px;
  }
  .lot-stat-label { display: block; font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); margin-bottom: 4px; }
  .lot-stat-val { display: block; font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); }

  .detail-empty { text-align: center; padding: var(--space-xl); }
  .detail-empty p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0 0 var(--space-md); }

  /* ─── Settings card ─── */
  .settings-card {
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md); overflow: hidden;
  }
  .settings-section { padding: var(--space-xl); }
  .settings-section-title { margin: 0 0 4px; font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); }
  .settings-section-desc { margin: 0 0 var(--space-lg); font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; line-height: 1.5; }
  .settings-divider { height: 1px; background: rgba(26,26,26,0.06); }
  .settings-actions {
    display: flex; align-items: center; justify-content: flex-end;
    gap: var(--space-md); padding: var(--space-lg) var(--space-xl);
    border-top: 1px solid rgba(26,26,26,0.06);
    background: var(--color-field-mist);
  }

  /* ─── Labels card ─── */
  .labels-card {
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md); padding: var(--space-xl);
    display: flex; flex-direction: column; gap: var(--space-lg);
  }

  /* ─── Buttons ─── */
  .btn-primary, .btn-outline {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px 22px; border-radius: 14px; border: 2px solid transparent;
    font-family: inherit; font-size: var(--text-sm); font-weight: 800;
    cursor: pointer; transition: all 0.18s ease; min-height: 44px; white-space: nowrap;
  }
  .btn-primary { background: var(--color-brand-persimmon); color: white; border-color: var(--color-brand-persimmon); }
  .btn-primary:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 6px 20px rgba(227,66,52,0.3); }
  .btn-primary:disabled { opacity: 0.4; pointer-events: none; }
  .btn-outline { background: transparent; border-color: var(--color-stroke-sand); color: var(--color-text-ink); }
  .btn-outline:hover:not(:disabled) { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); background: rgba(227,66,52,0.04); }
  .btn-outline:disabled { opacity: 0.4; pointer-events: none; }
  .btn--sm { padding: 7px 14px; font-size: var(--text-xs); min-height: 34px; border-radius: 10px; }
  .w-full { width: 100%; }

  /* ─── Fields ─── */
  .field { display: flex; flex-direction: column; gap: 5px; }
  .field label {
    font-size: 10px; font-weight: 900; color: var(--color-text-pebble);
    text-transform: uppercase; letter-spacing: 0.07em;
  }
  .field input, .field select {
    background: var(--color-field-mist); border: 2px solid transparent;
    padding: 12px 16px; border-radius: 14px; font-family: inherit;
    font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink);
    outline: none; transition: border-color 0.15s, background 0.15s;
    min-height: 44px; width: 100%; box-sizing: border-box;
  }
  .field input:focus, .field select:focus {
    border-color: var(--color-brand-persimmon); background: var(--color-surface-pure);
  }
  .field--center { justify-content: center; }
  .toggle-label {
    display: flex; align-items: center; gap: 10px;
    font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink); cursor: pointer;
  }
  .toggle-label input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; accent-color: var(--color-brand-persimmon); }

  .form-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-sm); }
  .form-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: var(--space-sm); }
  .form-actions { display: flex; align-items: center; justify-content: flex-end; gap: var(--space-md); margin-top: var(--space-sm); }
  .save-msg { font-size: var(--text-sm); font-weight: 700; color: var(--color-success-fg); }
  .save-msg--err { color: var(--color-error-fg); }

  /* ─── Pagination ─── */
  .pagination-row {
    display: flex; align-items: center; justify-content: center;
    gap: var(--space-md); margin-top: var(--space-lg);
  }
  .pg-info { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 700; }

  /* ─── Empty states ─── */
  .empty-state {
    text-align: center; padding: 80px var(--space-2xl);
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
  }
  .empty-state p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0 0 var(--space-lg); }
  .empty-state-inner {
    display: flex; flex-direction: column; align-items: center;
    padding: 60px var(--space-2xl); color: var(--color-text-pebble);
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
  }
  .empty-state-inner svg { margin-bottom: var(--space-md); opacity: 0.4; }
  .empty-state-inner p { margin: 0; font-size: var(--text-sm); font-weight: 600; }
  .empty-hint { margin-top: 6px !important; font-size: var(--text-xs) !important; }

  /* ─── Tab lead & overview product grid ─── */
  .tab-lead {
    margin: 0 0 4px;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.55;
    max-width: 60rem;
  }
  .tab-lead strong { color: var(--color-text-ink); font-weight: 800; }

  .product-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: var(--space-md);
  }
  .product-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    padding: var(--space-lg);
    min-width: 0;
    box-shadow: 0 2px 14px rgba(26, 26, 26, 0.04);
  }
  .pc-title {
    margin: 0 0 var(--space-md);
    font-size: var(--text-sm);
    font-weight: 900;
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
  }
  .pc-dl { margin: 0; display: flex; flex-direction: column; gap: 10px; }
  .pc-dl > div { display: grid; grid-template-columns: minmax(0, 38%) 1fr; gap: var(--space-sm); align-items: start; }
  .pc-dl dt {
    margin: 0;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .pc-dl dd { margin: 0; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink); line-height: 1.45; }
  .pc-span { grid-column: 1 / -1; }
  .pc-span dd { font-weight: 600; color: rgba(26,26,26,0.82); }

  .labels-card-inline {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    padding: var(--space-lg);
    display: flex;
    flex-direction: column;
    gap: var(--space-sm);
    min-width: 0;
    overflow: visible;
    box-shadow: 0 2px 16px rgba(26, 26, 26, 0.04);
  }
  .labels-card-inline :global(.lp-root) {
    min-width: 0;
    max-width: 100%;
  }
  .labels-hint {
    margin: 0 0 var(--space-sm);
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.5;
  }
  .labels-hint strong { color: var(--color-text-ink); font-weight: 800; }

  .settings-accordion {
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
    overflow: hidden;
  }
  .settings-accordion-btn {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-md);
    padding: var(--space-md) var(--space-lg);
    border: none;
    background: var(--color-field-mist);
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 900;
    color: var(--color-text-ink);
    cursor: pointer;
    min-height: 48px;
    text-align: left;
  }
  .settings-accordion-btn svg { flex-shrink: 0; color: var(--color-text-pebble); transition: transform 0.2s; }
  .settings-accordion-btn svg.rot { transform: rotate(180deg); }
  .settings-accordion-body {
    border-top: 1px solid rgba(26,26,26,0.06);
    padding: 0;
  }
  .settings-card-inner .settings-section { padding: var(--space-lg); }
  .settings-card-inner .settings-section-title { font-size: var(--text-sm); }
  .settings-card-inner .settings-actions {
    padding: var(--space-md) var(--space-lg);
    background: var(--color-field-mist);
  }

  /* ─── Batches: restock / adjust panel ─── */
  .stock-actions-panel {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: var(--space-md);
  }
  .sap-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    overflow: hidden;
    display: flex;
    flex-direction: column;
  }
  .sap-head {
    padding: var(--space-lg);
    border-bottom: 1px solid rgba(26,26,26,0.06);
    background: linear-gradient(180deg, var(--color-field-mist) 0%, var(--color-surface-pure) 100%);
  }
  .sap-badge {
    display: inline-flex;
    align-items: center;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    margin-bottom: 8px;
  }
  .sap-badge--in { background: #d1fae5; color: #065f46; }
  .sap-badge--adj { background: #dbeafe; color: #1d4ed8; }
  .sap-title { margin: 0 0 6px; font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); letter-spacing: -0.02em; }
  .sap-desc { margin: 0; font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); line-height: 1.5; }
  .sap-desc strong { color: var(--color-text-ink); font-weight: 800; }
  .sap-form {
    padding: var(--space-lg);
    display: flex;
    flex-direction: column;
    gap: var(--space-sm);
  }
  .field--muted {
    justify-content: center;
    padding: 10px 12px;
    background: var(--color-field-mist);
    border-radius: 14px;
    border: 1px dashed rgba(26,26,26,0.1);
  }
  .faux-label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--color-text-pebble);
    margin: 0 0 4px;
  }
  .field-hint { margin: 0; font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); line-height: 1.45; }

  /* ─── Skeleton ─── */
  .sk-root { display: flex; flex-direction: column; gap: var(--space-sm); }
  .sk {
    background: var(--color-field-mist);
    animation: shimmer 1.8s ease-in-out infinite;
  }
  @keyframes shimmer { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

  /* ─── Modal ─── */
  .modal-overlay {
    position: fixed; inset: 0; z-index: 300;
    background: rgba(0,0,0,0.4);
    display: flex; align-items: center; justify-content: center;
    padding: var(--space-lg);
  }
  .modal-box {
    background: var(--color-surface-pure); border-radius: var(--radius-bento-lg);
    width: 100%; max-width: 520px; max-height: 90vh;
    display: flex; flex-direction: column;
    box-shadow: 0 24px 80px rgba(0,0,0,0.22); overflow: hidden;
  }
  .modal-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: var(--space-lg) var(--space-xl);
    border-bottom: 1px solid var(--color-stroke-sand); flex-shrink: 0;
  }
  .modal-title { margin: 0; font-size: var(--text-lg); font-weight: 900; color: var(--color-text-ink); }
  .modal-close {
    background: none; border: none; cursor: pointer;
    color: var(--color-text-pebble); padding: 4px; border-radius: 8px;
    display: flex; align-items: center; transition: color 0.15s;
  }
  .modal-close:hover { color: var(--color-error-fg); }
  .modal-body { padding: var(--space-xl); overflow-y: auto; flex: 1; }
  .lot-form { display: flex; flex-direction: column; gap: var(--space-md); }
  .modal-actions {
    display: flex; align-items: center; justify-content: flex-end;
    gap: var(--space-sm); margin-top: var(--space-sm);
  }

  /* ─── Responsive ─── */
  @media (max-width: 900px) {
    .hc-top {
      flex-direction: column;
      align-items: stretch;
      gap: var(--space-md);
    }
    .hc-identity { flex: 1 1 auto; width: 100%; }
    .hc-status-block {
      text-align: left;
      width: 100%;
      max-width: none;
      flex-direction: row;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: var(--space-md);
      padding: var(--space-md) var(--space-lg);
    }
    .hc-status-label {
      width: 100%;
      flex-basis: 100%;
      margin-bottom: 0;
      text-align: left;
    }
    .hc-qty { font-size: clamp(1.5rem, 5vw, 2rem); }
    .hc-status-block .st-badge { margin-top: 0; }
  }
  @media (max-width: 768px) {
    .hc-top { padding: var(--space-lg); }
    .hc-stats {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: var(--space-sm);
      padding: var(--space-md);
      overflow-x: visible;
      justify-content: stretch;
    }
    .hc-stat-sep { display: none; }
    .hc-stat {
      display: grid;
      grid-template-columns: auto 1fr;
      grid-template-rows: auto auto;
      align-items: center;
      column-gap: 10px;
      row-gap: 2px;
      min-width: 0;
      padding: var(--space-md);
      background: var(--color-surface-pure);
      border: 1px solid rgba(26,26,26,0.06);
      border-radius: var(--radius-bento-sm);
      flex: none;
    }
    .hc-stat-icon { grid-row: 1 / -1; margin-bottom: 0; align-self: center; }
    .hc-stat-val { grid-column: 2; }
    .hc-stat-lbl { grid-column: 2; max-width: none; font-size: 9px; }
    .action-grid { grid-template-columns: 1fr; }
    .product-grid { grid-template-columns: 1fr; gap: var(--space-sm); }
    .stock-actions-panel { grid-template-columns: 1fr; }
    .form-row-2, .form-row-3 { grid-template-columns: 1fr; }
    .lot-overview-grid { grid-template-columns: 1fr; }
    .section-header { flex-direction: column; align-items: stretch; }
    .tabs button { padding: 10px 14px; font-size: var(--text-xs); }
    .detail-tabs button { padding: 8px 12px; font-size: 10px; }
    .table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .table-wrap table { min-width: 760px; }
    .batch-table { min-width: 880px; }
    .pc-dl > div { grid-template-columns: 1fr; gap: 4px; }
    .pc-dl dt { margin-bottom: -2px; }
    .lot-settings-date-grid { grid-template-columns: 1fr; }
    .lot-settings-active {
      flex-direction: column;
      align-items: stretch;
    }
    .lot-settings-toggle { align-self: flex-start; }
  }
  @media (min-width: 769px) and (max-width: 1100px) {
    .hc-stats { padding: var(--space-sm) var(--space-lg); }
  }
  @media (max-width: 560px) {
    :global(.inv-detail-viewport .nav-back) {
      top: 14px;
      left: 14px;
      width: 44px;
      height: 44px;
      border-radius: 12px;
    }
    .inv-detail-scroll.page-scroll-area {
      padding-top: clamp(4.9rem, 4.3rem + 2.6vw, 5.8rem);
      padding-left: var(--space-sm);
      padding-right: var(--space-sm);
      padding-bottom: calc(76px + env(safe-area-inset-bottom, 0px));
    }
    .tabs button {
      padding: 9px 12px;
      font-size: 11px;
    }
    .section-title { font-size: var(--text-base); }
    .product-card,
    .labels-card-inline,
    .sap-form,
    .settings-card-inner .settings-section,
    .settings-card-inner .settings-actions,
    .lot-settings-section,
    .lot-settings-actions,
    .detail-body {
      padding-left: var(--space-md);
      padding-right: var(--space-md);
    }
    .rmc-row {
      grid-template-columns: 1fr auto;
      grid-template-areas:
        "tag date"
        "note delta";
      gap: 6px var(--space-sm);
      align-items: center;
    }
    .rmc-row .mov-tag { grid-area: tag; justify-self: start; }
    .rmc-row .rmc-note { grid-area: note; white-space: normal; line-height: 1.4; }
    .rmc-row .rmc-delta { grid-area: delta; justify-self: end; }
    .rmc-row .rmc-date { grid-area: date; justify-self: end; }
    .pagination-row {
      width: 100%;
      justify-content: space-between;
      gap: var(--space-sm);
    }
    .modal-overlay { padding: var(--space-sm); }
    .modal-box {
      max-height: 94vh;
      border-radius: var(--radius-bento-md);
    }
    .modal-header { padding: var(--space-md); }
    .modal-body { padding: var(--space-md); }
    .modal-actions {
      flex-direction: column-reverse;
      align-items: stretch;
    }
    .modal-actions .btn-outline,
    .modal-actions .btn-primary {
      width: 100%;
    }
  }
</style>
