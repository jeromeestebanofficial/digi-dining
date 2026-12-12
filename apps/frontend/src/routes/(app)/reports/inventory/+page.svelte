<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { onDestroy, onMount, tick } from 'svelte';
  import { reportService } from '$lib/services/report.service';
  import { inventoryService } from '$lib/services/inventory.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import type { DailyInventorySnapshot, InventoryReport, VarianceEntry } from '$lib/types';

  let isLoading = true;
  let report: InventoryReport | null = null;
  let openingSnapshot: DailyInventorySnapshot[] = [];
  let stockSnapshot: DailyInventorySnapshot[] = [];
  let stockRows: DailyInventorySnapshot[] = [];
  let varianceRows: VarianceEntry[] = [];
  let openingClosingCanvasEl: HTMLCanvasElement | null = null;
  let openingClosingChart: { destroy: () => void } | null = null;
  let varianceCanvasEl: HTMLCanvasElement | null = null;
  let varianceChart: { destroy: () => void } | null = null;
  let openingClosingRows: {
    id: string;
    name: string;
    unit: string;
    opening: number;
    closing: number;
    drop: number;
  }[] = [];
  let toast: { msg: string; type: 'success' | 'error' } | null = null;
  let usageCanvasEl: HTMLCanvasElement | null = null;
  let usageChart: { destroy: () => void } | null = null;
  let stockCanvasEl: HTMLCanvasElement | null = null;
  let stockChart: { destroy: () => void } | null = null;
  let exportingPdf = false;
  let exportingExcel = false;

  let dateFrom = new Date(Date.now() - 7 * 86400000).toISOString().split('T')[0];
  let dateTo = new Date().toISOString().split('T')[0];

  onMount(() => { loadReport(); });
  onDestroy(() => {
    openingClosingChart?.destroy();
    varianceChart?.destroy();
    usageChart?.destroy();
    stockChart?.destroy();
    openingClosingChart = null;
    varianceChart = null;
    usageChart = null;
    stockChart = null;
  });

  async function loadReport() {
    if (!$activeBranch?.id) return;
    isLoading = true;
    try {
      const [reportRes, openingSnapshotRes, snapshotRes, varianceRes] = await Promise.all([
        reportService.getInventoryReport({
          branch_id: $activeBranch.id,
          from: dateFrom,
          to: dateTo,
        }),
        inventoryService.getSnapshot($activeBranch.id, dateFrom).catch(() => ({ data: [] as DailyInventorySnapshot[] })),
        inventoryService.getSnapshot($activeBranch.id, dateTo).catch(() => ({ data: [] as DailyInventorySnapshot[] })),
        inventoryService.varianceReport($activeBranch.id, dateTo).catch(() => ({ data: [] as VarianceEntry[] })),
      ]);
      report = reportRes;
      openingSnapshot = openingSnapshotRes.data ?? [];
      stockSnapshot = snapshotRes.data ?? [];
      varianceRows = varianceRes.data ?? [];
    } catch {
      showToast('Failed to load inventory report', 'error');
    } finally {
      isLoading = false;
    }
  }

  function showToast(msg: string, type: 'success' | 'error' = 'success') {
    toast = { msg, type };
    setTimeout(() => (toast = null), 3000);
  }

  function shortLabel(label: string, max = 20): string {
    return label.length > max ? `${label.slice(0, max - 1)}...` : label;
  }

  function triggerDownload(blob: Blob, filename: string) {
    const href = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = href;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(href);
  }

  async function handleExport(format: 'pdf' | 'csv') {
    if (!$activeBranch?.id) {
      showToast('Please select a branch first', 'error');
      return;
    }
    if (format === 'pdf') exportingPdf = true;
    else exportingExcel = true;
    try {
      const blob = await reportService.exportInventoryReport(
        { branch_id: $activeBranch.id, from: dateFrom, to: dateTo },
        format
      );
      const safeBranch = ($activeBranch?.name ?? 'branch').toLowerCase().replace(/[^a-z0-9]+/g, '-');
      const ext = format === 'pdf' ? 'pdf' : 'csv';
      triggerDownload(blob, `inventory-report-${safeBranch}-${dateFrom}-${dateTo}.${ext}`);
    } catch {
      showToast(`Failed to download ${format === 'pdf' ? 'PDF' : 'Excel'}`, 'error');
    } finally {
      exportingPdf = false;
      exportingExcel = false;
    }
  }

  async function renderUsageChart() {
    if (!report || !usageCanvasEl) return;
    const rows = report.usage_by_item ?? [];
    if (rows.length === 0) {
      usageChart?.destroy();
      usageChart = null;
      return;
    }

    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const topRows = rows.slice(0, 12);

    usageChart?.destroy();
    usageChart = new ChartCtor(usageCanvasEl, {
      type: 'bar',
      data: {
        labels: topRows.map((r) => shortLabel(r.name)),
        datasets: [
          {
            label: 'Used',
            data: topRows.map((r) => r.used),
            backgroundColor: 'rgba(227, 66, 52, 0.36)',
            borderColor: 'rgba(227, 66, 52, 0.9)',
            borderWidth: 1.2,
            borderRadius: 6,
            maxBarThickness: 32,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              title: (items: any[]) => topRows[Number(items?.[0]?.dataIndex ?? -1)]?.name ?? '',
              label: (ctx: any) => {
                const idx = Number(ctx.dataIndex ?? -1);
                const row = topRows[idx];
                return row ? `Used: ${row.used} ${row.unit}` : '';
              },
            },
          },
        },
        scales: {
          y: { beginAtZero: true, ticks: { precision: 0 } },
          x: { grid: { display: false } },
        },
      },
    } as any);
  }

  function snapshotItemName(row: DailyInventorySnapshot): string {
    return row.inventory_item?.catalog_item?.name ?? row.inventory_item?.menu_item?.name ?? 'Item';
  }

  function snapshotUnit(row: DailyInventorySnapshot): string {
    return row.inventory_item?.unit ?? 'pc';
  }

  $: stockRows = [...stockSnapshot].sort((a, b) => Number(b.closing_quantity ?? 0) - Number(a.closing_quantity ?? 0));
  $: openingClosingRows = (() => {
    const byId = new Map<
      string,
      {
        id: string;
        name: string;
        unit: string;
        opening: number;
        closing: number;
        drop: number;
      }
    >();

    for (const row of openingSnapshot) {
      const id = String(row.inventory_item_id);
      byId.set(id, {
        id,
        name: snapshotItemName(row),
        unit: snapshotUnit(row),
        opening: Number(row.closing_quantity ?? 0),
        closing: 0,
        drop: 0,
      });
    }

    for (const row of stockSnapshot) {
      const id = String(row.inventory_item_id);
      const existing = byId.get(id);
      if (existing) {
        existing.closing = Number(row.closing_quantity ?? 0);
        existing.drop = Math.max(0, existing.opening - existing.closing);
      } else {
        byId.set(id, {
          id,
          name: snapshotItemName(row),
          unit: snapshotUnit(row),
          opening: 0,
          closing: Number(row.closing_quantity ?? 0),
          drop: 0,
        });
      }
    }

    return [...byId.values()].sort((a, b) => b.drop - a.drop || b.opening - a.opening);
  })();

  async function renderStockChart() {
    if (!stockCanvasEl) return;
    if (stockRows.length === 0) {
      stockChart?.destroy();
      stockChart = null;
      return;
    }
    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const topRows = stockRows.slice(0, 12);
    stockChart?.destroy();
    stockChart = new ChartCtor(stockCanvasEl, {
      type: 'bar',
      data: {
        labels: topRows.map((r) => shortLabel(snapshotItemName(r))),
        datasets: [
          {
            label: 'Quantity on hand',
            data: topRows.map((r) => Number(r.closing_quantity ?? 0)),
            backgroundColor: 'rgba(15, 23, 42, 0.32)',
            borderColor: 'rgba(15, 23, 42, 0.88)',
            borderWidth: 1.2,
            borderRadius: 6,
            maxBarThickness: 32,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              title: (items: any[]) => snapshotItemName(topRows[Number(items?.[0]?.dataIndex ?? -1)]),
              label: (ctx: any) => {
                const idx = Number(ctx.dataIndex ?? -1);
                const row = topRows[idx];
                return row ? `On hand: ${Number(row.closing_quantity ?? 0)} ${snapshotUnit(row)}` : '';
              },
            },
          },
        },
        scales: {
          y: { beginAtZero: true },
          x: { grid: { display: false } },
        },
      },
    } as any);
  }

  async function renderOpeningClosingChart() {
    if (!openingClosingCanvasEl) return;
    if (openingClosingRows.length === 0) {
      openingClosingChart?.destroy();
      openingClosingChart = null;
      return;
    }
    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const topRows = openingClosingRows.slice(0, 12);
    openingClosingChart?.destroy();
    openingClosingChart = new ChartCtor(openingClosingCanvasEl, {
      type: 'bar',
      data: {
        labels: topRows.map((r) => shortLabel(r.name)),
        datasets: [
          {
            label: 'Opening stock',
            data: topRows.map((r) => r.opening),
            backgroundColor: 'rgba(99, 102, 241, 0.40)',
            borderColor: 'rgba(99, 102, 241, 0.92)',
            borderWidth: 1.2,
            borderRadius: 6,
            maxBarThickness: 28,
          },
          {
            label: 'Closing stock',
            data: topRows.map((r) => r.closing),
            backgroundColor: 'rgba(15, 23, 42, 0.34)',
            borderColor: 'rgba(15, 23, 42, 0.92)',
            borderWidth: 1.2,
            borderRadius: 6,
            maxBarThickness: 28,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        plugins: {
          legend: { position: 'bottom' },
          tooltip: {
            callbacks: {
              title: (items: any[]) => topRows[Number(items?.[0]?.dataIndex ?? -1)]?.name ?? '',
              afterBody: (items: any[]) => {
                const row = topRows[Number(items?.[0]?.dataIndex ?? -1)];
                return row ? `Drop/usage: ${row.drop} ${row.unit}` : '';
              },
            },
          },
        },
        scales: {
          y: { beginAtZero: true, ticks: { precision: 0 } },
          x: { grid: { display: false } },
        },
      },
    } as any);
  }

  function varianceItemName(entry: VarianceEntry): string {
    return entry.inventory_item?.catalog_item?.name ?? entry.inventory_item?.menu_item?.name ?? 'Item';
  }

  function varianceUnit(entry: VarianceEntry): string {
    return entry.inventory_item?.unit ?? 'pc';
  }

  function varianceValue(entry: VarianceEntry): number {
    return Number(entry.usage_variance ?? 0);
  }

  async function renderVarianceChart() {
    if (!varianceCanvasEl) return;
    if (varianceRows.length === 0) {
      varianceChart?.destroy();
      varianceChart = null;
      return;
    }
    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const topRows = [...varianceRows]
      .sort((a, b) => Math.abs(varianceValue(b)) - Math.abs(varianceValue(a)))
      .slice(0, 12);

    varianceChart?.destroy();
    varianceChart = new ChartCtor(varianceCanvasEl, {
      type: 'bar',
      data: {
        labels: topRows.map((r) => shortLabel(varianceItemName(r))),
        datasets: [
          {
            label: 'Variance',
            data: topRows.map((r) => varianceValue(r)),
            backgroundColor: topRows.map((r) =>
              varianceValue(r) < 0 ? 'rgba(227, 66, 52, 0.38)' : 'rgba(245, 158, 11, 0.34)'
            ),
            borderColor: topRows.map((r) =>
              varianceValue(r) < 0 ? 'rgba(227, 66, 52, 0.92)' : 'rgba(245, 158, 11, 0.92)'
            ),
            borderWidth: 1.2,
            borderRadius: 6,
            maxBarThickness: 30,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              title: (items: any[]) => topRows[Number(items?.[0]?.dataIndex ?? -1)]?.inventory_item?.catalog_item?.name
                ?? topRows[Number(items?.[0]?.dataIndex ?? -1)]?.inventory_item?.menu_item?.name
                ?? '',
              label: (ctx: any) => {
                const idx = Number(ctx.dataIndex ?? -1);
                const row = topRows[idx];
                if (!row) return '';
                const expected = Number(row.theoretical_usage ?? 0);
                const actual = Number(row.actual_usage ?? 0);
                const variance = varianceValue(row);
                const unit = varianceUnit(row);
                return `Expected: ${expected} ${unit} | Actual: ${actual} ${unit} | Variance: ${variance} ${unit}`;
              },
            },
          },
        },
        scales: {
          y: { beginAtZero: false },
          x: { grid: { display: false } },
        },
      },
    } as any);
  }

  $: if (report && usageCanvasEl) {
    void report.usage_by_item;
    void tick().then(() => renderUsageChart());
  }
  $: if (stockCanvasEl) {
    void stockRows;
    void tick().then(() => renderStockChart());
  }
  $: if (openingClosingCanvasEl) {
    void openingClosingRows;
    void tick().then(() => renderOpeningClosingChart());
  }
  $: if (varianceCanvasEl) {
    void varianceRows;
    void tick().then(() => renderVarianceChart());
  }
</script>

<svelte:head>
  <title>Inventory Report | DigiDining</title>
</svelte:head>

{#if toast}
  <div class="dd-toast {toast.type}" in:fly={{ y: 20, duration: 300 }} out:fade>
    {toast.msg}
  </div>
{/if}

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to reports" on:click={() => goto('/reports')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <main class="page-scroll-area">
    <div class="report-canvas">

      <section class="report-hero bento-item" in:fly={{ y: 20, duration: 500 }}>
        <div>
          <span class="kicker">Reports & Analytics</span>
          <h1 class="hero-title">Inventory Report</h1>
          <p class="hero-sub">{$activeBranch?.name ?? 'All Branches'}</p>
        </div>
        <div class="date-controls">
          <div class="date-field">
            <label for="from">From</label>
            <input id="from" type="date" bind:value={dateFrom} />
          </div>
          <div class="date-field">
            <label for="to">To</label>
            <input id="to" type="date" bind:value={dateTo} />
          </div>
          <button class="btn-primary" on:click={loadReport}>Apply</button>
          <button
            class="btn-primary btn-export"
            on:click={() => handleExport('csv')}
            disabled={exportingExcel || exportingPdf}
            aria-label="Download Excel"
          >
            {exportingExcel ? 'Exporting Excel...' : 'Download Excel'}
          </button>
          <button
            class="btn-primary btn-export"
            on:click={() => handleExport('pdf')}
            disabled={exportingPdf || exportingExcel}
            aria-label="Download PDF"
          >
            {exportingPdf ? 'Exporting PDF...' : 'Download PDF'}
          </button>
        </div>
      </section>

      {#if isLoading}
        <div class="loading-state bento-item">Loading report...</div>
      {:else if report}
        <!-- Variance (Critical) -->
        <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 50 }}>
          <div class="card-title"><h3>Variance (Critical) - {dateTo}</h3></div>
          {#if varianceRows.length > 0}
            <div class="variance-chart-wrap">
              <canvas class="variance-chart" bind:this={varianceCanvasEl}></canvas>
            </div>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Expected stock (system)</th>
                    <th>Actual stock (physical/usage)</th>
                    <th>Variance</th>
                    <th>Unit</th>
                  </tr>
                </thead>
                <tbody>
                  {#each varianceRows as entry}
                    <tr>
                      <td class="fw-bold">{varianceItemName(entry)}</td>
                      <td>{Number(entry.theoretical_usage ?? 0)}</td>
                      <td>{Number(entry.actual_usage ?? 0)}</td>
                      <td class:danger-text={varianceValue(entry) < 0} class:warn-text={varianceValue(entry) > 0}>
                        {varianceValue(entry)}
                      </td>
                      <td>{varianceUnit(entry)}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          {:else}
            <div class="empty-state">No variance data available for {dateTo}.</div>
          {/if}
        </section>

        <!-- Opening vs Closing Stock -->
        <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 60 }}>
          <div class="card-title"><h3>Opening vs Closing Stock ({dateFrom} to {dateTo})</h3></div>
          {#if openingClosingRows.length > 0}
            <div class="opening-closing-chart-wrap">
              <canvas class="opening-closing-chart" bind:this={openingClosingCanvasEl}></canvas>
            </div>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Opening stock</th>
                    <th>Closing stock</th>
                    <th>Drop / Usage</th>
                    <th>Unit</th>
                  </tr>
                </thead>
                <tbody>
                  {#each openingClosingRows as row}
                    <tr>
                      <td class="fw-bold">{row.name}</td>
                      <td>{row.opening}</td>
                      <td>{row.closing}</td>
                      <td class:warn-text={row.drop > 0}>{row.drop}</td>
                      <td>{row.unit}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          {:else}
            <div class="empty-state">No opening/closing stock data for this date range.</div>
          {/if}
        </section>

        <!-- Current Stock Levels -->
        <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 70 }}>
          <div class="card-title"><h3>Current Stock Levels ({dateTo})</h3></div>
          {#if stockRows.length > 0}
            <div class="stock-chart-wrap">
              <canvas class="stock-chart" bind:this={stockCanvasEl}></canvas>
            </div>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Quantity on hand</th>
                    <th>Unit</th>
                  </tr>
                </thead>
                <tbody>
                  {#each stockRows as row}
                    <tr>
                      <td class="fw-bold">{snapshotItemName(row)}</td>
                      <td>{Number(row.closing_quantity ?? 0)}</td>
                      <td>{snapshotUnit(row)}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          {:else}
            <div class="empty-state">No stock snapshot available for {dateTo}.</div>
          {/if}
        </section>

        <!-- Low Stock Items -->
        <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 100 }}>
          <div class="card-title"><h3>Low Stock & Out of Stock ({report.low_stock_items.length})</h3></div>
          {#if report.low_stock_items.length > 0}
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Current Qty</th>
                    <th>Threshold</th>
                    <th>Unit</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {#each report.low_stock_items as item}
                    <tr>
                      <td class="fw-bold">{item.catalog_item?.name ?? item.menu_item?.name ?? 'Item'}</td>
                      <td class:danger-text={item.quantity <= 0} class:warn-text={item.quantity > 0}>{item.quantity}</td>
                      <td>{item.low_stock_threshold ?? '—'}</td>
                      <td>{item.unit}</td>
                      <td>
                        {#if item.quantity <= 0}
                          <span class="status-pill danger">Out of Stock</span>
                        {:else}
                          <span class="status-pill warning">Low Stock</span>
                        {/if}
                      </td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          {:else}
            <div class="empty-state">All items are well stocked.</div>
          {/if}
        </section>

        <!-- Usage by Item -->
        <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 200 }}>
          <div class="card-title"><h3>Stock Usage ({dateFrom} to {dateTo})</h3></div>
          {#if report.usage_by_item.length > 0}
            <div class="usage-chart-wrap">
              <canvas class="usage-chart" bind:this={usageCanvasEl}></canvas>
            </div>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Used</th>
                    <th>Unit</th>
                  </tr>
                </thead>
                <tbody>
                  {#each report.usage_by_item as entry}
                    <tr>
                      <td class="fw-bold">{entry.name}</td>
                      <td>{entry.used}</td>
                      <td>{entry.unit}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          {:else}
            <div class="empty-state">No stock usage in this period.</div>
          {/if}
        </section>
      {/if}
    </div>
  </main>
</div>

<style>
  .report-canvas { display: flex; flex-direction: column; gap: 20px; max-width: 1200px; margin: 0 auto; }

  .report-hero { display: flex; justify-content: space-between; align-items: flex-end; flex-wrap: wrap; gap: 20px; background: var(--color-nav-slate); color: var(--color-text-inverse); border: none; }
  .hero-title { font-size: 34px; font-weight: 900; margin: var(--space-sm) 0; letter-spacing: -1px; color: var(--color-text-inverse); }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.55; font-weight: 600; }

  .date-controls { display: flex; gap: 10px; align-items: flex-end; }
  .date-field { display: flex; flex-direction: column; gap: 4px; }
  .date-field label { font-size: var(--text-xs); font-weight: 700; opacity: 0.6; }
  .date-field input { background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.2); color: var(--color-text-inverse); padding: 8px 12px; border-radius: 10px; font-family: inherit; font-size: var(--text-sm); font-weight: 600; min-height: 44px; }
  .btn-export { min-height: 44px; white-space: nowrap; }

  .card-title h3 { font-size: var(--text-base); font-weight: 800; margin: 0 0 var(--space-md); }
  .usage-chart-wrap {
    width: 100%;
    height: 280px;
    min-height: 280px;
    position: relative;
    margin-bottom: var(--space-md);
  }
  .usage-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .stock-chart-wrap {
    width: 100%;
    height: 280px;
    min-height: 280px;
    position: relative;
    margin-bottom: var(--space-md);
  }
  .stock-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .opening-closing-chart-wrap {
    width: 100%;
    height: 300px;
    min-height: 300px;
    position: relative;
    margin-bottom: var(--space-md);
  }
  .opening-closing-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .variance-chart-wrap {
    width: 100%;
    height: 300px;
    min-height: 300px;
    position: relative;
    margin-bottom: var(--space-md);
  }
  .variance-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .table-wrap { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: var(--text-xs); font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; color: var(--color-text-pebble); padding: 10px 14px; border-bottom: 2px solid var(--color-stroke-sand); }
  td { padding: 12px 14px; font-size: var(--text-sm); font-weight: 600; border-bottom: 1px solid var(--color-stroke-sand); }
  .fw-bold { font-weight: 800; }
  .danger-text { color: var(--color-error-fg); font-weight: 900; }
  .warn-text { color: var(--color-warning-fg); font-weight: 900; }

  .status-pill { display: inline-block; padding: 4px 10px; border-radius: 8px; font-size: var(--text-xs); font-weight: 800; }
  .status-pill.danger { background: var(--color-error-bg); color: var(--color-error-fg); }
  .status-pill.warning { background: var(--color-warning-bg); color: var(--color-warning-fg); }

  .loading-state { text-align: center; padding: 40px; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-pebble); }
  .empty-state { background: var(--color-field-mist); border-radius: 12px; padding: 24px; text-align: center; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-pebble); }

  .dd-toast { position: fixed; bottom: 30px; right: 30px; z-index: 2000; background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 14px 20px; border-radius: 14px; font-size: var(--text-sm); font-weight: 700; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
  .dd-toast.error { background: var(--color-brand-persimmon); }

  @media (max-width: 900px) {
    .report-hero { flex-direction: column; align-items: flex-start; }
    .date-controls { flex-wrap: wrap; }
    .usage-chart-wrap { height: 240px; min-height: 240px; }
    .stock-chart-wrap { height: 240px; min-height: 240px; }
    .opening-closing-chart-wrap { height: 250px; min-height: 250px; }
    .variance-chart-wrap { height: 250px; min-height: 250px; }
  }
</style>
