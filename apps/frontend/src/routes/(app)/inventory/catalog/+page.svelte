<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { catalogService } from '$lib/services/catalog.service';
  import { inventoryService } from '$lib/services/inventory.service';
  import { unitService } from '$lib/services/unit.service';
  import type { StandardUnit } from '$lib/services/unit.service';
  import type { CatalogItem, CatalogItemType } from '$lib/types';
  import { activeBranch } from '$lib/stores/branch.store';
  import { getCurrencySymbol, resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import {
    canonicalUnitSymbol,
    getKnownConversionFactor,
  } from '$lib/utils/unit-conversion';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import type { AppStrokeIconName } from '$lib/components/ui/app-stroke-icon-names';

  let items: CatalogItem[] = [];
  let isLoading = true;
  let search = '';
  let activeType: CatalogItemType | '' = '';
  let currentPage = 1;
  let lastPage = 1;
  let total = 0;
  let perPage = 25;

  let showModal = false;
  let editing: CatalogItem | null = null;
  let saving = false;
  let formError = '';
  let standardUnits: StandardUnit[] = [];
  let unitsLoaded = false;
  let searchDebounce: ReturnType<typeof setTimeout> | null = null;
  let latestLoadToken = 0;
  const PER_PAGE_OPTIONS = [8, 15, 25, 50] as const;
  const PER_PAGE_STORAGE_KEY = 'dd_inventory_catalog_per_page';

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  // Multi-step wizard
  let step = 1;
  const TOTAL_STEPS = 4;

  let form = resetForm();

  function resetForm() {
    return {
      name: '',
      sku: '',
      item_type: 'raw_ingredient' as CatalogItemType,
      category: '',
      description: '',
      storage_location: '',
      purchase_unit: '',
      usage_unit: '',
      cost_per_purchase_unit: 0,
      conversion_factor: 0,
      initial_stock: 0,
      low_stock_threshold: 0,
    };
  }

  const TYPE_OPTIONS: { value: CatalogItemType; label: string; icon: AppStrokeIconName; hint: string }[] = [
    { value: 'raw_ingredient', label: 'Raw Ingredient', icon: 'catalog-raw', hint: 'Base items you buy and use in recipes (flour, oil, chicken)' },
    { value: 'wip', label: 'Work-in-Progress', icon: 'catalog-wip', hint: 'Prepped items made from raw ingredients (dough, sauce, marinade)' },
    { value: 'finished_good', label: 'Finished Good', icon: 'catalog-finished', hint: 'Ready-to-sell products (bottled sauce, packaged dessert)' },
    { value: 'supplies', label: 'Supplies', icon: 'catalog-supplies', hint: 'Non-food items (napkins, gloves, cleaning products)' },
  ];

  const STEP_TITLES = [
    { num: 1, title: 'Basic Info' },
    { num: 2, title: 'Item Type' },
    { num: 3, title: 'Units & Cost' },
    { num: 4, title: 'Stock Setup' },
  ];

  function typeLabel(t: CatalogItemType) {
    return TYPE_OPTIONS.find((o) => o.value === t)?.label ?? t;
  }
  function typeIcon(t: CatalogItemType): AppStrokeIconName {
    return TYPE_OPTIONS.find((o) => o.value === t)?.icon ?? 'clipboard-list';
  }

  // ── Smart unit conversion engine ──

  const PACKAGING_SYMBOLS = new Set(['box', 'bag', 'btl', 'can', 'pack', 'case']);

  const GROUP_PREFERRED: Record<string, string> = {
    weight: 'kg', volume: 'L', count: 'pc', portion: 'ptn', packaging: 'pc',
  };

  function isPackagingUnit(symbol: string): boolean {
    return PACKAGING_SYMBOLS.has(symbol);
  }

  function getGroupUnits(symbol: string): StandardUnit[] {
    const found = standardUnits.find(u => u.symbol === symbol);
    if (!found) return [];
    return standardUnits.filter(su => su.group === found.group && !isPackagingUnit(su.symbol));
  }

  // Content-size inputs for packaging mode (e.g. "1 Bottle = 5 Liters")
  let contentAmount = 0;
  let contentUnit = '';

  /** Step 4: enter initial stock as purchase units (auto × conversion) or directly as usage (inventory) units */
  let initialStockInputMode: 'purchase' | 'usage' = 'purchase';

  type ConversionMode = 'none' | 'auto' | 'packaging' | 'manual';

  $: needsConversion = form.purchase_unit !== '' && form.usage_unit !== '' && form.purchase_unit !== form.usage_unit;

  $: conversionMode = ((): ConversionMode => {
    if (!needsConversion) return 'none';
    const pu = form.purchase_unit, uu = form.usage_unit;
    if (!isPackagingUnit(pu) && !isPackagingUnit(uu) && getKnownConversionFactor(pu, uu) !== null) return 'auto';
    if (isPackagingUnit(pu) && !isPackagingUnit(uu)) return 'packaging';
    return 'manual';
  })();

  $: autoFactor = conversionMode === 'auto' ? getKnownConversionFactor(form.purchase_unit, form.usage_unit) : null;
  $: helperUnits = conversionMode === 'packaging' ? getGroupUnits(form.usage_unit) : [];

  $: if (conversionMode === 'packaging' && helperUnits.length > 0 && !contentUnit) {
    const group = standardUnits.find(u => u.symbol === form.usage_unit)?.group;
    contentUnit = (group && GROUP_PREFERRED[group]) || form.usage_unit;
  }

  $: {
    if (conversionMode === 'auto' && autoFactor !== null) {
      form.conversion_factor = autoFactor;
    } else if (conversionMode === 'packaging' && contentAmount > 0 && contentUnit) {
      if (contentUnit === form.usage_unit) {
        form.conversion_factor = contentAmount;
      } else {
        const bridge = getKnownConversionFactor(contentUnit, form.usage_unit);
        form.conversion_factor = bridge !== null ? contentAmount * bridge : 0;
      }
    }
  }

  $: costPerUsageUnit = needsConversion && form.conversion_factor > 0 && form.cost_per_purchase_unit > 0
    ? form.cost_per_purchase_unit / form.conversion_factor
    : form.purchase_unit && form.purchase_unit === form.usage_unit && form.cost_per_purchase_unit > 0
      ? form.cost_per_purchase_unit
      : null;

  function formatUsageUnitCost(value: number): string {
    return `${getCurrencySymbol(branchCurrency)}${value.toLocaleString(undefined, {
      minimumFractionDigits: 6,
      maximumFractionDigits: 6,
    })}`;
  }

  /**
   * Inventory quantity is always stored in usage units.
   * - Purchase mode: value × conversion_factor when units differ.
   * - Usage mode: value is already usage units (no multiply).
   */
  $: initialStockUsageQty = (() => {
    const raw = Number(form.initial_stock);
    if (!Number.isFinite(raw) || raw < 0) return 0;
    if (!needsConversion) return raw;
    if (initialStockInputMode === 'usage') return raw;
    const f = Number(form.conversion_factor);
    if (!Number.isFinite(f) || f <= 0) return 0;
    return raw * f;
  })();

  /** When entering in usage mode, show equivalent purchase units if conversion is known */
  $: initialStockPurchaseEquivalent =
    needsConversion &&
    initialStockInputMode === 'usage' &&
    Number(form.conversion_factor) > 0 &&
    Number(form.initial_stock) > 0
      ? Number(form.initial_stock) / Number(form.conversion_factor)
      : null;

  function switchInitialStockMode(next: 'purchase' | 'usage') {
    if (next === initialStockInputMode) return;
    const n = Number(form.initial_stock);
    const f = Number(form.conversion_factor);
    if (needsConversion && f > 0 && Number.isFinite(n)) {
      if (initialStockInputMode === 'purchase' && next === 'usage') {
        form.initial_stock = n * f;
      } else if (initialStockInputMode === 'usage' && next === 'purchase') {
        form.initial_stock = n / f;
      }
    }
    initialStockInputMode = next;
  }

  function unitNameFor(symbol: string): string {
    const raw = (symbol ?? '').trim();
    if (!raw) return raw;
    const canon = canonicalUnitSymbol(raw);
    const u =
      standardUnits.find((x) => x.symbol === raw) ??
      standardUnits.find((x) => x.symbol === canon) ??
      standardUnits.find((x) => canonicalUnitSymbol(x.symbol) === canon) ??
      standardUnits.find((x) => x.symbol.toLowerCase() === raw.toLowerCase());
    return u ? u.name : raw;
  }

  function resetConversionInputs() {
    contentAmount = 0;
    contentUnit = '';
    form.conversion_factor = 0;
  }

  onMount(() => {
    if (typeof window !== 'undefined') {
      const savedPerPageRaw = window.localStorage.getItem(PER_PAGE_STORAGE_KEY);
      const savedPerPage = Number(savedPerPageRaw);
      if (PER_PAGE_OPTIONS.includes(savedPerPage as (typeof PER_PAGE_OPTIONS)[number])) {
        perPage = savedPerPage;
      } else {
      const vw = window.innerWidth;
      const net = (navigator as Navigator & { connection?: { effectiveType?: string } }).connection?.effectiveType ?? '';
      const slowNet = net.includes('2g') || net.includes('3g');
      if (slowNet) perPage = 8;
      else if (vw <= 768) perPage = 15;
      else if (vw <= 1024) perPage = 15;
      }
    }
    loadAll();
    return () => {
      if (searchDebounce) clearTimeout(searchDebounce);
    };
  });

  async function loadUnits() {
    if (unitsLoaded) return;
    try {
      const res = await unitService.getAll();
      standardUnits = res.data?.units ?? [];
      unitsLoaded = true;
    } catch { /* units are optional enhancement */ }
  }

  async function ensureUnitsLoaded() {
    if (!unitsLoaded) await loadUnits();
  }

  $: unitsByGroup = standardUnits.reduce((acc, u) => {
    if (!acc[u.group]) acc[u.group] = [];
    acc[u.group].push(u);
    return acc;
  }, {} as Record<string, StandardUnit[]>);

  $: unitsByGroupWithTin = (() => {
    const out: Record<string, StandardUnit[]> = Object.fromEntries(
      Object.entries(unitsByGroup).map(([group, units]) => [group, [...units]])
    );
    const packaging = out['packaging'] ?? [];
    const hasTin = packaging.some((u) => u.symbol.toLowerCase() === 'tin');
    const hasCarton = packaging.some((u) => u.symbol.toLowerCase() === 'carton');
    if (!hasTin) {
      out['packaging'] = [
        ...packaging,
        {
          id: 'local-tin',
          name: 'Tin',
          symbol: 'tin',
          group: 'packaging',
        } as StandardUnit,
      ];
    } else {
      out['packaging'] = [...packaging];
    }
    if (!hasCarton) {
      out['packaging'] = [
        ...(out['packaging'] ?? []),
        {
          id: 'local-carton',
          name: 'Carton',
          symbol: 'carton',
          group: 'packaging',
        } as StandardUnit,
      ];
    }
    return out;
  })();

  async function loadAll() {
    const token = ++latestLoadToken;
    isLoading = true;
    try {
      const res = await catalogService.getAll(activeType || undefined, search || undefined, currentPage, perPage);
      if (token !== latestLoadToken) return;
      items = res.data;
      currentPage = res.current_page;
      lastPage = res.last_page;
      total = res.total;
    } catch (e: any) {
      console.error('Catalog load error:', e);
    } finally {
      isLoading = false;
    }
  }

  function setType(t: CatalogItemType | '') {
    activeType = t;
    currentPage = 1;
    loadAll();
  }

  function doSearch() {
    currentPage = 1;
    if (searchDebounce) clearTimeout(searchDebounce);
    searchDebounce = setTimeout(() => {
      void loadAll();
    }, 350);
  }

  function goPage(p: number) {
    if (p < 1 || p > lastPage) return;
    currentPage = p;
    loadAll();
  }

  function changePerPage(next: number) {
    if (!PER_PAGE_OPTIONS.includes(next as (typeof PER_PAGE_OPTIONS)[number])) return;
    perPage = next;
    currentPage = 1;
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(PER_PAGE_STORAGE_KEY, String(next));
    }
    void loadAll();
  }

  async function openCreate() {
    await ensureUnitsLoaded();
    editing = null;
    form = resetForm();
    contentAmount = 0;
    contentUnit = '';
    initialStockInputMode = 'purchase';
    formError = '';
    step = 1;
    showModal = true;
  }

  async function openEdit(item: CatalogItem) {
    await ensureUnitsLoaded();
    editing = item;
    form = {
      name: item.name,
      sku: item.sku ?? '',
      item_type: item.item_type,
      category: item.category ?? '',
      description: item.description ?? '',
      storage_location: item.storage_location ?? '',
      purchase_unit: item.purchase_unit ?? '',
      usage_unit: item.usage_unit ?? '',
      cost_per_purchase_unit: item.cost_per_purchase_unit ?? 0,
      conversion_factor: 0,
      initial_stock: 0,
      low_stock_threshold: 0,
    };
    contentAmount = 0;
    contentUnit = '';
    initialStockInputMode = 'purchase';
    formError = '';
    step = 1;
    showModal = true;
  }

  function validateStep(s: number): string | null {
    if (s === 1) {
      if (!form.name.trim()) return 'Item name is required.';
    }
    if (s === 3) {
      if (needsConversion && conversionMode !== 'auto' && (!form.conversion_factor || form.conversion_factor <= 0)) {
        if (conversionMode === 'packaging') {
          return `Please enter the size of 1 ${unitNameFor(form.purchase_unit)} to calculate the conversion.`;
        }
        return `Conversion factor is required when Purchase Unit (${unitNameFor(form.purchase_unit)}) differs from Usage Unit (${unitNameFor(form.usage_unit)}).`;
      }
    }
    if (s === 4) {
      if (
        !editing &&
        needsConversion &&
        initialStockInputMode === 'purchase' &&
        Number(form.initial_stock) > 0 &&
        !(Number(form.conversion_factor) > 0)
      ) {
        return 'Complete unit conversion in step 3 to convert initial stock from purchase units, or switch to “Usage unit” entry.';
      }
    }
    return null;
  }

  function nextStep() {
    const err = validateStep(step);
    if (err) { formError = err; return; }
    formError = '';
    if (step < TOTAL_STEPS) step++;
  }

  function prevStep() {
    formError = '';
    if (step > 1) step--;
  }

  function goToStep(s: number) {
    if (s < step) {
      formError = '';
      step = s;
      return;
    }
    for (let i = step; i < s; i++) {
      const err = validateStep(i);
      if (err) { formError = err; step = i; return; }
    }
    formError = '';
    step = s;
  }

  async function handleSave() {
    for (let i = 1; i <= TOTAL_STEPS; i++) {
      const err = validateStep(i);
      if (err) { formError = err; step = i; return; }
    }

    saving = true;
    formError = '';
    try {
      const parsedCost = Number(form.cost_per_purchase_unit);
      const catalogPayload = {
        name: form.name,
        sku: form.sku || undefined,
        item_type: form.item_type,
        category: form.category || undefined,
        description: form.description || undefined,
        storage_location:
          form.storage_location.trim() === ''
            ? editing
              ? null
              : undefined
            : form.storage_location.trim(),
        purchase_unit: form.purchase_unit ? canonicalUnitSymbol(form.purchase_unit) : undefined,
        usage_unit: form.usage_unit ? canonicalUnitSymbol(form.usage_unit) : undefined,
        cost_per_purchase_unit: Number.isFinite(parsedCost) ? parsedCost : undefined,
      };

      let catalogItem: CatalogItem;

      if (editing) {
        const res = await catalogService.update(editing.id, catalogPayload);
        catalogItem = res.data;
      } else {
        const { storage_location: sl, ...createRest } = catalogPayload;
        const createPayload = {
          ...createRest,
          ...(sl != null && sl !== '' ? { storage_location: sl } : {}),
        };
        const res = await catalogService.create(createPayload);
        catalogItem = res.data;
      }

      // Create unit conversion if units differ and factor is set
      if (needsConversion && form.conversion_factor > 0) {
        try {
          await catalogService.createConversion({
            catalog_item_id: catalogItem.id,
            from_unit: canonicalUnitSymbol(form.purchase_unit),
            to_unit: canonicalUnitSymbol(form.usage_unit),
            factor: form.conversion_factor,
          });
        } catch { /* conversion creation is best-effort */ }
      }

      // Create inventory item with stock/threshold (only on create, not edit)
      if (!editing && (initialStockUsageQty > 0 || form.low_stock_threshold > 0)) {
        const branchId = $activeBranch?.id;
        if (branchId) {
          await inventoryService.create({
            catalog_item_id: catalogItem.id,
            branch_id: branchId,
            quantity: initialStockUsageQty,
            unit: canonicalUnitSymbol(form.usage_unit || form.purchase_unit || 'pc'),
            low_stock_threshold: form.low_stock_threshold > 0 ? form.low_stock_threshold : undefined,
          });
        }
      }

      showModal = false;
      currentPage = 1;
      await loadAll();
    } catch (e: any) {
      formError = e?.body?.message ?? e.message ?? 'Failed to save.';
    } finally {
      saving = false;
    }
  }

  async function handleDelete(item: CatalogItem) {
    if (!confirm(`Delete "${item.name}"? This cannot be undone.`)) return;
    try {
      await catalogService.delete(item.id);
      await loadAll();
    } catch (e: any) {
      alert(e?.body?.message ?? e.message ?? 'Delete failed.');
    }
  }
</script>

<svelte:head>
  <title>Inventory Catalog | DigiDining</title>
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
        <h1 class="hero-title">Item Catalog</h1>
        <p class="hero-sub">Master list of ingredients, supplies, and products across all branches. Define item types, purchase & usage units, and cost tracking.</p>
      </div>
      <div class="hero-stats">
        <div class="stat-block">
          <span class="stat-num">{total}</span>
          <span class="stat-lbl">Total Items</span>
        </div>
      </div>
    </section>

    <section class="toolbar-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
      <div class="filter-tabs">
        <button class:active={activeType === ''} on:click={() => setType('')}>All</button>
        {#each TYPE_OPTIONS as t}
          <button type="button" class="filter-tab" class:active={activeType === t.value} on:click={() => setType(t.value)}>
            <AppStrokeIcon name={t.icon} size={16} strokeWidth={2} />
            <span>{t.label}</span>
          </button>
        {/each}
      </div>
      <div class="toolbar-actions">
        <label class="per-page-select bento-item" for="catalog-per-page">
          <span>Rows</span>
          <select
            id="catalog-per-page"
            value={perPage}
            on:change={(e) => changePerPage(Number((e.currentTarget as HTMLSelectElement).value))}
            aria-label="Rows per page"
          >
            {#each PER_PAGE_OPTIONS as opt}
              <option value={opt}>{opt}</option>
            {/each}
          </select>
        </label>
        <div class="search-box bento-item">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="text" placeholder="Search name or SKU..." bind:value={search} on:input={doSearch} />
        </div>
        <button class="btn-primary" on:click={openCreate}>+ Add Item</button>
      </div>
    </section>

    {#if isLoading}
      <div class="sk-root" in:fade>
        <div class="sk sk-card" style="height:48px;margin-bottom:8px;"></div>
        {#each Array(5) as _}
          <div class="sk sk-card" style="height:52px;margin-bottom:4px;"></div>
        {/each}
      </div>
    {:else if items.length === 0}
      <div class="items-empty bento-item" in:fly={{ y: 15, duration: 400 }}>
        <span class="items-empty-ico" aria-hidden="true"><AppStrokeIcon name="clipboard-list" size={48} strokeWidth={1.5} /></span>
        <h3>No catalog items found</h3>
        <p>Add items to build your master ingredient & supply catalog.</p>
      </div>
    {:else}
      <div class="table-wrap" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        <table class="table-recipes">
          <thead>
            <tr>
              <th>Name</th>
              <th>SKU</th>
              <th>Type</th>
              <th>Category</th>
              <th>Location</th>
              <th>Purchase Unit</th>
              <th>Usage Unit</th>
              <th>Cost / Purchase</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            {#each items as item (item.id)}
              <tr in:fade={{ duration: 150 }}>
                <td class="td-name" data-label="Name">
                  <span class="type-dot" aria-hidden="true"><AppStrokeIcon name={typeIcon(item.item_type)} size={18} strokeWidth={2} /></span>
                  <span>{item.name}</span>
                </td>
                <td class="td-mono" data-label="SKU">{item.sku ?? '—'}</td>
                <td data-label="Type"><span class="badge badge--neutral">{typeLabel(item.item_type)}</span></td>
                <td data-label="Category">{item.category ?? '—'}</td>
                <td class="td-location" data-label="Location" title={item.storage_location ?? ''}>{item.storage_location?.trim() ? (item.storage_location.length > 28 ? item.storage_location.slice(0, 28) + '…' : item.storage_location) : '—'}</td>
                <td data-label="Purchase Unit">{item.purchase_unit ?? '—'}</td>
                <td data-label="Usage Unit">{item.usage_unit ?? '—'}</td>
                <td class="td-cost" data-label="Cost / Purchase">{item.cost_per_purchase_unit != null ? $moneyDisplay.format(item.cost_per_purchase_unit) : '—'}</td>
                <td class="td-actions" data-label="Actions" on:click|stopPropagation>
                  <button class="action-btn" on:click={() => openEdit(item)} title="Edit" aria-label="Edit"><AppStrokeIcon name="pencil" size={16} strokeWidth={2.25} /></button>
                  <button class="action-btn action-btn--danger" on:click={() => handleDelete(item)} title="Delete" aria-label="Delete"><AppStrokeIcon name="trash" size={16} strokeWidth={2.25} /></button>
                </td>
              </tr>
            {/each}
          </tbody>
        </table>
      </div>

      {#if lastPage > 1}
        <div class="pagination-row">
          <button class="btn-outline btn--sm" disabled={currentPage <= 1} on:click={() => goPage(currentPage - 1)}>Prev</button>
          <span class="pg-info">Page {currentPage} of {lastPage} ({total} items)</span>
          <button class="btn-outline btn--sm" disabled={currentPage >= lastPage} on:click={() => goPage(currentPage + 1)}>Next</button>
        </div>
      {/if}
    {/if}
  </div>
</div>

{#if showModal}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" transition:fade={{ duration: 200 }}>
    <div class="modal-card bento-item" in:fly={{ y: 30, duration: 350 }}>
      <div class="modal-header">
        <h2>{editing ? 'Edit Catalog Item' : 'Add Catalog Item'}</h2>
        <button type="button" class="modal-close" on:click={() => (showModal = false)} aria-label="Close"><AppStrokeIcon name="close" size={22} strokeWidth={2.25} /></button>
      </div>

      <!-- Step indicator -->
      <div class="step-indicator">
        {#each STEP_TITLES as s}
          <button
            type="button"
            class="step-dot"
            class:step-dot--active={step === s.num}
            class:step-dot--done={step > s.num}
            on:click={() => goToStep(s.num)}
          >
            <span class="step-dot-num">
              {#if step > s.num}
                <AppStrokeIcon name="check" size={14} strokeWidth={2.5} />
              {:else}
                {s.num}
              {/if}
            </span>
            <span class="step-dot-label">{s.title}</span>
          </button>
          {#if s.num < TOTAL_STEPS}
            <div class="step-line" class:step-line--done={step > s.num}></div>
          {/if}
        {/each}
      </div>

      <form on:submit|preventDefault={handleSave} class="page-form modal-form">
        {#if formError}
          <div class="alert-error">{formError}</div>
        {/if}

        <!-- STEP 1: Basic Info -->
        {#if step === 1}
          <div class="form-section" in:fly={{ x: 20, duration: 250 }}>
            <div class="form-section-header">
              <span class="form-section-num">1</span>
              <div>
                <h3 class="form-section-title">Basic Info</h3>
                <p class="form-section-hint">What is this item? Give it a clear name so your team can find it easily.</p>
              </div>
            </div>

            <div class="field">
              <label for="cf-name">Item Name <span class="required">*</span></label>
              <input id="cf-name" type="text" bind:value={form.name} placeholder="e.g. Olive Oil, Chicken Breast, Napkins..." />
            </div>

            <div class="input-group">
              <div class="field">
                <label for="cf-sku">SKU / Code</label>
                <input id="cf-sku" type="text" bind:value={form.sku} placeholder="e.g. OIL-001" />
                <span class="field-hint">Optional internal code for this item</span>
              </div>
              <div class="field">
                <label for="cf-category">Category</label>
                <input id="cf-category" type="text" bind:value={form.category} placeholder="e.g. Dairy, Meat, Cleaning" />
                <span class="field-hint">Group similar items together</span>
              </div>
            </div>

            <div class="field">
              <label for="cf-desc">Description</label>
              <textarea id="cf-desc" bind:value={form.description} placeholder="e.g. Extra-virgin, cold-pressed. Preferred brand: BrandX" rows="2"></textarea>
              <span class="field-hint">Any notes about quality, brand preference, etc.</span>
            </div>
          </div>
        {/if}

        <!-- STEP 2: Item Type -->
        {#if step === 2}
          <div class="form-section" in:fly={{ x: 20, duration: 250 }}>
            <div class="form-section-header">
              <span class="form-section-num">2</span>
              <div>
                <h3 class="form-section-title">Item Type</h3>
                <p class="form-section-hint">Select what kind of item this is. This helps organize your inventory.</p>
              </div>
            </div>

            <div class="type-picker">
              {#each TYPE_OPTIONS as t}
                <button
                  type="button"
                  class="type-card"
                  class:type-card--active={form.item_type === t.value}
                  on:click={() => (form.item_type = t.value)}
                >
                  <span class="type-card-icon" aria-hidden="true"><AppStrokeIcon name={t.icon} size={28} strokeWidth={1.75} /></span>
                  <span class="type-card-label">{t.label}</span>
                  <span class="type-card-hint">{t.hint}</span>
                </button>
              {/each}
            </div>

            {#if form.item_type === 'supplies'}
              <div class="info-callout">
                <span class="info-callout-icon" aria-hidden="true"><AppStrokeIcon name="sparkles" size={20} strokeWidth={2} /></span>
                <span>Supplies can be purchased and tracked without needing a recipe. Great for napkins, cleaning products, gloves, etc.</span>
              </div>
            {/if}
          </div>
        {/if}

        <!-- STEP 3: Units & Cost -->
        {#if step === 3}
          <div class="form-section" in:fly={{ x: 20, duration: 250 }}>
            <div class="form-section-header">
              <span class="form-section-num">3</span>
              <div>
                <h3 class="form-section-title">Units & Cost</h3>
                <p class="form-section-hint">How do you buy this item vs. how you use it in the kitchen?</p>
              </div>
            </div>

            <div class="input-group">
              <div class="field">
                <label for="cf-purchase-unit">Purchase Unit</label>
                <select id="cf-purchase-unit" bind:value={form.purchase_unit} on:change={resetConversionInputs}>
                  <option value="">-- Select --</option>
                  {#each Object.entries(unitsByGroupWithTin) as [group, units]}
                    <optgroup label={group.charAt(0).toUpperCase() + group.slice(1)}>
                      {#each units as u}
                        <option value={u.symbol}>{u.name} ({u.symbol})</option>
                      {/each}
                    </optgroup>
                  {/each}
                </select>
                <span class="field-hint">The unit when you buy it (e.g. Case, Bottle, Kg)</span>
              </div>
              <div class="field">
                <label for="cf-usage-unit">Usage Unit</label>
                <select id="cf-usage-unit" bind:value={form.usage_unit} on:change={resetConversionInputs}>
                  <option value="">-- Select --</option>
                  {#each Object.entries(unitsByGroupWithTin) as [group, units]}
                    <optgroup label={group.charAt(0).toUpperCase() + group.slice(1)}>
                      {#each units as u}
                        <option value={u.symbol}>{u.name} ({u.symbol})</option>
                      {/each}
                    </optgroup>
                  {/each}
                </select>
                <span class="field-hint">The unit when you use it in recipes (e.g. g, mL)</span>
              </div>
            </div>

            <!-- SAME UNITS: no conversion needed -->
            {#if form.purchase_unit && form.usage_unit && form.purchase_unit === form.usage_unit}
              <div class="info-callout">
                <span class="info-callout-icon info-callout-icon--ok" aria-hidden="true"><AppStrokeIcon name="check" size={20} strokeWidth={2.5} /></span>
                <span>Purchase and usage units are the same &mdash; no conversion needed.</span>
              </div>
            {/if}

            <!-- AUTO CONVERSION: standard measurement (kg→g, L→mL, etc.) -->
            {#if conversionMode === 'auto' && autoFactor !== null}
              <div class="auto-conversion" in:fly={{ y: 10, duration: 200 }}>
                <div class="auto-conversion-badge">AUTO-CONVERTED</div>
                <div class="auto-conversion-result">
                  1 {unitNameFor(form.purchase_unit)} = {autoFactor.toLocaleString()} {unitNameFor(form.usage_unit)}
                </div>
                <span class="field-hint">Standard conversion applied automatically. No manual input needed.</span>
              </div>
            {/if}

            <!-- PACKAGING CONVERSION: Bottle→mL, Case→kg, etc. -->
            {#if conversionMode === 'packaging'}
              <div class="conversion-block" in:fly={{ y: 10, duration: 200 }}>
                <div class="conversion-block-title">What is the size of 1 {unitNameFor(form.purchase_unit)}?</div>
                <div class="content-input-row">
                  <span class="content-label">1 {unitNameFor(form.purchase_unit)} contains</span>
                  <input
                    class="content-input"
                    type="number"
                    step="any"
                    min="0.001"
                    on:wheel|preventDefault
                    bind:value={contentAmount}
                    placeholder="e.g. 5"
                  />
                  <select class="content-select" bind:value={contentUnit}>
                    {#each helperUnits as u}
                      <option value={u.symbol}>{u.name} ({u.symbol})</option>
                    {/each}
                  </select>
                </div>
                {#if form.conversion_factor > 0 && contentAmount > 0}
                  <div class="conversion-result" in:fade={{ duration: 150 }}>
                    <span class="conversion-result-eq">=</span>
                    <span class="conversion-result-val">{form.conversion_factor.toLocaleString()} {unitNameFor(form.usage_unit)}</span>
                    <span class="conversion-result-per">per {unitNameFor(form.purchase_unit)}</span>
                  </div>
                {/if}
                {#if contentAmount > 0 && contentUnit !== form.usage_unit && getKnownConversionFactor(contentUnit, form.usage_unit) !== null}
                  <span class="field-hint">
                    Converted: {contentAmount} {unitNameFor(contentUnit)} &times; {getKnownConversionFactor(contentUnit, form.usage_unit)?.toLocaleString()} = {form.conversion_factor.toLocaleString()} {unitNameFor(form.usage_unit)}
                  </span>
                {/if}
              </div>
            {/if}

            <!-- MANUAL CONVERSION: fallback for uncommon combos -->
            {#if conversionMode === 'manual'}
              <div class="conversion-block" in:fly={{ y: 10, duration: 200 }}>
                <div class="field">
                  <label for="cf-conversion">
                    Conversion Factor <span class="required">*</span>
                  </label>
                  <input
                    id="cf-conversion"
                    type="number"
                    step="0.000001"
                    min="0.000001"
                    on:wheel|preventDefault
                    bind:value={form.conversion_factor}
                    placeholder="e.g. 10000"
                  />
                  <span class="field-hint">
                    How many <strong>{unitNameFor(form.usage_unit)}</strong> are in 1 <strong>{unitNameFor(form.purchase_unit)}</strong>?
                  </span>
                </div>
              </div>
            {/if}

            <div class="field">
              <label for="cf-cost">Cost per Purchase Unit</label>
              <div class="cost-input-wrap">
                <span class="cost-prefix">{getCurrencySymbol(branchCurrency)}</span>
                <input id="cf-cost" type="number" step="0.000001" min="0" on:wheel|preventDefault bind:value={form.cost_per_purchase_unit} placeholder="0.000000" />
              </div>
              <span class="field-hint">
                {#if form.purchase_unit}
                  Price you pay per {unitNameFor(form.purchase_unit)}
                {:else}
                  How much you pay per purchase unit
                {/if}
              </span>
            </div>

            {#if costPerUsageUnit !== null}
              <div class="calculated-cost" in:fade={{ duration: 200 }}>
                <div class="calculated-cost-label">Calculated Cost per {unitNameFor(form.usage_unit || form.purchase_unit)}</div>
                <div class="calculated-cost-value">{formatUsageUnitCost(costPerUsageUnit)}</div>
                <span class="field-hint">This is what the system uses for recipe costing. Does this look right?</span>
              </div>
            {/if}
          </div>
        {/if}

        <!-- STEP 4: Stock Setup -->
        {#if step === 4}
          <div class="form-section" in:fly={{ x: 20, duration: 250 }}>
            <div class="form-section-header">
              <span class="form-section-num">4</span>
              <div>
                <h3 class="form-section-title">Stock Setup</h3>
                <p class="form-section-hint">
                  {#if editing}
                    Review your item and save changes.
                  {:else}
                    Already have some of this in the kitchen? Set your starting stock now to save time.
                  {/if}
                </p>
              </div>
            </div>

            <div class="field field--full">
              <label for="cf-storage-location">Restaurant location</label>
              <input
                id="cf-storage-location"
                type="text"
                bind:value={form.storage_location}
                placeholder="e.g. Walk-in fridge A, Dry store shelf 3, Prep station"
                maxlength="255"
              />
              <span class="field-hint">Where this item is kept so staff can find it quickly.</span>
            </div>

            {#if !editing}
              <div class="input-group">
                <div class="field">
                  <label for="cf-initial-stock">Initial Stock Level</label>
                  {#if needsConversion && form.purchase_unit && form.usage_unit}
                    <div class="initial-stock-mode-toggle" role="group" aria-label="Initial stock input unit">
                      <button
                        type="button"
                        class="initial-stock-mode-btn"
                        class:initial-stock-mode-btn--active={initialStockInputMode === 'purchase'}
                        on:click={() => switchInitialStockMode('purchase')}
                      >
                        Purchase unit
                      </button>
                      <button
                        type="button"
                        class="initial-stock-mode-btn"
                        class:initial-stock-mode-btn--active={initialStockInputMode === 'usage'}
                        on:click={() => switchInitialStockMode('usage')}
                      >
                        Usage unit
                      </button>
                    </div>
                  {/if}
                  <input id="cf-initial-stock" type="number" step="0.000001" min="0" on:wheel|preventDefault bind:value={form.initial_stock} placeholder="0.000000" />
                  {#if needsConversion && form.purchase_unit && form.usage_unit}
                    {#if initialStockInputMode === 'purchase'}
                      <span class="field-hint">
                        Enter on-hand quantity in <strong>{unitNameFor(form.purchase_unit)}</strong>. Inventory is tracked in
                        <strong>{unitNameFor(form.usage_unit)}</strong>
                        {#if Number(form.conversion_factor) > 0}
                          — we multiply by your conversion from step 3.
                        {:else}
                          — set conversion in step 3, or switch to <strong>Usage unit</strong> to type stock directly.
                        {/if}
                      </span>
                      {#if Number(form.conversion_factor) > 0 && Number(form.initial_stock) > 0}
                        <div class="initial-stock-convert" in:fade={{ duration: 150 }}>
                          <span class="initial-stock-convert-eq">≈</span>
                          <span class="initial-stock-convert-val">
                            {initialStockUsageQty.toLocaleString(undefined, { maximumFractionDigits: 6 })}
                          </span>
                          <span class="initial-stock-convert-unit">{unitNameFor(form.usage_unit)}</span>
                          <span class="initial-stock-convert-meta">on hand (inventory / usage unit)</span>
                        </div>
                      {/if}
                    {:else}
                      <span class="field-hint">
                        Enter on-hand quantity directly in <strong>{unitNameFor(form.usage_unit)}</strong> (same unit recipes and
                        inventory use). No conversion step applied to this number.
                      </span>
                      {#if initialStockPurchaseEquivalent !== null && initialStockPurchaseEquivalent > 0}
                        <div class="initial-stock-convert initial-stock-convert--to-purchase" in:fade={{ duration: 150 }}>
                          <span class="initial-stock-convert-eq">≈</span>
                          <span class="initial-stock-convert-val">
                            {initialStockPurchaseEquivalent.toLocaleString(undefined, { maximumFractionDigits: 6 })}
                          </span>
                          <span class="initial-stock-convert-unit">{unitNameFor(form.purchase_unit)}</span>
                          <span class="initial-stock-convert-meta">purchase units (reference)</span>
                        </div>
                      {/if}
                    {/if}
                  {:else}
                    <span class="field-hint">
                      How many {unitNameFor(form.usage_unit || form.purchase_unit || 'units')} do you have right now?
                    </span>
                  {/if}
                </div>
                <div class="field">
                  <label for="cf-low-stock">Low Stock Alert</label>
                  <input id="cf-low-stock" type="number" step="0.000001" min="0" on:wheel|preventDefault bind:value={form.low_stock_threshold} placeholder="0.000000" />
                  <span class="field-hint">
                    In <strong>{unitNameFor(form.usage_unit || form.purchase_unit || 'units')}</strong> — alert when on-hand stock
                    (tracked in that unit) drops below this level
                  </span>
                </div>
              </div>

            {/if}

            <!-- Summary card -->
            <div class="summary-card">
              <h4 class="summary-title">Review</h4>
              <div class="summary-grid">
                <div class="summary-row">
                  <span class="summary-label">Name</span>
                  <span class="summary-value">{form.name || '—'}</span>
                </div>
                <div class="summary-row">
                  <span class="summary-label">Type</span>
                  <span class="summary-value summary-value--row">
                    <AppStrokeIcon name={typeIcon(form.item_type)} size={18} strokeWidth={2} />
                    {typeLabel(form.item_type)}
                  </span>
                </div>
                {#if form.sku}
                  <div class="summary-row">
                    <span class="summary-label">SKU</span>
                    <span class="summary-value">{form.sku}</span>
                  </div>
                {/if}
                {#if form.category}
                  <div class="summary-row">
                    <span class="summary-label">Category</span>
                    <span class="summary-value">{form.category}</span>
                  </div>
                {/if}
                {#if form.storage_location?.trim()}
                  <div class="summary-row">
                    <span class="summary-label">Restaurant location</span>
                    <span class="summary-value">{form.storage_location.trim()}</span>
                  </div>
                {/if}
                {#if form.purchase_unit}
                  <div class="summary-row">
                    <span class="summary-label">Purchase Unit</span>
                    <span class="summary-value">{unitNameFor(form.purchase_unit)} ({form.purchase_unit})</span>
                  </div>
                {/if}
                {#if form.usage_unit}
                  <div class="summary-row">
                    <span class="summary-label">Usage Unit</span>
                    <span class="summary-value">{unitNameFor(form.usage_unit)} ({form.usage_unit})</span>
                  </div>
                {/if}
                {#if needsConversion && form.conversion_factor > 0}
                  <div class="summary-row">
                    <span class="summary-label">Conversion</span>
                    <span class="summary-value">1 {unitNameFor(form.purchase_unit)} = {form.conversion_factor} {unitNameFor(form.usage_unit)}</span>
                  </div>
                {/if}
                {#if form.cost_per_purchase_unit > 0}
                  <div class="summary-row">
                    <span class="summary-label">Cost / {unitNameFor(form.purchase_unit || 'unit')}</span>
                    <span class="summary-value">{$moneyDisplay.format(form.cost_per_purchase_unit)}</span>
                  </div>
                {/if}
                {#if costPerUsageUnit !== null}
                  <div class="summary-row summary-row--highlight">
                    <span class="summary-label">Cost / {unitNameFor(form.usage_unit || form.purchase_unit)}</span>
                    <span class="summary-value">{formatUsageUnitCost(costPerUsageUnit)}</span>
                  </div>
                {/if}
                {#if !editing && (Number(form.initial_stock) > 0 || form.low_stock_threshold > 0)}
                  <div class="summary-row">
                    <span class="summary-label">Initial Stock</span>
                    <span class="summary-value">
                      {#if Number(form.initial_stock) > 0}
                        {#if needsConversion && initialStockInputMode === 'purchase' && Number(form.conversion_factor) > 0}
                          {form.initial_stock} {unitNameFor(form.purchase_unit)} → {initialStockUsageQty.toLocaleString(undefined, { maximumFractionDigits: 6 })}
                          {unitNameFor(form.usage_unit)}
                        {:else if needsConversion && initialStockInputMode === 'usage'}
                          {form.initial_stock} {unitNameFor(form.usage_unit)} on hand
                          {#if initialStockPurchaseEquivalent !== null && initialStockPurchaseEquivalent > 0}
                            (≈ {initialStockPurchaseEquivalent.toLocaleString(undefined, { maximumFractionDigits: 6 })}
                            {unitNameFor(form.purchase_unit)})
                          {/if}
                        {:else}
                          {form.initial_stock} {unitNameFor(form.usage_unit || form.purchase_unit || 'units')}
                        {/if}
                      {:else}
                        —
                      {/if}
                    </span>
                  </div>
                {/if}
                {#if !editing && form.low_stock_threshold > 0}
                  <div class="summary-row">
                    <span class="summary-label">Low Stock Alert</span>
                    <span class="summary-value">Below {form.low_stock_threshold} {unitNameFor(form.usage_unit || form.purchase_unit || 'units')}</span>
                  </div>
                {/if}
              </div>
            </div>
          </div>
        {/if}

        <!-- Footer with step navigation -->
        <div class="modal-footer">
          {#if step > 1}
            <button type="button" class="btn-outline btn--sm" on:click={prevStep}>Back</button>
          {:else}
            <button type="button" class="btn-soft btn--sm" on:click={() => (showModal = false)}>Cancel</button>
          {/if}

          <div class="footer-right">
            {#if step < TOTAL_STEPS}
              <button type="button" class="btn-primary" on:click={nextStep}>
                Next: {STEP_TITLES[step]?.title ?? ''}
              </button>
            {:else}
              <button type="submit" class="btn-primary" disabled={saving}>
                {saving ? 'Saving...' : editing ? 'Update Item' : 'Create Item'}
              </button>
            {/if}
          </div>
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
  .hero-title {
    font-size: clamp(24px, 2.5vw, 34px); font-weight: 900;
    margin: var(--space-xs) 0; letter-spacing: -1px;
  }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.55; font-weight: 600; max-width: 440px; line-height: 1.6; }
  .hero-stats { display: flex; align-items: center; gap: 28px; }
  .stat-block { text-align: center; }
  .stat-num { display: block; font-size: 28px; font-weight: 900; line-height: 1.2; }
  .stat-lbl { font-size: var(--text-xs); font-weight: 700; text-transform: uppercase; letter-spacing: 1px; opacity: 0.5; margin-top: 2px; }

  .toolbar-row { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-bottom: var(--space-lg); }
  .filter-tabs {
    display: flex;
    gap: var(--space-xs);
    border-bottom: 2px solid rgba(26,26,26,0.06);
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
  }
  .filter-tabs::-webkit-scrollbar { display: none; }
  .filter-tabs button {
    padding: 10px 16px; border: none; background: none;
    font-size: var(--text-sm); font-weight: 700; font-family: inherit;
    color: rgba(26,26,26,0.45); cursor: pointer;
    border-bottom: 2px solid transparent; margin-bottom: -2px;
    transition: all 0.2s; min-height: 44px; white-space: nowrap;
  }
  .filter-tabs button.filter-tab {
    display: inline-flex;
    align-items: center;
    gap: 8px;
  }
  .filter-tabs button.filter-tab :global(svg) {
    flex-shrink: 0;
    color: rgba(26, 26, 26, 0.4);
  }
  .filter-tabs button:hover { color: var(--color-text-ink); }
  .filter-tabs button:hover.filter-tab :global(svg) { color: var(--color-text-pebble); }
  .filter-tabs button.active { color: var(--color-brand-persimmon); border-bottom-color: var(--color-brand-persimmon); }
  .filter-tabs button.active.filter-tab :global(svg) { color: var(--color-brand-persimmon); }
  .toolbar-actions { display: flex; align-items: center; gap: 10px; flex-shrink: 0; flex-wrap: wrap; margin-left: auto; }
  .per-page-select {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 10px;
    min-height: 44px;
  }
  .per-page-select span {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.05em;
  }
  .per-page-select select {
    border: 1px solid rgba(26, 26, 26, 0.14);
    border-radius: 10px;
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
    font-weight: 700;
    font-family: inherit;
    min-height: 32px;
    padding: 4px 28px 4px 10px;
    cursor: pointer;
  }
  .search-box { flex: 0 1 auto; display: flex; align-items: center; gap: 10px; padding: 10px var(--space-md); min-width: 200px; }
  .search-box svg { color: var(--color-text-pebble); flex-shrink: 0; }
  .search-box input {
    border: none; background: transparent; font-family: inherit;
    font-size: var(--text-sm); font-weight: 600; color: var(--color-text-ink);
    outline: none; flex: 1; min-height: 28px;
  }
  .search-box input::placeholder { color: var(--color-text-pebble); font-weight: 500; }

  .table-wrap {
    overflow-x: auto; border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md); background: var(--color-surface-pure);
  }
  table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  th {
    text-align: left; padding: 12px var(--space-md);
    font-size: 11px; font-weight: 800; text-transform: uppercase;
    letter-spacing: 0.06em; color: rgba(26,26,26,0.4);
    border-bottom: 1px solid rgba(26,26,26,0.06);
  }
  td { padding: 14px var(--space-md); border-bottom: 1px solid rgba(26,26,26,0.04); }
  tbody tr { transition: background 0.12s; }
  tbody tr:hover { background: var(--color-field-mist); }

  .td-name { display: flex; align-items: center; gap: 10px; font-weight: 700; }
  .type-dot {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    color: var(--color-text-pebble);
  }
  .td-mono { font-family: monospace; font-size: var(--text-xs); color: var(--color-text-pebble); }
  .td-location { max-width: 140px; font-size: var(--text-xs); color: var(--color-text-pebble); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .td-cost { font-weight: 800; font-variant-numeric: tabular-nums; }
  .td-actions { text-align: right; white-space: nowrap; }

  .badge {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 4px 10px; border-radius: 8px; font-weight: 900;
    font-size: var(--text-xs); text-transform: uppercase; letter-spacing: 0.04em;
  }
  .badge--neutral { background: var(--color-field-mist); color: var(--color-text-pebble); }

  .action-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 5px 10px; border: 1px solid rgba(26,26,26,0.1); border-radius: 8px;
    background: var(--color-surface-pure); font-size: var(--text-xs); font-weight: 800;
    font-family: inherit; cursor: pointer; transition: all 0.15s; min-height: 32px;
    color: var(--color-text-pebble);
  }
  .action-btn:hover { border-color: var(--color-brand-persimmon); }
  .action-btn--danger:hover { border-color: var(--color-error-fg); }

  .pagination-row {
    display: flex; align-items: center; justify-content: center;
    gap: var(--space-md); margin-top: var(--space-lg); padding: var(--space-sm) 0;
  }
  .pg-info { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 700; }

  .items-empty { text-align: center; padding: 60px var(--space-2xl); }
  .items-empty-ico {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 4px;
    color: rgba(26, 26, 26, 0.28);
  }
  .items-empty h3 { font-size: 22px; font-weight: 900; margin: var(--space-md) 0 var(--space-sm); }
  .items-empty p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }

  .btn-primary, .btn-outline, .btn-soft {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px 24px; border-radius: 14px; border: 2px solid transparent;
    font-family: inherit; font-size: var(--text-sm); font-weight: 800;
    cursor: pointer; transition: all 0.2s ease; min-height: 44px; white-space: nowrap;
  }
  .btn-primary { background: var(--color-brand-persimmon); color: var(--color-text-inverse); border-color: var(--color-brand-persimmon); }
  .btn-primary:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 8px 24px rgba(227,66,52,0.35); }
  .btn-primary:disabled { opacity: 0.45; pointer-events: none; }
  .btn-outline { background: transparent; border-color: var(--color-stroke-sand); color: var(--color-text-ink); }
  .btn-outline:hover:not(:disabled) { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); background: rgba(227,66,52,0.04); }
  .btn-outline:disabled { opacity: 0.45; pointer-events: none; }
  .btn-soft { background: var(--color-field-mist); color: var(--color-text-ink); border-color: transparent; }
  .btn-soft:hover { background: var(--color-stroke-sand); }
  .btn--sm { padding: 8px 16px; font-size: var(--text-xs); min-height: 36px; }

  .modal-overlay {
    position: fixed; inset: 0; background: rgba(15,23,42,0.6);
    backdrop-filter: blur(12px); display: flex; align-items: center;
    justify-content: center; z-index: 1000; padding: 20px;
  }
  .modal-card {
    width: 100%; max-width: 620px; box-shadow: 0 32px 80px rgba(0,0,0,0.18);
    padding: var(--space-xl); max-height: 90vh; overflow-y: auto;
  }
  .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-sm); }
  .modal-header h2 { margin: 0; font-size: var(--text-xl); font-weight: 900; letter-spacing: -0.5px; }
  .modal-close {
    background: var(--color-field-mist); border: none; width: 40px; height: 40px;
    border-radius: 12px; cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-family: inherit; color: var(--color-text-pebble); transition: all 0.15s;
  }
  .modal-close:hover { background: var(--color-error-bg); color: var(--color-error-fg); }
  .modal-form { margin-bottom: var(--space-md); }
  .modal-footer {
    display: flex; justify-content: space-between; align-items: center;
    gap: 10px; padding-top: var(--space-md); border-top: 1px solid rgba(26,26,26,0.06);
  }
  .footer-right { display: flex; gap: 10px; margin-left: auto; }
  .alert-error { background: var(--color-error-bg); border: 1px solid #fecaca; color: var(--color-error-fg); padding: 12px var(--space-md); border-radius: var(--radius-bento-sm); font-size: var(--text-sm); font-weight: 700; }
  .page-form { display: flex; flex-direction: column; gap: var(--space-lg); }

  /* Step indicator */
  .step-indicator {
    display: flex; align-items: center; gap: 0;
    padding: var(--space-md) 0 var(--space-lg);
  }
  .step-dot {
    display: flex; flex-direction: column; align-items: center; gap: 4px;
    background: none; border: none; cursor: pointer; padding: 4px 2px;
    font-family: inherit; flex-shrink: 0; min-width: 56px;
  }
  .step-dot-num {
    display: flex; align-items: center; justify-content: center;
    width: 32px; height: 32px; border-radius: 50%;
    background: var(--color-field-mist); color: var(--color-text-pebble);
    font-size: 13px; font-weight: 900; transition: all 0.2s;
  }
  .step-dot--active .step-dot-num {
    background: var(--color-brand-persimmon); color: white;
    box-shadow: 0 4px 12px rgba(227,66,52,0.3);
  }
  .step-dot--done .step-dot-num {
    background: #22c55e; color: white;
  }
  .step-dot-label {
    font-size: 10px; font-weight: 700; text-transform: uppercase;
    letter-spacing: 0.04em; color: var(--color-text-pebble);
    white-space: nowrap; transition: color 0.2s;
  }
  .step-dot--active .step-dot-label { color: var(--color-brand-persimmon); }
  .step-dot--done .step-dot-label { color: #22c55e; }
  .step-line {
    flex: 1; height: 2px; background: var(--color-stroke-sand);
    margin: 0 4px; margin-bottom: 18px; transition: background 0.2s;
  }
  .step-line--done { background: #22c55e; }

  /* Form sections */
  .form-section { display: flex; flex-direction: column; gap: var(--space-md); }
  .form-section-header { display: flex; gap: 12px; align-items: flex-start; margin-bottom: 4px; }
  .form-section-num {
    display: flex; align-items: center; justify-content: center;
    width: 28px; height: 28px; border-radius: 50%; flex-shrink: 0;
    background: var(--color-brand-persimmon); color: white;
    font-size: 13px; font-weight: 900;
  }
  .form-section-title { margin: 0; font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); line-height: 1.3; }
  .form-section-hint { margin: 2px 0 0; font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; line-height: 1.5; }

  .field { display: flex; flex-direction: column; gap: 6px; }
  .field label { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.06em; }
  .field label .required { color: var(--color-brand-persimmon); }
  .field-hint { font-size: 11px; color: var(--color-text-pebble); font-weight: 500; line-height: 1.4; opacity: 0.8; }
  .field-hint :global(strong) { color: var(--color-text-ink); }
  .field input, .field select, .field textarea {
    background: var(--color-field-mist); border: 2px solid transparent;
    padding: 14px 18px; border-radius: 16px; font-family: inherit;
    font-size: var(--text-base); font-weight: 700; color: var(--color-text-ink);
    outline: none; transition: border-color 0.15s, background 0.15s;
    min-height: 48px; width: 100%; box-sizing: border-box;
  }
  .field textarea { resize: vertical; min-height: 68px; line-height: 1.5; }
  .field input:focus, .field select:focus, .field textarea:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .input-group { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-md); }

  /* Type picker cards */
  .type-picker { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
  .type-card {
    display: flex; flex-direction: column; align-items: flex-start; gap: 4px;
    padding: 14px 16px; border-radius: 14px; border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure); cursor: pointer; text-align: left;
    font-family: inherit; transition: all 0.15s;
  }
  .type-card:hover { border-color: var(--color-brand-persimmon); background: rgba(227,66,52,0.02); }
  .type-card--active { border-color: var(--color-brand-persimmon); background: rgba(227,66,52,0.06); }
  .type-card-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 2px;
    color: var(--color-brand-persimmon);
    opacity: 0.9;
  }
  .type-card-label { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .type-card-hint { font-size: 11px; font-weight: 500; color: var(--color-text-pebble); line-height: 1.35; }

  /* Info callout */
  .info-callout {
    display: flex; gap: 10px; align-items: flex-start;
    padding: 12px 16px; border-radius: 12px;
    background: rgba(59,130,246,0.06); border: 1px solid rgba(59,130,246,0.15);
    font-size: var(--text-sm); font-weight: 600; color: var(--color-text-ink); line-height: 1.5;
  }
  .info-callout-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    margin-top: 1px;
    color: #2563eb;
    opacity: 0.85;
  }
  .info-callout-icon--ok {
    color: #16a34a;
    opacity: 1;
  }

  /* Auto-conversion badge (kg→g, L→mL, etc.) */
  .auto-conversion {
    padding: 16px; border-radius: 14px;
    background: rgba(34,197,94,0.06); border: 1px solid rgba(34,197,94,0.2);
    display: flex; flex-direction: column; gap: 6px;
  }
  .auto-conversion-badge {
    font-size: 10px; font-weight: 900; text-transform: uppercase;
    letter-spacing: 0.1em; color: #15803d;
    background: rgba(34,197,94,0.12); padding: 3px 10px;
    border-radius: 6px; display: inline-block; width: fit-content;
  }
  .auto-conversion-result {
    font-size: 18px; font-weight: 900; color: #15803d;
  }

  /* Step 4: purchase vs usage entry mode */
  .initial-stock-mode-toggle {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 10px;
  }
  .initial-stock-mode-btn {
    flex: 1;
    min-width: 120px;
    padding: 8px 14px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    font-weight: 800;
    font-size: var(--text-xs);
    cursor: pointer;
    font-family: inherit;
    transition: background 0.15s, color 0.15s, border-color 0.15s, box-shadow 0.15s;
  }
  .initial-stock-mode-btn:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-text-ink);
  }
  .initial-stock-mode-btn--active {
    background: var(--color-surface-pure);
    color: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
    box-shadow: var(--shadow-organic);
  }

  /* Step 4: initial stock entered in purchase units → usage preview */
  .initial-stock-convert {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 6px 8px;
    margin-top: 10px;
    padding: 10px 14px;
    border-radius: 12px;
    background: rgba(59, 130, 246, 0.06);
    border: 1px solid rgba(59, 130, 246, 0.15);
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-ink);
  }
  .initial-stock-convert-eq { color: var(--color-text-pebble); font-weight: 800; }
  .initial-stock-convert-val { font-size: var(--text-lg); font-weight: 900; color: #1d4ed8; }
  .initial-stock-convert-unit { font-weight: 800; }
  .initial-stock-convert-meta {
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-text-pebble);
    width: 100%;
    margin-top: 2px;
  }
  .initial-stock-convert--to-purchase {
    background: rgba(34, 197, 94, 0.06);
    border-color: rgba(34, 197, 94, 0.2);
  }
  .initial-stock-convert--to-purchase .initial-stock-convert-val {
    color: #15803d;
  }

  /* Packaging conversion block (Bottle→mL, Case→kg, etc.) */
  .conversion-block {
    padding: 16px; border-radius: 14px;
    background: rgba(251,191,36,0.06); border: 1px solid rgba(251,191,36,0.2);
    display: flex; flex-direction: column; gap: 12px;
  }
  .conversion-block-title {
    font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink);
  }
  .content-input-row {
    display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
  }
  .content-label {
    font-size: var(--text-sm); font-weight: 700; color: var(--color-text-pebble);
    white-space: nowrap;
  }
  .content-input {
    background: var(--color-surface-pure); border: 2px solid var(--color-stroke-sand);
    padding: 10px 14px; border-radius: 12px; font-family: inherit;
    font-size: var(--text-base); font-weight: 800; color: var(--color-text-ink);
    outline: none; width: 100px; min-height: 44px; text-align: center;
    transition: border-color 0.15s;
  }
  .content-input:focus { border-color: var(--color-brand-persimmon); }
  .content-select {
    background: var(--color-surface-pure); border: 2px solid var(--color-stroke-sand);
    padding: 10px 14px; border-radius: 12px; font-family: inherit;
    font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink);
    outline: none; min-height: 44px; cursor: pointer;
    transition: border-color 0.15s;
  }
  .content-select:focus { border-color: var(--color-brand-persimmon); }
  .conversion-result {
    display: flex; align-items: baseline; gap: 6px;
    padding: 8px 14px; border-radius: 10px;
    background: rgba(34,197,94,0.08);
  }
  .conversion-result-eq {
    font-size: 18px; font-weight: 900; color: #15803d;
  }
  .conversion-result-val {
    font-size: 16px; font-weight: 900; color: #15803d;
  }
  .conversion-result-per {
    font-size: var(--text-xs); font-weight: 700; color: #15803d; opacity: 0.7;
  }

  /* Calculated cost display */
  .calculated-cost {
    padding: 16px; border-radius: 14px;
    background: rgba(34,197,94,0.06); border: 1px solid rgba(34,197,94,0.2);
    display: flex; flex-direction: column; gap: 4px;
  }
  .calculated-cost-label {
    font-size: 11px; font-weight: 800; text-transform: uppercase;
    letter-spacing: 0.06em; color: #15803d;
  }
  .calculated-cost-value {
    font-size: 24px; font-weight: 900; color: #15803d; letter-spacing: -0.5px;
  }

  /* Summary card */
  .summary-card {
    padding: 16px; border-radius: 14px;
    background: var(--color-field-mist); border: 1px solid var(--color-stroke-sand);
  }
  .summary-title { margin: 0 0 12px; font-size: var(--text-sm); font-weight: 900; color: var(--color-text-ink); }
  .summary-grid { display: flex; flex-direction: column; gap: 8px; }
  .summary-row {
    display: flex; justify-content: space-between; align-items: center;
    padding: 6px 0; border-bottom: 1px solid rgba(26,26,26,0.04);
  }
  .summary-row:last-child { border-bottom: none; }
  .summary-row--highlight {
    background: rgba(34,197,94,0.08); margin: 0 -12px; padding: 8px 12px;
    border-radius: 8px; border-bottom: none;
  }
  .summary-label { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }
  .summary-value { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .summary-value--row {
    display: inline-flex;
    align-items: center;
    gap: 8px;
  }
  .summary-value--row :global(svg) {
    flex-shrink: 0;
    color: var(--color-text-pebble);
  }

  /* Cost input with prefix */
  .cost-input-wrap { position: relative; display: flex; align-items: center; }
  .cost-prefix {
    position: absolute; left: 18px; top: 50%; transform: translateY(-50%);
    font-size: var(--text-base); font-weight: 800; color: var(--color-text-pebble);
    pointer-events: none; z-index: 1;
  }
  .cost-input-wrap input { padding-left: 36px; }

  .sk-root { padding: var(--space-md) 0; }
  .sk { background: var(--color-field-mist); border-radius: var(--radius-bento-sm); animation: sk-shimmer 1.8s ease-in-out infinite; }
  .sk-card { border-radius: var(--radius-bento-md); }
  @keyframes sk-shimmer { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

  @media (max-width: 768px) {
    .hero { padding: var(--space-lg); flex-direction: column; align-items: flex-start; }
    .toolbar-row { flex-direction: column; align-items: stretch; }
    .toolbar-actions {
      margin-left: 0;
      width: 100%;
      display: grid;
      grid-template-columns: 1fr;
      gap: 10px;
    }
    .per-page-select {
      width: 100%;
      justify-content: space-between;
      box-sizing: border-box;
    }
    .per-page-select select {
      min-width: 88px;
    }
    .search-box {
      width: 100%;
      min-width: 0;
      box-sizing: border-box;
      padding: 10px 12px;
    }
    .toolbar-actions .btn-primary {
      width: 100%;
    }
    .filter-tabs {
      flex-wrap: nowrap;
      width: 100%;
      padding: 4px 0 8px;
      border-bottom: none;
      gap: 8px;
      scroll-snap-type: x proximity;
      mask-image: linear-gradient(to right, transparent 0, #000 8px, #000 calc(100% - 8px), transparent 100%);
      -webkit-mask-image: linear-gradient(to right, transparent 0, #000 8px, #000 calc(100% - 8px), transparent 100%);
    }
    .filter-tabs button {
      flex: 0 0 auto;
      scroll-snap-align: start;
      margin-bottom: 0;
      border: 1px solid var(--color-stroke-sand);
      border-radius: 999px;
      padding: 9px 13px;
      background: var(--color-surface-pure);
      font-size: 12px;
      min-height: 40px;
      color: var(--color-text-pebble);
    }
    .filter-tabs button.active {
      border-color: var(--color-brand-persimmon);
      background: rgba(227, 66, 52, 0.08);
      color: var(--color-brand-persimmon);
      border-bottom-color: var(--color-brand-persimmon);
    }
    .filter-tabs button.filter-tab {
      gap: 6px;
    }
    .filter-tabs button.filter-tab :global(svg) {
      width: 14px;
      height: 14px;
    }
    .input-group { grid-template-columns: 1fr; }
    .type-picker { grid-template-columns: 1fr; }
    .step-dot-label { font-size: 9px; }
    .step-dot { min-width: 44px; }
    .modal-footer { flex-wrap: wrap; }
  }

  @media (max-width: 1024px) {
    .table-wrap {
      overflow: visible;
      border: none;
      background: transparent;
    }
    table,
    thead,
    tbody,
    th,
    td,
    tr {
      display: block;
      width: 100%;
    }
    thead {
      display: none;
    }
    tbody {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }
    tbody tr {
      background: var(--color-surface-pure);
      border: 1px solid var(--color-stroke-sand);
      border-radius: var(--radius-bento-md);
      padding: 10px 12px;
    }
    tbody tr:hover {
      background: var(--color-surface-pure);
    }
    td {
      border: none;
      padding: 7px 0;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
    }
    td::before {
      content: attr(data-label);
      font-size: 10px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: var(--color-text-pebble);
      flex-shrink: 0;
    }
    .td-name {
      align-items: center;
      justify-content: flex-start;
      gap: 10px;
    }
    .td-name::before {
      display: none;
    }
    .td-location {
      max-width: none;
      white-space: normal;
      text-overflow: unset;
      overflow: visible;
      text-align: right;
    }
    .td-cost {
      text-align: right;
    }
    .td-actions {
      justify-content: flex-end;
      gap: 6px;
    }
    .td-actions::before {
      margin-right: auto;
    }
  }
</style>
