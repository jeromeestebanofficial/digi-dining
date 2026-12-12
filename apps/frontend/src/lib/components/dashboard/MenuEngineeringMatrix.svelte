<script lang="ts">
  import { browser } from '$app/environment';
  import { onDestroy, tick } from 'svelte';
  import type { MenuEngineeringMatrixData, MenuEngineeringMatrixItem } from '$lib/services/dashboard.service';
  import { menuService } from '$lib/services/menu.service';
  import { resolveMenuImageUrl } from '$lib/utils/menu-image';

  /** Branch / display currency formatter */
  export let formatMoney: (amount: number) => string;
  export let data: MenuEngineeringMatrixData | null = null;
  export let branchId: string | undefined;

  let canvasEl: HTMLCanvasElement | undefined;
  let chart: { destroy: () => void; update: () => void } | null = null;
  let categoryId = '';

  let selectedItemId: string | null = null;
  let imageByItemId: Record<string, string | null> = {};
  $: totalVisible = plotItems.length;
  $: medianQty = data?.medians.total_quantity_sold ?? 0;
  $: medianProfit = data?.medians.contribution_margin_per_unit ?? 0;
  $: quadrantCounts = {
    star: plotItems.filter((r) => r.matrix.kind === 'star').length,
    puzzle: plotItems.filter((r) => r.matrix.kind === 'question').length,
    plowhorse: plotItems.filter((r) => r.matrix.kind === 'plowhorse').length,
    dog: plotItems.filter((r) => r.matrix.kind === 'dog').length,
  };

  function colorFor(kind: string): string {
    switch (kind) {
      case 'star':
        return '#15803d';
      case 'dog':
        return '#94a3b8';
      case 'plowhorse':
        return '#c2410c';
      case 'question':
        return '#2563eb';
      default:
        return '#64748b';
    }
  }

  function truncateLabel(name: string, max = 14): string {
    const t = name.trim();
    if (t.length <= max) return t;
    return `${t.slice(0, max - 1)}…`;
  }

  $: plotItems =
    data?.items?.filter((it) => {
      if (it.contribution_margin_per_unit === null) return false;
      if (!categoryId) return true;
      return it.category_id === categoryId;
    }) ?? [];

  $: excludedNoRecipe =
    data?.items?.filter((it) => {
      if (it.contribution_margin_per_unit !== null) return false;
      if (!categoryId) return true;
      return it.category_id === categoryId;
    }).length ?? 0;
  $: selectedItem = selectedItemId ? plotItems.find((r) => r.menu_item_id === selectedItemId) ?? null : null;
  $: selectedImageUrl = selectedItem ? (imageByItemId[selectedItem.menu_item_id] ?? null) : null;

  async function loadItemImages() {
    if (!browser || !branchId) {
      imageByItemId = {};
      return;
    }
    try {
      const res = await menuService.getItems({ branchId });
      const mapped: Record<string, string | null> = {};
      for (const item of res.data ?? []) {
        mapped[item.id] = resolveMenuImageUrl(item.image_path);
      }
      imageByItemId = mapped;
    } catch {
      imageByItemId = {};
    }
  }

  type MatrixPoint = {
    x: number;
    y: number;
    menu_item_id: string;
    name: string;
    kind: string;
    label: string;
    category_name: string | null;
    total_quantity_sold: number;
    contribution_margin_per_unit: number;
    total_revenue: number;
  };

  function rgba(hex: string, a: number): string {
    const h = hex.replace('#', '').trim();
    if (h.length !== 6) return hex;
    const r = Number.parseInt(h.slice(0, 2), 16);
    const g = Number.parseInt(h.slice(2, 4), 16);
    const b = Number.parseInt(h.slice(4, 6), 16);
    return `rgba(${r}, ${g}, ${b}, ${a})`;
  }

  function buildChartSpec(d: MenuEngineeringMatrixData, rows: MenuEngineeringMatrixItem[]) {
    const medQ = d.medians.total_quantity_sold;
    const medCm = d.medians.contribution_margin_per_unit;

    const xs = rows.map((r) => r.total_quantity_sold);
    const ys = rows.map((r) => r.contribution_margin_per_unit!);
    const minX = xs.length ? Math.min(...xs) : 0;
    const maxX = xs.length ? Math.max(...xs) : 1;
    const minY = ys.length ? Math.min(...ys) : 0;
    const maxY = ys.length ? Math.max(...ys) : 1;

    const xSpan = Math.max(maxX - minX, 1e-6);
    const ySpan = Math.max(maxY - minY, 1e-6);
    const xPad = Math.max(xSpan * 0.08, 1);
    const yPad = Math.max(ySpan * 0.08, 0.01);

    let xMin = Math.max(0, minX - xPad);
    let xMax = maxX + xPad;
    let yMin = minY - yPad;
    let yMax = maxY + yPad;

    xMin = Math.min(xMin, medQ);
    xMax = Math.max(xMax, medQ);
    yMin = Math.min(yMin, medCm);
    yMax = Math.max(yMax, medCm);

    const xBreath = Math.max((xMax - xMin) * 0.02, 0.25);
    const yBreath = Math.max((yMax - yMin) * 0.02, 0.01);
    xMin -= xBreath;
    xMax += xBreath;
    yMin -= yBreath;
    yMax += yBreath;

    const points: MatrixPoint[] = rows.map((r) => ({
      x: r.total_quantity_sold,
      y: r.contribution_margin_per_unit!,
      menu_item_id: r.menu_item_id,
      name: r.name,
      kind: r.matrix.kind,
      label: r.matrix.label,
      category_name: r.category_name,
      total_quantity_sold: r.total_quantity_sold,
      contribution_margin_per_unit: r.contribution_margin_per_unit!,
      total_revenue: r.total_revenue,
    }));

    return { xMin, xMax, yMin, yMax, medQ, medCm, points };
  }

  async function renderChart() {
    if (!browser || !canvasEl || !data) return;
    if (plotItems.length === 0) {
      chart?.destroy();
      chart = null;
      return;
    }

    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const memLabelsPlugin = {
      id: 'memLabels',
      afterDatasetsDraw: (c: any) => {
        const ctx: CanvasRenderingContext2D = c.ctx;
        const meta = c.getDatasetMeta(0);
        if (!meta?.data?.length) return;
        const fontSize = c.width < 520 ? 9 : 10;
        ctx.save();
        ctx.font = `800 ${fontSize}px system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif`;
        ctx.textBaseline = 'middle';
        for (let i = 0; i < meta.data.length; i++) {
          const pt = meta.data[i];
          const raw = c.data.datasets[0].data[i] as MatrixPoint;
          if (!pt || !raw?.name) continue;
          const text = truncateLabel(String(raw.name), c.width < 520 ? 14 : 18);
          const x = pt.x + 8;
          const y = pt.y;
          const padX = 4;
          const padY = 2;
          const w = ctx.measureText(text).width;
          ctx.fillStyle = 'rgba(255,255,255,0.92)';
          ctx.strokeStyle = 'rgba(15,23,42,0.14)';
          ctx.lineWidth = 1;
          const rx = x - padX;
          const ry = y - (fontSize / 2 + padY);
          const rw = w + padX * 2;
          const rh = fontSize + padY * 2;
          const r = 4;
          ctx.beginPath();
          ctx.moveTo(rx + r, ry);
          ctx.lineTo(rx + rw - r, ry);
          ctx.quadraticCurveTo(rx + rw, ry, rx + rw, ry + r);
          ctx.lineTo(rx + rw, ry + rh - r);
          ctx.quadraticCurveTo(rx + rw, ry + rh, rx + rw - r, ry + rh);
          ctx.lineTo(rx + r, ry + rh);
          ctx.quadraticCurveTo(rx, ry + rh, rx, ry + rh - r);
          ctx.lineTo(rx, ry + r);
          ctx.quadraticCurveTo(rx, ry, rx + r, ry);
          ctx.closePath();
          ctx.fill();
          ctx.stroke();
          ctx.fillStyle = 'rgba(15,23,42,0.9)';
          ctx.fillText(text, x, y);
        }
        ctx.restore();
      },
    };

    const { xMin, xMax, yMin, yMax, medQ, medCm, points } = buildChartSpec(data, plotItems);
    const colors = { star: '#15803d', puzzle: '#2563eb', plowhorse: '#c2410c', dog: '#64748b' };
    const quadrantBg = (chart: any, color: string, rtl = false) => {
      const area = chart.chartArea;
      if (!area) return rgba(color, 0.18);
      const g = chart.ctx.createLinearGradient(area.left, area.top, area.right, area.top);
      g.addColorStop(rtl ? 1 : 0, rgba(color, 0.22));
      g.addColorStop(rtl ? 0 : 1, 'transparent');
      return g;
    };

    const counts = quadrantCounts;
    const memMatrixOverlayPlugin = {
      id: 'memMatrixOverlay',
      beforeDatasetsDraw: (c: any) => {
        const { ctx, chartArea, scales } = c;
        if (!chartArea || !scales?.x || !scales?.y) return;
        const xScale = scales.x;
        const yScale = scales.y;
        const xMid = xScale.getPixelForValue(medQ);
        const yMid = yScale.getPixelForValue(medCm);
        const left = chartArea.left;
        const right = chartArea.right;
        const top = chartArea.top;
        const bottom = chartArea.bottom;

        ctx.save();
        ctx.fillStyle = quadrantBg(c, colors.puzzle, false);
        ctx.fillRect(left, top, xMid - left, yMid - top);

        ctx.fillStyle = quadrantBg(c, colors.star, true);
        ctx.fillRect(xMid, top, right - xMid, yMid - top);

        ctx.fillStyle = quadrantBg(c, colors.dog, false);
        ctx.fillRect(left, yMid, xMid - left, bottom - yMid);

        ctx.fillStyle = quadrantBg(c, colors.plowhorse, true);
        ctx.fillRect(xMid, yMid, right - xMid, bottom - yMid);

        ctx.strokeStyle = 'rgba(15, 23, 42, 0.38)';
        ctx.setLineDash([6, 6]);
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(xMid, top);
        ctx.lineTo(xMid, bottom);
        ctx.moveTo(left, yMid);
        ctx.lineTo(right, yMid);
        ctx.stroke();
        ctx.setLineDash([]);

        ctx.font = '900 12px system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif';
        ctx.fillStyle = rgba(colors.puzzle, 0.88);
        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        ctx.fillText(`Puzzles (${counts.puzzle})`, left + 8, top + 8);

        ctx.fillStyle = rgba(colors.star, 0.88);
        ctx.textAlign = 'right';
        ctx.fillText(`Stars (${counts.star})`, right - 8, top + 8);

        ctx.fillStyle = rgba(colors.dog, 0.88);
        ctx.textAlign = 'left';
        ctx.textBaseline = 'bottom';
        ctx.fillText(`Dogs (${counts.dog})`, left + 8, bottom - 8);

        ctx.fillStyle = rgba(colors.plowhorse, 0.88);
        ctx.textAlign = 'right';
        ctx.fillText(`Plowhorses (${counts.plowhorse})`, right - 8, bottom - 8);
        ctx.restore();
      },
    };

    const config = {
      type: 'scatter',
      data: {
        datasets: [
          {
            label: 'Items',
            data: points,
            parsing: false,
            pointRadius: 6,
            pointHoverRadius: 8,
            pointBorderWidth: 2,
            pointBorderColor: (c: any) => colorFor((c.raw as MatrixPoint)?.kind ?? ''),
            pointBackgroundColor: (c: any) => rgba(colorFor((c.raw as MatrixPoint)?.kind ?? ''), 0.22),
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: 220 },
        onClick: (_e: any, els: any[]) => {
          const hit = els?.[0];
          if (!hit) return;
          const raw = points[hit.index];
          selectedItemId = raw?.menu_item_id ?? null;
        },
        scales: {
          x: {
            min: xMin,
            max: xMax,
            title: { display: true, text: 'Total quantity sold' },
            ticks: { callback: (v: any) => String(Math.round(Number(v))) },
          },
          y: {
            min: yMin,
            max: yMax,
            title: { display: true, text: 'Contribution margin ($ / unit)' },
            ticks: { callback: (v: any) => formatMoney(Number(v)) },
          },
        },
        plugins: {
          legend: { display: false },
          tooltip: {
            mode: 'nearest',
            intersect: true,
            callbacks: {
              title: (items: any[]) => {
                const r = items?.[0]?.raw as MatrixPoint | undefined;
                return r?.name ?? '';
              },
              label: (item: any) => {
                const r = item?.raw as MatrixPoint | undefined;
                if (!r) return [];
                return [
                  `Group: ${r.label}`,
                  `Profit / unit: ${formatMoney(r.contribution_margin_per_unit)}`,
                  `Total sold: ${r.total_quantity_sold}`,
                  `Total revenue: ${formatMoney(r.total_revenue)}`,
                ];
              },
            },
          },
        },
      },
    } as any;

    chart?.destroy();
    chart = null;
    chart = new ChartCtor(canvasEl, {
      ...config,
      plugins: [memMatrixOverlayPlugin, memLabelsPlugin],
    });
  }

  /** Re-run when filter, data, or display currency formatting changes. */
  $: if (browser && data && canvasEl) {
    void categoryId;
    void plotItems;
    void formatMoney;
    void tick().then(() => renderChart());
  }
  $: if (browser) {
    void branchId;
    void loadItemImages();
  }

  onDestroy(() => {
    chart?.destroy();
    chart = null;
  });
</script>

<div class="mem-card">
  <div class="mem-head">
    <div class="mem-titles">
      <span class="bento-lbl">Menu engineering matrix</span>
      <p class="mem-desc">
        Compare <strong>volume</strong> (X) vs <strong>profit per unit</strong> (Y). Dashed median lines split items into four
        performance groups.
      </p>
    </div>
    {#if data?.categories?.length}
      <label class="mem-filter">
        <span class="mem-filter-lbl">Category</span>
        <select class="mem-select" bind:value={categoryId} aria-label="Filter by category">
          <option value="">All categories</option>
          {#each data.categories as c}
            <option value={c.id}>{c.name}</option>
          {/each}
        </select>
      </label>
    {/if}
  </div>

  <div class="mem-kpis">
    <div class="mem-kpi">
      <span class="mem-kpi-label">Items plotted</span>
      <strong class="mem-kpi-value">{totalVisible}</strong>
    </div>
    <div class="mem-kpi">
      <span class="mem-kpi-label">Median quantity</span>
      <strong class="mem-kpi-value">{Math.round(medianQty)}</strong>
    </div>
    <div class="mem-kpi">
      <span class="mem-kpi-label">Median profit / unit</span>
      <strong class="mem-kpi-value">{formatMoney(medianProfit)}</strong>
    </div>
  </div>

  <div class="mem-legend-grid">
    <div class="mem-legend-card star">
      <span class="mem-legend-title">Stars</span>
      <span class="mem-legend-sub">High volume, high margin</span>
      <strong class="mem-legend-count">{quadrantCounts.star}</strong>
    </div>
    <div class="mem-legend-card puzzle">
      <span class="mem-legend-title">Puzzles</span>
      <span class="mem-legend-sub">Low volume, high margin</span>
      <strong class="mem-legend-count">{quadrantCounts.puzzle}</strong>
    </div>
    <div class="mem-legend-card plowhorse">
      <span class="mem-legend-title">Plowhorses</span>
      <span class="mem-legend-sub">High volume, lower margin</span>
      <strong class="mem-legend-count">{quadrantCounts.plowhorse}</strong>
    </div>
    <div class="mem-legend-card dog">
      <span class="mem-legend-title">Dogs</span>
      <span class="mem-legend-sub">Low volume, low margin</span>
      <strong class="mem-legend-count">{quadrantCounts.dog}</strong>
    </div>
  </div>

  {#if data && plotItems.length > 0}
    <div class="mem-chart-wrap">
      <canvas class="mem-chart" bind:this={canvasEl}></canvas>
    </div>
    {#if selectedItem}
      <div class="mem-selected">
        <div class="mem-selected-image-wrap">
          {#if selectedImageUrl}
            <img class="mem-selected-image" src={selectedImageUrl} alt={selectedItem.name} />
          {:else}
            <div class="mem-selected-placeholder">No picture</div>
          {/if}
        </div>
        <div class="mem-selected-info">
          <div class="mem-selected-top">
            <strong class="mem-selected-name">{selectedItem.name}</strong>
            <span class="mem-selected-kind">{selectedItem.matrix.label}</span>
          </div>
          <div class="mem-selected-grid">
            <div><span>Category</span><strong>{selectedItem.category_name ?? 'Uncategorized'}</strong></div>
            <div><span>Total sold</span><strong>{selectedItem.total_quantity_sold}</strong></div>
            <div><span>Profit / unit</span><strong>{formatMoney(selectedItem.contribution_margin_per_unit ?? 0)}</strong></div>
            <div><span>Total revenue</span><strong>{formatMoney(selectedItem.total_revenue)}</strong></div>
          </div>
        </div>
      </div>
    {/if}
    {#if excludedNoRecipe > 0}
      <p class="mem-foot">
        {excludedNoRecipe} item{excludedNoRecipe === 1 ? '' : 's'} without recipe cost {excludedNoRecipe === 1 ? 'is' : 'are'} not
        shown (assign a recipe to include them).
      </p>
    {/if}
  {:else if data}
    <p class="mem-empty">
      {#if data.items.length === 0}
        No menu item sales in this period for the selected date range.
      {:else}
        No items with recipe-based margin in this category for the selected range. Add a base recipe to see
        contribution margin per unit.
      {/if}
    </p>
  {/if}
</div>

<style>
  .mem-card {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }
  .mem-head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
  }
  .mem-titles {
    flex: 1;
    min-width: 220px;
  }
  .mem-desc {
    margin: 0;
    font-size: 12px;
    line-height: 1.45;
    color: var(--color-text-pebble);
  }
  .mem-desc strong {
    color: var(--color-text-ink);
    font-weight: 800;
  }
  .mem-filter {
    display: flex;
    flex-direction: column;
    gap: 4px;
    flex-shrink: 0;
  }
  .mem-filter-lbl {
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .mem-select {
    min-width: 180px;
    padding: 8px 10px;
    border-radius: 8px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    font-size: 13px;
  }
  .mem-kpis {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
  }
  .mem-kpi {
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    background: var(--color-surface-pure);
    padding: 8px 10px;
    display: flex;
    flex-direction: column;
    gap: 3px;
  }
  .mem-kpi-label {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--color-text-pebble);
  }
  .mem-kpi-value {
    font-size: 14px;
    font-weight: 900;
    color: var(--color-text-ink);
    line-height: 1.2;
  }
  .mem-legend-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
  }
  .mem-legend-card {
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    padding: 8px 10px;
    background: var(--color-surface-pure);
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .mem-legend-title {
    font-size: 11px;
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .mem-legend-sub {
    font-size: 10px;
    color: var(--color-text-pebble);
    font-weight: 600;
    line-height: 1.35;
  }
  .mem-legend-count {
    margin-top: 3px;
    font-size: 14px;
    font-weight: 900;
    line-height: 1;
  }
  .mem-legend-card.star .mem-legend-count { color: #15803d; }
  .mem-legend-card.puzzle .mem-legend-count { color: #2563eb; }
  .mem-legend-card.plowhorse .mem-legend-count { color: #c2410c; }
  .mem-legend-card.dog .mem-legend-count { color: #64748b; }
  .mem-chart-wrap {
    min-height: 340px;
    width: 100%;
  }
  .mem-chart {
    width: 100%;
    min-height: 340px;
    height: 340px;
    display: block;
  }
  .mem-selected {
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    background: var(--color-surface-pure);
    padding: 10px;
    display: grid;
    grid-template-columns: 84px 1fr;
    gap: 10px;
    align-items: start;
  }
  .mem-selected-image-wrap {
    width: 84px;
    height: 84px;
    border-radius: 10px;
    overflow: hidden;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
  }
  .mem-selected-image {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
  }
  .mem-selected-placeholder {
    width: 100%;
    height: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .mem-selected-info {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
  }
  .mem-selected-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }
  .mem-selected-name {
    font-size: 14px;
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .mem-selected-kind {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--color-text-pebble);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 999px;
    padding: 2px 8px;
  }
  .mem-selected-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
  }
  .mem-selected-grid div {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .mem-selected-grid span {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .mem-selected-grid strong {
    font-size: 12px;
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .mem-foot {
    margin: 0;
    font-size: 11px;
    color: var(--color-text-pebble);
  }
  .mem-empty {
    margin: 0;
    padding: 16px;
    font-size: 13px;
    color: var(--color-text-pebble);
    background: var(--color-field-mist);
    border-radius: 10px;
  }
  @media (max-width: 900px) {
    .mem-kpis {
      grid-template-columns: 1fr 1fr;
    }
    .mem-legend-grid {
      grid-template-columns: 1fr 1fr;
    }
    .mem-chart-wrap,
    .mem-chart {
      min-height: 320px;
    }
    .mem-chart {
      height: 320px;
    }
    .mem-selected {
      grid-template-columns: 72px 1fr;
    }
    .mem-selected-image-wrap {
      width: 72px;
      height: 72px;
    }
  }
  @media (max-width: 640px) {
    .mem-head {
      gap: 8px;
    }
    .mem-titles {
      min-width: 0;
    }
    .mem-desc {
      font-size: 11px;
      line-height: 1.4;
    }
    .mem-filter {
      width: 100%;
    }
    .mem-select {
      width: 100%;
      min-width: 0;
    }
    .mem-kpis {
      grid-template-columns: 1fr;
    }
    .mem-legend-grid {
      grid-template-columns: 1fr;
    }
    .mem-chart-wrap,
    .mem-chart {
      min-height: 260px;
    }
    .mem-chart {
      height: 260px;
    }
    .mem-selected {
      grid-template-columns: 1fr;
    }
    .mem-selected-image-wrap {
      width: 100%;
      height: 140px;
    }
    .mem-selected-grid {
      grid-template-columns: 1fr;
    }
  }
  :global(.mem-tip) {
    padding: 10px 12px;
    min-width: 200px;
    background: var(--color-surface-canvas, #fff);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 8px;
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.08);
  }
  :global(.mem-tip-name) {
    font-weight: 800;
    color: var(--color-text-ink);
    margin-bottom: 8px;
    font-size: 13px;
  }
  :global(.mem-tip-row) {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    font-size: 12px;
    color: var(--color-text-pebble);
    margin-top: 4px;
  }
  :global(.mem-tip-row strong) {
    color: var(--color-text-ink);
    font-weight: 700;
  }
</style>
