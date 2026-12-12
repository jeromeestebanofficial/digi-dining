<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { onMount, tick } from 'svelte';
  import { menuService, type MenuCategory, type CreateItemPayload } from '$lib/services/menu.service';
  import type { TaxRate, TaxGroup } from '$lib/services/tax.service';
  import { catalogService } from '$lib/services/catalog.service';
  import { recipeService } from '$lib/services/recipe.service';
  import { taxService } from '$lib/services/tax.service';
  import { inventoryService } from '$lib/services/inventory.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { getCurrencySymbol, resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { CatalogItem, IngredientCostInfo } from '$lib/types';
  import type { InventoryItem } from '$lib/types/inventory.types';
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

  let catalogItems: CatalogItem[] = [];
  let taxRates: TaxRate[] = [];
  let taxGroups: TaxGroup[] = [];
  let inventoryByCatalog: Record<string, InventoryItem> = {};

  // ── State ─────────────────────────────────────────────────────────────
  let categories: MenuCategory[] = [];
  let saving = false;
  let toast: { msg: string; type: 'success' | 'error' } | null = null;

  // ── Form ──────────────────────────────────────────────────────────────
  let form = {
    branch_id: '',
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

  /** Set after successful upload via MenuItemImageField; sent as `image_path` on create. */
  let itemImagePath: string | null = null;

  // ── Recipe (base) ─────────────────────────────────────────────────────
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

  let showCreateOnboarding = false;
  const CREATE_MENU_ONBOARDING_KEY = 'dd:menus:create:onboarding-complete:v1';

  // ── Variants ──────────────────────────────────────────────────────────
  let variants: VariantForm[] = [];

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

  async function refreshCategories() {
    try {
      const catRes = await menuService.getCategories();
      categories = catRes.data ?? [];
      if (categories.length === 0) {
        form.category_id = '';
        return;
      }

      const stillExists = categories.some((cat) => cat.id === form.category_id);
      if (!stillExists) {
        form.category_id = categories[0].id;
      }
      if (!form.branch_id) {
        form.branch_id = categories[0].branch_id;
      }
    } catch {
      // Background refresh should fail silently.
    }
  }

  // ── Load ──────────────────────────────────────────────────────────────
  onMount(() => {
    void (async () => {
      try {
        showCreateOnboarding = localStorage.getItem(CREATE_MENU_ONBOARDING_KEY) !== '1';
      } catch {
        showCreateOnboarding = true;
      }
      if ($activeBranch?.id) {
        form.branch_id = $activeBranch.id;
      }
      try {
        const branchForTax = form.branch_id || $activeBranch?.id;
        const [catalogRes, taxRes, groupRes, invRes] = await Promise.all([
          catalogService.getAll(undefined, undefined, 1, 500),
          taxService.getActive(branchForTax),
          taxService.getGroups(branchForTax),
          form.branch_id
            ? inventoryService.getAll(form.branch_id, undefined, undefined, 1, 500)
            : Promise.resolve({ data: [] as InventoryItem[] }),
        ]);
        await refreshCategories();
        catalogItems = catalogRes.data ?? [];
        taxRates = taxRes.data ?? [];
        taxGroups = groupRes.data ?? [];
        const invList = invRes.data ?? [];
        inventoryByCatalog = Object.fromEntries(
          invList.filter((r) => r.catalog_item_id).map((r) => [r.catalog_item_id as string, r])
        );
      } catch {
        showToast('Could not load categories', 'error');
      }
    })();

    const onVisibility = () => {
      if (!document.hidden) void refreshCategories();
    };
    const onFocus = () => {
      void refreshCategories();
    };
    document.addEventListener('visibilitychange', onVisibility);
    window.addEventListener('focus', onFocus);

    return () => {
      document.removeEventListener('visibilitychange', onVisibility);
      window.removeEventListener('focus', onFocus);
    };
  });

  function completeCreateOnboarding() {
    showCreateOnboarding = false;
    try {
      localStorage.setItem(CREATE_MENU_ONBOARDING_KEY, '1');
    } catch {
      // Ignore storage errors.
    }
  }

  $: hasTaxConfigured = !!form.tax_group_id || !!form.tax_rate_id;
  $: hasCategoryConfigured = !!form.category_id;
  $: hasRecipeConfigured = baseLines.length > 0;
  $: hasCatalogConfigured = catalogItems.length > 0;

  function openCatalogPage() {
    goto('/inventory/catalog');
  }

  function openBranchTaxTab() {
    const activeBranchId = $activeBranch?.id;
    if (!activeBranchId) return;
    try {
      localStorage.setItem(`dd_branch_detail_tab_${activeBranchId}`, 'tax');
    } catch {
      // Ignore storage failures.
    }
    goto(`/branch/${activeBranchId}`);
  }

  function showToast(msg: string, type: 'success' | 'error' = 'success') {
    toast = { msg, type };
    setTimeout(() => (toast = null), 3000);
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
    v.lines = baseLines.map((l) => ({ ...l, catalog_item_id: l.catalog_item_id, quantity: l.quantity, unit: l.unit, wastage_pct: l.wastage_pct, name: l.name }));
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

  // ── Validate ──────────────────────────────────────────────────────────
  let errors: Record<string, string> = {};

  function validate(): boolean {
    errors = {};
    if (!form.name.trim()) errors.name = 'Name is required';
    if (!form.category_id) errors.category_id = 'Category is required';
    if (!form.base_price || isNaN(Number(form.base_price))) errors.base_price = 'Valid price is required';
    if (Number(form.base_price) < 0) errors.base_price = 'Price cannot be negative';
    return Object.keys(errors).length === 0;
  }

  function focusAndScrollField(el: HTMLInputElement | HTMLSelectElement) {
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    // Double focus pass improves reliability on mobile after smooth scrolling.
    requestAnimationFrame(() => {
      el.focus({ preventScroll: true });
      setTimeout(() => el.focus({ preventScroll: true }), 180);
    });
  }

  function scrollToFirstErrorField() {
    const fieldOrder: Array<{ errorKey: string; elementId: string }> = [
      { errorKey: 'name', elementId: 'item-name' },
      { errorKey: 'category_id', elementId: 'item-cat' },
      { errorKey: 'base_price', elementId: 'item-price' },
    ];

    for (const field of fieldOrder) {
      if (!errors[field.errorKey]) continue;
      const el = document.getElementById(field.elementId) as
        | HTMLInputElement
        | HTMLSelectElement
        | null;
      if (!el) continue;

      focusAndScrollField(el);
      return;
    }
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

  // ── Submit ────────────────────────────────────────────────────────────
  async function submit() {
    if (!validate()) {
      await tick();
      scrollToFirstErrorField();
      return;
    }
    saving = true;

    const selectedDays = Object.entries(availableDays)
      .filter(([, v]) => v)
      .map(([k]) => k);

    const payload: CreateItemPayload = {
      branch_id: form.branch_id,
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
      variants: variants
        .filter((v) => v.name.trim())
        .map((v) => {
          const adj = Number(v.price_adjustment);
          const row: NonNullable<CreateItemPayload['variants']>[number] = {
            name: v.name.trim(),
            price_adjustment: Number.isFinite(adj) ? adj : 0,
            is_active: v.is_active,
          };
          if (v.useCustomRecipe && v.lines.length) {
            row.recipe = {
              yield_qty: v.yield_qty,
              yield_unit: v.yield_unit || 'portion',
              lines: linesPayload(v.lines),
            };
          }
          return row;
        }),
    };

    if (baseLines.length > 0) {
      payload.recipe = {
        yield_qty: baseYieldQty,
        yield_unit: baseYieldUnit || 'portion',
        lines: linesPayload(baseLines),
      };
    }

    try {
      await menuService.createItem(payload);
      showToast('Item created successfully!');
      setTimeout(() => goto('/menus'), 1000);
    } catch {
      showToast('Failed to create item', 'error');
    } finally {
      saving = false;
    }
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
  <button type="button" class="nav-back" aria-label="Back to menu catalog" on:click={() => goto('/menus')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="page-scroll-area">
    <div class="create-canvas">

      <!-- ── Header ── -->
      <section class="create-hero bento-item" in:fly={{ y: 20, duration: 500 }}>
        <div class="create-hero-text">
          <span class="kicker">Menu management</span>
          <div class="create-hero-title-row">
            <h1 class="hero-title">Add menu item</h1>
            <FieldHint
              text="Start with name, price, and category. Recipe (ingredients), variants, and hours are optional—expand sections as you need them."
            />
          </div>
          <p class="hero-sub">Guests see the name, description, and price. Kitchen uses recipe and prep station for tickets.</p>
        </div>
        <div class="hero-actions">
          <button type="button" class="btn-soft" on:click={() => goto('/menus')}>Back</button>
          <button type="button" class="btn-primary" on:click={submit} disabled={saving}>
            {saving ? 'Creating…' : 'Create item'}
          </button>
        </div>
      </section>

      {#if showCreateOnboarding}
        <section class="create-onboarding bento-item" in:fly={{ y: 12, duration: 320 }}>
          <div class="onboarding-head">
            <div>
              <p class="onboarding-kicker">Getting started</p>
              <h2>Finish these setup steps for this menu item</h2>
            </div>
            <button type="button" class="btn-soft onboarding-complete-btn" on:click={completeCreateOnboarding}>
              Mark as complete
            </button>
          </div>

          <div class="onboarding-list">
            <button type="button" class="onboarding-step onboarding-step-btn" class:is-done={hasCatalogConfigured} on:click={openCatalogPage}>
              <span class="onboarding-check" aria-hidden="true">{hasCatalogConfigured ? '✓' : '1'}</span>
              <div class="onboarding-copy">
                <h3>Add catalog items (optional)</h3>
                <p>Add ingredients/products in Inventory Catalog so BOM and costing setup is easier. Skip if you only need quick menu publishing.</p>
              </div>
              <span class="onboarding-arrow" aria-hidden="true">→</span>
            </button>

            <button type="button" class="onboarding-step onboarding-step-btn" class:is-done={hasTaxConfigured} on:click={openBranchTaxTab}>
              <span class="onboarding-check" aria-hidden="true">{hasTaxConfigured ? '✓' : '2'}</span>
              <div class="onboarding-copy">
                <h3>Fill tax (optional)</h3>
                <p>Select a tax group or single tax rate if your branch uses tax. You can skip this if tax is not configured yet.</p>
              </div>
              <span class="onboarding-arrow" aria-hidden="true">→</span>
            </button>

            <button type="button" class="onboarding-step onboarding-step-btn" class:is-done={hasCategoryConfigured}>
              <span class="onboarding-check" aria-hidden="true">{hasCategoryConfigured ? '✓' : '3'}</span>
              <div class="onboarding-copy">
                <h3>Choose category (required)</h3>
                <p>Pick the correct category so this item appears in the right menu section for staff and guests.</p>
              </div>
              <span class="onboarding-arrow" aria-hidden="true">→</span>
            </button>

          </div>
        </section>
      {/if}

      <div class="form-layout">

        <!-- ── Left Column ── -->
        <div class="col-main">

          <!-- Basic Info -->
          <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 80 }}>
            <div class="card-title card-title--hint">
              <h3>Basic information</h3>
              <FieldHint text="This block controls what guests and staff see first: title, optional marketing text, sell price, internal SKU, and which menu section the dish sits under." />
            </div>

            <div class="page-form">
              <div class="field">
                <div class="label-row">
                  <label for="item-name">Item name <span class="req">*</span></label>
                  <FieldHint text="Shown on the guest menu, cart, and printed tickets. Keep it short and recognizable." />
                </div>
                <input id="item-name" type="text" bind:value={form.name} placeholder="e.g. Signature wagyu burger" class:error={errors.name} />
                {#if errors.name}<span class="err-msg">{errors.name}</span>{/if}
              </div>

              <div class="field">
                <div class="label-row">
                  <label for="item-desc">Description</label>
                  <FieldHint text="Optional detail under the name for guests ordering on phone or kiosk. Ingredients or dietary notes go here if you want them public." />
                </div>
                <textarea id="item-desc" bind:value={form.description} placeholder="Optional — what makes this dish special…" rows="3"></textarea>
              </div>

              <div class="input-group">
                <div class="field">
                  <div class="label-row">
                    <label for="item-price">Base price <span class="req">*</span></label>
                    <FieldHint text="Default selling price before tax. Variants can override this when you add sizes or add-ons." />
                  </div>
                  <div class="price-input">
                    <span class="currency-prefix">{getCurrencySymbol(branchCurrency)}</span>
                    <input id="item-price" type="number" min="0" step="0.01" bind:value={form.base_price} placeholder="0.00" class:error={errors.base_price} />
                  </div>
                  {#if errors.base_price}<span class="err-msg">{errors.base_price}</span>{/if}
                </div>

                <div class="field">
                  <div class="label-row">
                    <label for="item-sku">SKU <span class="opt-label">(optional)</span></label>
                    <FieldHint text="Internal code for reports and inventory links. Guests never see it." />
                  </div>
                  <input id="item-sku" type="text" bind:value={form.sku} placeholder="e.g. BRG-001" />
                </div>
              </div>

              <div class="field">
                <div class="label-row">
                  <label for="item-cat">Category <span class="req">*</span></label>
                  <FieldHint text="Groups the item in POS filters and on the online menu. Create categories on the main Menu page if the list is empty." />
                </div>
                <select id="item-cat" bind:value={form.category_id} class:error={errors.category_id}>
                  <option value="">Select a category…</option>
                  {#each categories as cat}
                    <option value={cat.id}>{cat.name}</option>
                  {/each}
                </select>
                {#if errors.category_id}<span class="err-msg">{errors.category_id}</span>{/if}
                <span class="warn-hint">
                  {#if categories.length === 0}
                    No categories yet.
                  {:else}
                    Want to add more categories?
                  {/if}
                  <a href="/menus" target="_blank" rel="noopener noreferrer"> Open Menu page in a new tab.</a>
                  Return here and categories will refresh automatically.
                </span>
              </div>
            </div>
          </section>

          <!-- Recipe BOM -->
          <section class="form-card bento-item bom-card" in:fly={{ y: 20, duration: 500, delay: 120 }}>
            <div class="card-title-row">
              <div class="card-title card-title--hint">
                <h3>Recipe / BOM</h3>
                <FieldHint
                  text="Optional bill of materials: catalog ingredients and how much goes into one “yield” (e.g. one plate). Used for food cost and margin. Same idea as Inventory → Recipes."
                />
              </div>
              <a class="bom-link" href="/inventory/recipes">Inventory recipes</a>
            </div>
            <p class="section-hint">Skip this if you only need the item on the menu without costing.</p>

            <div class="input-group bom-yield">
              <div class="field">
                <div class="label-row">
                  <label for="byield">Yield quantity</label>
                  <FieldHint text="How many portions (or batches) the ingredient list below produces. Example: yield 2 means the BOM makes two servings." />
                </div>
                <input id="byield" type="number" step="0.01" min="0.01" bind:value={baseYieldQty} />
              </div>
              <div class="field">
                <div class="label-row">
                  <label for="byunit">Yield unit</label>
                  <FieldHint text="Word for what you count: portion, batch, pizza, etc. It labels costing only—not shown to guests." />
                </div>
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
                <p class="lines-empty">No ingredients yet. Optional, but recommended for food costing.</p>
              {/if}
            </div>
          </section>

          <!-- Variants -->
          <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 160 }}>
            <div class="card-title-row">
              <div class="card-title card-title--hint">
                <h3>Variants</h3>
                <FieldHint
                  text="Optional sizes or options. Enter only the amount to add to the base price (e.g. +10). Use a negative number if this variant costs less. Turn on “different recipe” only when that option needs its own ingredient list — use Copy from base recipe to start from the main BOM."
                />
              </div>
              <button class="btn-outline" type="button" on:click={addVariant}>+ Add variant</button>
            </div>
            <p class="section-hint">Leave empty if this item has a single price.</p>

            {#if variants.length === 0}
              <div class="empty-variants">
                <span>No variants added</span>
                <button class="btn-text" type="button" on:click={addVariant}>+ Add size or option</button>
              </div>
            {:else}
              <div class="page-form variant-list">
                {#each variants as v, vi}
                  <div class="variant-block" in:fly={{ x: -10, duration: 200 }}>
                    <div class="variant-row">
                      <div class="variant-fields variant-fields--stack">
                        <input type="text" bind:value={v.name} placeholder="Variant name (e.g. Large)" />
                        <div class="field variant-adj-field">
                          <label class="variant-adj-label" for="v-adj-{vi}">Add to base price</label>
                          <div class="price-input price-input--adj">
                            <span class="currency-prefix">{getCurrencySymbol(branchCurrency)}</span>
                            <input
                              id="v-adj-{vi}"
                              type="number"
                              step="0.01"
                              bind:value={v.price_adjustment}
                              placeholder="0"
                              aria-describedby="v-adj-hint-{vi}"
                            />
                          </div>
                          <p id="v-adj-hint-{vi}" class="variant-effective-hint">
                            Sells at {$moneyDisplay.format(sellingPrice + (Number(v.price_adjustment) || 0))} each
                          </p>
                        </div>
                      </div>
                      <label class="mini-active-toggle" title="Active">
                        <input type="checkbox" bind:checked={v.is_active} />
                        <span class="mini-slider"></span>
                      </label>
                      <button class="remove-btn" type="button" aria-label="Remove variant" on:click={() => removeVariant(vi)}>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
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
                            <label for="v-yield-qty-{vi}">Yield quantity</label>
                            <input id="v-yield-qty-{vi}" type="number" step="0.01" min="0.01" bind:value={v.yield_qty} />
                          </div>
                          <div class="field">
                            <label for="v-yield-unit-{vi}">Yield unit</label>
                            <input id="v-yield-unit-{vi}" type="text" bind:value={v.yield_unit} placeholder="portion" />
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

          <!-- Item image -->
          <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 100 }}>
            <div class="card-title card-title--hint">
              <h3>Item image</h3>
              <FieldHint
                text="Optional photo for this dish on the guest menu and POS. Crop to frame the food; use Enhance for a quick brightness/contrast boost before upload."
              />
            </div>
            <MenuItemImageField
              bind:path={itemImagePath}
              disabled={saving}
              on:error={(e) => showToast(e.detail.message, 'error')}
            />
          </section>

          <!-- Status -->
          <section class="form-card bento-item" in:fly={{ y: 20, duration: 500, delay: 100 }}>
            <div class="card-title card-title--hint">
              <h3>Visibility</h3>
              <FieldHint
                text="Active means the dish can appear on menus when stock rules allow. Out of stock is a quick “86” that stops ordering even if the item is still active."
              />
            </div>

            <div class="status-toggles">
              <div class="toggle-item">
                <div class="t-info">
                  <div class="t-label-row">
                    <span>Active</span>
                    <FieldHint text="When on, the item is eligible to show on guest and staff menus (subject to category and hours)." />
                  </div>
                  <small>Show on menu when available</small>
                </div>
                <label class="switch">
                  <input type="checkbox" bind:checked={form.is_active} />
                  <span class="slider"></span>
                </label>
              </div>
              <div class="divider"></div>
              <div class="toggle-item">
                <div class="t-info">
                  <div class="t-label-row">
                    <span>Out of stock</span>
                    <FieldHint text="Use for temporary 86: guests cannot add the item until you turn this off again." />
                  </div>
                  <small>Blocks ordering until cleared</small>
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
            <div class="card-title card-title--hint">
              <h3>Tax</h3>
              <FieldHint text="Tax group (if set) takes precedence over a single tax rate." />
            </div>
            <div class="page-form">
              <div class="field">
                <div class="label-row">
                  <label for="tax-group">Tax Group <span class="field-badge">Takes precedence</span></label>
                  <FieldHint text="Combined rates from the group apply instead of the single rate below when a group is selected." />
                </div>
                <select id="tax-group" bind:value={form.tax_group_id}>
                  <option value="">— No tax group —</option>
                  {#each taxGroups as tg}
                    <option value={tg.id}>{tg.name} ({tg.rates.map(r => `${r.name} ${(Number(r.rate)*100).toFixed(1)}%`).join(' + ')})</option>
                  {/each}
                </select>
              </div>
              <div class="field" class:field-muted={!!form.tax_group_id}>
                <div class="label-row">
                  <label for="tax-rate">Single Tax Rate {#if form.tax_group_id}<span class="field-badge field-badge--dim">overridden by group</span>{/if}</label>
                  <FieldHint text="Pick one rate when you are not using a tax group above." />
                </div>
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
            <div class="card-title card-title--hint">
              <h3>Availability</h3>
              <FieldHint text="Limit by time of day and weekday—useful for breakfast-only or weekend specials. Leave blank for all day, every day." />
            </div>
            <p class="section-hint">All fields optional.</p>

            <div class="page-form">
              <div class="input-group">
                <div class="field">
                  <div class="label-row">
                    <label for="from">Available from</label>
                    <FieldHint text="Earliest time guests can order this item (branch local time)." />
                  </div>
                  <input id="from" type="time" bind:value={form.available_from} />
                </div>
                <div class="field">
                  <div class="label-row">
                    <label for="until">Available until</label>
                    <FieldHint text="Ordering stops after this time. For overnight windows, split into two items or adjust branch hours." />
                  </div>
                  <input id="until" type="time" bind:value={form.available_until} />
                </div>
              </div>

              <div class="field">
                <div class="label-row">
                  <span id="avail-days-label" class="field-label">Available days</span>
                  <FieldHint text="Tap days to include. Unticked days behave like the item is off the menu that day." />
                </div>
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

        </div>
      </div>

      <!-- ── Bottom Actions ── -->
      <div class="bottom-actions" in:fly={{ y: 10, duration: 400, delay: 300 }}>
        <button class="btn-soft" type="button" on:click={() => goto('/menus')}>Cancel</button>
        <button class="btn-primary" type="button" on:click={submit} disabled={saving}>
          {saving ? 'Creating…' : 'Create item'}
        </button>
      </div>

    </div>
  </main>
</div>

<style>
  .create-canvas {
    display: flex;
    flex-direction: column;
    gap: var(--space-lg);
    margin: 0 auto;
  }

  .create-hero { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 16px; padding: 30px; background: var(--color-nav-slate); color: var(--color-text-inverse); border: none; }
  .create-hero-text { flex: 1; min-width: min(100%, 280px); }
  .create-hero-title-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: var(--space-sm) 0 0; }
  .hero-title { font-size: 34px; font-weight: 900; margin: 0; letter-spacing: -1px; color: var(--color-text-inverse); }
  .hero-sub { margin: 10px 0 0; font-size: var(--text-sm); opacity: 0.55; font-weight: 600; max-width: 52ch; }
  .create-steps-line {
    margin: 12px 0 0;
    font-size: var(--text-xs);
    font-weight: 800;
    letter-spacing: 0.02em;
    color: rgba(255, 255, 255, 0.42);
  }
  .create-hero :global(.fh) { margin-left: 0; }
  .create-hero :global(.fh__btn) {
    border-color: rgba(255, 255, 255, 0.28);
    background: rgba(255, 255, 255, 0.1);
    color: rgba(255, 255, 255, 0.92);
  }
  .create-hero :global(.fh__btn:hover),
  .create-hero :global(.fh__btn[aria-expanded='true']) {
    border-color: rgba(255, 255, 255, 0.45);
    color: var(--color-text-inverse);
    background: rgba(255, 255, 255, 0.16);
  }
  .hero-actions { display: flex; gap: 10px; flex-shrink: 0; flex-wrap: wrap; }
  .hero-actions .btn-primary,
  .hero-actions .btn-soft { min-height: 44px; padding-left: 18px; padding-right: 18px; }
  .create-onboarding {
    display: flex;
    flex-direction: column;
    gap: 16px;
    padding: 30px;
    border: 1px solid color-mix(in srgb, var(--color-brand-persimmon) 22%, var(--color-stroke-sand));
    background: linear-gradient(
      180deg,
      color-mix(in srgb, var(--color-brand-persimmon) 7%, var(--color-surface-pure)) 0%,
      var(--color-surface-pure) 65%
    );
  }
  .onboarding-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    flex-wrap: wrap;
  }
  .onboarding-kicker {
    margin: 0 0 6px;
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-brand-persimmon);
  }
  .onboarding-head h2 {
    margin: 0;
    font-size: clamp(18px, 2.2vw, 22px);
    font-weight: 900;
    color: var(--color-text-ink);
    letter-spacing: -0.01em;
  }
  .onboarding-complete-btn {
    min-height: 40px;
    padding: 10px 14px;
    font-size: var(--text-xs);
    font-weight: 800;
  }
  .onboarding-list {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
  }
  .onboarding-step {
    display: grid;
    grid-template-columns: 24px minmax(0, 1fr) 16px;
    align-items: start;
    column-gap: 10px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    background: var(--color-surface-pure);
    padding: 14px;
  }
  .onboarding-step-btn {
    width: 100%;
    text-align: left;
    cursor: pointer;
    font-family: inherit;
  }
  .onboarding-step-btn:hover {
    border-color: color-mix(in srgb, var(--color-brand-persimmon) 40%, var(--color-stroke-sand));
    transform: translateY(-1px);
    box-shadow: 0 8px 16px rgba(15, 23, 42, 0.06);
  }
  .onboarding-step-btn:focus-visible {
    outline: 2px solid var(--color-brand-persimmon);
    outline-offset: 2px;
  }
  .onboarding-check {
    width: 24px;
    height: 24px;
    flex-shrink: 0;
    border-radius: 999px;
    border: 1.5px solid var(--color-stroke-sand);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 900;
    color: var(--color-text-pebble);
    background: var(--color-field-mist);
  }
  .onboarding-copy h3 {
    margin: 0;
    font-size: 14px;
    line-height: 1.3;
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .onboarding-copy p {
    margin: 6px 0 0;
    font-size: 12px;
    line-height: 1.5;
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .onboarding-arrow {
    margin-left: auto;
    align-self: center;
    font-size: 13px;
    font-weight: 900;
    color: var(--color-text-pebble);
    transform: translateX(0);
    transition: transform 0.16s ease, color 0.16s ease;
  }
  .onboarding-step-btn:hover .onboarding-arrow {
    transform: translateX(2px);
    color: var(--color-brand-persimmon);
  }
  .onboarding-step.is-done {
    border-color: color-mix(in srgb, var(--color-status-jade) 35%, var(--color-stroke-sand));
    background: color-mix(in srgb, var(--color-status-jade) 8%, var(--color-surface-pure));
  }
  .onboarding-step.is-done .onboarding-check {
    border-color: var(--color-status-jade);
    color: var(--color-status-jade);
    background: color-mix(in srgb, var(--color-status-jade) 16%, var(--color-surface-pure));
  }

  .card-title--hint {
    flex-wrap: wrap;
    align-items: center;
    row-gap: 4px;
  }

  .label-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 6px;
  }
  .label-row label {
    margin: 0;
  }
  .field-badge {
    display: inline-block;
    font-size: 10px;
    font-weight: 800;
    padding: 2px 7px;
    border-radius: 20px;
    margin-left: 6px;
    background: rgba(227, 66, 52, 0.1);
    color: var(--color-brand-persimmon);
    text-transform: uppercase;
    letter-spacing: 0.3px;
    vertical-align: middle;
  }
  .field-badge--dim {
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .field-muted select {
    opacity: 0.45;
  }
  .field .field-label {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  .t-label-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 4px;
  }
  .t-label-row > span:first-child {
    font-weight: 800;
    font-size: var(--text-base);
  }

  .form-layout {
    display: grid;
    grid-template-columns: 1fr min(360px, 100%);
    gap: var(--space-lg);
    align-items: start;
  }

  .col-main,
  .col-side {
    display: flex;
    flex-direction: column;
    gap: 16px;
  }

  .form-card { display: flex; flex-direction: column; gap: 16px; padding: 30px; }
  .form-card :global(.page-form) { gap: 16px; }

  .card-title-row { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
  .bom-link { font-size: var(--text-xs); font-weight: 800; color: var(--color-brand-persimmon); text-decoration: none; }
  .bom-link:hover { text-decoration: underline; }

  .section-hint { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }

  textarea { background: var(--color-field-mist); border: 2px solid transparent; padding: 14px 18px; border-radius: 16px; font-family: inherit; font-size: var(--text-sm); font-weight: 600; resize: vertical; outline: none; width: 100%; box-sizing: border-box; transition: 0.2s; }
  textarea:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }

  .price-input { position: relative; }
  .currency-prefix {
    position: absolute;
    left: var(--space-md);
    top: 50%;
    transform: translateY(-50%);
    font-weight: 900;
    color: var(--color-text-pebble);
    font-size: var(--text-base);
    line-height: 1;
    pointer-events: none;
  }
  .price-input input { padding-left: calc(var(--space-xl) + 18px); }

  .req { color: var(--color-brand-persimmon); }
  .opt-label { font-weight: 500; font-size: var(--text-xs); color: var(--color-text-pebble); text-transform: none; letter-spacing: 0; }
  .err-msg { font-size: var(--text-xs); color: var(--color-brand-persimmon); font-weight: 700; }
  .warn-hint { font-size: var(--text-xs); color: var(--color-status-terracotta); font-weight: 700; }
  .warn-hint a { color: var(--color-brand-persimmon); }

  input.error, select.error { border-color: var(--color-brand-persimmon) !important; }
  #item-name,
  #item-cat,
  #item-price {
    scroll-margin-top: 96px;
  }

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

  /* ── Variants ── */
  .empty-variants { background: var(--color-field-mist); border-radius: 14px; padding: 20px; text-align: center; display: flex; flex-direction: column; align-items: center; gap: var(--space-sm); font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; }
  .variant-list { gap: 14px; display: flex; flex-direction: column; }
  .variant-block { display: flex; flex-direction: column; gap: 10px; padding-bottom: 14px; border-bottom: 1px solid var(--color-stroke-sand); }
  .variant-block:last-child { border-bottom: none; }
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
  .custom-bom-toggle { display: flex; align-items: center; gap: 10px; font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); cursor: pointer; }
  .custom-bom-toggle input { width: 16px; height: 16px; }
  .variant-bom { padding-left: 8px; border-left: 3px solid var(--color-stroke-sand); margin-left: 4px; }

  /* ── Status Toggles ── */
  .status-toggles { display: flex; flex-direction: column; gap: 0; }
  .toggle-item { display: flex; align-items: center; justify-content: space-between; padding: 14px 0; gap: var(--space-md); }
  .t-info small { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; display: block; margin-top: 4px; }
  .warn-slider.slider { background-color: var(--color-status-terracotta) !important; }

  /* ── Day chips ── */
  .day-chips { display: flex; gap: 6px; flex-wrap: wrap; }
  .day-chip { padding: 6px 12px; border-radius: 10px; border: 2px solid var(--color-stroke-sand); background: transparent; font-family: inherit; font-size: var(--text-xs); font-weight: 800; cursor: pointer; color: var(--color-text-pebble); transition: 0.15s; min-height: 44px; }
  .day-chip.active { background: var(--color-nav-slate); color: var(--color-text-inverse); border-color: var(--color-nav-slate); }

  .mini-active-toggle { cursor: pointer; }
  .mini-active-toggle input { display: none; }
  .mini-active-toggle .mini-slider { display: block; width: 32px; height: 18px; background: var(--color-stroke-sand); border-radius: 20px; position: relative; transition: 0.3s; }
  .mini-active-toggle .mini-slider::before { content: ''; position: absolute; width: 12px; height: 12px; background: var(--color-surface-pure); border-radius: 50%; top: 3px; left: 3px; transition: 0.3s; }
  .mini-active-toggle input:checked + .mini-slider { background: var(--color-status-jade); }
  .mini-active-toggle input:checked + .mini-slider::before { transform: translateX(14px); }

  /* ── Bottom ── */
  .bottom-actions {
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: var(--space-sm);
    padding-top: var(--space-lg);
    margin-top: var(--space-xs);
  }
  .bottom-actions .btn-primary,
  .bottom-actions .btn-soft { min-height: 44px; padding-left: 20px; padding-right: 20px; }

  /* ── Toast ── */
  .dd-toast { position: fixed; bottom: 30px; right: 30px; z-index: 2000; background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 14px 20px; border-radius: 14px; font-size: var(--text-sm); font-weight: 700; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
  .dd-toast.error { background: var(--color-brand-persimmon); }

  @media (max-width: 900px) {
    .form-layout { grid-template-columns: 1fr; }
    .create-canvas { gap: 16px; }
    .create-hero {
      flex-direction: column;
      align-items: flex-start;
      padding: 24px;
    }
    .hero-title { font-size: 30px; }
    .hero-actions { width: 100%; }
    .hero-actions .btn-primary,
    .hero-actions .btn-soft {
      flex: 1 1 0;
      min-width: 150px;
    }
    .form-layout { gap: 16px; }
    .col-main,
    .col-side { gap: 16px; }
    .create-onboarding { padding: 24px; }
    .onboarding-list { grid-template-columns: 1fr; }
    .form-card { padding: 24px; }
    .input-group { grid-template-columns: 1fr; gap: 12px; }
    .finance-bar { grid-template-columns: 1fr 1fr; }
    .variant-fields { grid-template-columns: 1fr; }
    .variant-row {
      align-items: flex-start;
      flex-wrap: wrap;
    }
    .variant-row .remove-btn {
      margin-left: auto;
    }
    .lines-header,
    .lines-header.mini {
      display: none;
    }
    .line-row {
      grid-template-columns: 1fr 1fr;
      gap: 10px 8px;
      padding: 10px;
    }
    .lr-name {
      grid-column: 1 / -1;
    }
    .lr-cost {
      text-align: left;
    }
    .lr-remove {
      justify-self: end;
      align-self: center;
    }
    .bottom-actions {
      padding-top: 12px;
    }
  }

  @media (max-width: 640px) {
    .page-viewport.app-page-shell {
      padding-left: 10px;
      padding-right: 10px;
    }
    .create-canvas { gap: 12px; }
    .create-hero {
      padding: 16px;
      gap: 12px;
      border-radius: 14px;
    }
    .create-onboarding {
      padding: 16px;
      gap: 12px;
      border-radius: 14px;
    }
    .onboarding-head {
      gap: 10px;
    }
    .onboarding-head h2 {
      font-size: 18px;
    }
    .onboarding-complete-btn {
      width: 100%;
      min-height: 42px;
    }
    .onboarding-step {
      grid-template-columns: 22px minmax(0, 1fr) 14px;
      column-gap: 8px;
      padding: 10px;
      border-radius: 12px;
    }
    .onboarding-copy h3 {
      font-size: 13px;
    }
    .onboarding-copy p {
      margin-top: 4px;
      font-size: 11px;
      line-height: 1.45;
    }
    .hero-title {
      font-size: 24px;
      letter-spacing: -0.02em;
    }
    .hero-sub {
      font-size: 13px;
      margin-top: 8px;
    }
    .create-steps-line {
      margin-top: 8px;
    }
    .hero-actions {
      display: grid;
      grid-template-columns: 1fr;
      gap: 10px;
    }
    .hero-actions .btn-primary,
    .hero-actions .btn-soft {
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
    .form-card :global(.page-form) {
      gap: 12px;
    }
    .card-title-row {
      gap: 8px;
    }
    .card-title h3 {
      font-size: 18px;
    }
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
    .status-toggles {
      gap: 8px;
    }
    .toggle-item {
      padding: 10px 0;
      align-items: flex-start;
    }
    .day-chips {
      gap: 8px;
    }
    .day-chip {
      flex: 1 1 calc(25% - 8px);
      justify-content: center;
      min-width: 62px;
    }
    .bottom-actions {
      display: grid;
      grid-template-columns: 1fr;
      gap: 10px;
      margin-top: 0;
      padding-top: 8px;
    }
    .bottom-actions .btn-primary,
    .bottom-actions .btn-soft {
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
