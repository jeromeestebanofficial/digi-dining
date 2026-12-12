<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { inventoryService } from '$lib/services/inventory.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import LabelPrintPanel from '$lib/components/inventory/LabelPrintPanel.svelte';
  import type { InventoryItem } from '$lib/types';

  let allItems: InventoryItem[] = [];
  let isLoading = true;
  let searchText = '';
  let selectedItem: InventoryItem | null = null;
  let activeTooltip = '';

  let branchId: string | undefined;

  onMount(() => {
    const unsub = activeBranch.subscribe((b) => {
      branchId = b?.id;
      selectedItem = null;
      searchText = '';
      void loadItems();
    });
    return unsub;
  });

  async function loadItems() {
    if (!branchId) {
      allItems = [];
      isLoading = false;
      return;
    }
    isLoading = true;
    try {
      const res = await inventoryService.getAll(branchId, 'all', undefined, 1, 500);
      allItems = res.data ?? [];
    } catch (e: unknown) {
      console.error(e);
      allItems = [];
    } finally {
      isLoading = false;
    }
  }

  function itemSearchBlob(i: InventoryItem): string {
    const parts = [
      i.menu_item?.name,
      i.menu_item?.sku,
      i.catalog_item?.name,
      i.catalog_item?.sku,
    ].filter((x): x is string => !!x?.trim());
    return parts.join(' ').toLowerCase();
  }

  function displayName(i: InventoryItem): string {
    return i.menu_item?.name ?? i.catalog_item?.name ?? '—';
  }

  function displaySku(i: InventoryItem): string {
    return i.menu_item?.sku ?? i.catalog_item?.sku ?? '';
  }

  $: filteredItems =
    searchText.trim().length > 0
      ? allItems.filter((i) => itemSearchBlob(i).includes(searchText.trim().toLowerCase()))
      : [];

  function selectItem(item: InventoryItem) {
    selectedItem = item;
    searchText = displayName(item);
  }

  function clearSelection() {
    selectedItem = null;
    searchText = '';
  }

  function toggleTip(id: string) {
    activeTooltip = activeTooltip === id ? '' : id;
  }
</script>

<svelte:head>
  <title>QR Labels | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back no-print" aria-label="Back to inventory" on:click={() => goto('/inventory')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <!-- Hero -->
    <section class="hero bento-item no-print" in:fly={{ y: 20, duration: 500 }}>
      <div class="hero-left">
        <span class="kicker">Inventory</span>
        <h1 class="hero-title">QR Label Generator</h1>
        <p class="hero-sub">Search stock rows by menu dish or catalog ingredient name or SKU, then print a QR label with prep, expiry, and batch.</p>
      </div>
      <div class="hero-icon">
        <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><circle cx="17.5" cy="17.5" r="3.5"/></svg>
      </div>
    </section>

    {#if !branchId && !isLoading}
      <div class="branch-empty bento-item no-print" in:fly={{ y: 12, duration: 300 }} role="status">
        <p>Select a branch in the header to load inventory items and print labels for that location.</p>
      </div>
    {/if}

    <div class="labels-stack">
      <!-- Step 1: Select Item -->
      <div class="form-side no-print" in:fly={{ y: 15, duration: 500, delay: 80 }}>
        <div class="form-card bento-item">
          <div class="step-header">
            <span class="step-badge">1</span>
            <span class="step-title">Select stock row</span>
            <button type="button" class="info-btn" on:click={() => toggleTip('select')} on:mouseenter={() => activeTooltip = 'select'} on:mouseleave={() => activeTooltip = ''} aria-label="Help for select item">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>
            </button>
            {#if activeTooltip === 'select'}
              <div class="tooltip" in:fly={{ y: 4, duration: 150 }}>
                <strong>What to do:</strong> Search for the inventory item you want to create a label for. Type the item name or SKU to find it.<br/><br/>
                <strong>Example:</strong> Type <code>tomato</code> to find "Tomato Sauce" or type <code>SKU-042</code> for a specific item.
              </div>
            {/if}
          </div>

          <div class="search-row">
            <div class="search-input-wrap">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
              <input
                type="search"
                placeholder="Search menu or catalog name / SKU…"
                bind:value={searchText}
                on:input={() => {
                  selectedItem = null;
                }}
                autocomplete="off"
              />
            </div>
            {#if selectedItem}
              <button type="button" class="btn-outline btn--sm" on:click={clearSelection}>Clear</button>
            {/if}
          </div>

          {#if !selectedItem && filteredItems.length > 0}
            <ul class="autocomplete" in:fade={{ duration: 150 }}>
              {#each filteredItems.slice(0, 12) as fi (fi.id)}
                <li>
                  <button type="button" on:click={() => selectItem(fi)}>
                    <span class="ac-name">{displayName(fi)}</span>
                    <span class="ac-meta">
                      {#if fi.menu_item_id}
                        <span class="ac-tag">Menu</span>
                      {:else if fi.catalog_item_id}
                        <span class="ac-tag ac-tag--cat">Catalog</span>
                      {/if}
                      {displaySku(fi)}
                    </span>
                  </button>
                </li>
              {/each}
            </ul>
          {:else if !selectedItem && searchText.trim().length > 0 && filteredItems.length === 0 && !isLoading && branchId}
            <div class="no-results">No stock rows match "{searchText}"</div>
          {/if}

          {#if selectedItem}
            <div class="selected-badge" in:fly={{ y: 8, duration: 250 }}>
              {#if selectedItem.menu_item?.image_path}
                <img src={selectedItem.menu_item.image_path} alt="" class="sel-img" />
              {:else if selectedItem.catalog_item?.image_path}
                <img src={selectedItem.catalog_item.image_path} alt="" class="sel-img" />
              {:else}
                <div class="sel-img-placeholder">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                </div>
              {/if}
              <div class="sel-info">
                <span class="sel-name">{displayName(selectedItem)}</span>
                <span class="sel-sku">{displaySku(selectedItem) || 'No SKU'}</span>
              </div>
            </div>
          {/if}
        </div>
      </div>

      {#if selectedItem && branchId}
        <div class="label-panel-wrap" in:fly={{ y: 12, duration: 350 }}>
          <h2 class="step-2-title no-print">2 — Generate &amp; print</h2>
          <LabelPrintPanel inventoryItemId={selectedItem.id} />
        </div>
      {:else if branchId && !selectedItem && !isLoading}
        <div class="preview-placeholder bento-item no-print" in:fade>
          <div class="placeholder-icon">
            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><circle cx="17.5" cy="17.5" r="3.5"/></svg>
          </div>
          <h3 class="placeholder-title">No label yet</h3>
          <p class="placeholder-desc">Search by menu dish or catalog ingredient, pick a row, then print.</p>
        </div>
      {/if}
    </div>
  </div>
</div>

<style>
  /* ═══════════════════════════════════════════════════════
     HERO
     ═══════════════════════════════════════════════════════ */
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
  .hero-icon { flex-shrink: 0; }

  /* ═══════════════════════════════════════════════════════
     LAYOUT
     ═══════════════════════════════════════════════════════ */
  .labels-stack {
    display: flex;
    flex-direction: column;
    gap: var(--space-xl);
  }
  .branch-empty {
    padding: 16px 20px;
    margin-bottom: var(--space-md);
    border-radius: var(--radius-bento-md);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text-ink);
    line-height: 1.45;
  }
  .branch-empty p {
    margin: 0;
  }
  .label-panel-wrap {
    width: 100%;
  }
  .step-2-title {
    margin: 0 0 var(--space-md);
    font-size: var(--text-base);
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .form-side {
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }
  .form-card {
    padding: var(--space-lg); display: flex; flex-direction: column; gap: var(--space-md);
  }

  .step-header {
    display: flex; align-items: center; gap: var(--space-sm);
    position: relative;
  }
  .step-badge {
    width: 26px; height: 26px; border-radius: 999px;
    background: var(--color-brand-persimmon); color: var(--color-text-inverse);
    display: flex; align-items: center; justify-content: center;
    font-size: 12px; font-weight: 900; flex-shrink: 0;
  }
  .step-title { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }

  /* ── Search ── */
  .search-row { display: flex; gap: var(--space-sm); align-items: center; }
  .search-input-wrap {
    display: flex; align-items: center; gap: 10px; flex: 1;
    background: var(--color-field-mist); border: 2px solid transparent;
    border-radius: 16px; padding: 12px 18px;
    transition: border-color 0.15s, background 0.15s;
  }
  .search-input-wrap:focus-within { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .search-input-wrap input {
    border: none; background: none; outline: none; width: 100%;
    font-family: inherit; font-size: var(--text-base); font-weight: 700; color: var(--color-text-ink);
  }
  .search-input-wrap input::placeholder { color: var(--color-text-pebble); font-weight: 500; }
  .search-input-wrap svg { color: var(--color-text-pebble); flex-shrink: 0; }

  .autocomplete {
    list-style: none; margin: var(--space-sm) 0 0; padding: 0;
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm); max-height: 220px; overflow-y: auto;
    box-shadow: var(--shadow-organic);
  }
  .autocomplete li button {
    width: 100%; text-align: left; display: flex; justify-content: space-between;
    align-items: center; padding: 12px var(--space-md);
    border: none; background: none; cursor: pointer; transition: background 0.12s; font-family: inherit;
  }
  .autocomplete li button:hover { background: var(--color-field-mist); }
  .ac-name { font-weight: 700; font-size: var(--text-sm); color: var(--color-text-ink); }
  .ac-meta {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    justify-content: flex-end;
  }
  .ac-tag {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    background: var(--color-info-bg);
    color: var(--color-info-fg);
  }
  .ac-tag--cat {
    background: #ede9fe;
    color: #5b21b6;
  }
  .no-results {
    padding: 12px var(--space-md); font-size: var(--text-sm); color: var(--color-text-pebble);
    font-weight: 600; margin-top: var(--space-sm);
  }

  /* ── Selected Badge ── */
  .selected-badge {
    display: flex; align-items: center; gap: var(--space-md);
    padding: 12px var(--space-md); background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-sm);
  }
  .sel-img {
    width: 40px; height: 40px; border-radius: 10px; object-fit: cover;
    flex-shrink: 0; border: 1px solid var(--color-stroke-sand);
  }
  .sel-img-placeholder {
    width: 40px; height: 40px; border-radius: 10px; flex-shrink: 0;
    background: var(--color-surface-pure); display: flex; align-items: center;
    justify-content: center; color: var(--color-text-pebble); opacity: 0.5;
  }
  .sel-info { display: flex; flex-direction: column; gap: 2px; }
  .sel-name { font-weight: 800; font-size: var(--text-base); color: var(--color-text-ink); }
  .sel-sku { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; }

  /* ═══════════════════════════════════════════════════════
     INFO TOOLTIP
     ═══════════════════════════════════════════════════════ */
  .info-btn {
    width: 22px; height: 22px; border-radius: 999px; border: none;
    background: var(--color-field-mist); color: var(--color-text-pebble);
    cursor: pointer; display: flex; align-items: center; justify-content: center;
    transition: all 0.15s; flex-shrink: 0;
  }
  .info-btn:hover { background: var(--color-info-bg); color: var(--color-info-fg); }
  .tooltip {
    position: absolute; top: 100%; left: 0; margin-top: 6px; z-index: 100;
    background: var(--color-nav-slate); color: var(--color-text-inverse);
    padding: 14px 18px; border-radius: var(--radius-bento-sm);
    font-size: var(--text-xs); font-weight: 600; line-height: 1.6;
    min-width: 260px; max-width: 320px;
    box-shadow: 0 12px 32px rgba(0,0,0,0.25);
  }
  .tooltip strong { font-weight: 900; }
  .tooltip code {
    background: rgba(255,255,255,0.15); padding: 1px 6px; border-radius: 4px;
    font-family: monospace; font-size: 12px;
  }

  /* ═══════════════════════════════════════════════════════
     BUTTONS
     ═══════════════════════════════════════════════════════ */
  .btn-outline {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px 24px; border-radius: 14px; border: 2px solid transparent;
    font-family: inherit; font-size: var(--text-sm); font-weight: 800;
    cursor: pointer; transition: all 0.2s ease; min-height: 44px; white-space: nowrap;
    background: transparent; border-color: var(--color-stroke-sand); color: var(--color-text-ink);
  }
  .btn-outline:hover:not(:disabled) { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); background: rgba(227,66,52,0.04); }
  .btn--sm { padding: 8px 16px; font-size: var(--text-xs); min-height: 36px; }

  .preview-placeholder {
    display: flex; flex-direction: column; align-items: center;
    justify-content: center; padding: 48px var(--space-xl);
    text-align: center; gap: var(--space-sm); min-height: 240px;
  }
  .placeholder-icon { opacity: 0.35; }
  .placeholder-title { font-size: var(--text-base); font-weight: 900; margin: 0; color: var(--color-text-ink); }
  .placeholder-desc { font-size: var(--text-sm); color: var(--color-text-pebble); margin: 0; font-weight: 600; max-width: 260px; line-height: 1.5; }

  /* ═══════════════════════════════════════════════════════
     RESPONSIVE
     ═══════════════════════════════════════════════════════ */
  @media (max-width: 768px) {
    .hero { padding: var(--space-lg); }
    .hero-icon { display: none; }
  }
</style>
