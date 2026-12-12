<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { inventoryService } from '$lib/services/inventory.service';
  import { activeBranch, branches } from '$lib/stores/branch.store';
  import type { InventoryLot } from '$lib/types';

  let lots: InventoryLot[] = [];
  let isLoading = true;
  let daysAhead = 7;
  let search = '';
  let loadError = '';

  /** Active branch, or the only branch when the tenant has a single location. */
  $: resolvedBranchId = $activeBranch?.id ?? ($branches.length === 1 ? $branches[0].id : undefined);

  /** Object guard avoids stale responses when branch/days change quickly. */
  const loadGuard = { seq: 0 };

  const DAY_OPTIONS = [
    { value: 3, label: '3 Days' },
    { value: 7, label: '7 Days' },
    { value: 14, label: '14 Days' },
    { value: 30, label: '30 Days' },
  ];

  function errMsg(e: unknown): string {
    if (e && typeof e === 'object' && 'body' in e) {
      const b = (e as { body?: { message?: string } }).body;
      if (b?.message && typeof b.message === 'string') return b.message;
    }
    return e instanceof Error ? e.message : 'Failed to load expiring lots.';
  }

  $: {
    const id = resolvedBranchId;
    const d = daysAhead;
    if (!id) {
      loadGuard.seq++;
      lots = [];
      loadError = '';
      isLoading = false;
    } else {
      const seq = ++loadGuard.seq;
      isLoading = true;
      loadError = '';
      void inventoryService
        .expiringLots(id, d)
        .then((res) => {
          if (seq !== loadGuard.seq) return;
          const raw = res?.data;
          lots = Array.isArray(raw) ? raw : [];
        })
        .catch((e: unknown) => {
          console.error('Lots load error:', e);
          if (seq !== loadGuard.seq) return;
          lots = [];
          loadError = errMsg(e);
        })
        .finally(() => {
          if (seq === loadGuard.seq) isLoading = false;
        });
    }
  }

  function setDays(v: number) {
    daysAhead = v;
  }

  function daysUntilExpiry(dateStr?: string): number | null {
    if (!dateStr) return null;
    const diff = new Date(dateStr).getTime() - Date.now();
    return Math.ceil(diff / (1000 * 60 * 60 * 24));
  }

  function expiryBadge(dateStr?: string): { label: string; cls: string } {
    const d = daysUntilExpiry(dateStr);
    if (d === null) return { label: 'No date', cls: 'badge--neutral' };
    if (d < 0) return { label: 'Expired', cls: 'badge--error' };
    if (d === 0) return { label: 'Today', cls: 'badge--error' };
    if (d <= 3) return { label: `${d}d left`, cls: 'badge--warning' };
    return { label: `${d}d left`, cls: 'badge--success' };
  }

  function formatDate(iso?: string): string {
    if (!iso) return '—';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString();
  }

  function itemLabel(lot: InventoryLot): string {
    return (
      lot.inventory_item?.display_name?.trim() ||
      lot.inventory_item?.menu_item?.name ||
      lot.inventory_item?.catalog_item?.name ||
      '—'
    );
  }

  function itemSku(lot: InventoryLot): string {
    const m = lot.inventory_item?.menu_item?.sku;
    const c = lot.inventory_item?.catalog_item?.sku;
    return (m || c || '').trim();
  }

  function itemSource(lot: InventoryLot): 'menu' | 'catalog' | null {
    if (lot.inventory_item?.menu_item) return 'menu';
    if (lot.inventory_item?.catalog_item) return 'catalog';
    return null;
  }

  $: filteredLots = (() => {
    const q = search.trim().toLowerCase();
    if (!q) return lots;
    return lots.filter((lot) => {
      const name = itemLabel(lot).toLowerCase();
      const batch = (lot.batch_number ?? '').toLowerCase();
      const sku = itemSku(lot).toLowerCase();
      return name.includes(q) || batch.includes(q) || sku.includes(q);
    });
  })();

  $: statExpired = lots.filter((lot) => {
    const d = daysUntilExpiry(lot.best_before_date ?? undefined);
    return d !== null && d < 0;
  }).length;

  $: statUrgent = lots.filter((lot) => {
    const d = daysUntilExpiry(lot.best_before_date ?? undefined);
    return d !== null && d >= 0 && d <= 1;
  }).length;

  $: statSoon = lots.filter((lot) => {
    const d = daysUntilExpiry(lot.best_before_date ?? undefined);
    return d !== null && d >= 2 && d <= 3;
  }).length;
</script>

<svelte:head>
  <title>Lot Tracking | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to inventory" on:click={() => goto('/inventory')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <section class="hero bento-item" in:fly={{ y: 20, duration: 500 }}>
      <div class="hero-left">
        <span class="kicker">Inventory</span>
        <h1 class="hero-title">Lot Tracking & FEFO</h1>
        <p class="hero-sub">
          Best-before dates in the selected window: batch lines from receiving, or the stock line itself when no batches
          exist. Oldest expiry first for FEFO.
        </p>
      </div>
      <div class="hero-right">
        <div class="hero-icon" aria-hidden="true">
          <!-- Stacked layers: batch / FEFO (stroke, not clock) -->
          <svg class="hero-art-svg" width="64" height="64" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path
              d="M12 2 2 7l10 5 10-5L12 2zM2 17l10 5 10-5M2 12l10 5 10-5"
              stroke="currentColor"
              stroke-width="1.65"
              stroke-linecap="round"
              stroke-linejoin="round"
              opacity="0.9"
            />
          </svg>
        </div>
        <div class="hero-stats">
          <div class="stat-block">
            <span class="stat-num">{lots.length}</span>
            <span class="stat-lbl">Lots in window</span>
          </div>
        </div>
      </div>
    </section>

    <section class="toolbar-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
      <div class="filter-tabs" role="tablist" aria-label="Expiry window">
        {#each DAY_OPTIONS as opt}
          <button
            type="button"
            role="tab"
            class:active={daysAhead === opt.value}
            aria-selected={daysAhead === opt.value}
            on:click={() => setDays(opt.value)}
          >
            Within {opt.label}
          </button>
        {/each}
      </div>
      <div class="toolbar-actions">
        <div class="search-box bento-item">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2" />
            <path d="M20 20l-3-3" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
          </svg>
          <input type="search" placeholder="Search name, SKU, or batch…" bind:value={search} autocomplete="off" />
        </div>
      </div>
    </section>

    {#if loadError}
      <div class="load-err bento-item" role="alert">{loadError}</div>
    {/if}

    {#if resolvedBranchId && lots.length > 0 && !isLoading}
      <div class="summary-row" in:fly={{ y: 10, duration: 280, delay: 40 }}>
        <div class="sum-chip sum-chip--danger" title="Already past best-before">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path d="M21 8v11H3V8" stroke="currentColor" stroke-width="2" stroke-linejoin="round" />
            <path d="M23 3H1v5h22V3z" stroke="currentColor" stroke-width="2" stroke-linejoin="round" />
            <path d="M10 14h4" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
          </svg>
          <span>{statExpired} expired</span>
        </div>
        <div class="sum-chip sum-chip--warn" title="Best-before today or tomorrow">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2" />
            <path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
          <span>{statUrgent} urgent</span>
        </div>
        <div class="sum-chip sum-chip--ok" title="2–3 days remaining">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <rect x="3" y="4" width="18" height="18" rx="2" stroke="currentColor" stroke-width="2" />
            <path d="M16 2v4M8 2v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
            <path d="M9 16l2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
          <span>{statSoon} soon</span>
        </div>
      </div>
    {/if}

    {#if isLoading}
      <div class="sk-root" in:fade>
        <div class="sk sk-card" style="height:48px;margin-bottom:8px;"></div>
        {#each Array(4) as _}
          <div class="sk sk-card" style="height:52px;margin-bottom:4px;"></div>
        {/each}
      </div>
    {:else if !resolvedBranchId}
      <div class="items-empty bento-item" in:fly={{ y: 15, duration: 400 }}>
        <div class="empty-icon" aria-hidden="true">
          <svg width="52" height="52" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path
              d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
              stroke-linejoin="round"
            />
            <path d="M3.27 6.96L12 12.01l8.73-5.05M12 22.08V12" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
        </div>
        <h3>Select a branch</h3>
        <p>Use the branch switcher in the header to load expiring lots for that location.</p>
      </div>
    {:else if lots.length === 0}
      <div class="items-empty bento-item" in:fly={{ y: 15, duration: 400 }}>
        <div class="empty-icon empty-icon--ok" aria-hidden="true">
          <svg width="52" height="52" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path
              d="M12 2 2 7l10 5 10-5L12 2zM2 17l10 5 10-5M2 12l10 5 10-5"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
              stroke-linejoin="round"
            />
          </svg>
        </div>
        <h3>No expiring lots</h3>
        <p>No active batches with a best-before date in the next {daysAhead} days for this branch.</p>
      </div>
    {:else if filteredLots.length === 0}
      <div class="items-empty bento-item" in:fly={{ y: 15, duration: 400 }}>
        <div class="empty-icon" aria-hidden="true">
          <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6">
            <circle cx="11" cy="11" r="8"/>
            <path d="M21 21l-4.3-4.3"/>
          </svg>
        </div>
        <h3>No matching lots</h3>
        <p>Try a different search or widen the date window.</p>
      </div>
    {:else}
      <div class="table-wrap bento-item" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        <table class="table-recipes">
          <thead>
            <tr>
              <th>Item</th>
              <th>SKU</th>
              <th>Source</th>
              <th>Batch</th>
              <th class="th-num">Qty</th>
              <th>Unit</th>
              <th>Received</th>
              <th>Best before</th>
              <th>Logged</th>
              <th>Status</th>
              <th class="th-action"></th>
            </tr>
          </thead>
          <tbody>
            {#each filteredLots as lot (lot.id)}
              {@const badge = expiryBadge(lot.best_before_date ?? undefined)}
              {@const days = daysUntilExpiry(lot.best_before_date ?? undefined)}
              {@const unit = lot.inventory_item?.unit ?? '—'}
              {@const sku = itemSku(lot)}
              {@const src = itemSource(lot)}
              {@const iid = lot.inventory_item_id}
              <tr
                class:expired-row={days !== null && days < 0}
                class:urgent-row={days !== null && days >= 0 && days <= 1}
                in:fade={{ duration: 150 }}
              >
                <td class="td-name">
                  <span class="td-name-main">{itemLabel(lot)}</span>
                  {#if lot.inventory_item?.catalog_item?.storage_location?.trim()}
                    <span class="td-sub">{lot.inventory_item.catalog_item.storage_location.trim()}</span>
                  {/if}
                </td>
                <td class="td-mono">{sku || '—'}</td>
                <td>
                  {#if src === 'menu'}
                    <span class="src-pill src-pill--menu">Menu</span>
                  {:else if src === 'catalog'}
                    <span class="src-pill src-pill--catalog">Catalog</span>
                  {:else}
                    <span class="td-muted">—</span>
                  {/if}
                </td>
                <td class="td-mono">{lot.batch_number?.trim() ? lot.batch_number : '—'}</td>
                <td class="td-num">{Number(lot.quantity).toLocaleString(undefined, { maximumFractionDigits: 3 })}</td>
                <td class="td-unit">{unit}</td>
                <td class="td-date">{formatDate(lot.received_at)}</td>
                <td class="td-date">{formatDate(lot.best_before_date ?? undefined)}</td>
                <td class="td-date">{formatDate(lot.created_at)}</td>
                <td>
                  <span class="badge {badge.cls}">
                    {#if badge.cls === 'badge--error'}
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M21 8v11H3V8" stroke="currentColor" stroke-width="2" stroke-linejoin="round" />
                        <path d="M23 3H1v5h22V3z" stroke="currentColor" stroke-width="2" stroke-linejoin="round" />
                      </svg>
                    {:else if badge.cls === 'badge--warning'}
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2" />
                        <path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                      </svg>
                    {:else if badge.cls === 'badge--neutral'}
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M8 2v4M16 2v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
                        <rect x="3" y="4" width="18" height="18" rx="2" stroke="currentColor" stroke-width="2" />
                      </svg>
                    {:else}
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="18" rx="2" stroke="currentColor" stroke-width="2" />
                        <path d="M16 2v4M8 2v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
                        <path d="M9 16l2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                      </svg>
                    {/if}
                    {badge.label}
                  </span>
                </td>
                <td class="td-action">
                  {#if iid}
                    <button
                      type="button"
                      class="btn-row"
                      aria-label="Open stock item"
                      on:click={() => goto(`/inventory/${iid}`)}
                    >
                      Open
                    </button>
                  {/if}
                </td>
              </tr>
            {/each}
          </tbody>
        </table>
      </div>
    {/if}
  </div>
</div>

<style>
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
  .hero .kicker { color: rgba(255, 255, 255, 0.5); }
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
  .hero-right {
    display: flex;
    align-items: center;
    gap: var(--space-lg);
  }
  .hero-icon {
    color: rgba(255, 255, 255, 0.35);
    flex-shrink: 0;
  }
  .hero-art-svg {
    display: block;
  }
  .hero-stats {
    display: flex;
    align-items: center;
    gap: 28px;
  }
  .stat-block {
    text-align: center;
  }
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

  .load-err {
    padding: 12px 16px;
    margin-bottom: var(--space-md);
    border-radius: var(--radius-bento-md);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-error-bg);
    color: var(--color-error-fg);
    font-size: var(--text-sm);
    font-weight: 700;
  }

  .toolbar-row {
    display: flex;
    gap: 12px;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    margin-bottom: var(--space-md);
  }
  .toolbar-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 1;
    min-width: 200px;
    justify-content: flex-end;
  }
  .search-box {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
    border-radius: 14px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    max-width: 320px;
    width: 100%;
  }
  .search-box svg {
    flex-shrink: 0;
    color: var(--color-text-pebble);
  }
  .search-box input {
    flex: 1;
    min-width: 0;
    border: none;
    background: transparent;
    font: inherit;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text-ink);
    outline: none;
  }
  .search-box input::placeholder {
    color: var(--color-text-pebble);
    font-weight: 600;
  }

  .filter-tabs {
    display: flex;
    gap: var(--space-xs);
    border-bottom: 2px solid rgba(26, 26, 26, 0.06);
  }
  .filter-tabs button {
    padding: 10px 16px;
    border: none;
    background: none;
    font-size: var(--text-sm);
    font-weight: 700;
    font-family: inherit;
    color: rgba(26, 26, 26, 0.45);
    cursor: pointer;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    transition: all 0.2s;
    min-height: 44px;
    white-space: nowrap;
  }
  .filter-tabs button:hover {
    color: var(--color-text-ink);
  }
  .filter-tabs button.active {
    color: var(--color-brand-persimmon);
    border-bottom-color: var(--color-brand-persimmon);
  }

  .summary-row {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: var(--space-md);
  }
  .sum-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    border-radius: 10px;
    font-size: var(--text-xs);
    font-weight: 800;
    letter-spacing: 0.02em;
  }
  .sum-chip svg {
    flex-shrink: 0;
  }
  .sum-chip--danger {
    background: var(--color-error-bg);
    color: var(--color-error-fg);
  }
  .sum-chip--warn {
    background: var(--color-warning-bg);
    color: var(--color-warning-fg);
  }
  .sum-chip--ok {
    background: var(--color-success-bg);
    color: var(--color-success-fg);
  }

  .table-wrap {
    overflow-x: auto;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
  }
  table {
    width: 100%;
    border-collapse: collapse;
    font-size: var(--text-sm);
  }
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
  th.th-num {
    text-align: right;
  }
  td {
    padding: 14px var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.04);
  }
  tbody tr {
    transition: background 0.12s;
  }
  tbody tr:hover {
    background: var(--color-field-mist);
  }
  .td-name {
    font-weight: 700;
    max-width: 220px;
  }
  .td-name-main {
    display: block;
  }
  .td-sub {
    display: block;
    margin-top: 4px;
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .td-muted {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .src-pill {
    display: inline-flex;
    align-items: center;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    line-height: 1;
  }
  .src-pill--menu {
    background: #ede9fe;
    color: #7c3aed;
  }
  .src-pill--catalog {
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .th-action {
    width: 1%;
    white-space: nowrap;
  }
  .td-action {
    text-align: right;
    vertical-align: middle;
  }
  .btn-row {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 8px 14px;
    border-radius: 12px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-ink);
    cursor: pointer;
    transition: border-color 0.15s, color 0.15s, background 0.15s;
    white-space: nowrap;
  }
  .btn-row:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
    background: rgba(227, 66, 52, 0.06);
  }
  .td-mono {
    font-family: ui-monospace, monospace;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
  }
  .td-num {
    font-weight: 900;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  .td-unit {
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .td-date {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    white-space: nowrap;
  }

  .expired-row {
    background: var(--color-error-bg);
  }
  .expired-row:hover {
    background: #fde2e2;
  }
  .urgent-row {
    background: var(--color-warning-bg);
  }
  .urgent-row:hover {
    background: #ffedd5;
  }

  .badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    border-radius: 8px;
    font-weight: 900;
    font-size: var(--text-xs);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .badge svg {
    flex-shrink: 0;
  }
  .badge--success {
    background: var(--color-success-bg);
    color: var(--color-success-fg);
  }
  .badge--warning {
    background: var(--color-warning-bg);
    color: var(--color-warning-fg);
  }
  .badge--error {
    background: var(--color-error-bg);
    color: var(--color-error-fg);
  }
  .badge--neutral {
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }

  .items-empty {
    text-align: center;
    padding: 60px var(--space-2xl);
  }
  .empty-icon {
    display: flex;
    justify-content: center;
    color: var(--color-text-pebble);
    opacity: 0.55;
    margin-bottom: var(--space-sm);
  }
  .empty-icon--ok {
    color: var(--color-success-fg);
    opacity: 0.45;
  }
  .items-empty h3 {
    font-size: 22px;
    font-weight: 900;
    margin: var(--space-md) 0 var(--space-sm);
  }
  .items-empty p {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin: 0;
  }

  .sk-root {
    padding: var(--space-md) 0;
  }
  .sk {
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-sm);
    animation: sk-shimmer 1.8s ease-in-out infinite;
  }
  .sk-card {
    border-radius: var(--radius-bento-md);
  }
  @keyframes sk-shimmer {
    0%,
    100% {
      opacity: 1;
    }
    50% {
      opacity: 0.4;
    }
  }

  @media (max-width: 768px) {
    .hero {
      padding: var(--space-lg);
      flex-direction: column;
      align-items: flex-start;
    }
    .hero-right {
      width: 100%;
      justify-content: space-between;
    }
    .filter-tabs {
      flex-wrap: wrap;
    }
    .toolbar-actions {
      width: 100%;
      justify-content: stretch;
    }
    .search-box {
      max-width: none;
    }
  }
</style>
