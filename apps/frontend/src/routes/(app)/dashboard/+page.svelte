<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { onDestroy, onMount, tick } from 'svelte';
  import { get } from 'svelte/store';
  import { browser } from '$app/environment';
  import { goto, preloadCode, preloadData } from '$app/navigation';
  import { currentUser, userCan } from '$lib/stores/auth.store';
  import { logoutAndRedirect } from '$lib/services/session.service';
  import { branchService } from '$lib/services/branch.service';
  import { inventoryService } from '$lib/services/inventory.service';
  import { orderService } from '$lib/services/order.service';
  import { menuService, type MenuItem } from '$lib/services/menu.service';
  import { catalogService } from '$lib/services/catalog.service';
  import { tableService } from '$lib/services/table.service';
  import type { RestaurantTable } from '$lib/types/table.types';
  import { payableService } from '$lib/services/payable.service';
  import { notificationService } from '$lib/services/notification.service';
  import { securityService } from '$lib/services/security.service';
  import { connectUserInboxEcho, disconnectUserInboxEcho } from '$lib/realtime/user-inbox-echo';
  import { PERMISSIONS } from '$lib/config/permissions.config';
  import type { OrderSummary } from '$lib/services/order.service';
  import { branches, activeBranch, setActiveBranch, setBranchList, switchBranch } from '$lib/stores/branch.store';
  import type { Branch, InventoryStats, PayableDashboardData } from '$lib/types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { resolveBranchCurrency } from '$lib/utils/format';
  import { moneyDisplay } from '$lib/stores/money-display.store';
  import {
    dashboardService,
    type BusinessData,
    type BranchOpsData,
    type MenuEngineeringMatrixData,
  } from '$lib/services/dashboard.service';
  import MenuEngineeringMatrix from '$lib/components/dashboard/MenuEngineeringMatrix.svelte';
  import BranchViewCharts from '$lib/components/dashboard/BranchViewCharts.svelte';
  import SyncActivityPill from '$lib/components/shared/SyncActivityPill.svelte';
  import { dashboardDatePreset, dashboardDateRange, DATE_PRESETS, type DatePreset } from '$lib/stores/report-date-range.store';
  import { requiredPermissionForPath } from '$lib/config/route-permissions.config';
  import { swrFetch, swrGet } from '$lib/utils/swr-cache';
  import { db } from '$lib/offline/db';
  import { linkRequiresOnline } from '$lib/offline/requires-online';

  // ── UI state ───────────────────────────────────────────────────────────
  let showBranchMenu  = false;
  let showProfileMenu = false;
  let loadingLink: string | null = null;
  let currentTime = '';
  let invStats: InventoryStats = { total: 0, lowStock: 0, oos: 0, expiring: 0 };
  let invLoaded = false;
  let notifUnread = 0;
  let orderSummary: OrderSummary = { today_orders: 0, today_revenue: 0, active_orders: 0, avg_order_value: 0 };
  let orderSummaryLoaded = false;

  let payables: PayableDashboardData | null = null;
  let payablesLoaded = false;

  // ── Bento analytics ────────────────────────────────────────────────────
  let businessData: BusinessData | null = null;
  let branchOpsData: BranchOpsData | null = null;
  let matrixData: MenuEngineeringMatrixData | null = null;
  let topBranchesCanvasEl: HTMLCanvasElement | null = null;
  let topBranchesChart: { destroy: () => void } | null = null;
  let stockAlertsCanvasEl: HTMLCanvasElement | null = null;
  let stockAlertsChart: { destroy: () => void } | null = null;
  let voidsTrendCanvasEl: HTMLCanvasElement | null = null;
  let voidsTrendChart: { destroy: () => void } | null = null;
  let bentoLoaded = false;
  let bentoLoading = false;

  interface OnboardingStep {
    id: string;
    label: string;
    description: string;
    link: string;
    done: boolean;
  }
  let onboardingSteps: OnboardingStep[] = [];
  let onboardingLoaded = false;
  let onboardingDismissed = false;
  $: completedSteps = onboardingSteps.filter(s => s.done).length;
  $: allDone = onboardingSteps.length > 0 && completedSteps === onboardingSteps.length;
  $: canSeeOnboarding = $currentUser?.role === 'owner' || $currentUser?.role === 'manager';

  /** Owner/manager with dashboard.view: overview collapsed by default; metrics load on first expand. */
  let dashboardOverviewOpen = false;
  let overviewFetchedOnce = false;
  let overviewLoadInFlight: Promise<void> | null = null;
  let overviewStickyTop = 60;
  $: canViewDashboardOverview = $currentUser != null && userCan(PERMISSIONS.DASHBOARD_VIEW);

  $: lazyOverview =
    ($currentUser?.role === 'owner' || $currentUser?.role === 'manager') &&
    canViewDashboardOverview;
  $: showOverviewContent = canViewDashboardOverview && (!lazyOverview || dashboardOverviewOpen);

  /** Eagle Eye: owner with more than one branch. Ground View: all other dashboard.view users. */
  $: isEagleEye = $currentUser?.role === 'owner' && $branches.length > 1;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  async function ensureBranchList() {
    if (get(branches).length) return;
    try {
      const res = await branchService.getAll();
      const list = res.data ?? [];
      setBranchList(list);
      if (list.length && !get(activeBranch)) setActiveBranch(list[0]);
    } catch { /* already loaded by layout */ }
  }

  async function loadDashboardOverview() {
    if (overviewLoadInFlight) return overviewLoadInFlight;
    overviewLoadInFlight = (async () => {
      try {
        const ab = get(activeBranch);
        type OverviewCache = { inv: InventoryStats; order: OrderSummary };
        const cacheKey = `dash_overview_${ab?.id ?? 'none'}`;
        const { data: cached } = await swrFetch<OverviewCache>(
          cacheKey,
          async () => {
            const [sRes, oRes] = await Promise.all([
              inventoryService.getStats(ab?.id),
              orderService.summary(ab?.id).catch(() => ({
                data: { today_orders: 0, today_revenue: 0, active_orders: 0, avg_order_value: 0 },
              })),
            ]);
            return { inv: sRes.data, order: oRes.data };
          },
          {
            ttl: 2 * 60_000,
            staleTtl: 10 * 60_000,
            onUpdate: (d) => { invStats = d.inv; invLoaded = true; orderSummary = d.order; orderSummaryLoaded = true; },
          },
        );
        invStats = cached.inv;
        invLoaded = true;
        orderSummary = cached.order;
        orderSummaryLoaded = true;
      } catch { /* inventory may not be set up yet */ }

      await loadPayables();

      try {
        if (userCan(PERMISSIONS.DASHBOARD_VIEW)) {
          const u = await notificationService.unreadCount();
          notifUnread = u.count ?? 0;
          if (browser) {
            const tok = localStorage.getItem('dd_token');
            const uid = get(currentUser)?.id;
            if (tok && uid != null) {
              connectUserInboxEcho(tok, uid, (c) => {
                notifUnread = c;
              });
            }
          }
        }
      } catch {
        notifUnread = 0;
      }

      if (lazyOverview) {
        try { await loadBentoData(get(dashboardDateRange)); } catch { /* already handled inside */ }
      }

      await loadOnboardingChecklist();

      overviewFetchedOnce = true;
    })();
    try {
      await overviewLoadInFlight;
    } finally {
      overviewLoadInFlight = null;
    }
  }

  function resetDashboardBranchData() {
    invStats = { total: 0, lowStock: 0, oos: 0, expiring: 0 };
    invLoaded = false;
    orderSummary = { today_orders: 0, today_revenue: 0, active_orders: 0, avg_order_value: 0 };
    orderSummaryLoaded = false;
    payables = null;
    payablesLoaded = false;
    branchOpsData = null;
    matrixData = null;
    bentoLoaded = false;
    bentoLoading = false;
    onboardingSteps = [];
    onboardingLoaded = false;
    overviewFetchedOnce = false;
    overviewLoadInFlight = null;
  }

  async function reloadDashboardForBranch() {
    const u = get(currentUser);
    const canSeeOverview = userCan(PERMISSIONS.DASHBOARD_VIEW);
    const isOwnerOrManager = u?.role === 'owner' || u?.role === 'manager';
    if (!canSeeOverview && !isOwnerOrManager) return;
    if (!canSeeOverview) {
      await loadOnboardingChecklist();
      return;
    }
    if (!lazyOverview || dashboardOverviewOpen) {
      await loadDashboardOverview();
    } else {
      await loadOnboardingChecklist();
    }
  }

  /** Serializes bento loads so concurrent callers (e.g. lazy overview mount + expand) do not skip a fetch. */
  let bentoChain: Promise<void> = Promise.resolve();

  function loadBentoData(range: { from: string; to: string }): Promise<void> {
    bentoChain = bentoChain.then(() => runBentoData(range));
    return bentoChain;
  }

  async function runBentoData(range: { from: string; to: string }) {
    bentoLoading = true;
    try {
      const ab = get(activeBranch);
      type BentoCache = { business: BusinessData | null; ops: BranchOpsData | null; matrix: MenuEngineeringMatrixData | null };
      const cacheKey = `dash_bento_${ab?.id ?? 'none'}_${range.from}_${range.to}`;

      function applyBento(d: BentoCache) {
        businessData = d.business;
        branchOpsData = d.ops;
        matrixData = d.matrix;
      }

      const { data } = await swrFetch<BentoCache>(
        cacheKey,
        async () => {
          const calls: Promise<void>[] = [];
          let business: BusinessData | null = null;
          let ops: BranchOpsData | null = null;
          let matrix: MenuEngineeringMatrixData | null = null;
          if (isEagleEye) {
            calls.push(dashboardService.getBusiness({ from: range.from, to: range.to }).then(d => { business = d; }).catch(() => {}));
          }
          if (ab?.id) {
            calls.push(dashboardService.getBranchOps(ab.id, { from: range.from, to: range.to }).then(d => { ops = d; }).catch(() => {}));
            calls.push(dashboardService.getMenuEngineeringMatrix(ab.id, { from: range.from, to: range.to }).then(d => { matrix = d; }).catch(() => {}));
          }
          await Promise.all(calls);
          return { business, ops, matrix };
        },
        { ttl: 2 * 60_000, staleTtl: 10 * 60_000, onUpdate: applyBento },
      );
      applyBento(data);
    } finally {
      bentoLoaded  = true;
      bentoLoading = false;
    }
  }

  async function selectPreset(preset: DatePreset) {
    dashboardDatePreset.set(preset);
    if (lazyOverview && overviewFetchedOnce) await loadBentoData(get(dashboardDateRange));
  }

  let exportingBusiness = false;
  let exportingBranchOps = false;

  async function downloadExport(
    type: 'business' | 'branch-ops',
    format: 'csv' | 'pdf'
  ) {
    const range  = get(dashboardDateRange);
    const label  = range.label;
    const ab     = get(activeBranch);
    if (type === 'business') {
      if (exportingBusiness) return;
      exportingBusiness = true;
      try {
        const blob = await dashboardService.exportBusiness({ from: range.from, to: range.to, label, format });
        triggerDownload(blob, `business-summary-${range.from}-${range.to}.${format}`);
      } catch { /* best-effort */ }
      exportingBusiness = false;
    } else {
      if (!ab?.id || exportingBranchOps) return;
      exportingBranchOps = true;
      try {
        const blob = await dashboardService.exportBranchOps(ab.id, { from: range.from, to: range.to, label, format });
        triggerDownload(blob, `branch-ops-${range.from}-${range.to}.${format}`);
      } catch { /* best-effort */ }
      exportingBranchOps = false;
    }
  }

  function triggerDownload(blob: Blob, filename: string) {
    const url = URL.createObjectURL(blob);
    const a   = document.createElement('a');
    a.href     = url;
    a.download = filename;
    a.click();
    URL.revokeObjectURL(url);
  }

  async function renderTopBranchesChart() {
    if (!browser || !topBranchesCanvasEl || !businessData?.top_branches?.length) {
      topBranchesChart?.destroy();
      topBranchesChart = null;
      return;
    }

    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;
    const labels = businessData.top_branches.map((b) => b.name);
    const revenues = businessData.top_branches.map((b) => b.revenue);
    const orders = businessData.top_branches.map((b) => b.orders);

    topBranchesChart?.destroy();
    topBranchesChart = new ChartCtor(topBranchesCanvasEl, {
      type: 'bar',
      data: {
        labels,
        datasets: [
          {
            type: 'bar',
            label: 'Revenue',
            data: revenues,
            backgroundColor: 'rgba(227, 66, 52, 0.36)',
            borderColor: 'rgba(227, 66, 52, 0.9)',
            borderWidth: 1.2,
            borderRadius: 8,
            maxBarThickness: 40,
            yAxisID: 'y',
          },
          {
            type: 'line',
            label: 'Orders',
            data: orders,
            borderColor: 'rgba(15, 23, 42, 0.92)',
            backgroundColor: 'rgba(15, 23, 42, 0.08)',
            borderWidth: 2.2,
            tension: 0.28,
            pointRadius: 3,
            pointHoverRadius: 5,
            yAxisID: 'y1',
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
              label: (ctx: any) => {
                const val = Number(ctx.parsed?.y ?? 0);
                if (ctx.datasetIndex === 0) return `Revenue: ${$moneyDisplay.format(val)}`;
                return `Orders: ${Math.round(val)}`;
              },
            },
          },
        },
        scales: {
          y: {
            beginAtZero: true,
            ticks: { callback: (v: string | number) => $moneyDisplay.format(Number(v)) },
          },
          y1: {
            beginAtZero: true,
            position: 'right',
            grid: { drawOnChartArea: false },
          },
        },
      },
    } as any);
  }

  async function renderBranchOpsCharts() {
    if (!browser || !branchOpsData) {
      stockAlertsChart?.destroy();
      stockAlertsChart = null;
      voidsTrendChart?.destroy();
      voidsTrendChart = null;
      return;
    }

    const chartAuto = await import('chart.js/auto');
    const ChartCtor = (chartAuto as any).default ?? (chartAuto as any).Chart;

    if (stockAlertsCanvasEl) {
      stockAlertsChart?.destroy();
      stockAlertsChart = new ChartCtor(stockAlertsCanvasEl, {
        type: 'pie',
        data: {
          labels: ['Out of Stock', 'Low Stock'],
          datasets: [
            {
              data: [branchOpsData.stock_alerts.oos, branchOpsData.stock_alerts.low_stock],
              backgroundColor: ['rgba(227, 66, 52, 0.78)', 'rgba(245, 158, 11, 0.75)'],
              borderColor: ['rgba(227, 66, 52, 1)', 'rgba(245, 158, 11, 1)'],
              borderWidth: 1.2,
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
                label: (ctx: any) => `${ctx.label}: ${Math.round(Number(ctx.parsed ?? 0))} items`,
              },
            },
          },
        },
      } as any);
    }

    if (voidsTrendCanvasEl) {
      const recentVoids = branchOpsData.recent_voids.slice(0, 8);
      voidsTrendChart?.destroy();
      voidsTrendChart = new ChartCtor(voidsTrendCanvasEl, {
        type: 'bar',
        data: {
          labels: recentVoids.map((v) => `#${v.order_number}`),
          datasets: [
            {
              label: 'Void / Cancel Amount',
              data: recentVoids.map((v) => Number(v.total_amount ?? 0)),
              backgroundColor: recentVoids.map((v) =>
                v.status === 'voided' ? 'rgba(227, 66, 52, 0.65)' : 'rgba(245, 158, 11, 0.65)'
              ),
              borderColor: recentVoids.map((v) =>
                v.status === 'voided' ? 'rgba(227, 66, 52, 0.92)' : 'rgba(245, 158, 11, 0.92)'
              ),
              borderWidth: 1,
              borderRadius: 8,
              maxBarThickness: 36,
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
                label: (ctx: any) => $moneyDisplay.format(Number(ctx.parsed?.y ?? 0)),
              },
            },
          },
          scales: {
            y: {
              beginAtZero: true,
              ticks: {
                callback: (value: string | number) => $moneyDisplay.format(Number(value)),
              },
            },
            x: {
              ticks: {
                maxRotation: 0,
                autoSkip: true,
              },
            },
          },
        },
      } as any);
    }
  }

  async function toggleDashboardOverview() {
    if (!lazyOverview) return;
    dashboardOverviewOpen = !dashboardOverviewOpen;
    if (dashboardOverviewOpen && !overviewFetchedOnce) {
      await loadDashboardOverview();
    }
  }

  // ── Clock ──────────────────────────────────────────────────────────────
  onMount(() => {
    const tickClock = () => {
      currentTime = new Date().toLocaleTimeString([], {
        hour: '2-digit', minute: '2-digit', hour12: true,
      });
    };
    tickClock();
    const t = setInterval(tickClock, 30000);

    let lastBranchId = get(activeBranch)?.id ?? null;
    const branchUnsub = activeBranch.subscribe((branch) => {
      const nextBranchId = branch?.id ?? null;
      if (nextBranchId === lastBranchId) return;
      lastBranchId = nextBranchId;
      resetDashboardBranchData();
      if (nextBranchId) void reloadDashboardForBranch();
    });

    (async () => {
      await ensureBranchList();
      const u = get(currentUser);
      const canSeeOverview = userCan(PERMISSIONS.DASHBOARD_VIEW);
      const isOwnerOrManager = u?.role === 'owner' || u?.role === 'manager';
      const lazy = isOwnerOrManager && canSeeOverview;
      if (!canSeeOverview && !isOwnerOrManager) {
        return;
      }
      if (!canSeeOverview) {
        // Owner/manager without overview permission — load checklist only
        void loadOnboardingChecklist();
        return;
      }
      if (!lazy) {
        await loadDashboardOverview();
      } else {
        // Lazy-overview: checklist loads immediately; metrics load on overview expand
        void loadOnboardingChecklist();
      }
    })();

    const updateOverviewStickyTop = () => {
      if (!browser) return;
      const header = document.querySelector('.topbar') as HTMLElement | null;
      if (!header) {
        overviewStickyTop = 0;
        return;
      }
      const rect = header.getBoundingClientRect();
      // On small screens the header can scroll away, so let the overview pin to top.
      // On larger screens header remains sticky, so this naturally keeps the offset.
      overviewStickyTop = rect.bottom > 0 ? Math.round(rect.bottom) : 0;
    };

    updateOverviewStickyTop();
    window.addEventListener('scroll', updateOverviewStickyTop, { passive: true });
    window.addEventListener('resize', updateOverviewStickyTop);

    return () => {
      clearInterval(t);
      branchUnsub();
      disconnectUserInboxEcho();
      topBranchesChart?.destroy();
      topBranchesChart = null;
      stockAlertsChart?.destroy();
      stockAlertsChart = null;
      voidsTrendChart?.destroy();
      voidsTrendChart = null;
      window.removeEventListener('scroll', updateOverviewStickyTop);
      window.removeEventListener('resize', updateOverviewStickyTop);
    };
  });

  onDestroy(() => {
    topBranchesChart?.destroy();
    topBranchesChart = null;
    stockAlertsChart?.destroy();
    stockAlertsChart = null;
    voidsTrendChart?.destroy();
    voidsTrendChart = null;
  });

  async function loadPayables() {
    try {
      const ab = get(activeBranch);
      const res = await payableService.getDashboard(ab?.id);
      payables = res.data;
      payablesLoaded = true;
    } catch {
      payables = { overdue: [], due_soon: [], upcoming: [], counts: { overdue: 0, due_soon: 0, upcoming: 0 } };
      payablesLoaded = true;
    }
  }

  async function loadOnboardingChecklist() {
    if (onboardingLoaded) return;
    try {
      const ab = get(activeBranch);
      const [catRes, menuRes, menuItemsRes, invRes, summaryRes, tableRes, pinRes] = await Promise.all([
        catalogService.getAll(undefined, undefined, 1, 1),
        menuService.getCategories(),
        menuService.getItems({ branchId: ab?.id }).catch(() => ({ data: [] as MenuItem[] })),
        inventoryService.getStats(ab?.id).catch(() => ({ data: { total: 0 } as InventoryStats })),
        orderService.summary(ab?.id).catch(() => ({ data: { today_orders: 0 } as OrderSummary })),
        tableService.getAll(ab?.id).catch(() => ({ data: [] as RestaurantTable[] })),
        securityService.getPinStatus().catch(() => ({ data: { pin_set: false, pin_must_change: true, pin_locked: false, pin_locked_until: null } })),
      ]);
      const hasBranches = get(branches).length > 0;
      const hasCatalog = (catRes.data?.length ?? catRes.total ?? 0) > 0;
      const hasCategories = (menuRes.data?.length ?? 0) > 0;
      const hasMenuItems = (menuItemsRes.data?.length ?? 0) > 0;
      const hasInventory = (invRes.data?.total ?? 0) > 0;
      // Check all-time: Dexie cache (bootstrapped from server) covers historical
      // orders; today_orders is a live fallback for the very first session load.
      const branchId = ab?.id ?? '';
      const cachedOrderCount = browser && branchId
        ? await db.orders.where('branch_id').equals(branchId).count().catch(() => 0)
        : 0;
      const hasOrders = cachedOrderCount > 0 || (summaryRes.data?.today_orders ?? 0) > 0;
      const taxStepDone = isTaxStepDone();
      const taxStepLink = ab?.id ? `/branch/${ab.id}` : '/branch';
      const hasTableWithQr = (tableRes.data ?? []).some((t: RestaurantTable) => t.active_qr_code !== null);
      const pinStepDone = !!pinRes.data?.pin_set && !pinRes.data?.pin_must_change;

      onboardingSteps = [
        {
          id: 'branch',
          label: 'Create your first branch',
          description: 'Set up your operating location before configuring menu and POS.',
          link: '/branch/create',
          done: hasBranches,
        },
        {
          id: 'catalog',
          label: 'Add catalog items (optional)',
          description: 'Add ingredients/products in Catalog to enable recipe costing.',
          link: '/inventory/catalog',
          done: hasCatalog,
        },
        {
          id: 'tax',
          label: 'Fill tax (optional)',
          description: 'Set tax rates/groups for accurate totals on receipts and reports.',
          link: taxStepLink,
          done: taxStepDone,
        },
        {
          id: 'pin',
          label: 'Change PIN (required)',
          description: 'Set a new secure 6-digit PIN before using sensitive POS and security actions.',
          link: '/settings/security',
          done: pinStepDone,
        },
        {
          id: 'category',
          label: 'Choose category (required)',
          description: 'Organize menu items so they appear in the right menu section.',
          link: '/menus',
          done: hasCategories,
        },
        {
          id: 'menu',
          label: 'Create a menu item',
          description: 'Add your first sellable dish/item for POS and customer ordering.',
          link: '/menus/create',
          done: hasMenuItems,
        },
        {
          id: 'inventory',
          label: 'Add inventory items',
          description: 'Track stock movement and low-stock alerts from day one.',
          link: '/inventory',
          done: hasInventory,
        },
        {
          id: 'table',
          label: 'Add table with QR',
          description: 'Enable dine-in QR ordering by assigning active QR codes to tables.',
          link: '/table-orders',
          done: hasTableWithQr,
        },
        {
          id: 'order',
          label: 'Take your first order',
          description: 'Place a test order to verify your end-to-end workflow.',
          link: '/point-of-sale',
          done: hasOrders,
        },
      ];
      onboardingLoaded = true;
    } catch {
      /* onboarding checks are best-effort */
    }
  }

  function isTaxStepDone(): boolean {
    if (!browser) return false;
    const user = get(currentUser);
    if (!(user?.role === 'owner' || user?.role === 'manager')) return false;
    const userId = user?.id != null ? String(user.id) : 'unknown';
    return localStorage.getItem(`dd_onboarding_tax_seen_${userId}`) === '1';
  }

  function markTaxDone() {
    if (!browser) return;
    const user = get(currentUser);
    if (!(user?.role === 'owner' || user?.role === 'manager')) return;
    const userId = user?.id != null ? String(user.id) : 'unknown';
    localStorage.setItem(`dd_onboarding_tax_seen_${userId}`, '1');
  }

  async function selectBranch(b: Branch) {
    if (b.id === get(activeBranch)?.id) { showBranchMenu = false; return; }
    showBranchMenu = false;
    await switchBranch(b);
  }

  async function nav(link?: string) {
    if (!link || loadingLink) return;
    loadingLink = link;
    showProfileMenu = false;
    showBranchMenu  = false;
    try {
      // Preload destination so route transition only happens when ready.
      await Promise.all([preloadCode(link), preloadData(link)]);
      await goto(link);
    } catch {
      loadingLink = null;
    }
  }

  async function handleLogout() {
    showProfileMenu = false;
    await logoutAndRedirect();
  }

  // ── Helpers ────────────────────────────────────────────────────────────
  function initials(name: string) {
    return name.split(' ').map(w => w[0] ?? '').join('').toUpperCase().slice(0, 2);
  }

  function roleLabel(role: string | undefined) {
    return ({ owner: 'Owner', manager: 'Manager', staff: 'Staff', cashier: 'Cashier' } as Record<string, string>)[role ?? ''] ?? (role ?? 'User');
  }

  // ── Nav sections ───────────────────────────────────────────────────────
  interface NavItem {
    id: string;
    label: string;
    sub: string;
    link: string;
    color: string;
    icon: string;
    stroke?: boolean;
    badge?: number | string;
  }

  interface NavSection {
    title: string;
    accent: string;
    items: NavItem[];
  }

  const sections: NavSection[] = [
    {
      title: 'Operations',
      accent: '#e34234',
      items: [
        {
          id: 'pos',
          label: 'Point of Sale',
          sub: 'Open the POS terminal',
          link: '/point-of-sale',
          color: '#e34234',
          icon: 'M19 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2zm0 11H5V9h14v9zm-7-7a3 3 0 100 6 3 3 0 000-6zm0 4a1 1 0 110-2 1 1 0 010 2zM4 5h16v2H4z',
        },
        {
          id: 'pos-history',
          label: 'POS History',
          sub: 'Past transaction logs',
          link: '/point-of-sale/history',
          color: '#f97316',
          icon: 'M13 3c-4.97 0-9 4.03-9 9H1l3.89 3.89.07.14L9 12H6c0-3.87 3.13-7 7-7s7 3.13 7 7-3.13 7-7 7c-1.93 0-3.68-.79-4.94-2.06l-1.42 1.42C8.27 19.99 10.51 21 13 21c4.97 0 9-4.03 9-9s-4.03-9-9-9zm-1 5v5l4.28 2.54.72-1.21-3.5-2.08V8H12z',
        },
        {
          id: 'kds',
          label: 'Kitchen Display',
          sub: 'Live kitchen order queue',
          link: '/kds',
          color: '#0ea5e9',
          icon: 'M4 5h16v10H4V5zm2 2v6h12V7H6zm-2 12h16v2H4v-2z',
        },
        {
          id: 'table-orders',
          label: 'Table Orders',
          sub: 'Dine-in floor view',
          link: '/table-orders',
          color: '#10b981',
          icon: 'M20 10V5c0-1.1-.9-2-2-2H6c-1.1 0-2 .9-2 2v5H2v2h20v-2h-2zM6 10V5h12v5H6zm0 4h12v5H6v-5z',
        },
        {
          id: 'orders',
          label: 'All Orders',
          sub: 'View and manage orders',
          link: '/orders',
          color: '#6366f1',
          icon: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z',
        },
      ],
    },
    {
      title: 'Menu & Inventory',
      accent: '#8b5cf6',
      items: [
        {
          id: 'menus',
          label: 'Menu Catalog',
          sub: 'Manage categories & items',
          link: '/menus',
          color: '#8b5cf6',
          icon: 'M8.1 13.34l2.83-2.83L3.91 3.5c-1.56 1.56-1.56 4.09 0 5.66l4.19 4.18zm6.78-1.81c1.53.71 3.68.21 5.14-1.25 1.79-1.79 2.15-4.38.81-5.72-1.33-1.33-3.93-.97-5.72.81-1.46 1.46-1.96 3.61-1.25 5.14L3.51 21h2.12l6.98-6.98 6.92 6.98h2.12l-3.88-3.88 2.47-2.47-.71-.71-2.47 2.47-1.28-1.28 2.47-2.47-.71-.71-2.47 2.47-1.19-1.2z',
        },
        {
          id: 'menus-create',
          label: 'Create Menu Item',
          sub: 'Add a new item or category',
          link: '/menus/create',
          color: '#06b6d4',
          icon: 'M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11h-4v4h-2v-4H7v-2h4V7h2v4h4v2z',
        },
        {
          id: 'inventory',
          label: 'Inventory',
          sub: 'Track stock levels',
          link: '/inventory',
          color: '#f59e0b',
          icon: 'M3 13h2v-2H3v2zm0 4h2v-2H3v2zm0-8h2V7H3v2zm4 4h14v-2H7v2zm0 4h14v-2H7v2zM7 7v2h14V7H7z',
        },
        {
          id: 'catalog',
          label: 'Item Catalog',
          sub: 'Ingredients, supplies & products',
          link: '/inventory/catalog',
          color: '#a855f7',
          icon: 'M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-1 9h-4v4h-2v-4H9V9h4V5h2v4h4v2z',
        },
        {
          id: 'recipes',
          label: 'Recipes & BOM',
          sub: 'Ingredient lists for products',
          link: '/inventory/recipes',
          color: '#ec4899',
          icon: 'M14 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z',
        },
        {
          id: 'suppliers',
          label: 'Suppliers',
          sub: 'Vendor contacts & info',
          link: '/inventory/suppliers',
          color: '#14b8a6',
          icon: 'M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z',
        },
        {
          id: 'purchase-orders',
          label: 'Purchase Orders',
          sub: 'Track supplier orders',
          link: '/inventory/purchase-orders',
          color: '#3b82f6',
          icon: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-2 10H7v-2h10v2zm0-4H7V7h10v2z',
        },
      ],
    },
    {
      title: 'Reports & Analytics',
      accent: '#10b981',
      items: [
        {
          id: 'reports',
          label: 'Dashboard Overview',
          sub: 'Business performance summary',
          link: '/reports',
          color: '#10b981',
          icon: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM9 17H7v-7h2v7zm4 0h-2V7h2v10zm4 0h-2v-4h2v4z',
        },
        {
          id: 'reports-sales',
          label: 'Sales Report',
          sub: 'Revenue trends & totals',
          link: '/reports/sales',
          color: '#06b6d4',
          icon: 'M3.5 18.49l6-6.01 4 4L22 6.92l-1.41-1.41-7.09 7.97-4-4L2 16.99z',
        },
        {
          id: 'reports-inventory',
          label: 'Inventory Report',
          sub: 'Stock usage analytics',
          link: '/reports/inventory',
          color: '#f59e0b',
          icon: 'M9 11H7v2h2v-2zm4 0h-2v2h2v-2zm4 0h-2v2h2v-2zm2-7h-1V2h-2v2H8V2H6v2H5c-1.11 0-1.99.9-1.99 2L3 20c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 16H5V9h14v11z',
        },
        {
          id: 'inventory-analytics',
          label: 'Inventory Analytics',
          sub: 'Waste, variance & snapshots',
          link: '/inventory/analytics',
          color: '#ef4444',
          icon: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM9 17H7v-7h2v7zm4 0h-2V7h2v10zm4 0h-2v-4h2v4z',
        },
        {
          id: 'lot-tracking',
          label: 'Lot Tracking',
          sub: 'FEFO expiry management',
          link: '/inventory/lots',
          color: '#f97316',
          icon: 'M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z',
        },
      ],
    },
    {
      title: 'Team & Access',
      accent: '#2563eb',
      items: [
        {
          id: 'staff',
          label: 'Staff Management',
          sub: 'Team members & invitations',
          link: '/staff',
          color: '#2563eb',
          icon: 'M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z',
        },
        {
          id: 'roles',
          label: 'Roles & Permissions',
          sub: 'Access control matrix',
          link: '/staff/roles',
          color: '#7c3aed',
          icon: 'M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z',
        },
        {
          id: 'audit',
          label: 'Audit Log',
          sub: 'Staff & manager activity trail',
          link: '/audit',
          color: '#0f766e',
          icon: 'M12 2L4 6v6c0 5 3.4 7.9 8 9 4.6-1.1 8-4 8-9V6l-8-4zm0 5a2 2 0 110 4 2 2 0 010-4zm0 10c-1.8 0-3.4-.8-4.5-2.1.05-1.5 3-2.4 4.5-2.4s4.45.9 4.5 2.4C15.4 16.2 13.8 17 12 17z',
        },
        {
          id: 'branches',
          label: 'Branches',
          sub: 'Manage locations',
          link: '/branch',
          color: '#374151',
          icon: 'M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z',
        },
        {
          id: 'branch-create',
          label: 'Add Branch',
          sub: 'Register a new location',
          link: '/branch/create',
          color: '#6b7280',
          icon: 'M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11h-4v4h-2v-4H7v-2h4V7h2v4h4v2z',
        },
      ],
    },
    {
      title: 'Settings',
      accent: '#64748b',
      items: [
        {
          id: 'sync-activity',
          label: 'Sync Activity',
          sub: 'Outbox, conflicts & sync log',
          link: '/sync-activity',
          color: '#10b981',
          icon: 'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15',
          stroke: true,
        },
        {
          id: 'notifications',
          label: 'Notifications',
          sub: 'Inbox & delivery preferences',
          link: '/notifications',
          color: '#64748b',
          icon: 'M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0',
        },
        {
          id: 'account',
          label: 'Account',
          sub: 'Profile & personal info',
          link: '/settings/account',
          color: '#8b5cf6',
          icon: 'M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z',
        },
        {
          id: 'security',
          label: 'Security',
          sub: 'Password & sessions',
          link: '/settings/security',
          color: '#e34234',
          icon: 'M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm0 10.99h7c-.53 4.12-3.28 7.79-7 8.94V12H5V6.3l7-3.11v8.8z',
        },
        {
          id: 'subscription',
          label: 'Subscription & Billing',
          sub: 'Plan, invoices & upgrades',
          link: '/manage-subscription-plan',
          color: '#f59e0b',
          icon: 'M20 4H4c-1.11 0-1.99.89-1.99 2L2 18c0 1.11.89 2 2 2h16c1.11 0 2-.89 2-2V6c0-1.11-.89-2-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z',
        },
      ],
    },
  ];

  $: user = $currentUser;

  /** Attention counts for nav badges (details live on /notifications). */
  $: invAttention = invStats.oos + invStats.lowStock + invStats.expiring;
  $: payableAttention = payables
    ? payables.counts.overdue + payables.counts.due_soon + payables.counts.upcoming
    : 0;

  function fmtNavBadge(n: number): string | undefined {
    if (n <= 0) return undefined;
    return n > 99 ? '99+' : String(n);
  }

  $: navSections = sections
    .map((s) => ({
      ...s,
      items: s.items
        .filter((it) => {
          if (it.id === 'audit' && $currentUser?.role !== 'owner') return false;
          if (it.id === 'subscription' && !APP_CONFIG.features.subscriptionBilling) return false;
          const requiredPermission = requiredPermissionForPath(it.link);
          if (!requiredPermission) return true;
          return userCan(requiredPermission);
        })
        .map((it) => {
          if (it.id === 'inventory') {
            const b = fmtNavBadge(invAttention);
            return b != null ? { ...it, badge: b } : { ...it, badge: undefined };
          }
          if (it.id === 'suppliers') {
            const b = fmtNavBadge(payableAttention);
            return b != null ? { ...it, badge: b } : { ...it, badge: undefined };
          }
          if (it.id === 'notifications') {
            const b = fmtNavBadge(notifUnread);
            return b != null ? { ...it, badge: b } : { ...it, badge: undefined };
          }
          if (it.id === 'kds') {
            const b = fmtNavBadge(orderSummary.active_orders);
            return b != null ? { ...it, badge: b } : { ...it, badge: undefined };
          }
          return { ...it, badge: undefined };
        }),
    }))
    .filter((section) => section.items.length > 0);
  $: canCreateBranch = $currentUser != null && userCan(PERMISSIONS.BRANCHES_CREATE);

  $: if (businessData?.top_branches?.length && topBranchesCanvasEl) {
    void businessData.top_branches;
    void tick().then(() => renderTopBranchesChart());
  }
  $: if (branchOpsData && (stockAlertsCanvasEl || voidsTrendCanvasEl)) {
    void branchOpsData;
    void tick().then(() => renderBranchOpsCharts());
  }
</script>

<svelte:head>
  <title>Dashboard | DigiDining</title>
</svelte:head>

<div class="shell">

  <!-- ── Top bar ──────────────────────────────────────────────────────── -->
  <header class="topbar">
    <div class="topbar-left">
      <!-- Brand -->
      <a href="/dashboard" class="brand" aria-label="DigiDining home">
        <AppBrandLogo variant="horizontal" class="dashboard-brand-logo" alt="DigiDining" forceWhite />
      </a>

      <div class="t-divider"></div>

      <!-- Branch selector -->
      <div class="dropdown-wrap">
        <button
          class="branch-btn"
          data-requires-online
          on:click={() => { showBranchMenu = !showBranchMenu; showProfileMenu = false; }}
        >
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/>
          </svg>
          <div class="btn-labels">
            <span class="btn-label-top">BRANCH</span>
            <span class="btn-label-val">{$activeBranch?.name ?? 'Select branch'}</span>
          </div>
          <svg class="chevron" class:flip={showBranchMenu} width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
            <path d="M6 9l6 6 6-6"/>
          </svg>
        </button>

        {#if showBranchMenu}
          <div class="dropdown branch-dd" in:fly={{ y: 6, duration: 180 }} out:fade={{ duration: 100 }}>
            <div class="dd-title">Select Location</div>
            {#if $branches.length === 0}
              <div class="dd-empty">
                No branches.
                {#if canCreateBranch}
                  <button class="dd-link" data-requires-online on:click={() => nav('/branch/create')}>Create one</button>
                {/if}
              </div>
            {:else}
              {#each $branches as b (b.id)}
                <button
                  class="dd-item"
                  data-requires-online
                  class:dd-item-active={b.id === $activeBranch?.id}
                  on:click={() => selectBranch(b)}
                >
                  <span class="dd-dot"></span>
                  <span class="dd-item-name">{b.name}</span>
                  {#if b.id === $activeBranch?.id}
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                  {/if}
                </button>
              {/each}
            {/if}
          </div>
        {/if}
      </div>
    </div>

    <div class="topbar-right">
      {#if lazyOverview}
        <button
          type="button"
          class="analytics-pill branch-btnswitch"
          data-requires-online
          class:analytics-pill--open={dashboardOverviewOpen}
          on:click={() => void toggleDashboardOverview()}
          aria-expanded={dashboardOverviewOpen}
          aria-label={dashboardOverviewOpen ? 'Hide analytics' : 'Show analytics'}
        >
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <path d="M18 20V10M12 20V4M6 20v-6"/>
          </svg>
          <span class="analytics-pill-label">Analytics</span>
          <svg class="chevron" class:flip={dashboardOverviewOpen} width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
            <path d="M6 9l6 6 6-6"/>
          </svg>
        </button>
        <div class="t-divider"></div>
      {/if}
      <SyncActivityPill className="dash-sync-pill" title="View sync activity" />

      <div class="t-divider"></div>

      <span class="clock">{currentTime}</span>

      <div class="t-divider"></div>

      {#if canViewDashboardOverview}
        <div class="notify-wrap">
          <button
            type="button"
            class="notify-btn"
            data-requires-online
            aria-label={notifUnread > 0 ? `${notifUnread} unread notifications` : 'Notifications'}
            on:click={() => { showProfileMenu = false; showBranchMenu = false; nav('/notifications'); }}
          >
            <svg class="notify-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"/>
            </svg>
            {#if notifUnread > 0}
              <span class="notify-badge">{notifUnread > 99 ? '99+' : notifUnread}</span>
            {/if}
          </button>
        </div>
        <div class="t-divider"></div>
      {/if}

      <!-- Profile -->
      <div class="dropdown-wrap">
        <button
          class="profile-btn"
          on:click={() => { showProfileMenu = !showProfileMenu; showBranchMenu = false; }}
        >
          <div class="avatar-sm">{initials(user?.name ?? 'U')}</div>
          <div class="profile-text">
            <span class="profile-name">{user?.name ?? '—'}</span>
            <span class="profile-role">{roleLabel(user?.role)}</span>
          </div>
          <svg class="chevron" class:flip={showProfileMenu} width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
            <path d="M6 9l6 6 6-6"/>
          </svg>
        </button>

        {#if showProfileMenu}
          <div class="dropdown profile-dd" in:fly={{ y: 6, duration: 180 }} out:fade={{ duration: 100 }}>
            <div class="dd-user">
              <div class="dd-avatar">{initials(user?.name ?? 'U')}</div>
              <div>
                <div class="dd-user-name">{user?.name ?? '—'}</div>
                <div class="dd-user-email">{user?.email ?? ''}</div>
              </div>
              <button
                type="button"
                class="dd-close"
                aria-label="Close profile menu"
                on:click={() => (showProfileMenu = false)}
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                  <path d="M18 6L6 18M6 6l12 12"/>
                </svg>
              </button>
            </div>
            <div class="dd-sep"></div>
            <button class="dd-item" data-requires-online on:click={() => nav('/notifications')}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"/></svg>
              Notifications
            </button>
            <button class="dd-item" data-requires-online on:click={() => nav('/settings/account')}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
              Account Settings
            </button>
            <button class="dd-item" data-requires-online on:click={() => nav('/settings/security')}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
              Security
            </button>
            {#if APP_CONFIG.features.subscriptionBilling}
            <button class="dd-item" data-requires-online on:click={() => nav('/manage-subscription-plan')}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
              Subscription
            </button>
            {/if}
            <div class="dd-sep"></div>
            <button class="dd-item dd-logout" on:click={handleLogout}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9"/></svg>
              Sign Out
            </button>
          </div>
        {/if}
      </div>
    </div>
  </header>

  {#if showProfileMenu || showBranchMenu}
    <button
      type="button"
      class="mobile-menu-backdrop"
      aria-label="Close menu"
      on:click={() => { showProfileMenu = false; showBranchMenu = false; }}
    ></button>
  {/if}

  <!-- ── Analytics drawer (dark) — owner/manager analytics panel ──────── -->
  {#if lazyOverview && dashboardOverviewOpen}
    <div class="analytics-drawer" in:fly={{ y: -16, duration: 280 }} out:fade={{ duration: 150 }}>
      <div class="analytics-drawer-inner">
        {#if bentoLoaded}

          {#if isEagleEye && businessData}
            <section class="bento-section" in:fly={{ y: 14, duration: 280, delay: 60 }}>
              <div class="bento-header">
                <div class="bento-mode-pill eagle">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/></svg>
                  Eagle Eye
                </div>
                <h2 class="bento-title">Business Overview</h2>
                <div class="preset-strip">
                  {#each DATE_PRESETS as p}
                    <button
                      class="preset-btn"
                      data-requires-online
                      class:preset-active={$dashboardDatePreset === p.id}
                      on:click={() => selectPreset(p.id)}
                      disabled={bentoLoading}
                    >{p.label}</button>
                  {/each}
                </div>
                <div class="export-strip">
                  <button class="export-btn" data-requires-online on:click={() => downloadExport('business', 'csv')} disabled={exportingBusiness} title="Export CSV">
                    {#if exportingBusiness}<span class="nav-spinner" style="width:12px;height:12px;border-width:2px"></span>{:else}<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>{/if}
                    CSV
                  </button>
                  <button class="export-btn export-btn-pdf" data-requires-online on:click={() => downloadExport('business', 'pdf')} disabled={exportingBusiness} title="Export PDF">
                    {#if exportingBusiness}<span class="nav-spinner" style="width:12px;height:12px;border-width:2px"></span>{:else}<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>{/if}
                    PDF
                  </button>
                </div>
              </div>
              <div class="bento-grid-4">
                <div class="bento-card">
                  <span class="bento-val">{$moneyDisplay.format(businessData.summary.total_revenue)}</span>
                  <span class="bento-lbl">Revenue</span>
                </div>
                <div class="bento-card">
                  <span class="bento-val">{businessData.summary.total_orders.toLocaleString()}</span>
                  <span class="bento-lbl">Orders</span>
                </div>
                <div class="bento-card bento-card-warn">
                  <span class="bento-val warn">{businessData.summary.total_voids + businessData.summary.total_cancels}</span>
                  <span class="bento-lbl">Voids &amp; Cancels</span>
                </div>
                <div class="bento-card">
                  <span class="bento-val">{$moneyDisplay.format(businessData.summary.total_discounts)}</span>
                  <span class="bento-lbl">Discounts Given</span>
                </div>
              </div>
              <div class="bento-grid-2">
                <div class="bento-card bento-compare">
                  <div class="compare-row">
                    <div class="compare-col">
                      <span class="compare-label">Today</span>
                      <span class="compare-val">{$moneyDisplay.format(businessData.today.revenue)}</span>
                      <span class="compare-sub">{businessData.today.orders} orders</span>
                    </div>
                    <div class="compare-divider"></div>
                    <div class="compare-col">
                      <span class="compare-label">Yesterday</span>
                      <span class="compare-val muted">{$moneyDisplay.format(businessData.yesterday.revenue)}</span>
                      <span class="compare-sub">{businessData.yesterday.orders} orders</span>
                    </div>
                  </div>
                  {#if businessData.yesterday.revenue > 0}
                    {@const pct = ((businessData.today.revenue - businessData.yesterday.revenue) / businessData.yesterday.revenue) * 100}
                    <div class="compare-delta" class:delta-up={pct >= 0} class:delta-dn={pct < 0}>
                      {pct >= 0 ? '▲' : '▼'} {Math.abs(pct).toFixed(1)}% vs yesterday
                    </div>
                  {/if}
                </div>
                <div class="bento-card">
                  <span class="bento-lbl" style="margin-bottom:10px">Branches tracked</span>
                  <span class="bento-val">{businessData.branch_count}</span>
                </div>
              </div>
              {#if businessData.top_branches.length > 0}
                {@const maxRev = businessData.top_branches[0].revenue}
                <div class="bento-card bento-full">
                  <span class="bento-lbl" style="margin-bottom:12px">Top branches by revenue</span>
                  <div class="top-branches-chart-wrap">
                    <canvas class="top-branches-chart" bind:this={topBranchesCanvasEl}></canvas>
                  </div>
                  <div class="leaderboard">
                    {#each businessData.top_branches as br, idx}
                      <div class="lb-row">
                        <span class="lb-rank">#{idx + 1}</span>
                        <span class="lb-name">{br.name}</span>
                        <div class="lb-bar-wrap">
                          <div class="lb-bar" style="width:{maxRev > 0 ? (br.revenue / maxRev) * 100 : 0}%"></div>
                        </div>
                        <span class="lb-rev">{$moneyDisplay.format(br.revenue)}</span>
                        <span class="lb-orders">{br.orders} orders</span>
                      </div>
                    {/each}
                  </div>
                </div>
              {/if}
            </section>
          {/if}

          {#if branchOpsData}
            <section class="bento-section" in:fly={{ y: 14, duration: 280, delay: 80 }}>
              <div class="bento-header">
                <div class="bento-mode-pill ground">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
                  Ground View
                </div>
                <h2 class="bento-title">Branch Operations</h2>
                <div class="preset-strip">
                  {#each DATE_PRESETS as p}
                    <button
                      class="preset-btn"
                      data-requires-online
                      class:preset-active={$dashboardDatePreset === p.id}
                      on:click={() => selectPreset(p.id)}
                      disabled={bentoLoading}
                    >{p.label}</button>
                  {/each}
                </div>
                <div class="export-strip">
                  <button class="export-btn" data-requires-online on:click={() => downloadExport('branch-ops', 'csv')} disabled={exportingBranchOps} title="Export CSV">
                    {#if exportingBranchOps}<span class="nav-spinner" style="width:12px;height:12px;border-width:2px"></span>{:else}<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>{/if}
                    CSV
                  </button>
                  <button class="export-btn export-btn-pdf" data-requires-online on:click={() => downloadExport('branch-ops', 'pdf')} disabled={exportingBranchOps} title="Export PDF">
                    {#if exportingBranchOps}<span class="nav-spinner" style="width:12px;height:12px;border-width:2px"></span>{:else}<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>{/if}
                    PDF
                  </button>
                </div>
              </div>
              <div class="bento-grid-3">
                <div class="bento-card bento-occupancy">
                  <span class="bento-lbl">Table Occupancy</span>
                  <div class="occ-ring-wrap">
                    <svg width="72" height="72" viewBox="0 0 72 72">
                      <circle cx="36" cy="36" r="28" fill="none" stroke="var(--color-stroke-sand)" stroke-width="8"/>
                      <circle
                        cx="36" cy="36" r="28" fill="none"
                        stroke={branchOpsData.occupancy.rate >= 80 ? '#e34234' : branchOpsData.occupancy.rate >= 50 ? '#f59e0b' : '#10b981'}
                        stroke-width="8"
                        stroke-dasharray="{2 * Math.PI * 28}"
                        stroke-dashoffset="{2 * Math.PI * 28 * (1 - branchOpsData.occupancy.rate / 100)}"
                        stroke-linecap="round"
                        transform="rotate(-90 36 36)"
                      />
                    </svg>
                    <span class="occ-pct">{branchOpsData.occupancy.rate}%</span>
                  </div>
                  <span class="bento-sub">{branchOpsData.occupancy.active} / {branchOpsData.occupancy.total} tables</span>
                </div>
                <div class="bento-card" class:bento-card-warn={branchOpsData.stock_alerts.oos > 0}>
                  <span class="bento-lbl">Stock Alerts</span>
                  <div class="chart-card-body">
                    <div class="stock-chart-wrap">
                      <canvas class="stock-alerts-chart" bind:this={stockAlertsCanvasEl}></canvas>
                    </div>
                    <div class="alerts-row">
                      <div class="alert-pill oos">
                        <span class="alert-num">{branchOpsData.stock_alerts.oos}</span>
                        <span class="alert-tag">Out of Stock</span>
                      </div>
                      <div class="alert-pill low">
                        <span class="alert-num">{branchOpsData.stock_alerts.low_stock}</span>
                        <span class="alert-tag">Low Stock</span>
                      </div>
                    </div>
                  </div>
                  {#if branchOpsData.stock_alerts.total === 0}
                    <span class="bento-sub" style="color:var(--color-success-fg)">All items stocked</span>
                  {:else}
                    <button class="bento-link" data-requires-online on:click={() => nav('/inventory')}>View inventory →</button>
                  {/if}
                </div>
                <div class="bento-card">
                  <span class="bento-lbl">Avg Fulfillment</span>
                  {#if branchOpsData.avg_fulfillment_seconds !== null}
                    {@const mins = Math.floor(branchOpsData.avg_fulfillment_seconds / 60)}
                    {@const secs = branchOpsData.avg_fulfillment_seconds % 60}
                    <span class="bento-val">{mins}m {secs}s</span>
                    <span class="bento-sub">received → served</span>
                  {:else}
                    <span class="bento-val muted">—</span>
                    <span class="bento-sub">no data for range</span>
                  {/if}
                </div>
              </div>
              {#if branchOpsData.recent_voids.length > 0}
                <div class="bento-card bento-full">
                  <span class="bento-lbl" style="margin-bottom:10px">Recent voids &amp; cancels</span>
                  <div class="voids-analytics">
                    <div class="voids-chart-wrap">
                      <canvas class="voids-trend-chart" bind:this={voidsTrendCanvasEl}></canvas>
                    </div>
                    <div class="voids-list">
                      {#each branchOpsData.recent_voids.slice(0, 6) as v}
                        <div class="voids-list-row">
                          <span class="vt-num">#{v.order_number}</span>
                          <span class="vt-status" class:vt-void={v.status === 'voided'} class:vt-cancel={v.status === 'canceled'}>{v.status}</span>
                          <span class="vt-amt">{$moneyDisplay.format(v.total_amount)}</span>
                          <span class="vt-time">{new Date(v.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: true })}</span>
                        </div>
                      {/each}
                    </div>
                  </div>
                </div>
              {:else}
                <div class="bento-card bento-full bento-empty-voids">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--color-success-fg)" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                  <span>No voids or cancels in this period</span>
                </div>
              {/if}
              <div class="bento-full">
                <BranchViewCharts data={branchOpsData} formatMoney={$moneyDisplay.format} />
              </div>
            </section>
          {/if}

          {#if $activeBranch?.id && matrixData}
            <section class="bento-section" in:fly={{ y: 14, duration: 280, delay: 90 }}>
              <div class="bento-card bento-full top-items-card">
                <MenuEngineeringMatrix data={matrixData} branchId={$activeBranch?.id} formatMoney={$moneyDisplay.format} />
              </div>
            </section>
          {/if}

          {#if !businessData && !branchOpsData && !matrixData}
            <div class="bento-unavailable">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
              Analytics unavailable — check that the backend is running and routes are registered.
            </div>
          {/if}

        {:else}
          <div class="bento-loading">
            <span class="nav-spinner"></span>
            <span>Loading analytics…</span>
          </div>
        {/if}
      </div>
    </div>
  {/if}

  <!-- ── Page body ─────────────────────────────────────────────────────── -->
  <main class="body">
    <!-- Welcome greeting -->
    {#if canViewDashboardOverview}
      <div class="welcome" in:fly={{ y: 12, duration: 280 }}>
        <div class="welcome-left">
          <div class="welcome-kicker">
            {new Date().getHours() < 12 ? 'GOOD MORNING' : new Date().getHours() < 17 ? 'GOOD AFTERNOON' : 'GOOD EVENING'}
          </div>
          <h1 class="welcome-heading">
            {user?.name?.split(' ')[0] ?? 'there'}
            <span class="welcome-wave" aria-hidden="true">
              <AppStrokeIcon name="sparkles" size={22} strokeWidth={2} />
            </span>
          </h1>
          <p class="welcome-sub">
            {user?.tenant_name ?? 'Your Restaurant'} &nbsp;·&nbsp;
            <span class="role-chip role-{user?.role}">{roleLabel(user?.role)}</span>
          </p>
        </div>
      </div>
    {/if}

    {#if canSeeOnboarding && onboardingLoaded && !allDone && !onboardingDismissed}
      <section class="onboarding-widget" in:fly={{ y: 12, duration: 280, delay: 30 }}>
        <div class="onboarding-header">
          <div class="onboarding-copy">
            <p class="onboarding-kicker">Getting started</p>
            <div class="onboarding-title-row">
              <h2 class="onboarding-title">Getting Started</h2>
              <span class="onboarding-progress">{completedSteps}/{onboardingSteps.length} complete</span>
            </div>
            <p class="onboarding-subtitle">Finish these setup steps to activate your branch workflow.</p>
          </div>
          <button class="onboarding-dismiss" on:click={() => (onboardingDismissed = true)} title="Dismiss">
            <span aria-hidden="true">&times;</span>
            <span class="sr-only">Dismiss getting started</span>
          </button>
        </div>
        <div class="onboarding-bar">
          <div class="onboarding-bar-fill" style="width:{(completedSteps / onboardingSteps.length) * 100}%"></div>
        </div>
        <div class="onboarding-steps">
          {#each onboardingSteps as step}
            <button
              class="onboarding-step"
              class:done={step.done}
              data-requires-online={!step.done && linkRequiresOnline(step.link) ? true : undefined}
              on:click={() => {
                if (!step.done) {
                  if (step.id === 'tax') {
                    markTaxDone();
                    onboardingSteps = onboardingSteps.map(s => s.id === 'tax' ? { ...s, done: true } : s);
                  }
                  nav(step.link);
                }
              }}
              disabled={step.done}
            >
              <span class="onboarding-check">
                {#if step.done}
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                {:else}
                  <span class="onboarding-dot"></span>
                {/if}
              </span>
              <span class="onboarding-step-copy">
                <span class="onboarding-label">{step.label}</span>
                <span class="onboarding-desc">{step.description}</span>
              </span>
              <span class="onboarding-state">{step.done ? 'Completed' : 'Continue'}</span>
              <svg class="onboarding-arrow" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 18l6-6-6-6"/></svg>
            </button>
          {/each}
        </div>
      </section>
    {/if}

    <!-- Sections -->
    {#each navSections as section, si}
      <section class="section" in:fly={{ y: 16, duration: 280, delay: si * 50 }}>
        <div class="section-header">
          <h2 class="section-title" style="color:{section.accent}">{section.title}</h2>
          <span class="section-divider"></span>
        </div>

        <div class="card-grid">
          {#each section.items as item, i}
            <button
              class="nav-card"
              class:nav-card-loading={loadingLink === item.link}
              style="--c:{item.color}"
              data-requires-online={linkRequiresOnline(item.link) ? true : undefined}
              on:click={() => nav(item.link)}
              disabled={loadingLink === item.link}
              in:fly={{ y: 12, duration: 220, delay: si * 50 + i * 30 }}
            >
              <!-- Icon -->
              <div class="nav-icon">
                {#if loadingLink === item.link}
                  <span class="nav-spinner"></span>
                {:else}
                  <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor">
                    <path d="{item.icon}"/>
                  </svg>
                {/if}
              </div>

              <!-- Text -->
              <div class="nav-text">
                <span class="nav-label">{item.label}</span>
                <span class="nav-sub">{item.sub}</span>
              </div>

              {#if item.badge}
                <span class="nav-badge">{item.badge}</span>
              {/if}

              <!-- Arrow (shown on hover via CSS) -->
              <span class="nav-arrow" aria-hidden="true">→</span>
            </button>
          {/each}
        </div>
      </section>
    {/each}
  </main>

  <!-- ── Footer ─────────────────────────────────────────────────────────── -->
  <footer class="footer">
    <span class="footer-node">NODE: SGP-SERVER-01</span>
    <span class="footer-sep"></span>
    <span class="footer-ver">OS v2.1.0</span>
    <div class="footer-right">
      <span class="footer-clock">{currentTime}</span>
    </div>
  </footer>

</div>

<style>
  .shell {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    background: var(--color-canvas-bone);
    font-family: inherit;
  }

  .topbar {
    position: sticky; top: 0; z-index: 50;
    height: 58px;
    background: linear-gradient(180deg, #0f172a 0%, #111c31 100%);
    display: flex; align-items: center; justify-content: space-between;
    padding: 0 14px; gap: 10px;
    border-bottom: 1px solid rgba(255,255,255,0.09);
    box-shadow: 0 8px 18px rgba(2, 6, 23, 0.28);
  }
  /* ── Analytics pill in topbar ─────────────────────────────────────────── */
  .analytics-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: rgba(255,255,255,0.08);
    border: 1px solid rgba(255,255,255,0.14);
    border-radius: 9px;
    padding: 6px 12px;
    color: rgba(255,255,255,0.75);
    cursor: pointer;
    font-family: inherit;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.03em;
    min-height: 34px;
    transition: background 0.15s, border-color 0.15s, color 0.15s;
  }
  .analytics-pill:hover {
    background: rgba(255,255,255,0.13);
    border-color: rgba(255,255,255,0.22);
    color: rgba(255,255,255,0.92);
  }
  .analytics-pill--open {
    background: rgba(227,66,52,0.2);
    border-color: rgba(227,66,52,0.45);
    color: #f48a77;
  }
  .analytics-pill--open:hover {
    background: rgba(227,66,52,0.27);
    border-color: rgba(227,66,52,0.6);
  }
  .analytics-pill-label { line-height: 1; }
  .branch-btnswitch { min-height: 34px; }

  /* ── Analytics drawer (dark panel) ────────────────────────────────────── */
  .analytics-drawer {
    background: linear-gradient(160deg, #0F172A 0%, #1a2540 60%, #1E293B 100%);
    border-bottom: 2px solid rgba(227,66,52,0.22);
    overflow: hidden;
    /* Dark-theme CSS variable overrides that cascade to child components */
    --color-surface-pure: rgba(255,255,255,0.05);
    --color-field-mist: rgba(255,255,255,0.06);
    --color-stroke-sand: rgba(255,255,255,0.1);
    --color-text-ink: rgba(255,255,255,0.9);
    --color-text-pebble: rgba(255,255,255,0.45);
    --color-nav-slate-deep: #ffffff;
    --color-hover-lift: rgba(255,255,255,0.04);
    --color-success-fg: #6ee7b7;
    --color-success-bg: rgba(5,150,105,0.12);
    --color-warning-fg: #fdba74;
    --color-error-bg: rgba(227,66,52,0.15);
    --color-error-fg: #fca5a5;
  }
  .analytics-drawer-inner {
    max-width: 1280px;
    margin: 0 auto;
    padding: 24px clamp(10px, 2.4vw, 28px) 28px;
  }
  .analytics-drawer .bento-section { margin-bottom: 32px; }
  .analytics-drawer .bento-section:last-child { margin-bottom: 0; }
  .analytics-drawer .bento-title { color: rgba(255,255,255,0.88); }
  .analytics-drawer .bento-mode-pill.eagle {
    background: rgba(99,102,241,0.22);
    color: #a5b4fc;
  }
  .analytics-drawer .bento-mode-pill.ground {
    background: rgba(16,185,129,0.2);
    color: #6ee7b7;
  }
  .analytics-drawer .preset-btn {
    background: rgba(255,255,255,0.05);
    border-color: rgba(255,255,255,0.1);
    color: rgba(255,255,255,0.45);
  }
  .analytics-drawer .preset-btn:hover:not(:disabled) {
    background: rgba(255,255,255,0.1);
    color: rgba(255,255,255,0.85);
    border-color: rgba(255,255,255,0.18);
  }
  .analytics-drawer .preset-btn.preset-active {
    background: var(--color-brand-persimmon);
    color: white;
    border-color: var(--color-brand-persimmon);
  }
  .analytics-drawer .export-btn {
    background: rgba(255,255,255,0.05);
    border-color: rgba(255,255,255,0.1);
    color: rgba(255,255,255,0.45);
  }
  .analytics-drawer .export-btn:hover:not(:disabled) {
    background: rgba(255,255,255,0.1);
    color: rgba(255,255,255,0.8);
  }
  .analytics-drawer .export-btn-pdf {
    border-color: rgba(227,66,52,0.35);
    color: rgba(244,138,119,0.85);
  }
  .analytics-drawer .export-btn-pdf:hover:not(:disabled) {
    background: rgba(227,66,52,0.12);
    color: #f48a77;
  }
  .analytics-drawer .nav-spinner {
    border-color: rgba(255,255,255,0.15);
    border-top-color: rgba(255,255,255,0.6);
  }
  .analytics-drawer .voids-list { border-color: rgba(255,255,255,0.12); }
  .analytics-drawer .voids-list-row { border-color: rgba(255,255,255,0.08); }
  .analytics-drawer .vt-void { background: rgba(227,66,52,0.18); color: #fca5a5; }
  .analytics-drawer .vt-cancel { background: rgba(245,158,11,0.15); color: #fdba74; }
  .analytics-drawer .bento-empty-voids { color: #6ee7b7; }
  .analytics-drawer .bento-link { color: #f48a77; }
  .analytics-drawer .bento-loading { color: rgba(255,255,255,0.5); }
  .analytics-drawer .bento-unavailable {
    background: rgba(255,255,255,0.04);
    border-color: rgba(255,255,255,0.1);
    color: rgba(255,255,255,0.45);
  }
  .topbar-left, .topbar-right { display: flex; align-items: center; gap: 10px; }

  .brand {
    display: flex;
    align-items: center;
    text-decoration: none;
    flex-shrink: 0;
  }
  :global(.dashboard-brand-logo) {
    height: 24px;
    width: auto;
    max-width: min(176px, 40vw);
    display: block;
    object-fit: contain;
  }
  .t-divider  { width: 1px; height: 18px; background: rgba(255,255,255,0.12); flex-shrink: 0; }

  .branch-btn {
    display: flex; align-items: center; gap: var(--space-sm);
    background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.16);
    border-radius: 12px; padding: 6px 10px;
    color: var(--color-text-inverse); cursor: pointer; font-family: inherit;
    min-height: 36px;
    transition: background 0.15s, border-color 0.15s;
  }
  .branch-btn:hover { background: rgba(255,255,255,0.14); border-color: rgba(255,255,255,0.24); }
  .btn-labels    { display: flex; flex-direction: column; gap: 1px; }
  .btn-label-top { font-size: 8px; font-weight: 800; color: rgba(255,255,255,0.52); letter-spacing: 0.08em; }
  .btn-label-val { font-size: 12px; font-weight: 800; color: var(--color-text-inverse); max-width: 170px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

  .clock { font-size: 11px; font-weight: 800; color: rgba(255,255,255,0.62); font-variant-numeric: tabular-nums; }

  .notify-wrap {
    position: relative;
    display: flex;
    align-items: center;
  }
  .notify-btn {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    padding: 0;
    border-radius: 10px;
    border: 1px solid rgba(255,255,255,0.16);
    background: rgba(255,255,255,0.08);
    color: rgba(255,255,255,0.85);
    cursor: pointer;
    font-family: inherit;
    transition: background 0.15s, border-color 0.15s;
  }
  .notify-btn:hover {
    background: rgba(255,255,255,0.14);
    border-color: rgba(255,255,255,0.24);
  }
  .notify-icon {
    flex-shrink: 0;
  }
  .notify-badge {
    position: absolute;
    top: 4px;
    right: 4px;
    min-width: 16px;
    height: 16px;
    padding: 0 4px;
    border-radius: 99px;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-size: 9px;
    font-weight: 900;
    line-height: 16px;
    text-align: center;
    font-variant-numeric: tabular-nums;
    box-shadow: 0 0 0 2px var(--color-nav-slate-deep);
  }

  .profile-btn {
    display: flex; align-items: center; gap: 10px;
    background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.16);
    border-radius: 12px; padding: 6px 10px;
    color: var(--color-text-inverse); cursor: pointer; font-family: inherit;
    min-height: 36px;
    transition: background 0.15s, border-color 0.15s;
  }
  .profile-btn:hover { background: rgba(255,255,255,0.14); border-color: rgba(255,255,255,0.24); }
  .avatar-sm {
    width: 26px; height: 26px;
    background: linear-gradient(135deg, var(--color-brand-persimmon), var(--color-warning-fg));
    border-radius: 8px; font-size: 10px; font-weight: 900;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; color: var(--color-text-inverse);
  }
  .profile-name { display: block; font-size: 12px; font-weight: 800; color: var(--color-text-inverse); line-height: 1.1; }
  .profile-role { display: block; font-size: 8px; font-weight: 800; color: rgba(255,255,255,0.5); letter-spacing: 0.06em; text-transform: uppercase; }

  .chevron { color: rgba(255,255,255,0.4); transition: transform 0.2s; flex-shrink: 0; }
  .chevron.flip { transform: rotate(180deg); }

  .dropdown-wrap { position: relative; }
  .dropdown {
    position: absolute; top: calc(100% + 8px); right: 0;
    background: var(--color-surface-pure); border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-lg); box-shadow: var(--shadow-lifted);
    min-width: 200px; z-index: 100; overflow: hidden; padding: 6px;
  }
  .branch-dd  { right: auto; left: 0; min-width: 220px; }
  .profile-dd { min-width: 230px; }

  .dd-title { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--color-text-pebble); padding: 8px 10px 4px; }
  .dd-empty { font-size: var(--text-xs); color: var(--color-text-pebble); padding: 12px 10px; font-weight: 600; }
  .dd-link  { background: none; border: none; color: var(--color-brand-persimmon); font-weight: 800; cursor: pointer; font-family: inherit; font-size: var(--text-xs); }

  .dd-item {
    display: flex; align-items: center; gap: var(--space-sm);
    width: 100%; padding: 9px 10px;
    border: none; background: none;
    font-size: var(--text-sm); font-weight: 700;
    color: var(--color-text-ink); cursor: pointer;
    border-radius: 8px; font-family: inherit;
    transition: background 0.12s; text-align: left;
  }
  .dd-item:hover { background: var(--color-hover-lift); }
  .dd-item-active { background: var(--color-error-bg); color: var(--color-brand-persimmon); }
  .dd-dot { width: 6px; height: 6px; border-radius: 50%; background: var(--color-stroke-sand); flex-shrink: 0; }
  .dd-item-name { flex: 1; }
  .dd-logout { color: var(--color-error-fg); }
  .dd-logout:hover { background: var(--color-error-bg); }

  .dd-user { display: flex; align-items: center; gap: 10px; padding: 12px 10px 8px; }
  .dd-close {
    display: none;
    margin-left: auto;
    width: 30px;
    height: 30px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 8px;
    background: var(--color-surface-pure);
    color: var(--color-text-pebble);
    cursor: pointer;
    align-items: center;
    justify-content: center;
    font-family: inherit;
  }
  .dd-close:hover { background: var(--color-hover-lift); color: var(--color-text-ink); }
  .dd-avatar {
    width: 36px; height: 36px; border-radius: 10px;
    background: linear-gradient(135deg, var(--color-brand-persimmon), var(--color-warning-fg));
    color: var(--color-text-inverse); font-size: var(--text-sm); font-weight: 900;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
  }
  .dd-user-name  { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .dd-user-email { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 500; }
  .dd-sep { height: 1px; background: var(--color-stroke-sand); margin: 4px 0; }
  .mobile-menu-backdrop {
    display: none;
  }

  .body {
    flex: 1;
    padding: var(--space-xl) var(--space-xl) 80px;
    max-width: 1280px; width: 100%;
    margin: 0 auto; box-sizing: border-box;
  }

  .welcome { margin-bottom: var(--space-xl); }
  .welcome-kicker {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.20em;
    color: var(--color-brand-persimmon);
    margin-bottom: 6px;
    display: block;
  }
  .welcome-heading {
    font-size: var(--text-3xl); font-weight: 900;
    letter-spacing: -0.03em; color: var(--color-nav-slate-deep);
    margin: 0 0 6px;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
  }
  .welcome-wave {
    display: inline-flex;
    align-items: center;
    color: var(--color-brand-persimmon);
    vertical-align: middle;
  }
  .welcome-sub {
    font-size: var(--text-sm); color: var(--color-text-pebble);
    font-weight: 600; margin: 0;
    display: flex; align-items: center; gap: var(--space-sm);
  }
  .role-chip {
    display: inline-block; padding: 2px 10px; border-radius: 999px;
    font-size: var(--text-xs); font-weight: 800;
    text-transform: uppercase; letter-spacing: 0.04em;
  }
  .role-owner   { background: var(--color-error-bg);   color: var(--color-brand-persimmon); }
  .role-manager { background: var(--color-info-bg);    color: var(--color-info-fg); }
  .role-staff   { background: var(--color-success-bg); color: var(--color-success-fg); }

  .section { margin-bottom: var(--space-2xl); }
  .section-header { display: flex; align-items: center; gap: 12px; margin-bottom: 14px; }
  .section-title {
    font-size: 10px; font-weight: 900;
    text-transform: uppercase; letter-spacing: 0.14em;
    margin: 0; flex-shrink: 0;
  }
  .section-divider { flex: 1; height: 1px; background: var(--color-stroke-sand); }

  .card-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
    gap: 10px;
  }

  .nav-card {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
    padding: 16px;
    background: var(--color-surface-pure);
    border: 2px solid var(--color-stroke-sand);
    border-radius: 20px;
    cursor: pointer;
    font-family: inherit;
    text-align: left;
    transition: transform 0.18s, box-shadow 0.18s, border-color 0.18s;
    position: relative; overflow: hidden;
    box-shadow: 0 4px 12px rgba(26,26,26,0.04);
  }
  .nav-card:hover:not(:disabled) {
    transform: translateY(-3px);
    border-color: var(--c, var(--color-brand-persimmon));
    box-shadow: 0 12px 28px color-mix(in srgb, var(--c, #E34234) 16%, transparent);
  }
  .nav-card:active:not(:disabled) { transform: scale(0.98); }
  .nav-card:disabled  { cursor: not-allowed; }
  .nav-card-loading   { opacity: 0.65; }

  .nav-icon {
    width: 42px; height: 42px; border-radius: 13px;
    background: color-mix(in srgb, var(--c) 14%, white 68%);
    color: var(--c);
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; transition: background 0.18s;
  }
  .nav-card:hover .nav-icon {
    background: color-mix(in srgb, var(--c) 20%, white 58%);
  }

  .nav-text  { min-width: 0; width: 100%; flex: 1; }
  .nav-label {
    display: block;
    font-size: 13px;
    font-weight: 900;
    color: var(--color-nav-slate-deep);
    text-align: left;
    line-height: 1.3;
    margin-bottom: 3px;
  }
  .nav-sub {
    display: block;
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.4;
  }

  .nav-arrow {
    display: none;
    position: absolute;
    bottom: 14px;
    right: 14px;
    color: var(--c, var(--color-brand-persimmon));
    font-size: 16px;
    font-weight: 900;
    line-height: 1;
    transition: transform 0.15s;
  }
  .nav-card:hover .nav-arrow { display: block; }

  .nav-spinner {
    width: 20px; height: 20px;
    border: 2px solid var(--color-stroke-sand);
    border-top-color: currentColor; border-radius: 50%;
    animation: spin 0.7s linear infinite; display: inline-block;
  }
  @keyframes spin { to { transform: rotate(360deg); } }

  .footer {
    height: 44px; background: var(--color-nav-slate-deep);
    display: flex; align-items: center; padding: 0 var(--space-lg); gap: 12px;
    font-size: 10px; font-weight: 700; color: rgba(255,255,255,0.25);
    letter-spacing: 0.06em; margin-top: auto;
  }
  .footer-sep   { width: 1px; height: 14px; background: rgba(255,255,255,0.08); }
  .footer-right { margin-left: auto; }
  .footer-clock { font-variant-numeric: tabular-nums; color: rgba(255,255,255,0.35); }

  /* Nav badge */
  .nav-badge {
    position: absolute; top: 8px; right: 8px;
    background: var(--color-brand-persimmon); color: var(--color-text-inverse);
    font-size: 10px; font-weight: 900;
    min-width: 18px; height: 18px;
    display: flex; align-items: center; justify-content: center;
    border-radius: 99px; padding: 0 5px;
    line-height: 1;
  }

  /* Onboarding */
  .onboarding-widget {
    background: linear-gradient(
      180deg,
      color-mix(in srgb, var(--color-brand-persimmon) 6%, var(--color-surface-pure)) 0%,
      var(--color-surface-pure) 68%
    );
    border: 1px solid color-mix(in srgb, var(--color-brand-persimmon) 22%, var(--color-stroke-sand));
    border-radius: var(--radius-lg);
    padding: var(--space-lg);
    margin-bottom: var(--space-xl);
    box-shadow: 0 10px 20px rgba(15, 23, 42, 0.06);
  }
  .onboarding-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; margin-bottom: 12px; }
  .onboarding-copy { min-width: 0; }
  .onboarding-kicker {
    margin: 0 0 6px;
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-brand-persimmon);
  }
  .onboarding-title-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
  .onboarding-title { font-size: var(--text-lg); font-weight: 900; margin: 0; color: var(--color-nav-slate-deep); }
  .onboarding-subtitle {
    margin: 6px 0 0;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .onboarding-progress { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); background: var(--color-field-mist); padding: 4px 10px; border-radius: 99px; }
  .onboarding-dismiss {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    width: 30px;
    height: 30px;
    border-radius: 8px;
    font-size: 18px;
    cursor: pointer;
    color: var(--color-text-pebble);
    padding: 0;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-family: inherit;
  }
  .onboarding-dismiss:hover { background: var(--color-hover-lift); color: var(--color-text-ink); }
  .onboarding-bar { height: 6px; background: var(--color-field-mist); border-radius: 99px; margin-bottom: 16px; overflow: hidden; }
  .onboarding-bar-fill { height: 100%; background: linear-gradient(90deg, var(--color-brand-persimmon), #f48a77); border-radius: 99px; transition: width 0.5s ease; }
  .onboarding-steps {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 12px;
  }
  .onboarding-step {
    display: grid;
    grid-template-columns: 22px minmax(0, 1fr) auto 14px;
    align-items: start;
    gap: 10px;
    min-height: 62px;
    width: 100%;
    padding: 11px 12px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    background: var(--color-surface-pure);
    cursor: pointer;
    font-family: inherit;
    text-align: left;
    transition: border-color 0.15s, background 0.15s, transform 0.15s, box-shadow 0.15s;
  }
  .onboarding-step:hover:not(:disabled) {
    background: color-mix(in srgb, var(--color-brand-persimmon) 3%, var(--color-surface-pure));
    border-color: color-mix(in srgb, var(--color-brand-persimmon) 30%, var(--color-stroke-sand) 70%);
    transform: translateY(-1px);
    box-shadow: 0 8px 16px rgba(15, 23, 42, 0.06);
  }
  .onboarding-step.done {
    cursor: default;
    background: var(--color-field-mist);
    border-color: color-mix(in srgb, var(--color-status-jade) 38%, var(--color-stroke-sand) 62%);
  }
  .onboarding-check { width: 22px; height: 22px; border-radius: 50%; border: 2px solid var(--color-stroke-sand); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
  .onboarding-step.done .onboarding-check { background: var(--color-status-jade); border-color: var(--color-status-jade); color: white; }
  .onboarding-dot { width: 8px; height: 8px; background: var(--color-stroke-sand); border-radius: 50%; }
  .onboarding-step-copy {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
  .onboarding-label { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .onboarding-desc {
    font-size: 10.5px;
    line-height: 1.35;
    color: var(--color-text-pebble);
    font-weight: 600;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }
  .onboarding-step.done .onboarding-label { color: var(--color-text-pebble); }
  .onboarding-step.done .onboarding-desc { opacity: 0.8; }
  .onboarding-state {
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--color-text-pebble);
    flex-shrink: 0;
  }
  .onboarding-step.done .onboarding-state { color: var(--color-status-jade); }
  .onboarding-arrow { color: var(--color-text-pebble); align-self: center; }

  @media (min-width: 1200px) {
    .onboarding-steps {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
  }
  .onboarding-step.done .onboarding-arrow { opacity: 0.45; }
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

  /* ── Bento analytics ─────────────────────────────────────────────────── */
  .bento-section {
    margin-bottom: var(--space-2xl);
    display: flex;
    flex-direction: column;
    gap: var(--space-sm);
  }

  .bento-header {
    display: flex; align-items: center; gap: 12px;
    margin-bottom: 14px; flex-wrap: wrap;
  }
  .bento-title {
    font-size: var(--text-sm); font-weight: 900;
    text-transform: uppercase; letter-spacing: 0.08em;
    color: var(--color-nav-slate-deep); margin: 0;
  }

  .bento-mode-pill {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 4px 10px; border-radius: 999px;
    font-size: 10px; font-weight: 800; letter-spacing: 0.06em;
    text-transform: uppercase;
  }
  .bento-mode-pill.eagle { background: rgba(99,102,241,0.12); color: #6366f1; }
  .bento-mode-pill.ground { background: rgba(16,185,129,0.12); color: #10b981; }

  .preset-strip {
    display: flex; gap: 6px; margin-left: auto; flex-wrap: wrap;
  }
  .preset-btn {
    padding: 6px 13px; border-radius: var(--radius-xs);
    border: 1.5px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-size: var(--text-xs); font-weight: 700;
    color: var(--color-text-pebble); cursor: pointer;
    font-family: inherit; transition: background 0.14s, border-color 0.14s, color 0.14s, box-shadow 0.14s;
  }
  .preset-btn:hover:not(:disabled) { background: var(--color-field-mist); color: var(--color-text-ink); border-color: var(--color-stroke-medium); }
  .preset-btn.preset-active {
    background: var(--color-nav-slate-deep); color: var(--color-text-inverse);
    border-color: var(--color-nav-slate-deep); box-shadow: 0 3px 10px rgba(15,23,42,0.18);
  }
  .preset-btn:disabled { opacity: 0.5; cursor: not-allowed; }

  .bento-grid-4 {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: var(--space-sm); margin-bottom: var(--space-sm);
    align-items: stretch;
  }
  .bento-grid-2 {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: var(--space-sm); margin-bottom: var(--space-sm);
    align-items: stretch;
  }
  .bento-grid-3 {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: var(--space-sm); margin-bottom: var(--space-sm);
    align-items: stretch;
  }

  .bento-card {
    background: var(--color-surface-pure);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-lg);
    padding: var(--space-md);
    display: flex; flex-direction: column; gap: 4px;
    height: 100%;
    justify-content: flex-start;
    box-shadow: var(--shadow-xs);
    transition: box-shadow 0.2s, border-color 0.2s;
  }
  .bento-card:hover { box-shadow: var(--shadow-sm); }
  .bento-card-warn {
    border-color: rgba(227,66,52,0.28);
    background: rgba(227,66,52,0.03);
  }
  .bento-full { grid-column: 1 / -1; }

  .bento-val {
    font-size: var(--text-2xl); font-weight: 900;
    color: var(--color-nav-slate-deep); letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
  }
  .bento-val.warn { color: var(--color-brand-persimmon); }
  .bento-val.muted { color: var(--color-text-pebble); }
  .bento-lbl {
    font-size: var(--text-xs); font-weight: 700;
    color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.06em;
  }
  .bento-sub {
    font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble);
  }
  .bento-link {
    display: inline-block; margin-top: 4px;
    font-size: var(--text-xs); font-weight: 700;
    color: var(--color-brand-persimmon); background: none; border: none;
    cursor: pointer; font-family: inherit; padding: 0;
    text-decoration: underline;
  }

  /* Today vs Yesterday */
  .bento-compare { gap: 10px; justify-content: space-between; }
  .compare-row { display: flex; align-items: stretch; gap: 0; }
  .compare-col { flex: 1; display: flex; flex-direction: column; gap: 2px; padding: 4px 0; }
  .compare-col:last-child { padding-left: 16px; }
  .compare-divider { width: 1px; background: var(--color-stroke-sand); flex-shrink: 0; align-self: stretch; }
  .compare-label { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); }
  .compare-val { font-size: var(--text-xl); font-weight: 900; color: var(--color-nav-slate-deep); font-variant-numeric: tabular-nums; }
  .compare-val.muted { color: var(--color-text-pebble); }
  .compare-sub { font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); }
  .compare-delta { font-size: var(--text-xs); font-weight: 800; margin-top: 4px; }
  .delta-up { color: var(--color-success-fg); }
  .delta-dn { color: var(--color-brand-persimmon); }

  /* Leaderboard */
  .leaderboard { display: flex; flex-direction: column; gap: 10px; }
  .top-branches-chart-wrap {
    width: 100%;
    height: 260px;
    min-height: 260px;
    position: relative;
    margin-bottom: 12px;
  }
  .top-branches-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .lb-row {
    display: grid;
    grid-template-columns: 24px minmax(92px, 1fr) minmax(120px, 2fr) auto auto;
    align-items: center;
    gap: 10px;
  }
  .lb-rank { font-size: 11px; font-weight: 900; color: var(--color-text-pebble); width: 20px; flex-shrink: 0; }
  .lb-name { font-size: var(--text-sm); font-weight: 700; color: var(--color-nav-slate-deep); min-width: 100px; flex-shrink: 0; }
  .lb-bar-wrap { flex: 1; height: 8px; background: var(--color-field-mist); border-radius: 99px; overflow: hidden; }
  .lb-bar { height: 100%; background: var(--color-brand-persimmon); border-radius: 99px; transition: width 0.5s ease; }
  .lb-rev { font-size: var(--text-xs); font-weight: 800; color: var(--color-nav-slate-deep); min-width: 80px; text-align: right; font-variant-numeric: tabular-nums; }
  .lb-orders { font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); min-width: 60px; text-align: right; }

  /* Top items — horizontal dual bars */
  .top-items-card { gap: 12px; }

  /* Occupancy ring */
  .bento-occupancy {
    align-items: center;
    justify-content: center;
    gap: 8px;
  }
  .occ-ring-wrap { position: relative; width: 72px; height: 72px; display: flex; align-items: center; justify-content: center; }
  .occ-pct { position: absolute; font-size: var(--text-sm); font-weight: 900; color: var(--color-nav-slate-deep); }

  /* Stock alerts */
  .alerts-row {
    display: grid;
    grid-template-columns: repeat(2, minmax(110px, 1fr));
    gap: 8px;
    margin: 8px 0;
    width: 100%;
  }
  .chart-card-body {
    display: grid;
    grid-template-columns: minmax(140px, 180px) 1fr;
    gap: 10px;
    align-items: center;
  }
  .stock-chart-wrap {
    height: 140px;
    min-height: 140px;
    position: relative;
  }
  .stock-alerts-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .alert-pill {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 10px 12px;
    border-radius: 10px;
    gap: 2px;
    min-height: 76px;
  }
  .alert-pill.oos { background: rgba(227,66,52,0.08); color: var(--color-brand-persimmon); }
  .alert-pill.low { background: rgba(245,158,11,0.1); color: #d97706; }
  .alert-num { font-size: var(--text-xl); font-weight: 900; font-variant-numeric: tabular-nums; }
  .alert-tag { font-size: 9px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; }

  .voids-analytics {
    display: grid;
    grid-template-columns: minmax(240px, 1.2fr) minmax(0, 1fr);
    gap: 14px;
    align-items: stretch;
  }
  .voids-chart-wrap {
    height: 240px;
    min-height: 240px;
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-md);
    background: var(--color-field-mist);
    padding: 8px;
  }
  .voids-trend-chart {
    width: 100%;
    height: 100%;
    display: block;
  }
  .voids-list {
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-md);
    background: var(--color-surface-pure);
    overflow: hidden;
  }
  .voids-list-row {
    display: grid;
    grid-template-columns: 1fr auto auto auto;
    gap: 8px;
    padding: 10px 14px;
    border-bottom: 1px solid var(--color-stroke-sand);
    font-size: var(--text-xs);
    align-items: center;
  }
  .voids-list-row:last-child { border-bottom: none; }
  .vt-num { font-weight: 700; color: var(--color-text-ink); }
  .vt-status {
    display: inline-flex; align-items: center; justify-content: center;
    padding: 2px 8px; border-radius: 99px; font-size: 10px; font-weight: 800;
    text-transform: uppercase; letter-spacing: 0.04em; width: fit-content;
  }
  .vt-void   { background: rgba(227,66,52,0.1);  color: var(--color-brand-persimmon); }
  .vt-cancel { background: rgba(245,158,11,0.12); color: #d97706; }
  .vt-amt  { font-weight: 700; color: var(--color-nav-slate-deep); font-variant-numeric: tabular-nums; }
  .vt-time { font-weight: 600; color: var(--color-text-pebble); font-variant-numeric: tabular-nums; }

  .bento-empty-voids {
    flex-direction: row; align-items: center; gap: 10px;
    font-size: var(--text-sm); font-weight: 700; color: var(--color-success-fg);
    padding: var(--space-md) var(--space-md);
  }

  .bento-loading {
    display: flex; align-items: center; gap: 10px;
    padding: var(--space-lg);
    font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble);
    margin-bottom: var(--space-xl);
  }
  .export-strip {
    display: flex; gap: 5px; margin-left: 0; flex-shrink: 0;
  }
  .export-btn {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 6px 12px; border-radius: var(--radius-xs);
    border: 1.5px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-size: var(--text-xs); font-weight: 700;
    color: var(--color-text-pebble); cursor: pointer;
    font-family: inherit; transition: background 0.14s, color 0.14s, border-color 0.14s;
  }
  .export-btn:hover:not(:disabled) { background: var(--color-field-mist); color: var(--color-text-ink); border-color: var(--color-stroke-medium); }
  .export-btn:disabled { opacity: 0.5; cursor: not-allowed; }
  .export-btn-pdf {
    border-color: rgba(227,66,52,0.32);
    color: var(--color-brand-persimmon);
  }
  .export-btn-pdf:hover:not(:disabled) { background: var(--color-error-bg); border-color: rgba(227,66,52,0.48); }

  .bento-unavailable {
    display: flex; align-items: center; gap: 8px;
    padding: 14px var(--space-md);
    background: var(--color-field-mist);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-lg);
    font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble);
    margin-bottom: var(--space-xl);
  }

  @media (max-width: 900px) {
    .topbar {
      padding: 0 10px;
      gap: 8px;
    }
    .topbar-left,
    .topbar-right {
      gap: 10px;
    }
    :global(.dash-sync-pill),
    .clock {
      display: none;
    }
    .topbar-right .t-divider {
      display: none;
    }
    .branch-btn,
    .profile-btn {
      padding: 5px 8px;
      min-height: 34px;
    }
    .btn-label-val {
      max-width: min(34vw, 180px);
    }
    .analytics-pill {
      display: inline-flex;
      min-height: 34px;
      padding: 6px 10px;
    }
    .analytics-drawer-inner { padding: 16px var(--space-md) 20px; }
    .body { padding: var(--space-lg) var(--space-md) 60px; }
    .welcome { margin: 0; }
    .welcome-heading { font-size: var(--text-2xl); line-height: 1.2; }
    .welcome-sub { flex-wrap: wrap; gap: 6px; }
    .card-grid { grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); }
    .bento-grid-4 { grid-template-columns: repeat(2, 1fr); }
    .bento-grid-3 { grid-template-columns: repeat(2, 1fr); }
    .bento-grid-2 { grid-template-columns: 1fr; }
    .preset-strip { margin-left: 0; }
    .preset-btn {
      min-height: 34px;
      white-space: nowrap;
    }
    .export-strip {
      flex-wrap: wrap;
    }
    .bento-header {
      gap: 8px;
      margin-bottom: 10px;
    }
    .bento-title {
      width: 100%;
      font-size: 12px;
      letter-spacing: 0.06em;
    }
    .bento-card {
      padding: var(--space-md) var(--space-sm);
    }
    .bento-val {
      font-size: var(--text-xl);
    }
    .chart-card-body {
      grid-template-columns: 1fr;
    }
    .stock-chart-wrap {
      height: 170px;
      min-height: 170px;
    }
    .voids-analytics {
      grid-template-columns: 1fr;
    }
    .lb-row {
      grid-template-columns: 24px minmax(0, 1fr) minmax(90px, 1fr) auto;
      grid-template-areas:
        "rank name rev orders"
        "bar bar bar bar";
      row-gap: 6px;
    }
    .lb-rank { grid-area: rank; }
    .lb-name { grid-area: name; }
    .lb-bar-wrap { grid-area: bar; }
    .lb-rev { grid-area: rev; }
    .lb-orders { grid-area: orders; }
  }
  @media (max-width: 640px) {
    .topbar {
      position: relative;
      top: auto;
      height: 56px;
      min-height: 56px;
      padding: 0 6px;
      flex-direction: row;
      align-items: center;
      justify-content: space-between;
      gap: 6px;
      overflow: hidden;
      flex-wrap: nowrap;
      z-index: 220;
    }
    .topbar-left,
    .topbar-right {
      width: auto;
      min-width: 0;
      flex-wrap: nowrap;
      gap: 6px;
      box-sizing: border-box;
      align-items: center;
    }
    .topbar-left .t-divider {
      display: none;
    }
    .topbar-right {
      margin-left: 0;
      justify-content: flex-end;
      flex: 0 0 auto;
    }
    .brand {
      flex: 0 0 auto;
      min-width: 0;
      max-width: 118px;
    }
    :global(.dashboard-brand-logo) { height: 20px; max-width: 110px; }
    .profile-text { display: none; }
    .body { padding: var(--space-md) var(--space-md) 60px; }
    .welcome-heading { font-size: var(--text-2xl); }
    .card-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
    .nav-card  { padding: 14px; border-radius: 18px; }
    .nav-icon { width: 38px; height: 38px; border-radius: 11px; }
    .nav-label { font-size: 12px; line-height: 1.3; }
    .nav-sub { font-size: 10px; }
    .btn-label-val {
      max-width: min(52vw, 210px);
    }
    .branch-btn,
    .profile-btn {
      min-height: 36px;
      padding: 4px 8px;
      max-width: 100%;
    }
    .branch-btn {
      flex: 1;
      min-width: 0;
      justify-content: flex-start;
      overflow: hidden;
    }
    .btn-label-top {
      display: none;
    }
    .btn-labels {
      gap: 0;
    }
    .btn-label-val {
      font-size: 11px;
      line-height: 1.2;
    }
    .dropdown-wrap {
      min-width: 0;
    }
    .topbar-left > .dropdown-wrap {
      flex: 1;
      min-width: 0;
    }
    .topbar-right > .dropdown-wrap {
      flex: 0 0 auto;
    }
    .btn-labels {
      min-width: 0;
      flex: 1;
    }
    .btn-label-top {
      white-space: nowrap;
    }
    .btn-label-val {
      max-width: none;
      width: 100%;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .profile-btn {
      width: 36px;
      min-width: 36px;
      height: 36px;
      justify-content: center;
      padding: 0;
    }
    .avatar-sm {
      width: 22px;
      height: 22px;
      border-radius: 7px;
      font-size: 10px;
    }
    .profile-btn .chevron {
      display: none;
    }
    .notify-btn {
      width: 36px;
      height: 36px;
      flex-shrink: 0;
    }
    .notify-wrap {
      display: none;
    }
    .dropdown {
      position: fixed;
      left: 10px;
      right: 10px;
      top: 64px;
      width: auto;
      max-width: none;
      z-index: 240;
    }
    .branch-dd,
    .profile-dd {
      left: 10px;
      right: 10px;
      min-width: 0;
    }
    .dd-close {
      display: inline-flex;
    }
    .mobile-menu-backdrop {
      display: block;
      position: fixed;
      inset: 0;
      border: none;
      background: rgba(15, 23, 42, 0.32);
      z-index: 210;
      padding: 0;
    }
    .analytics-pill {
      display: inline-flex;
      width: 36px;
      min-width: 36px;
      height: 36px;
      min-height: 36px;
      padding: 0;
      justify-content: center;
      gap: 0;
      border-radius: 10px;
    }
    .analytics-pill-label,
    .analytics-pill .chevron {
      display: none;
    }
    .analytics-drawer-inner { padding: 12px var(--space-sm) 16px; }
    .preset-strip {
      width: 100%;
      overflow-x: auto;
      -webkit-overflow-scrolling: touch;
      scrollbar-width: none;
      flex-wrap: nowrap;
      padding-bottom: 4px;
    }
    .preset-strip::-webkit-scrollbar { display: none; }
    .preset-btn {
      flex: 0 0 auto;
      white-space: nowrap;
    }
    .export-strip {
      width: 100%;
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 6px;
    }
    .export-btn {
      width: 100%;
      justify-content: center;
      min-height: 36px;
      white-space: nowrap;
    }
    .bento-grid-4 { grid-template-columns: repeat(2, 1fr); }
    .bento-grid-3 { grid-template-columns: 1fr; }
    .top-branches-chart-wrap {
      height: 220px;
      min-height: 220px;
    }
    .voids-list-row {
      grid-template-columns: 1fr auto auto;
    }
    .vt-time { display: none; }
    .alerts-row {
      grid-template-columns: 1fr 1fr;
    }
    .bento-card {
      gap: 6px;
    }
    .onboarding-widget {
      padding: var(--space-md);
      margin-bottom: var(--space-lg);
    }
    .onboarding-header {
      align-items: center;
    }
    .onboarding-subtitle {
      font-size: 11px;
      line-height: 1.45;
    }
    .onboarding-steps {
      grid-template-columns: 1fr;
      gap: 8px;
    }
    .onboarding-step {
      min-height: 50px;
      padding: 9px 10px;
    }
    .onboarding-title {
      font-size: var(--text-base);
    }
    .onboarding-progress {
      font-size: 10px;
      padding: 3px 8px;
    }
  }
</style>
