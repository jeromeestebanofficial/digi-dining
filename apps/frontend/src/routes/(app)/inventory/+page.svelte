<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { inventoryService } from '$lib/services/inventory.service';
  import { menuService, type MenuItem as MenuItemType } from '$lib/services/menu.service';
  import { catalogService } from '$lib/services/catalog.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { InventoryItem, InventoryStats, InventoryFilter, StockAlert, CatalogItem } from '$lib/types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';

  let items: InventoryItem[] = [];
  let stats: InventoryStats = { total: 0, lowStock: 0, oos: 0, expiring: 0 };
  let alerts: StockAlert[] = [];
  let activeFilter: InventoryFilter = 'all';
  let search = '';
  let isLoading = true;
  let currentPage = 1;
  let lastPage = 1;
  let total = 0;
  let showCreateModal = false;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  type SourceType = 'menu' | 'catalog';
  let sourceType: SourceType = 'menu';

  let createForm = {
    menu_item_id: '',
    catalog_item_id: '',
    unit: 'pcs',
    quantity: 0,
    low_stock_threshold: 10,
    reorder_point: 20,
  };
  let createError = '';
  let creating = false;

  let menuItems: MenuItemType[] = [];
  let menuSearch = '';
  let selectedMenuItem: MenuItemType | null = null;
  let menuItemsLoaded = false;

  let catalogItems: CatalogItem[] = [];
  let catalogSearch = '';
  let selectedCatalogItem: CatalogItem | null = null;
  let catalogItemsLoaded = false;

  async function loadMenuItems() {
    if (menuItemsLoaded) return;
    try {
      const res = await menuService.getCategories(branchId, true);
      menuItems = (res.data ?? []).flatMap((c) => c.items ?? []);
      menuItemsLoaded = true;
    } catch (e: any) {
      console.error('Failed to load menu items:', e);
    }
  }

  async function loadCatalogItems() {
    if (catalogItemsLoaded) return;
    try {
      const res = await catalogService.getAll(undefined, undefined, 1, 500);
      catalogItems = res.data ?? [];
      catalogItemsLoaded = true;
    } catch { /* ignore */ }
  }

  $: filteredMenuItems = menuSearch.length > 0
    ? menuItems.filter((mi) =>
        mi.name.toLowerCase().includes(menuSearch.toLowerCase()) ||
        (mi.sku?.toLowerCase().includes(menuSearch.toLowerCase()) ?? false)
      )
    : [];

  $: filteredCatalogItems = catalogSearch.length > 0
    ? catalogItems.filter((ci) =>
        ci.name.toLowerCase().includes(catalogSearch.toLowerCase()) ||
        (ci.sku?.toLowerCase().includes(catalogSearch.toLowerCase()) ?? false)
      )
    : [];

  function pickMenuItem(mi: MenuItemType) {
    selectedMenuItem = mi;
    createForm.menu_item_id = mi.id;
    menuSearch = mi.name;
  }

  function pickCatalogItem(ci: CatalogItem) {
    selectedCatalogItem = ci;
    createForm.catalog_item_id = ci.id;
    createForm.unit = ci.usage_unit ?? ci.purchase_unit ?? 'pcs';
    catalogSearch = ci.name;
  }

  function clearMenuItemPick() {
    selectedMenuItem = null;
    createForm.menu_item_id = '';
    menuSearch = '';
  }

  function clearCatalogItemPick() {
    selectedCatalogItem = null;
    createForm.catalog_item_id = '';
    catalogSearch = '';
  }

  let branchId: string | undefined;

  const unsub = activeBranch.subscribe((b) => {
    branchId = b?.id;
  });

  onMount(() => {
    loadAll();
    return unsub;
  });

  async function loadAll() {
    isLoading = true;
    try {
      const [itemsRes, statsRes, alertsRes] = await Promise.all([
        inventoryService.getAll(branchId, activeFilter, search, currentPage),
        inventoryService.getStats(branchId),
        inventoryService.getAlerts(branchId),
      ]);
      items = itemsRes.data ?? [];
      currentPage = itemsRes.current_page;
      lastPage = itemsRes.last_page;
      total = itemsRes.total;
      stats = statsRes.data;
      alerts = alertsRes.data ?? [];
    } catch (e: any) {
      console.error('Inventory load error:', e);
    } finally {
      isLoading = false;
    }
  }

  function setFilter(f: InventoryFilter) {
    activeFilter = f;
    currentPage = 1;
    loadAll();
  }

  function doSearch() {
    currentPage = 1;
    loadAll();
  }

  function goPage(p: number) {
    if (p < 1 || p > lastPage) return;
    currentPage = p;
    loadAll();
  }

  function openCreateModal() {
    showCreateModal = true;
    createError = '';
    sourceType = 'menu';
    clearMenuItemPick();
    clearCatalogItemPick();
    createForm = { menu_item_id: '', catalog_item_id: '', unit: 'pcs', quantity: 0, low_stock_threshold: 10, reorder_point: 20 };
    loadMenuItems();
    loadCatalogItems();
  }

  $: hasSelection = sourceType === 'menu' ? !!createForm.menu_item_id : !!createForm.catalog_item_id;

  async function handleCreate() {
    createError = '';
    creating = true;
    try {
      const payload: Parameters<typeof inventoryService.create>[0] = {
        quantity: createForm.quantity,
        unit: createForm.unit,
        low_stock_threshold: createForm.low_stock_threshold,
        reorder_point: createForm.reorder_point,
      };
      if (sourceType === 'menu') {
        payload.menu_item_id = createForm.menu_item_id;
      } else {
        payload.catalog_item_id = createForm.catalog_item_id;
        payload.branch_id = branchId;
      }
      await inventoryService.create(payload);
      showCreateModal = false;
      clearMenuItemPick();
      clearCatalogItemPick();
      createForm = { menu_item_id: '', catalog_item_id: '', unit: 'pcs', quantity: 0, low_stock_threshold: 10, reorder_point: 20 };
      loadAll();
    } catch (e: any) {
      createError = e?.body?.message ?? e.message ?? 'Failed to create item.';
    } finally {
      creating = false;
    }
  }

  async function dismissAlert(alertId: string) {
    try {
      await inventoryService.resolveAlert(alertId);
      alerts = alerts.filter((a) => a.id !== alertId);
    } catch (e: any) {
      alert(e.message);
    }
  }

  function statusBadge(item: InventoryItem): { label: string; cls: string } {
    if (item.quantity <= 0) return { label: 'Out of Stock', cls: 'badge-danger' };
    if (item.low_stock_threshold && item.quantity <= item.low_stock_threshold)
      return { label: 'Low Stock', cls: 'badge-warning' };
    return { label: 'In Stock', cls: 'badge-success' };
  }

  /** Dashboard-aligned hub links (same icon paths / palette as dashboard nav cards). */
  const inventoryHubLinks: {
    id: string;
    label: string;
    sub: string;
    href: string;
    color: string;
    icon: string;
  }[] = [
    {
      id: 'catalog',
      label: 'Item catalog',
      sub: 'Ingredients, supplies & products',
      href: '/inventory/catalog',
      color: '#a855f7',
      icon: 'M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-1 9h-4v4h-2v-4H9V9h4V5h2v4h4v2z',
    },
    {
      id: 'recipes',
      label: 'Recipes & BOM',
      sub: 'Ingredient lists for products',
      href: '/inventory/recipes',
      color: '#ec4899',
      icon: 'M14 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z',
    },
    {
      id: 'suppliers',
      label: 'Suppliers',
      sub: 'Vendor contacts & info',
      href: '/inventory/suppliers',
      color: '#14b8a6',
      icon: 'M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z',
    },
    {
      id: 'purchase-orders',
      label: 'Purchase orders',
      sub: 'Track supplier orders',
      href: '/inventory/purchase-orders',
      color: '#3b82f6',
      icon: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-2 10H7v-2h10v2zm0-4H7V7h10v2z',
    },
    {
      id: 'lots',
      label: 'Lot tracking',
      sub: 'FEFO expiry management',
      href: '/inventory/lots',
      color: '#f97316',
      icon:
        'M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75',
    },
    {
      id: 'count',
      label: 'Stock count',
      sub: 'Physical count sessions',
      href: '/inventory/count',
      color: '#8b5cf6',
      icon: 'M19 3h-4.18V2c0-.55-.45-1-1-1s-1 .45-1 1v1H7V2c0-.55-.45-1-1-1s-1 .45-1 1v1H3c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-6 2H7v2h6V5zm6 7h-8v2h8v-2zm-4-4h-4v2h4V8z',
    },
    {
      id: 'waste',
      label: 'Waste',
      sub: 'Log spoilage & variance',
      href: '/inventory/waste',
      color: '#eab308',
      icon: 'M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z',
    },
    {
      id: 'labels',
      label: 'Labels',
      sub: 'Print shelf & prep labels',
      href: '/inventory/labels',
      color: '#64748b',
      icon: 'M17.63 5.84C17.27 5.33 16.67 5 16 5L5 5.01C3.9 5.01 3 5.9 3 7v10c0 1.1.9 2 2 2h10c.67 0 1.27-.33 1.63-.84L22 12l-4.37-6.16z',
    },
    {
      id: 'analytics',
      label: 'Analytics',
      sub: 'Waste, variance & snapshots',
      href: '/inventory/analytics',
      color: '#ef4444',
      icon: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM9 17H7v-7h2v7zm4 0h-2V7h2v10zm4 0h-2v-4h2v4z',
    },
  ];
</script>

<svelte:head>
  <title>Inventory | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button class="nav-back" aria-label="Back" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    {#if alerts.length > 0}
      <div class="alert-banner" in:fly={{ y: 8, duration: 250 }}>
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <span>{alerts.length} unresolved stock alert{alerts.length > 1 ? 's' : ''}</span>
        <div class="alert-actions">
          {#each alerts.slice(0, 3) as a}
            <span class="alert-chip">
              {a.inventory_item?.menu_item?.name ?? a.inventory_item?.catalog_item?.name ?? 'Item'}: {a.type === 'out_of_stock' ? 'OOS' : 'Low'}
              <button class="chip-dismiss" on:click={() => dismissAlert(a.id)}>&times;</button>
            </span>
          {/each}
        </div>
      </div>
    {/if}

    <section class="inv-hero bento-item" in:fly={{ y: 20, duration: 500 }}>
      <div class="hero-left">
        <span class="kicker">Inventory</span>
        <h1 class="hero-title">Stock Management</h1>
        <p class="hero-sub">Track levels, restock, and manage waste across branches.</p>
      </div>
      <div class="hero-stats">
        <div class="stat-block">
          <span class="stat-num">{stats.total}</span>
          <span class="stat-lbl">Total</span>
        </div>
        <div class="stat-sep"></div>
        <div class="stat-block">
          <span class="stat-num text-warn">{stats.lowStock}</span>
          <span class="stat-lbl">Low Stock</span>
        </div>
        <div class="stat-sep"></div>
        <div class="stat-block">
          <span class="stat-num text-danger">{stats.oos}</span>
          <span class="stat-lbl">Out of Stock</span>
        </div>
        <div class="stat-sep"></div>
        <div class="stat-block">
          <span class="stat-num text-info">{stats.expiring}</span>
          <span class="stat-lbl">Expiring</span>
        </div>
      </div>
    </section>

    <section class="toolbar-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
      <div class="filter-tabs">
        <button class:active={activeFilter === 'all'} on:click={() => setFilter('all')}>All</button>
        <button class:active={activeFilter === 'low_stock'} on:click={() => setFilter('low_stock')}>Low Stock</button>
        <button class:active={activeFilter === 'oos'} on:click={() => setFilter('oos')}>Out of Stock</button>
        <button class:active={activeFilter === 'expiring'} on:click={() => setFilter('expiring')}>Expiring</button>
      </div>
      <div class="toolbar-actions">
        <div class="search-box bento-item">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="text" placeholder="Search items or SKU..." bind:value={search} on:input={doSearch} />
        </div>
        <button class="btn-primary" on:click={openCreateModal}>+ Add Item</button>
      </div>
    </section>

    <section class="inv-hub-section" in:fly={{ y: 15, duration: 500, delay: 100 }}>
      <div class="inv-section-header">
        <span class="inv-section-accent" style="background:#f59e0b"></span>
        <h2 class="inv-section-title">Inventory tools</h2>
        <span class="inv-section-count">{inventoryHubLinks.length} modules</span>
      </div>
      <div class="card-grid">
        {#each inventoryHubLinks as item, hi (item.id)}
          <button
            type="button"
            class="nav-card"
            on:click={() => goto(item.href)}
            in:fly={{ y: 10, duration: 220, delay: hi * 25 }}
          >
            <div class="nav-icon" style="--c:{item.color}">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor">
                <path d={item.icon} />
              </svg>
            </div>
            <div class="nav-text">
              <span class="nav-label">{item.label}</span>
              <span class="nav-sub">{item.sub}</span>
            </div>
            <div class="nav-arrow" aria-hidden="true">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <path d="M9 18l6-6-6-6" />
              </svg>
            </div>
          </button>
        {/each}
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
        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 002 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0022 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
        <h3>No inventory items found</h3>
        <p>Add items to start tracking stock levels.</p>
      </div>
    {:else}
      <div class="inv-stock-label" in:fly={{ y: 10, duration: 400, delay: 140 }}>
        <span class="inv-stock-accent"></span>
        <h2 class="inv-stock-title">On-hand stock</h2>
        <span class="inv-stock-meta">{total} line{total === 1 ? '' : 's'}</span>
      </div>

      <div class="inv-data-desktop table-wrap bento-item" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        <table class="inv-table table-recipes">
          <thead>
            <tr>
              <th>Item</th>
              <th>SKU</th>
              <th>Qty</th>
              <th>Unit</th>
              <th>Threshold</th>
              <th>Portions</th>
              <th>Status</th>
              <th>Last restocked</th>
            </tr>
          </thead>
          <tbody>
            {#each items as item (item.id)}
              <tr class="item-row" on:click={() => goto(`/inventory/${item.id}`)} in:fade={{ duration: 150 }}>
                <td class="td-name">
                  {#if item.menu_item?.image_path}
                    <img src={item.menu_item.image_path} alt="" class="item-thumb" />
                  {:else}
                    <span class="item-thumb-placeholder" aria-hidden="true">
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 002 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0022 16z"/></svg>
                    </span>
                  {/if}
                  <span>{item.menu_item?.name ?? item.catalog_item?.name ?? '—'}</span>
                  {#if item.catalog_item && !item.menu_item}
                    <span class="td-source-badge">Catalog</span>
                  {/if}
                </td>
                <td class="td-mono">{item.menu_item?.sku ?? item.catalog_item?.sku ?? '—'}</td>
                <td class="td-qty" class:critical={item.quantity <= 0} class:warn={item.quantity > 0 && item.low_stock_threshold != null && item.quantity <= item.low_stock_threshold}>
                  {Number(item.quantity).toFixed(1)}
                </td>
                <td>{item.unit}</td>
                <td>{item.low_stock_threshold ?? '—'}</td>
                <td>{item.portions_available != null ? item.portions_available : '—'}</td>
                <td>
                  <span class="status-badge {statusBadge(item).cls}">{statusBadge(item).label}</span>
                </td>
                <td class="td-date">{item.last_restocked_at ? new Date(item.last_restocked_at).toLocaleDateString() : '—'}</td>
              </tr>
            {/each}
          </tbody>
        </table>
      </div>

      <div class="inv-data-mobile" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        {#each items as item (item.id)}
          <div class="inv-m-card bento-item" in:fade={{ duration: 150 }}>
            <a href="/inventory/{item.id}" class="inv-m-card-main">
              <div class="inv-m-card-top">
                {#if item.menu_item?.image_path}
                  <img src={item.menu_item.image_path} alt="" class="inv-m-thumb" />
                {:else}
                  <span class="inv-m-thumb inv-m-thumb--placeholder" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 002 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0022 16z"/></svg>
                  </span>
                {/if}
                <div class="inv-m-titles">
                  <span class="inv-m-name">{item.menu_item?.name ?? item.catalog_item?.name ?? '—'}</span>
                  <span class="inv-m-sku">{item.menu_item?.sku ?? item.catalog_item?.sku ?? '—'}</span>
                </div>
                <span class="status-badge {statusBadge(item).cls}">{statusBadge(item).label}</span>
              </div>
              <div class="inv-m-metrics">
                <div class="inv-m-metric">
                  <span class="inv-m-lbl">Qty</span>
                  <span
                    class="inv-m-val"
                    class:critical={item.quantity <= 0}
                    class:warn={item.quantity > 0 && item.low_stock_threshold != null && item.quantity <= item.low_stock_threshold}
                  >
                    {Number(item.quantity).toFixed(1)} <span class="inv-m-unit">{item.unit}</span>
                  </span>
                </div>
                <div class="inv-m-metric">
                  <span class="inv-m-lbl">Low at</span>
                  <span class="inv-m-val">{item.low_stock_threshold ?? '—'}</span>
                </div>
                <div class="inv-m-metric">
                  <span class="inv-m-lbl">Portions</span>
                  <span class="inv-m-val">{item.portions_available != null ? item.portions_available : '—'}</span>
                </div>
                <div class="inv-m-metric inv-m-metric--wide">
                  <span class="inv-m-lbl">Last restocked</span>
                  <span class="inv-m-val inv-m-val--muted">{item.last_restocked_at ? new Date(item.last_restocked_at).toLocaleDateString() : '—'}</span>
                </div>
              </div>
              {#if item.catalog_item && !item.menu_item}
                <span class="inv-m-source">Catalog item</span>
              {/if}
            </a>
          </div>
        {/each}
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

{#if showCreateModal}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" transition:fade={{ duration: 200 }}>
    <div class="modal-card bento-item" in:fly={{ y: 30, duration: 350 }}>
      <div class="modal-header">
        <h2>Initialize Inventory Item</h2>
        <button class="modal-close" on:click={() => (showCreateModal = false)}>&times;</button>
      </div>
      <form on:submit|preventDefault={handleCreate} class="page-form modal-form">
        {#if createError}
          <div class="alert-error">{createError}</div>
        {/if}

        <div class="source-tabs">
          <button type="button" class="source-tab" class:source-tab--active={sourceType === 'menu'} on:click={() => { sourceType = 'menu'; clearCatalogItemPick(); }}>
            <span class="src-ico" aria-hidden="true"><AppStrokeIcon name="shopping-bag" size={18} strokeWidth={2} /></span> Menu Item
          </button>
          <button type="button" class="source-tab" class:source-tab--active={sourceType === 'catalog'} on:click={() => { sourceType = 'catalog'; clearMenuItemPick(); }}>
            <span class="src-ico" aria-hidden="true"><AppStrokeIcon name="cube" size={18} strokeWidth={2} /></span> Catalog Item
          </button>
        </div>

        {#if sourceType === 'menu'}
          <div class="field">
            <label for="ci-menu-item">Menu Item</label>
            {#if selectedMenuItem}
              <div class="selected-mi">
                {#if selectedMenuItem.image_path}
                  <img src={selectedMenuItem.image_path} alt="" class="mi-thumb" />
                {/if}
                <div class="mi-info">
                  <span class="mi-name">{selectedMenuItem.name}</span>
                  {#if selectedMenuItem.sku}
                    <span class="mi-sku">SKU: {selectedMenuItem.sku}</span>
                  {/if}
                </div>
                <button type="button" class="mi-clear" on:click={clearMenuItemPick} title="Change item">&times;</button>
              </div>
            {:else}
              <div class="mi-search-wrap">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
                <input id="ci-menu-item" type="text" bind:value={menuSearch} on:input={() => { selectedMenuItem = null; createForm.menu_item_id = ''; }} placeholder="Search menu items..." autocomplete="off" />
              </div>
              {#if filteredMenuItems.length > 0}
                <ul class="mi-autocomplete">
                  {#each filteredMenuItems.slice(0, 8) as mi (mi.id)}
                    <li>
                      <button type="button" on:click={() => pickMenuItem(mi)}>
                        {#if mi.image_path}
                          <img src={mi.image_path} alt="" class="mi-ac-thumb" />
                        {/if}
                        <span class="mi-ac-name">{mi.name}</span>
                        <span class="mi-ac-meta">{mi.sku ?? ''} · {$moneyDisplay.format(mi.base_price)}</span>
                      </button>
                    </li>
                  {/each}
                </ul>
              {:else if menuSearch.length > 0}
                <div class="mi-no-results">No menu items found for "{menuSearch}"</div>
              {/if}
            {/if}
          </div>
        {:else}
          <div class="field">
            <label for="ci-catalog-item">Catalog Item</label>
            {#if selectedCatalogItem}
              <div class="selected-mi">
                <div class="mi-info">
                  <span class="mi-name">{selectedCatalogItem.name}</span>
                  <span class="mi-sku">{selectedCatalogItem.item_type} · {selectedCatalogItem.usage_unit ?? selectedCatalogItem.purchase_unit ?? ''}</span>
                </div>
                <button type="button" class="mi-clear" on:click={clearCatalogItemPick} title="Change item">&times;</button>
              </div>
            {:else}
              <div class="mi-search-wrap">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
                <input id="ci-catalog-item" type="text" bind:value={catalogSearch} on:input={() => { selectedCatalogItem = null; createForm.catalog_item_id = ''; }} placeholder="Search catalog items..." autocomplete="off" />
              </div>
              {#if filteredCatalogItems.length > 0}
                <ul class="mi-autocomplete">
                  {#each filteredCatalogItems.slice(0, 8) as ci (ci.id)}
                    <li>
                      <button type="button" on:click={() => pickCatalogItem(ci)}>
                        <span class="mi-ac-name">{ci.name}</span>
                        <span class="mi-ac-meta">{ci.item_type} · {ci.usage_unit ?? ''}</span>
                      </button>
                    </li>
                  {/each}
                </ul>
              {:else if catalogSearch.length > 0}
                <div class="mi-no-results">No catalog items found for "{catalogSearch}"</div>
              {/if}
            {/if}
          </div>
        {/if}

        <div class="input-group">
          <div class="field">
            <label for="ci-qty">Initial Qty</label>
            <input id="ci-qty" type="number" step="0.001" min="0" bind:value={createForm.quantity} />
          </div>
          <div class="field">
            <label for="ci-unit">Unit</label>
            <select id="ci-unit" bind:value={createForm.unit}>
              <option>pcs</option><option>kg</option><option>g</option><option>litre</option><option>ml</option><option>box</option>
            </select>
          </div>
        </div>
        <div class="input-group">
          <div class="field">
            <label for="ci-thresh">Low Stock Threshold</label>
            <input id="ci-thresh" type="number" step="0.001" min="0" bind:value={createForm.low_stock_threshold} />
          </div>
          <div class="field">
            <label for="ci-reorder">Reorder Point</label>
            <input id="ci-reorder" type="number" step="0.001" min="0" bind:value={createForm.reorder_point} />
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn-soft" on:click={() => (showCreateModal = false)}>Cancel</button>
          <button type="submit" class="btn-primary" disabled={creating || !hasSelection}>
            {creating ? 'Creating...' : 'Create'}
          </button>
        </div>
      </form>
    </div>
  </div>
{/if}

<style>
  /* ═══════════════════════════════════════════════════════
     HERO
     ═══════════════════════════════════════════════════════ */
  .inv-hero {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: var(--space-xl);
    background: linear-gradient(135deg, var(--color-nav-slate) 0%, #1e293b 100%);
    color: var(--color-text-inverse);
    border: none;
    padding: var(--space-xl) var(--space-2xl);
    border-radius: 24px;
    box-shadow: 0 8px 32px rgba(15, 23, 42, 0.18);
    margin-bottom: var(--space-lg);
  }
  .inv-hero .kicker { color: rgba(255, 255, 255, 0.5); }
  .hero-title {
    font-size: clamp(28px, 3vw, 38px);
    font-weight: 900;
    margin: var(--space-xs) 0;
    letter-spacing: -1.5px;
    color: var(--color-text-inverse);
  }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.5; font-weight: 600; }
  .hero-stats { display: flex; align-items: center; gap: 28px; }
  .stat-block { text-align: center; }
  .stat-num { display: block; font-size: 28px; font-weight: 900; line-height: 1.2; }
  .stat-lbl {
    font-size: var(--text-xs); font-weight: 700; text-transform: uppercase;
    letter-spacing: 1px; opacity: 0.5; margin-top: 2px;
  }
  .stat-sep { width: 1px; height: 36px; background: rgba(255, 255, 255, 0.12); }
  .text-warn { color: var(--color-warning-fg); }
  .text-danger { color: var(--color-error-fg); }
  .text-info { color: var(--color-info-fg); }

  /* ═══════════════════════════════════════════════════════
     ALERT BANNER
     ═══════════════════════════════════════════════════════ */
  .alert-banner {
    display: flex;
    align-items: center;
    gap: var(--space-sm);
    flex-wrap: wrap;
    padding: 12px var(--space-md);
    margin-bottom: var(--space-lg);
    background: var(--color-warning-bg);
    border: 1px solid rgba(249, 115, 22, 0.3);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-ink);
  }
  .alert-banner svg { color: var(--color-warning-fg); flex-shrink: 0; }
  .alert-actions { display: flex; gap: 6px; flex-wrap: wrap; margin-left: auto; }
  .alert-chip {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 4px 10px; background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand); border-radius: 999px;
    font-size: var(--text-xs); font-weight: 800;
  }
  .chip-dismiss {
    background: none; border: none; cursor: pointer;
    font-size: 1rem; line-height: 1; color: var(--color-text-pebble);
  }

  /* ═══════════════════════════════════════════════════════
     TOOLBAR
     ═══════════════════════════════════════════════════════ */
  .toolbar-row {
    display: flex; gap: 12px; align-items: center; flex-wrap: wrap;
    margin-bottom: var(--space-lg);
  }
  .filter-tabs {
    display: flex; gap: var(--space-xs);
    border-bottom: 2px solid rgba(26, 26, 26, 0.06);
  }
  .filter-tabs button {
    padding: 10px 20px; border: none; background: none;
    font-size: var(--text-sm); font-weight: 700; font-family: inherit;
    color: rgba(26, 26, 26, 0.45); cursor: pointer;
    border-bottom: 2px solid transparent; margin-bottom: -2px;
    transition: all 0.2s; min-height: 44px;
  }
  .filter-tabs button:hover { color: var(--color-text-ink); }
  .filter-tabs button.active {
    color: var(--color-brand-persimmon);
    border-bottom-color: var(--color-brand-persimmon);
  }
  .toolbar-actions {
    display: flex; align-items: center; gap: 10px;
    flex-shrink: 0; flex-wrap: wrap; margin-left: auto;
  }
  .search-box {
    flex: 0 1 auto; display: flex; align-items: center; gap: 10px;
    padding: 10px var(--space-md); min-width: 200px;
  }
  .search-box svg { color: var(--color-text-pebble); flex-shrink: 0; }
  .search-box input {
    border: none; background: transparent; font-family: inherit;
    font-size: var(--text-sm); font-weight: 600; color: var(--color-text-ink);
    outline: none; flex: 1; min-height: 28px;
  }
  .search-box input::placeholder { color: var(--color-text-pebble); font-weight: 500; }

  /* ═══════════════════════════════════════════════════════
     HUB (dashboard-style nav cards)
     ═══════════════════════════════════════════════════════ */
  .inv-hub-section { margin-bottom: var(--space-xl); }
  .inv-section-header {
    display: flex; align-items: center; gap: 10px; margin-bottom: 14px;
  }
  .inv-section-accent { width: 4px; height: 20px; border-radius: 999px; flex-shrink: 0; }
  .inv-section-title {
    font-size: var(--text-sm); font-weight: 900; text-transform: uppercase; letter-spacing: 0.08em;
    color: var(--color-nav-slate-deep); margin: 0;
  }
  .inv-section-count { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); margin-left: auto; }

  .card-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: var(--space-sm);
  }

  .nav-card {
    display: flex; align-items: center; gap: 14px;
    padding: var(--space-md);
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md); cursor: pointer;
    font-family: inherit; text-align: left;
    transition: transform 0.15s, box-shadow 0.15s, border-color 0.15s;
    position: relative; overflow: hidden; min-height: 44px;
  }
  .nav-card:hover:not(:disabled) {
    transform: translateY(-2px);
    box-shadow: var(--shadow-organic);
    border-color: var(--color-brand-persimmon);
  }
  .nav-icon {
    width: 44px; height: 44px; border-radius: 13px;
    background: color-mix(in srgb, var(--c) 12%, transparent);
    color: var(--c);
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; transition: background 0.15s;
  }
  .nav-card:hover .nav-icon { background: color-mix(in srgb, var(--c) 18%, transparent); }
  .nav-text { flex: 1; min-width: 0; }
  .nav-label {
    display: block; font-size: var(--text-sm); font-weight: 800; color: var(--color-nav-slate-deep);
    margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  }
  .nav-sub {
    display: block; font-size: var(--text-xs); font-weight: 500; color: var(--color-text-pebble);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  }
  .nav-arrow { color: var(--color-stroke-sand); flex-shrink: 0; transition: color 0.15s, transform 0.15s; }
  .nav-card:hover .nav-arrow { color: var(--color-text-pebble); transform: translateX(2px); }

  /* ═══════════════════════════════════════════════════════
     STOCK LIST HEADER
     ═══════════════════════════════════════════════════════ */
  .inv-stock-label {
    display: flex; align-items: center; gap: 10px; margin-bottom: 14px; flex-wrap: wrap;
  }
  .inv-stock-accent {
    width: 4px; height: 18px; border-radius: 999px; background: var(--color-status-jade); flex-shrink: 0;
  }
  .inv-stock-title {
    font-size: var(--text-sm); font-weight: 900; text-transform: uppercase; letter-spacing: 0.08em;
    color: var(--color-nav-slate-deep); margin: 0;
  }
  .inv-stock-meta { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); margin-left: auto; }

  .inv-data-mobile { display: none; }

  /* ═══════════════════════════════════════════════════════
     BUTTONS (scoped — matching system patterns)
     ═══════════════════════════════════════════════════════ */
  .btn-primary, .btn-outline, .btn-soft {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px 24px; border-radius: 14px; border: 2px solid transparent;
    font-family: inherit; font-size: var(--text-sm); font-weight: 800;
    cursor: pointer; transition: all 0.2s ease; min-height: 44px; white-space: nowrap;
  }
  .btn-primary {
    background: var(--color-brand-persimmon); color: var(--color-text-inverse);
    border-color: var(--color-brand-persimmon);
  }
  .btn-primary:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 8px 24px rgba(227,66,52,0.35); }
  .btn-primary:disabled { opacity: 0.45; pointer-events: none; }
  .btn-outline {
    background: transparent; border-color: var(--color-stroke-sand); color: var(--color-text-ink);
  }
  .btn-outline:hover:not(:disabled) {
    border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon);
    background: rgba(227,66,52,0.04);
  }
  .btn-outline:disabled { opacity: 0.45; pointer-events: none; }
  .btn-soft {
    background: var(--color-field-mist); color: var(--color-text-ink); border-color: transparent;
  }
  .btn-soft:hover { background: var(--color-stroke-sand); }
  .btn--sm { padding: 8px 16px; font-size: var(--text-xs); min-height: 36px; }

  /* ═══════════════════════════════════════════════════════
     TABLE
     ═══════════════════════════════════════════════════════ */
  .table-wrap {
    overflow-x: auto;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
  }
  .inv-data-desktop.table-wrap {
    padding: 0;
  }
  .inv-table {
    width: 100%;
    border-collapse: collapse;
    font-size: var(--text-sm);
    min-width: 920px;
  }
  .inv-table th {
    text-align: left;
    padding: 12px var(--space-md);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.4);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  .inv-table td {
    padding: 12px var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.04);
    vertical-align: middle;
  }
  .inv-table tbody tr:last-child td { border-bottom: none; }
  .item-row { cursor: pointer; transition: background 0.12s; }
  .item-row:hover { background: var(--color-field-mist); }
  .item-row:focus-within { background: var(--color-field-mist); }

  .td-name { display: flex; align-items: center; gap: 10px; font-weight: 700; flex-wrap: wrap; }
  .item-thumb { width: 36px; height: 36px; border-radius: 12px; object-fit: cover; flex-shrink: 0; border: 1px solid var(--color-stroke-sand); }
  .item-thumb-placeholder {
    width: 36px; height: 36px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--color-field-mist); color: var(--color-text-pebble);
    border: 1px dashed var(--color-stroke-sand);
  }
  .td-source-badge {
    font-size: 9px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em;
    padding: 2px 6px; border-radius: 5px;
    background: #ede9fe; color: #7c3aed;
  }
  .td-mono { font-family: monospace; font-size: var(--text-xs); color: var(--color-text-pebble); }
  .td-qty {
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.01em;
  }
  .td-qty.critical { color: var(--color-error-fg); }
  .td-qty.warn { color: var(--color-warning-fg); }
  .td-date { font-size: var(--text-xs); color: var(--color-text-pebble); white-space: nowrap; }

  .status-badge {
    display: inline-flex; align-items: center; padding: 5px 14px;
    border-radius: 999px; font-size: 11px; font-weight: 900;
    text-transform: uppercase; letter-spacing: 0.04em; line-height: 1;
    border: 1px solid transparent;
  }
  .badge-success {
    background: color-mix(in srgb, var(--color-success-bg) 86%, white 14%);
    color: var(--color-success-fg);
    border-color: color-mix(in srgb, var(--color-success-fg) 25%, transparent);
  }
  .badge-warning {
    background: color-mix(in srgb, var(--color-warning-bg) 86%, white 14%);
    color: var(--color-warning-fg);
    border-color: color-mix(in srgb, var(--color-warning-fg) 25%, transparent);
  }
  .badge-danger {
    background: color-mix(in srgb, var(--color-error-bg) 86%, white 14%);
    color: var(--color-error-fg);
    border-color: color-mix(in srgb, var(--color-error-fg) 25%, transparent);
  }

  /* ═══════════════════════════════════════════════════════
     MOBILE / TABLET CARDS
     ═══════════════════════════════════════════════════════ */
  .inv-m-card {
    display: flex; flex-direction: column;
    padding: 0;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
    transition: transform 0.15s, box-shadow 0.15s, border-color 0.15s;
    overflow: hidden;
  }
  .inv-m-card:hover,
  .inv-m-card:focus-within {
    border-color: var(--color-brand-persimmon);
    box-shadow: var(--shadow-organic);
  }
  .inv-m-card-main {
    display: flex; flex-direction: column; gap: 12px;
    padding: var(--space-md) var(--space-lg);
    text-decoration: none; color: inherit;
    outline: none;
    border-radius: var(--radius-bento-md) var(--radius-bento-md) 0 0;
  }
  .inv-m-card-main:focus-visible {
    box-shadow: inset 0 0 0 2px rgba(227, 66, 52, 0.35);
  }
  .inv-m-card-top {
    display: flex; align-items: flex-start; gap: 12px;
  }
  .inv-m-thumb {
    width: 48px; height: 48px; border-radius: 14px; object-fit: cover; flex-shrink: 0;
    border: 1px solid var(--color-stroke-sand);
  }
  .inv-m-thumb--placeholder {
    display: flex; align-items: center; justify-content: center;
    background: linear-gradient(145deg, var(--color-field-mist), var(--color-surface-pure));
    color: var(--color-text-pebble);
  }
  .inv-m-titles { flex: 1; min-width: 0; }
  .inv-m-name {
    display: block; font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink);
    letter-spacing: -0.02em; line-height: 1.25;
  }
  .inv-m-sku {
    display: block; font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble);
    font-family: ui-monospace, monospace; margin-top: 2px;
  }
  .inv-m-metrics {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 12px;
  }
  .inv-m-metric { display: flex; flex-direction: column; gap: 2px; }
  .inv-m-metric--wide { grid-column: 1 / -1; }
  .inv-m-lbl {
    font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .inv-m-val {
    font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink);
    font-variant-numeric: tabular-nums;
  }
  .inv-m-val--muted { font-weight: 700; font-size: var(--text-sm); color: var(--color-text-pebble); }
  .inv-m-val.critical { color: var(--color-error-fg); }
  .inv-m-val.warn { color: var(--color-warning-fg); }
  .inv-m-unit { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }
  .inv-m-source {
    font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em;
    align-self: flex-start; padding: 4px 10px; border-radius: 8px;
    background: #ede9fe; color: #7c3aed;
  }
  /* ═══════════════════════════════════════════════════════
     PAGINATION
     ═══════════════════════════════════════════════════════ */
  .pagination-row {
    display: flex; align-items: center; justify-content: center;
    gap: var(--space-md); margin-top: var(--space-lg); padding: var(--space-sm) 0;
  }
  .pg-info { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 700; }

  /* ═══════════════════════════════════════════════════════
     EMPTY STATE
     ═══════════════════════════════════════════════════════ */
  .items-empty {
    text-align: center; padding: 60px var(--space-2xl);
  }
  .items-empty h3 { font-size: 22px; font-weight: 900; margin: var(--space-md) 0 var(--space-sm); }
  .items-empty p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }

  /* ═══════════════════════════════════════════════════════
     MODAL
     ═══════════════════════════════════════════════════════ */
  .modal-overlay {
    position: fixed; inset: 0; background: rgba(15, 23, 42, 0.6);
    backdrop-filter: blur(12px); display: flex; align-items: center;
    justify-content: center; z-index: 1000; padding: 20px;
  }
  .modal-card {
    width: 100%; max-width: 520px;
    box-shadow: 0 32px 80px rgba(0,0,0,0.18); padding: var(--space-xl);
  }
  .modal-header {
    display: flex; justify-content: space-between; align-items: center;
    margin-bottom: var(--space-lg);
  }
  .modal-header h2 { margin: 0; font-size: var(--text-xl); font-weight: 900; letter-spacing: -0.5px; }
  .modal-close {
    background: var(--color-field-mist); border: none; width: 40px; height: 40px;
    border-radius: 12px; font-size: var(--text-lg); cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-family: inherit; color: var(--color-text-ink); transition: all 0.15s;
  }
  .modal-close:hover { background: var(--color-error-bg); color: var(--color-error-fg); }
  .modal-form { margin-bottom: var(--space-lg); }
  .modal-footer { display: flex; justify-content: flex-end; gap: 10px; }

  .source-tabs { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
  .source-tab {
    display: flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px; border-radius: 12px; border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure); cursor: pointer;
    font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    color: var(--color-text-pebble); transition: all 0.15s;
  }
  .source-tab:hover { border-color: var(--color-brand-persimmon); color: var(--color-text-ink); }
  .source-tab--active { border-color: var(--color-brand-persimmon); background: rgba(227,66,52,0.06); color: var(--color-text-ink); font-weight: 800; }
  .source-tab .src-ico {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    opacity: 0.85;
  }
  .source-tab--active .src-ico :global(svg) {
    color: var(--color-brand-persimmon);
  }

  .alert-error {
    background: var(--color-error-bg); border: 1px solid #fecaca;
    color: var(--color-error-fg); padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm); font-size: var(--text-sm); font-weight: 700;
  }

  .page-form { display: flex; flex-direction: column; gap: var(--space-lg); }
  .field { display: flex; flex-direction: column; gap: 6px; }
  .field label {
    font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble);
    text-transform: uppercase; letter-spacing: 0.06em;
  }
  .field input, .field select {
    background: var(--color-field-mist); border: 2px solid transparent;
    padding: 14px 18px; border-radius: 16px; font-family: inherit;
    font-size: var(--text-base); font-weight: 700; color: var(--color-text-ink);
    outline: none; transition: border-color 0.15s, background 0.15s;
    min-height: 48px; width: 100%; box-sizing: border-box;
  }
  .field input:focus, .field select:focus {
    border-color: var(--color-brand-persimmon); background: var(--color-surface-pure);
  }
  .input-group { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-md); }

  /* ── Menu item picker ── */
  .mi-search-wrap {
    display: flex; align-items: center; gap: 10px;
    background: var(--color-field-mist); border: 2px solid transparent;
    border-radius: 16px; padding: 12px 18px;
    transition: border-color 0.15s, background 0.15s;
  }
  .mi-search-wrap:focus-within {
    border-color: var(--color-brand-persimmon); background: var(--color-surface-pure);
  }
  .mi-search-wrap svg { color: var(--color-text-pebble); flex-shrink: 0; }
  .mi-search-wrap input {
    border: none; background: none; outline: none; width: 100%;
    font-family: inherit; font-size: var(--text-base); font-weight: 700;
    color: var(--color-text-ink);
  }
  .mi-search-wrap input::placeholder { color: var(--color-text-pebble); font-weight: 500; }

  .mi-autocomplete {
    list-style: none; margin: var(--space-xs) 0 0; padding: 0;
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm); max-height: 240px; overflow-y: auto;
    box-shadow: var(--shadow-organic);
  }
  .mi-autocomplete li button {
    width: 100%; text-align: left; display: flex; align-items: center; gap: 10px;
    padding: 10px var(--space-md); border: none; background: none;
    cursor: pointer; transition: background 0.12s; font-family: inherit;
  }
  .mi-autocomplete li button:hover { background: var(--color-field-mist); }
  .mi-ac-thumb {
    width: 32px; height: 32px; border-radius: 8px; object-fit: cover; flex-shrink: 0;
    border: 1px solid var(--color-stroke-sand);
  }
  .mi-ac-name { font-weight: 700; font-size: var(--text-sm); color: var(--color-text-ink); flex: 1; }
  .mi-ac-meta { font-size: var(--text-xs); color: var(--color-text-pebble); white-space: nowrap; }
  .mi-no-results {
    padding: var(--space-md); font-size: var(--text-sm);
    color: var(--color-text-pebble); font-weight: 600; text-align: center;
  }

  .selected-mi {
    display: flex; align-items: center; gap: var(--space-md);
    padding: 12px var(--space-md); background: var(--color-primary-50);
    border: 1px solid var(--color-primary-200); border-radius: var(--radius-bento-sm);
  }
  .mi-thumb {
    width: 40px; height: 40px; border-radius: 10px; object-fit: cover; flex-shrink: 0;
    border: 1px solid var(--color-stroke-sand);
  }
  .mi-info { flex: 1; min-width: 0; }
  .mi-name { display: block; font-weight: 800; font-size: var(--text-base); color: var(--color-text-ink); }
  .mi-sku { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; }
  .mi-clear {
    background: var(--color-field-mist); border: none; width: 32px; height: 32px;
    border-radius: 10px; font-size: var(--text-lg); cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    color: var(--color-text-pebble); transition: all 0.15s; flex-shrink: 0;
  }
  .mi-clear:hover { background: var(--color-error-bg); color: var(--color-error-fg); }

  /* ═══════════════════════════════════════════════════════
     SKELETON
     ═══════════════════════════════════════════════════════ */
  .sk-root { padding: var(--space-md) 0; }
  .sk {
    background: var(--color-field-mist); border-radius: var(--radius-bento-sm);
    animation: sk-shimmer 1.8s ease-in-out infinite;
  }
  .sk-card { border-radius: var(--radius-bento-md); }
  @keyframes sk-shimmer { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

  /* ═══════════════════════════════════════════════════════
     RESPONSIVE
     ═══════════════════════════════════════════════════════ */
  @media (max-width: 1100px) {
    .hero-stats { gap: var(--space-md); }
    .card-grid { grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); }
  }
  @media (max-width: 900px) {
    .inv-data-desktop { display: none; }
    .inv-data-mobile { display: grid; gap: 12px; }
  }
  @media (max-width: 768px) {
    .inv-hero { padding: var(--space-lg); flex-direction: column; align-items: flex-start; }
    .hero-stats { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; width: 100%; }
    .stat-sep { display: none; }
    .toolbar-row { flex-direction: column; align-items: stretch; }
    .toolbar-actions { flex-wrap: wrap; justify-content: flex-start; margin-left: 0; width: 100%; }
    .filter-tabs { flex-wrap: wrap; border-bottom: none; gap: 8px; }
    .filter-tabs button {
      border-bottom: none; margin-bottom: 0;
      border-radius: 999px; padding: 10px 16px;
      background: var(--color-field-mist);
      border: 1px solid transparent;
    }
    .filter-tabs button.active {
      background: rgba(227, 66, 52, 0.1);
      border-color: var(--color-brand-persimmon);
    }
    .card-grid { grid-template-columns: 1fr 1fr; gap: var(--space-sm); }
    .nav-card { padding: 14px; flex-wrap: wrap; }
    .nav-sub {
      white-space: normal; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2;
      -webkit-box-orient: vertical; overflow: hidden;
    }
    .input-group { grid-template-columns: 1fr; }
  }
  @media (max-width: 480px) {
    .card-grid { grid-template-columns: 1fr; }
  }
</style>
