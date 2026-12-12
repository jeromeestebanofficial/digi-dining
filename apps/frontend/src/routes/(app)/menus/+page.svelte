<script lang="ts">
  import { fade, fly, scale } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { menuService, type MenuCategory, type MenuItem } from '$lib/services/menu.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { currentUser, userCan } from '$lib/stores/auth.store';
  import { PERMISSIONS } from '$lib/config/permissions.config';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import { resolveMenuImageUrl } from '$lib/utils/menu-image';
  import FieldHint from '$lib/components/FieldHint.svelte';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';

  // ── State ─────────────────────────────────────────────────────────────
  let categories: MenuCategory[] = [];
  let items: MenuItem[] = [];
  let activeCategoryId: string | null = null;
  let searchQuery = '';
  let isLoading = true;
  let selectedItems: Set<string> = new Set();

  // ── Modal State ───────────────────────────────────────────────────────
  let showCategoryModal = false;
  let showDeleteModal = false;
  let deleteTarget: { type: 'item' | 'category'; id: string; name: string } | null = null;
  let editingCategory: MenuCategory | null = null;

  // ── Category Form ─────────────────────────────────────────────────────
  let catForm = { name: '', description: '', is_active: true, image_path: null as string | null };
  let catSaving = false;
  const DEFAULT_CATEGORY_IMAGE =
    'https://images.unsplash.com/photo-1504674900247-0877df9cc836?w=400&q=80';

  function categoryImageSrc(path: string | null | undefined): string | null {
    return resolveMenuImageUrl(path);
  }

  // ── Toast ─────────────────────────────────────────────────────────────
  let toast: { msg: string; type: 'success' | 'error' } | null = null;
  let toastTimer: ReturnType<typeof setTimeout>;

  function showToast(msg: string, type: 'success' | 'error' = 'success') {
    clearTimeout(toastTimer);
    toast = { msg, type };
    toastTimer = setTimeout(() => (toast = null), 3000);
  }

  // ── Load ──────────────────────────────────────────────────────────────
  async function loadAll() {
    const branchId = $activeBranch?.id;
    if (!branchId) {
      categories = [];
      items = [];
      activeCategoryId = null;
      isLoading = false;
      return;
    }
    isLoading = true;
    try {
      // Single API call: categories + their items in one response.
      const catRes = await menuService.getCategories(branchId, true);
      categories = catRes.data;
      // Flatten items from all categories into the items array.
      items = categories.flatMap((c) => c.items ?? []);
      if (!activeCategoryId && categories.length) {
        activeCategoryId = categories[0].id;
      }
      if (activeCategoryId && !categories.some((c) => c.id === activeCategoryId)) {
        activeCategoryId = categories[0]?.id ?? null;
      }
    } catch {
      showToast('Failed to load menu data', 'error');
    } finally {
      isLoading = false;
    }
  }

  $: {
    $activeBranch?.id;
    void loadAll();
  }

  function closeCategoryModal() {
    showCategoryModal = false;
  }

  // ── Computed ──────────────────────────────────────────────────────────
  $: filteredItems = items.filter(item => {
    const matchCat = !activeCategoryId || item.category_id === activeCategoryId;
    const matchSearch = !searchQuery ||
      item.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
      (item.sku?.toLowerCase().includes(searchQuery.toLowerCase()) ?? false);
    return matchCat && matchSearch;
  });
  $: canMenuCreate = $currentUser != null && userCan(PERMISSIONS.MENU_CREATE);
  $: canMenuUpdate = $currentUser != null && userCan(PERMISSIONS.MENU_UPDATE);
  $: canMenuDelete = $currentUser != null && userCan(PERMISSIONS.MENU_DELETE);

  $: activeCategory = categories.find(c => c.id === activeCategoryId);
  $: totalActive = items.filter(i => i.is_active).length;
  $: totalOos = items.filter(i => i.is_out_of_stock).length;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  function itemsInCategory(catId: string) {
    return items.filter(i => i.category_id === catId).length;
  }

  // ── Category CRUD ─────────────────────────────────────────────────────
  function openAddCategory() {
    editingCategory = null;
    catForm = { name: '', description: '', is_active: true, image_path: null };
    showCategoryModal = true;
  }

  function openEditCategory(cat: MenuCategory) {
    editingCategory = cat;
    catForm = {
      name: cat.name,
      description: cat.description ?? '',
      is_active: cat.is_active,
      image_path: cat.image_path,
    };
    showCategoryModal = true;
  }

  async function saveCategory() {
    if (!catForm.name.trim()) return;
    const branchId = $activeBranch?.id ?? '';
    if (!branchId) {
      showToast('Select a branch first', 'error');
      return;
    }
    catSaving = true;
    try {
      let imagePath: string | null = catForm.image_path;
      if (!editingCategory && !imagePath) {
        imagePath = DEFAULT_CATEGORY_IMAGE;
      }
      const base = {
        name: catForm.name.trim(),
        description: catForm.description.trim() || undefined,
        is_active: catForm.is_active,
      };
      if (editingCategory) {
        const res = await menuService.updateCategory(editingCategory.id, {
          ...base,
          image_path: imagePath,
        });
        categories = categories.map(c => c.id === editingCategory!.id ? res.data : c);
        showToast('Category updated');
      } else {
        const res = await menuService.createCategory({
          branch_id: branchId,
          ...base,
          image_path: imagePath!,
        });
        categories = [...categories, res.data];
        activeCategoryId = res.data.id;
        showToast('Category created');
      }
      showCategoryModal = false;
    } catch {
      showToast('Failed to save category', 'error');
    } finally {
      catSaving = false;
    }
  }

  // ── Item CRUD ─────────────────────────────────────────────────────────
  async function toggleItemStatus(item: MenuItem, field: 'is_active' | 'is_out_of_stock') {
    try {
      const res = await menuService.toggleItem(item.id, field);
      items = items.map(i => i.id === item.id ? res.data : i);
      const label = field === 'is_active' ? 'Status' : 'Stock';
      showToast(`${label} updated`);
    } catch {
      showToast('Failed to update item', 'error');
    }
  }

  function confirmDelete(type: 'item' | 'category', id: string, name: string) {
    deleteTarget = { type, id, name };
    showDeleteModal = true;
  }

  async function executeDelete() {
    if (!deleteTarget) return;
    try {
      if (deleteTarget.type === 'item') {
        await menuService.deleteItem(deleteTarget.id);
        items = items.filter(i => i.id !== deleteTarget!.id);
        showToast('Item deleted');
      } else {
        await menuService.deleteCategory(deleteTarget.id);
        categories = categories.filter(c => c.id !== deleteTarget!.id);
        items = items.filter(i => i.category_id !== deleteTarget!.id);
        if (activeCategoryId === deleteTarget.id) {
          activeCategoryId = categories[0]?.id ?? null;
        }
        showToast('Category deleted');
      }
    } catch {
      showToast('Failed to delete', 'error');
    }
    showDeleteModal = false;
    deleteTarget = null;
  }

  // ── Bulk ──────────────────────────────────────────────────────────────
  function toggleSelect(id: string) {
    if (selectedItems.has(id)) selectedItems.delete(id);
    else selectedItems.add(id);
    selectedItems = new Set(selectedItems);
  }

  async function bulkEnable() {
    if (!selectedItems.size) return;
    const count = selectedItems.size;
    try {
      await menuService.bulkToggle([...selectedItems], 'is_active', true);
      items = items.map(i => selectedItems.has(i.id) ? { ...i, is_active: true } : i);
      selectedItems = new Set();
      showToast(`${count} items enabled`);
    } catch {
      showToast('Bulk update failed', 'error');
    }
  }

  async function bulkDisable() {
    if (!selectedItems.size) return;
    const count = selectedItems.size;
    try {
      await menuService.bulkToggle([...selectedItems], 'is_active', false);
      items = items.map(i => selectedItems.has(i.id) ? { ...i, is_active: false } : i);
      selectedItems = new Set();
      showToast(`${count} items disabled`);
    } catch {
      showToast('Bulk update failed', 'error');
    }
  }

</script>

<!-- ── Toast ── -->
{#if toast}
  <div class="dd-toast {toast.type}" in:fly={{ y: 20, duration: 300 }} out:fade>
    {#if toast.type === 'success'}
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 6L9 17l-5-5"/></svg>
    {:else}
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
    {/if}
    {toast.msg}
  </div>
{/if}

<div class="page-viewport app-page-shell">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="page-scroll-area">
    <div class="menu-canvas">

      <!-- ── Hero Header ── -->
      <section class="menu-hero bento-item" in:fly={{ y: 20, duration: 500 }}>
        <div class="hero-left">
          <span class="kicker">Menu Management</span>
          <div class="hero-title-row">
            <h1 class="hero-title">Menu Catalog</h1>
            <FieldHint
              text="Categories group items for the guest menu and POS. Pick a category on the left to filter. Use checkboxes to select several items for bulk on/off."
            />
          </div>
          <p class="hero-sub">Manage categories, dishes, and what guests can order for this branch.</p>
        </div>
        <div class="hero-stats">
          <div class="stat-block">
            <span class="stat-num">{categories.length}</span>
            <span class="stat-lbl">Categories</span>
          </div>
          <div class="stat-sep"></div>
          <div class="stat-block">
            <span class="stat-num">{items.length}</span>
            <span class="stat-lbl">Total Menus</span>
          </div>
          <div class="stat-sep"></div>
          <div class="stat-block">
            <span class="stat-num text-success">{totalActive}</span>
            <span class="stat-lbl">Active</span>
          </div>
          <div class="stat-sep"></div>
          <div class="stat-block">
            <span class="stat-num text-warn">{totalOos}</span>
            <span class="stat-lbl">Out of Stock</span>
          </div>
        </div>
      </section>

      <!-- ── Toolbar ── -->
      <section class="toolbar-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
        <div class="search-box bento-item">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="text" placeholder="Search by item name or SKU…" bind:value={searchQuery} />
        </div>
        <div class="toolbar-actions">
          {#if canMenuUpdate && selectedItems.size > 0}
            <div class="toolbar-bulk bento-item" role="group" aria-label="Bulk actions">
              <span class="sel-count">{selectedItems.size} selected</span>
              <button type="button" class="btn-soft" on:click={bulkEnable}>Turn on</button>
              <button type="button" class="btn-soft" on:click={bulkDisable}>Turn off</button>
              <button type="button" class="btn-text" on:click={() => selectedItems = new Set()}>Clear</button>
            </div>
          {/if}
          <div class="toolbar-main-actions">
            {#if canMenuCreate}
              <button class="btn-outline" type="button" disabled={!$activeBranch} on:click={openAddCategory}>+ Category</button>
              <button class="btn-primary" type="button" disabled={!$activeBranch} on:click={() => goto('/menus/create')}>+ Add item</button>
            {/if}
          </div>
        </div>
      </section>

      <!-- ── Main Layout ── -->
      <div class="menu-layout" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        <aside class="cat-panel bento-item">
          <div class="cat-panel-header">
            <span class="section-label">Categories</span>
            <FieldHint text="Each category can have a photo for the guest ordering page. Items belong to one category. Use the pencil to edit or trash to delete (deleting removes its items)." />
          </div>

          {#if !$activeBranch}
            <div class="cat-empty">
              <p>Select a branch in the header to manage menus.</p>
            </div>
          {:else if isLoading}
            {#each [1,2,3] as _}
              <div class="cat-skeleton"></div>
            {/each}
          {:else}
            <div class="cat-list">
              {#if canMenuCreate}
                <button class="cat-item cat-item-create" on:click={openAddCategory}>
                  <span class="cat-create-plus">+</span>
                  <span class="cat-create-label">Create Category</span>
                </button>
              {/if}

              <button
                class="cat-item"
                class:active={activeCategoryId === null}
                on:click={() => activeCategoryId = null}
              >
                <span class="cat-thumb-wrap cat-thumb-all">
                  <span class="cat-thumb-all-text">ALL</span>
                </span>
                <span class="cat-name cat-name-top">All Items</span>
                <span class="cat-badge">{items.length}</span>
              </button>

              {#each categories as cat (cat.id)}
                <div class="cat-item-wrap">
                  <button
                    class="cat-item"
                    class:active={activeCategoryId === cat.id}
                    class:inactive={!cat.is_active}
                    on:click={() => activeCategoryId = cat.id}
                  >
                    {#if categoryImageSrc(cat.image_path)}
                      <span class="cat-thumb-wrap">
                        <img class="cat-thumb" src={categoryImageSrc(cat.image_path)!} alt="" loading="lazy" decoding="async" />
                      </span>
                    {:else}
                      <span class="cat-thumb-wrap cat-thumb-fallback">
                        <span class="cat-dot" class:off={!cat.is_active}></span>
                      </span>
                    {/if}
                    <span class="cat-name cat-name-top">{cat.name}</span>
                    <span class="cat-badge">{itemsInCategory(cat.id)}</span>
                  </button>
                  {#if canMenuUpdate || canMenuDelete}
                    <div class="cat-actions">
                      {#if canMenuUpdate}
                        <button class="icon-action" title="Edit" on:click={() => openEditCategory(cat)}>
                          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        </button>
                      {/if}
                      {#if canMenuDelete}
                        <button class="icon-action danger" title="Delete" on:click={() => confirmDelete('category', cat.id, cat.name)}>
                          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6"/><path d="M10 11v6M14 11v6"/></svg>
                        </button>
                      {/if}
                    </div>
                  {/if}
                </div>
              {/each}
            </div>
          {/if}
        </aside>

        <section class="items-area">
          {#if isLoading}
            <div class="items-grid">
              {#each [1,2,3,4,5,6] as _}
                <div class="item-skeleton bento-item"></div>
              {/each}
            </div>
          {:else if filteredItems.length === 0}
            <div class="items-empty bento-item">
              <div class="empty-icon" aria-hidden="true"><AppStrokeIcon name="shopping-bag" size={52} strokeWidth={1.5} /></div>
              <h3>No items found</h3>
              <p>{searchQuery ? 'Try a different search term.' : 'Add your first menu item to get started.'}</p>
              {#if !searchQuery && canMenuCreate}
                <button class="btn-primary" on:click={() => goto('/menus/create')}>+ Add Item</button>
              {/if}
            </div>
          {:else}
            <div class="items-grid">
              {#each filteredItems as item (item.id)}
                <div
                  class="item-card bento-item"
                  class:selected={selectedItems.has(item.id)}
                  class:inactive-card={!item.is_active}
                  in:scale={{ duration: 250, start: 0.95 }}
                >
                  <!-- Select checkbox -->
                  {#if canMenuUpdate}
                    <button
                      class="card-select"
                      class:checked={selectedItems.has(item.id)}
                      on:click={() => toggleSelect(item.id)}
                      title="Select"
                    >
                      {#if selectedItems.has(item.id)}
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 6L9 17l-5-5"/></svg>
                      {/if}
                    </button>
                  {/if}

                  <!-- Image -->
                  <div class="card-img">
                    {#if item.image_path}
                      <img src={item.image_path} alt={item.name} />
                    {:else}
                      <div class="img-placeholder">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                      </div>
                    {/if}

                    <!-- Status badges overlay -->
                    <div class="card-badges">
                      {#if item.is_out_of_stock}
                        <span class="item-badge oos">OOS</span>
                      {/if}
                      {#if !item.is_active}
                        <span class="item-badge hidden">Hidden</span>
                      {/if}
                    </div>
                  </div>

                  <!-- Info -->
                  <div class="card-body">
                    <div class="card-name-row">
                      <h3 class="card-name">{item.name}</h3>
                      <span class="card-price">{$moneyDisplay.format(item.base_price)}</span>
                    </div>

                    {#if item.description}
                      <p class="card-desc">{item.description}</p>
                    {/if}

                    {#if item.sku}
                      <span class="card-sku">SKU: {item.sku}</span>
                    {/if}
                  </div>

                  <!-- Actions -->
                  {#if canMenuUpdate || canMenuDelete}
                    <div class="card-actions">
                      {#if canMenuUpdate}
                        <div class="toggle-row">
                          <label class="mini-toggle" title="Toggle active">
                            <input
                              type="checkbox"
                              checked={item.is_active}
                              on:change={() => toggleItemStatus(item, 'is_active')}
                            />
                            <span class="mini-slider"></span>
                            <span class="toggle-label">Active</span>
                          </label>
                          <label class="mini-toggle oos-toggle" title="Mark out of stock">
                            <input
                              type="checkbox"
                              checked={item.is_out_of_stock}
                              on:change={() => toggleItemStatus(item, 'is_out_of_stock')}
                            />
                            <span class="mini-slider warn"></span>
                            <span class="toggle-label">OOS</span>
                          </label>
                        </div>
                      {/if}

                      <div class="btn-row">
                        {#if canMenuUpdate}
                          <button class="card-btn edit" on:click={() => goto(`/menus/${item.id}`)}>
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                            Edit
                          </button>
                        {/if}
                        {#if canMenuDelete}
                          <button class="card-btn delete" on:click={() => confirmDelete('item', item.id, item.name)}>
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6"/></svg>
                            Delete
                          </button>
                        {/if}
                      </div>
                    </div>
                  {/if}
                </div>
              {/each}
            </div>
          {/if}
        </section>
      </div>
    </div>
  </main>
</div>

<!-- ── Category Modal ── -->
{#if showCategoryModal}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    tabindex="-1"
    transition:fade
  >
    <div class="modal-card bento-item" role="document" in:fly={{ y: 30, duration: 350 }} on:pointerdown|stopPropagation>
      <div class="modal-header">
        <h2>{editingCategory ? 'Edit Category' : 'New Category'}</h2>
        <button class="modal-close" type="button" aria-label="Close" on:click={closeCategoryModal}>
          <AppStrokeIcon name="close" size={22} strokeWidth={2.25} />
        </button>
      </div>

      <div class="page-form modal-form">
        <div class="field">
          <div class="label-row">
            <label for="cat-name">Category name</label>
            <FieldHint text="Shown as a section title on the guest menu and in POS when filtering by category." />
          </div>
          <input id="cat-name" type="text" bind:value={catForm.name} placeholder="e.g. Burgers, Drinks…" />
        </div>
        <div class="field">
          <div class="label-row">
            <label for="cat-desc">Description <span class="opt-label">(optional)</span></label>
            <FieldHint text="Optional blurb under the category name for guests—keep it short." />
          </div>
          <textarea id="cat-desc" bind:value={catForm.description} placeholder="Short description for guests…" rows="3"></textarea>
        </div>
        <div class="field">
          <div class="label-row">
            <span class="field-label">Category image</span>
            <FieldHint text="Category image upload is temporarily disabled. Existing category images will stay unchanged." />
          </div>
          <p class="cat-upload-hint">Temporarily disabled. Existing images remain as-is.</p>
          <div class="cat-upload-row">
            <div class="cat-upload-preview">
              {#if categoryImageSrc(catForm.image_path)}
                <img src={categoryImageSrc(catForm.image_path)!} alt="Category preview" />
              {:else}
                <div class="cat-upload-placeholder">
                  <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                  <span>No image</span>
                </div>
              {/if}
            </div>
            <div class="cat-upload-actions">
              <button type="button" class="btn-outline cat-upload-btn" disabled>Upload disabled</button>
            </div>
          </div>
        </div>
        <div class="field toggle-field">
          <div class="label-row">
            <span class="field-label">Visible on menu</span>
            <FieldHint text="When off, the category is hidden from guests; existing items stay in the database." />
          </div>
          <label class="switch">
            <input type="checkbox" bind:checked={catForm.is_active} />
            <span class="slider"></span>
          </label>
          <span class="toggle-label-text">{catForm.is_active ? 'Active' : 'Hidden'}</span>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn-soft" on:click={closeCategoryModal}>Cancel</button>
        <button type="button" class="btn-primary" on:click={saveCategory} disabled={catSaving || !catForm.name.trim()}>
          {catSaving ? 'Saving...' : editingCategory ? 'Save Changes' : 'Create Category'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- ── Delete Confirm Modal ── -->
{#if showDeleteModal && deleteTarget}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    tabindex="-1"
    transition:fade
  >
    <div class="modal-card modal-sm bento-item" in:scale={{ start: 0.9, duration: 250 }}>
      <div class="delete-icon" aria-hidden="true"><AppStrokeIcon name="trash" size={48} strokeWidth={1.65} /></div>
      <h2>Delete {deleteTarget.type === 'category' ? 'Category' : 'Item'}?</h2>
      <p>
        <strong>"{deleteTarget.name}"</strong> will be permanently removed.
        {#if deleteTarget.type === 'category'}
          All items in this category will also be deleted.
        {/if}
      </p>
      <div class="modal-footer">
        <button class="btn-soft" on:click={() => showDeleteModal = false}>Cancel</button>
        <button class="btn-danger" on:click={executeDelete}>Yes, Delete</button>
      </div>
    </div>
  </div>
{/if}

<style>
  /* ═══════════════════════════════════════════════════════
     SHARED PRIMITIVES
     Classes used in template that need scoped definitions
     ═══════════════════════════════════════════════════════ */

  .bento-item {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: var(--space-lg);
    box-shadow: 0 2px 12px rgba(0, 0, 0, 0.04);
  }

  .section-label {
    font-size: var(--text-xs);
    font-weight: 900;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.1em;
  }

  .status-badge {
    display: inline-flex;
    align-items: center;
    padding: 5px 14px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    line-height: 1;
  }
  .status-badge.success { background: var(--color-success-bg); color: var(--color-success-fg); }
  .status-badge.error   { background: var(--color-error-bg);   color: var(--color-error-fg); }

  /* ── Buttons ── */
  .btn-primary, .btn-outline, .btn-soft, .btn-text, .btn-danger {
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
    text-decoration: none;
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
  .btn-primary:disabled { opacity: 0.45; pointer-events: none; }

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
  .btn-outline:disabled { opacity: 0.45; pointer-events: none; }

  .btn-soft {
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    border-color: transparent;
  }
  .btn-soft:hover { background: var(--color-stroke-sand); }

  .btn-text {
    background: transparent;
    color: var(--color-brand-persimmon);
    border-color: transparent;
    padding: 8px 14px;
  }
  .btn-text:hover { background: rgba(227, 66, 52, 0.06); }

  .btn-danger {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border-color: var(--color-brand-persimmon);
  }
  .btn-danger:hover {
    box-shadow: 0 6px 18px rgba(227, 66, 52, 0.35);
    transform: translateY(-1px);
  }

  /* ── Form Fields ── */
  .page-form {
    display: flex;
    flex-direction: column;
    gap: var(--space-lg);
  }

  .field {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .field label {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  .field input[type="text"] {
    background: var(--color-field-mist);
    border: 2px solid transparent;
    padding: 14px 18px;
    border-radius: 16px;
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
    color: var(--color-text-ink);
    outline: none;
    transition: border-color 0.15s, background 0.15s;
    min-height: 48px;
    width: 100%;
    box-sizing: border-box;
  }

  .field input[type="text"]:focus {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  /* ═══════════════════════════════════════════════════════
     PAGE LAYOUT
     ═══════════════════════════════════════════════════════ */

  .menu-canvas {
    display: flex;
    flex-direction: column;
    gap: 16px;
    max-width: 1400px;
    margin: 0 auto;
  }

  /* ── Hero ── */
  .menu-hero {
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
  }
  .menu-hero .kicker { color: rgba(255, 255, 255, 0.5); }
  .hero-title-row {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin: var(--space-xs) 0;
  }
  .hero-title {
    font-size: clamp(28px, 3vw, 38px);
    font-weight: 900;
    margin: 0;
    letter-spacing: -1.5px;
    color: var(--color-text-inverse);
  }
  .menu-hero :global(.fh) { margin-left: 0; }
  .menu-hero :global(.fh__btn) {
    border-color: rgba(255, 255, 255, 0.28);
    background: rgba(255, 255, 255, 0.1);
    color: rgba(255, 255, 255, 0.92);
  }
  .menu-hero :global(.fh__btn:hover),
  .menu-hero :global(.fh__btn[aria-expanded='true']) {
    border-color: rgba(255, 255, 255, 0.45);
    color: var(--color-text-inverse);
    background: rgba(255, 255, 255, 0.16);
  }
  .hero-sub {
    margin: 0;
    font-size: var(--text-sm);
    opacity: 0.5;
    font-weight: 600;
  }
  .hero-stats {
    display: flex;
    align-items: center;
    gap: 28px;
  }
  .stat-block { text-align: center; }
  .stat-num {
    display: block;
    font-size: 28px;
    font-weight: 900;
    line-height: 1.2;
  }
  .stat-lbl {
    font-size: var(--text-xs);
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    opacity: 0.5;
    margin-top: 2px;
  }
  .stat-sep {
    width: 1px;
    height: 36px;
    background: rgba(255, 255, 255, 0.12);
  }
  .text-success { color: var(--color-success-fg); }
  .text-warn { color: var(--color-warning-fg); }

  /* ── Toolbar ── */
  .toolbar-row {
    display: flex;
    gap: 12px;
    align-items: center;
    flex-wrap: wrap;
  }
  .search-box {
    flex: 1;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 20px;
    min-width: 220px;
  }
  .search-box svg { color: var(--color-text-pebble); flex-shrink: 0; }
  .search-box input {
    border: none;
    background: transparent;
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 600;
    color: var(--color-text-ink);
    outline: none;
    flex: 1;
    min-height: 40px;
  }
  .search-box input::placeholder { color: var(--color-text-pebble); font-weight: 500; }
  .toolbar-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    flex: 1;
    flex-wrap: wrap;
    justify-content: flex-end;
    min-width: 0;
  }
  .toolbar-bulk {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    padding: 8px 12px;
    border-radius: var(--radius-bento-md);
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
  }
  .toolbar-main-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
  }
  .sel-count {
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-brand-persimmon);
  }

  /* ── Two-column layout ── */
  .menu-layout {
    display: flex;
    flex-direction: column;
    gap: 12px;
    align-items: stretch;
  }

  /* ═══════════════════════════════════════════════════════
     CATEGORY SIDEBAR
     ═══════════════════════════════════════════════════════ */

  .cat-panel {
    padding: var(--space-lg);
    position: static;
    width: 100%;
  }
  .cat-panel-header {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: var(--space-md);
  }
  .cat-list {
    display: flex;
    gap: 10px;
    overflow-x: auto;
    padding-bottom: 4px;
    scrollbar-width: none;
    -ms-overflow-style: none;
  }
  .cat-list::-webkit-scrollbar { display: none; }
  .cat-item-wrap {
    position: relative;
    min-width: 120px;
    flex-shrink: 0;
  }
  .cat-item-wrap:hover .cat-actions { opacity: 1; pointer-events: all; }

  .cat-item {
    width: 120px;
    min-width: 120px;
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 6px;
    padding: 8px;
    border-radius: 16px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    cursor: pointer;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    color: var(--color-text-ink);
    text-align: left;
    transition: all 0.2s;
    min-height: 130px;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  }
  .cat-item:hover {
    transform: translateY(-2px);
    border-color: color-mix(in srgb, var(--color-brand-persimmon) 45%, var(--color-stroke-sand));
  }
  .cat-item.active {
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    border-color: transparent;
    box-shadow: 0 8px 18px rgba(15, 23, 42, 0.22);
  }
  .cat-item.inactive { opacity: 0.5; }
  .cat-item-create {
    align-items: center;
    justify-content: center;
    gap: 8px;
    background: linear-gradient(180deg, color-mix(in srgb, var(--color-brand-persimmon) 10%, white) 0%, var(--color-surface-pure) 100%);
    border-style: dashed;
  }
  .cat-create-plus {
    width: 34px;
    height: 34px;
    border-radius: 999px;
    border: 1px solid color-mix(in srgb, var(--color-brand-persimmon) 40%, var(--color-stroke-sand));
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: var(--color-brand-persimmon);
    font-size: 24px;
    line-height: 1;
    font-weight: 700;
  }
  .cat-create-label {
    font-size: 11px;
    font-weight: 800;
    color: var(--color-brand-persimmon);
    text-transform: uppercase;
    letter-spacing: 0.06em;
    text-align: center;
  }

  .cat-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--color-status-jade);
    flex-shrink: 0;
  }
  .cat-dot.off { background: var(--color-text-pebble); }

  .cat-thumb-wrap {
    flex-shrink: 0;
    width: 100%;
    height: 72px;
    border-radius: 12px;
    overflow: hidden;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .cat-thumb-all { background: linear-gradient(180deg, #e2e8f0 0%, #cbd5e1 100%); border-color: #cbd5e1; }
  .cat-thumb-all-text { font-size: 11px; font-weight: 900; letter-spacing: 0.08em; color: #334155; }
  .cat-thumb-fallback { background: linear-gradient(180deg, #f8fafc 0%, #eef2f7 100%); }
  .cat-thumb { width: 100%; height: 100%; object-fit: cover; display: block; }

  .cat-name {
    width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .cat-name-top {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    margin-top: 2px;
  }

  .cat-badge {
    align-self: flex-start;
    font-size: 10px;
    font-weight: 900;
    background: var(--color-field-mist);
    padding: 2px 8px;
    border-radius: 999px;
    color: var(--color-text-pebble);
    flex-shrink: 0;
  }
  .cat-item.active .cat-badge {
    background: rgba(255, 255, 255, 0.15);
    color: var(--color-text-inverse);
  }

  .cat-actions {
    position: absolute;
    right: 8px;
    top: 8px;
    display: flex;
    gap: 4px;
    opacity: 0;
    transition: opacity 0.15s;
    pointer-events: none;
  }

  .icon-action {
    width: 24px;
    height: 24px;
    border-radius: 7px;
    border: none;
    background: rgba(255, 255, 255, 0.86);
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
    transition: all 0.15s;
    font-family: inherit;
  }
  .icon-action:hover { background: var(--color-nav-slate); color: var(--color-text-inverse); }
  .icon-action.danger:hover { background: var(--color-brand-persimmon); color: var(--color-text-inverse); }

  .cat-empty {
    text-align: center;
    padding: var(--space-2xl) var(--space-md);
    color: var(--color-text-pebble);
  }
  .cat-empty p { font-size: var(--text-sm); font-weight: 600; margin: 0 0 10px; }

  .cat-skeleton {
    height: 44px;
    border-radius: 14px;
    background: var(--color-field-mist);
    margin-bottom: 6px;
    animation: pulse 1.4s ease-in-out infinite;
  }

  /* ═══════════════════════════════════════════════════════
     ITEMS AREA
     ═══════════════════════════════════════════════════════ */

  .items-area {
    min-height: 400px;
    width: 100%;
  }

  .items-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(238px, 1fr));
    gap: var(--space-md);
  }

  /* ═══════════════════════════════════════════════════════
     ITEM CARD
     ═══════════════════════════════════════════════════════ */

  .item-card {
    padding: 0;
    overflow: hidden;
    position: relative;
    transition: transform 0.25s, box-shadow 0.25s, border-color 0.25s;
    cursor: default;
  }
  .item-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.08);
  }
  .item-card.selected {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 3px rgba(227, 66, 52, 0.15);
  }
  .item-card.inactive-card { opacity: 0.6; }

  .card-select {
    position: absolute;
    top: 10px;
    left: 10px;
    width: 32px;
    height: 32px;
    border-radius: 10px;
    border: 2px solid rgba(255, 255, 255, 0.7);
    background: rgba(255, 255, 255, 0.85);
    backdrop-filter: blur(4px);
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 2;
    transition: all 0.15s;
    font-family: inherit;
    color: transparent;
  }
  .card-select:hover {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }
  .card-select.checked {
    background: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
  }

  .card-img {
    position: relative;
    height: 160px;
    background: var(--color-field-mist);
    overflow: hidden;
  }
  .card-img img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    transition: transform 0.4s ease;
  }
  .item-card:hover .card-img img { transform: scale(1.05); }
  .img-placeholder {
    height: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
    opacity: 0.4;
  }

  .card-badges {
    position: absolute;
    bottom: 10px;
    left: 10px;
    display: flex;
    gap: 6px;
  }
  .item-badge {
    font-size: 10px;
    font-weight: 900;
    padding: 4px 8px;
    border-radius: 6px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    backdrop-filter: blur(4px);
  }
  .item-badge.oos { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .item-badge.hidden { background: rgba(26, 26, 26, 0.75); color: var(--color-text-inverse); }

  .card-body { padding: 16px var(--space-md) 12px; }
  .card-name-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: var(--space-sm);
    margin-bottom: 6px;
  }
  .card-name {
    font-size: var(--text-base);
    font-weight: 800;
    margin: 0;
    flex: 1;
    line-height: 1.3;
    min-width: 0;
  }
  .card-price {
    font-size: var(--text-base);
    font-weight: 900;
    color: var(--color-brand-persimmon);
    white-space: nowrap;
  }
  .card-desc {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 500;
    margin: 0 0 6px;
    line-height: 1.45;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }
  .card-sku {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.5px;
  }

  .card-actions {
    padding: 12px var(--space-md) 14px;
    border-top: 1px solid var(--color-stroke-sand);
  }
  .toggle-row { display: flex; gap: var(--space-md); margin-bottom: 12px; flex-wrap: wrap; }
  .mini-toggle {
    display: flex;
    align-items: center;
    gap: 8px;
    cursor: pointer;
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-pebble);
    padding: 6px 0;
    min-height: 44px;
  }
  .mini-toggle input { display: none; }
  .mini-slider {
    position: relative;
    width: 34px;
    height: 18px;
    background: var(--color-stroke-sand);
    border-radius: 20px;
    flex-shrink: 0;
    transition: 0.3s;
  }
  .mini-slider::before {
    content: '';
    position: absolute;
    width: 12px;
    height: 12px;
    background: var(--color-surface-pure);
    border-radius: 50%;
    top: 3px;
    left: 3px;
    transition: 0.3s;
  }
  .mini-toggle input:checked + .mini-slider { background: var(--color-status-jade); }
  .mini-toggle input:checked + .mini-slider.warn { background: var(--color-status-terracotta); }
  .mini-toggle input:checked + .mini-slider::before,
  .mini-toggle input:checked + .mini-slider.warn::before { transform: translateX(16px); }
  .toggle-label { font-size: var(--text-xs); }

  .btn-row { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-sm); }
  .card-btn {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 12px 0;
    border-radius: 12px;
    border: none;
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 800;
    cursor: pointer;
    transition: all 0.2s;
    min-height: 44px;
  }
  .card-btn.edit { background: var(--color-field-mist); color: var(--color-text-ink); }
  .card-btn.edit:hover { background: var(--color-nav-slate); color: var(--color-text-inverse); }
  .card-btn.delete { background: transparent; color: var(--color-brand-persimmon); border: 1px solid var(--color-stroke-sand); }
  .card-btn.delete:hover { background: var(--color-brand-persimmon); color: var(--color-text-inverse); border-color: transparent; }

  .item-skeleton {
    height: 340px;
    border-radius: 20px;
    background: var(--color-field-mist);
    animation: pulse 1.4s ease-in-out infinite;
  }

  .items-empty {
    text-align: center;
    padding: 60px var(--space-2xl);
  }
  .empty-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: var(--space-md);
    color: rgba(26, 26, 26, 0.3);
  }
  .items-empty h3 { font-size: 22px; font-weight: 900; margin: 0 0 var(--space-sm); }
  .items-empty p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0 0 20px; }

  /* ═══════════════════════════════════════════════════════
     MODALS
     ═══════════════════════════════════════════════════════ */

  .modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.6);
    backdrop-filter: blur(12px);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 1000;
    padding: 20px;
  }

  .modal-card {
    width: 100%;
    max-width: 520px;
    box-shadow: 0 32px 80px rgba(0, 0, 0, 0.18);
    padding: var(--space-xl);
  }

  .modal-sm {
    max-width: 400px;
    text-align: center;
    padding: var(--space-2xl);
  }

  .modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: var(--space-lg);
  }
  .modal-header h2 {
    margin: 0;
    font-size: var(--text-xl);
    font-weight: 900;
    letter-spacing: -0.5px;
  }

  .modal-close {
    background: var(--color-field-mist);
    border: none;
    width: 40px;
    height: 40px;
    border-radius: 12px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    font-family: inherit;
    color: var(--color-text-pebble);
    transition: all 0.15s;
    min-height: 40px;
  }
  .modal-close:hover { background: var(--color-error-bg); color: var(--color-error-fg); }

  .modal-form .label-row {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 6px;
  }
  .modal-form .label-row label,
  .modal-form .label-row .field-label {
    margin: 0;
  }

  .modal-form {
    display: flex;
    flex-direction: column;
    gap: 16px;
    margin-bottom: var(--space-lg);
  }
  .modal-form textarea {
    background: var(--color-field-mist);
    border: 2px solid transparent;
    padding: 14px 18px;
    border-radius: 16px;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 600;
    resize: vertical;
    outline: none;
    color: var(--color-text-ink);
    transition: border-color 0.15s, background 0.15s;
  }
  .modal-form textarea:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }

  .modal-footer { display: flex; justify-content: flex-end; gap: 10px; }

  .delete-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 14px;
    color: var(--color-brand-persimmon);
    opacity: 0.85;
  }
  .modal-sm h2 { font-size: 22px; font-weight: 900; margin: 0 0 10px; }
  .modal-sm p {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    line-height: 1.5;
    margin: 0 0 var(--space-lg);
  }
  .modal-sm .modal-footer { justify-content: center; }

  .toggle-field { flex-direction: row; align-items: center; gap: 14px; }
  .toggle-label-text { font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink); }

  .opt-label {
    font-weight: 500;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    text-transform: none;
    letter-spacing: 0;
  }

  .field-label {
    display: block;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
    margin-bottom: var(--space-sm);
  }
  .req { color: var(--color-brand-persimmon); margin-left: 2px; }

  .cat-upload-hint {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin: 0 0 12px;
  }
  .cat-upload-row { display: flex; gap: var(--space-md); align-items: flex-start; flex-wrap: wrap; }
  .cat-upload-preview {
    width: 120px;
    height: 120px;
    border-radius: 16px;
    overflow: hidden;
    background: var(--color-field-mist);
    border: 2px dashed var(--color-stroke-sand);
    flex-shrink: 0;
    transition: border-color 0.15s;
  }
  .cat-upload-preview:hover { border-color: var(--color-brand-persimmon); }
  .cat-upload-preview img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .cat-upload-placeholder {
    height: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--space-sm);
    color: var(--color-text-pebble);
    font-size: var(--text-xs);
    font-weight: 700;
  }
  .cat-upload-actions { display: flex; flex-direction: column; gap: var(--space-sm); align-items: flex-start; }
  .cat-upload-btn { cursor: pointer; display: inline-flex; align-items: center; justify-content: center; min-height: 44px; }
  .cat-remove-img { font-size: var(--text-sm); }

  .sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
  }

  /* ═══════════════════════════════════════════════════════
     TOAST
     ═══════════════════════════════════════════════════════ */

  .dd-toast {
    position: fixed;
    bottom: 30px;
    right: 30px;
    z-index: 2000;
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    padding: 14px 22px;
    border-radius: 14px;
    font-size: var(--text-sm);
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 10px;
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
  }
  .dd-toast.error { background: var(--color-brand-persimmon); }

  /* ── Animation ── */
  @keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.5; } }

  /* ═══════════════════════════════════════════════════════
     RESPONSIVE
     ═══════════════════════════════════════════════════════ */

  @media (max-width: 1100px) {
    .menu-layout { gap: 12px; }
    .hero-stats {
      gap: 14px;
      padding: 10px 12px;
      border-radius: 14px;
      background: rgba(255, 255, 255, 0.06);
    }
    .stat-num { font-size: 24px; }
    .toolbar-actions {
      justify-content: flex-start;
      width: 100%;
    }
    .cat-item,
    .cat-item-wrap {
      min-width: 112px;
      width: 112px;
    }
  }

  @media (max-width: 900px) {
    .menu-canvas { gap: 14px; }
    .menu-hero {
      padding: 24px;
      gap: 14px;
      border-radius: 20px;
    }
    .hero-title {
      font-size: clamp(24px, 5vw, 32px);
      letter-spacing: -0.02em;
    }
    .hero-sub {
      font-size: 13px;
      opacity: 0.65;
    }
    .toolbar-row {
      flex-direction: column;
      align-items: stretch;
    }
    .search-box {
      width: 100%;
      min-width: 0;
      padding: 10px 14px;
    }
    .toolbar-actions {
      width: 100%;
      justify-content: space-between;
      gap: 10px;
    }
    .toolbar-bulk {
      width: 100%;
      justify-content: flex-start;
    }
    .toolbar-main-actions {
      width: 100%;
      justify-content: flex-end;
    }
    .toolbar-main-actions .btn-outline,
    .toolbar-main-actions .btn-primary {
      min-width: 140px;
    }
  }

  @media (max-width: 768px) {
    .menu-layout { gap: 10px; }
    .cat-panel { padding: 12px; border-radius: 16px; }
    .cat-panel-header {
      margin-bottom: 10px;
    }
    .cat-list { gap: 8px; }
    .cat-item-wrap { min-width: 104px; width: 104px; }
    .cat-item {
      width: 104px;
      min-width: 104px;
      min-height: 116px;
      padding: 7px;
      border-radius: 12px;
    }
    .cat-thumb-wrap { height: 62px; border-radius: 10px; }
    .cat-name-top { font-size: 10px; }
    .cat-actions {
      right: 6px;
      top: 6px;
      opacity: 1;
      pointer-events: all;
    }
    .menu-hero {
      padding: 18px;
      flex-direction: column;
      align-items: flex-start;
      border-radius: 16px;
    }
    .hero-stats {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 10px;
      width: 100%;
      background: rgba(255, 255, 255, 0.06);
      padding: 10px;
      border-radius: 12px;
    }
    .stat-block {
      text-align: left;
      padding: 2px 4px;
    }
    .stat-sep { display: none; }
    .items-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 10px;
    }
    .card-img { height: 132px; }
    .card-body { padding: 12px 12px 8px; }
    .card-actions { padding: 10px 12px 12px; }
    .toggle-row {
      gap: 8px;
      margin-bottom: 10px;
    }
    .btn-row {
      grid-template-columns: 1fr;
      gap: 8px;
    }
    .card-btn {
      min-height: 40px;
      padding: 10px 0;
    }
    .items-empty {
      padding: 36px 16px;
    }
    .dd-toast {
      left: 12px;
      right: 12px;
      bottom: 14px;
      width: auto;
    }

    .modal-overlay {
      padding: 12px;
      align-items: flex-end;
    }
    .modal-card {
      max-width: none;
      width: 100%;
      max-height: 88vh;
      overflow-y: auto;
      border-radius: 18px;
      padding: 16px;
    }
    .modal-header {
      margin-bottom: 12px;
    }
    .modal-header h2 {
      font-size: 20px;
    }
    .modal-form {
      gap: 12px;
      margin-bottom: 14px;
    }
    .modal-form .label-row {
      margin-bottom: 4px;
    }
    .cat-upload-row {
      display: grid;
      grid-template-columns: 1fr;
      gap: 10px;
      align-items: stretch;
    }
    .cat-upload-preview {
      width: 100%;
      height: 170px;
    }
    .cat-upload-actions {
      width: 100%;
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 8px;
    }
    .cat-upload-btn,
    .cat-remove-img {
      width: 100%;
      justify-content: center;
      min-height: 42px;
    }
    .toggle-field {
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      row-gap: 8px;
    }
    .modal-footer {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 8px;
    }
    .modal-footer .btn-soft,
    .modal-footer .btn-primary {
      width: 100%;
      min-height: 44px;
      padding-left: 10px;
      padding-right: 10px;
    }
  }

  @media (max-width: 560px) {
    .cat-item-wrap,
    .cat-item {
      width: 96px;
      min-width: 96px;
    }
    .cat-item { min-height: 108px; padding: 6px; }
    .cat-thumb-wrap { height: 56px; }
    .cat-create-plus { width: 28px; height: 28px; font-size: 20px; }
    .cat-create-label { font-size: 10px; }
    .page-viewport.app-page-shell {
      padding-left: 10px;
      padding-right: 10px;
    }
    .menu-canvas { gap: 12px; }
    .menu-hero {
      padding: 14px;
      gap: 10px;
      border-radius: 14px;
    }
    .hero-title {
      font-size: 22px;
    }
    .hero-sub {
      font-size: 12px;
    }
    .hero-stats {
      grid-template-columns: 1fr 1fr;
      padding: 8px;
      gap: 8px;
    }
    .stat-num { font-size: 20px; }
    .stat-lbl { font-size: 10px; }
    .search-box {
      padding: 9px 12px;
    }
    .search-box input {
      font-size: 14px;
      min-height: 36px;
    }
    .toolbar-main-actions {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 8px;
      width: 100%;
    }
    .toolbar-main-actions .btn-outline,
    .toolbar-main-actions .btn-primary {
      min-width: 0;
      width: 100%;
      padding: 10px 8px;
      min-height: 42px;
    }
    .toolbar-bulk {
      gap: 6px;
      padding: 8px 10px;
    }
    .toolbar-bulk .btn-soft,
    .toolbar-bulk .btn-text {
      min-height: 36px;
      padding: 8px 10px;
      font-size: 12px;
    }
    .items-grid {
      grid-template-columns: 1fr;
      gap: 10px;
    }
    .item-card {
      border-radius: 16px;
    }
    .card-img {
      height: 148px;
    }
    .mini-toggle {
      min-height: 36px;
      padding: 4px 0;
    }

    .modal-overlay {
      padding: 10px;
    }
    .modal-card {
      padding: 14px;
      border-radius: 14px;
      max-height: 90vh;
    }
    .modal-header h2 {
      font-size: 18px;
    }
    .modal-close {
      width: 36px;
      height: 36px;
      border-radius: 10px;
      min-height: 36px;
    }
    .cat-upload-preview {
      height: 140px;
      border-radius: 12px;
    }
    .cat-upload-actions {
      grid-template-columns: 1fr;
    }
    .toggle-label-text {
      font-size: 13px;
    }
    .modal-footer {
      grid-template-columns: 1fr;
    }
  }
</style>
