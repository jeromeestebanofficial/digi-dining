<script lang="ts">
  import { fly, fade } from 'svelte/transition';
  import { cubicOut } from 'svelte/easing';
  import type {
    StorefrontData,
    StorefrontBranch,
    StorefrontCategory,
    StorefrontItem,
  } from '$lib/stores/storefront.store';
  import { BRAND_ASSETS } from '$lib/config/brand-assets';

  export let data: StorefrontData;

  let activeBranchId: string | null = data.branches[0]?.id ?? null;
  let activeCategoryId: string | null = null;
  let selectedItem: StorefrontItem | null = null;
  let showModal = false;

  $: activeBranch = data.branches.find((b) => b.id === activeBranchId) ?? data.branches[0] ?? null;
  $: categories = activeBranch?.categories ?? [];
  $: {
    // Reset category when branch changes.
    if (categories.length > 0 && !categories.find((c) => c.id === activeCategoryId)) {
      activeCategoryId = null;
    }
  }
  $: filteredCategories = activeCategoryId
    ? categories.filter((c) => c.id === activeCategoryId)
    : categories;

  function openItem(item: StorefrontItem) {
    selectedItem = item;
    showModal = true;
  }

  function closeModal() {
    showModal = false;
    selectedItem = null;
  }

  function formatPrice(price: string | number, currency: string): string {
    const num = typeof price === 'string' ? parseFloat(price) : price;
    try {
      return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(num);
    } catch {
      return `${currency} ${num.toFixed(2)}`;
    }
  }

  function googleMapsUrl(lat: number, lng: number): string {
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${lat},${lng}`)}`;
  }
</script>

<svelte:head>
  <title>{data.tenant.name} | Menu</title>
  <meta name="description" content="Browse the menu at {data.tenant.name}. Order your favorite dishes online." />
</svelte:head>

<div class="sf" in:fade={{ duration: 300 }}>
  <!-- Header -->
  <header class="sf-header">
    <div class="sf-header-inner">
      <div class="sf-brand">
        {#if data.tenant.logo_path}
          <img src={data.tenant.logo_path} alt={data.tenant.name} class="sf-logo" />
        {:else}
          <div class="sf-logo-placeholder">{data.tenant.name.charAt(0)}</div>
        {/if}
        <div>
          <h1 class="sf-name">{data.tenant.name}</h1>
          {#if data.tenant.phone}
            <p class="sf-contact">{data.tenant.phone}</p>
          {/if}
        </div>
      </div>
      {#if data.branches.length > 0}
        <div class="sf-meta">
          <span class="sf-badge">{activeBranch?.city}, {activeBranch?.country}</span>
          {#if activeBranch?.latitude != null && activeBranch?.longitude != null}
            <a class="sf-badge sf-badge-link" href={googleMapsUrl(activeBranch.latitude, activeBranch.longitude)} target="_blank" rel="noreferrer">Open map</a>
          {/if}
        </div>
      {/if}
    </div>
  </header>

  <main class="sf-main">
    <!-- Branch selector (only if multiple branches) -->
    {#if data.branches.length > 1}
      <nav class="sf-branch-nav" aria-label="Select branch">
        {#each data.branches as branch (branch.id)}
          <button
            class="sf-branch-btn"
            class:active={branch.id === activeBranchId}
            on:click={() => (activeBranchId = branch.id)}
          >
            <span class="sf-branch-name">{branch.name}</span>
            <span class="sf-branch-city">{branch.city}</span>
          </button>
        {/each}
      </nav>
    {/if}

    <!-- Category filter -->
    {#if categories.length > 1}
      <nav class="sf-cat-nav" aria-label="Filter by category">
        <button
          class="sf-cat-btn"
          class:active={activeCategoryId === null}
          on:click={() => (activeCategoryId = null)}
        >All</button>
        {#each categories as cat (cat.id)}
          <button
            class="sf-cat-btn"
            class:active={cat.id === activeCategoryId}
            on:click={() => (activeCategoryId = cat.id)}
          >{cat.name}</button>
        {/each}
      </nav>
    {/if}

    <!-- Menu sections -->
    {#each filteredCategories as category (category.id)}
      <section class="sf-section" in:fly={{ y: 12, duration: 300, easing: cubicOut }}>
        <div class="sf-section-header">
          <h2 class="sf-section-title">{category.name}</h2>
          {#if category.description}
            <p class="sf-section-desc">{category.description}</p>
          {/if}
        </div>

        <div class="sf-grid">
          {#each category.items as item (item.id)}
            <button class="sf-card" on:click={() => openItem(item)}>
              {#if item.image_path}
                <div class="sf-card-img">
                  <img src={item.image_path} alt={item.name} loading="lazy" />
                </div>
              {/if}
              <div class="sf-card-body">
                <h3 class="sf-card-name">{item.name}</h3>
                {#if item.description}
                  <p class="sf-card-desc">{item.description}</p>
                {/if}
                <div class="sf-card-footer">
                  <span class="sf-card-price">
                    {formatPrice(item.base_price, activeBranch?.currency ?? data.tenant.currency)}
                  </span>
                  {#if item.variants.length > 0}
                    <span class="sf-card-variants">{item.variants.length} options</span>
                  {/if}
                </div>
              </div>
            </button>
          {/each}
        </div>
      </section>
    {/each}

    {#if filteredCategories.length === 0}
      <div class="sf-empty">
        <p>No menu items available at this location right now.</p>
      </div>
    {/if}
  </main>

  <!-- Footer -->
  <footer class="sf-footer">
    <p>
      {data.tenant.name}
      {#if data.tenant.email}&middot; {data.tenant.email}{/if}
      {#if data.tenant.phone}&middot; {data.tenant.phone}{/if}
    </p>
    <p class="sf-powered">
      <span class="sf-powered-row">
        <img src={BRAND_ASSETS.brandmark} alt="" class="sf-powered-mark" width="18" height="18" />
        <span>Powered by <strong>DigiDining</strong></span>
      </span>
    </p>
  </footer>
</div>

<!-- Item detail modal -->
{#if showModal && selectedItem}
  <div class="sf-overlay" role="dialog" aria-modal="true" tabindex="-1" in:fade={{ duration: 200 }}>
    <div class="sf-modal" role="document" on:pointerdown|stopPropagation in:fly={{ y: 40, duration: 300, easing: cubicOut }}>
      <button class="sf-modal-close" on:click={closeModal} aria-label="Close">&times;</button>

      {#if selectedItem.image_path}
        <img src={selectedItem.image_path} alt={selectedItem.name} class="sf-modal-img" />
      {/if}

      <div class="sf-modal-body">
        <h2 class="sf-modal-name">{selectedItem.name}</h2>
        {#if selectedItem.description}
          <p class="sf-modal-desc">{selectedItem.description}</p>
        {/if}

        <p class="sf-modal-price">
          {formatPrice(selectedItem.base_price, activeBranch?.currency ?? data.tenant.currency)}
        </p>

        {#if selectedItem.variants.length > 0}
          <div class="sf-modal-section">
            <h3>Options</h3>
            <ul class="sf-modal-list">
              {#each selectedItem.variants as v (v.id)}
                <li>
                  <span>{v.name}</span>
                  <span class="sf-modal-list-price">{formatPrice(v.price, activeBranch?.currency ?? data.tenant.currency)}</span>
                </li>
              {/each}
            </ul>
          </div>
        {/if}

        {#if selectedItem.modifier_groups.length > 0}
          {#each selectedItem.modifier_groups as mg (mg.id)}
            <div class="sf-modal-section">
              <h3>
                {mg.name}
                {#if mg.is_required}<span class="sf-required">Required</span>{/if}
              </h3>
              {#if mg.min_selections > 0 || mg.max_selections > 0}
                <p class="sf-modal-hint">
                  {#if mg.min_selections > 0}Min {mg.min_selections}{/if}
                  {#if mg.min_selections > 0 && mg.max_selections > 0} &middot; {/if}
                  {#if mg.max_selections > 0}Max {mg.max_selections}{/if}
                </p>
              {/if}
              <ul class="sf-modal-list">
                {#each mg.modifiers as mod (mod.id)}
                  <li>
                    <span>{mod.name}</span>
                    {#if parseFloat(mod.price_adjustment) !== 0}
                      <span class="sf-modal-list-price">
                        {parseFloat(mod.price_adjustment) > 0 ? '+' : ''}{formatPrice(mod.price_adjustment, activeBranch?.currency ?? data.tenant.currency)}
                      </span>
                    {/if}
                  </li>
                {/each}
              </ul>
            </div>
          {/each}
        {/if}
      </div>
    </div>
  </div>
{/if}

<style>
  .sf {
    min-height: 100vh;
    background: #faf9f7;
    color: #1a1a1a;
    font-family: system-ui, -apple-system, sans-serif;
  }

  /* ── Header ── */
  .sf-header {
    background: #fff;
    border-bottom: 1px solid rgba(0,0,0,0.06);
    position: sticky;
    top: 0;
    z-index: 40;
  }
  .sf-header-inner {
    max-width: 1200px;
    margin: 0 auto;
    padding: 16px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
  }
  .sf-brand {
    display: flex;
    align-items: center;
    gap: 14px;
  }
  .sf-logo {
    width: 48px;
    height: 48px;
    border-radius: 12px;
    object-fit: cover;
  }
  .sf-logo-placeholder {
    width: 48px;
    height: 48px;
    border-radius: 12px;
    background: #e34234;
    color: #fff;
    font-weight: 900;
    font-size: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .sf-name {
    font-size: 20px;
    font-weight: 900;
    letter-spacing: -0.02em;
    margin: 0;
  }
  .sf-contact {
    font-size: 13px;
    color: rgba(26,26,26,0.5);
    margin: 2px 0 0;
  }
  .sf-badge {
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: rgba(26,26,26,0.45);
    background: rgba(26,26,26,0.04);
    padding: 6px 12px;
    border-radius: 999px;
  }

  .sf-badge-link {
    color: var(--color-brand-persimmon);
    text-decoration: none;
  }

  /* ── Main ── */
  .sf-main {
    max-width: 1200px;
    margin: 0 auto;
    padding: 24px;
  }

  /* ── Branch selector ── */
  .sf-branch-nav {
    display: flex;
    gap: 10px;
    overflow-x: auto;
    padding-bottom: 16px;
    margin-bottom: 8px;
  }
  .sf-branch-btn {
    flex-shrink: 0;
    padding: 10px 20px;
    border: 2px solid rgba(26,26,26,0.08);
    border-radius: 14px;
    background: #fff;
    cursor: pointer;
    text-align: left;
    transition: all 0.2s;
  }
  .sf-branch-btn:hover {
    border-color: rgba(227,66,52,0.3);
  }
  .sf-branch-btn.active {
    border-color: #e34234;
    background: #fef2f1;
  }
  .sf-branch-name {
    display: block;
    font-weight: 800;
    font-size: 14px;
  }
  .sf-branch-city {
    display: block;
    font-size: 12px;
    color: rgba(26,26,26,0.5);
    margin-top: 2px;
  }

  /* ── Category filter ── */
  .sf-cat-nav {
    display: flex;
    gap: 8px;
    overflow-x: auto;
    padding-bottom: 20px;
    margin-bottom: 4px;
  }
  .sf-cat-btn {
    flex-shrink: 0;
    padding: 8px 18px;
    border: none;
    border-radius: 999px;
    background: rgba(26,26,26,0.05);
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: all 0.2s;
    color: rgba(26,26,26,0.6);
  }
  .sf-cat-btn:hover {
    background: rgba(26,26,26,0.08);
    color: #1a1a1a;
  }
  .sf-cat-btn.active {
    background: #1a1a1a;
    color: #fff;
  }

  /* ── Section ── */
  .sf-section {
    margin-bottom: 36px;
  }
  .sf-section-header {
    margin-bottom: 16px;
  }
  .sf-section-title {
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.02em;
    margin: 0;
  }
  .sf-section-desc {
    font-size: 14px;
    color: rgba(26,26,26,0.5);
    margin: 4px 0 0;
  }

  /* ── Grid ── */
  .sf-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 16px;
  }

  /* ── Card ── */
  .sf-card {
    background: #fff;
    border: 1px solid rgba(26,26,26,0.06);
    border-radius: 16px;
    overflow: hidden;
    cursor: pointer;
    text-align: left;
    transition: all 0.2s;
    display: flex;
    flex-direction: column;
  }
  .sf-card:hover {
    box-shadow: 0 8px 24px rgba(0,0,0,0.08);
    transform: translateY(-2px);
  }
  .sf-card-img {
    aspect-ratio: 16 / 10;
    overflow: hidden;
  }
  .sf-card-img img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
  .sf-card-body {
    padding: 14px 16px 16px;
    flex: 1;
    display: flex;
    flex-direction: column;
  }
  .sf-card-name {
    font-size: 16px;
    font-weight: 800;
    margin: 0;
  }
  .sf-card-desc {
    font-size: 13px;
    color: rgba(26,26,26,0.5);
    margin: 4px 0 0;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    flex: 1;
  }
  .sf-card-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 12px;
  }
  .sf-card-price {
    font-size: 16px;
    font-weight: 900;
    color: #e34234;
  }
  .sf-card-variants {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: rgba(26,26,26,0.4);
  }

  /* ── Empty ── */
  .sf-empty {
    text-align: center;
    padding: 60px 20px;
    color: rgba(26,26,26,0.4);
    font-weight: 600;
  }

  /* ── Footer ── */
  .sf-footer {
    text-align: center;
    padding: 32px 24px;
    border-top: 1px solid rgba(0,0,0,0.06);
    font-size: 13px;
    color: rgba(26,26,26,0.45);
  }
  .sf-powered {
    margin-top: 6px;
    font-size: 11px;
  }
  .sf-powered-row {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
  }
  .sf-powered-mark {
    width: 18px;
    height: 18px;
    object-fit: contain;
    flex-shrink: 0;
  }

  /* ── Modal overlay ── */
  .sf-overlay {
    position: fixed;
    inset: 0;
    z-index: 100;
    background: rgba(0,0,0,0.5);
    backdrop-filter: blur(4px);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
  }
  .sf-modal {
    background: #fff;
    border-radius: 20px;
    max-width: 520px;
    width: 100%;
    max-height: 85vh;
    overflow-y: auto;
    position: relative;
  }
  .sf-modal-close {
    position: absolute;
    top: 12px;
    right: 12px;
    width: 36px;
    height: 36px;
    border: none;
    border-radius: 999px;
    background: rgba(255,255,255,0.9);
    backdrop-filter: blur(4px);
    font-size: 22px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 2;
    color: #1a1a1a;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
  }
  .sf-modal-img {
    width: 100%;
    aspect-ratio: 16 / 10;
    object-fit: cover;
    border-radius: 20px 20px 0 0;
  }
  .sf-modal-body {
    padding: 20px 24px 28px;
  }
  .sf-modal-name {
    font-size: 24px;
    font-weight: 900;
    margin: 0;
  }
  .sf-modal-desc {
    font-size: 14px;
    color: rgba(26,26,26,0.55);
    margin: 8px 0 0;
    line-height: 1.5;
  }
  .sf-modal-price {
    font-size: 22px;
    font-weight: 900;
    color: #e34234;
    margin: 16px 0 0;
  }
  .sf-modal-section {
    margin-top: 20px;
    padding-top: 16px;
    border-top: 1px solid rgba(0,0,0,0.06);
  }
  .sf-modal-section h3 {
    font-size: 15px;
    font-weight: 800;
    margin: 0 0 8px;
    display: flex;
    align-items: center;
    gap: 8px;
  }
  .sf-modal-hint {
    font-size: 12px;
    color: rgba(26,26,26,0.4);
    margin: -4px 0 8px;
  }
  .sf-required {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #e34234;
    background: #fef2f1;
    padding: 2px 8px;
    border-radius: 999px;
  }
  .sf-modal-list {
    list-style: none;
    margin: 0;
    padding: 0;
  }
  .sf-modal-list li {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 8px 0;
    font-size: 14px;
    border-bottom: 1px solid rgba(0,0,0,0.04);
  }
  .sf-modal-list li:last-child {
    border-bottom: none;
  }
  .sf-modal-list-price {
    font-weight: 700;
    color: rgba(26,26,26,0.7);
    white-space: nowrap;
  }

  @media (max-width: 640px) {
    .sf-header-inner {
      flex-direction: column;
      align-items: flex-start;
    }
    .sf-grid {
      grid-template-columns: 1fr;
    }
    .sf-modal {
      max-height: 90vh;
      border-radius: 16px;
    }
  }
</style>
