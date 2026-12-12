<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { inventoryService } from '$lib/services/inventory.service';
  import { menuService, type MenuItem as MenuItemRow } from '$lib/services/menu.service';
  import { get } from 'svelte/store';
  import { activeBranch } from '$lib/stores/branch.store';
  import { moneyDisplay } from '$lib/stores/money-display.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
  import type { InventoryItem, StockMovement, WasteAnalytics, InventoryStats } from '$lib/types';

  let allItems: InventoryItem[] = [];
  let menuItems: MenuItemRow[] = [];
  let isLoading = true;
  let analyticsLoading = false;
  let searchText = '';
  /** Catalog-only inventory row, or a menu dish (BOM waste). */
  let selection: { kind: 'catalog'; inv: InventoryItem } | { kind: 'menu'; menu: MenuItemRow } | null =
    null;
  let wasCooked = true;
  let qty = 0;
  let reason = '';
  let extraNote = '';
  let submitting = false;
  let recentWaste: StockMovement[] = [];
  let successMsg = '';
  let activeTooltip = '';

  let wasteData: WasteAnalytics | null = null;
  let branchStats: InventoryStats | null = null;

  const _now = new Date();
  let wasteTo = _now.toISOString().split('T')[0];
  let wasteFrom = new Date(_now.getTime() - 30 * 86400000).toISOString().split('T')[0];

  const REASONS = ['Burnt', 'Spilled', 'Dropped', 'Expired'];

  const DONUT_COLORS = [
    'var(--color-brand-persimmon)',
    '#3b82f6',
    '#10b981',
    '#f59e0b',
    '#8b5cf6',
    '#ec4899',
    '#06b6d4',
    '#84cc16',
  ];

  let branchId: string | undefined;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  function itemLabel(i: InventoryItem): string {
    return i.display_name ?? i.menu_item?.name ?? i.catalog_item?.name ?? '—';
  }

  function itemSku(i: InventoryItem): string {
    return i.menu_item?.sku ?? i.catalog_item?.sku ?? '';
  }

  function itemImage(i: InventoryItem): string | undefined {
    return i.menu_item?.image_path ?? i.catalog_item?.image_path;
  }

  function topReasons(data: WasteAnalytics | null): [string, { count: number; quantity: number }][] {
    if (!data?.by_reason) return [];
    return Object.entries(data.by_reason).sort((a, b) => b[1].quantity - a[1].quantity);
  }

  function wasteDays(data: WasteAnalytics | null): [string, { count: number; quantity: number }][] {
    if (!data?.by_day) return [];
    return Object.entries(data.by_day).sort((a, b) => a[0].localeCompare(b[0]));
  }

  $: wasteReasons = topReasons(wasteData);
  $: wasteDayEntries = wasteDays(wasteData);
  $: wasteReasonTotal = wasteReasons.reduce((sum, [, d]) => sum + d.quantity, 0) || 1;
  $: avgDailyWaste =
    wasteDayEntries.length > 0 ? (wasteData?.total_quantity ?? 0) / wasteDayEntries.length : 0;
  $: maxDayQty = Math.max(...wasteDayEntries.map(([, d]) => d.quantity), 1);
  $: peakWasteDay = wasteDayEntries.reduce<[string, number]>(
    (max, [day, d]) => (d.quantity > max[1] ? [day, d.quantity] : max),
    ['', 0],
  );

  interface DonutSegment {
    reason: string;
    qty: number;
    pct: number;
    offset: number;
    color: string;
  }

  $: donutSegments = (() => {
    let offset = 0;
    return wasteReasons.map(([reason, data], i): DonutSegment => {
      const pct = (data.quantity / wasteReasonTotal) * 100;
      const seg = { reason, qty: data.quantity, pct, offset, color: DONUT_COLORS[i % DONUT_COLORS.length] };
      offset += pct;
      return seg;
    });
  })();

  function fmtDate(d: string): string {
    return new Date(d).toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
  }

  function setRangeDays(days: number) {
    const end = new Date();
    wasteTo = end.toISOString().split('T')[0];
    wasteFrom = new Date(end.getTime() - days * 86400000).toISOString().split('T')[0];
    loadAnalyticsOnly();
  }

  /** Inventory rows tracked as raw ingredients (catalog-linked, not tied to a menu sellable row). */
  $: rawInventoryPool = allItems.filter((i) => i.catalog_item_id && !i.menu_item_id);

  async function loadItems() {
    if (!branchId) return;
    isLoading = true;
    try {
      const [invRes, menuRes] = await Promise.all([
        inventoryService.getAll(branchId, 'all', undefined, 1, 500),
        menuService.getCategories(branchId, true),
      ]);
      allItems = invRes.data ?? [];
      menuItems = (menuRes.data ?? [])
        .flatMap((c) => c.items ?? [])
        .filter((i) => i.is_active);
    } catch (e: unknown) {
      console.error(e);
    } finally {
      isLoading = false;
    }
  }

  async function loadAnalyticsOnly() {
    if (!branchId) return;
    analyticsLoading = true;
    try {
      const [wasteRes, statsRes] = await Promise.all([
        inventoryService.wasteAnalytics(branchId, wasteFrom || undefined, wasteTo || undefined),
        inventoryService.getStats(branchId),
      ]);
      wasteData = wasteRes.data;
      branchStats = statsRes.data;
    } catch (e: unknown) {
      console.error(e);
      wasteData = null;
    } finally {
      analyticsLoading = false;
    }
  }

  async function loadPage() {
    if (!branchId) return;
    await Promise.all([loadItems(), loadAnalyticsOnly()]);
  }

  const unsub = activeBranch.subscribe((b) => {
    branchId = b?.id;
    if (b?.id) {
      loadPage();
    } else {
      allItems = [];
      menuItems = [];
      wasteData = null;
      branchStats = null;
    }
  });

  onMount(() => {
    return unsub;
  });

  $: searchQ = searchText.trim().toLowerCase();
  $: filteredRaw =
    searchQ.length > 0
      ? rawInventoryPool.filter((i) => {
          const name = itemLabel(i).toLowerCase();
          const sku = itemSku(i).toLowerCase();
          return name.includes(searchQ) || sku.includes(searchQ);
        })
      : [];
  $: filteredMenu =
    searchQ.length > 0
      ? menuItems.filter(
          (m) =>
            m.name.toLowerCase().includes(searchQ) ||
            (m.sku?.toLowerCase().includes(searchQ) ?? false),
        )
      : [];

  $: stockAvailable =
    selection?.kind === 'catalog' ? Number(selection.inv.quantity) : 0;
  $: wasteQty = typeof qty === 'number' ? qty : parseFloat(String(qty)) || 0;
  $: noStock = selection?.kind === 'catalog' && stockAvailable <= 0;
  $: qtyOverStock =
    selection?.kind === 'catalog' && wasteQty > 0 && wasteQty > stockAvailable + 0.0001;
  $: canSubmit = Boolean(
    selection &&
      wasteQty > 0 &&
      reason &&
      !submitting &&
      (selection.kind === 'menu' || (!noStock && !qtyOverStock)),
  );

  function selectCatalog(inv: InventoryItem) {
    selection = { kind: 'catalog', inv };
    searchText = itemLabel(inv);
    loadRecentWaste();
  }

  function selectMenu(menu: MenuItemRow) {
    selection = { kind: 'menu', menu };
    searchText = menu.name;
    wasCooked = true;
    loadRecentWaste();
  }

  async function loadRecentWaste() {
    if (!branchId || !selection) {
      recentWaste = [];
      return;
    }
    try {
      if (selection.kind === 'catalog') {
        const res = await inventoryService.getWasteMovements({
          branch_id: branchId,
          inventory_item_id: selection.inv.id,
          per_page: 15,
        });
        recentWaste = res.data ?? [];
      } else {
        const res = await inventoryService.getWasteMovements({
          branch_id: branchId,
          menu_item_id: selection.menu.id,
          per_page: 15,
        });
        recentWaste = res.data ?? [];
      }
    } catch {
      recentWaste = [];
    }
  }

  async function submitWaste() {
    if (!canSubmit || !selection || !branchId) return;
    submitting = true;
    try {
      const note = extraNote ? `${reason}: ${extraNote}` : reason;
      const res = await inventoryService.logWasteEntry({
        branch_id: branchId,
        waste_type: selection.kind === 'catalog' ? 'catalog' : 'menu',
        qty: wasteQty,
        reason: note,
        inventory_item_id: selection.kind === 'catalog' ? selection.inv.id : undefined,
        menu_item_id: selection.kind === 'menu' ? selection.menu.id : undefined,
        was_cooked: selection.kind === 'menu' ? wasCooked : undefined,
      });
      await loadRecentWaste();
      await loadAnalyticsOnly();
      await loadItems();
      if (selection.kind === 'catalog') {
        const fresh = await inventoryService.getById(selection.inv.id);
        selection = { kind: 'catalog', inv: fresh.data };
      }
      const cost = res.data?.total_cost_estimate;
      const label =
        selection.kind === 'catalog' ? itemLabel(selection.inv) : selection.menu.name;
      const unitHint = selection.kind === 'catalog' ? selection.inv.unit : 'portion(s)';
      successMsg =
        `Logged ${wasteQty} ${unitHint} — “${label}”. Est. cost ${get(moneyDisplay).format(cost ?? 0)}. Reason: ${reason}`;
      qty = 0;
      reason = '';
      extraNote = '';
      setTimeout(() => {
        successMsg = '';
      }, 6000);
    } catch (e: unknown) {
      const err = e as { message?: string; data?: { message?: string } };
      alert(err.message ?? err.data?.message ?? 'Failed to log waste.');
    } finally {
      submitting = false;
    }
  }

  function clearSelection() {
    selection = null;
    wasCooked = true;
    searchText = '';
    recentWaste = [];
    qty = 0;
    reason = '';
    extraNote = '';
    successMsg = '';
  }

  function movementLineLabel(m: StockMovement & { inventory_item?: InventoryItem }): string {
    const inv = m.inventory_item;
    return inv?.catalog_item?.name ?? inv?.menu_item?.name ?? 'Ingredient';
  }

  function movementUnit(m: StockMovement & { inventory_item?: InventoryItem }): string {
    return m.inventory_item?.unit ?? '';
  }

  function toggleTip(id: string) {
    activeTooltip = activeTooltip === id ? '' : id;
  }

  function wasteQtyDisplay(m: StockMovement): string {
    return Math.abs(Number(m.quantity_change)).toFixed(3).replace(/\.?0+$/, '');
  }
</script>

<svelte:head>
  <title>Waste Logger | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button class="nav-back" aria-label="Back to inventory" on:click={() => goto('/inventory')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7" />
    </svg>
  </button>

  <div class="page-scroll-area">
    <section class="hero bento-item" in:fly={{ y: 20, duration: 500 }}>
      <div class="hero-left">
        <span class="kicker">Inventory</span>
        <h1 class="hero-title">Waste Logger</h1>
        <p class="hero-sub">
          Log kitchen waste against live stock. Totals and charts below reflect your branch data for the selected
          period and update when you submit an entry.
        </p>
        <a class="hero-link" href="/inventory/analytics">Open full inventory analytics →</a>
      </div>
      <div class="hero-icon">
        <svg
          width="56"
          height="56"
          viewBox="0 0 24 24"
          fill="none"
          stroke="rgba(255,255,255,0.25)"
          stroke-width="1.5"
          ><polyline points="3 6 5 6 21 6" /><path
            d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"
          /><line x1="10" y1="11" x2="10" y2="17" /><line x1="14" y1="11" x2="14" y2="17" /></svg
        >
      </div>
    </section>

    {#if !branchId}
      <div class="branch-hint bento-item" in:fade>
        <p>Select a branch from the header to load inventory and waste analytics.</p>
      </div>
    {:else}
      <div class="dash-toolbar bento-item" in:fly={{ y: 12, duration: 400 }}>
        <div class="date-filter">
          <div class="field-inline">
            <label for="w-from">From</label>
            <input id="w-from" type="date" bind:value={wasteFrom} on:change={loadAnalyticsOnly} />
          </div>
          <div class="field-inline">
            <label for="w-to">To</label>
            <input id="w-to" type="date" bind:value={wasteTo} on:change={loadAnalyticsOnly} />
          </div>
          <div class="preset-row">
            <button type="button" class="preset-btn" on:click={() => setRangeDays(7)}>Last 7 days</button>
            <button type="button" class="preset-btn" on:click={() => setRangeDays(30)}>Last 30 days</button>
            <button type="button" class="preset-btn" on:click={() => setRangeDays(90)}>Last 90 days</button>
          </div>
        </div>
        {#if branchStats}
          <p class="toolbar-meta">
            Branch: <strong>{branchStats.total}</strong> tracked items ·
            <span class="meta-warn">{branchStats.lowStock} low</span> ·
            <span class="meta-danger">{branchStats.oos} out of stock</span>
          </p>
        {/if}
      </div>

      {#if wasteData}
        <div class="kpi-grid kpi-grid--3" in:fly={{ y: 10, duration: 350 }}>
          <div class="kpi-card bento-item">
            <div class="kpi-icon kpi-icon--red">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                ><path
                  d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"
                /></svg
              >
            </div>
            <span class="kpi-num kpi-num--danger">{wasteData.total_quantity.toFixed(1)}</span>
            <span class="kpi-lbl">Units wasted ({wasteFrom} — {wasteTo})</span>
          </div>
          <div class="kpi-card bento-item">
            <div class="kpi-icon kpi-icon--red">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                ><path
                  d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1"
                /></svg
              >
            </div>
            <span class="kpi-num kpi-num--danger">{$moneyDisplay.format(wasteData.total_cost)}</span>
            <span class="kpi-lbl">Est. cost (catalog)</span>
          </div>
          <div class="kpi-card bento-item">
            <div class="kpi-icon kpi-icon--orange">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                ><path d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" /></svg
              >
            </div>
            <span class="kpi-num">{avgDailyWaste.toFixed(1)}</span>
            <span class="kpi-lbl">Avg / day in range</span>
          </div>
        </div>
      {/if}
    {/if}

    {#if successMsg}
      <div class="success-toast" in:fly={{ y: -12, duration: 300 }} out:fade={{ duration: 200 }}>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
          ><path d="M20 6L9 17l-5-5" /></svg
        >
        {successMsg}
      </div>
    {/if}

    <div class="waste-split">
      <div class="waste-form bento-item" in:fly={{ y: 15, duration: 500, delay: 80 }}>
        <h2 class="panel-title">Log waste</h2>
        <!-- Step 1: Select Item -->
        <div class="form-step">
          <div class="step-header">
            <span class="step-badge">1</span>
            <span class="step-title">Select Item</span>
            <button
              class="info-btn"
              on:click={() => toggleTip('select')}
              on:mouseenter={() => (activeTooltip = 'select')}
              on:mouseleave={() => (activeTooltip = '')}
              aria-label="Help for select item"
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                ><circle cx="12" cy="12" r="10" /><path d="M12 16v-4M12 8h.01" /></svg
              >
            </button>
            {#if activeTooltip === 'select'}
              <div class="tooltip" in:fly={{ y: 4, duration: 150 }}>
                <strong>Raw ingredients</strong> deduct from that stock row (catalog cost). <strong>Prepared dishes</strong>
                use your recipe / BOM to deduct ingredients. Search by name or SKU.
              </div>
            {/if}
          </div>

          <div class="search-row">
            <div class="search-input-wrap">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                ><circle cx="11" cy="11" r="8" /><path d="M21 21l-4.3-4.3" /></svg
              >
              <input
                id="waste-search"
                type="text"
                placeholder="Search raw ingredients or dishes…"
                bind:value={searchText}
                on:input={() => {
                  selection = null;
                }}
                disabled={!branchId}
              />
            </div>
            {#if selection}
              <button type="button" class="btn-outline btn--sm" on:click={clearSelection}>Clear</button>
            {/if}
          </div>

          {#if !selection && (filteredRaw.length > 0 || filteredMenu.length > 0)}
            <ul class="autocomplete" in:fade={{ duration: 150 }}>
              {#if filteredRaw.length > 0}
                <li class="ac-group-label" aria-hidden="true">Raw ingredients</li>
                {#each filteredRaw.slice(0, 8) as fi (fi.id)}
                  <li>
                    <button type="button" on:click={() => selectCatalog(fi)}>
                      <span class="ac-name">{itemLabel(fi)}</span>
                      <span class="ac-meta"
                        >{itemSku(fi) || '—'} · {Number(fi.quantity).toFixed(1)} {fi.unit}</span
                      >
                    </button>
                  </li>
                {/each}
              {/if}
              {#if filteredMenu.length > 0}
                <li class="ac-group-label" aria-hidden="true">Prepared dishes</li>
                {#each filteredMenu.slice(0, 8) as mi (mi.id)}
                  <li>
                    <button type="button" on:click={() => selectMenu(mi)}>
                      <span class="ac-name">{mi.name}</span>
                      <span class="ac-meta">{mi.sku || '—'} · BOM / recipe</span>
                    </button>
                  </li>
                {/each}
              {/if}
            </ul>
          {:else if !selection && searchText.length > 0 && filteredRaw.length === 0 && filteredMenu.length === 0 && !isLoading}
            <div class="no-results">No items found for "{searchText}"</div>
          {:else if !branchId}
            <div class="no-results">Choose a branch to search inventory.</div>
          {/if}

          {#if selection?.kind === 'catalog'}
            <div class="selected-badge" in:fly={{ y: 8, duration: 250 }}>
              {#if itemImage(selection.inv)}
                <img src={itemImage(selection.inv)} alt="" class="sel-img" />
              {:else}
                <div class="sel-img-placeholder">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"
                    ><rect x="3" y="3" width="18" height="18" rx="2" /><circle cx="8.5" cy="8.5" r="1.5" /><polyline
                      points="21 15 16 10 5 21"
                    /></svg
                  >
                </div>
              {/if}
              <div class="sel-info">
                <span class="sel-tag sel-tag--raw">Raw ingredient</span>
                <span class="sel-name">{itemLabel(selection.inv)}</span>
                <span class="sel-qty"
                  >On hand: <strong>{Number(selection.inv.quantity).toFixed(1)} {selection.inv.unit}</strong></span
                >
              </div>
            </div>
          {:else if selection?.kind === 'menu'}
            <div class="selected-badge" in:fly={{ y: 8, duration: 250 }}>
              {#if selection.menu.image_path}
                <img src={selection.menu.image_path} alt="" class="sel-img" />
              {:else}
                <div class="sel-img-placeholder">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"
                    ><rect x="3" y="3" width="18" height="18" rx="2" /><circle cx="8.5" cy="8.5" r="1.5" /><polyline
                      points="21 15 16 10 5 21"
                    /></svg
                  >
                </div>
              {/if}
              <div class="sel-info">
                <span class="sel-tag sel-tag--dish">Prepared dish</span>
                <span class="sel-name">{selection.menu.name}</span>
                <span class="sel-qty"
                  >Stock is deducted from <strong>recipe ingredients</strong> (BOM), not a single SKU.</span
                >
              </div>
            </div>
          {/if}
        </div>

        {#if selection}
          <!-- Step 2: Quantity Wasted -->
          <div class="form-step" in:fly={{ y: 10, duration: 300 }}>
            <div class="step-header">
              <span class="step-badge">2</span>
              <span class="step-title">Quantity Wasted</span>
              <button
                class="info-btn"
                on:click={() => toggleTip('qty')}
                on:mouseenter={() => (activeTooltip = 'qty')}
                on:mouseleave={() => (activeTooltip = '')}
                aria-label="Help for quantity"
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                  ><circle cx="12" cy="12" r="10" /><path d="M12 16v-4M12 8h.01" /></svg
                >
              </button>
              {#if activeTooltip === 'qty'}
                <div class="tooltip" in:fly={{ y: 4, duration: 150 }}>
                  {#if selection.kind === 'catalog'}
                    <strong>Raw:</strong> amount in <strong>{selection.inv.unit}</strong>, max on hand.
                  {:else}
                    <strong>Dish:</strong> number of portions wasted. Each portion removes ingredients per your recipe
                    yield.
                  {/if}
                </div>
              {/if}
            </div>
            <input
              id="waste-qty"
              type="number"
              inputmode="decimal"
              step="0.001"
              min="0.001"
              max={selection.kind === 'catalog' ? stockAvailable : undefined}
              class="qty-input"
              class:qty-input--warn={qtyOverStock}
              bind:value={qty}
              placeholder="0"
            />
            {#if selection.kind === 'catalog'}
              <span class="input-hint">
                Enter in <strong>{selection.inv.unit}</strong> — max <strong>{stockAvailable.toFixed(3)}</strong>
              </span>
              {#if noStock}
                <p class="field-error">No on-hand stock to waste. Restock or adjust inventory first.</p>
              {:else if qtyOverStock}
                <p class="field-error">Quantity cannot exceed current stock.</p>
              {/if}
            {:else}
              <span class="input-hint">
                Portions wasted (e.g. 2 = two orders’ worth of ingredients). Server checks ingredient stock.
              </span>
            {/if}
          </div>

          {#if selection.kind === 'menu'}
            <div class="form-step cooked-block" in:fly={{ y: 8, duration: 280 }}>
              <label class="cooked-row">
                <input type="checkbox" bind:checked={wasCooked} />
                <span>Wasted after cooking / full preparation</span>
              </label>
              <p class="cooked-hint">
                Uncheck if the ticket was voided before cooking (e.g. order cancelled). Stock is still deducted for the
                <strong>full recipe</strong> for safety; this flag is stored on the log for reporting.
              </p>
            </div>
          {/if}

          <!-- Step 3: Reason -->
          <div class="form-step" in:fly={{ y: 10, duration: 300, delay: 50 }}>
            <div class="step-header">
              <span class="step-badge">3</span>
              <span class="step-title">Reason</span>
              <button
                class="info-btn"
                on:click={() => toggleTip('reason')}
                on:mouseenter={() => (activeTooltip = 'reason')}
                on:mouseleave={() => (activeTooltip = '')}
                aria-label="Help for reason"
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                  ><circle cx="12" cy="12" r="10" /><path d="M12 16v-4M12 8h.01" /></svg
                >
              </button>
              {#if activeTooltip === 'reason'}
                <div class="tooltip" in:fly={{ y: 4, duration: 150 }}>
                  Pick the closest reason. The note is stored on the movement and grouped in analytics.
                </div>
              {/if}
            </div>
            <div class="reason-grid">
              {#each REASONS as r}
                <button type="button" class="reason-btn" class:active={reason === r} on:click={() => (reason = r)}>
                  {#if r === 'Burnt'}
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                      ><path d="M12 12c2-3 4-4 4-7a4 4 0 00-8 0c0 3 2 4 4 7z" /><path
                        d="M12 22c-4 0-6-3-6-6 0-4 6-8 6-8s6 4 6 8c0 3-2 6-6 6z"
                      /></svg
                    >
                  {:else if r === 'Spilled'}
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                      ><path d="M6 14l1-6h10l1 6" /><path d="M5 18a2 2 0 002 2h10a2 2 0 002-2v-4H5v4z" /></svg
                    >
                  {:else if r === 'Dropped'}
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                      ><path d="M12 2l-2 9h4l-2 9" /><circle cx="12" cy="20" r="2" /></svg
                    >
                  {:else}
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                      ><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line
                        x1="12"
                        y1="16"
                        x2="12.01"
                        y2="16"
                      /></svg
                    >
                  {/if}
                  <span>{r}</span>
                </button>
              {/each}
            </div>
          </div>

          <!-- Step 4: Note (optional) -->
          <div class="form-step" in:fly={{ y: 10, duration: 300, delay: 100 }}>
            <div class="step-header">
              <span class="step-badge opt">4</span>
              <span class="step-title">Additional Note <span class="opt-label">(Optional)</span></span>
            </div>
            <input
              id="waste-note"
              type="text"
              class="note-input"
              bind:value={extraNote}
              placeholder="e.g. batch from morning prep"
            />
          </div>

          <button
            type="button"
            class="btn-primary btn--xl submit-btn"
            on:click={submitWaste}
            disabled={!canSubmit}
          >
            {submitting ? 'Logging…' : 'Log Waste'}
          </button>
        {/if}
      </div>

      <!-- Analytics column -->
      {#if branchId}
        <aside class="waste-analytics bento-item" in:fly={{ y: 15, duration: 450, delay: 60 }}>
          <h2 class="panel-title">This period</h2>
          {#if analyticsLoading && !wasteData}
            <div class="chart-empty">Loading analytics…</div>
          {:else if wasteData && wasteReasons.length > 0}
            <div class="donut-wrap">
              <svg viewBox="0 0 42 42" class="donut-svg">
                <circle cx="21" cy="21" r="15.9" fill="none" stroke="var(--color-field-mist)" stroke-width="4" />
                {#each donutSegments as seg}
                  <circle
                    cx="21"
                    cy="21"
                    r="15.9"
                    fill="none"
                    stroke={seg.color}
                    stroke-width="4"
                    stroke-dasharray="{seg.pct} {100 - seg.pct}"
                    stroke-dashoffset="{-seg.offset}"
                    stroke-linecap="round"
                    class="donut-seg"
                  />
                {/each}
                <text
                  x="21"
                  y="18"
                  class="donut-center-num"
                  text-anchor="middle"
                  dominant-baseline="middle">{wasteData.total_quantity.toFixed(0)}</text
                >
                <text x="21" y="24.5" class="donut-center-lbl" text-anchor="middle" dominant-baseline="middle"
                  >units</text
                >
              </svg>
              <div class="donut-legend donut-legend--compact">
                {#each donutSegments.slice(0, 6) as seg}
                  <div class="legend-item">
                    <span class="legend-dot" style="background:{seg.color}"></span>
                    <span class="legend-text" title={seg.reason}>{seg.reason}</span>
                    <span class="legend-pct">{seg.pct.toFixed(0)}%</span>
                  </div>
                {/each}
              </div>
            </div>
          {:else}
            <div class="chart-empty">
              No waste movements in this date range. Entries you log will appear here.
            </div>
          {/if}

          {#if wasteData && wasteDayEntries.length > 0}
            <h3 class="subhead">Daily trend</h3>
            <p class="peak-line">
              Peak: {peakWasteDay[0] ? fmtDate(peakWasteDay[0]) : '—'}
              <span class="peak-qty">({peakWasteDay[1].toFixed(1)} units)</span>
            </p>
            <div class="bar-chart bar-chart--compact">
              <div class="bar-chart-y">
                <span>{maxDayQty.toFixed(0)}</span>
                <span>{(maxDayQty / 2).toFixed(0)}</span>
                <span>0</span>
              </div>
              <div class="bar-chart-area">
                <div class="bar-chart-gridlines">
                  <div class="gridline"></div>
                  <div class="gridline"></div>
                  <div class="gridline"></div>
                </div>
                <div class="bar-chart-bars">
                  {#each wasteDayEntries as [day, data]}
                    <div
                      class="bar-col"
                      title="{fmtDate(day)}: {data.quantity.toFixed(1)} units ({data.count} logs)"
                    >
                      <div class="bar-stick" style="height:{(data.quantity / maxDayQty) * 100}%">
                        <span class="bar-tip">{data.quantity.toFixed(0)}</span>
                      </div>
                      <span class="bar-x-label"
                        >{new Date(day).toLocaleDateString(undefined, { weekday: 'narrow', day: 'numeric' })}</span
                      >
                    </div>
                  {/each}
                </div>
              </div>
            </div>
          {/if}
        </aside>
      {/if}
    </div>

    <!-- Recent waste for the current selection -->
    {#if selection && recentWaste.length > 0}
      <div class="recent-section" in:fly={{ y: 15, duration: 400 }}>
        <div class="recent-header">
          <h3>Recent waste logs</h3>
          <p class="recent-desc">
            {#if selection.kind === 'menu'}
              Ingredient movements for <strong>{selection.menu.name}</strong> (newest first).
            {:else}
              Movements for <strong>{itemLabel(selection.inv)}</strong>.
            {/if}
          </p>
        </div>
        <div class="recent-list bento-item">
          {#each recentWaste as w (w.id)}
            <div class="recent-row" in:fade={{ duration: 150 }}>
              <div class="rw-left">
                <span class="rw-time">{new Date(w.created_at).toLocaleString()}</span>
                {#if selection.kind === 'menu'}
                  <span class="rw-ing">{movementLineLabel(w)}</span>
                {/if}
                <span class="rw-note">{w.note ?? '—'}</span>
              </div>
              <span class="rw-qty">−{wasteQtyDisplay(w)} {movementUnit(w)}</span>
            </div>
          {/each}
        </div>
      </div>
    {/if}
  </div>
</div>

<style>
  .hero-link {
    display: inline-block;
    margin-top: var(--space-md);
    font-size: var(--text-sm);
    font-weight: 700;
    color: rgba(255, 255, 255, 0.85);
    text-decoration: none;
    border-bottom: 1px solid rgba(255, 255, 255, 0.35);
  }
  .hero-link:hover {
    color: #fff;
    border-bottom-color: #fff;
  }

  .branch-hint {
    padding: var(--space-xl);
    text-align: center;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .dash-toolbar {
    padding: var(--space-md) var(--space-lg);
    margin-bottom: var(--space-md);
  }
  .toolbar-meta {
    margin: var(--space-sm) 0 0;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .toolbar-meta strong {
    color: var(--color-text-ink);
  }
  .meta-warn {
    color: var(--color-warning-fg);
  }
  .meta-danger {
    color: var(--color-error-fg);
  }

  .date-filter {
    display: flex;
    gap: var(--space-md);
    flex-wrap: wrap;
    align-items: flex-end;
  }
  .field-inline {
    display: flex;
    align-items: center;
    gap: var(--space-sm);
  }
  .field-inline label {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
    white-space: nowrap;
  }
  .field-inline input {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    padding: 10px 14px;
    border-radius: var(--radius-bento-sm);
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-ink);
    outline: none;
    transition: border-color 0.15s;
  }
  .field-inline input:focus {
    border-color: var(--color-brand-persimmon);
  }

  .preset-row {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
  }
  .preset-btn {
    padding: 10px 14px;
    border-radius: var(--radius-bento-sm);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-ink);
    cursor: pointer;
    transition:
      background 0.15s,
      border-color 0.15s;
  }
  .preset-btn:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }

  /* KPI — aligned with inventory analytics */
  .kpi-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: var(--space-md);
    margin-bottom: var(--space-lg);
  }
  .kpi-grid--3 {
    grid-template-columns: repeat(3, 1fr);
  }
  .kpi-card {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding: var(--space-lg) var(--space-md);
    gap: var(--space-xs);
  }
  .kpi-icon {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: var(--space-xs);
  }
  .kpi-icon--orange {
    background: rgba(245, 158, 11, 0.1);
    color: #f59e0b;
  }
  .kpi-icon--red {
    background: rgba(239, 68, 68, 0.1);
    color: #ef4444;
  }
  .kpi-num {
    font-size: 28px;
    font-weight: 900;
    line-height: 1.2;
    color: var(--color-text-ink);
  }
  .kpi-num--danger {
    color: var(--color-error-fg);
  }
  .kpi-lbl {
    font-size: var(--text-xs);
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    color: var(--color-text-pebble);
  }

  .waste-split {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(280px, 400px);
    gap: var(--space-lg);
    align-items: start;
  }

  .panel-title {
    font-size: var(--text-base);
    font-weight: 900;
    margin: 0 0 var(--space-md);
    color: var(--color-text-ink);
  }
  .subhead {
    font-size: var(--text-sm);
    font-weight: 800;
    margin: var(--space-lg) 0 var(--space-sm);
    color: var(--color-text-ink);
  }
  .peak-line {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin: 0 0 var(--space-sm);
  }
  .peak-qty {
    color: var(--color-text-ink);
    font-weight: 800;
  }

  .waste-analytics {
    padding: var(--space-lg);
  }

  .donut-wrap {
    display: flex;
    align-items: flex-start;
    gap: var(--space-md);
  }
  .donut-svg {
    width: 140px;
    height: 140px;
    flex-shrink: 0;
    transform: rotate(-90deg);
  }
  .donut-seg {
    transition:
      stroke-dasharray 0.6s ease,
      stroke-dashoffset 0.6s ease;
  }
  .donut-center-num {
    font-size: 7px;
    font-weight: 900;
    fill: var(--color-text-ink);
    transform: rotate(90deg);
    transform-origin: center;
  }
  .donut-center-lbl {
    font-size: 3px;
    fill: var(--color-text-pebble);
    font-weight: 700;
    transform: rotate(90deg);
    transform-origin: center;
  }
  .donut-legend {
    display: flex;
    flex-direction: column;
    gap: 6px;
    flex: 1;
    min-width: 0;
  }
  .donut-legend--compact {
    gap: 4px;
  }
  .legend-item {
    display: flex;
    align-items: center;
    gap: var(--space-sm);
    font-size: var(--text-xs);
  }
  .legend-dot {
    width: 10px;
    height: 10px;
    border-radius: 3px;
    flex-shrink: 0;
  }
  .legend-text {
    font-weight: 700;
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .legend-pct {
    font-weight: 800;
    color: var(--color-text-pebble);
    flex-shrink: 0;
  }

  .chart-empty {
    text-align: center;
    padding: var(--space-xl) var(--space-md);
    color: var(--color-text-pebble);
    font-weight: 600;
    font-size: var(--text-sm);
  }

  .bar-chart {
    display: flex;
    gap: 0;
    height: 200px;
  }
  .bar-chart--compact {
    height: 160px;
  }
  .bar-chart-y {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    align-items: flex-end;
    padding: 0 var(--space-sm) 24px 0;
    width: 36px;
    flex-shrink: 0;
  }
  .bar-chart-y span {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .bar-chart-area {
    flex: 1;
    position: relative;
    display: flex;
    flex-direction: column;
  }
  .bar-chart-gridlines {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    padding-bottom: 24px;
    pointer-events: none;
  }
  .gridline {
    height: 1px;
    background: rgba(26, 26, 26, 0.06);
  }
  .bar-chart-bars {
    display: flex;
    align-items: flex-end;
    gap: 3px;
    flex: 1;
    padding-bottom: 24px;
    position: relative;
  }
  .bar-col {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    height: 100%;
    min-width: 0;
  }
  .bar-stick {
    width: 100%;
    max-width: 36px;
    border-radius: 6px 6px 2px 2px;
    background: var(--color-brand-persimmon);
    transition: height 0.5s ease;
    position: relative;
    min-height: 3px;
  }
  .bar-tip {
    position: absolute;
    top: -18px;
    left: 50%;
    transform: translateX(-50%);
    font-size: 9px;
    font-weight: 800;
    color: var(--color-text-pebble);
    white-space: nowrap;
  }
  .bar-x-label {
    font-size: 9px;
    font-weight: 700;
    color: var(--color-text-pebble);
    margin-top: 6px;
    white-space: nowrap;
  }

  /* ═══════════════════════════════════════════════════════
     HERO
     ═══════════════════════════════════════════════════════ */
  .hero {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: var(--space-xl);
    background: linear-gradient(135deg, var(--color-nav-slate) 0%, #1e293b 100%);
    color: var(--color-text-inverse);
    border: none;
    padding: var(--space-xl) var(--space-2xl);
    border-radius: 24px;
    box-shadow: 0 8px 32px rgba(15, 23, 42, 0.18);
    margin-bottom: var(--space-lg);
  }
  .hero .kicker {
    color: rgba(255, 255, 255, 0.5);
  }
  .hero-title {
    font-size: clamp(24px, 2.5vw, 34px);
    font-weight: 900;
    margin: var(--space-xs) 0;
    letter-spacing: -1px;
  }
  .hero-sub {
    margin: 0;
    font-size: var(--text-sm);
    opacity: 0.55;
    font-weight: 600;
    max-width: 440px;
    line-height: 1.6;
  }
  .hero-icon {
    flex-shrink: 0;
  }

  /* ═══════════════════════════════════════════════════════
     SUCCESS TOAST
     ═══════════════════════════════════════════════════════ */
  .success-toast {
    display: flex;
    align-items: center;
    gap: var(--space-sm);
    padding: 14px 20px;
    margin-bottom: var(--space-lg);
    background: var(--color-success-bg);
    border: 1px solid var(--color-success-fg);
    border-radius: var(--radius-bento-sm);
    color: var(--color-success-fg);
    font-size: var(--text-sm);
    font-weight: 700;
  }

  /* ═══════════════════════════════════════════════════════
     FORM CARD
     ═══════════════════════════════════════════════════════ */
  .waste-form {
    padding: var(--space-xl);
    display: flex;
    flex-direction: column;
    gap: 0;
  }
  .form-step {
    padding: var(--space-lg) 0;
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  .form-step:last-of-type {
    border-bottom: none;
  }
  .form-step:first-child {
    padding-top: 0;
  }

  .step-header {
    display: flex;
    align-items: center;
    gap: var(--space-sm);
    margin-bottom: var(--space-md);
    position: relative;
  }
  .step-badge {
    width: 26px;
    height: 26px;
    border-radius: 999px;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    font-weight: 900;
    flex-shrink: 0;
  }
  .step-badge.opt {
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .step-title {
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .opt-label {
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  /* ── Search ── */
  .search-row {
    display: flex;
    gap: var(--space-sm);
    align-items: center;
  }
  .search-input-wrap {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 1;
    background: var(--color-field-mist);
    border: 2px solid transparent;
    border-radius: 16px;
    padding: 12px 18px;
    transition:
      border-color 0.15s,
      background 0.15s;
  }
  .search-input-wrap:focus-within {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }
  .search-input-wrap input {
    border: none;
    background: none;
    outline: none;
    width: 100%;
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
    color: var(--color-text-ink);
  }
  .search-input-wrap input:disabled {
    opacity: 0.6;
    cursor: not-allowed;
  }
  .search-input-wrap input::placeholder {
    color: var(--color-text-pebble);
    font-weight: 500;
  }
  .search-input-wrap svg {
    color: var(--color-text-pebble);
    flex-shrink: 0;
  }

  .autocomplete {
    list-style: none;
    margin: var(--space-sm) 0 0;
    padding: 0;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    max-height: 320px;
    overflow-y: auto;
    box-shadow: var(--shadow-organic);
  }
  .ac-group-label {
    padding: 10px var(--space-md) 6px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    background: var(--color-field-mist);
    position: sticky;
    top: 0;
    z-index: 1;
    list-style: none;
    pointer-events: none;
  }
  .autocomplete li button {
    width: 100%;
    text-align: left;
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px var(--space-md);
    border: none;
    background: none;
    cursor: pointer;
    transition: background 0.12s;
    font-family: inherit;
  }
  .autocomplete li button:hover {
    background: var(--color-field-mist);
  }
  .ac-name {
    font-weight: 700;
    font-size: var(--text-sm);
    color: var(--color-text-ink);
  }
  .ac-meta {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
  }
  .no-results {
    padding: 12px var(--space-md);
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin-top: var(--space-sm);
  }

  /* ── Selected Badge ── */
  .selected-badge {
    display: flex;
    align-items: center;
    gap: var(--space-md);
    padding: 12px var(--space-md);
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    margin-top: var(--space-sm);
  }
  .sel-img {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    object-fit: cover;
    flex-shrink: 0;
    border: 1px solid var(--color-stroke-sand);
  }
  .sel-img-placeholder {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    flex-shrink: 0;
    background: var(--color-surface-pure);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
    opacity: 0.5;
  }
  .sel-info {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .sel-name {
    font-weight: 800;
    font-size: var(--text-base);
    color: var(--color-text-ink);
  }
  .sel-tag {
    display: inline-block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    padding: 3px 8px;
    border-radius: 6px;
    margin-bottom: 4px;
    width: fit-content;
  }
  .sel-tag--raw {
    background: rgba(59, 130, 246, 0.12);
    color: #2563eb;
  }
  .sel-tag--dish {
    background: rgba(227, 66, 52, 0.12);
    color: var(--color-brand-persimmon);
  }
  .cooked-block {
    padding: var(--space-md) 0;
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  .cooked-row {
    display: flex;
    align-items: center;
    gap: var(--space-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-ink);
    cursor: pointer;
  }
  .cooked-row input {
    width: 18px;
    height: 18px;
    accent-color: var(--color-brand-persimmon);
  }
  .cooked-hint {
    margin: var(--space-sm) 0 0;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    line-height: 1.5;
  }
  .sel-qty {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .sel-qty strong {
    color: var(--color-text-ink);
  }

  /* ── Quantity ── */
  .qty-input {
    width: 100%;
    text-align: center;
    font-size: 1.8rem;
    font-weight: 900;
    padding: 14px;
    border: 2px solid var(--color-stroke-sand);
    border-radius: 16px;
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
    outline: none;
    transition:
      border-color 0.15s,
      box-shadow 0.15s;
    font-family: inherit;
  }
  .qty-input:focus {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 4px var(--color-focus-ring);
  }
  .qty-input--warn {
    border-color: var(--color-error-fg);
  }
  .input-hint {
    display: block;
    margin-top: var(--space-sm);
    text-align: center;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .field-error {
    margin: var(--space-sm) 0 0;
    text-align: center;
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-error-fg);
  }

  /* ── Reason ── */
  .reason-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: var(--space-sm);
  }
  .reason-btn {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 16px var(--space-sm);
    border: 2px solid var(--color-stroke-sand);
    border-radius: 16px;
    background: var(--color-surface-pure);
    cursor: pointer;
    transition: all 0.15s;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    font-family: inherit;
  }
  .reason-btn:hover {
    border-color: var(--color-text-pebble);
  }
  .reason-btn.active {
    border-color: var(--color-error-fg);
    background: var(--color-error-bg);
    color: var(--color-error-fg);
  }
  .reason-btn svg {
    opacity: 0.7;
  }
  .reason-btn.active svg {
    opacity: 1;
    color: var(--color-error-fg);
  }

  /* ── Note ── */
  .note-input {
    width: 100%;
    padding: 14px 18px;
    border: 2px solid transparent;
    border-radius: 16px;
    background: var(--color-field-mist);
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
    color: var(--color-text-ink);
    outline: none;
    transition:
      border-color 0.15s,
      background 0.15s;
    box-sizing: border-box;
  }
  .note-input:focus {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }
  .note-input::placeholder {
    color: var(--color-text-pebble);
    font-weight: 500;
    font-style: italic;
  }

  .submit-btn {
    align-self: stretch;
    margin-top: var(--space-lg);
  }

  /* ═══════════════════════════════════════════════════════
     INFO TOOLTIP
     ═══════════════════════════════════════════════════════ */
  .info-btn {
    width: 22px;
    height: 22px;
    border-radius: 999px;
    border: none;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.15s;
    flex-shrink: 0;
  }
  .info-btn:hover {
    background: var(--color-info-bg);
    color: var(--color-info-fg);
  }
  .tooltip {
    position: absolute;
    top: 100%;
    left: 0;
    margin-top: 6px;
    z-index: 100;
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    padding: 14px 18px;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-xs);
    font-weight: 600;
    line-height: 1.6;
    min-width: 260px;
    max-width: 320px;
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.25);
  }
  .tooltip strong {
    font-weight: 900;
  }

  /* ═══════════════════════════════════════════════════════
     BUTTONS
     ═══════════════════════════════════════════════════════ */
  .btn-primary,
  .btn-outline {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 12px 24px;
    border-radius: 14px;
    border: 2px solid transparent;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    transition: all 0.2s ease;
    min-height: 44px;
    white-space: nowrap;
  }
  .btn-primary {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border-color: var(--color-brand-persimmon);
  }
  .btn-primary:hover:not(:disabled) {
    transform: translateY(-1px);
    box-shadow: 0 8px 24px rgba(227, 66, 52, 0.35);
  }
  .btn-primary:disabled {
    opacity: 0.45;
    pointer-events: none;
  }
  .btn-outline {
    background: transparent;
    border-color: var(--color-stroke-sand);
    color: var(--color-text-ink);
  }
  .btn-outline:hover:not(:disabled) {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
    background: rgba(227, 66, 52, 0.04);
  }
  .btn--sm {
    padding: 8px 16px;
    font-size: var(--text-xs);
    min-height: 36px;
  }
  .btn--xl {
    padding: 14px 32px;
    font-size: var(--text-base);
  }

  /* ═══════════════════════════════════════════════════════
     RECENT WASTE
     ═══════════════════════════════════════════════════════ */
  .recent-section {
    margin-top: var(--space-xl);
    max-width: 100%;
  }
  .recent-header {
    margin-bottom: var(--space-md);
  }
  .recent-header h3 {
    font-size: var(--text-base);
    font-weight: 900;
    margin: 0;
    color: var(--color-text-ink);
  }
  .recent-desc {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin: var(--space-xs) 0 0;
  }
  .recent-list {
    padding: 0;
  }
  .recent-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-md);
    padding: 14px var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
    font-size: var(--text-sm);
  }
  .recent-row:last-child {
    border-bottom: none;
  }
  .rw-left {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .rw-time {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
  }
  .rw-ing {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-brand-persimmon);
  }
  .rw-note {
    color: var(--color-text-ink);
    font-weight: 600;
  }
  .rw-qty {
    font-weight: 900;
    color: var(--color-error-fg);
    font-size: var(--text-base);
    white-space: nowrap;
  }

  /* ═══════════════════════════════════════════════════════
     RESPONSIVE
     ═══════════════════════════════════════════════════════ */
  @media (max-width: 1100px) {
    .waste-split {
      grid-template-columns: 1fr;
    }
  }
  @media (max-width: 768px) {
    .hero {
      padding: var(--space-lg);
    }
    .hero-icon {
      display: none;
    }
    .kpi-grid,
    .kpi-grid--3 {
      grid-template-columns: 1fr;
    }
    .reason-grid {
      grid-template-columns: repeat(2, 1fr);
    }
    .waste-form {
      padding: var(--space-lg);
    }
    .donut-wrap {
      flex-direction: column;
      align-items: center;
    }
  }
  @media (max-width: 600px) {
    .reason-grid {
      grid-template-columns: repeat(2, 1fr);
    }
  }
</style>
