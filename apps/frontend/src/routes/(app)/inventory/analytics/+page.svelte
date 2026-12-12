<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { inventoryService } from '$lib/services/inventory.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { WasteAnalytics, VarianceEntry, DailyInventorySnapshot, InventoryStats, InventoryAnalyticsResponse, WasteForecastItem } from '$lib/types';

  type TabId = 'overview' | 'waste' | 'variance' | 'snapshot' | 'cogs' | 'forecast';
  let activeTab: TabId = 'overview';
  let isLoading = false;

  let branchId: string | undefined;
  const unsub = activeBranch.subscribe((b) => { branchId = b?.id; });

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  let stats: InventoryStats | null = null;

  let wasteData: WasteAnalytics | null = null;
  let wasteFrom = '';
  let wasteTo = '';

  let varianceEntries: VarianceEntry[] = [];
  let varianceDate = new Date().toISOString().split('T')[0];

  let snapshots: DailyInventorySnapshot[] = [];
  let snapshotDate = new Date().toISOString().split('T')[0];

  let analyticsData: InventoryAnalyticsResponse | null = null;
  let analyticsFrom = '';
  let analyticsTo = '';
  let analyticsGranularity: 'day' | 'week' | 'month' = 'day';

  let forecastItems: WasteForecastItem[] = [];
  let forecastLookback = 14;

  onMount(() => {
    const now = new Date();
    wasteTo = now.toISOString().split('T')[0];
    analyticsTo = now.toISOString().split('T')[0];
    const weekAgo = new Date(now.getTime() - 7 * 24 * 60 * 60 * 1000);
    const thirtyAgo = new Date(now.getTime() - 30 * 24 * 60 * 60 * 1000);
    wasteFrom = weekAgo.toISOString().split('T')[0];
    analyticsFrom = thirtyAgo.toISOString().split('T')[0];
    loadTab();
    return unsub;
  });

  function switchTab(t: TabId) {
    activeTab = t;
    loadTab();
  }

  async function loadTab() {
    if (!branchId) return;
    isLoading = true;
    try {
      if (activeTab === 'overview') {
        const [statsRes, wasteRes, varianceRes, snapRes] = await Promise.all([
          inventoryService.getStats(branchId),
          inventoryService.wasteAnalytics(branchId, wasteFrom || undefined, wasteTo || undefined),
          inventoryService.varianceReport(branchId, varianceDate),
          inventoryService.getSnapshot(branchId, snapshotDate),
        ]);
        stats = statsRes.data;
        wasteData = wasteRes.data;
        varianceEntries = varianceRes.data ?? [];
        snapshots = snapRes.data ?? [];
      } else if (activeTab === 'waste') {
        const [wasteRes, statsRes] = await Promise.all([
          inventoryService.wasteAnalytics(branchId, wasteFrom || undefined, wasteTo || undefined),
          inventoryService.getStats(branchId),
        ]);
        wasteData = wasteRes.data;
        stats = statsRes.data;
      } else if (activeTab === 'variance') {
        const res = await inventoryService.varianceReport(branchId, varianceDate);
        varianceEntries = res.data ?? [];
      } else if (activeTab === 'snapshot') {
        const res = await inventoryService.getSnapshot(branchId, snapshotDate);
        snapshots = res.data ?? [];
      } else if (activeTab === 'cogs') {
        const res = await inventoryService.getAnalytics({
          branch_id: branchId,
          from: analyticsFrom,
          to: analyticsTo,
          granularity: analyticsGranularity,
        });
        analyticsData = res.data;
      } else if (activeTab === 'forecast') {
        const res = await inventoryService.getWasteForecast(branchId, forecastLookback);
        forecastItems = res.data ?? [];
      }
    } catch (e: any) {
      console.error('Analytics load error:', e);
    } finally {
      isLoading = false;
    }
  }

  /* ── Waste computed data ── */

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
  $: avgDailyWaste = wasteDayEntries.length > 0 ? (wasteData?.total_quantity ?? 0) / wasteDayEntries.length : 0;
  $: maxDayQty = Math.max(...wasteDayEntries.map(([, d]) => d.quantity), 1);
  $: peakWasteDay = wasteDayEntries.reduce<[string, number]>((max, [day, d]) => d.quantity > max[1] ? [day, d.quantity] : max, ['', 0]);

  /* ── Donut chart segments ── */
  const DONUT_COLORS = ['var(--color-brand-persimmon)', '#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#84cc16'];

  interface DonutSegment { reason: string; qty: number; pct: number; offset: number; color: string; }

  $: donutSegments = (() => {
    let offset = 0;
    return wasteReasons.map(([reason, data], i): DonutSegment => {
      const pct = (data.quantity / wasteReasonTotal) * 100;
      const seg = { reason, qty: data.quantity, pct, offset, color: DONUT_COLORS[i % DONUT_COLORS.length] };
      offset += pct;
      return seg;
    });
  })();

  /* ── Variance computed data ── */
  $: varianceOverCount = varianceEntries.filter(e => e.usage_variance != null && e.usage_variance > 0.5).length;
  $: varianceUnderCount = varianceEntries.filter(e => e.usage_variance != null && e.usage_variance < -0.5).length;
  $: varianceOkCount = varianceEntries.filter(e => e.usage_variance != null && Math.abs(e.usage_variance) <= 0.5).length;
  $: varianceTotal = varianceOkCount + varianceOverCount + varianceUnderCount || 1;
  $: varOkPct = (varianceOkCount / varianceTotal) * 100;
  $: varOverPct = (varianceOverCount / varianceTotal) * 100;
  $: varUnderPct = (varianceUnderCount / varianceTotal) * 100;
  $: totalVarianceAbs = varianceEntries.reduce((s, e) => s + Math.abs(e.usage_variance ?? 0), 0);
  $: sortedVariance = [...varianceEntries].sort((a, b) => Math.abs(b.usage_variance ?? 0) - Math.abs(a.usage_variance ?? 0)).slice(0, 10);
  $: maxVarianceAbs = Math.max(...sortedVariance.map(e => Math.abs(e.usage_variance ?? 0)), 1);

  /* ── Snapshot computed data ── */
  $: totalSnapshotValue = snapshots.reduce((s, snap) => s + Number(snap.closing_value), 0);
  $: topSnapItems = [...snapshots].sort((a, b) => Number(b.closing_value) - Number(a.closing_value)).slice(0, 8);
  $: maxSnapValue = Math.max(...topSnapItems.map(s => Number(s.closing_value)), 1);

  function fmtDate(d: string): string {
    return new Date(d).toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
  }

  function itemName(entry: VarianceEntry): string {
    return entry.inventory_item.display_name ?? entry.inventory_item.menu_item?.name ?? entry.inventory_item.catalog_item?.name ?? 'Item';
  }

  function snapName(snap: DailyInventorySnapshot): string {
    return snap.inventory_item?.display_name ?? snap.inventory_item?.menu_item?.name ?? snap.inventory_item?.catalog_item?.name ?? 'Item';
  }
</script>

<svelte:head>
  <title>Inventory Analytics | DigiDining</title>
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
        <h1 class="hero-title">Analytics & Reports</h1>
        <p class="hero-sub">Visual insights into waste trends, stock accuracy, daily snapshots, and inventory health.</p>
      </div>
      <div class="hero-icon">
        <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1.5"><path d="M18 20V10M12 20V4M6 20v-6"/></svg>
      </div>
    </section>

    <section class="tab-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
      <button class:active={activeTab === 'overview'} on:click={() => switchTab('overview')}>Overview</button>
      <button class:active={activeTab === 'waste'} on:click={() => switchTab('waste')}>Waste Analytics</button>
      <button class:active={activeTab === 'variance'} on:click={() => switchTab('variance')}>Variance Report</button>
      <button class:active={activeTab === 'snapshot'} on:click={() => switchTab('snapshot')}>Daily Snapshot</button>
      <button class:active={activeTab === 'cogs'} on:click={() => switchTab('cogs')}>COGS & Turnover</button>
      <button class:active={activeTab === 'forecast'} on:click={() => switchTab('forecast')}>Waste Forecast</button>
    </section>

    {#if isLoading}
      <div class="sk-root" in:fade>
        <div class="sk-grid">
          {#each Array(4) as _}
            <div class="sk sk-summary"></div>
          {/each}
        </div>
        <div class="sk sk-chart"></div>
        <div class="sk sk-table"></div>
      </div>

    <!-- ══════════════════════════════════════════════ -->
    <!--                  OVERVIEW TAB                  -->
    <!-- ══════════════════════════════════════════════ -->
    {:else if activeTab === 'overview'}
      <div class="tab-content" in:fly={{ y: 10, duration: 300 }}>

        <!-- KPI Cards -->
        <div class="kpi-grid">
          <div class="kpi-card bento-item">
            <div class="kpi-icon kpi-icon--blue">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
            </div>
            <span class="kpi-num">{stats?.total ?? 0}</span>
            <span class="kpi-lbl">Total Items Tracked</span>
          </div>
          <div class="kpi-card bento-item">
            <div class="kpi-icon kpi-icon--orange">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <span class="kpi-num kpi-num--warn">{stats?.lowStock ?? 0}</span>
            <span class="kpi-lbl">Low Stock Items</span>
          </div>
          <div class="kpi-card bento-item">
            <div class="kpi-icon kpi-icon--red">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728L5.636 5.636"/></svg>
            </div>
            <span class="kpi-num kpi-num--danger">{stats?.oos ?? 0}</span>
            <span class="kpi-lbl">Out of Stock</span>
          </div>
          <div class="kpi-card bento-item">
            <div class="kpi-icon kpi-icon--amber">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <span class="kpi-num kpi-num--warn">{stats?.expiring ?? 0}</span>
            <span class="kpi-lbl">Expiring Soon</span>
          </div>
        </div>

        <!-- Overview charts side by side -->
        <div class="overview-grid">
          <!-- Waste Donut mini -->
          <div class="chart-card bento-item">
            <div class="cc-header">
              <h3 class="cc-title">Waste Breakdown</h3>
              <span class="cc-sub">{wasteFrom} — {wasteTo}</span>
            </div>
            {#if wasteReasons.length > 0}
              <div class="donut-mini-wrap">
                <svg viewBox="0 0 42 42" class="donut-svg">
                  <circle cx="21" cy="21" r="15.9" fill="none" stroke="var(--color-field-mist)" stroke-width="5"/>
                  {#each donutSegments as seg}
                    <circle cx="21" cy="21" r="15.9" fill="none"
                      stroke={seg.color} stroke-width="5"
                      stroke-dasharray="{seg.pct} {100 - seg.pct}"
                      stroke-dashoffset="{-seg.offset}"
                      stroke-linecap="round"
                      class="donut-seg"/>
                  {/each}
                  <text x="21" y="19.5" class="donut-center-num" text-anchor="middle" dominant-baseline="middle">{wasteData?.total_quantity?.toFixed(0) ?? 0}</text>
                  <text x="21" y="24" class="donut-center-lbl" text-anchor="middle" dominant-baseline="middle">wasted</text>
                </svg>
                <div class="donut-legend">
                  {#each donutSegments.slice(0, 5) as seg}
                    <div class="legend-item">
                      <span class="legend-dot" style="background:{seg.color}"></span>
                      <span class="legend-text">{seg.reason}</span>
                      <span class="legend-pct">{seg.pct.toFixed(0)}%</span>
                    </div>
                  {/each}
                </div>
              </div>
            {:else}
              <div class="chart-empty">No waste data for this period</div>
            {/if}
          </div>

          <!-- Variance mini -->
          <div class="chart-card bento-item">
            <div class="cc-header">
              <h3 class="cc-title">Variance Summary</h3>
              <span class="cc-sub">{varianceDate}</span>
            </div>
            {#if varianceEntries.length > 0}
              <div class="var-ring-wrap">
                <svg viewBox="0 0 42 42" class="donut-svg">
                  <circle cx="21" cy="21" r="15.9" fill="none" stroke="var(--color-field-mist)" stroke-width="5"/>
                  <circle cx="21" cy="21" r="15.9" fill="none" stroke="var(--color-success-fg)" stroke-width="5"
                    stroke-dasharray="{varOkPct} {100 - varOkPct}" stroke-dashoffset="0" class="donut-seg"/>
                  <circle cx="21" cy="21" r="15.9" fill="none" stroke="var(--color-warning-fg)" stroke-width="5"
                    stroke-dasharray="{varOverPct} {100 - varOverPct}" stroke-dashoffset="{-varOkPct}" class="donut-seg"/>
                  <circle cx="21" cy="21" r="15.9" fill="none" stroke="var(--color-error-fg)" stroke-width="5"
                    stroke-dasharray="{varUnderPct} {100 - varUnderPct}" stroke-dashoffset="{-(varOkPct + varOverPct)}" class="donut-seg"/>
                  <text x="21" y="19.5" class="donut-center-num" text-anchor="middle" dominant-baseline="middle">{varianceEntries.length}</text>
                  <text x="21" y="24" class="donut-center-lbl" text-anchor="middle" dominant-baseline="middle">items</text>
                </svg>
                <div class="donut-legend">
                  <div class="legend-item">
                    <span class="legend-dot" style="background:var(--color-success-fg)"></span>
                    <span class="legend-text">On Target</span>
                    <span class="legend-pct">{varianceOkCount}</span>
                  </div>
                  <div class="legend-item">
                    <span class="legend-dot" style="background:var(--color-warning-fg)"></span>
                    <span class="legend-text">Over Count</span>
                    <span class="legend-pct">{varianceOverCount}</span>
                  </div>
                  <div class="legend-item">
                    <span class="legend-dot" style="background:var(--color-error-fg)"></span>
                    <span class="legend-text">Under Count</span>
                    <span class="legend-pct">{varianceUnderCount}</span>
                  </div>
                </div>
              </div>
            {:else}
              <div class="chart-empty">No variance data for this date</div>
            {/if}
          </div>

          <!-- Snapshot value card -->
          <div class="chart-card bento-item">
            <div class="cc-header">
              <h3 class="cc-title">Inventory Value</h3>
              <span class="cc-sub">{snapshotDate}</span>
            </div>
            {#if snapshots.length > 0}
              <div class="value-hero">
                <span class="value-big">{$moneyDisplay.format(totalSnapshotValue)}</span>
                <span class="value-sub">Closing value across {snapshots.length} items</span>
              </div>
              <div class="mini-bars">
                {#each topSnapItems.slice(0, 5) as snap}
                  <div class="mini-bar-row">
                    <span class="mb-name">{snapName(snap)}</span>
                    <div class="mb-track">
                      <div class="mb-fill mb-fill--teal" style="width:{(Number(snap.closing_value) / maxSnapValue) * 100}%"></div>
                    </div>
                    <span class="mb-val">{$moneyDisplay.format(snap.closing_value)}</span>
                  </div>
                {/each}
              </div>
            {:else}
              <div class="chart-empty">No snapshot for this date</div>
            {/if}
          </div>
        </div>
      </div>

    <!-- ══════════════════════════════════════════════ -->
    <!--              WASTE ANALYTICS TAB               -->
    <!-- ══════════════════════════════════════════════ -->
    {:else if activeTab === 'waste'}
      <div class="tab-content" in:fly={{ y: 10, duration: 300 }}>
        <div class="date-filter">
          <div class="field-inline">
            <label for="w-from">From</label>
            <input id="w-from" type="date" bind:value={wasteFrom} on:change={loadTab} />
          </div>
          <div class="field-inline">
            <label for="w-to">To</label>
            <input id="w-to" type="date" bind:value={wasteTo} on:change={loadTab} />
          </div>
        </div>

        {#if wasteData}
          <!-- Summary KPIs -->
          <div class="kpi-grid kpi-grid--3">
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--red">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
              </div>
              <span class="kpi-num kpi-num--danger">{wasteData.total_quantity.toFixed(1)}</span>
              <span class="kpi-lbl">Total Units Wasted</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--red">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1"/></svg>
              </div>
              <span class="kpi-num kpi-num--danger">{$moneyDisplay.format(wasteData.total_cost)}</span>
              <span class="kpi-lbl">Total Waste Cost</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--orange">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
              </div>
              <span class="kpi-num">{avgDailyWaste.toFixed(1)}</span>
              <span class="kpi-lbl">Avg Daily Waste</span>
            </div>
          </div>

          <!-- Charts Row -->
          <div class="charts-row">
            <!-- Donut: Waste by Reason -->
            {#if wasteReasons.length > 0}
              <div class="chart-card bento-item chart-card--wide">
                <div class="cc-header">
                  <h3 class="cc-title">Waste by Reason</h3>
                  <span class="cc-sub">{wasteReasons.length} categories</span>
                </div>
                <div class="donut-wrap">
                  <svg viewBox="0 0 42 42" class="donut-svg donut-svg--lg">
                    <circle cx="21" cy="21" r="15.9" fill="none" stroke="var(--color-field-mist)" stroke-width="4"/>
                    {#each donutSegments as seg}
                      <circle cx="21" cy="21" r="15.9" fill="none"
                        stroke={seg.color} stroke-width="4"
                        stroke-dasharray="{seg.pct} {100 - seg.pct}"
                        stroke-dashoffset="{-seg.offset}"
                        stroke-linecap="round"
                        class="donut-seg"/>
                    {/each}
                    <text x="21" y="18" class="donut-center-num donut-center-num--lg" text-anchor="middle" dominant-baseline="middle">{wasteData.total_quantity.toFixed(0)}</text>
                    <text x="21" y="24.5" class="donut-center-lbl" text-anchor="middle" dominant-baseline="middle">units wasted</text>
                  </svg>
                  <div class="donut-legend donut-legend--full">
                    {#each donutSegments as seg}
                      <div class="legend-item">
                        <span class="legend-dot" style="background:{seg.color}"></span>
                        <span class="legend-text">{seg.reason}</span>
                        <span class="legend-pct">{seg.pct.toFixed(1)}%</span>
                        <span class="legend-qty">{seg.qty.toFixed(1)} units</span>
                      </div>
                    {/each}
                  </div>
                </div>
              </div>
            {/if}

            <!-- Vertical Bar Chart: Waste by Day -->
            {#if wasteDayEntries.length > 0}
              <div class="chart-card bento-item chart-card--wide">
                <div class="cc-header">
                  <h3 class="cc-title">Daily Waste Trend</h3>
                  <span class="cc-sub">Peak: {peakWasteDay[0] ? fmtDate(peakWasteDay[0]) : '—'} ({peakWasteDay[1].toFixed(1)})</span>
                </div>
                <div class="bar-chart">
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
                      {#each wasteDayEntries as [day, data], i}
                        <div class="bar-col" title="{fmtDate(day)}: {data.quantity.toFixed(1)} units ({data.count} entries)">
                          <div class="bar-stick" style="height:{(data.quantity / maxDayQty) * 100}%">
                            <span class="bar-tip">{data.quantity.toFixed(0)}</span>
                          </div>
                          <span class="bar-x-label">{new Date(day).toLocaleDateString(undefined, { weekday: 'narrow', day: 'numeric' })}</span>
                        </div>
                      {/each}
                    </div>
                  </div>
                </div>
              </div>
            {/if}
          </div>

          <!-- Detailed Table -->
          {#if wasteDayEntries.length > 0}
            <div class="analytics-section">
              <h3 class="as-title">Daily Waste Detail</h3>
              <div class="table-wrap">
                <table class="table-recipes">
                  <thead>
                    <tr>
                      <th>Date</th>
                      <th>Entries</th>
                      <th>Quantity Wasted</th>
                      <th>% of Total</th>
                      <th>Trend</th>
                    </tr>
                  </thead>
                  <tbody>
                    {#each wasteDayEntries as [day, data]}
                      <tr in:fade={{ duration: 150 }}>
                        <td class="td-name">{fmtDate(day)}</td>
                        <td>{data.count}</td>
                        <td class="td-qty text-danger">{data.quantity.toFixed(1)}</td>
                        <td>{((data.quantity / (wasteData?.total_quantity || 1)) * 100).toFixed(1)}%</td>
                        <td>
                          <div class="inline-bar">
                            <div class="inline-bar-fill" style="width:{(data.quantity / maxDayQty) * 100}%"></div>
                          </div>
                        </td>
                      </tr>
                    {/each}
                  </tbody>
                </table>
              </div>
            </div>
          {/if}

        {:else}
          <div class="items-empty bento-item">
            <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5" opacity="0.3"><path d="M18 20V10M12 20V4M6 20v-6"/></svg>
            <h3>No waste data</h3>
            <p>Log waste entries from the Waste page to see analytics here.</p>
          </div>
        {/if}
      </div>

    <!-- ══════════════════════════════════════════════ -->
    <!--              VARIANCE REPORT TAB               -->
    <!-- ══════════════════════════════════════════════ -->
    {:else if activeTab === 'variance'}
      <div class="tab-content" in:fly={{ y: 10, duration: 300 }}>
        <div class="date-filter">
          <div class="field-inline">
            <label for="v-date">Report Date</label>
            <input id="v-date" type="date" bind:value={varianceDate} on:change={loadTab} />
          </div>
        </div>

        {#if varianceEntries.length === 0}
          <div class="items-empty bento-item">
            <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5" opacity="0.3"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
            <h3>No variance data</h3>
            <p>Perform physical counts and sales to generate variance reports.</p>
          </div>
        {:else}

          <!-- Variance KPI Cards -->
          <div class="kpi-grid">
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--blue">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
              </div>
              <span class="kpi-num">{varianceEntries.length}</span>
              <span class="kpi-lbl">Items Checked</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--green">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
              </div>
              <span class="kpi-num kpi-num--success">{varianceOkCount}</span>
              <span class="kpi-lbl">On Target</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--orange">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
              </div>
              <span class="kpi-num kpi-num--warn">{varianceOverCount}</span>
              <span class="kpi-lbl">Over Count</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--red">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 17h8m0 0V9m0 8l-8-8-4 4-6-6"/></svg>
              </div>
              <span class="kpi-num kpi-num--danger">{varianceUnderCount}</span>
              <span class="kpi-lbl">Under Count</span>
            </div>
          </div>

          <!-- Top Variances Chart -->
          {#if sortedVariance.length > 0}
            <div class="chart-card bento-item">
              <div class="cc-header">
                <h3 class="cc-title">Top Variance Items</h3>
                <span class="cc-sub">Largest discrepancies first</span>
              </div>
              <div class="h-bars">
                {#each sortedVariance as entry}
                  {@const v = entry.usage_variance ?? 0}
                  {@const isNeg = v < 0}
                  <div class="h-bar-row">
                    <span class="h-bar-label">{itemName(entry)}</span>
                    <div class="h-bar-track">
                      <div class="h-bar-center"></div>
                      {#if isNeg}
                        <div class="h-bar-fill h-bar-fill--neg" style="width:{(Math.abs(v) / maxVarianceAbs) * 50}%; right:50%;"></div>
                      {:else}
                        <div class="h-bar-fill h-bar-fill--pos" style="width:{(Math.abs(v) / maxVarianceAbs) * 50}%; left:50%;"></div>
                      {/if}
                    </div>
                    <span class="h-bar-val" class:text-danger={isNeg} class:text-success={!isNeg}>
                      {v > 0 ? '+' : ''}{v.toFixed(1)}
                    </span>
                  </div>
                {/each}
              </div>
            </div>
          {/if}

          <!-- Detailed Table -->
          <div class="analytics-section">
            <h3 class="as-title">Full Variance Report</h3>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Theoretical</th>
                    <th>Actual</th>
                    <th>Variance</th>
                    <th>Sold</th>
                    <th>Wasted</th>
                    <th>Adjustments</th>
                  </tr>
                </thead>
                <tbody>
                  {#each varianceEntries as entry (entry.inventory_item.id)}
                    <tr in:fade={{ duration: 150 }}>
                      <td class="td-name">{itemName(entry)}</td>
                      <td>{entry.theoretical_usage?.toFixed(1) ?? '—'}</td>
                      <td>{entry.actual_usage?.toFixed(1) ?? '—'}</td>
                      <td>
                        {#if entry.usage_variance != null}
                          <span class="badge {entry.usage_variance < -0.5 ? 'badge--error' : entry.usage_variance > 0.5 ? 'badge--warning' : 'badge--success'}">
                            {entry.usage_variance > 0 ? '+' : ''}{entry.usage_variance.toFixed(1)}
                          </span>
                        {:else}
                          —
                        {/if}
                      </td>
                      <td>{entry.total_sold}</td>
                      <td class="text-danger">{entry.total_waste}</td>
                      <td>{entry.adjustments}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          </div>
        {/if}
      </div>

    <!-- ══════════════════════════════════════════════ -->
    <!--              DAILY SNAPSHOT TAB                -->
    <!-- ══════════════════════════════════════════════ -->
    {:else if activeTab === 'snapshot'}
      <div class="tab-content" in:fly={{ y: 10, duration: 300 }}>
        <div class="date-filter">
          <div class="field-inline">
            <label for="s-date">Snapshot Date</label>
            <input id="s-date" type="date" bind:value={snapshotDate} on:change={loadTab} />
          </div>
        </div>

        {#if snapshots.length === 0}
          <div class="items-empty bento-item">
            <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5" opacity="0.3"><path d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"/><circle cx="12" cy="13" r="3"/></svg>
            <h3>No snapshot for this date</h3>
            <p>Snapshots are generated nightly. Select a past date to view.</p>
          </div>
        {:else}

          <!-- Snapshot KPIs -->
          <div class="kpi-grid kpi-grid--3">
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--blue">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
              </div>
              <span class="kpi-num">{snapshots.length}</span>
              <span class="kpi-lbl">Items Tracked</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--green">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1"/></svg>
              </div>
              <span class="kpi-num kpi-num--success">{$moneyDisplay.format(totalSnapshotValue)}</span>
              <span class="kpi-lbl">Total Closing Value</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--amber">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </div>
              <span class="kpi-num">{new Date(snapshotDate).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}</span>
              <span class="kpi-lbl">Snapshot Date</span>
            </div>
          </div>

          <!-- Top Items by Value -->
          {#if topSnapItems.length > 0}
            <div class="chart-card bento-item">
              <div class="cc-header">
                <h3 class="cc-title">Top Items by Closing Value</h3>
                <span class="cc-sub">Highest-value stock on hand</span>
              </div>
              <div class="h-bars">
                {#each topSnapItems as snap}
                  <div class="h-bar-row">
                    <span class="h-bar-label">{snapName(snap)}</span>
                    <div class="h-bar-track h-bar-track--full">
                      <div class="h-bar-fill h-bar-fill--teal" style="width:{(Number(snap.closing_value) / maxSnapValue) * 100}%"></div>
                    </div>
                    <span class="h-bar-val">{$moneyDisplay.format(snap.closing_value)}</span>
                  </div>
                {/each}
              </div>
            </div>
          {/if}

          <!-- Snapshot Table -->
          <div class="analytics-section">
            <h3 class="as-title">Full Snapshot</h3>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Closing Qty</th>
                    <th>Closing Value</th>
                    <th>% of Total</th>
                    <th>Distribution</th>
                  </tr>
                </thead>
                <tbody>
                  {#each snapshots as snap (snap.id)}
                    <tr in:fade={{ duration: 150 }}>
                      <td class="td-name">{snapName(snap)}</td>
                      <td class="td-qty">{Number(snap.closing_quantity).toFixed(1)}</td>
                      <td class="td-cost">{$moneyDisplay.format(snap.closing_value)}</td>
                      <td>{((Number(snap.closing_value) / (totalSnapshotValue || 1)) * 100).toFixed(1)}%</td>
                      <td>
                        <div class="inline-bar">
                          <div class="inline-bar-fill inline-bar-fill--teal" style="width:{(Number(snap.closing_value) / maxSnapValue) * 100}%"></div>
                        </div>
                      </td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          </div>
        {/if}
      </div>

    <!-- ══════════════════════════════════════════════ -->
    <!--           COGS & TURNOVER TAB                  -->
    <!-- ══════════════════════════════════════════════ -->
    {:else if activeTab === 'cogs'}
      <div class="tab-content" in:fly={{ y: 10, duration: 300 }}>
        <div class="date-filter">
          <div class="field-inline">
            <label for="a-from">From</label>
            <input id="a-from" type="date" bind:value={analyticsFrom} on:change={loadTab} />
          </div>
          <div class="field-inline">
            <label for="a-to">To</label>
            <input id="a-to" type="date" bind:value={analyticsTo} on:change={loadTab} />
          </div>
          <div class="field-inline">
            <label for="a-gran">Bucket</label>
            <select id="a-gran" bind:value={analyticsGranularity} on:change={loadTab} class="field-select">
              <option value="day">Day</option>
              <option value="week">Week</option>
              <option value="month">Month</option>
            </select>
          </div>
        </div>

        {#if !analyticsData}
          <div class="items-empty bento-item">
            <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5" opacity="0.3"><path d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
            <h3>No analytics data</h3>
            <p>Select a date range with received purchase orders to compute COGS.</p>
          </div>
        {:else}
          {@const s = analyticsData.summary}
          <!-- Summary KPIs -->
          <div class="kpi-grid">
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--blue">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
              </div>
              <span class="kpi-num">{$moneyDisplay.format(s.cogs)}</span>
              <span class="kpi-lbl">Net COGS</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--green">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
              </div>
              <span class="kpi-num">{s.turnover !== null ? s.turnover.toFixed(2) : '—'}</span>
              <span class="kpi-lbl">Inventory Turnover</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--orange">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1"/></svg>
              </div>
              <span class="kpi-num {s.variance_dollars >= 0 ? 'kpi-num--success' : 'kpi-num--danger'}">
                {s.variance_dollars >= 0 ? '+' : ''}{$moneyDisplay.format(Math.abs(s.variance_dollars))}
              </span>
              <span class="kpi-lbl">Recipe Variance $</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--amber">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
              </div>
              <span class="kpi-num">{$moneyDisplay.format(s.cogs_stocktake)}</span>
              <span class="kpi-lbl">Stocktake Adjustment</span>
            </div>
          </div>

          <!-- COGS by Category chart -->
          {#if analyticsData.byCategoryDate.cogs.datasets.length > 0}
            {@const cogsSeries = analyticsData.byCategoryDate.cogs}
            {@const cogsMax = Math.max(...cogsSeries.datasets.flatMap(d => d.data), 1)}
            <div class="chart-card bento-item">
              <div class="cc-header">
                <h3 class="cc-title">COGS by Category</h3>
                <span class="cc-sub">{analyticsFrom} — {analyticsTo}</span>
              </div>
              <div class="analytics-section">
                {#each cogsSeries.datasets as ds}
                  <div class="category-row">
                    <span class="category-label">{ds.label}</span>
                    <div class="category-bars">
                      {#each ds.data as val, i}
                        {#if val > 0}
                          <div class="cat-bar-col" title={`${cogsSeries.labels[i]}: ${$moneyDisplay.format(val)}`}>
                            <div class="cat-bar-fill" style="height:{(val / cogsMax) * 60}px; background: var(--color-brand-persimmon);"></div>
                            <span class="cat-bar-lbl">{cogsSeries.labels[i]?.slice(5)}</span>
                          </div>
                        {/if}
                      {/each}
                    </div>
                    <span class="category-total">{$moneyDisplay.format(ds.data.reduce((a, b) => a + b, 0))}</span>
                  </div>
                {/each}
              </div>
            </div>
          {/if}

          <!-- Shrinkage by Category chart -->
          {#if analyticsData.byCategoryDate.variance_dollars.datasets.length > 0}
            {@const lossSeries = analyticsData.byCategoryDate.variance_dollars}
            <div class="chart-card bento-item">
              <div class="cc-header">
                <h3 class="cc-title">Shrinkage by Category</h3>
                <span class="cc-sub">Waste + negative adjustments in $</span>
              </div>
              <div class="h-bars">
                {#each lossSeries.datasets as ds}
                  {@const total = ds.data.reduce((a, b) => a + b, 0)}
                  {@const allTotal = lossSeries.datasets.reduce((s, d) => s + d.data.reduce((a, b) => a + b, 0), 0) || 1}
                  <div class="h-bar-row">
                    <span class="h-bar-label">{ds.label}</span>
                    <div class="h-bar-track h-bar-track--full">
                      <div class="h-bar-fill h-bar-fill--neg" style="width:{(total / allTotal) * 100}%; right:0; left:auto; border-radius:6px;"></div>
                    </div>
                    <span class="h-bar-val text-danger">{$moneyDisplay.format(total)}</span>
                  </div>
                {/each}
              </div>
            </div>
          {/if}
        {/if}
      </div>

    <!-- ══════════════════════════════════════════════ -->
    <!--           WASTE FORECAST TAB                   -->
    <!-- ══════════════════════════════════════════════ -->
    {:else if activeTab === 'forecast'}
      <div class="tab-content" in:fly={{ y: 10, duration: 300 }}>
        <div class="date-filter">
          <div class="field-inline">
            <label for="f-lookback">Lookback (days)</label>
            <input id="f-lookback" type="number" min="1" max="90" bind:value={forecastLookback} on:change={loadTab} style="width:80px;" />
          </div>
        </div>

        {#if forecastItems.length === 0}
          <div class="items-empty bento-item">
            <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5" opacity="0.3"><path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <h3>No at-risk lots</h3>
            <p>All active lots are expected to be consumed before their best-before dates, or no sales history is available for forecasting.</p>
          </div>
        {:else}
          <!-- Summary KPIs -->
          {@const totalAtRisk = forecastItems.reduce((s, i) => s + i.at_risk_quantity, 0)}
          {@const avgReduction = forecastItems.reduce((s, i) => s + i.suggested_po_reduction_percent, 0) / forecastItems.length}
          <div class="kpi-grid kpi-grid--3">
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--red">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
              </div>
              <span class="kpi-num kpi-num--danger">{forecastItems.length}</span>
              <span class="kpi-lbl">At-Risk Lots</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--orange">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
              </div>
              <span class="kpi-num kpi-num--warn">{totalAtRisk.toFixed(1)}</span>
              <span class="kpi-lbl">Total At-Risk Qty</span>
            </div>
            <div class="kpi-card bento-item">
              <div class="kpi-icon kpi-icon--amber">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 17h8m0 0V9m0 8l-8-8-4 4-6-6"/></svg>
              </div>
              <span class="kpi-num">{avgReduction.toFixed(1)}%</span>
              <span class="kpi-lbl">Avg PO Reduction</span>
            </div>
          </div>

          <!-- Forecast Table -->
          <div class="analytics-section">
            <h3 class="as-title">At-Risk Lots</h3>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Category</th>
                    <th>Best Before</th>
                    <th>At-Risk Qty</th>
                    <th>Suggested PO Reduction</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  {#each forecastItems as item (item.lot_id)}
                    <tr in:fade={{ duration: 150 }}>
                      <td class="td-name">{item.name ?? '—'}</td>
                      <td>{item.category_key}</td>
                      <td>{new Date(item.best_before_date).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}</td>
                      <td class="td-qty text-danger">{item.at_risk_quantity.toFixed(2)} {item.quantity_uom}</td>
                      <td>
                        <span class="badge {item.suggested_po_reduction_percent >= 10 ? 'badge--error' : item.suggested_po_reduction_percent >= 5 ? 'badge--warning' : 'badge--success'}">
                          -{item.suggested_po_reduction_percent}%
                        </span>
                      </td>
                      <td class="forecast-msg">{item.message}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          </div>
        {/if}
      </div>
    {/if}
  </div>
</div>

<style>
  /* ── Hero ── */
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

  /* ── Tabs ── */
  .tab-row {
    display: flex; gap: var(--space-xs); margin-bottom: var(--space-lg);
    border-bottom: 2px solid rgba(26,26,26,0.06); overflow-x: auto;
  }
  .tab-row button {
    padding: 10px 20px; border: none; background: none;
    font-size: var(--text-sm); font-weight: 700; font-family: inherit;
    color: rgba(26,26,26,0.45); cursor: pointer;
    border-bottom: 2px solid transparent; margin-bottom: -2px;
    transition: all 0.2s; min-height: 44px; white-space: nowrap;
  }
  .tab-row button:hover { color: var(--color-text-ink); }
  .tab-row button.active { color: var(--color-brand-persimmon); border-bottom-color: var(--color-brand-persimmon); }

  .tab-content { display: flex; flex-direction: column; gap: var(--space-lg); }

  /* ── Date Filter ── */
  .date-filter { display: flex; gap: var(--space-md); flex-wrap: wrap; margin-bottom: var(--space-sm); }
  .field-inline { display: flex; align-items: center; gap: var(--space-sm); }
  .field-inline label { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.06em; white-space: nowrap; }
  .field-inline input {
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    padding: 10px 14px; border-radius: var(--radius-bento-sm);
    font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    color: var(--color-text-ink); outline: none; transition: border-color 0.15s;
  }
  .field-inline input:focus { border-color: var(--color-brand-persimmon); }

  /* ── KPI Cards ── */
  .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--space-md); }
  .kpi-grid--3 { grid-template-columns: repeat(3, 1fr); }
  .kpi-card { display: flex; flex-direction: column; align-items: center; text-align: center; padding: var(--space-lg) var(--space-md); gap: var(--space-xs); }
  .kpi-icon { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; margin-bottom: var(--space-xs); }
  .kpi-icon--blue { background: rgba(59,130,246,0.1); color: #3b82f6; }
  .kpi-icon--green { background: rgba(16,185,129,0.1); color: #10b981; }
  .kpi-icon--orange { background: rgba(245,158,11,0.1); color: #f59e0b; }
  .kpi-icon--amber { background: rgba(245,158,11,0.1); color: #d97706; }
  .kpi-icon--red { background: rgba(239,68,68,0.1); color: #ef4444; }
  .kpi-num { font-size: 28px; font-weight: 900; line-height: 1.2; color: var(--color-text-ink); }
  .kpi-num--danger { color: var(--color-error-fg); }
  .kpi-num--warn { color: var(--color-warning-fg); }
  .kpi-num--success { color: var(--color-success-fg); }
  .kpi-lbl { font-size: var(--text-xs); font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--color-text-pebble); }

  /* ── Chart Cards ── */
  .overview-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--space-md); }
  .charts-row { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-md); }
  .chart-card { padding: var(--space-lg); }
  .chart-card--wide { min-height: 280px; }
  .cc-header { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: var(--space-md); }
  .cc-title { font-size: var(--text-base); font-weight: 900; margin: 0; }
  .cc-sub { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; }
  .chart-empty { text-align: center; padding: var(--space-2xl) var(--space-md); color: var(--color-text-pebble); font-weight: 600; font-size: var(--text-sm); }

  /* ── Donut Chart ── */
  .donut-wrap, .donut-mini-wrap, .var-ring-wrap { display: flex; align-items: center; gap: var(--space-lg); }
  .donut-svg { width: 140px; height: 140px; flex-shrink: 0; transform: rotate(-90deg); }
  .donut-svg--lg { width: 180px; height: 180px; }
  .donut-seg { transition: stroke-dasharray 0.6s ease, stroke-dashoffset 0.6s ease; }
  .donut-center-num { font-size: 7px; font-weight: 900; fill: var(--color-text-ink); transform: rotate(90deg); transform-origin: center; }
  .donut-center-num--lg { font-size: 8px; }
  .donut-center-lbl { font-size: 3px; fill: var(--color-text-pebble); font-weight: 700; transform: rotate(90deg); transform-origin: center; }
  .donut-legend { display: flex; flex-direction: column; gap: 6px; flex: 1; min-width: 0; }
  .donut-legend--full { gap: 8px; }
  .legend-item { display: flex; align-items: center; gap: var(--space-sm); font-size: var(--text-xs); }
  .legend-dot { width: 10px; height: 10px; border-radius: 3px; flex-shrink: 0; }
  .legend-text { font-weight: 700; flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .legend-pct { font-weight: 800; color: var(--color-text-pebble); flex-shrink: 0; }
  .legend-qty { font-weight: 600; color: var(--color-text-pebble); font-size: 11px; flex-shrink: 0; }

  /* ── Value Hero (Snapshot overview card) ── */
  .value-hero { text-align: center; margin-bottom: var(--space-md); }
  .value-big { display: block; font-size: 32px; font-weight: 900; color: var(--color-success-fg); line-height: 1.2; }
  .value-sub { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; }

  /* ── Mini Bars (overview snapshot card) ── */
  .mini-bars { display: flex; flex-direction: column; gap: 6px; }
  .mini-bar-row { display: flex; align-items: center; gap: var(--space-sm); }
  .mb-name { width: 80px; font-size: 11px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex-shrink: 0; }
  .mb-track { flex: 1; height: 14px; background: var(--color-field-mist); border-radius: 4px; overflow: hidden; }
  .mb-fill { height: 100%; border-radius: 4px; transition: width 0.5s ease; min-width: 3px; }
  .mb-fill--teal { background: #10b981; }
  .mb-val { font-size: 11px; font-weight: 800; color: var(--color-text-pebble); min-width: 40px; text-align: right; }

  /* ── Vertical Bar Chart (waste by day) ── */
  .bar-chart { display: flex; gap: 0; height: 220px; }
  .bar-chart-y { display: flex; flex-direction: column; justify-content: space-between; align-items: flex-end; padding: 0 var(--space-sm) 24px 0; width: 36px; flex-shrink: 0; }
  .bar-chart-y span { font-size: 10px; font-weight: 700; color: var(--color-text-pebble); }
  .bar-chart-area { flex: 1; position: relative; display: flex; flex-direction: column; }
  .bar-chart-gridlines { position: absolute; inset: 0; display: flex; flex-direction: column; justify-content: space-between; padding-bottom: 24px; pointer-events: none; }
  .gridline { height: 1px; background: rgba(26,26,26,0.06); }
  .bar-chart-bars { display: flex; align-items: flex-end; gap: 3px; flex: 1; padding-bottom: 24px; position: relative; }
  .bar-col { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; min-width: 0; }
  .bar-stick {
    width: 100%; max-width: 36px; border-radius: 6px 6px 2px 2px;
    background: var(--color-brand-persimmon); transition: height 0.5s ease;
    position: relative; min-height: 3px;
  }
  .bar-tip { position: absolute; top: -18px; left: 50%; transform: translateX(-50%); font-size: 10px; font-weight: 800; color: var(--color-text-pebble); white-space: nowrap; }
  .bar-x-label { font-size: 10px; font-weight: 700; color: var(--color-text-pebble); margin-top: 6px; white-space: nowrap; }

  /* ── Horizontal Bars (variance + snapshot) ── */
  .h-bars { display: flex; flex-direction: column; gap: 10px; }
  .h-bar-row { display: flex; align-items: center; gap: var(--space-md); }
  .h-bar-label { width: 120px; font-size: var(--text-xs); font-weight: 700; flex-shrink: 0; text-align: right; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .h-bar-track { flex: 1; height: 24px; background: var(--color-field-mist); border-radius: 6px; overflow: hidden; position: relative; }
  .h-bar-track--full { position: relative; }
  .h-bar-center { position: absolute; left: 50%; top: 0; bottom: 0; width: 1px; background: rgba(26,26,26,0.15); }
  .h-bar-fill { height: 100%; border-radius: 6px; position: absolute; top: 0; transition: width 0.5s ease; min-width: 3px; }
  .h-bar-fill--neg { background: var(--color-error-fg); border-radius: 6px 0 0 6px; }
  .h-bar-fill--pos { background: var(--color-warning-fg); border-radius: 0 6px 6px 0; }
  .h-bar-fill--teal { background: #10b981; position: relative; }
  .h-bar-val { font-size: var(--text-xs); font-weight: 900; min-width: 50px; text-align: right; }

  /* ── Inline Bar (table cells) ── */
  .inline-bar { height: 8px; background: var(--color-field-mist); border-radius: 4px; overflow: hidden; min-width: 60px; max-width: 120px; }
  .inline-bar-fill { height: 100%; background: var(--color-brand-persimmon); border-radius: 4px; transition: width 0.4s ease; min-width: 2px; }
  .inline-bar-fill--teal { background: #10b981; }

  /* ── Table ── */
  .analytics-section { display: flex; flex-direction: column; gap: var(--space-md); }
  .as-title { font-size: var(--text-base); font-weight: 900; margin: 0; }
  .table-wrap { overflow-x: auto; border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-md); background: var(--color-surface-pure); }
  table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  th { text-align: left; padding: 12px var(--space-md); font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: rgba(26,26,26,0.4); border-bottom: 1px solid rgba(26,26,26,0.06); }
  td { padding: 14px var(--space-md); border-bottom: 1px solid rgba(26,26,26,0.04); }
  tbody tr { transition: background 0.12s; }
  tbody tr:hover { background: var(--color-field-mist); }
  .td-name { font-weight: 700; }
  .td-qty { font-weight: 900; }
  .td-cost { font-weight: 800; font-variant-numeric: tabular-nums; }
  .text-danger { color: var(--color-error-fg); }
  .text-success { color: var(--color-success-fg); }

  .badge { display: inline-flex; align-items: center; gap: 4px; padding: 4px 10px; border-radius: 8px; font-weight: 900; font-size: var(--text-xs); text-transform: uppercase; letter-spacing: 0.04em; }
  .badge--success { background: var(--color-success-bg); color: var(--color-success-fg); }
  .badge--warning { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .badge--error { background: var(--color-error-bg); color: var(--color-error-fg); }

  /* ── COGS category bars ── */
  .field-select {
    background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand);
    padding: 10px 14px; border-radius: var(--radius-bento-sm);
    font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    color: var(--color-text-ink); outline: none; cursor: pointer;
  }
  .category-row { display: flex; align-items: flex-end; gap: var(--space-md); margin-bottom: var(--space-sm); }
  .category-label { width: 110px; font-size: var(--text-xs); font-weight: 700; flex-shrink: 0; text-align: right; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .category-bars { display: flex; gap: 2px; align-items: flex-end; flex: 1; height: 64px; }
  .cat-bar-col { display: flex; flex-direction: column; align-items: center; gap: 2px; flex: 1; max-width: 40px; }
  .cat-bar-fill { width: 100%; border-radius: 4px 4px 2px 2px; min-height: 3px; transition: height 0.4s ease; }
  .cat-bar-lbl { font-size: 9px; font-weight: 700; color: var(--color-text-pebble); white-space: nowrap; }
  .category-total { font-size: var(--text-xs); font-weight: 900; min-width: 64px; text-align: right; color: var(--color-text-pebble); }

  /* ── Forecast table ── */
  .forecast-msg { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; max-width: 320px; }

  /* ── Empty State ── */
  .items-empty { text-align: center; padding: 60px var(--space-2xl); }
  .items-empty h3 { font-size: 22px; font-weight: 900; margin: var(--space-md) 0 var(--space-sm); }
  .items-empty p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }

  /* ── Skeleton ── */
  .sk-root { padding: var(--space-md) 0; display: flex; flex-direction: column; gap: var(--space-md); }
  .sk { background: var(--color-field-mist); border-radius: var(--radius-bento-sm); animation: sk-shimmer 1.8s ease-in-out infinite; }
  .sk-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--space-md); }
  .sk-summary { height: 100px; border-radius: var(--radius-bento-md); }
  .sk-chart { height: 250px; border-radius: var(--radius-bento-md); }
  .sk-table { height: 200px; border-radius: var(--radius-bento-md); }
  @keyframes sk-shimmer { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

  /* ── Responsive ── */
  @media (max-width: 1024px) {
    .overview-grid { grid-template-columns: 1fr 1fr; }
    .charts-row { grid-template-columns: 1fr; }
  }
  @media (max-width: 768px) {
    .hero { padding: var(--space-lg); flex-direction: column; }
    .hero-icon { display: none; }
    .kpi-grid { grid-template-columns: repeat(2, 1fr); }
    .kpi-grid--3 { grid-template-columns: 1fr 1fr; }
    .overview-grid { grid-template-columns: 1fr; }
    .donut-wrap, .donut-mini-wrap, .var-ring-wrap { flex-direction: column; align-items: center; }
    .donut-legend { align-items: center; }
    .bar-chart { height: 180px; }
    .h-bar-label { width: 80px; }
    .sk-grid { grid-template-columns: repeat(2, 1fr); }
  }
  @media (max-width: 480px) {
    .kpi-grid, .kpi-grid--3 { grid-template-columns: 1fr; }
    .sk-grid { grid-template-columns: 1fr; }
  }
</style>
