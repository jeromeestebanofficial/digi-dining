<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { recipeService } from '$lib/services/recipe.service';
  import { catalogService } from '$lib/services/catalog.service';
  import { menuService } from '$lib/services/menu.service';
  import type { MenuItem } from '$lib/services/menu.service';
  import type { Recipe, RecipeCost, CatalogItem, IngredientCostInfo } from '$lib/types';
  import { activeBranch } from '$lib/stores/branch.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';

  let recipes: Recipe[] = [];
  let isLoading = true;
  let search = '';

  let showModal = false;
  let editing: Recipe | null = null;
  let saving = false;
  let formError = '';

  let catalogItems: CatalogItem[] = [];
  let catalogLoaded = false;
  let menuItems: MenuItem[] = [];
  let menuLoaded = false;

  type TargetType = 'menu_item' | 'catalog_item';
  let targetType: TargetType = 'menu_item';

  let form = resetForm();
  let lines: { catalog_item_id: string; quantity: number; unit: string; wastage_pct: number; name?: string }[] = [];
  let lineSearch = '';
  let lineResults: CatalogItem[] = [];

  let costData: Record<string, RecipeCost> = {};
  let loadingCost: Record<string, boolean> = {};

  let costMap: Record<string, IngredientCostInfo> = {};
  let showMarginInfo = false;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  function resetForm() {
    return { catalog_item_id: '', menu_item_id: '', yield_qty: 1, yield_unit: '', instructions: '' };
  }

  onMount(() => { loadAll(); });

  async function loadAll() {
    isLoading = true;
    try {
      const res = await recipeService.getAll(search || undefined);
      recipes = res.data ?? [];
      recipes.forEach((r) => loadCost(r.id));
    } catch (e: any) {
      console.error('Recipes load error:', e);
    } finally {
      isLoading = false;
    }
  }

  async function loadCost(id: string) {
    if (costData[id] || loadingCost[id]) return;
    loadingCost[id] = true;
    try {
      const res = await recipeService.getCost(id);
      costData[id] = res.data;
      costData = costData;
    } catch { /* ignore */ }
    loadingCost[id] = false;
  }

  async function loadCatalogItems() {
    if (catalogLoaded) return;
    try {
      const res = await catalogService.getAll(undefined, undefined, 1, 500);
      catalogItems = res.data ?? [];
      catalogLoaded = true;
    } catch { /* ignore */ }
  }

  async function loadMenuItems() {
    if (menuLoaded) return;
    try {
      const branchId = $activeBranch?.id;
      const res = await menuService.getItems({ branchId: branchId || undefined });
      menuItems = res.data ?? [];
      menuLoaded = true;
    } catch { /* ignore */ }
  }

  async function fetchIngredientCosts(ids: string[]) {
    if (ids.length === 0) return;
    try {
      const res = await recipeService.getIngredientCosts(ids);
      costMap = { ...costMap, ...res.data };
    } catch { /* ignore */ }
  }

  function doSearch() { loadAll(); }

  function openCreate() {
    editing = null;
    form = resetForm();
    targetType = 'menu_item';
    form.yield_qty = 1;
    form.yield_unit = 'portion';
    lines = [];
    costMap = {};
    formError = '';
    showModal = true;
    loadCatalogItems();
    loadMenuItems();
  }

  function openEdit(recipe: Recipe) {
    editing = recipe;
    targetType = recipe.menu_item_id ? 'menu_item' : 'catalog_item';
    form = {
      catalog_item_id: recipe.catalog_item_id ?? '',
      menu_item_id: recipe.menu_item_id ?? '',
      yield_qty: recipe.yield_qty,
      yield_unit: recipe.yield_unit ?? '',
      instructions: recipe.instructions ?? '',
    };
    lines = (recipe.lines ?? []).map((l) => ({
      catalog_item_id: l.catalog_item_id,
      quantity: l.quantity,
      unit: l.unit,
      wastage_pct: l.wastage_pct ?? 0,
      name: l.catalog_item?.name ?? '',
    }));
    costMap = {};
    formError = '';
    showModal = true;
    loadCatalogItems();
    loadMenuItems();
    const ids = lines.map(l => l.catalog_item_id);
    if (ids.length > 0) fetchIngredientCosts(ids);
  }

  function searchLineItems() {
    if (lineSearch.length === 0) { lineResults = []; return; }
    lineResults = catalogItems.filter((ci) =>
      ci.name.toLowerCase().includes(lineSearch.toLowerCase()) ||
      (ci.sku?.toLowerCase().includes(lineSearch.toLowerCase()) ?? false)
    ).slice(0, 8);
  }

  async function addLine(ci: CatalogItem) {
    if (lines.find((l) => l.catalog_item_id === ci.id)) return;
    const lockedUnit = ci.usage_unit ?? 'pcs';
    lines = [...lines, { catalog_item_id: ci.id, quantity: 1, unit: lockedUnit, wastage_pct: 0, name: ci.name }];
    lineSearch = '';
    lineResults = [];
    if (!costMap[ci.id]) {
      fetchIngredientCosts([ci.id]);
    }
  }

  function removeLine(idx: number) {
    lines = lines.filter((_, i) => i !== idx);
  }

  function applySmartYield(type: TargetType) {
    if (type === 'menu_item') {
      form.yield_qty = 1;
      form.yield_unit = 'portion';
    } else {
      form.yield_qty = 1;
      form.yield_unit = '';
    }
  }

  $: {
    if (!editing) applySmartYield(targetType);
  }

  $: totalCost = lines.reduce((sum, line) => {
    const info = costMap[line.catalog_item_id];
    const effectiveCost = info?.has_recipe && info?.recipe_cost_per_yield != null
      ? info.recipe_cost_per_yield
      : (info?.cost_per_usage_unit ?? 0);
    const wastageMultiplier = 1 + (line.wastage_pct / 100);
    return sum + effectiveCost * line.quantity * wastageMultiplier;
  }, 0);

  $: costPerYield = form.yield_qty > 0 ? totalCost / form.yield_qty : totalCost;

  $: selectedMenuItem = form.menu_item_id ? menuItems.find(mi => mi.id === form.menu_item_id) : null;
  $: sellingPrice = Number(selectedMenuItem?.base_price ?? editing?.menu_item?.base_price ?? 0);
  $: marginPct = sellingPrice > 0 ? ((sellingPrice - costPerYield) / sellingPrice) * 100 : 0;

  function getLineCost(line: typeof lines[0]): number {
    const info = costMap[line.catalog_item_id];
    const effectiveCost = info?.has_recipe && info?.recipe_cost_per_yield != null
      ? info.recipe_cost_per_yield
      : (info?.cost_per_usage_unit ?? 0);
    const wastageMultiplier = 1 + (line.wastage_pct / 100);
    return effectiveCost * line.quantity * wastageMultiplier;
  }

  function marginClass(pct: number): string {
    if (pct >= 65) return 'margin--green';
    if (pct >= 40) return 'margin--amber';
    return 'margin--red';
  }

  $: costExceedsPrice = targetType === 'menu_item' && sellingPrice > 0 && costPerYield > sellingPrice;

  async function handleSave() {
    if (targetType === 'menu_item' && !form.menu_item_id) {
      formError = 'Select a menu item for this recipe.';
      return;
    }
    if (targetType === 'catalog_item' && !form.catalog_item_id) {
      formError = 'Select a catalog item for this recipe.';
      return;
    }
    if (lines.length === 0) {
      formError = 'Add at least one ingredient to the recipe.';
      return;
    }

    saving = true;
    formError = '';
    try {
      const linePayload = lines.map((l, i) => ({
        catalog_item_id: l.catalog_item_id,
        quantity: l.quantity,
        unit: l.unit,
        wastage_pct: l.wastage_pct,
        sort_order: i,
      }));

      if (editing) {
        await recipeService.update(editing.id, {
          yield_qty: form.yield_qty,
          yield_unit: form.yield_unit || undefined,
          instructions: form.instructions || undefined,
          lines: linePayload,
        });
      } else {
        const createPayload: Parameters<typeof recipeService.create>[0] = {
          yield_qty: form.yield_qty,
          yield_unit: form.yield_unit || undefined,
          instructions: form.instructions || undefined,
          lines: linePayload,
        };

        if (targetType === 'menu_item') {
          createPayload.menu_item_id = form.menu_item_id;
        } else {
          createPayload.catalog_item_id = form.catalog_item_id;
        }

        await recipeService.create(createPayload);
      }
      showModal = false;
      await loadAll();
    } catch (e: any) {
      formError = e?.body?.message ?? e.message ?? 'Failed to save.';
    } finally {
      saving = false;
    }
  }

  async function handleDelete(recipe: Recipe) {
    if (!confirm(`Delete recipe for "${recipe.menu_item?.name ?? recipe.catalog_item?.name ?? 'item'}"?`)) return;
    try {
      await recipeService.delete(recipe.id);
      await loadAll();
    } catch (e: any) {
      alert(e?.body?.message ?? e.message ?? 'Delete failed.');
    }
  }

  $: menuItemsByCategory = menuItems.reduce((acc, mi) => {
    const cat = mi.category?.name ?? 'Uncategorized';
    if (!acc[cat]) acc[cat] = [];
    acc[cat].push(mi);
    return acc;
  }, {} as Record<string, MenuItem[]>);

  function recipeTitle(recipe: Recipe): string {
    return recipe.menu_item?.name ?? recipe.catalog_item?.name ?? 'Untitled recipe';
  }

  function isMenuRecipe(recipe: Recipe): boolean {
    return !!recipe.menu_item_id;
  }

  function ingredientCount(recipe: Recipe): number {
    return recipe.lines?.length ?? 0;
  }

  /** Short one-line preview for the table (full text in title). */
  function ingredientPreview(recipe: Recipe): string {
    const lines = recipe.lines ?? [];
    if (lines.length === 0) return '';
    return lines
      .slice(0, 6)
      .map((l) => `${l.catalog_item?.name ?? '?'} · ${l.quantity} ${l.unit}`)
      .join('  ·  ');
  }
</script>

<svelte:head>
  <title>Recipes & BOM | DigiDining</title>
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
        <h1 class="hero-title">Recipes & BOM</h1>
        <p class="hero-sub">Define ingredient lists (Bill of Materials) for your products. When items are sold, ingredients are automatically deducted from stock.</p>
      </div>
      <div class="hero-icon">
        <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1.5"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
      </div>
    </section>

    <section class="toolbar-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
      <div class="search-box bento-item">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
        <input type="text" placeholder="Search recipes..." bind:value={search} on:input={doSearch} />
      </div>
      <div class="toolbar-actions">
        <button class="btn-primary" on:click={openCreate}>+ New Recipe</button>
      </div>
    </section>

    {#if isLoading}
      <div class="table-wrap sk-table-wrap" in:fade>
        <table class="table-recipes">
          <thead>
            <tr>
              <th>Recipe</th>
              <th>For</th>
              <th>Yield</th>
              <th>Ingredients</th>
              <th class="th-num">Est. cost</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            {#each Array(6) as _}
              <tr>
                <td colspan="6"><div class="sk sk-row"></div></td>
              </tr>
            {/each}
          </tbody>
        </table>
      </div>
    {:else if recipes.length === 0}
      <div class="items-empty bento-item" in:fly={{ y: 15, duration: 400 }}>
        <span class="recipes-empty-ico" aria-hidden="true"><AppStrokeIcon name="clipboard-list" size={48} strokeWidth={1.5} /></span>
        <h3>No recipes yet</h3>
        <p>Create a recipe to define ingredient requirements for your products.</p>
      </div>
    {:else}
      <div class="table-wrap recipe-table-wrap bento-item" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        <table class="table-recipes">
          <thead>
            <tr>
              <th>Recipe</th>
              <th>For</th>
              <th>Yield</th>
              <th>What goes in</th>
              <th class="th-num">Est. cost</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            {#each recipes as recipe (recipe.id)}
              <tr class="recipe-row" in:fade={{ duration: 150 }}>
                <td class="td-recipe">
                  <div class="recipe-cell">
                    <span class="recipe-emoji" aria-hidden="true">
                      {#if isMenuRecipe(recipe)}
                        <AppStrokeIcon name="shopping-bag" size={20} strokeWidth={2} />
                      {:else}
                        <AppStrokeIcon name="cube" size={20} strokeWidth={2} />
                      {/if}
                    </span>
                    <div class="recipe-cell-text">
                      <span class="recipe-name">{recipeTitle(recipe)}</span>
                      <span class="recipe-kicker">
                        {ingredientCount(recipe)} line{ingredientCount(recipe) === 1 ? '' : 's'} in this BOM
                      </span>
                    </div>
                  </div>
                </td>
                <td>
                  {#if isMenuRecipe(recipe)}
                    <span class="rt-badge rt-badge--menu" title="Sold on your menu">Menu</span>
                  {:else}
                    <span class="rt-badge rt-badge--prep" title="Internal prep / catalog output">Prep</span>
                  {/if}
                </td>
                <td class="td-yield">
                  <span class="yield-line">
                    <span class="yield-num">{recipe.yield_qty}</span>
                    {#if recipe.yield_unit?.trim()}
                      <span class="yield-unit-inline">{recipe.yield_unit.trim()}</span>
                    {:else}
                      <span class="yield-unit-inline yield-unit-inline--muted">—</span>
                    {/if}
                  </span>
                </td>
                <td class="td-what">
                  {#if ingredientCount(recipe) === 0}
                    <span class="what-empty">No lines yet</span>
                  {:else}
                    <span
                      class="what-preview"
                      title={ingredientPreview(recipe)}
                    >{ingredientPreview(recipe)}</span>
                  {/if}
                </td>
                <td class="td-cost-num">
                  {#if costData[recipe.id]}
                    <span class="cost-pill">{$moneyDisplay.format(costData[recipe.id].total_cost)}</span>
                  {:else}
                    <span class="cost-pending">…</span>
                  {/if}
                </td>
                <td class="td-actions" on:click|stopPropagation>
                  <button type="button" class="action-btn" on:click={() => openEdit(recipe)} title="Edit recipe" aria-label="Edit recipe"><AppStrokeIcon name="pencil" size={16} strokeWidth={2.25} /></button>
                  <button type="button" class="action-btn action-btn--danger" on:click={() => handleDelete(recipe)} title="Delete recipe" aria-label="Delete recipe"><AppStrokeIcon name="trash" size={16} strokeWidth={2.25} /></button>
                </td>
              </tr>
            {/each}
          </tbody>
        </table>
      </div>
    {/if}
  </div>
</div>

{#if showModal}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" transition:fade={{ duration: 200 }}>
    <div class="modal-card bento-item" in:fly={{ y: 30, duration: 350 }}>
      <div class="modal-header">
        <h2>{editing ? 'Edit Recipe' : 'New Recipe'}</h2>
        <button class="modal-close" on:click={() => (showModal = false)}>&times;</button>
      </div>
      <form on:submit|preventDefault={handleSave} class="page-form modal-form">
        {#if formError}
          <div class="alert-error">{formError}</div>
        {/if}

        <!-- Target Type Picker -->
        {#if !editing}
          <div class="target-section">
            <span class="section-label">What are you making a recipe for?</span>
            <div class="target-picker">
              <button
                type="button"
                class="target-card"
                class:target-card--active={targetType === 'menu_item'}
                on:click={() => { targetType = 'menu_item'; form.catalog_item_id = ''; }}
              >
                <span class="target-card-icon" aria-hidden="true"><AppStrokeIcon name="shopping-bag" size={22} strokeWidth={2} /></span>
                <span class="target-card-label">Menu Item</span>
                <span class="target-card-hint">A dish or product you sell to customers</span>
              </button>
              <button
                type="button"
                class="target-card"
                class:target-card--active={targetType === 'catalog_item'}
                on:click={() => { targetType = 'catalog_item'; form.menu_item_id = ''; }}
              >
                <span class="target-card-icon" aria-hidden="true"><AppStrokeIcon name="cube" size={22} strokeWidth={2} /></span>
                <span class="target-card-label">Catalog Item</span>
                <span class="target-card-hint">Internal prep like dough, sauce, or marinade</span>
              </button>
            </div>
          </div>
        {/if}

        <!-- Target Selector -->
        {#if targetType === 'menu_item'}
          <div class="field" in:fly={{ x: 15, duration: 200 }}>
            <label for="rf-menu-item">Menu Item {#if !editing}<span class="required">*</span>{/if}</label>
            {#if editing}
              <input type="text" value={editing.menu_item?.name ?? ''} disabled />
            {:else}
              <select id="rf-menu-item" bind:value={form.menu_item_id}>
                <option value="">-- Select a menu item --</option>
                {#each Object.entries(menuItemsByCategory) as [category, items]}
                  <optgroup label={category}>
                    {#each items as mi}
                      <option value={mi.id}>{mi.name} — {$moneyDisplay.format(mi.base_price)}</option>
                    {/each}
                  </optgroup>
                {/each}
              </select>
              {#if menuItems.length === 0 && menuLoaded}
                <span class="field-hint field-hint--warn">No menu items found. <a href="/menus/create" class="link-text">Create one first</a></span>
              {:else}
                <span class="field-hint">The dish customers order. Ingredients will be deducted from stock when sold.</span>
              {/if}
            {/if}
          </div>
        {:else}
          <div class="field" in:fly={{ x: 15, duration: 200 }}>
            <label for="rf-item">Catalog Item {#if !editing}<span class="required">*</span>{/if}</label>
            <select id="rf-item" bind:value={form.catalog_item_id} disabled={!!editing}>
              <option value="">-- Select a catalog item --</option>
              {#each catalogItems as ci}
                <option value={ci.id}>{ci.name} ({ci.item_type})</option>
              {/each}
            </select>
            {#if catalogItems.length === 0 && catalogLoaded}
              <span class="field-hint field-hint--warn">No catalog items found. <a href="/inventory/catalog" class="link-text">Add one first</a></span>
            {:else}
              <span class="field-hint">The item this recipe produces (e.g. Pizza Dough, Marinara Sauce).</span>
            {/if}
          </div>
        {/if}

        <div class="input-group">
          <div class="field">
            <label for="rf-yield">Yield Qty</label>
            <input id="rf-yield" type="number" step="0.01" min="0.01" bind:value={form.yield_qty} />
            <span class="field-hint">
              {#if targetType === 'menu_item' && !editing}
                Defaults to 1 portion per recipe.
              {:else}
                How many units does this batch produce?
              {/if}
            </span>
          </div>
          <div class="field">
            <label for="rf-yunit">Yield Unit</label>
            <input id="rf-yunit" type="text" bind:value={form.yield_unit} placeholder={targetType === 'menu_item' ? 'portion' : 'e.g. litres, kg, pcs'} />
          </div>
        </div>

        <div class="field">
          <label for="rf-inst">Instructions</label>
          <textarea id="rf-inst" bind:value={form.instructions} placeholder="Optional prep notes, cooking steps, etc." rows="3"></textarea>
        </div>

        <div class="lines-section">
          <span class="section-label">Ingredients (Bill of Materials)</span>
          <span class="field-hint" style="margin-top: -4px;">Search your catalog items below to add ingredients and their quantities.</span>
          <div class="line-search-wrap">
            <input type="text" placeholder="Search catalog items to add..." bind:value={lineSearch} on:input={searchLineItems} />
            {#if lineResults.length > 0}
              <ul class="line-dropdown">
                {#each lineResults as ci (ci.id)}
                  <li>
                    <button type="button" on:click={() => addLine(ci)}>
                      <span class="ld-name">
                        {ci.name}
                        {#if ci.item_type === 'wip'}
                          <span class="badge badge--sub">Sub-recipe</span>
                        {/if}
                      </span>
                      <span class="ld-meta">{ci.usage_unit ?? ''}</span>
                    </button>
                  </li>
                {/each}
              </ul>
            {/if}
          </div>

          {#if lines.length > 0}
            <div class="lines-header">
              <span class="lh-name">Ingredient</span>
              <span class="lh-qty">Qty</span>
              <span class="lh-unit">Unit</span>
              <span class="lh-wastage">Waste%</span>
              <span class="lh-cost">Cost</span>
              <span class="lh-actions"></span>
            </div>
            <div class="lines-list">
              {#each lines as line, i}
                {@const info = costMap[line.catalog_item_id]}
                {@const lineCost = getLineCost(line)}
                {@const hasVolatility = info?.cost_change_pct != null && info.cost_change_pct > 10}
                <div class="line-row">
                  <span class="lr-name">
                    {line.name}
                    {#if info?.has_recipe}
                      <span class="badge badge--sub" title="This ingredient has its own recipe">Sub-recipe</span>
                    {/if}
                    {#if hasVolatility}
                      <span class="badge badge--volatile" title="Price spiked {info?.cost_change_pct?.toFixed(0)}% vs catalog cost">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        +{info?.cost_change_pct?.toFixed(0)}%
                      </span>
                    {/if}
                  </span>
                  <input type="number" step="0.001" min="0.001" class="lr-qty" bind:value={line.quantity} />
                  <span class="lr-unit-badge" title="Locked from catalog">{line.unit}</span>
                  <input type="number" step="1" min="0" max="99" class="lr-wastage" bind:value={line.wastage_pct} placeholder="0" />
                  <span class="lr-cost" class:lr-cost--sub={info?.has_recipe}>
                    {#if info}
                      {$moneyDisplay.format(lineCost)}
                    {:else}
                      <span class="lr-cost-loading">···</span>
                    {/if}
                  </span>
                  <button type="button" class="lr-remove" on:click={() => removeLine(i)} title="Remove">&times;</button>
                </div>
              {/each}
            </div>

            <!-- Financial Summary Bar -->
            <div class="finance-bar">
              <div class="finance-cell">
                <span class="finance-label">Total Cost</span>
                <span class="finance-value">{$moneyDisplay.format(totalCost)}</span>
              </div>
              <div class="finance-cell">
                <span class="finance-label">Cost / {form.yield_unit || 'yield'}</span>
                <span class="finance-value">{$moneyDisplay.format(costPerYield)}</span>
              </div>
              {#if targetType === 'menu_item' && selectedMenuItem}
                <div class="finance-cell">
                  <span class="finance-label">Selling Price</span>
                  <span class="finance-value">{$moneyDisplay.format(sellingPrice)}</span>
                </div>
                <div class="finance-cell finance-cell--margin">
                  <span class="finance-label">
                    Margin
                    <button type="button" class="margin-info-btn" on:click|stopPropagation={() => (showMarginInfo = !showMarginInfo)} aria-label="Margin color guide">
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    </button>
                  </span>
                  <span class="finance-value {marginClass(marginPct)}">
                    {marginPct.toFixed(1)}%
                    {#if marginPct >= 65}
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 6L9 17l-5-5"/></svg>
                    {:else if marginPct < 40}
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    {/if}
                  </span>
                  {#if showMarginInfo}
                    <div class="margin-info-popup" transition:fly={{ y: 6, duration: 180 }}>
                      <div class="mip-row"><span class="mip-dot mip-dot--green"></span><strong>65%+</strong> — Excellent margin</div>
                      <div class="mip-row"><span class="mip-dot mip-dot--amber"></span><strong>40–65%</strong> — Acceptable margin</div>
                      <div class="mip-row"><span class="mip-dot mip-dot--red"></span><strong>Below 40%</strong> — Low margin, review pricing</div>
                    </div>
                  {/if}
                </div>
              {/if}
            </div>

            {#if costExceedsPrice}
              <div class="alert-loss" transition:fly={{ y: 8, duration: 200 }}>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>Recipe cost <strong>{$moneyDisplay.format(costPerYield)}</strong> exceeds the selling price <strong>{$moneyDisplay.format(sellingPrice)}</strong> — you will lose money on every sale.</span>
              </div>
            {/if}
          {:else}
            <p class="lines-empty">No ingredients added yet. Search above to add.</p>
          {/if}
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-soft" on:click={() => (showModal = false)}>Cancel</button>
          <button type="submit" class="btn-primary" disabled={saving}>
            {saving ? 'Saving...' : editing ? 'Update Recipe' : 'Create Recipe'}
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
  .hero-icon { flex-shrink: 0; }

  .toolbar-row { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-bottom: var(--space-lg); }
  .toolbar-actions { display: flex; align-items: center; gap: 10px; margin-left: auto; }
  .search-box { flex: 0 1 auto; display: flex; align-items: center; gap: 10px; padding: 10px var(--space-md); min-width: 200px; }
  .search-box svg { color: var(--color-text-pebble); flex-shrink: 0; }
  .search-box input { border: none; background: transparent; font-family: inherit; font-size: var(--text-sm); font-weight: 600; color: var(--color-text-ink); outline: none; flex: 1; min-height: 28px; }
  .search-box input::placeholder { color: var(--color-text-pebble); font-weight: 500; }

  .table-wrap {
    overflow-x: auto;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
  }
  .recipe-table-wrap { padding: 0; }
  table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  th {
    text-align: left;
    padding: 12px var(--space-md);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.4);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  th.th-num { text-align: right; }
  td {
    padding: 12px var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.04);
    vertical-align: middle;
  }
  tbody tr { transition: background 0.12s; }
  tbody tr:hover { background: var(--color-field-mist); }
  tbody tr:last-child td { border-bottom: none; }

  .recipe-cell {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    min-width: 0;
    max-width: 280px;
  }
  .recipe-emoji {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    margin-top: 2px;
    color: var(--color-text-pebble);
  }
  .recipe-cell-text { min-width: 0; display: flex; flex-direction: column; gap: 2px; }
  .recipe-name {
    font-weight: 800;
    font-size: var(--text-sm);
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
    line-height: 1.25;
  }
  .recipe-kicker {
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .rt-badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 10px;
    border-radius: 8px;
    font-weight: 800;
    font-size: var(--text-xs);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .rt-badge--menu {
    background: rgba(227, 66, 52, 0.1);
    color: var(--color-brand-persimmon);
  }
  .rt-badge--prep {
    background: #ede9fe;
    color: #6d28d9;
  }

  .td-yield { white-space: nowrap; }
  .yield-line {
    display: inline-flex;
    align-items: baseline;
    gap: 6px;
    flex-wrap: wrap;
  }
  .yield-num {
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    color: var(--color-text-ink);
    font-size: var(--text-base);
  }
  .yield-unit-inline {
    font-size: 12px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-transform: lowercase;
  }
  .yield-unit-inline--muted {
    color: rgba(26, 26, 26, 0.2);
    font-weight: 600;
  }

  .td-what {
    max-width: 360px;
    min-width: 140px;
  }
  .what-preview {
    display: -webkit-box;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.45;
  }
  .what-empty { font-size: 12px; font-weight: 600; color: rgba(26, 26, 26, 0.25); font-style: italic; }

  .td-cost-num { text-align: right; }
  .cost-pill {
    display: inline-flex;
    align-items: center;
    padding: 6px 12px;
    border-radius: 999px;
    background: rgba(16, 185, 129, 0.12);
    color: #047857;
    font-weight: 900;
    font-size: var(--text-sm);
    font-variant-numeric: tabular-nums;
  }
  .cost-pending {
    color: var(--color-text-pebble);
    font-weight: 800;
    letter-spacing: 2px;
  }

  .td-actions { text-align: right; white-space: nowrap; }
  .action-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 5px 10px;
    border: 1px solid rgba(26, 26, 26, 0.1);
    border-radius: 8px;
    background: var(--color-surface-pure);
    font-size: var(--text-xs);
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.15s;
    min-height: 32px;
    margin-left: 4px;
    color: var(--color-text-pebble);
  }
  .action-btn:hover {
    border-color: var(--color-brand-persimmon);
  }
  .action-btn--danger:hover {
    border-color: var(--color-error-fg);
    background: var(--color-error-bg);
  }

  .sk-table-wrap tbody td {
    padding: 8px var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.04);
  }
  .sk.sk-row {
    height: 44px;
    border-radius: 10px;
    animation: sk-shimmer 1.8s ease-in-out infinite;
  }
  .action-btn--danger-text { color: var(--color-error-fg); }
  .action-btn--danger-text:hover { border-color: var(--color-error-fg); background: var(--color-error-bg); }

  .recipes-empty-ico {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 4px;
    color: rgba(26, 26, 26, 0.28);
  }
  .items-empty { text-align: center; padding: 60px var(--space-2xl); }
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
  .btn-soft { background: var(--color-field-mist); color: var(--color-text-ink); border-color: transparent; }
  .btn-soft:hover { background: var(--color-stroke-sand); }
  .btn--sm { padding: 8px 16px; font-size: var(--text-xs); min-height: 36px; }

  .modal-overlay { position: fixed; inset: 0; background: rgba(15,23,42,0.6); backdrop-filter: blur(12px); display: flex; align-items: center; justify-content: center; z-index: 1000; padding: 20px; }
  .modal-card { width: 100%; max-width: 720px; box-shadow: 0 32px 80px rgba(0,0,0,0.18); padding: var(--space-xl); max-height: 90vh; overflow-y: auto; }
  .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-lg); }
  .modal-header h2 { margin: 0; font-size: var(--text-xl); font-weight: 900; letter-spacing: -0.5px; }
  .modal-close { background: var(--color-field-mist); border: none; width: 40px; height: 40px; border-radius: 12px; font-size: var(--text-lg); cursor: pointer; display: flex; align-items: center; justify-content: center; font-family: inherit; color: var(--color-text-ink); transition: all 0.15s; }
  .modal-close:hover { background: var(--color-error-bg); color: var(--color-error-fg); }
  .modal-form { margin-bottom: var(--space-lg); }
  .modal-footer { display: flex; justify-content: flex-end; gap: 10px; }
  .alert-error { background: var(--color-error-bg); border: 1px solid #fecaca; color: var(--color-error-fg); padding: 12px var(--space-md); border-radius: var(--radius-bento-sm); font-size: var(--text-sm); font-weight: 700; }
  .alert-loss {
    display: flex; align-items: flex-start; gap: 10px;
    background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c;
    padding: 12px var(--space-md); border-radius: 12px;
    font-size: var(--text-sm); font-weight: 600; line-height: 1.45;
    margin-top: var(--space-sm);
  }
  .alert-loss svg { flex-shrink: 0; margin-top: 1px; color: #dc2626; }
  .alert-loss strong { font-weight: 800; }
  .page-form { display: flex; flex-direction: column; gap: var(--space-lg); }
  .field { display: flex; flex-direction: column; gap: 6px; }
  .field label { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.06em; }
  .field label .required, :global(.required) { color: var(--color-brand-persimmon); }
  .field-hint { font-size: 11px; color: var(--color-text-pebble); font-weight: 500; line-height: 1.4; opacity: 0.8; }
  .field-hint--warn { color: var(--color-error-fg); opacity: 1; }
  .field input, .field select, .field textarea { background: var(--color-field-mist); border: 2px solid transparent; padding: 14px 18px; border-radius: 16px; font-family: inherit; font-size: var(--text-base); font-weight: 700; color: var(--color-text-ink); outline: none; transition: border-color 0.15s, background 0.15s; min-height: 48px; width: 100%; box-sizing: border-box; }
  .field textarea { resize: vertical; min-height: 80px; line-height: 1.5; }
  .field input:focus, .field select:focus, .field textarea:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .field select:disabled { opacity: 0.6; cursor: not-allowed; }
  .input-group { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-md); }

  /* Target type picker */
  .target-section { display: flex; flex-direction: column; gap: var(--space-sm); }
  .target-picker { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
  .target-card {
    display: flex; flex-direction: column; align-items: flex-start; gap: 4px;
    padding: 16px 18px; border-radius: 14px; border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure); cursor: pointer; text-align: left;
    font-family: inherit; transition: all 0.15s;
  }
  .target-card:hover { border-color: var(--color-brand-persimmon); background: rgba(227,66,52,0.02); }
  .target-card--active { border-color: var(--color-brand-persimmon); background: rgba(227,66,52,0.06); }
  .target-card-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 2px;
    color: var(--color-brand-persimmon);
    opacity: 0.9;
  }
  .target-card-label { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .target-card-hint { font-size: 11px; font-weight: 500; color: var(--color-text-pebble); line-height: 1.35; }
  .link-text { color: var(--color-brand-persimmon); text-decoration: none; font-weight: 700; }
  .link-text:hover { text-decoration: underline; }

  .lines-section { display: flex; flex-direction: column; gap: var(--space-sm); }
  .section-label { font-size: var(--text-xs); font-weight: 900; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.1em; }
  .line-search-wrap { position: relative; }
  .line-search-wrap input { width: 100%; background: var(--color-field-mist); border: 2px solid transparent; padding: 12px 18px; border-radius: 16px; font-family: inherit; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink); outline: none; transition: border-color 0.15s; box-sizing: border-box; }
  .line-search-wrap input:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .line-dropdown {
    position: absolute; top: 100%; left: 0; right: 0; z-index: 10;
    list-style: none; margin: 4px 0 0; padding: 0;
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm); max-height: 200px; overflow-y: auto;
    box-shadow: var(--shadow-organic);
  }
  .line-dropdown li button { width: 100%; text-align: left; display: flex; justify-content: space-between; align-items: center; padding: 10px var(--space-md); border: none; background: none; cursor: pointer; transition: background 0.12s; font-family: inherit; font-size: var(--text-sm); font-weight: 700; }
  .line-dropdown li button:hover { background: var(--color-field-mist); }
  .ld-name { display: flex; align-items: center; gap: 6px; }
  .ld-meta { font-size: var(--text-xs); color: var(--color-text-pebble); }

  /* Badges */
  .badge {
    display: inline-flex; align-items: center; gap: 3px;
    padding: 2px 8px; border-radius: 6px;
    font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em;
    line-height: 1.3; white-space: nowrap;
  }
  .badge--sub { background: #ede9fe; color: #7c3aed; }
  .badge--volatile { background: #fef3c7; color: #d97706; }

  /* Lines header */
  .lines-header {
    display: grid;
    grid-template-columns: 1fr 72px 60px 60px 72px 32px;
    gap: var(--space-sm);
    padding: 6px 14px;
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.08em;
  }
  .lh-qty, .lh-unit, .lh-wastage, .lh-cost { text-align: center; }

  .lines-list { display: flex; flex-direction: column; gap: 6px; }
  .line-row {
    display: grid;
    grid-template-columns: 1fr 72px 60px 60px 72px 32px;
    gap: var(--space-sm);
    align-items: center;
    padding: 10px 14px;
    background: var(--color-field-mist);
    border-radius: 12px;
  }
  .lr-name {
    font-weight: 700; font-size: var(--text-sm);
    min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    display: flex; align-items: center; gap: 6px; flex-wrap: wrap;
  }
  .lr-qty {
    width: 100%; text-align: center; padding: 8px 4px;
    border: 1px solid var(--color-stroke-sand); border-radius: 8px;
    font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    background: var(--color-surface-pure); box-sizing: border-box;
  }
  .lr-unit-badge {
    display: flex; align-items: center; justify-content: center;
    padding: 6px 4px; border-radius: 8px;
    background: #e0e7ff; color: #4338ca;
    font-size: 11px; font-weight: 800; text-transform: lowercase;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    cursor: default;
  }
  .lr-wastage {
    width: 100%; text-align: center; padding: 8px 4px;
    border: 1px solid var(--color-stroke-sand); border-radius: 8px;
    font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    background: var(--color-surface-pure); box-sizing: border-box;
  }
  .lr-cost {
    text-align: center; font-weight: 800; font-size: var(--text-sm);
    color: var(--color-text-ink);
  }
  .lr-cost--sub { color: #7c3aed; }
  .lr-cost-loading { color: var(--color-text-pebble); }
  .lr-remove { background: none; border: none; cursor: pointer; font-size: var(--text-lg); color: var(--color-text-pebble); transition: color 0.15s; padding: 4px; line-height: 1; text-align: center; }
  .lr-remove:hover { color: var(--color-error-fg); }
  .lines-empty { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; margin: 0; text-align: center; padding: var(--space-md); }

  /* Financial Summary Bar */
  .finance-bar {
    display: flex; align-items: stretch; gap: 0;
    background: var(--color-nav-slate);
    border-radius: 14px; overflow: visible;
    margin-top: var(--space-sm);
  }
  .finance-cell {
    flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center;
    padding: 14px 12px; gap: 2px;
    position: relative;
  }
  .finance-cell + .finance-cell::before {
    content: '';
    position: absolute; left: 0; top: 20%; bottom: 20%;
    width: 1px; background: rgba(255,255,255,0.12);
  }
  .finance-label {
    font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em;
    color: rgba(255,255,255,0.45);
  }
  .finance-value {
    font-size: var(--text-base); font-weight: 900; color: #fff;
    display: flex; align-items: center; gap: 4px;
  }
  .margin--green { color: #34d399; }
  .margin--amber { color: #fbbf24; }
  .margin--red { color: #f87171; }

  .finance-cell--margin { position: relative; overflow: visible; }
  .margin-info-btn {
    background: none; border: none; cursor: pointer; padding: 2px; margin-left: 3px;
    color: rgba(255,255,255,0.4); display: inline-flex; align-items: center;
    transition: color 0.15s; vertical-align: middle; line-height: 1;
  }
  .margin-info-btn:hover { color: rgba(255,255,255,0.85); }
  .margin-info-popup {
    position: absolute; top: calc(100% + 6px); right: 0;
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: 12px; padding: 12px 16px;
    box-shadow: 0 12px 32px rgba(0,0,0,0.18);
    display: flex; flex-direction: column; gap: 8px;
    min-width: 230px; z-index: 50;
  }
  .mip-row {
    display: flex; align-items: center; gap: 8px;
    font-size: 12px; font-weight: 600; color: var(--color-text-ink); white-space: nowrap;
  }
  .mip-row strong { font-weight: 800; }
  .mip-dot {
    width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0;
  }
  .mip-dot--green { background: #34d399; }
  .mip-dot--amber { background: #fbbf24; }
  .mip-dot--red { background: #f87171; }

  .sk-root { padding: var(--space-md) 0; }
  .sk { background: var(--color-field-mist); border-radius: var(--radius-bento-sm); animation: sk-shimmer 1.8s ease-in-out infinite; }
  .sk-card { border-radius: var(--radius-bento-md); }
  @keyframes sk-shimmer { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

  @media (max-width: 768px) {
    .hero { padding: var(--space-lg); flex-direction: column; }
    .hero-icon { display: none; }
    .recipe-cell { max-width: none; }
    .td-what { max-width: 200px; }
    .input-group { grid-template-columns: 1fr; }
    .target-picker { grid-template-columns: 1fr; }
    .modal-card { max-width: 100%; }
    .lines-header { display: none; }
    .line-row {
      grid-template-columns: 1fr 1fr;
      grid-template-rows: auto auto auto;
      gap: 8px;
    }
    .lr-name { grid-column: 1 / -1; }
    .finance-bar { flex-direction: column; }
    .finance-cell + .finance-cell::before {
      top: 0; left: 20%; right: 20%; bottom: auto;
      width: auto; height: 1px;
    }
  }
</style>
