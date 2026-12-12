<script lang="ts">
  import { browser } from '$app/environment';
  import { onDestroy, tick } from 'svelte';
  import type { BranchOpsData } from '$lib/services/dashboard.service';

  export let data: BranchOpsData | null = null;
  export let formatMoney: (amount: number) => string;

  let trendCanvas: HTMLCanvasElement | null = null;
  let aovCanvas: HTMLCanvasElement | null = null;
  let categoryCanvas: HTMLCanvasElement | null = null;
  let hourCanvas: HTMLCanvasElement | null = null;
  let trendChart: { destroy: () => void } | null = null;
  let aovChart: { destroy: () => void } | null = null;
  let categoryChart: { destroy: () => void } | null = null;
  let hourChart: { destroy: () => void } | null = null;

  function aggregateTrend() {
    const rows = data?.sales_trend ?? [];
    return rows.map((r) => ({ label: r.date, sales: r.sales, orders: r.orders, aov: r.aov }));
  }

  async function renderCharts() {
    if (!browser || !data) return;
    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const trend = aggregateTrend();
    const hasTrend = trend.length > 0;

    if (trendCanvas && hasTrend) {
      trendChart?.destroy();
      trendChart = new ChartCtor(trendCanvas, {
        type: 'bar',
        data: {
          labels: trend.map((r) => r.label),
          datasets: [
            {
              type: 'line',
              label: 'Total Sales',
              data: trend.map((r) => r.sales),
              borderColor: 'rgba(15, 23, 42, 0.95)',
              backgroundColor: 'rgba(15, 23, 42, 0.08)',
              borderWidth: 2.5,
              yAxisID: 'y',
              tension: 0.28,
            },
            {
              type: 'bar',
              label: 'Orders',
              data: trend.map((r) => r.orders),
              backgroundColor: 'rgba(227, 66, 52, 0.42)',
              borderColor: 'rgba(227, 66, 52, 0.9)',
              borderWidth: 1.2,
              yAxisID: 'y1',
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: false,
          plugins: { legend: { position: 'bottom' } },
          scales: {
            y: { beginAtZero: true, ticks: { callback: (v: string | number) => formatMoney(Number(v)) } },
            y1: { beginAtZero: true, position: 'right', grid: { drawOnChartArea: false } },
          },
        },
      } as any);
    } else {
      trendChart?.destroy();
      trendChart = null;
    }

    if (aovCanvas && hasTrend) {
      aovChart?.destroy();
      aovChart = new ChartCtor(aovCanvas, {
        type: 'line',
        data: {
          labels: trend.map((r) => r.label),
          datasets: [
            {
              label: 'AOV',
              data: trend.map((r) => r.aov),
              borderColor: 'rgba(5, 150, 105, 0.95)',
              backgroundColor: 'rgba(5, 150, 105, 0.12)',
              borderWidth: 2.2,
              fill: true,
              tension: 0.3,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: false,
          plugins: { legend: { display: false } },
          scales: { y: { beginAtZero: true, ticks: { callback: (v: string | number) => formatMoney(Number(v)) } } },
        },
      } as any);
    } else {
      aovChart?.destroy();
      aovChart = null;
    }

    if (categoryCanvas) {
      const top5 = (data.sales_by_category ?? []).slice(0, 5);
      categoryChart?.destroy();
      categoryChart = new ChartCtor(categoryCanvas, {
        type: 'pie',
        data: {
          labels: top5.map((r) => r.name),
          datasets: [{
            data: top5.map((r) => r.sales),
            backgroundColor: ['rgba(15,23,42,.82)', 'rgba(227,66,52,.78)', 'rgba(5,150,105,.75)', 'rgba(37,99,235,.74)', 'rgba(217,119,6,.74)'],
            borderColor: 'rgba(255,255,255,.95)',
            borderWidth: 2,
          }],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: false,
          plugins: {
            legend: { position: 'bottom' },
            tooltip: { callbacks: { label: (ctx: any) => `${ctx.label}: ${formatMoney(Number(ctx.parsed ?? 0))}` } },
          },
        },
      } as any);
    } else {
      categoryChart?.destroy();
      categoryChart = null;
    }

    const hourRows = data.sales_by_hour ?? [];
    if (hourCanvas && hourRows.length > 0) {
      hourChart?.destroy();
      hourChart = new ChartCtor(hourCanvas, {
        type: 'bar',
        data: {
          labels: hourRows.map((r) => `${String(r.hour).padStart(2, '0')}:00`),
          datasets: [{
            label: 'Sales',
            data: hourRows.map((r) => r.sales),
            backgroundColor: 'rgba(99, 102, 241, 0.42)',
            borderColor: 'rgba(99, 102, 241, 0.9)',
            borderWidth: 1.2,
          }],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: false,
          plugins: { legend: { display: false } },
          scales: { y: { beginAtZero: true, ticks: { callback: (v: string | number) => formatMoney(Number(v)) } } },
        },
      } as any);
    } else {
      hourChart?.destroy();
      hourChart = null;
    }
  }

  $: if (browser && data) {
    void tick().then(() => renderCharts());
  }

  onDestroy(() => {
    trendChart?.destroy();
    aovChart?.destroy();
    categoryChart?.destroy();
    hourChart?.destroy();
  });
</script>

<div class="branch-charts">
  <div class="bc-kpi-grid">
    <div class="bc-kpi">
      <span class="bc-lbl">Total Orders</span>
      <span class="bc-val">{data?.total_orders ?? 0}</span>
    </div>
    <div class="bc-kpi">
      <span class="bc-lbl">Total Sales</span>
      <span class="bc-val">{formatMoney(data?.total_sales ?? 0)}</span>
    </div>
  </div>

  <div class="bc-chart bc-chart-lg bento-card"><span class="bc-title">Total Sales vs Orders</span><div class="bc-canvas-wrap"><canvas bind:this={trendCanvas}></canvas></div></div>
  <div class="bc-two">
    <div class="bc-chart bc-chart-sm bento-card"><span class="bc-title">AOV</span><div class="bc-canvas-wrap"><canvas bind:this={aovCanvas}></canvas></div></div>
    <div class="bc-chart bc-chart-sm bento-card"><span class="bc-title">Sales by Hour</span><div class="bc-canvas-wrap"><canvas bind:this={hourCanvas}></canvas></div></div>
  </div>
  <div class="bc-chart bc-chart-pie bento-card"><span class="bc-title">Sales by Category (Top 5)</span><div class="bc-canvas-wrap"><canvas bind:this={categoryCanvas}></canvas></div></div>
</div>

<style>
  .branch-charts { display: flex; flex-direction: column; gap: var(--space-sm); }
  .bc-kpi-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--space-sm); }
  .bc-kpi { background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-md); padding: var(--space-md); display: flex; flex-direction: column; gap: 4px; box-shadow: var(--shadow-organic); }
  .bc-lbl { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: .06em; }
  .bc-val { font-size: var(--text-2xl); font-weight: 900; color: var(--color-nav-slate-deep); }
  .bc-chart { padding: var(--space-md); display: flex; flex-direction: column; gap: 8px; min-height: 0; background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-md); box-shadow: var(--shadow-organic); }
  .bc-chart-lg { height: 320px; }
  .bc-chart-sm { height: 280px; }
  .bc-chart-pie { height: 340px; }
  .bc-canvas-wrap { position: relative; flex: 1; min-height: 0; }
  .bc-canvas-wrap canvas { width: 100%; height: 100%; display: block; }
  .bc-title { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: .06em; }
  .bc-two { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-sm); }
  @media (max-width: 900px) {
    .bc-two, .bc-kpi-grid { grid-template-columns: 1fr; }
    .bc-chart-lg { height: 280px; }
    .bc-chart-sm { height: 250px; }
    .bc-chart-pie { height: 300px; }
  }
</style>
