<script lang="ts">
  import { onMount, onDestroy } from 'svelte';
  import { platformService, type PlatformMetrics } from '$lib/services/platform.service';

  let metrics = $state<PlatformMetrics | null>(null);
  let error = $state('');
  let loading = $state(true);

  let revenueCanvas = $state<HTMLCanvasElement | null>(null);
  let txCanvas      = $state<HTMLCanvasElement | null>(null);
  let userCanvas    = $state<HTMLCanvasElement | null>(null);

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  let charts: any[] = [];

  function fmt(n: number): string {
    if (n >= 1_000_000) return (n / 1_000_000).toFixed(1) + 'M';
    if (n >= 1_000)     return (n / 1_000).toFixed(1) + 'K';
    return String(n);
  }

  function currency(n: number): string {
    return new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 }).format(n);
  }

  function sign(n: number): string {
    return n > 0 ? `+${n}%` : `${n}%`;
  }

  async function buildCharts(m: PlatformMetrics) {
    const chartAuto = await import('chart.js/auto');
    const Chart = (chartAuto as { default?: typeof import('chart.js').Chart }).default
      ?? (chartAuto as unknown as typeof import('chart.js').Chart);

    charts.forEach(c => c.destroy());
    charts = [];

    const gridColor   = 'rgba(30,41,59,0.8)';
    const tickColor   = '#64748b';
    const fontFamily  = "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif";

    const baseScales = {
      x: {
        grid: { color: gridColor },
        ticks: { color: tickColor, font: { family: fontFamily, size: 11 }, maxTicksLimit: 8 },
      },
      y: {
        grid: { color: gridColor },
        ticks: { color: tickColor, font: { family: fontFamily, size: 11 } },
        beginAtZero: true,
      },
    };

    const baseOptions = {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: { display: false },
        tooltip: {
          backgroundColor: '#0f172a',
          titleColor: '#e4e7ec',
          bodyColor: '#94a3b8',
          borderColor: '#334155',
          borderWidth: 1,
        },
      },
    };

    // Revenue line chart.
    if (revenueCanvas && m.revenue?.timeseries?.length) {
      const labels = m.revenue.timeseries.map(p => p.date);
      const data   = m.revenue.timeseries.map(p => p.value);
      charts.push(new Chart(revenueCanvas, {
        type: 'line',
        data: {
          labels,
          datasets: [{
            data,
            borderColor: '#22d3ee',
            backgroundColor: 'rgba(34,211,238,0.08)',
            fill: true,
            tension: 0.4,
            pointRadius: 2,
            pointHoverRadius: 5,
          }],
        },
        options: { ...baseOptions, scales: baseScales },
      }));
    }

    // Transactions bar chart.
    if (txCanvas && m.transactions?.timeseries?.length) {
      const labels = m.transactions.timeseries.map(p => p.date);
      const data   = m.transactions.timeseries.map(p => p.value);
      charts.push(new Chart(txCanvas, {
        type: 'bar',
        data: {
          labels,
          datasets: [{
            data,
            backgroundColor: 'rgba(99,102,241,0.7)',
            borderColor: '#6366f1',
            borderWidth: 1,
            borderRadius: 3,
          }],
        },
        options: { ...baseOptions, scales: baseScales },
      }));
    }

    // User growth line chart.
    if (userCanvas && m.users?.timeseries?.length) {
      const labels = m.users.timeseries.map(p => p.date);
      const data   = m.users.timeseries.map(p => p.value);
      charts.push(new Chart(userCanvas, {
        type: 'line',
        data: {
          labels,
          datasets: [{
            data,
            borderColor: '#34d399',
            backgroundColor: 'rgba(52,211,153,0.08)',
            fill: true,
            tension: 0.4,
            pointRadius: 2,
            pointHoverRadius: 5,
          }],
        },
        options: { ...baseOptions, scales: baseScales },
      }));
    }
  }

  onMount(async () => {
    try {
      metrics = await platformService.metrics();
    } catch (e) {
      error = (e as Error).message;
    } finally {
      loading = false;
    }
  });

  $effect(() => {
    if (metrics && (revenueCanvas || txCanvas || userCanvas)) {
      buildCharts(metrics);
    }
  });

  onDestroy(() => {
    charts.forEach(c => c.destroy());
  });
</script>

<svelte:head><title>Dashboard | DigiDining Platform</title></svelte:head>

<div class="page">
  <div class="page-header">
    <h1>Platform Dashboard</h1>
    {#if metrics}
      <span class="range-badge">{metrics.range.from} → {metrics.range.to}</span>
    {/if}
  </div>

  {#if loading}
    <div class="skeleton-grid">
      {#each Array(6) as _}
        <div class="skeleton-card"></div>
      {/each}
    </div>
    <div class="skeleton-chart"></div>
    <div class="skeleton-chart"></div>
  {:else if error}
    <div class="empty-state error-state">
      <span class="empty-icon">⚠</span>
      <p>Failed to load metrics</p>
      <span class="empty-detail">{error}</span>
    </div>
  {:else if metrics}

    <!-- KPI row -->
    <div class="kpi-grid">
      <div class="kpi-card">
        <div class="kpi-label">Total Tenants</div>
        <div class="kpi-value">{fmt(metrics.tenants.total)}</div>
        <div class="kpi-sub">{metrics.tenants.active} active · {metrics.tenants.inactive} inactive</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-label">New Signups</div>
        <div class="kpi-value">{fmt(metrics.tenants.signups_range)}</div>
        <div class="kpi-sub kpi-sub--{metrics.tenants.growth_rate >= 0 ? 'pos' : 'neg'}">
          {sign(metrics.tenants.growth_rate)} vs previous period
        </div>
      </div>

      <div class="kpi-card">
        <div class="kpi-label">Total Users</div>
        <div class="kpi-value">{fmt(metrics.users.total)}</div>
        <div class="kpi-sub">{fmt(metrics.users.active)} active (30 d)</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-label">Transactions</div>
        <div class="kpi-value">{fmt(metrics.transactions.total)}</div>
        <div class="kpi-sub">AOV {currency(metrics.transactions.avg_order_value)}</div>
      </div>

      <div class="kpi-card">
        <div class="kpi-label">MRR</div>
        {#if metrics.revenue.source === 'none'}
          <div class="kpi-value kpi-value--muted">—</div>
          <div class="kpi-sub">No invoice data</div>
        {:else}
          <div class="kpi-value">{currency(metrics.revenue.mrr ?? 0)}</div>
          <div class="kpi-sub">Total {currency(metrics.revenue.total_rev ?? 0)}</div>
        {/if}
      </div>

      <div class="kpi-card">
        <div class="kpi-label">Avg Order Value</div>
        {#if metrics.revenue.source === 'none'}
          <div class="kpi-value kpi-value--muted">—</div>
        {:else}
          <div class="kpi-value">{currency(metrics.revenue.avg_order_value ?? 0)}</div>
          <div class="kpi-sub">From invoices</div>
        {/if}
      </div>
    </div>

    <!-- Charts row -->
    <div class="charts-grid">
      <div class="chart-card">
        <div class="chart-header">
          <h3>Revenue Over Time</h3>
          {#if metrics.revenue.source === 'none'}
            <span class="chart-badge chart-badge--warn">No data</span>
          {/if}
        </div>
        {#if metrics.revenue.source === 'none' || !metrics.revenue.timeseries?.length}
          <div class="chart-empty">
            <span>No revenue data available</span>
          </div>
        {:else}
          <div class="chart-wrap">
            <canvas bind:this={revenueCanvas}></canvas>
          </div>
        {/if}
      </div>

      <div class="chart-card">
        <div class="chart-header">
          <h3>Daily Transactions</h3>
        </div>
        {#if !metrics.transactions.timeseries?.length}
          <div class="chart-empty"><span>No transaction data</span></div>
        {:else}
          <div class="chart-wrap">
            <canvas bind:this={txCanvas}></canvas>
          </div>
        {/if}
      </div>
    </div>

    <div class="chart-card chart-card--wide">
      <div class="chart-header">
        <h3>New User Registrations</h3>
      </div>
      {#if !metrics.users.timeseries?.length}
        <div class="chart-empty"><span>No user growth data</span></div>
      {:else}
        <div class="chart-wrap chart-wrap--tall">
          <canvas bind:this={userCanvas}></canvas>
        </div>
      {/if}
    </div>

    <!-- Breakdown panels -->
    <div class="breakdown-grid">
      <div class="panel">
        <h3>Subscriptions by Status</h3>
        {#if !Object.keys(metrics.subscriptions.by_status ?? {}).length}
          <p class="panel-empty">No subscription data</p>
        {:else}
          <ul>
            {#each Object.entries(metrics.subscriptions.by_status ?? {}) as [status, count]}
              <li>
                <span class="status-dot status-dot--{status}"></span>
                <span class="status-label">{status}</span>
                <strong>{count}</strong>
              </li>
            {/each}
          </ul>
        {/if}
      </div>

      <div class="panel">
        <h3>Subscriptions by Plan</h3>
        {#if !Object.keys(metrics.subscriptions.by_plan ?? {}).length}
          <p class="panel-empty">No plan data</p>
        {:else}
          <ul>
            {#each Object.entries(metrics.subscriptions.by_plan ?? {}) as [plan, count]}
              <li>
                <span class="status-label">{plan}</span>
                <strong>{count}</strong>
              </li>
            {/each}
          </ul>
        {/if}
      </div>
    </div>

  {/if}
</div>

<style>
  .page { display: flex; flex-direction: column; gap: 1.4rem; }
  .page-header { display: flex; align-items: center; gap: 1rem; }
  h1 { margin: 0; font-size: 1.45rem; font-weight: 700; }
  .range-badge {
    background: #1e293b; color: #94a3b8; font-size: 0.8rem;
    padding: 3px 10px; border-radius: 20px; border: 1px solid #334155;
  }

  /* KPI grid */
  .kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 1rem;
  }
  .kpi-card {
    background: #0f172a; border: 1px solid #1e293b; border-radius: 10px;
    padding: 1.1rem 1.3rem;
  }
  .kpi-label { font-size: 0.78rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.6px; margin-bottom: 0.45rem; }
  .kpi-value { font-size: 2rem; font-weight: 700; color: #fff; line-height: 1; }
  .kpi-value--muted { color: #475569; }
  .kpi-sub { margin-top: 0.3rem; font-size: 0.82rem; color: #64748b; }
  .kpi-sub--pos { color: #34d399; }
  .kpi-sub--neg { color: #f87171; }

  /* Charts */
  .charts-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 1rem; }
  .chart-card {
    background: #0f172a; border: 1px solid #1e293b; border-radius: 10px;
    padding: 1.1rem 1.3rem;
  }
  .chart-card--wide { width: 100%; }
  .chart-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1rem; }
  .chart-header h3 { margin: 0; font-size: 0.88rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.5px; }
  .chart-badge { font-size: 0.72rem; padding: 2px 8px; border-radius: 10px; }
  .chart-badge--warn { background: #451a03; color: #fed7aa; }
  .chart-wrap { position: relative; height: 200px; }
  .chart-wrap--tall { height: 220px; }
  .chart-empty {
    height: 160px; display: flex; align-items: center; justify-content: center;
    color: #475569; font-size: 0.85rem; border: 1px dashed #1e293b; border-radius: 6px;
  }

  /* Breakdown panels */
  .breakdown-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 1rem; }
  .panel {
    background: #0f172a; border: 1px solid #1e293b; border-radius: 10px;
    padding: 1rem 1.3rem;
  }
  .panel h3 { margin: 0 0 0.8rem; font-size: 0.82rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.5px; }
  .panel ul { list-style: none; padding: 0; margin: 0; }
  .panel li {
    display: flex; align-items: center; gap: 0.5rem;
    padding: 0.35rem 0; border-bottom: 1px solid #1e293b;
  }
  .panel li:last-child { border-bottom: none; }
  .panel li strong { margin-left: auto; color: #fff; }
  .panel-empty { color: #475569; font-size: 0.85rem; margin: 0; }
  .status-dot {
    width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0;
    background: #475569;
  }
  .status-dot--active   { background: #34d399; }
  .status-dot--trial    { background: #fbbf24; }
  .status-dot--canceled { background: #f87171; }
  .status-dot--past_due { background: #fb923c; }
  .status-label { color: #cbd5e1; font-size: 0.9rem; flex: 1; }

  /* Skeleton */
  .skeleton-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 1rem; }
  .skeleton-card {
    height: 96px; background: #0f172a; border: 1px solid #1e293b; border-radius: 10px;
    animation: pulse 1.6s ease-in-out infinite;
  }
  .skeleton-chart {
    height: 220px; background: #0f172a; border: 1px solid #1e293b; border-radius: 10px;
    animation: pulse 1.6s ease-in-out infinite; margin-top: 1rem;
  }
  @keyframes pulse {
    0%, 100% { opacity: 1; }
    50%       { opacity: 0.5; }
  }

  /* Error */
  .empty-state {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 0.5rem; padding: 3rem; text-align: center;
  }
  .error-state { color: #fecaca; }
  .empty-icon { font-size: 2rem; }
  .empty-state p { margin: 0; font-size: 1rem; font-weight: 600; }
  .empty-detail { font-size: 0.85rem; color: #94a3b8; }
</style>
