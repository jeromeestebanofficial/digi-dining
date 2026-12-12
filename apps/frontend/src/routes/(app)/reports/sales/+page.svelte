<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { onDestroy, onMount, tick } from 'svelte';
  import { get } from 'svelte/store';
  import { reportService } from '$lib/services/report.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { moneyDisplay } from '$lib/stores/money-display.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
  import type { SalesReport, SalesSummary } from '$lib/types';

  let isLoading = true;
  let report: SalesReport | null = null;
  let toast: { msg: string; type: 'success' | 'error' } | null = null;

  let dateFrom = new Date(Date.now() - 7 * 86400000).toISOString().split('T')[0];
  let dateTo = new Date().toISOString().split('T')[0];

  let showCompare = false;
  let compareFrom = new Date(Date.now() - 14 * 86400000).toISOString().split('T')[0];
  let compareTo = new Date(Date.now() - 7 * 86400000).toISOString().split('T')[0];

  let sharing = false;
  let exportingPdf = false;
  let exportingExcel = false;
  let revenueCanvasEl: HTMLCanvasElement | null = null;
  let revenueChart: { destroy: () => void } | null = null;
  let topItemsCanvasEl: HTMLCanvasElement | null = null;
  let topCategoriesCanvasEl: HTMLCanvasElement | null = null;
  let paymentMethodsCanvasEl: HTMLCanvasElement | null = null;
  let orderSourceCanvasEl: HTMLCanvasElement | null = null;
  let topItemsChart: { destroy: () => void } | null = null;
  let topCategoriesChart: { destroy: () => void } | null = null;
  let paymentMethodsChart: { destroy: () => void } | null = null;
  let orderSourceChart: { destroy: () => void } | null = null;
  let chartRegistered = false;

  onMount(() => { void loadReport(); });
  onDestroy(() => {
    revenueChart?.destroy();
    topItemsChart?.destroy();
    topCategoriesChart?.destroy();
    paymentMethodsChart?.destroy();
    orderSourceChart?.destroy();
    revenueChart = null;
    topItemsChart = null;
    topCategoriesChart = null;
    paymentMethodsChart = null;
    orderSourceChart = null;
  });

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  async function loadReport() {
    if (!$activeBranch?.id) return;
    isLoading = true;
    try {
      report = await reportService.getSalesReport({
        branch_id: $activeBranch.id,
        from: dateFrom,
        to: dateTo,
        ...(showCompare ? { compare_from: compareFrom, compare_to: compareTo } : {}),
      });
    } catch {
      showToast('Failed to load sales report', 'error');
    } finally {
      isLoading = false;
    }
  }

  function showToast(msg: string, type: 'success' | 'error' = 'success') {
    toast = { msg, type };
    setTimeout(() => (toast = null), 3500);
  }

  function fmtDate(iso: string) {
    return new Date(iso + 'T00:00:00').toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function pctChange(current: number, prev: number): { val: number; up: boolean } | null {
    if (!prev) return null;
    const val = ((current - prev) / prev) * 100;
    return { val: Math.abs(Math.round(val * 10) / 10), up: val >= 0 };
  }

  function fmtRate(r: number) {
    return `${r.toFixed(1)}%`;
  }

  function buildDateRange(fromIso: string, toIso: string): string[] {
    const out: string[] = [];
    const start = new Date(`${fromIso}T00:00:00`);
    const end = new Date(`${toIso}T00:00:00`);
    if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime()) || start > end) return out;

    const cur = new Date(start);
    while (cur <= end) {
      const y = cur.getFullYear();
      const m = String(cur.getMonth() + 1).padStart(2, '0');
      const d = String(cur.getDate()).padStart(2, '0');
      out.push(`${y}-${m}-${d}`);
      cur.setDate(cur.getDate() + 1);
    }
    return out;
  }

  function shortLabel(label: string, max = 18): string {
    return label.length > max ? `${label.slice(0, max - 1)}...` : label;
  }

  async function renderDailyRevenueChart() {
    if (!report || !revenueCanvasEl || report.by_day.length === 0) return;

    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const annMod = await import('chartjs-plugin-annotation');
    const annotationPlugin = (annMod as any).default ?? annMod;

    if (!chartRegistered) {
      ChartCtor.register(annotationPlugin);
      chartRegistered = true;
    }

    const fullDates = buildDateRange(dateFrom, dateTo);
    const byDayMap = new Map(report.by_day.map((d) => [d.date, d]));
    const labels = fullDates.map((iso) => fmtDate(iso));
    const currentValues = fullDates.map((iso) => byDayMap.get(iso)?.revenue ?? 0);
    const currentOrders = fullDates.map((iso) => byDayMap.get(iso)?.orders ?? 0);
    const compareMap = new Map((report.compare_by_day ?? []).map((d) => [d.date, d.revenue]));
    const compareValues = report.compare_by_day?.length
      ? fullDates.map((iso) => compareMap.get(iso) ?? 0)
      : [];

    const revenues = [...currentValues];
    const avg = revenues.length ? revenues.reduce((sum, v) => sum + v, 0) / revenues.length : 0;
    const maxIdx = revenues.reduce((best, value, idx, arr) => (value > arr[best] ? idx : best), 0);
    const minIdx = revenues.reduce((best, value, idx, arr) => (value < arr[best] ? idx : best), 0);

    const annotation1 = {
      type: 'line',
      yMin: avg,
      yMax: avg,
      borderColor: 'rgba(227, 66, 52, 0.8)',
      borderWidth: 2,
      borderDash: [6, 4],
      label: {
        display: true,
        content: `Avg ${get(moneyDisplay).format(avg)}`,
        backgroundColor: 'rgba(227, 66, 52, 0.12)',
        color: 'rgba(112, 26, 17, 1)',
        font: { size: 10, weight: '700' },
        position: 'start',
      },
    };
    const annotation2 = {
      type: 'line',
      xMin: maxIdx,
      xMax: maxIdx,
      borderColor: 'rgba(5, 150, 105, 0.75)',
      borderWidth: 1.5,
      borderDash: [4, 4],
      label: {
        display: true,
        content: `Peak ${get(moneyDisplay).format(revenues[maxIdx] ?? 0)}`,
        backgroundColor: 'rgba(5, 150, 105, 0.12)',
        color: 'rgba(6, 95, 70, 1)',
        font: { size: 10, weight: '700' },
        position: 'end',
      },
    };
    const annotation3 = {
      type: 'line',
      xMin: minIdx,
      xMax: minIdx,
      borderColor: 'rgba(59, 130, 246, 0.7)',
      borderWidth: 1.5,
      borderDash: [4, 4],
      label: {
        display: true,
        content: `Low ${get(moneyDisplay).format(revenues[minIdx] ?? 0)}`,
        backgroundColor: 'rgba(59, 130, 246, 0.12)',
        color: 'rgba(30, 64, 175, 1)',
        font: { size: 10, weight: '700' },
        position: 'start',
      },
    };

    const data = {
      labels,
      datasets: [
        {
          label: 'Revenue',
          data: currentValues,
          borderColor: 'rgba(15, 23, 42, 0.9)',
          backgroundColor: 'rgba(15, 23, 42, 0.08)',
          borderWidth: 2.5,
          pointRadius: 3,
          pointHoverRadius: 5,
          tension: 0.3,
          fill: true,
        },
        ...(compareValues.length > 0
          ? [
              {
                label: 'Prev Period',
                data: compareValues,
                borderColor: 'rgba(148, 163, 184, 0.95)',
                backgroundColor: 'rgba(148, 163, 184, 0.06)',
                borderWidth: 2,
                borderDash: [5, 4],
                pointRadius: 2.5,
                pointHoverRadius: 4,
                tension: 0.3,
                fill: false,
              },
            ]
          : []),
      ],
    };

    const config = {
      type: 'line',
      data,
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        scales: {
          x: {
            type: 'category',
            grid: { color: 'rgba(148, 163, 184, 0.16)' },
            title: { display: true, text: 'Days' },
            ticks: {
              autoSkip: false,
              maxRotation: 45,
              minRotation: 35,
            },
          },
          y: {
            beginAtZero: true,
            position: 'left',
            grid: { color: 'rgba(148, 163, 184, 0.16)' },
            title: { display: true, text: 'Price' },
            ticks: {
              callback: (value: string | number) => get(moneyDisplay).format(Number(value)),
            },
          },
        },
        plugins: {
          legend: { display: compareValues.length > 0 },
          tooltip: {
            callbacks: {
              title: (items: any[]) => {
                const dataIndex = Number(items?.[0]?.dataIndex ?? 0);
                return fmtDate(fullDates[dataIndex] ?? '');
              },
              label: (item: any) => {
                const value = Number(item.parsed?.y ?? 0);
                return `${item.dataset.label}: ${get(moneyDisplay).format(value)}`;
              },
              afterLabel: (item: any) => {
                const orders = currentOrders[Number(item.dataIndex ?? -1)];
                return item.datasetIndex === 0 && typeof orders === 'number' ? `Orders: ${orders}` : '';
              },
            },
          },
          annotation: {
            annotations: {
              annotation1,
              annotation2,
              annotation3,
            },
          },
        },
      },
    } as any;

    revenueChart?.destroy();
    revenueChart = new ChartCtor(revenueCanvasEl, config);
  }

  async function renderTopBreakdownCharts() {
    if (!report || (!topItemsCanvasEl && !topCategoriesCanvasEl)) return;
    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;

    const itemRows = report.top_items.slice(0, 5);
    const categoryRows = report.top_categories.slice(0, 5);

    if (topItemsCanvasEl && itemRows.length > 0) {
      const itemLabels = itemRows.map((row) => shortLabel(row.name));
      const itemValues = itemRows.map((row) => row.revenue);
      topItemsChart?.destroy();
      topItemsChart = new ChartCtor(topItemsCanvasEl, {
        type: 'bar',
        data: {
          labels: itemLabels,
          datasets: [
            {
              label: 'Revenue',
              data: itemValues,
              backgroundColor: 'rgba(15, 23, 42, 0.16)',
              borderColor: 'rgba(15, 23, 42, 0.9)',
              borderWidth: 1.5,
              borderRadius: 6,
              maxBarThickness: 28,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                title: (items: any[]) => itemRows[Number(items?.[0]?.dataIndex ?? -1)]?.name ?? '',
                label: (ctx: any) => `Revenue: ${get(moneyDisplay).format(Number(ctx.parsed?.y ?? 0))}`,
              },
            },
          },
          scales: {
            x: { grid: { display: false }, ticks: { font: { size: 11, weight: '600' } } },
            y: {
              beginAtZero: true,
              grid: { color: 'rgba(148, 163, 184, 0.16)' },
              ticks: { callback: (v: string | number) => get(moneyDisplay).format(Number(v)) },
            },
          },
        },
      } as any);
    } else {
      topItemsChart?.destroy();
      topItemsChart = null;
    }

    if (topCategoriesCanvasEl && categoryRows.length > 0) {
      const categoryLabels = categoryRows.map((row) => shortLabel(row.name));
      const categoryValues = categoryRows.map((row) => row.revenue);
      topCategoriesChart?.destroy();
      topCategoriesChart = new ChartCtor(topCategoriesCanvasEl, {
        type: 'bar',
        data: {
          labels: categoryLabels,
          datasets: [
            {
              label: 'Revenue',
              data: categoryValues,
              backgroundColor: 'rgba(227, 66, 52, 0.14)',
              borderColor: 'rgba(227, 66, 52, 0.85)',
              borderWidth: 1.5,
              borderRadius: 6,
              maxBarThickness: 28,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                title: (items: any[]) => categoryRows[Number(items?.[0]?.dataIndex ?? -1)]?.name ?? '',
                label: (ctx: any) => `Revenue: ${get(moneyDisplay).format(Number(ctx.parsed?.y ?? 0))}`,
              },
            },
          },
          scales: {
            x: { grid: { display: false }, ticks: { font: { size: 11, weight: '600' } } },
            y: {
              beginAtZero: true,
              grid: { color: 'rgba(148, 163, 184, 0.16)' },
              ticks: { callback: (v: string | number) => get(moneyDisplay).format(Number(v)) },
            },
          },
        },
      } as any);
    } else {
      topCategoriesChart?.destroy();
      topCategoriesChart = null;
    }
  }

  async function renderDistributionCharts() {
    if (!report || (!paymentMethodsCanvasEl && !orderSourceCanvasEl)) return;
    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;

    const paymentRows = report.by_payment_method;
    if (paymentMethodsCanvasEl && paymentRows.length > 0) {
      paymentMethodsChart?.destroy();
      paymentMethodsChart = new ChartCtor(paymentMethodsCanvasEl, {
        type: 'pie',
        data: {
          labels: paymentRows.map((r) => r.method.replace('_', ' ')),
          datasets: [
            {
              data: paymentRows.map((r) => r.amount),
              backgroundColor: [
                'rgba(37, 99, 235, 0.78)',
                'rgba(5, 150, 105, 0.78)',
                'rgba(217, 119, 6, 0.78)',
                'rgba(124, 58, 237, 0.78)',
              ],
              borderColor: 'rgba(255,255,255,0.95)',
              borderWidth: 2,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx: any) => `${ctx.label}: ${get(moneyDisplay).format(Number(ctx.parsed ?? 0))}`,
              },
            },
          },
        },
      } as any);
    } else {
      paymentMethodsChart?.destroy();
      paymentMethodsChart = null;
    }

    const sourceRows = report.by_source;
    if (orderSourceCanvasEl && sourceRows.length > 0) {
      orderSourceChart?.destroy();
      orderSourceChart = new ChartCtor(orderSourceCanvasEl, {
        type: 'pie',
        data: {
          labels: sourceRows.map((r) => r.source.replace('_', ' ')),
          datasets: [
            {
              data: sourceRows.map((r) => r.revenue),
              backgroundColor: [
                'rgba(15, 23, 42, 0.8)',
                'rgba(5, 150, 105, 0.76)',
                'rgba(227, 66, 52, 0.72)',
                'rgba(124, 58, 237, 0.78)',
              ],
              borderColor: 'rgba(255,255,255,0.95)',
              borderWidth: 2,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                label: (ctx: any) => `${ctx.label}: ${get(moneyDisplay).format(Number(ctx.parsed ?? 0))}`,
              },
            },
          },
        },
      } as any);
    } else {
      orderSourceChart?.destroy();
      orderSourceChart = null;
    }
  }

  function buildShareCanvas(): HTMLCanvasElement {
    const s = report!.summary;
    const branch = $activeBranch?.name ?? 'Branch';
    const W = 1080, H = 566;
    const canvas = document.createElement('canvas');
    canvas.width = W;
    canvas.height = H;
    const ctx = canvas.getContext('2d')!;

    // Background
    ctx.fillStyle = '#0f1117';
    ctx.fillRect(0, 0, W, H);

    // Accent bar
    ctx.fillStyle = '#e84118';
    ctx.fillRect(0, 0, W, 6);

    // Brand + branch
    ctx.fillStyle = 'rgba(255,255,255,0.45)';
    ctx.font = '700 22px system-ui, sans-serif';
    ctx.fillText('DigiDining  ·  Sales Report', 56, 70);

    ctx.fillStyle = '#ffffff';
    ctx.font = '900 48px system-ui, sans-serif';
    ctx.fillText(branch, 56, 136);

    ctx.fillStyle = 'rgba(255,255,255,0.45)';
    ctx.font = '600 20px system-ui, sans-serif';
    ctx.fillText(`${dateFrom}  →  ${dateTo}`, 56, 172);

    // Divider
    ctx.fillStyle = 'rgba(255,255,255,0.08)';
    ctx.fillRect(56, 196, W - 112, 1);

    // KPI grid — 4 cards across
    const md = get(moneyDisplay);
    const kpis = [
      { label: 'Gross Sales',  value: md.format(s.gross_sales) },
      { label: 'Net Sales',    value: md.format(s.net_sales) },
      { label: 'Orders',       value: String(s.order_count) },
      { label: 'Avg Order',    value: md.format(s.aov) },
      { label: 'Discounts',    value: md.format(s.total_discounts) },
      { label: 'Tax Collected',value: md.format(s.total_tax) },
      { label: 'Refunds',      value: md.format(s.total_refunds) },
      { label: 'Refund Rate',  value: fmtRate(s.refund_rate) },
    ];
    const cols = 4, rows = 2;
    const cellW = (W - 112) / cols;
    const cellH = (H - 240) / rows;
    kpis.forEach((kpi, i) => {
      const col = i % cols, row = Math.floor(i / cols);
      const x = 56 + col * cellW, y = 216 + row * cellH;

      ctx.fillStyle = 'rgba(255,255,255,0.05)';
      roundRect(ctx, x + 4, y + 4, cellW - 8, cellH - 8, 14);
      ctx.fill();

      ctx.fillStyle = '#ffffff';
      ctx.font = `900 ${kpi.value.length > 8 ? 28 : 34}px system-ui, sans-serif`;
      ctx.fillText(kpi.value, x + 20, y + 58);

      ctx.fillStyle = 'rgba(255,255,255,0.45)';
      ctx.font = '700 14px system-ui, sans-serif';
      ctx.fillText(kpi.label.toUpperCase(), x + 20, y + 82);
    });

    return canvas;
  }

  function roundRect(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number) {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.lineTo(x + w - r, y);
    ctx.quadraticCurveTo(x + w, y, x + w, y + r);
    ctx.lineTo(x + w, y + h - r);
    ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
    ctx.lineTo(x + r, y + h);
    ctx.quadraticCurveTo(x, y + h, x, y + h - r);
    ctx.lineTo(x, y + r);
    ctx.quadraticCurveTo(x, y, x + r, y);
    ctx.closePath();
  }

  async function handleShareImage() {
    if (!report || sharing) return;
    sharing = true;
    try {
      const canvas = buildShareCanvas();
      canvas.toBlob(async (blob) => {
        if (!blob) { showToast('Could not generate image', 'error'); sharing = false; return; }
        const filename = `sales-report-${($activeBranch?.name ?? 'branch').toLowerCase().replace(/\s+/g, '-')}-${dateFrom}-${dateTo}.png`;
        const file = new File([blob], filename, { type: 'image/png' });
        if (navigator.canShare?.({ files: [file] })) {
          await navigator.share({ files: [file], title: `Sales Report — ${$activeBranch?.name}` });
        } else {
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = filename;
          a.click();
          URL.revokeObjectURL(url);
          showToast('Report image downloaded!');
        }
        sharing = false;
      }, 'image/png');
    } catch {
      showToast('Failed to generate image', 'error');
      sharing = false;
    }
  }

  function triggerDownload(blob: Blob, filename: string) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.click();
    URL.revokeObjectURL(url);
  }

  async function handleExport(format: 'pdf' | 'csv') {
    if (!report || !$activeBranch?.id) return;
    if (format === 'pdf') exportingPdf = true;
    else exportingExcel = true;
    try {
      const blob = await reportService.exportSalesReport(
        {
          branch_id: $activeBranch.id,
          from: dateFrom,
          to: dateTo,
          ...(showCompare ? { compare_from: compareFrom, compare_to: compareTo } : {}),
        },
        format === 'pdf' ? 'pdf' : 'csv'
      );
      const safeBranch = ($activeBranch?.name ?? 'branch').toLowerCase().replace(/\s+/g, '-');
      const ext = format === 'pdf' ? 'pdf' : 'csv';
      triggerDownload(blob, `sales-report-${safeBranch}-${dateFrom}-${dateTo}.${ext}`);
      showToast(format === 'pdf' ? 'PDF downloaded' : 'Excel file downloaded');
    } catch {
      showToast(`Failed to download ${format === 'pdf' ? 'PDF' : 'Excel file'}`, 'error');
    } finally {
      if (format === 'pdf') exportingPdf = false;
      else exportingExcel = false;
    }
  }

  $: totalVoidLoss = report?.void_cancel?.reduce((s, r) => s + r.lost_revenue, 0) ?? 0;
  $: totalVoidCount = report?.void_cancel?.reduce((s, r) => s + r.count, 0) ?? 0;
  $: topItemsFive = report?.top_items.slice(0, 5) ?? [];
  $: topCategoriesFive = report?.top_categories.slice(0, 5) ?? [];
  $: if (report && revenueCanvasEl) {
    void report.by_day;
    void report.compare_by_day;
    void tick().then(() => renderDailyRevenueChart());
  }
  $: if (report && (topItemsCanvasEl || topCategoriesCanvasEl)) {
    void topItemsFive;
    void topCategoriesFive;
    void tick().then(() => renderTopBreakdownCharts());
  }
  $: if (report && (paymentMethodsCanvasEl || orderSourceCanvasEl)) {
    void report.by_payment_method;
    void report.by_source;
    void tick().then(() => renderDistributionCharts());
  }
</script>

<svelte:head>
  <title>Sales Report | DigiDining</title>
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

      <!-- Hero + KPI strip (data captured to canvas by handleShareImage) -->
      <div>

        <!-- Hero -->
        <section class="report-hero bento-item" in:fly={{ y: 20, duration: 500 }} style="margin-bottom: 25px;">
          <div class="hero-left">
            <span class="kicker">Reports & Analytics</span>
            <h1 class="hero-title">Sales Report</h1>
            <p class="hero-sub">{$activeBranch?.name ?? 'All Branches'} &middot; {dateFrom} → {dateTo}</p>
          </div>
          <div class="hero-right">
            <div class="date-row">
              <div class="date-field">
                <label for="from">From</label>
                <input id="from" type="date" bind:value={dateFrom} />
              </div>
              <div class="date-field">
                <label for="to">To</label>
                <input id="to" type="date" bind:value={dateTo} />
              </div>
              <button class="btn-primary" on:click={loadReport}>Apply</button>
            </div>
            <div class="compare-row">
              <label class="compare-toggle">
                <input type="checkbox" bind:checked={showCompare} />
                Compare period
              </label>
              {#if showCompare}
                <div class="date-row" in:fly={{ y: -4, duration: 200 }}>
                  <div class="date-field">
                    <label for="cfrom">Compare from</label>
                    <input id="cfrom" type="date" bind:value={compareFrom} />
                  </div>
                  <div class="date-field">
                    <label for="cto">Compare to</label>
                    <input id="cto" type="date" bind:value={compareTo} />
                  </div>
                </div>
              {/if}
            </div>
            {#if report && !isLoading}
              <div class="hero-actions">
                <button class="btn-share btn-export" on:click={() => handleExport('csv')} disabled={exportingExcel || exportingPdf} aria-label="Download Excel">
                  {#if exportingExcel}Exporting...{:else}Download Excel{/if}
                </button>
                <button class="btn-share btn-export" on:click={() => handleExport('pdf')} disabled={exportingPdf || exportingExcel} aria-label="Download PDF">
                  {#if exportingPdf}Exporting...{:else}Download PDF{/if}
                </button>
                <button class="btn-share" on:click={handleShareImage} disabled={sharing} aria-label="Save report as image">
                  {#if sharing}
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                    Generating...
                  {:else}
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                    Save as Image
                  {/if}
                </button>
              </div>
            {/if}
          </div>
        </section>

        <!-- KPI Strip -->
        {#if report && !isLoading}
          {@const s = report.summary}
          {@const cs = report.compare_summary}
          <div class="kpi-grid" in:fly={{ y: 16, duration: 400, delay: 80 }}>
            {#each [
              { label: 'Gross Sales', val: $moneyDisplay.format(s.gross_sales), cmp: cs ? pctChange(s.gross_sales, cs.gross_sales) : null },
              { label: 'Net Sales', val: $moneyDisplay.format(s.net_sales), cmp: cs ? pctChange(s.net_sales, cs.net_sales) : null },
              { label: 'Orders', val: String(s.order_count), cmp: cs ? pctChange(s.order_count, cs.order_count) : null },
              { label: 'Avg Order', val: $moneyDisplay.format(s.aov), cmp: cs ? pctChange(s.aov, cs.aov) : null },
              { label: 'Discounts', val: $moneyDisplay.format(s.total_discounts), cmp: cs ? pctChange(s.total_discounts, cs.total_discounts) : null },
              { label: 'Tax Collected', val: $moneyDisplay.format(s.total_tax), cmp: null },
              { label: 'Refunds', val: $moneyDisplay.format(s.total_refunds), cmp: cs ? pctChange(s.total_refunds, cs.total_refunds) : null },
              { label: 'Refund Rate', val: fmtRate(s.refund_rate), cmp: null },
            ] as kpi}
              <div class="kpi-card bento-item">
                <span class="kpi-val">{kpi.val}</span>
                <span class="kpi-label">{kpi.label}</span>
                {#if kpi.cmp}
                  <span class="kpi-delta" class:up={kpi.cmp.up} class:down={!kpi.cmp.up}>
                    {kpi.cmp.up ? '▲' : '▼'} {kpi.cmp.val}%
                  </span>
                {/if}
              </div>
            {/each}
          </div>
        {:else if isLoading}
          <div class="kpi-grid">
            {#each Array(8) as _}
              <div class="kpi-card bento-item sk sk-card" style="height:90px;"></div>
            {/each}
          </div>
        {/if}

      </div><!-- /share-root -->

      {#if report && !isLoading}
        <!-- ── Daily Trend ──────────────────────────────────────────────── -->
        <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 160 }}>
          <div class="card-title">
            <h3>Daily Revenue</h3>
            <span class="card-meta">Line chart view</span>
          </div>
          {#if report.by_day.length > 0}
            <div class="chart-wrap">
              <canvas class="daily-revenue-chart" bind:this={revenueCanvasEl}></canvas>
            </div>
          {:else}
            <div class="empty-state">No sales data for this period.</div>
          {/if}
        </section>

        <!-- ── Top Items + Top Categories ────────────────────────────────── -->
        <div class="two-col">
          <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 200 }}>
            <div class="card-title"><h3>Top Items</h3></div>
            {#if report.top_items.length > 0}
              <div class="mini-chart-wrap">
                <canvas class="mini-chart" bind:this={topItemsCanvasEl}></canvas>
              </div>
              <div class="table-wrap">
                <table class="table-recipes">
                  <thead><tr><th>#</th><th>Item</th><th>Qty</th><th class="right">Revenue</th></tr></thead>
                  <tbody>
                    {#each topItemsFive as item, i}
                      <tr>
                        <td class="rank">{i + 1}</td>
                        <td class="fw-bold">{item.name}</td>
                        <td>{item.quantity}</td>
                        <td class="right fw-bold">{$moneyDisplay.format(item.revenue)}</td>
                      </tr>
                    {/each}
                  </tbody>
                </table>
              </div>
            {:else}
              <div class="empty-state">No item data.</div>
            {/if}
          </section>

          <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 240 }}>
            <div class="card-title"><h3>Top Categories</h3></div>
            {#if report.top_categories.length > 0}
              <div class="mini-chart-wrap">
                <canvas class="mini-chart" bind:this={topCategoriesCanvasEl}></canvas>
              </div>
              <div class="table-wrap">
                <table class="table-recipes">
                  <thead><tr><th>#</th><th>Category</th><th>Qty</th><th class="right">Revenue</th></tr></thead>
                  <tbody>
                    {#each topCategoriesFive as cat, i}
                      <tr>
                        <td class="rank">{i + 1}</td>
                        <td class="fw-bold">{cat.name}</td>
                        <td>{cat.quantity}</td>
                        <td class="right fw-bold">{$moneyDisplay.format(cat.revenue)}</td>
                      </tr>
                    {/each}
                  </tbody>
                </table>
              </div>
            {:else}
              <div class="empty-state">No category data.</div>
            {/if}
          </section>
        </div>

        <!-- ── Payment Mix + By Source ────────────────────────────────────── -->
        <div class="two-col">
          <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 280 }}>
            <div class="card-title"><h3>Payment Methods</h3></div>
            {#if report.by_payment_method.length > 0}
              <div class="pie-chart-wrap">
                <canvas class="pie-chart" bind:this={paymentMethodsCanvasEl}></canvas>
              </div>
              <div class="table-wrap">
                <table class="table-recipes">
                  <thead><tr><th>Method</th><th>Transactions</th><th class="right">Amount</th></tr></thead>
                  <tbody>
                    {#each report.by_payment_method as pm}
                      <tr>
                        <td><span class="method-badge method-{pm.method}">{pm.method}</span></td>
                        <td>{pm.count}</td>
                        <td class="right fw-bold">{$moneyDisplay.format(pm.amount)}</td>
                      </tr>
                    {/each}
                  </tbody>
                </table>
              </div>
            {:else}
              <div class="empty-state">No payment data.</div>
            {/if}
          </section>

          <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 320 }}>
            <div class="card-title"><h3>Order Source</h3></div>
            {#if report.by_source.length > 0}
              <div class="pie-chart-wrap">
                <canvas class="pie-chart" bind:this={orderSourceCanvasEl}></canvas>
              </div>
              <div class="table-wrap">
                <table class="table-recipes">
                  <thead><tr><th>Source</th><th>Orders</th><th class="right">Revenue</th></tr></thead>
                  <tbody>
                    {#each report.by_source as src}
                      <tr>
                        <td><span class="source-badge source-{src.source}">{src.source.replace('_', ' ')}</span></td>
                        <td>{src.count}</td>
                        <td class="right fw-bold">{$moneyDisplay.format(src.revenue)}</td>
                      </tr>
                    {/each}
                  </tbody>
                </table>
              </div>
            {:else}
              <div class="empty-state">No source data.</div>
            {/if}
          </section>
        </div>

        <!-- ── Tax Breakdown ──────────────────────────────────────────────── -->
        {#if report.tax_breakdown.length > 0}
          <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 360 }}>
            <div class="card-title"><h3>Tax Breakdown</h3></div>
            <div class="table-wrap">
              <table class="table-recipes">
                <thead><tr><th>Tax Name</th><th>Rate</th><th class="right">Amount Collected</th></tr></thead>
                <tbody>
                  {#each report.tax_breakdown as tax}
                    <tr>
                      <td class="fw-bold">{tax.name}</td>
                      <td>{(tax.rate * 100).toFixed(2)}%</td>
                      <td class="right fw-bold">{$moneyDisplay.format(tax.amount)}</td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          </section>
        {/if}

        <!-- ── Voids & Cancellations + Add-on Revenue ─────────────────────── -->
        <div class="two-col">
          <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 400 }}>
            <div class="card-title"><h3>Voids & Cancellations</h3></div>
            {#if totalVoidCount > 0}
              <div class="table-wrap">
                <table class="table-recipes">
                  <thead><tr><th>Status</th><th>Count</th><th class="right">Est. Lost Revenue</th></tr></thead>
                  <tbody>
                    {#each report.void_cancel as vc}
                      <tr>
                        <td><span class="void-badge void-{vc.status}">{vc.status}</span></td>
                        <td>{vc.count}</td>
                        <td class="right">{$moneyDisplay.format(vc.lost_revenue)}</td>
                      </tr>
                    {/each}
                    {#if report.void_cancel.length > 1}
                      <tr class="total-row">
                        <td class="fw-bold">Total</td>
                        <td class="fw-bold">{totalVoidCount}</td>
                        <td class="right fw-bold">{$moneyDisplay.format(totalVoidLoss)}</td>
                      </tr>
                    {/if}
                  </tbody>
                </table>
              </div>
            {:else}
              <div class="empty-state success-empty">No voids or cancellations.</div>
            {/if}
          </section>

          <section class="bento-item" in:fly={{ y: 16, duration: 400, delay: 440 }}>
            <div class="card-title">
              <h3>Add-on Revenue</h3>
              {#if report.modifier_revenue.total_revenue > 0}
                <span class="card-meta">{$moneyDisplay.format(report.modifier_revenue.total_revenue)} total</span>
              {/if}
            </div>
            {#if report.modifier_revenue.top_modifiers.length > 0}
              <div class="table-wrap">
                <table class="table-recipes">
                  <thead><tr><th>Modifier</th><th>Qty</th><th class="right">Revenue</th></tr></thead>
                  <tbody>
                    {#each report.modifier_revenue.top_modifiers as mod}
                      <tr>
                        <td class="fw-bold">{mod.name}</td>
                        <td>{mod.quantity}</td>
                        <td class="right fw-bold">{$moneyDisplay.format(mod.revenue)}</td>
                      </tr>
                    {/each}
                  </tbody>
                </table>
              </div>
            {:else}
              <div class="empty-state">No add-on revenue in this period.</div>
            {/if}
          </section>
        </div>
      {:else if isLoading}
        <div class="loading-state bento-item">Loading report…</div>
      {/if}

    </div><!-- /report-canvas -->
  </main>
</div>

<style>
  .report-canvas {
    display: flex;
    flex-direction: column;
    gap: var(--space-xl);
    width: 100%;
    max-width: 1200px;
    margin: 0 auto;
  }

  :global(.report-canvas .bento-item) {
    padding: clamp(var(--space-md), 1.8vw, var(--space-lg));
    position: relative;
    isolation: isolate;
  }

  /* Hero */
  .report-hero {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: var(--space-md);
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    border: none;
  }
  .hero-title {
    margin: var(--space-sm) 0;
    font-size: clamp(1.8rem, 1.45rem + 1.3vw, 2.15rem);
    font-weight: 900;
    letter-spacing: -0.02em;
    color: var(--color-text-inverse);
  }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.5; font-weight: 600; }
  .hero-left { max-width: 560px; }
  .hero-right {
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
    align-items: flex-end;
    width: min(100%, 620px);
    padding: var(--space-sm);
    border-radius: var(--radius-bento-md);
    background: rgba(255, 255, 255, 0.04);
    border: 1px solid rgba(255, 255, 255, 0.12);
  }
  .date-row { display: flex; gap: var(--space-sm); align-items: flex-end; flex-wrap: wrap; }
  .date-field { display: flex; flex-direction: column; gap: 4px; }
  .date-field label { font-size: var(--text-xs); font-weight: 700; opacity: 0.6; }
  .date-field input {
    background: rgba(255,255,255,0.1);
    border: 1px solid rgba(255,255,255,0.2);
    color: var(--color-text-inverse);
    padding: 8px 12px;
    border-radius: 10px;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 600;
    min-height: 44px;
    min-width: 165px;
  }

  .compare-row { display: flex; flex-direction: column; gap: 8px; align-items: flex-end; width: 100%; }
  .compare-toggle { display: flex; align-items: center; gap: 8px; font-size: var(--text-xs); font-weight: 700; opacity: 0.7; cursor: pointer; }
  .compare-toggle input { accent-color: var(--color-brand-persimmon); }
  .hero-actions { display: flex; width: 100%; justify-content: flex-end; padding-top: 4px; }
  .hero-actions { gap: 8px; flex-wrap: wrap; }
  .hero-actions .btn-share {
    background: rgba(255, 255, 255, 0.14);
    border: 1px solid rgba(255, 255, 255, 0.3);
    color: var(--color-text-inverse);
    font-weight: 900;
    box-shadow: 0 6px 16px rgba(15, 23, 42, 0.28);
  }
  .hero-actions .btn-share:hover:not(:disabled) {
    background: rgba(255, 255, 255, 0.2);
    border-color: rgba(255, 255, 255, 0.48);
    color: var(--color-text-inverse);
    transform: translateY(-1px);
  }
  .hero-actions .btn-share:disabled {
    opacity: 0.72;
    border-color: rgba(255, 255, 255, 0.24);
    color: rgba(255, 255, 255, 0.86);
  }
  .hero-actions .btn-export {
    min-width: 132px;
    justify-content: center;
  }

  /* KPI Strip */
  .kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: var(--space-md);
    align-items: stretch;
  }
  .kpi-card {
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 6px;
    position: relative;
    min-height: 110px;
    height: 100%;
    overflow: hidden;
  }
  .kpi-val {
    font-size: var(--text-2xl);
    font-weight: 900;
    color: var(--color-nav-slate-deep);
    letter-spacing: -0.02em;
    line-height: 1.15;
    overflow-wrap: anywhere;
    word-break: break-word;
  }
  .kpi-label { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.06em; }
  .kpi-delta { font-size: 11px; font-weight: 800; margin-top: 2px; }
  .kpi-delta.up { color: var(--color-success-fg); }
  .kpi-delta.down { color: var(--color-error-fg); }

  .btn-share {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 9px 16px;
    background: rgba(26,26,26,0.06);
    border: 1px solid rgba(26,26,26,0.1);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-xs);
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    color: var(--color-text-ink);
    transition: all 0.15s;
    min-height: 40px;
  }
  .btn-share:hover:not(:disabled) { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); }
  .btn-share:disabled { opacity: 0.5; cursor: not-allowed; }

  /* Two-column layout */
  .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-xl); align-items: start; }
  .two-col > .bento-item { min-width: 0; overflow: hidden; }

  /* Tables */
  .card-title { display: flex; align-items: baseline; justify-content: space-between; gap: var(--space-sm); margin-bottom: var(--space-lg); }
  .card-title h3 { font-size: var(--text-base); font-weight: 800; margin: 0; }
  .card-meta { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }
  .chart-wrap {
    width: 100%;
    min-height: 340px;
    height: 340px;
    position: relative;
  }
  .daily-revenue-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .mini-chart-wrap {
    width: 100%;
    min-height: 220px;
    height: 220px;
    position: relative;
    margin-bottom: var(--space-md);
  }
  .mini-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .pie-chart-wrap {
    width: 100%;
    min-height: 240px;
    height: 240px;
    position: relative;
    margin-bottom: var(--space-md);
  }
  .pie-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .table-wrap { overflow-x: auto; margin-top: var(--space-xs); max-width: 100%; }
  .table-wrap { -webkit-overflow-scrolling: touch; scrollbar-width: thin; }
  .table-wrap table { min-width: 560px; }
  .two-col .table-wrap table { min-width: 100%; }
  table { width: 100%; border-collapse: collapse; }
  th {
    text-align: left;
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--color-text-pebble);
    padding: 10px 12px;
    border-bottom: 2px solid var(--color-stroke-sand);
    white-space: nowrap;
  }
  td {
    padding: 11px 12px;
    font-size: var(--text-sm);
    font-weight: 600;
    border-bottom: 1px solid var(--color-stroke-sand);
    vertical-align: middle;
  }
  .right { text-align: right; }
  .fw-bold { font-weight: 800; }
  .rank { font-weight: 900; color: var(--color-text-pebble); width: 28px; }
  .muted { color: var(--color-text-pebble); font-weight: 600; }
  .total-row td { background: rgba(26,26,26,0.02); }

  /* Badges */
  .method-badge, .source-badge, .void-badge {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .method-stripe  { background: #ede9fe; color: #6d28d9; }
  .method-cash    { background: var(--color-success-bg); color: var(--color-success-fg); }
  .method-bank_transfer { background: var(--color-info-bg); color: var(--color-info-fg); }
  .source-pos         { background: var(--color-info-bg); color: var(--color-info-fg); }
  .source-qr_customer { background: var(--color-success-bg); color: var(--color-success-fg); }
  .source-kiosk       { background: rgba(26,26,26,0.07); color: rgba(26,26,26,0.7); }
  .void-voided   { background: var(--color-error-bg); color: var(--color-error-fg); }
  .void-canceled { background: var(--color-warning-bg, #fef3c7); color: var(--color-warning-fg, #92400e); }

  /* States */
  .loading-state { text-align: center; padding: var(--space-2xl); font-size: var(--text-sm); font-weight: 700; color: var(--color-text-pebble); }
  .empty-state { background: var(--color-field-mist); border-radius: 12px; padding: var(--space-lg); text-align: center; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-pebble); }
  .success-empty { background: var(--color-success-bg); color: var(--color-success-fg); }

  .btn-primary {
    padding: 10px var(--space-lg);
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    min-height: 44px;
    white-space: nowrap;
  }
  .btn-primary:hover { opacity: 0.9; }

  .dd-toast { position: fixed; bottom: 30px; right: 30px; z-index: 2000; background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 14px 20px; border-radius: 14px; font-size: var(--text-sm); font-weight: 700; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
  .dd-toast.error { background: var(--color-brand-persimmon); }

  @media (max-width: 1100px) {
    .two-col { grid-template-columns: 1fr; gap: var(--space-lg); }
  }

  @media (max-width: 1024px) {
    .kpi-val { font-size: var(--text-xl); }
    .kpi-card { min-height: 104px; }
    .table-wrap table { min-width: 540px; }
    .two-col .table-wrap table { min-width: 100%; }
  }

  @media (max-width: 900px) {
    .report-hero { flex-direction: column; align-items: flex-start; }
    .hero-right { align-items: flex-start; width: 100%; }
    .compare-row { align-items: flex-start; }
    .kpi-grid { grid-template-columns: repeat(2, 1fr); }
    .date-row { flex-wrap: wrap; }
    .hero-actions { justify-content: flex-start; }
  }

  @media (max-width: 768px) {
    .date-row {
      width: 100%;
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: var(--space-sm);
      align-items: end;
    }
    .date-field { min-width: 0; }
    .date-field input { width: 100%; min-width: 0; }
    .date-row .btn-primary { width: 100%; grid-column: 1 / -1; }
    .chart-wrap { min-height: 300px; height: 300px; }
    .mini-chart-wrap { min-height: 200px; height: 200px; }
    .pie-chart-wrap { min-height: 220px; height: 220px; }
    th { padding: 9px 10px; }
    td { padding: 10px; }
  }

  @media (max-width: 640px) {
    .report-canvas { gap: var(--space-md); }
    .kpi-grid { grid-template-columns: 1fr; }
    .kpi-card { min-height: 96px; }
    .card-title { margin-bottom: var(--space-md); }
    .chart-wrap { min-height: 260px; height: 260px; }
    .mini-chart-wrap { min-height: 180px; height: 180px; margin-bottom: var(--space-sm); }
    .pie-chart-wrap { min-height: 200px; height: 200px; margin-bottom: var(--space-sm); }
    .table-wrap table { min-width: 520px; }
    .two-col .table-wrap table { min-width: 480px; }
    .card-title h3 { font-size: var(--text-sm); }
    .method-badge, .source-badge, .void-badge { font-size: 10px; padding: 3px 8px; }
    .dd-toast { right: 12px; left: 12px; bottom: 14px; text-align: center; }
  }

  @media (max-width: 520px) {
    .date-row { grid-template-columns: 1fr; }
    :global(.report-canvas .bento-item) { padding: var(--space-md); }
    .table-wrap table { min-width: 480px; }
    .card-title { flex-direction: column; align-items: flex-start; gap: 6px; }
    :global(.page-scroll-area) { padding-left: var(--space-sm); padding-right: var(--space-sm); }
  }

  @media (max-width: 400px) {
    .hero-title { font-size: 1.55rem; }
    .date-field input { min-height: 42px; }
    .btn-primary { width: 100%; }
    .btn-share { width: 100%; justify-content: center; }
    .table-wrap table { min-width: 450px; }
  }

  @media (max-height: 520px) and (orientation: landscape) {
    :global(.page-scroll-area) { padding-top: var(--space-lg); }
    .hero-title { margin: 4px 0; font-size: 1.5rem; }
    .kpi-card { min-height: 96px; }
  }
</style>
