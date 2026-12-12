<script lang="ts">
  import { onMount, tick } from 'svelte';
  import { fade, fly, scale } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { activeBranch, getStoredActiveBranchId } from '$lib/stores/branch.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
  import { moneyDisplay } from '$lib/stores/money-display.store';
  import { orderService } from '$lib/services/order.service';
  import { branchService } from '$lib/services/branch.service';
  import { currentUser, userCan } from '$lib/stores/auth.store';
  import { paymentService } from '$lib/services/payment.service';
  import { refundPaymentOffline } from '$lib/offline/repositories/payments.repo';
  import { OfflinePinError } from '$lib/offline/pin/verify';
  import { get } from 'svelte/store';
  import {
    cancelOrderOffline,
    voidOrderOffline,
    ensureOrderPayloadDisplayItems,
  } from '$lib/offline/repositories/orders.repo';
  import {
    isOrderFinanciallyLocked,
    orderCancelVoidLockHint,
  } from '$lib/offline/repositories/guards';
  import { isEffectiveOffline } from '$lib/offline/sync-health';
  import { offlineMutationBus } from '$lib/offline/mutation-bus';
  import { getOutboxDraining } from '$lib/offline/sync/drain-ui';
  import { db } from '$lib/offline/db';
  import type { ApiOrder, ApiOrderStatus, ApiOrderTender } from '$lib/types/order.types';
  import { isPaymentSettled } from '$lib/utils/payment-status';
  import { ROUTES } from '$lib/utils/constants';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import OrderReceipt from '$lib/components/print/OrderReceipt.svelte';
  import PinConfirmModal from '$lib/components/shared/PinConfirmModal.svelte';
  import MarkAsWastedModal from '$lib/components/shared/MarkAsWastedModal.svelte';
  import OrderPaymentsRefunds from '$lib/components/orders/OrderPaymentsRefunds.svelte';
  import { parsedRefundAmountForTender, tenderRefundableForUi } from '$lib/utils/order-refund-display';
  import { runPrintLifecycle } from '$lib/print/printLifecycle';
  import SyncActivityPill from '$lib/components/shared/SyncActivityPill.svelte';

  let searchQuery = '';
  let filterStatus: 'all' | ApiOrderStatus = 'all';
  let currentPage = 1;
  const itemsPerPage = 10;
  let liveClock = '';
  let clockIv: ReturnType<typeof setInterval> | null = null;

  let orders: ApiOrder[] = [];
  let ordersLoading = true;
  let loadError = '';
  let showOrderModal = false;
  let selectedOrder: ApiOrder | null = null;
  let cancelReason = '';
  let cancelBusy = false;
  let voidReason = '';
  let voidBusy = false;
  let showPinModal = false;
  let pinModalAction: 'cancel' | 'void' | 'refund' | null = null;
  let pinPendingTender: ApiOrderTender | null = null;
  let pinError = '';
  let pinBusy = false;
  let pinShowSuccess = false;
  let showMarkWastedModal = false;
  let wasteDispositionAction: 'cancel' | 'void' | null = null;
  let pendingMarkAsWasted = false;
  let refundReasons: Record<string, string> = {};
  let refundAmounts: Record<string, string> = {};
  let refundBusy = false;

  let showReceipt = false;
  let receiptOrder: ApiOrder | null = null;
  let receiptHeader = '';
  let receiptFooter = '';
  let receiptPaperSize: '58mm' | '80mm' | '88mm' = '80mm';
  let receiptSettingsBranchId = '';

  $: branch = $activeBranch;
  $: branchCurrency = resolveBranchCurrency(branch);

  /** Paid / partial-pay orders cannot cancel until funds are fully refunded — mirrors PaidOrderGuard. */
  function orderIsLocked(o: ApiOrder): boolean {
    return isOrderFinanciallyLocked({
      uuid: o.id,
      branch_id: o.branch_id,
      payload: o as unknown as Record<string, unknown>,
      version: 0,
      updated_at: 0,
    });
  }

  function cancelVoidLockTitle(o: ApiOrder): string {
    return (
      orderCancelVoidLockHint({
        uuid: o.id,
        branch_id: o.branch_id,
        payload: o as unknown as Record<string, unknown>,
        version: 0,
        updated_at: 0,
      }) ?? ''
    );
  }

  async function printReceipt() {
    const b = $activeBranch;
    if (!selectedOrder || !b?.id) return;
    let orderToPrint: ApiOrder = selectedOrder;
    try {
      const refreshed = await orderService.get(selectedOrder.id, b.id);
      orderToPrint = refreshed.data;
    } catch {
      /* list payload may omit payments — still print thermal layout from cached row */
    }
    receiptOrder = orderToPrint;
    const printWidth =
      receiptPaperSize === '58mm' ? '50mm' : receiptPaperSize === '88mm' ? '80mm' : '72mm';
    document.documentElement.style.setProperty('--dd-print-width', printWidth);
    showReceipt = true;
    await tick();
    await runPrintLifecycle();
    showReceipt = false;
    receiptOrder = null;
    document.documentElement.style.removeProperty('--dd-print-width');
  }

  /**
   * Read the branch list from Dexie for the given branch. Used as a fallback
   * when the network request fails and when `activeBranch` is still hydrating
   * on a hard refresh while offline. Mirrors the hydration that the api
   * interceptor would do.
   */
  async function loadOrdersFromCache(branchId: string): Promise<ApiOrder[]> {
    const rows = await db.orders
      .where('branch_id').equals(branchId)
      .reverse()
      .sortBy('updated_at');
    const hydrated = await Promise.all(
      rows.map((r) =>
        ensureOrderPayloadDisplayItems(branchId, r.payload as Record<string, unknown>),
      ),
    );
    return hydrated as unknown as ApiOrder[];
  }

  async function load() {
    const silent = getOutboxDraining() && orders.length > 0;
    if (!silent) {
      ordersLoading = true;
    }
    try {
      // Resolve a usable branch id even before `activeBranch` has hydrated
      // (e.g. hard refresh while offline): fall back to the last-stored id.
      const b = $activeBranch;
      const branchId = b?.id ?? getStoredActiveBranchId() ?? null;
      if (!branchId) {
        loadError = 'Select a branch first.';
        orders = [];
        return;
      }

      try {
        const res = await orderService.list({ branch_id: branchId });
        orders = res.data ?? [];
        loadError = '';
      } catch (e: unknown) {
        // Network/server failure — show cached rows instead of an error screen
        // so the cashier can still reprint / inspect prior orders offline.
        const cached = await loadOrdersFromCache(branchId).catch(() => [] as ApiOrder[]);
        if (cached.length) {
          orders = cached;
          loadError = '';
        } else {
          orders = [];
          loadError = e instanceof Error ? e.message : 'Failed to load orders';
        }
      }
    } finally {
      ordersLoading = false;
    }
  }

  async function loadReceiptSettings(branchId: string) {
    if (!branchId || receiptSettingsBranchId === branchId) return;
    try {
      const res = await branchService.getSettings(branchId);
      const settings = res.data ?? {};
      receiptHeader = settings['receipt_header'] ?? '';
      receiptFooter = settings['receipt_footer'] ?? '';
      receiptPaperSize =
        settings['receipt_paper_size'] === '58mm' || settings['receipt_paper_size'] === '88mm'
          ? settings['receipt_paper_size']
          : '80mm';
      receiptSettingsBranchId = branchId;
    } catch {
      receiptHeader = '';
      receiptFooter = '';
      receiptPaperSize = '80mm';
      receiptSettingsBranchId = branchId;
    }
  }

  $: filteredOrders = orders.filter((o) => {
    const q = searchQuery.trim().toLowerCase();
    const matchesSearch =
      !q ||
      o.order_number.toLowerCase().includes(q) ||
      o.id.toLowerCase().includes(q);
    const matchesStatus = filterStatus === 'all' || o.status === filterStatus;
    return matchesSearch && matchesStatus;
  });

  $: totalPages = Math.max(1, Math.ceil(filteredOrders.length / itemsPerPage));
  $: paginatedOrders = filteredOrders.slice(
    (currentPage - 1) * itemsPerPage,
    currentPage * itemsPerPage,
  );

  $: if (searchQuery || filterStatus) currentPage = 1;

  function parseAmount(v: unknown): number {
    const n = parseFloat(String(v ?? '0'));
    return Number.isFinite(n) ? n : 0;
  }

  $: statRevenue = filteredOrders.reduce((a, o) => a + parseAmount(o.total_amount), 0);
  $: statActive = filteredOrders.filter((o) =>
    ['received', 'preparing', 'ready'].includes(o.status),
  ).length;
  $: statServed = filteredOrders.filter((o) => o.status === 'served').length;
  $: revenueFormatted = $moneyDisplay.format(statRevenue);
  $: poshDesktopStats = [
    {
      label: 'MATCHING',
      val: String(filteredOrders.length),
      color: '#6366F1',
      name: 'clipboard-list' as const,
    },
    {
      label: 'IN KITCHEN',
      val: String(statActive),
      color: '#E34234',
      name: 'clock' as const,
    },
    {
      label: 'SERVED',
      val: String(statServed),
      color: '#16A34A',
      name: 'check' as const,
    },
    {
      label: 'FILTER TOTAL',
      val: revenueFormatted,
      color: '#E34234',
      name: 'currency' as const,
    },
  ];
  $: poshMobileStats = [
    { label: 'Matching', val: String(filteredOrders.length), color: '#6366F1' },
    { label: 'Kitchen', val: String(statActive), color: '#E34234' },
    { label: 'Total', val: revenueFormatted, color: '#16A34A' },
  ];

  function statusPillTheme(status: string): { bg: string; fg: string; dot: string } {
    if (status === 'received') return { bg: '#EFF6FF', fg: '#2563EB', dot: '#3B82F6' };
    if (status === 'preparing') return { bg: '#FFFBEB', fg: '#CA8A04', dot: '#F59E0B' };
    if (status === 'ready') return { bg: '#DCFCE7', fg: '#16A34A', dot: '#22C55E' };
    if (status === 'served') return { bg: '#F0EEE9', fg: '#858481', dot: '#DEDBD3' };
    if (status === 'canceled' || status === 'voided')
      return { bg: '#F1F5F9', fg: '#64748B', dot: '#94A3B8' };
    return { bg: '#FEF2F2', fg: '#DC2626', dot: '#F87171' };
  }

  function statusDisplayLabel(status: string): string {
    const m: Record<string, string> = {
      received: 'NEW',
      preparing: 'COOKING',
      ready: 'READY',
      served: 'SERVED',
      canceled: 'CANCELLED',
      voided: 'VOIDED',
    };
    return m[status] ?? status.toUpperCase();
  }

  function pageButtonRange(page: number, tp: number): number[] {
    const max = 7;
    if (tp <= max) return Array.from({ length: tp }, (_, i) => i + 1);
    if (page <= 4) return Array.from({ length: max }, (_, i) => i + 1);
    if (page >= tp - 3) return Array.from({ length: max }, (_, i) => tp - 6 + i);
    return Array.from({ length: max }, (_, i) => page - 3 + i);
  }

  $: paginationButtons = pageButtonRange(currentPage, totalPages);

  $: pinModalTitle =
    pinModalAction === 'cancel'
      ? 'Cancel Order'
      : pinModalAction === 'void'
        ? 'Void Order'
        : pinModalAction === 'refund'
          ? 'Refund Payment'
          : '';

  $: pinSuccessMessage =
    pinModalAction === 'cancel'
      ? 'Order canceled'
      : pinModalAction === 'void'
        ? 'Order voided'
        : pinModalAction === 'refund'
          ? 'Refund recorded'
          : '';

  const VOIDABLE_STATUSES: ApiOrder['status'][] = ['preparing', 'ready', 'served', 'received'];

  function canVoid(order: ApiOrder): boolean {
    if (!userCan('orders.void')) return false;
    if (!VOIDABLE_STATUSES.includes(order.status)) return false;
    if (order.status === 'received' && !order.kitchen_accepted_at) return false;
    if (orderIsLocked(order)) return false;
    return true;
  }

  async function openOrderDetails(order: ApiOrder) {
    selectedOrder = order;
    cancelReason = '';
    voidReason = '';
    refundReasons = {};
    refundAmounts = {};
    closePinModal();
    closeMarkWastedModal();
    showOrderModal = true;
    const b = $activeBranch;
    if (b?.id) {
      try {
        const res = await orderService.get(order.id, b.id);
        selectedOrder = res.data;
      } catch {
        const cached = await db.orders.get(order.id);
        if (cached?.payload) {
          selectedOrder = (await ensureOrderPayloadDisplayItems(
            b.id,
            cached.payload as Record<string, unknown>,
          )) as unknown as ApiOrder;
        }
      }
    }
  }

  function openDispositionModal(action: 'cancel' | 'void') {
    if (action === 'cancel' && !cancelReason.trim()) return;
    if (action === 'void' && !voidReason.trim()) return;
    wasteDispositionAction = action;
    showMarkWastedModal = true;
  }

  function closeMarkWastedModal() {
    showMarkWastedModal = false;
    wasteDispositionAction = null;
  }

  function onMarkWastedContinue(e: CustomEvent<{ mark_as_wasted: boolean }>) {
    pendingMarkAsWasted = e.detail.mark_as_wasted;
    const a = wasteDispositionAction;
    closeMarkWastedModal();
    if (a === 'cancel' || a === 'void') openPinModal(a);
  }

  function openPinModal(action: 'cancel' | 'void' | 'refund', tender?: ApiOrderTender) {
    pinModalAction = action;
    pinPendingTender = tender ?? null;
    pinError = '';
    pinBusy = false;
    pinShowSuccess = false;
    showPinModal = true;
  }

  function closePinModal() {
    showPinModal = false;
    pinModalAction = null;
    pinPendingTender = null;
    pinError = '';
    pinBusy = false;
    pinShowSuccess = false;
    pendingMarkAsWasted = false;
  }

  function apiErrPin(e: unknown): string {
    if (e instanceof OfflinePinError) return e.message;
    const x = e as { body?: { errors?: Record<string, string[]> }; message?: string };
    if (pinModalAction === 'refund') {
      const errs = x.body?.errors?.refund;
      if (errs?.[0]) return errs[0];
    } else {
      const errs = x.body?.errors?.order;
      if (errs?.[0]) return errs[0];
    }
    if (e instanceof Error) return e.message;
    return 'Request failed';
  }

  async function submitRefund(tender: ApiOrderTender, pin: string) {
    const b = $activeBranch;
    if (!b?.id || !selectedOrder) return;
    const reason = (refundReasons[tender.id] ?? '').trim();
    if (!reason) throw new Error('Enter a refund reason.');
    const max = tenderRefundableForUi(tender);
    if (!(max > 0)) return;
    const parsed = parsedRefundAmountForTender(tender, refundAmounts[tender.id]);
    if (!parsed.ok) throw new Error(parsed.message);
    const amount = parsed.amount;

    refundBusy = true;
    try {
      if (isEffectiveOffline()) {
        const user = get(currentUser);
        await refundPaymentOffline({
          payment_id: tender.id,
          order_uuid: selectedOrder.id,
          reason,
          amount,
          branch_id: b.id,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
          pin,
          acting_user: user,
        });
        refundReasons[tender.id] = '';
        refundAmounts[tender.id] = '';
        const fresh = await db.orders.get(selectedOrder.id);
        if (fresh?.payload) {
          selectedOrder = (await ensureOrderPayloadDisplayItems(
            b.id,
            fresh.payload as Record<string, unknown>,
          )) as unknown as ApiOrder;
          orders = orders.map((o) =>
            o.id === selectedOrder!.id ? (selectedOrder as ApiOrder) : o,
          );
        }
      } else {
        await paymentService.refund(tender.id, { branch_id: b.id, reason, amount, pin });
        refundReasons[tender.id] = '';
        refundAmounts[tender.id] = '';
        const res = await orderService.get(selectedOrder.id, b.id);
        selectedOrder = res.data;
        await load();
      }
    } finally {
      refundBusy = false;
    }
  }

  async function submitWithPin(pin: string) {
    pinBusy = true;
    pinError = '';
    pinShowSuccess = false;
    try {
      if (pinModalAction === 'cancel') {
        await cancelSelected(pin);
      } else if (pinModalAction === 'void') {
        await voidSelected(pin);
      } else if (pinModalAction === 'refund' && pinPendingTender) {
        await submitRefund(pinPendingTender, pin);
      }
      pinBusy = false;
      pinShowSuccess = true;
    } catch (e: unknown) {
      pinError = apiErrPin(e);
      pinBusy = false;
    }
  }

  async function voidSelected(pin: string) {
    const b = $activeBranch;
    if (!selectedOrder || !b?.id || !voidReason.trim()) return;
    voidBusy = true;
    try {
      if (isEffectiveOffline()) {
        const user = get(currentUser);
        await voidOrderOffline({
          order_uuid: selectedOrder.id,
          reason: voidReason.trim(),
          branch_id: b.id,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
          pin,
          mark_as_wasted: pendingMarkAsWasted,
          acting_user: user,
        });
        selectedOrder = { ...selectedOrder, status: 'voided' as ApiOrderStatus };
        orders = orders.map((o) => (o.id === selectedOrder!.id ? { ...o, status: 'voided' as ApiOrderStatus } : o));
      } else {
        const res = await orderService.void(selectedOrder.id, {
          reason: voidReason.trim(),
          branch_id: b.id,
          pin,
          mark_as_wasted: pendingMarkAsWasted,
        });
        selectedOrder = res.data;
        await load();
      }
    } finally {
      voidBusy = false;
    }
  }

  function formatWhenShort(iso: string | null) {
    if (!iso) return '—';
    try {
      const d = new Date(iso);
      return d.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    } catch {
      return iso;
    }
  }

  async function cancelSelected(pin: string) {
    const b = $activeBranch;
    if (!selectedOrder || !b?.id || !cancelReason.trim()) return;
    cancelBusy = true;
    try {
      if (isEffectiveOffline()) {
        const user = get(currentUser);
        await cancelOrderOffline({
          order_uuid: selectedOrder.id,
          reason: cancelReason.trim(),
          branch_id: b.id,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
          pin,
          mark_as_wasted: pendingMarkAsWasted,
          acting_user: user,
        });
        selectedOrder = { ...selectedOrder, status: 'canceled' as ApiOrderStatus };
        orders = orders.map((o) =>
          o.id === selectedOrder!.id ? { ...o, status: 'canceled' as ApiOrderStatus } : o,
        );
      } else {
        const res = await orderService.cancel(selectedOrder.id, {
          reason: cancelReason.trim(),
          branch_id: b.id,
          pin,
          mark_as_wasted: pendingMarkAsWasted,
        });
        selectedOrder = res.data;
        await load();
      }
    } finally {
      cancelBusy = false;
    }
  }

  function openKdsWindow() {
    const b = $activeBranch;
    if (!b?.id) return;
    const url = `${window.location.origin}${ROUTES.KDS}?branch_id=${encodeURIComponent(b.id)}`;
    window.open(url, 'dd_kds_monitor', 'popup=yes,width=1400,height=900,noopener,noreferrer');
  }

  onMount(() => {
    const tickClock = () => {
      liveClock = new Date().toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
      });
    };
    tickClock();
    clockIv = setInterval(tickClock, 30_000);
    void load();
    const unsub = activeBranch.subscribe((b) => {
      void load();
      if (b?.id) void loadReceiptSettings(b.id);
    });

    // Offline cross-page refresh: a cash tender or cancel from POS /
    // /orders / /table-orders should be reflected in the history list
    // without requiring a manual reload.
    const mutationUnsub = offlineMutationBus.subscribe((evt) => {
      if (!evt) return;
      const b = $activeBranch;
      if (!b?.id || evt.branch_id !== b.id) return;
      if (getOutboxDraining() && evt.origin === 'broadcast') return;
      if (
        evt.kind === 'order.create' ||
        evt.kind === 'order.transition' ||
        evt.kind === 'order.cancel' ||
        evt.kind === 'order.void' ||
        evt.kind === 'payment.cash' ||
        evt.kind === 'payment.refund'
      ) {
        void load();
      }
    });

    return () => {
      unsub();
      mutationUnsub();
      if (clockIv) clearInterval(clockIv);
    };
  });
</script>

<svelte:head>
  <title>POS Order History | DigiDining</title>
</svelte:head>

<div class="posh-shell app-page-shell">
  <header class="posh-topbar">
    <button
      type="button"
      class="posh-topbar-back"
      aria-label="Back to point of sale"
      on:click={() => goto(ROUTES.POS)}
      in:fade
    >
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
        <path d="M19 12H5M12 19l-7-7 7-7" />
      </svg>
    </button>
    <div class="posh-topbar-sep posh-topbar-sep--hide-sm" aria-hidden="true"></div>
    <AppBrandLogo
      variant="horizontal"
      forceWhite
      class="kds-topbar-logo kds-topbar-logo--wide"
      alt="DigiDining"
    />
    <AppBrandLogo variant="mark" forceWhite class="kds-topbar-logo kds-topbar-logo--mark" alt="DigiDining" />
    <div class="posh-topbar-sep posh-topbar-sep--hide-sm" aria-hidden="true"></div>
    <div class="posh-topbar-title-cluster">
      <div class="posh-topbar-icon-wrap">
        <span class="posh-topbar-icon-inner">
          <AppStrokeIcon name="receipt" size={14} strokeWidth={2} />
        </span>
      </div>
      <div class="posh-topbar-title-text">
        <span class="posh-topbar-page-name">Order history</span>
        <span class="posh-topbar-tagline">POS archive &amp; receipts</span>
      </div>
    </div>

    <div class="posh-topbar-spacer posh-topbar-spacer--hide-sm" aria-hidden="true"></div>

    <div class="posh-topbar-actions">
      <SyncActivityPill className="posh-sync-pill" title="View sync activity" />
      <span class="posh-topbar-clock posh-topbar-clock--actions">{liveClock}</span>
      <div class="posh-topbar-sep posh-topbar-sep--hide-sm posh-topbar-sep--in-actions" aria-hidden="true"></div>

      <button type="button" class="posh-btn posh-btn--ghost" on:click={() => goto(ROUTES.ORDERS)}>
        Orders
      </button>
      <button type="button" class="posh-btn posh-btn--ghost" on:click={() => goto(ROUTES.TABLE_ORDERS)}>
        Tables
      </button>
      <button type="button" class="posh-btn posh-btn--solid" on:click={openKdsWindow}>Open KDS</button>
    </div>
  </header>

  <section class="posh-sub" aria-labelledby="posh-sub-heading">
    <div class="posh-sub__row">
      <div class="posh-sub__text">
        <p class="posh-sub__kicker">Archive &amp; receipts</p>
        <h2 id="posh-sub-heading" class="posh-sub__title">Branch orders</h2>
        <p class="posh-sub__meta">
          {branch?.name ?? 'Select a branch'}
        </p>
      </div>
    </div>
  </section>

  <div class="posh-scroll">
    <div class="posh-inner">
      <div class="posh-tools">
        <div class="posh-stats-desktop" aria-label="Filtered summary">
          {#each poshDesktopStats as s}
            <div class="posh-stat-card">
              <div class="posh-stat-ic" style="background: {s.color}18; color: {s.color}">
                <AppStrokeIcon name={s.name} size={15} strokeWidth={2} />
              </div>
              <div class="posh-stat-body">
                <div class="posh-stat-val">{s.val}</div>
                <div class="posh-stat-lbl">{s.label}</div>
              </div>
            </div>
          {/each}
        </div>

        <div class="posh-stats-mobile" aria-label="Filtered summary">
          {#each poshMobileStats as m}
            <div class="posh-stat-mini">
              <div class="posh-stat-mini-val" style="color: {m.color}">{m.val}</div>
              <div class="posh-stat-mini-lbl">{m.label}</div>
            </div>
          {/each}
        </div>

        {#if loadError}
          <p class="posh-page-err">{loadError}</p>
        {/if}

        <div class="posh-filter-card">
          <div class="posh-filter-row">
            <div class="posh-search">
              <AppStrokeIcon name="search" size={14} strokeWidth={2.25} />
              <input
                type="search"
                placeholder="Search order # or ID…"
                bind:value={searchQuery}
                autocomplete="off"
                aria-label="Search orders"
              />
              {#if searchQuery}
                <button
                  type="button"
                  class="posh-search-clear"
                  on:click={() => (searchQuery = '')}
                  aria-label="Clear search"
                >
                  ×
                </button>
              {/if}
            </div>
          </div>
          <div class="posh-filter-row posh-filter-row--wrap">
            <div class="posh-chips" role="tablist" aria-label="Order status">
              {#each [['all', 'All'], ['received', 'New'], ['preparing', 'Cooking'], ['ready', 'Ready'], ['served', 'Served'], ['canceled', 'Cancelled']] as [val, lbl]}
                <button
                  type="button"
                  role="tab"
                  aria-selected={filterStatus === val}
                  class="posh-chip"
                  class:posh-chip--active={filterStatus === val}
                  on:click={() => (filterStatus = val as typeof filterStatus)}
                >
                  {lbl}
                </button>
              {/each}
            </div>
          </div>
        </div>
      </div>

      <main class="posh-main">
    {#if ordersLoading}
      <div class="posh-skel-list">
        {#each { length: 6 } as _}
          <div class="posh-skel-card">
            <div class="posh-skel posh-skel--line posh-skel--w40"></div>
            <div class="posh-skel posh-skel--line posh-skel--w70"></div>
            <div class="posh-skel posh-skel--line posh-skel--w55"></div>
          </div>
        {/each}
      </div>
    {:else}
      {#if paginatedOrders.length === 0}
        {#if orders.length === 0 && !searchQuery.trim() && filterStatus === 'all'}
          <section class="posh-empty" aria-live="polite">
            <div class="posh-empty__art" aria-hidden="true">
              <svg viewBox="0 0 240 160" fill="none">
                <rect x="30" y="24" width="180" height="112" rx="18" fill="var(--color-surface-pure)" stroke="var(--color-stroke-sand)" stroke-width="2" />
                <rect x="48" y="44" width="108" height="12" rx="6" fill="var(--color-field-mist)" />
                <rect x="48" y="66" width="140" height="9" rx="4.5" fill="var(--color-field-mist)" />
                <rect x="48" y="81" width="122" height="9" rx="4.5" fill="var(--color-field-mist)" />
                <circle cx="176" cy="96" r="20" fill="#fef4f2" stroke="var(--color-brand-persimmon)" stroke-width="2" />
                <path d="M176 87v18M167 96h18" stroke="var(--color-brand-persimmon)" stroke-width="3" stroke-linecap="round" />
              </svg>
            </div>
            <h3 class="posh-empty__title">No order history yet</h3>
            <p class="posh-empty__desc">Take your first order from POS to populate this page.</p>
            <button type="button" class="posh-empty__cta" on:click={() => goto(ROUTES.POS)}> Take first order </button>
          </section>
        {:else}
          <section class="posh-empty posh-empty--compact" aria-live="polite">
            <p class="posh-empty__compact-msg">No orders match this filter.</p>
          </section>
        {/if}
      {:else}
        <div class="posh-grid">
          {#each paginatedOrders as order (order.id)}
            {@const pill = statusPillTheme(order.status)}
            <article class="posh-card" in:fly={{ y: 14, duration: 220 }}>
              <div class="posh-card__top">
                <div class="posh-card__ids">
                  <span class="posh-card__num">{order.order_number}</span>
                  <span class="posh-card__when">{formatWhenShort(order.created_at)}</span>
                </div>
                <span
                  class="posh-pill"
                  style="background:{pill.bg};color:{pill.fg};"
                  title={order.status}
                >
                  <span class="posh-pill__dot" style="background:{pill.dot}"></span>
                  {statusDisplayLabel(order.status)}
                </span>
              </div>
              <dl class="posh-card__meta">
                <div class="posh-card__row">
                  <dt>Type</dt>
                  <dd>{order.type.replace('_', ' ')}</dd>
                </div>
                <div class="posh-card__row">
                  <dt>Kitchen</dt>
                  <dd>{order.kitchen_accepted_at ? 'Accepted' : '—'}</dd>
                </div>
              </dl>
              <div class="posh-card__foot">
                <span class="posh-card__price">{$moneyDisplay.format(order.total_amount)}</span>
                <button type="button" class="posh-card__btn" on:click={() => openOrderDetails(order)}
                  >View</button
                >
              </div>
            </article>
          {/each}
        </div>
      {/if}

      {#if totalPages > 1}
        <nav class="posh-pager" aria-label="Pagination">
          <button
            type="button"
            class="posh-pager__nav"
            disabled={currentPage === 1}
            on:click={() => currentPage--}
          >
            Prev
          </button>
          <div class="posh-pager__nums">
            {#each paginationButtons as p}
              <button
                type="button"
                class="posh-pager__num"
                class:posh-pager__num--on={p === currentPage}
                on:click={() => (currentPage = p)}
              >
                {p}
              </button>
            {/each}
          </div>
          <button
            type="button"
            class="posh-pager__nav"
            disabled={currentPage === totalPages}
            on:click={() => currentPage++}
          >
            Next
          </button>
        </nav>
      {/if}
    {/if}
      </main>
    </div>
  </div>
</div>

{#if showOrderModal && selectedOrder}
  <div
    class="modal-overlay"
    transition:fade
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="medium-modal" in:scale={{ start: 0.95 }}>
      <header class="modal-header">
        <div class="m-title">
          <h2>Order {selectedOrder.order_number}</h2>
          <div class="m-badges">
            <span class="m-id">{selectedOrder.id.slice(0, 8)}…</span>
            <span class="m-pay-type">{selectedOrder.status}</span>
          </div>
        </div>
        <button type="button" class="close-modal" aria-label="Close" on:click={() => (showOrderModal = false)}>
          <AppStrokeIcon name="close" size={22} strokeWidth={2.25} />
        </button>
      </header>

      <div class="modal-content">
        <div class="items-container">
          <p class="section-label">Items</p>
          <div class="items-list">
            {#each selectedOrder.items as item (item.id)}
              <div class="item-row">
                <div class="item-info">
                  <span class="item-name"><strong>{item.quantity}×</strong> {item.name}</span>
                  {#if item.modifiers?.length}
                    <span class="item-sub">+ {item.modifiers.map((m) => m.name).join(', ')}</span>
                  {/if}
                  {#if item.note}<span class="item-note">"{item.note}"</span>{/if}
                </div>
                <span class="item-price">{$moneyDisplay.format(item.line_total)}</span>
              </div>
            {/each}
          </div>
        </div>

        <div class="summary-side">
          <div class="summary-card">
            <div class="s-line"><span>Subtotal</span><span>{$moneyDisplay.format(selectedOrder.subtotal)}</span></div>
            {#if selectedOrder.taxes && selectedOrder.taxes.length > 0}
              {#each selectedOrder.taxes as t (t.name)}
                <div class="s-line"><span>{t.name}</span><span>{$moneyDisplay.format(t.amount)}</span></div>
              {/each}
            {:else if Number(selectedOrder.tax_amount) > 0}
              <div class="s-line"><span>Tax</span><span>{$moneyDisplay.format(selectedOrder.tax_amount)}</span></div>
            {/if}
            {#if Number(selectedOrder.discount_amount) > 0}
            <div class="s-line"><span>Discount</span><span>-{$moneyDisplay.format(selectedOrder.discount_amount)}</span></div>
            {/if}
            <div class="s-total"><span>Total</span><span>{$moneyDisplay.format(selectedOrder.total_amount)}</span></div>
          </div>

          {#if selectedOrder.payments?.length}
            <OrderPaymentsRefunds
              payments={selectedOrder.payments}
              bind:refundAmounts
              bind:refundReasons
              refundBusy={refundBusy}
              idNamespace="pos-history"
              noRefundPermissionHint="Refund permission is required to issue refunds before voiding."
              on:refund={(e) => openPinModal('refund', e.detail)}
            />
          {/if}

          {#if selectedOrder.status === 'received' && !selectedOrder.kitchen_accepted_at}
            {#if !orderIsLocked(selectedOrder)}
              <div class="cancel-box">
                <label class="section-label" for="cancel-r">Cancel (before kitchen accepts)</label>
                <textarea
                  id="cancel-r"
                  bind:value={cancelReason}
                  placeholder="Reason required…"
                  rows="3"
                ></textarea>
                <button
                  type="button"
                  class="btn-cancel-order"
                  disabled={cancelBusy || !cancelReason.trim()}
                  on:click={() => openDispositionModal('cancel')}
                >
                  {cancelBusy ? 'Canceling…' : 'Cancel order'}
                </button>
              </div>
            {:else}
              <p class="cancel-unavail-hint" title={cancelVoidLockTitle(selectedOrder)}>
                Cancel unavailable — full refund required first.
              </p>
            {/if}
          {/if}

          {#if canVoid(selectedOrder)}
            <div class="cancel-box void-box">
              {#if isPaymentSettled(selectedOrder.payment_status)}
                <p class="void-prereq" title={cancelVoidLockTitle(selectedOrder)}>
                  This order was paid. Refund each payment above before voiding (required by policy).
                </p>
              {/if}
              <label class="section-label" for="void-r-posh"
                >Void order <span class="void-tag">Manager</span></label
              >
              <textarea
                id="void-r-posh"
                bind:value={voidReason}
                placeholder="Reason required…"
                rows="3"
              ></textarea>
              <button
                type="button"
                class="btn-cancel-order"
                disabled={voidBusy || !voidReason.trim()}
                on:click={() => openDispositionModal('void')}
              >
                {voidBusy ? 'Voiding…' : 'Void order'}
              </button>
            </div>
          {/if}

          <button type="button" class="btn-print-full" on:click={() => void printReceipt()}>
            Print receipt
          </button>
        </div>
      </div>
    </div>
  </div>
{/if}

<MarkAsWastedModal
  open={showMarkWastedModal}
  on:close={closeMarkWastedModal}
  on:back={closeMarkWastedModal}
  on:continue={onMarkWastedContinue}
/>

<PinConfirmModal
  open={showPinModal}
  title={pinModalTitle}
  error={pinError}
  busy={pinBusy}
  success={pinShowSuccess}
  successMessage={pinSuccessMessage}
  on:close={closePinModal}
  on:confirm={(e) => void submitWithPin(e.detail.pin)}
/>

{#if showReceipt && receiptOrder}
  <OrderReceipt
    order={receiptOrder}
    branchName={branch?.name ?? ''}
    branchAddress={branch?.address ?? ''}
    branchCity={branch?.city ?? ''}
    currency={branchCurrency}
    receiptHeader={receiptHeader}
    receiptFooter={receiptFooter}
  />
{/if}

<style>
  /* —— Shell (aligned with KDS / orders / table-orders) —— */
  .posh-shell {
    position: fixed;
    inset: 0;
    background: var(--color-canvas-bone);
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }

  /* Slate topbar — parity with /kds .kds-topbar */
  .posh-topbar {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 10px;
    row-gap: 8px;
    min-height: 56px;
    padding: max(0px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) 0
      max(16px, env(safe-area-inset-left));
    box-sizing: border-box;
    background: var(--color-nav-slate);
    color: #fff;
    z-index: 100;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
  }

  .posh-topbar-back {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: 10px;
    border: 1px solid rgba(255, 255, 255, 0.1);
    background: rgba(255, 255, 255, 0.08);
    color: #fff;
    cursor: pointer;
    transition: background 0.15s ease;
    touch-action: manipulation;
  }
  .posh-topbar-back:hover {
    background: rgba(255, 255, 255, 0.14);
  }

  .posh-topbar-sep {
    flex-shrink: 0;
    width: 1px;
    height: 18px;
    background: rgba(255, 255, 255, 0.12);
    align-self: center;
  }
  .posh-topbar-sep--in-actions {
    height: 22px;
  }

  .posh-topbar :global(.kds-topbar-logo) {
    flex-shrink: 0;
    display: block;
  }
  .posh-topbar :global(.kds-topbar-logo--wide) {
    height: 22px;
    width: auto;
  }
  .posh-topbar :global(.kds-topbar-logo--mark) {
    height: 28px;
    width: auto;
    display: none;
  }

  .posh-topbar-title-cluster {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1 1 auto;
    min-width: 0;
  }
  .posh-topbar-title-text {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 1px;
    min-width: 0;
  }
  .posh-topbar-icon-wrap {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border-radius: 8px;
    background: rgba(227, 66, 52, 0.2);
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .posh-topbar-icon-inner {
    color: #fff;
    display: flex;
  }
  .posh-topbar-page-name {
    font-size: 13px;
    font-weight: 900;
    color: #fff;
    letter-spacing: -0.01em;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 52vw;
  }
  .posh-topbar-tagline {
    font-size: 11px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.35);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 70vw;
  }

  .posh-topbar-spacer {
    flex: 1;
    min-width: 8px;
  }
  .posh-topbar-spacer--hide-sm {
    display: block;
  }

  .posh-topbar-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    margin-left: auto;
    flex-wrap: nowrap;
  }

  .posh-topbar-actions :global(.posh-sync-pill) {
    flex-shrink: 0;
  }

  .posh-topbar-clock {
    font-size: 12px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.45);
    flex-shrink: 0;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .posh-btn {
    font-family: inherit;
    font-size: 11px;
    font-weight: 800;
    border-radius: 10px;
    padding: 8px 12px;
    min-height: 36px;
    cursor: pointer;
    border: 1px solid transparent;
    white-space: nowrap;
    letter-spacing: 0.02em;
  }
  .posh-btn--ghost {
    background: rgba(255, 255, 255, 0.08);
    color: rgba(255, 255, 255, 0.92);
    border-color: rgba(255, 255, 255, 0.12);
  }
  .posh-btn--ghost:hover {
    background: rgba(255, 255, 255, 0.14);
  }
  .posh-btn--solid {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border: none;
  }
  .posh-btn--solid:hover {
    filter: brightness(1.05);
  }

  @media (max-width: 1024px) {
    .posh-topbar {
      padding-left: max(12px, env(safe-area-inset-left));
      padding-right: max(12px, env(safe-area-inset-right));
      gap: 6px 8px;
    }
    .posh-topbar :global(.kds-topbar-logo--wide) {
      height: 20px;
    }
    .posh-topbar-page-name {
      font-size: 12px;
      max-width: 38vw;
    }
    .posh-topbar-tagline {
      font-size: 10px;
    }
    .posh-topbar-actions {
      gap: 6px;
    }
    .posh-topbar-actions :global(.posh-sync-pill) {
      padding: 3px 8px;
      min-height: 26px;
    }
  }

  /* Narrow tablet: mark logo, hide decorative chrome */
  @media (max-width: 900px) and (min-width: 641px) {
    .posh-topbar-sep--hide-sm {
      display: none;
    }
    .posh-topbar-spacer--hide-sm {
      display: none;
    }
    .posh-topbar :global(.kds-topbar-logo--wide) {
      display: none;
    }
    .posh-topbar :global(.kds-topbar-logo--mark) {
      display: block;
      height: 26px;
    }
    .posh-topbar-title-cluster {
      flex: 1 1 min(0, 200px);
    }
    .posh-topbar-tagline {
      display: none;
    }
    .posh-topbar-page-name {
      max-width: none;
    }
    .posh-topbar-icon-wrap {
      width: 26px;
      height: 26px;
    }
    .posh-topbar-icon-wrap :global(svg) {
      width: 13px;
      height: 13px;
    }
  }

  @media (max-width: 640px) {
    .posh-hide-xs {
      display: none;
    }
    .posh-topbar {
      flex-flow: nowrap;
      align-items: center;
      gap: 10px;
      row-gap: 0;
      padding: max(8px, env(safe-area-inset-top)) max(12px, env(safe-area-inset-right)) 10px
        max(12px, env(safe-area-inset-left));
      min-height: 52px;
    }
    .posh-topbar :global(.kds-topbar-logo--wide),
    .posh-topbar :global(.kds-topbar-logo--mark) {
      display: none !important;
    }
    .posh-topbar-sep,
    .posh-topbar-sep--hide-sm,
    .posh-topbar-sep--in-actions {
      display: none !important;
    }
    .posh-topbar-spacer,
    .posh-topbar-spacer--hide-sm {
      display: none !important;
    }
    .posh-topbar-icon-wrap {
      display: flex !important;
      width: 30px;
      height: 30px;
      border-radius: 9px;
      flex-shrink: 0;
    }
    .posh-topbar-icon-wrap :global(svg) {
      width: 14px;
      height: 14px;
    }
    .posh-topbar-actions :global(.posh-sync-pill) {
      display: none !important;
    }
    .posh-topbar-title-cluster {
      flex: 1 1 auto;
      min-width: 0;
      align-items: center;
      gap: 8px;
    }
    .posh-topbar-title-text {
      gap: 2px;
    }
    .posh-topbar-page-name {
      font-size: 17px;
      font-weight: 900;
      letter-spacing: -0.02em;
      line-height: 1.2;
      max-width: 100%;
    }
    .posh-topbar-tagline {
      display: -webkit-box !important;
      font-size: 12px;
      font-weight: 600;
      color: rgba(255, 255, 255, 0.42);
      line-height: 1.25;
      max-width: 100%;
      white-space: normal;
      -webkit-line-clamp: 2;
      line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden;
    }
    .posh-topbar-actions {
      flex-shrink: 0;
      margin-left: auto;
      flex-basis: auto;
      padding-top: 0;
      gap: 6px;
      min-width: 0;
      flex-wrap: wrap;
      justify-content: flex-end;
      max-width: 100%;
    }
    .posh-topbar-clock--actions {
      display: block !important;
      font-size: 13px;
      font-weight: 600;
      color: rgba(255, 255, 255, 0.5);
      padding-top: 2px;
    }
    .posh-topbar-back {
      width: 40px;
      height: 40px;
      border-radius: 12px;
    }
    .posh-topbar-actions .posh-btn {
      display: none !important;
    }
  }

  /* Subheader — bone strip like /kds .kds-subheader */
  .posh-sub {
    flex-shrink: 0;
    background: #f0eee9;
    padding: 14px max(20px, env(safe-area-inset-right)) 14px max(20px, env(safe-area-inset-left));
    border-bottom: 1px solid rgba(222, 219, 211, 0.85);
  }
  .posh-sub__row {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
  }
  .posh-sub__text {
    min-width: 0;
    flex: 1 1 220px;
  }
  .posh-sub__kicker {
    margin: 0 0 4px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.2em;
    color: var(--color-brand-persimmon);
    display: block;
  }
  .posh-sub__title {
    margin: 0;
    font-size: clamp(20px, 3.2vw, 22px);
    font-weight: 900;
    letter-spacing: -0.03em;
    line-height: 1.1;
    color: var(--color-text-ink);
  }
  .posh-sub__meta {
    margin: 6px 0 0;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.35;
  }

  /* Scroll canvas — centered column like /orders page-canvas */
  .posh-scroll {
    flex: 1 1 auto;
    min-height: 0;
    overflow-x: hidden;
    overflow-y: auto;
    background: var(--color-canvas-bone);
    -webkit-overflow-scrolling: touch;
  }

  .posh-inner {
    width: 100%;
    max-width: min(1400px, 100%);
    margin: 0 auto;
    padding: 18px max(20px, env(safe-area-inset-right)) max(28px, env(safe-area-inset-bottom))
      max(20px, env(safe-area-inset-left));
    display: flex;
    flex-direction: column;
    gap: 16px;
    box-sizing: border-box;
  }

  /* Stats + filters — parity with /orders & /table-orders */
  .posh-tools {
    display: flex;
    flex-direction: column;
    gap: 16px;
  }

  .posh-stats-desktop {
    display: flex;
    gap: 10px;
    row-gap: 12px;
    flex-wrap: wrap;
    align-items: stretch;
    margin: 0;
  }

  .posh-stat-card {
    display: flex;
    align-items: center;
    gap: 12px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    padding: 12px 14px;
    flex: 1 1 auto;
    min-width: 110px;
    box-shadow:
      0 1px 2px rgba(26, 26, 26, 0.04),
      0 2px 8px rgba(26, 26, 26, 0.03);
  }

  .posh-stat-ic {
    width: 32px;
    height: 32px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  .posh-stat-body {
    display: flex;
    flex-direction: column;
    gap: 5px;
    min-width: 0;
    justify-content: center;
  }

  .posh-stat-val {
    font-size: 16px;
    font-weight: 900;
    color: var(--color-text-ink);
    line-height: 1.15;
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
  }

  .posh-stat-lbl {
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble);
    line-height: 1.2;
    margin: 0;
  }

  .posh-stats-mobile {
    display: none;
    gap: 10px;
    row-gap: 10px;
    margin: 0;
    overflow-x: auto;
    padding-bottom: 4px;
    scrollbar-width: thin;
  }

  .posh-stat-mini {
    display: flex;
    flex-direction: column;
    align-items: center;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 10px 16px;
    flex: 0 0 auto;
    min-width: 80px;
    text-align: center;
  }

  .posh-stat-mini-val {
    font-size: 17px;
    font-weight: 900;
    font-variant-numeric: tabular-nums;
  }

  .posh-stat-mini-lbl {
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    margin-top: 2px;
  }

  .posh-page-err {
    margin: 0;
    flex-shrink: 0;
    padding: 10px 14px;
    font-weight: 800;
    font-size: var(--text-sm);
    color: var(--color-error-fg);
    background: rgba(254, 242, 242, 0.95);
    border-radius: 14px;
    border: 1px solid rgba(248, 113, 113, 0.28);
    box-shadow: 0 1px 2px rgba(185, 28, 28, 0.06);
  }

  .posh-filter-card {
    display: flex;
    flex-direction: column;
    gap: 14px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 18px;
    padding: 16px 18px;
    margin: 0;
    box-shadow:
      0 1px 2px rgba(26, 26, 26, 0.04),
      0 2px 10px rgba(26, 26, 26, 0.04);
  }

  .posh-filter-row {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin: 0;
    align-items: center;
  }

  .posh-filter-row--wrap {
    align-items: center;
    margin: 0;
  }

  .posh-search {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1 1 200px;
    min-width: 160px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 0 12px;
    height: 38px;
    transition:
      border-color 0.15s,
      box-shadow 0.15s;
  }

  .posh-search:focus-within {
    border-color: var(--color-brand-persimmon);
    box-shadow:
      0 0 0 3px rgba(227, 66, 52, 0.1),
      0 1px 2px rgba(26, 26, 26, 0.05);
  }

  .posh-search :global(svg) {
    flex-shrink: 0;
    color: var(--color-text-pebble);
  }

  .posh-search input {
    border: none;
    outline: none;
    background: transparent;
    font-size: 13px;
    font-weight: 600;
    width: 100%;
    font-family: inherit;
    color: var(--color-text-ink);
    min-width: 0;
  }

  .posh-search-clear {
    background: none;
    border: none;
    cursor: pointer;
    color: var(--color-text-pebble);
    font-size: 16px;
    flex-shrink: 0;
    line-height: 1;
    padding: 0;
  }

  .posh-chips {
    display: flex;
    gap: 6px;
    row-gap: 8px;
    flex-wrap: wrap;
    width: 100%;
  }

  .posh-chip {
    padding: 7px 13px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    font-size: 10px;
    font-weight: 900;
    cursor: pointer;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    font-family: inherit;
    min-height: 36px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition:
      border-color 0.15s,
      color 0.15s,
      background 0.15s;
  }

  .posh-chip:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }

  .posh-chip--active {
    background: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
    color: #fff;
    box-shadow: 0 3px 10px rgba(227, 66, 52, 0.22);
  }

  .posh-main {
    flex: 0 1 auto;
    min-height: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 16px;
  }

  .posh-skel-list {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
    gap: 12px;
  }
  .posh-skel-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 18px;
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 10px;
  }
  .posh-skel {
    height: 12px;
    border-radius: 6px;
    background: linear-gradient(
      90deg,
      var(--color-field-mist) 25%,
      var(--color-surface-pure) 37%,
      var(--color-field-mist) 63%
    );
    background-size: 400% 100%;
    animation: posh-shimmer 1.2s ease infinite;
  }
  .posh-skel--w40 {
    width: 40%;
  }
  .posh-skel--w55 {
    width: 55%;
  }
  .posh-skel--w70 {
    width: 70%;
  }
  @keyframes posh-shimmer {
    0% {
      background-position: 100% 0;
    }
    100% {
      background-position: -100% 0;
    }
  }

  .posh-empty {
    min-height: 48vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 10px;
    text-align: center;
    padding: 16px 8px;
  }
  .posh-empty--compact {
    min-height: 200px;
    color: var(--color-text-pebble);
    font-weight: 800;
  }
  .posh-empty__compact-msg {
    margin: 0;
    font-size: var(--text-sm);
  }
  .posh-empty__art {
    width: min(100%, 280px);
  }
  .posh-empty__art svg {
    width: 100%;
    height: auto;
    display: block;
  }
  .posh-empty__title {
    margin: 0;
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.02em;
    color: var(--color-text-ink);
  }
  .posh-empty__desc {
    margin: 0;
    max-width: 380px;
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    line-height: 1.5;
  }
  .posh-empty__cta {
    margin-top: 4px;
    min-height: 44px;
    padding: 10px 18px;
    border: none;
    border-radius: var(--radius-bento-sm);
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 900;
    cursor: pointer;
  }
  .posh-empty__cta:hover {
    filter: brightness(1.04);
  }

  .posh-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 300px), 1fr));
    gap: 14px;
  }

  .posh-card {
    background: var(--color-surface-pure);
    border-radius: 18px;
    border: 1px solid var(--color-stroke-sand);
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 14px;
    box-shadow:
      0 1px 2px rgba(26, 26, 26, 0.04),
      0 2px 8px rgba(26, 26, 26, 0.03);
    transition:
      transform 0.18s ease,
      border-color 0.18s,
      box-shadow 0.18s;
  }
  .posh-card:hover {
    border-color: rgba(227, 66, 52, 0.42);
    transform: translateY(-2px);
    box-shadow:
      0 8px 20px rgba(26, 26, 26, 0.07),
      0 2px 6px rgba(227, 66, 52, 0.08);
  }

  .posh-card__top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
  }
  .posh-card__ids {
    min-width: 0;
  }
  .posh-card__num {
    display: block;
    font-weight: 900;
    font-size: var(--text-base);
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
  }
  .posh-card__when {
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }

  .posh-pill {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.06em;
    padding: 5px 10px;
    border-radius: 999px;
  }
  .posh-pill__dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
  }

  .posh-card__meta {
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .posh-card__row {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    font-size: var(--text-sm);
    font-weight: 700;
  }
  .posh-card__row dt {
    margin: 0;
    color: var(--color-text-pebble);
    font-weight: 800;
  }
  .posh-card__row dd {
    margin: 0;
    text-align: right;
    text-transform: capitalize;
    color: var(--color-text-ink);
  }

  .posh-card__foot {
    margin-top: auto;
    padding-top: 12px;
    border-top: 1px dashed var(--color-stroke-sand);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
  }
  .posh-card__price {
    font-size: var(--text-xl);
    font-weight: 900;
    letter-spacing: -0.02em;
    color: var(--color-text-ink);
    font-variant-numeric: tabular-nums;
  }
  .posh-card__btn {
    border: none;
    cursor: pointer;
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 900;
    padding: 8px 16px;
    min-height: 36px;
    border-radius: 10px;
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
  }

  .posh-pager {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 4px 0 8px;
  }
  .posh-pager__nav {
    font-family: inherit;
    font-weight: 800;
    font-size: var(--text-sm);
    padding: 8px 14px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    cursor: pointer;
    min-height: 40px;
  }
  .posh-pager__nav:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }
  .posh-pager__nums {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    justify-content: center;
  }
  .posh-pager__num {
    min-width: 36px;
    height: 36px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    font-family: inherit;
    font-weight: 800;
    font-size: var(--text-xs);
    cursor: pointer;
  }
  .posh-pager__num--on {
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    border-color: transparent;
  }

  .modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.6);
    backdrop-filter: blur(8px);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 1000;
    padding: var(--space-2xl);
  }
  .medium-modal {
    background: var(--color-surface-pure);
    width: 700px;
    border-radius: var(--radius-bento-xl);
    max-height: 85vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-shadow: 0 25px 60px rgba(0, 0, 0, 0.16);
  }
  .modal-header {
    padding: var(--space-lg);
    border-bottom: 1px solid var(--color-field-mist);
    display: flex;
    justify-content: space-between;
    align-items: center;
  }
  .m-title h2 {
    margin: 0;
    font-size: var(--text-xl);
    font-weight: 900;
  }
  .m-badges {
    display: flex;
    gap: var(--space-sm);
    margin-top: var(--space-xs);
  }
  .m-id {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    background: var(--color-field-mist);
    padding: 2px 8px;
    border-radius: 5px;
  }
  .m-pay-type {
    font-size: var(--text-xs);
    font-weight: 900;
    color: var(--color-brand-persimmon);
    text-transform: capitalize;
  }
  .close-modal {
    background: none;
    border: none;
    cursor: pointer;
    color: var(--color-text-pebble);
    width: 40px;
    height: 40px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 10px;
  }

  .modal-content {
    display: grid;
    grid-template-columns: 1fr 280px;
    gap: var(--space-lg);
    padding: var(--space-lg);
    overflow-y: auto;
  }
  .section-label {
    display: block;
    font-size: var(--text-xs);
    font-weight: 900;
    color: var(--color-text-pebble);
    margin-bottom: var(--space-sm);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }
  .items-list {
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }
  .item-row {
    display: flex;
    justify-content: space-between;
    padding-bottom: var(--space-sm);
    border-bottom: 1px solid var(--color-field-mist);
  }
  .item-info {
    display: flex;
    flex-direction: column;
  }
  .item-name {
    font-size: var(--text-sm);
    color: var(--color-text-ink);
  }
  .item-sub {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
  }
  .item-note {
    font-size: var(--text-xs);
    color: var(--color-brand-persimmon);
    font-style: italic;
  }
  .item-price {
    font-weight: 800;
    font-size: var(--text-sm);
  }

  .summary-card {
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-md);
    padding: var(--space-md);
    margin-bottom: var(--space-md);
  }
  .s-line {
    display: flex;
    justify-content: space-between;
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-pebble);
    margin-bottom: 6px;
  }
  .s-total {
    display: flex;
    justify-content: space-between;
    font-size: var(--text-2xl);
    font-weight: 900;
    color: var(--color-text-ink);
    margin-top: var(--space-sm);
    padding-top: var(--space-sm);
    border-top: 1px solid var(--color-stroke-sand);
  }

  .cancel-box textarea {
    width: 100%;
    box-sizing: border-box;
    border-radius: var(--radius-bento-sm);
    border: 2px solid var(--color-stroke-sand);
    padding: var(--space-sm);
    font-family: inherit;
    margin-bottom: var(--space-sm);
  }
  .btn-cancel-order {
    width: 100%;
    padding: var(--space-sm);
    border-radius: var(--radius-bento-sm);
    border: none;
    background: var(--color-kds-surface2, #64748b);
    color: var(--color-text-inverse);
    font-weight: 900;
    cursor: pointer;
    margin-bottom: var(--space-sm);
    min-height: 44px;
    font-family: inherit;
  }
  .btn-cancel-order:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .btn-print-full {
    width: 100%;
    padding: var(--space-md);
    border-radius: var(--radius-bento-sm);
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    border: none;
    font-weight: 900;
    cursor: pointer;
    margin-top: var(--space-sm);
    font-family: inherit;
    min-height: 44px;
  }

  .cancel-unavail-hint {
    margin-top: var(--space-md);
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-pebble);
  }

  .void-prereq {
    margin: 0 0 var(--space-md);
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-pebble);
    line-height: 1.45;
  }

  .void-box {
    border-top: 1px dashed var(--color-stroke-sand);
    padding-top: var(--space-md);
    margin-top: var(--space-md);
  }

  .void-tag {
    display: inline-block;
    font-size: 9px;
    font-weight: 900;
    background: #7c3aed22;
    color: #7c3aed;
    padding: 2px 7px;
    border-radius: 6px;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    margin-left: 6px;
    vertical-align: middle;
  }

  /* Tablet */
  @media (max-width: 768px) {
    .posh-inner {
      padding: 14px max(12px, env(safe-area-inset-right)) 24px max(12px, env(safe-area-inset-left));
      gap: 14px;
    }

    .posh-sub {
      padding: 12px max(14px, env(safe-area-inset-right)) 12px max(14px, env(safe-area-inset-left));
    }
    .posh-sub__row {
      align-items: flex-start;
    }

    .posh-filter-card {
      padding: 14px 16px;
      gap: 12px;
    }

    .posh-skel-list {
      grid-template-columns: 1fr;
    }

    .posh-grid {
      grid-template-columns: 1fr;
    }

    .modal-overlay {
      padding: 10px;
      align-items: flex-end;
    }
    .medium-modal {
      width: 100%;
      max-height: 92vh;
      border-radius: 16px 16px 0 0;
    }
    .modal-header {
      padding: var(--space-md);
    }
    .modal-content {
      grid-template-columns: 1fr;
      gap: var(--space-md);
      padding: var(--space-md);
    }
    .summary-card {
      margin-bottom: var(--space-sm);
    }
  }

  @media (max-width: 480px) {
    .posh-stats-desktop {
      display: none;
    }

    .posh-stats-mobile {
      display: flex;
    }
  }

  @media print {
    .posh-shell {
      display: none !important;
    }
    .modal-overlay {
      display: none !important;
    }
  }
</style>
