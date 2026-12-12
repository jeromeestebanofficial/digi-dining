<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { page } from '$app/stores';
  import { onMount } from 'svelte';
  import { menuService, type MenuCategory, type MenuItem, type CreateItemPayload } from '$lib/services/menu.service';
  import { catalogService } from '$lib/services/catalog.service';
  import { recipeService } from '$lib/services/recipe.service';
  import { taxService } from '$lib/services/tax.service';
  import { inventoryService } from '$lib/services/inventory.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { getCurrencySymbol, resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { TaxRate, TaxGroup } from '$lib/services/tax.service';
  import type { CatalogItem, IngredientCostInfo, RecipeLine } from '$lib/types';
  import type { InventoryItem } from '$lib/types/inventory.types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import FieldHint from '$lib/components/FieldHint.svelte';
  import MenuItemImageField from '$lib/components/MenuItemImageField.svelte';

  type BomLine = {
    catalog_item_id: string;
    quantity: number;
    unit: string;
    wastage_pct: number;
    name?: string;
  };

  type VariantForm = {
    id?: string;
    name: string;
    price_adjustment: string;
    is_active: boolean;
    useCustomRecipe: boolean;
    yield_qty: number;
    yield_unit: string;
    lines: BomLine[];
    lineSearch: string;
    lineResults: CatalogItem[];
  };

  const itemId = $page.params.id as string;
  let categories: MenuCategory[] = [];
  let item: MenuItem | null = null;
  let isLoading = true;
  let saving = false;
  let showDeleteModal = false;
  let toast: { msg: string; type: 'success' | 'error' } | null = null;

  let catalogItems: CatalogItem[] = [];
  let taxRates: TaxRate[] = [];
  let taxGroups: TaxGroup[] = [];
  let inventoryByCatalog: Record<string, InventoryItem> = {};

  let form = {
    category_id: '',
    name: '',
    description: '',
    base_price: '',
    sku: '',
    is_active: true,
    is_out_of_stock: false,
    available_from: '',
    available_until: '',
    sort_order: 0,
    tax_rate_id: '' as string,
    tax_group_id: '' as string,
  };

  let availableDays: Record<string, boolean> = {
    mon: true, tue: true, wed: true, thu: true, fri: true, sat: true, sun: true,
  };

  let baseYieldQty = 1;
  let baseYieldUnit = 'portion';
  let baseLines: BomLine[] = [];
  let baseLineSearch = '';
  let baseLineResults: CatalogItem[] = [];
  let costMap: Record<string, IngredientCostInfo> = {};
  /** Catalog IDs currently being fetched (avoids duplicate requests from reactive blocks). */
  const ingredientCostInflight = new Set<string>();
  let showMarginInfo = false;

  function ingredientCostPlaceholder(): IngredientCostInfo {
    return {
      cost_per_usage_unit: 0,
      usage_unit: null,
      has_recipe: false,
      recipe_cost_per_yield: null,
      latest_po_unit_cost: null,
      catalog_purchase_cost: null,
      cost_change_pct: null,
    };
  }

  let variants: VariantForm[] = [];
  let itemImagePath: string | null = null;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  function emptyVariant(): VariantForm {
    return {
      name: '',
      price_adjustment: '',
      is_active: true,
      useCustomRecipe: false,
      yield_qty: 1,
      yield_unit: 'portion',
      lines: [],
      lineSearch: '',
      lineResults: [],
    };
  }

  function addVariant() {
    variants = [...variants, emptyVariant()];
  }

  function removeVariant(i: number) {
    variants = variants.filter((_, idx) => idx !== i);
  }

  onMount(async () => {
    try {
      const itemRes = await menuService.getItem(itemId);
      item = itemRes.data;
      const branchId = item?.branch_id;
      const [catRes, catalogRes, taxRes, groupRes, invRes] = await Promise.all([
        menuService.getCategories(),
        catalogService.getAll(undefined, undefined, 1, 500),
        taxService.getActive(branchId),
        taxService.getGroups(branchId),
        branchId
          ? inventoryService.getAll(branchId, undefined, undefined, 1, 500)
          : Promise.resolve({ data: [] as InventoryItem[] }),
      ]);
      categories = catRes.data;
      catalogItems = catalogRes.data ?? [];
      taxRates  = taxRes.data   ?? [];
      taxGroups = groupRes.data ?? [];
      const invList = invRes.data ?? [];
      inventoryByCatalog = Object.fromEntries(
        invList.filter((r) => r.catalog_item_id).map((r) => [r.catalog_item_id as string, r])
      );
      if (item) hydrate(item);
    } catch {
      showToast('Failed to load item', 'error');
    } finally {
      isLoading = false;
    }
  });

  function mapRecipeLine(l: RecipeLine): BomLine {
    return {
      catalog_item_id: l.catalog_item_id,
      quantity: Number(l.quantity),
      unit: l.unit,
      wastage_pct: l.wastage_pct ?? 0,
      name: l.catalog_item?.name ?? catalogItems.find((c) => c.id === l.catalog_item_id)?.name,
    };
  }

  function hydrate(i: MenuItem) {
    form = {
      category_id: i.category_id,
      name: i.name,
      description: i.description ?? '',
      base_price: i.base_price,
      sku: i.sku ?? '',
      is_active: i.is_active,
      is_out_of_stock: i.is_out_of_stock,
      available_from: i.available_from ?? '',
      available_until: i.available_until ?? '',
      sort_order: i.sort_order,
      tax_rate_id: i.tax_rate_id ?? '',
      tax_group_id: i.tax_group_id ?? '',
    };

    if (i.available_days?.length) {
      Object.keys(availableDays).forEach((k) => (availableDays[k] = false));
      i.available_days.forEach((d) => (availableDays[d] = true));
    }

    const baseRecipe = i.recipes?.find((r) => !r.menu_item_variant_id);
    baseYieldQty = baseRecipe?.yield_qty ?? 1;
    baseYieldUnit = baseRecipe?.yield_unit ?? 'portion';
    baseLines = (baseRecipe?.lines ?? []).map(mapRecipeLine);

    const baseNum = Number(i.base_price) || 0;

    variants = (i.variants ?? []).map((v) => {
      const vr = v.recipe;
      const hasVr = !!(vr?.lines && vr.lines.length > 0);
      const adjRaw =
        v.price_adjustment != null && v.price_adjustment !== ''
          ? Number(v.price_adjustment)
          : Number(v.price) - baseNum;
      const adj = Number.isFinite(adjRaw) ? adjRaw : 0;
      return {
        id: v.id,
        name: v.name,
        price_adjustment: String(adj),
        is_active: v.is_active,
        useCustomRecipe: hasVr,
        yield_qty: vr?.yield_qty ?? 1,
        yield_unit: vr?.yield_unit ?? 'portion',
        lines: hasVr ? (vr!.lines ?? []).map(mapRecipeLine) : [],
        lineSearch: '',
        lineResults: [],
      };
    });

    const ids = [
      ...baseLines.map((l) => l.catalog_item_id),
      ...variants.flatMap((v) => v.lines.map((l) => l.catalog_item_id)),
    ];
    if (ids.length) fetchIngredientCosts(ids);
    itemImagePath = i.image_path ?? null;
  }

  async function fetchIngredientCosts(ids: string[]) {
    const missing = ids.filter((id) => !costMap[id] && !ingredientCostInflight.has(id));
    if (missing.length === 0) return;
    missing.forEach((id) => ingredientCostInflight.add(id));
    try {
      const res = await recipeService.getIngredientCosts(missing);
      const next = { ...costMap, ...res.data };
      for (const id of missing) {
        if (next[id] == null) {
          next[id] = ingredientCostPlaceholder();
        }
      }
      costMap = next;
    } catch {
      const next = { ...costMap };
      for (const id of missing) {
        next[id] = ingredientCostPlaceholder();
      }
      costMap = next;
    } finally {
      missing.forEach((id) => ingredientCostInflight.delete(id));
    }
  }

  function searchCatalog(q: string, target: 'base' | number) {
    if (q.length === 0) {
      if (target === 'base') baseLineResults = [];
      else variants[target].lineResults = [];
      variants = variants;
      return;
    }
    const res = catalogItems
      .filter(
        (ci) =>
          ci.name.toLowerCase().includes(q.toLowerCase()) ||
          (ci.sku?.toLowerCase().includes(q.toLowerCase()) ?? false)
      )
      .slice(0, 8);
    if (target === 'base') {
      baseLineResults = res;
    } else {
      variants[target].lineResults = res;
      variants = variants;
    }
  }

  function addBaseLine(ci: CatalogItem) {
    if (baseLines.find((l) => l.catalog_item_id === ci.id)) return;
    const u = ci.usage_unit ?? 'pcs';
    baseLines = [
      ...baseLines,
      { catalog_item_id: ci.id, quantity: 1, unit: u, wastage_pct: 0, name: ci.name },
    ];
    baseLineSearch = '';
    baseLineResults = [];
    fetchIngredientCosts([ci.id]);
  }

  function addVariantLine(vi: number, ci: CatalogItem) {
    const v = variants[vi];
    if (v.lines.find((l) => l.catalog_item_id === ci.id)) return;
    const u = ci.usage_unit ?? 'pcs';
    v.lines = [...v.lines, { catalog_item_id: ci.id, quantity: 1, unit: u, wastage_pct: 0, name: ci.name }];
    v.lineSearch = '';
    v.lineResults = [];
    variants = variants;
    fetchIngredientCosts([ci.id]);
  }

  function removeBaseLine(i: number) {
    baseLines = baseLines.filter((_, j) => j !== i);
  }

  function removeVariantLine(vi: number, li: number) {
    variants[vi].lines = variants[vi].lines.filter((_, j) => j !== li);
    variants = variants;
  }

  function copyBaseRecipeToVariant(vi: number) {
    if (baseLines.length === 0) {
      showToast('Add a base recipe first', 'error');
      return;
    }
    const v = variants[vi];
    v.yield_qty = baseYieldQty;
    v.yield_unit = baseYieldUnit;
    v.lines = baseLines.map((l) => ({ ...l }));
    v.lineSearch = '';
    v.lineResults = [];
    variants = variants;
    void fetchIngredientCosts(v.lines.map((l) => l.catalog_item_id));
  }

  function getLineCost(line: BomLine): number {
    const info = costMap[line.catalog_item_id];
    const effectiveCost =
      info?.has_recipe && info?.recipe_cost_per_yield != null
        ? info.recipe_cost_per_yield
        : (info?.cost_per_usage_unit ?? 0);
    const wastageMultiplier = 1 + (line.wastage_pct / 100);
    return effectiveCost * line.quantity * wastageMultiplier;
  }

  function totalForLines(lines: BomLine[]): number {
    return lines.reduce((sum, line) => sum + getLineCost(line), 0);
  }

  /** `Object.keys(costMap)` ties this to map updates (nested `getLineCost` reads are not always tracked in Svelte 5). */
  $: baseTotalCost = (Object.keys(costMap), totalForLines(baseLines));
  $: baseCostPerYield = baseYieldQty > 0 ? baseTotalCost / baseYieldQty : baseTotalCost;
  $: sellingPrice = Number(form.base_price) || 0;
  $: marginPct = sellingPrice > 0 ? ((sellingPrice - baseCostPerYield) / sellingPrice) * 100 : 0;

  function marginClass(pct: number): string {
    if (pct >= 65) return 'margin--green';
    if (pct >= 40) return 'margin--amber';
    return 'margin--red';
  }

  $: {
    const ids = baseLines.map((l) => l.catalog_item_id);
    if (ids.length) fetchIngredientCosts(ids);
  }

  $: {
    variants.forEach((v) => {
      if (v.useCustomRecipe && v.lines.length) {
        fetchIngredientCosts(v.lines.map((l) => l.catalog_item_id));
      }
    });
  }

  $: ingredientOosWarning =
    form.is_active &&
    baseLines.some((l) => {
      const inv = inventoryByCatalog[l.catalog_item_id];
      return !inv || Number(inv.quantity) <= 0;
    });

  function showToast(msg: string, type: 'success' | 'error' = 'success') {
    toast = { msg, type };
    setTimeout(() => (toast = null), 3000);
  }

  let errors: Record<string, string> = {};

  function validate(): boolean {
    errors = {};
    if (!form.name.trim()) errors.name = 'Name is required';
    if (!form.category_id) errors.category_id = 'Category is required';
    if (!form.base_price || isNaN(Number(form.base_price))) errors.base_price = 'Valid price is required';
    return Object.keys(errors).length === 0;
  }

  function linesPayload(lines: BomLine[]) {
    return lines.map((l, i) => ({
      catalog_item_id: l.catalog_item_id,
      quantity: Number(l.quantity),
      unit: l.unit,
      wastage_pct: l.wastage_pct ?? 0,
      sort_order: i,
    }));
  }

  async function save() {
    if (!validate()) return;
    saving = true;

    const selectedDays = Object.entries(availableDays)
      .filter(([, v]) => v)
      .map(([k]) => k);

    const payload: Partial<CreateItemPayload> = {
      category_id: form.category_id,
      name: form.name.trim(),
      description: form.description.trim() || undefined,
      base_price: Number(form.base_price),
      image_path: itemImagePath ?? undefined,
      sku: form.sku.trim() || undefined,
      is_active: form.is_active,
      is_out_of_stock: form.is_out_of_stock,
      available_from: form.available_from || undefined,
      available_until: form.available_until || undefined,
      available_days: selectedDays.length < 7 ? selectedDays : undefined,
      sort_order: form.sort_order,
      tax_group_id: form.tax_group_id || null,
      tax_rate_id: form.tax_group_id ? null : (form.tax_rate_id || null),
      recipe: {
        yield_qty: baseYieldQty,
        yield_unit: baseYieldUnit || 'portion',
        lines: linesPayload(baseLines),
      },
      variants: variants
        .filter((v) => v.name.trim())
        .map((v) => {
          const row: NonNullable<CreateItemPayload['variants']>[number] = {
            id: v.id,
            name: v.name.trim(),
            price_adjustment: Number.isFinite(Number(v.price_adjustment)) ? Number(v.price_adjustment) : 0,
            is_active: v.is_active,
          };
          if (v.useCustomRecipe) {
            row.recipe = {
              yield_qty: v.yield_qty,
              yield_unit: v.yield_unit || 'portion',
              lines: linesPayload(v.lines),
            };
          } else if (v.id) {
            row.recipe = { lines: [] };
          }
          return row;
        }),
    };

    try {
      await menuService.updateItem(itemId, payload);
      const refreshed = await menuService.getItem(itemId);
      item = refreshed.data;
      if (item) hydrate(item);
      showToast('Item saved successfully!');
    } catch {
      showToast('Failed to save item', 'error');
    } finally {
      saving = false;
    }
  }

  async function deleteItem() {
    try {
      await menuService.deleteItem(itemId);
      goto('/menus');
    } catch {
      showToast('Failed to delete item', 'error');
    }
    showDeleteModal = false;
  }

  const DAYS = [
    { key: 'mon', label: 'Mon' }, { key: 'tue', label: 'Tue' },
    { key: 'wed', label: 'Wed' }, { key: 'thu', label: 'Thu' },
    { key: 'fri', label: 'Fri' }, { key: 'sat', label: 'Sat' },
    { key: 'sun', label: 'Sun' },
  ];

</script>

{#if toast}
  <div class="dd-toast {toast.type}" in:fly={{ y: 20, duration: 300 }} out:fade>
    {toast.msg}
  </div>
{/if}

<div class="page-viewport app-page-shell">
  <button type="button" class="nav-back" aria-label="Back to menus" on:click={() => goto('/menus')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="page-scroll-area">
    {#if isLoading}
      <div class="loading-state sk-root" id="sk-root">
        <div class="sk sk-circle"></div>
        <div class="sk sk-title" style="width:180px;"></div>
        <div class="sk sk-line" style="width:240px;"></div>
      </div>
    {:else if !item}
      <div class="error-state bento-item">
        <h2>Item not found</h2>
        <button class="btn-primary" on:click={() => goto('/menus')}>Back to Menu</button>
      </div>
    {:else}
      <div class="edit-canvas">

        <!-- ── Header ── -->
        <section class="edit-hero bento-item" in:fly={{ y: 20, duration: 500 }}>
          <div>
            <span class="kicker">Edit Item</span>
            <h1 class="hero-title">{form.name || 'Unnamed Item'}</h1>
            <p class="hero-sub">
              {item.category?.name ?? 'Uncategorized'}
              {#if item.sku} · SKU: {item.sku}{/if}
            </p>
          </div>
          <div class="hero-right">
            <div class="item-status-badges">
              <span class="status-badge {item.is_active ? 'success' : 'error'}">
                {item.is_active ? 'Active' : 'Hidden'}
              </span>
              {#if item.is_out_of_stock}
                <span class="status-badge warning">Out of Stock</span>
              {/if}
            </div>
            <div class="hero-actions">
              <button class="btn-danger-sm" on:click={() => showDeleteModal = true}>Delete Item</button>
              <button class="btn-primary" on:click={save} disabled={saving}>
                {saving ? 'Saving...' : 'Save Changes'}
              </button>
            </div>
          </div>
        </section>

        <div class="form-layout">

          <!-- ── Left Column ── -->
          <div class="col-main">

            <!-- Basic Info -->
            <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 80 }}>
              <div class="card-title"><span class="icon" aria-hidden="true"><AppStrokeIcon name="clipboard-list" size={22} strokeWidth={2} /></span><h3>Basic Information</h3></div>

              <div class="page-form">
                <div class="field">
                  <label for="item-name">Item Name <span class="req">*</span></label>
                  <input id="item-name" type="text" bind:value={form.name} class:error={errors.name} />
                  {#if errors.name}<span class="err-msg">{errors.name}</span>{/if}
                </div>

                <div class="field">
                  <label for="item-desc">Description</label>
                  <textarea id="item-desc" bind:value={form.description} rows="3"></textarea>
                </div>

                <div class="input-group">
                  <div class="field">
                    <label for="item-price">Base Price <span class="req">*</span></label>
                    <div class="price-input">
                      <span class="currency-prefix">{getCurrencySymbol(branchCurrency)}</span>
                      <input id="item-price" type="number" min="0" step="0.01" bind:value={form.base_price} class:error={errors.base_price} />
                    </div>
                    {#if errors.base_price}<span class="err-msg">{errors.base_price}</span>{/if}
                  </div>

                  <div class="field">
                    <label for="item-sku">SKU</label>
                    <input id="item-sku" type="text" bind:value={form.sku} />
                  </div>
                </div>

                <div class="field">
                  <label for="item-cat">Category <span class="req">*</span></label>
                  <select id="item-cat" bind:value={form.category_id} class:error={errors.category_id}>
                    {#each categories as cat}
                      <option value={cat.id}>{cat.name}</option>
                    {/each}
                  </select>
                  {#if errors.category_id}<span class="err-msg">{errors.category_id}</span>{/if}
                </div>
              </div>
            </section>

            <!-- Item image -->
            <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 100 }}>
              <div class="card-title card-title--hint">
                <h3>Item image</h3>
                <FieldHint
                  text="Optional photo for this dish on guest menu and POS. You can keep current image, replace it, or clear it."
                />
              </div>
              <MenuItemImageField
                bind:path={itemImagePath}
                disabled={saving}
                on:error={(e) => showToast(e.detail.message, 'error')}
              />
            </section>

            <!-- Recipe BOM -->
            <section class="form-card bento-item bom-card" in:fly={{ y: 20, duration: 500, delay: 120 }}>
              <div class="card-title-row">
                <div class="card-title"><span class="icon" aria-hidden="true"><AppStrokeIcon name="receipt" size={22} strokeWidth={2} /></span><h3>Recipe / BOM</h3></div>
                <a class="bom-link" href="/inventory/recipes">Recipes & BOM</a>
              </div>
              <p class="section-hint">Ingredients deducted when this dish is sold — same model as Inventory → Recipes.</p>
              <div class="input-group bom-yield">
                <div class="field">
                  <label for="byield">Yield Qty</label>
                  <input id="byield" type="number" step="0.01" min="0.01" bind:value={baseYieldQty} />
                </div>
                <div class="field">
                  <label for="byunit">Yield Unit</label>
                  <input id="byunit" type="text" bind:value={baseYieldUnit} placeholder="portion" />
                </div>
              </div>
              <div class="lines-section">
                <div class="line-search-wrap">
                  <input
                    type="text"
                    placeholder="Search catalog items to add..."
                    bind:value={baseLineSearch}
                    on:input={() => searchCatalog(baseLineSearch, 'base')}
                  />
                  {#if baseLineResults.length > 0}
                    <ul class="line-dropdown">
                      {#each baseLineResults as ci (ci.id)}
                        <li>
                          <button type="button" on:click={() => addBaseLine(ci)}>
                            <span class="ld-name">{ci.name}</span>
                            <span class="ld-meta">{ci.usage_unit ?? ''}</span>
                          </button>
                        </li>
                      {/each}
                    </ul>
                  {/if}
                </div>
                {#if baseLines.length > 0}
                  <div class="lines-header">
                    <span class="lh-name">Ingredient</span>
                    <span class="lh-qty">Qty</span>
                    <span class="lh-unit">Unit</span>
                    <span class="lh-wastage">Waste%</span>
                    <span class="lh-cost">Cost</span>
                    <span class="lh-actions"></span>
                  </div>
                  <div class="lines-list">
                    {#each baseLines as line, i}
                      <div class="line-row">
                        <span class="lr-name">{line.name}</span>
                        <input type="number" step="0.001" min="0.001" class="lr-qty" bind:value={line.quantity} />
                        <span class="lr-unit-badge">{line.unit}</span>
                        <input type="number" step="1" min="0" max="99" class="lr-wastage" bind:value={line.wastage_pct} />
                        <span class="lr-cost">
                          {#if costMap[line.catalog_item_id]}{$moneyDisplay.format(getLineCost(line))}{:else}<span class="lr-cost-loading">···</span>{/if}
                        </span>
                        <button type="button" class="lr-remove" on:click={() => removeBaseLine(i)}>&times;</button>
                      </div>
                    {/each}
                  </div>
                  <div class="finance-bar">
                    <div class="finance-cell">
                      <span class="finance-label">Total Cost</span>
                      <span class="finance-value">{$moneyDisplay.format(baseTotalCost)}</span>
                    </div>
                    <div class="finance-cell">
                      <span class="finance-label">Cost / yield</span>
                      <span class="finance-value">{$moneyDisplay.format(baseCostPerYield)}</span>
                    </div>
                    <div class="finance-cell">
                      <span class="finance-label">Selling Price</span>
                      <span class="finance-value">{$moneyDisplay.format(sellingPrice)}</span>
                    </div>
                    <div class="finance-cell finance-cell--margin">
                      <span class="finance-label">
                        Margin
                        <button type="button" class="margin-info-btn" on:click|stopPropagation={() => (showMarginInfo = !showMarginInfo)} aria-label="Margin guide">
                          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                        </button>
                      </span>
                      <span class="finance-value {marginClass(marginPct)}">{marginPct.toFixed(1)}%</span>
                      {#if showMarginInfo}
                        <div class="margin-info-popup" transition:fly={{ y: 6, duration: 180 }}>
                          <div class="mip-row"><span class="mip-dot mip-dot--green"></span><strong>65%+</strong> — Strong</div>
                          <div class="mip-row"><span class="mip-dot mip-dot--amber"></span><strong>40–65%</strong> — OK</div>
                          <div class="mip-row"><span class="mip-dot mip-dot--red"></span><strong>&lt;40%</strong> — Review</div>
                        </div>
                      {/if}
                    </div>
                  </div>
                  {#if sellingPrice > 0 && baseCostPerYield > sellingPrice}
                    <div class="alert-loss" transition:fly={{ y: 8, duration: 200 }}>
                      Recipe cost exceeds base price — you lose money on each sale at this price.
                    </div>
                  {/if}
                {:else}
                  <p class="lines-empty">No base recipe lines. Add ingredients for costing and stock deduction.</p>
                {/if}
              </div>
            </section>

            <!-- Variants -->
            <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 160 }}>
              <div class="card-title-row">
                <div class="card-title"><span class="icon" aria-hidden="true"><AppStrokeIcon name="arrows-exchange" size={22} strokeWidth={2} /></span><h3>Variants</h3></div>
                <button class="btn-outline" type="button" on:click={addVariant}>+ Add Variant</button>
              </div>
              <p class="section-hint">Enter only the amount to add to the base price per variant (or negative for less). Optional different BOM per variant — use Copy from base recipe to start from the main ingredients.</p>

              {#if variants.length === 0}
                <div class="empty-variants">
                  <span>No variants</span>
                  <button class="btn-text" type="button" on:click={addVariant}>+ Add one</button>
                </div>
              {:else}
                <div class="page-form variant-list">
                  {#each variants as v, vi}
                    <div class="variant-block" in:fly={{ x: -10, duration: 200 }}>
                      <div class="variant-row">
                        <div class="variant-fields variant-fields--stack">
                          <input type="text" bind:value={v.name} placeholder="e.g. Large" />
                          <div class="field variant-adj-field">
                            <label class="variant-adj-label" for="edit-v-adj-{vi}">Add to base price</label>
                            <div class="price-input price-input--adj">
                              <span class="currency-prefix">{getCurrencySymbol(branchCurrency)}</span>
                              <input
                                id="edit-v-adj-{vi}"
                                type="number"
                                step="0.01"
                                bind:value={v.price_adjustment}
                                placeholder="0"
                                aria-describedby="edit-v-adj-hint-{vi}"
                              />
                            </div>
                            <p id="edit-v-adj-hint-{vi}" class="variant-effective-hint">
                              Sells at {$moneyDisplay.format(sellingPrice + (Number(v.price_adjustment) || 0))} each
                            </p>
                          </div>
                        </div>
                        <label class="mini-active-toggle" title="Active">
                          <input type="checkbox" bind:checked={v.is_active} />
                          <span class="mini-slider"></span>
                        </label>
                        <button class="remove-btn" type="button" aria-label="Remove variant" on:click={() => removeVariant(vi)}>
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                      </div>
                      <label class="custom-bom-toggle">
                        <input type="checkbox" bind:checked={v.useCustomRecipe} />
                        <span>Different recipe for this variant</span>
                      </label>
                      {#if v.useCustomRecipe}
                        <div class="variant-bom">
                          <div class="variant-bom-copy-row">
                            <button
                              type="button"
                              class="btn-outline btn--sm"
                              disabled={baseLines.length === 0}
                              on:click={() => copyBaseRecipeToVariant(vi)}
                            >
                              Copy from base recipe
                            </button>
                          </div>
                          <div class="input-group bom-yield">
                            <div class="field">
                              <label for="vyield-qty-{vi}">Yield Qty</label>
                              <input id="vyield-qty-{vi}" type="number" step="0.01" min="0.01" bind:value={v.yield_qty} />
                            </div>
                            <div class="field">
                              <label for="vyield-unit-{vi}">Yield Unit</label>
                              <input id="vyield-unit-{vi}" type="text" bind:value={v.yield_unit} placeholder="portion" />
                            </div>
                          </div>
                          <div class="line-search-wrap">
                            <input
                              type="text"
                              placeholder="Search catalog items..."
                              bind:value={v.lineSearch}
                              on:input={() => searchCatalog(v.lineSearch, vi)}
                            />
                            {#if v.lineResults.length > 0}
                              <ul class="line-dropdown">
                                {#each v.lineResults as ci (ci.id)}
                                  <li>
                                    <button type="button" on:click={() => addVariantLine(vi, ci)}>
                                      <span class="ld-name">{ci.name}</span>
                                      <span class="ld-meta">{ci.usage_unit ?? ''}</span>
                                    </button>
                                  </li>
                                {/each}
                              </ul>
                            {/if}
                          </div>
                          {#if v.lines.length > 0}
                            <div class="lines-header mini">
                              <span class="lh-name">Ingredient</span>
                              <span class="lh-qty">Qty</span>
                              <span class="lh-unit">Unit</span>
                              <span class="lh-wastage">Waste%</span>
                              <span class="lh-cost">Cost</span>
                              <span class="lh-actions"></span>
                            </div>
                            {#each v.lines as line, li}
                              <div class="line-row">
                                <span class="lr-name">{line.name}</span>
                                <input type="number" step="0.001" min="0.001" class="lr-qty" bind:value={line.quantity} />
                                <span class="lr-unit-badge">{line.unit}</span>
                                <input type="number" step="1" min="0" max="99" class="lr-wastage" bind:value={line.wastage_pct} />
                                <span class="lr-cost">
                                  {#if costMap[line.catalog_item_id]}{$moneyDisplay.format(getLineCost(line))}{:else}<span class="lr-cost-loading">···</span>{/if}
                                </span>
                                <button type="button" class="lr-remove" on:click={() => removeVariantLine(vi, li)}>&times;</button>
                              </div>
                            {/each}
                            {@const vTotalCost = (Object.keys(costMap), totalForLines(v.lines))}
                            {@const vCostPerYield = v.yield_qty > 0 ? vTotalCost / v.yield_qty : vTotalCost}
                            {@const vSell = sellingPrice + (Number(v.price_adjustment) || 0)}
                            {@const vMargin = vSell > 0 ? ((vSell - vCostPerYield) / vSell) * 100 : 0}
                            <div class="finance-bar">
                              <div class="finance-cell">
                                <span class="finance-label">Total Cost</span>
                                <span class="finance-value">{$moneyDisplay.format(vTotalCost)}</span>
                              </div>
                              <div class="finance-cell">
                                <span class="finance-label">Cost / yield</span>
                                <span class="finance-value">{$moneyDisplay.format(vCostPerYield)}</span>
                              </div>
                              <div class="finance-cell">
                                <span class="finance-label">Selling Price</span>
                                <span class="finance-value">{$moneyDisplay.format(vSell)}</span>
                              </div>
                              <div class="finance-cell finance-cell--margin">
                                <span class="finance-label">Margin</span>
                                <span class="finance-value {marginClass(vMargin)}">{vMargin.toFixed(1)}%</span>
                              </div>
                            </div>
                            {#if vSell > 0 && vCostPerYield > vSell}
                              <div class="alert-loss" transition:fly={{ y: 8, duration: 200 }}>
                                Recipe cost exceeds this variant&apos;s selling price — you lose money on each sale at this price.
                              </div>
                            {/if}
                          {/if}
                        </div>
                      {/if}
                    </div>
                  {/each}
                </div>
              {/if}
            </section>

          </div>

          <!-- ── Right Column ── -->
          <div class="col-side">

            <!-- Status -->
            <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 100 }}>
              <div class="card-title"><span class="icon" aria-hidden="true"><AppStrokeIcon name="fire" size={22} strokeWidth={2} /></span><h3>Status</h3></div>

              <div class="status-toggles">
                <div class="toggle-item">
                  <div class="t-info">
                    <span>Active</span>
                    <small>Visible to customers</small>
                  </div>
                  <label class="switch">
                    <input type="checkbox" bind:checked={form.is_active} />
                    <span class="slider"></span>
                  </label>
                </div>
                <div class="divider"></div>
                <div class="toggle-item">
                  <div class="t-info">
                    <span>Out of Stock</span>
                    <small>Blocks ordering immediately</small>
                  </div>
                  <label class="switch">
                    <input type="checkbox" bind:checked={form.is_out_of_stock} />
                    <span class="slider warn-slider"></span>
                  </label>
                </div>
              </div>
              {#if ingredientOosWarning}
                <div class="oos-badge" transition:fly={{ y: 6, duration: 200 }}>
                  Ingredient stock: one or more BOM lines show zero quantity in inventory for this branch.
                </div>
              {/if}
            </section>

            <!-- Tax -->
            <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 140 }}>
              <div class="card-title"><span class="icon" aria-hidden="true"><AppStrokeIcon name="tag" size={22} strokeWidth={2} /></span><h3>Pricing</h3></div>
              <div class="page-form">
                <div class="field">
                  <label for="tax-group">Tax Group <span class="field-badge">Takes precedence</span></label>
                  <select id="tax-group" bind:value={form.tax_group_id}>
                    <option value="">— No tax group —</option>
                    {#each taxGroups as tg}
                      <option value={tg.id}>{tg.name} ({tg.rates.map(r => `${r.name} ${(Number(r.rate)*100).toFixed(1)}%`).join(' + ')})</option>
                    {/each}
                  </select>
                </div>
                <div class="field" class:field-muted={!!form.tax_group_id}>
                  <label for="tax-rate">Single Tax Rate {#if form.tax_group_id}<span class="field-badge field-badge--dim">overridden by group</span>{/if}</label>
                  <select id="tax-rate" bind:value={form.tax_rate_id} disabled={!!form.tax_group_id}>
                    <option value="">— No single rate —</option>
                    {#each taxRates as tr}
                      <option value={tr.id}>{tr.name} ({(Number(tr.rate) * 100).toFixed(1)}% · {tr.type})</option>
                    {/each}
                  </select>
                </div>
              </div>
            </section>

            <!-- Availability -->
            <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 180 }}>
              <div class="card-title"><span class="icon" aria-hidden="true"><AppStrokeIcon name="clock" size={22} strokeWidth={2} /></span><h3>Availability</h3></div>
              <p class="section-hint">Optionally restrict when this item can be ordered.</p>

              <div class="page-form">
                <div class="input-group">
                  <div class="field">
                    <label for="from">From</label>
                    <input id="from" type="time" bind:value={form.available_from} />
                  </div>
                  <div class="field">
                    <label for="until">Until</label>
                    <input id="until" type="time" bind:value={form.available_until} />
                  </div>
                </div>

                <div class="field">
                  <span class="field-label-static" id="avail-days-label">Days</span>
                  <div class="day-chips" role="group" aria-labelledby="avail-days-label">
                    {#each DAYS as day}
                      <button
                        type="button"
                        class="day-chip"
                        class:active={availableDays[day.key]}
                        on:click={() => availableDays[day.key] = !availableDays[day.key]}
                      >
                        {day.label}
                      </button>
                    {/each}
                  </div>
                </div>
              </div>
            </section>

            <!-- Meta info -->
            <section class="form-card bento-item info-card" in:fly={{ y: 20, duration: 500, delay: 280 }}>
              <div class="card-title"><span class="icon" aria-hidden="true"><AppStrokeIcon name="chart-bar" size={22} strokeWidth={2} /></span><h3>Item Info</h3></div>
              <p class="section-hint">Reference details and ordering priority for this menu item.</p>
              <div class="meta-list">
                <div class="meta-row">
                  <span class="meta-label">ID</span>
                  <span class="meta-val mono">{item.id.slice(0, 8)}...</span>
                </div>
                <div class="meta-row">
                  <span class="meta-label">Created</span>
                  <span class="meta-val">{new Date(item.created_at).toLocaleDateString()}</span>
                </div>
                <div class="meta-row">
                  <span class="meta-label">Last Updated</span>
                  <span class="meta-val">{new Date(item.updated_at).toLocaleDateString()}</span>
                </div>
                <div class="meta-row">
                  <span class="meta-label">Sort Order</span>
                  <input class="meta-input" type="number" bind:value={form.sort_order} />
                </div>
              </div>
            </section>
          </div>
        </div>

        <!-- ── Bottom Actions ── -->
        <div class="bottom-actions" in:fly={{ y: 10, duration: 400, delay: 300 }}>
          <button class="btn-danger" on:click={() => showDeleteModal = true}>Delete Item</button>
          <div class="right-actions">
            <button class="btn-soft" on:click={() => goto('/menus')}>Discard</button>
            <button class="btn-primary" on:click={save} disabled={saving}>
              {saving ? 'Saving...' : 'Save Changes'}
            </button>
          </div>
        </div>

      </div>
    {/if}
  </main>
</div>

<!-- ── Delete Confirm ── -->
{#if showDeleteModal}
  <div
    class="modal-overlay"
    transition:fade
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="modal-card modal-sm bento-item" in:fly={{ y: 20, duration: 300 }}>
      <div class="delete-icon" aria-hidden="true"><AppStrokeIcon name="trash" size={48} strokeWidth={1.65} /></div>
      <h2>Delete Item?</h2>
      <p>
        <strong>"{form.name}"</strong> will be permanently removed from your menu.
        This action cannot be undone.
      </p>
      <div class="modal-footer">
        <button class="btn-soft" on:click={() => showDeleteModal = false}>Cancel</button>
        <button class="btn-danger" on:click={deleteItem}>Yes, Delete</button>
      </div>
    </div>
  </div>
{/if}

<style>
  .edit-canvas { display: flex; flex-direction: column; gap: 16px; max-width: 1200px; margin: 0 auto; }

  .edit-hero { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 16px; padding: 30px; background: var(--color-nav-slate); color: var(--color-text-inverse); border: none; }
  .hero-title { font-size: 30px; font-weight: 900; margin: 6px 0; letter-spacing: -1px; color: var(--color-text-inverse); }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.55; font-weight: 600; }
  .hero-right { display: flex; flex-direction: column; align-items: flex-end; gap: 12px; }
  .item-status-badges { display: flex; gap: var(--space-sm); }
  .hero-actions { display: flex; gap: 10px; }
  .btn-danger-sm { background: rgba(227,66,52,0.15); color: var(--color-brand-persimmon); border: 1px solid rgba(227,66,52,0.3); padding: 12px 18px; border-radius: var(--radius-bento-sm); font-weight: 800; font-family: inherit; cursor: pointer; transition: 0.2s; min-height: 44px; }
  .btn-danger-sm:hover { background: var(--color-brand-persimmon); color: var(--color-text-inverse); }

  .field-badge {
    display: inline-block;
    font-size: 10px;
    font-weight: 800;
    padding: 2px 7px;
    border-radius: 20px;
    margin-left: 6px;
    background: rgba(227,66,52,0.1);
    color: var(--color-brand-persimmon);
    text-transform: uppercase;
    letter-spacing: 0.3px;
    vertical-align: middle;
  }
  .field-badge--dim {
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .field-muted select { opacity: 0.45; }

  .form-layout { display: grid; grid-template-columns: 1fr min(360px, 100%); gap: 16px; align-items: start; }
  .col-main,
  .col-side { display: flex; flex-direction: column; gap: 16px; }
  .form-card { display: flex; flex-direction: column; gap: 16px; padding: 30px; }
  .form-card :global(.page-form) { gap: 16px; }
  .card-title--hint {
    flex-wrap: wrap;
    align-items: center;
    row-gap: 4px;
  }
  .field .field-label-static {
    display: block;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    margin-bottom: 8px;
  }
  .card-title-row { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
  .bom-link { font-size: var(--text-xs); font-weight: 800; color: var(--color-brand-persimmon); text-decoration: none; }
  .bom-link:hover { text-decoration: underline; }
  .section-hint { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }
  .bom-yield { margin-bottom: 8px; }

  .lines-section { display: flex; flex-direction: column; gap: 12px; }
  .line-search-wrap { position: relative; }
  .line-search-wrap > input {
    width: 100%; box-sizing: border-box;
    background: var(--color-field-mist); border: 2px solid transparent; padding: 12px var(--space-md); border-radius: 14px;
    font-family: inherit; font-size: var(--text-sm); font-weight: 600; outline: none; min-height: 44px;
  }
  .line-search-wrap > input:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .line-dropdown {
    position: absolute; z-index: 20; left: 0; right: 0; top: 100%; margin: 4px 0 0; padding: 6px; list-style: none;
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand); border-radius: 12px;
    box-shadow: 0 12px 40px rgba(0,0,0,0.12); max-height: 220px; overflow-y: auto;
  }
  .line-dropdown button {
    width: 100%; text-align: left; border: none; background: transparent; padding: 10px 12px; border-radius: 10px;
    cursor: pointer; display: flex; justify-content: space-between; align-items: center; gap: 10px; font-family: inherit;
  }
  .line-dropdown button:hover { background: var(--color-field-mist); }
  .ld-name { font-weight: 800; font-size: var(--text-sm); }
  .ld-meta { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; }
  .lines-header, .lines-header.mini {
    display: grid; grid-template-columns: 1fr 72px 64px 56px 72px 28px; gap: 8px; align-items: center;
    font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-pebble);
    padding: 4px 0;
  }
  .lines-list { display: flex; flex-direction: column; gap: 8px; }
  .line-row {
    display: grid; grid-template-columns: 1fr 72px 64px 56px 72px 28px; gap: 8px; align-items: center;
    background: var(--color-field-mist); border-radius: 12px; padding: 8px 10px;
  }
  .lr-name { font-weight: 700; font-size: var(--text-sm); min-width: 0; }
  .lr-qty, .lr-wastage {
    background: var(--color-surface-pure); border: 2px solid transparent; border-radius: 10px; padding: 8px; font-weight: 700;
    font-family: inherit; font-size: var(--text-sm); min-height: 40px; outline: none;
  }
  .lr-qty:focus, .lr-wastage:focus { border-color: var(--color-brand-persimmon); }
  .lr-unit-badge { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-align: center; }
  .lr-cost { font-weight: 800; font-size: var(--text-sm); text-align: right; }
  .lr-cost-loading { color: var(--color-text-pebble); }
  .lr-remove {
    border: none; background: transparent; color: var(--color-text-pebble); font-size: 20px; line-height: 1; cursor: pointer; border-radius: 8px;
  }
  .lr-remove:hover { background: var(--color-brand-persimmon); color: var(--color-text-inverse); }
  .lines-empty { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }

  .finance-bar {
    display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-top: 12px; padding: 14px;
    background: var(--color-nav-slate); color: var(--color-text-inverse); border-radius: 16px;
  }
  .finance-cell { display: flex; flex-direction: column; gap: 4px; position: relative; }
  .finance-label { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; opacity: 0.55; display: flex; align-items: center; gap: 6px; }
  .finance-value { font-size: var(--text-base); font-weight: 900; }
  .margin-info-btn {
    border: none; background: rgba(255,255,255,0.12); color: inherit; border-radius: 8px; padding: 2px; cursor: pointer; display: inline-flex;
  }
  .margin--green { color: var(--color-status-jade); }
  .margin--amber { color: var(--color-status-amber, #f59e0b); }
  .margin--red { color: var(--color-brand-persimmon); }
  .margin-info-popup {
    position: absolute; z-index: 30; top: 100%; left: 0; margin-top: 8px; padding: 10px 12px; border-radius: 12px;
    background: var(--color-surface-pure); color: var(--color-text-ink); box-shadow: 0 12px 40px rgba(0,0,0,0.15); font-size: var(--text-xs); font-weight: 600; min-width: 200px;
  }
  .mip-row { display: flex; align-items: center; gap: 8px; margin: 4px 0; }
  .mip-dot { width: 8px; height: 8px; border-radius: 50%; }
  .mip-dot--green { background: var(--color-status-jade); }
  .mip-dot--amber { background: var(--color-status-amber, #f59e0b); }
  .mip-dot--red { background: var(--color-brand-persimmon); }
  .alert-loss {
    margin-top: 10px; padding: 12px 14px; border-radius: 12px; background: rgba(227, 66, 52, 0.12); color: var(--color-brand-persimmon);
    font-size: var(--text-sm); font-weight: 700;
  }
  .oos-badge {
    margin-top: 12px; padding: 10px 12px; border-radius: 12px; background: rgba(245, 158, 11, 0.15); color: var(--color-status-terracotta);
    font-size: var(--text-xs); font-weight: 800;
  }
  .variant-block { display: flex; flex-direction: column; gap: 10px; padding-bottom: 14px; border-bottom: 1px solid var(--color-stroke-sand); }
  .variant-block:last-child { border-bottom: none; }
  .custom-bom-toggle { display: flex; align-items: center; gap: 10px; font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); cursor: pointer; }
  .custom-bom-toggle input { width: 16px; height: 16px; }
  .variant-bom { padding-left: 8px; border-left: 3px solid var(--color-stroke-sand); margin-left: 4px; }

  textarea { background: var(--color-field-mist); border: 2px solid transparent; padding: 14px 18px; border-radius: 16px; font-family: inherit; font-size: var(--text-sm); font-weight: 600; resize: vertical; outline: none; width: 100%; box-sizing: border-box; transition: 0.2s; }
  textarea:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }

  .price-input { position: relative; }
  .currency-prefix { position: absolute; left: var(--space-md); top: 50%; transform: translateY(-50%); font-weight: 900; color: var(--color-text-pebble); }
  .price-input input { padding-left: var(--space-xl); }

  .req { color: var(--color-brand-persimmon); }
  .err-msg { font-size: var(--text-xs); color: var(--color-brand-persimmon); font-weight: 700; }
  input.error, select.error { border-color: var(--color-brand-persimmon) !important; }

  /* Variants */
  .empty-variants { background: var(--color-field-mist); border-radius: 14px; padding: 20px; text-align: center; display: flex; flex-direction: column; align-items: center; gap: var(--space-sm); font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; }
  .variant-list { display: flex; flex-direction: column; gap: 14px; }
  .variant-row { display: flex; align-items: center; gap: 10px; }
  .variant-fields { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; flex: 1; }
  .variant-fields--stack { grid-template-columns: 1fr; align-items: start; }
  .variant-adj-field { margin: 0; gap: 6px; }
  .variant-adj-label {
    display: block;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    margin-bottom: 4px;
  }
  .variant-effective-hint {
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .price-input--adj input { padding-left: calc(var(--space-xl) + 10px); }
  .variant-bom-copy-row { margin-bottom: 10px; }
  .variant-bom-copy-row :global(.btn--sm) {
    padding: 7px 14px;
    font-size: var(--text-xs);
    min-height: 34px;
    border-radius: 10px;
  }
  .variant-fields input { background: var(--color-field-mist); border: 2px solid transparent; padding: 12px var(--space-md); border-radius: 14px; font-family: inherit; font-size: var(--text-sm); font-weight: 600; outline: none; transition: 0.2s; min-height: 44px; }
  .variant-fields input:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .remove-btn { width: 34px; height: 34px; border-radius: 10px; border: none; background: var(--color-field-mist); cursor: pointer; display: flex; align-items: center; justify-content: center; color: var(--color-text-pebble); flex-shrink: 0; transition: 0.15s; font-family: inherit; }
  .remove-btn:hover { background: var(--color-brand-persimmon); color: var(--color-text-inverse); }
  .mini-active-toggle { cursor: pointer; }
  .mini-active-toggle input { display: none; }
  .mini-active-toggle .mini-slider { display: block; width: 32px; height: 18px; background: var(--color-stroke-sand); border-radius: 20px; position: relative; transition: 0.3s; }
  .mini-active-toggle .mini-slider::before { content: ''; position: absolute; width: 12px; height: 12px; background: var(--color-surface-pure); border-radius: 50%; top: 3px; left: 3px; transition: 0.3s; }
  .mini-active-toggle input:checked + .mini-slider { background: var(--color-status-jade); }
  .mini-active-toggle input:checked + .mini-slider::before { transform: translateX(14px); }

  /* Status Toggles */
  .status-toggles { display: flex; flex-direction: column; }
  .toggle-item { display: flex; align-items: center; justify-content: space-between; padding: 14px 0; gap: var(--space-md); }
  .t-info span { font-weight: 800; font-size: var(--text-base); display: block; }
  .t-info small { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; }
  .warn-slider { background-color: var(--color-status-terracotta) !important; }

  /* Day chips */
  .day-chips { display: flex; gap: 6px; flex-wrap: wrap; }
  .day-chip { padding: 6px 12px; border-radius: 10px; border: 2px solid var(--color-stroke-sand); background: transparent; font-family: inherit; font-size: var(--text-xs); font-weight: 800; cursor: pointer; color: var(--color-text-pebble); transition: 0.15s; min-height: 44px; }
  .day-chip.active { background: var(--color-nav-slate); color: var(--color-text-inverse); border-color: var(--color-nav-slate); }

  /* Meta info */
  .info-card {
    background: linear-gradient(180deg, var(--color-surface-pure) 0%, color-mix(in srgb, var(--color-field-mist) 58%, white) 100%);
    border-color: var(--color-stroke-sand);
  }
  .meta-list { display: flex; flex-direction: column; gap: 10px; }
  .meta-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 10px 12px;
    border-radius: 12px;
    background: color-mix(in srgb, var(--color-field-mist) 74%, white);
    border: 1px solid color-mix(in srgb, var(--color-stroke-sand) 86%, white);
  }
  .meta-label { font-size: 11px; font-weight: 900; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.06em; }
  .meta-val { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .meta-val.mono { font-family: monospace; font-size: var(--text-xs); background: var(--color-surface-pure); padding: 4px 8px; border-radius: 8px; border: 1px solid var(--color-stroke-sand); }
  .meta-input {
    width: 82px;
    background: var(--color-surface-pure);
    border: 2px solid var(--color-stroke-sand);
    padding: 6px 10px;
    border-radius: 10px;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 800;
    outline: none;
    text-align: center;
    min-height: 42px;
    color: var(--color-text-ink);
  }
  .meta-input:focus {
    border-color: var(--color-brand-persimmon);
  }

  /* Bottom */
  .bottom-actions { display: flex; justify-content: space-between; align-items: center; padding-top: var(--space-sm); }
  .right-actions { display: flex; gap: 10px; }

  /* Modal */
  .modal-overlay { position: fixed; inset: 0; background: rgba(15,23,42,0.65); backdrop-filter: blur(10px); display: flex; align-items: center; justify-content: center; z-index: 1000; padding: 20px; }
  .modal-card { width: 100%; max-width: 500px; box-shadow: 0 40px 100px rgba(0,0,0,0.2); }
  .modal-sm { max-width: 380px; text-align: center; padding: var(--space-2xl) var(--space-xl); }
  .modal-sm h2 { font-size: 22px; font-weight: 900; margin: 0 0 10px; }
  .modal-sm p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; line-height: 1.5; margin: 0 0 var(--space-lg); }
  .modal-footer { display: flex; justify-content: center; gap: 10px; }
  .delete-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 14px;
    color: var(--color-brand-persimmon);
    opacity: 0.85;
  }

  /* Loading */
  .loading-state { display: flex; flex-direction: column; align-items: center; justify-content: center; height: 50vh; gap: var(--space-md); color: var(--color-text-pebble); font-weight: 600; }
  .error-state { text-align: center; padding: 60px; max-width: 400px; margin: 60px auto; }
  .error-state h2 { margin-bottom: 20px; }

  /* Toast */
  .dd-toast { position: fixed; bottom: 30px; right: 30px; z-index: 2000; background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 14px 20px; border-radius: 14px; font-size: var(--text-sm); font-weight: 700; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
  .dd-toast.error { background: var(--color-brand-persimmon); }

  @media (max-width: 900px) {
    .edit-canvas { gap: 16px; }
    .form-layout { grid-template-columns: 1fr; gap: 16px; }
    .col-main,
    .col-side { gap: 16px; }
    .edit-hero {
      flex-direction: column;
      align-items: flex-start;
      padding: 24px;
    }
    .form-card { padding: 24px; }
    .hero-right { align-items: flex-start; }
    .hero-actions {
      width: 100%;
      flex-wrap: wrap;
    }
    .hero-actions .btn-primary,
    .hero-actions .btn-danger-sm {
      flex: 1 1 0;
      min-width: 150px;
    }
    .input-group { grid-template-columns: 1fr; gap: 12px; }
    .variant-fields { grid-template-columns: 1fr; }
    .variant-row { align-items: flex-start; flex-wrap: wrap; }
    .variant-row .remove-btn { margin-left: auto; }
    .lines-header,
    .lines-header.mini { display: none; }
    .line-row {
      grid-template-columns: 1fr 1fr;
      gap: 10px 8px;
      padding: 10px;
    }
    .lr-name { grid-column: 1 / -1; }
    .lr-cost { text-align: left; }
    .lr-remove { justify-self: end; align-self: center; }
    .finance-bar { grid-template-columns: 1fr 1fr; }
    .bottom-actions { flex-direction: column; gap: 10px; align-items: stretch; }
    .right-actions { justify-content: flex-end; }
  }

  @media (max-width: 640px) {
    .page-viewport.app-page-shell {
      padding-left: 10px;
      padding-right: 10px;
    }
    .edit-canvas { gap: 12px; }
    .edit-hero {
      padding: 16px;
      gap: 12px;
      border-radius: 14px;
    }
    .hero-title {
      font-size: 24px;
      letter-spacing: -0.02em;
    }
    .hero-sub {
      font-size: 13px;
      margin-top: 6px;
    }
    .hero-actions {
      display: grid;
      grid-template-columns: 1fr;
      gap: 10px;
      width: 100%;
    }
    .hero-actions .btn-primary,
    .hero-actions .btn-danger-sm {
      width: 100%;
      min-height: 44px;
      padding-left: 14px;
      padding-right: 14px;
    }
    .form-layout { gap: 12px; }
    .col-main,
    .col-side { gap: 12px; }
    .form-card {
      padding: 16px;
      gap: 12px;
      border-radius: 14px;
    }
    .form-card :global(.page-form) { gap: 12px; }
    .variant-block {
      gap: 8px;
      padding-bottom: 12px;
    }
    .variant-bom {
      padding-left: 0;
      margin-left: 0;
      border-left: none;
      border-top: 2px solid var(--color-stroke-sand);
      padding-top: 10px;
    }
    .finance-bar {
      grid-template-columns: 1fr;
      gap: 8px;
      padding: 12px;
    }
    .day-chips { gap: 8px; }
    .day-chip {
      flex: 1 1 calc(25% - 8px);
      justify-content: center;
      min-width: 62px;
    }
    .meta-row {
      padding: 9px 10px;
      border-radius: 10px;
    }
    .meta-label {
      font-size: 10px;
    }
    .meta-input {
      width: 76px;
      min-height: 40px;
      font-size: 13px;
    }
    .bottom-actions {
      display: grid;
      grid-template-columns: 1fr;
      gap: 10px;
      padding-top: 8px;
    }
    .right-actions {
      display: grid;
      grid-template-columns: 1fr;
      gap: 10px;
      width: 100%;
    }
    .right-actions .btn-soft,
    .right-actions .btn-primary,
    .bottom-actions .btn-danger {
      width: 100%;
    }
    .dd-toast {
      left: 10px;
      right: 10px;
      bottom: 14px;
      width: auto;
    }
  }
</style>
