<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly, slide } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { activeBranch } from '$lib/stores/branch.store';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import { orderService } from '$lib/services/order.service';
  import { paymentService } from '$lib/services/payment.service';
  import { tableService } from '$lib/services/table.service';
  import { userCan, currentUser } from '$lib/stores/auth.store';
  import { recordCashOffline, refundPaymentOffline } from '$lib/offline/repositories/payments.repo';
  import {
    cancelOrderOffline,
    voidOrderOffline,
    ensureOrderPayloadDisplayItems,
  } from '$lib/offline/repositories/orders.repo';
  import { isEffectiveOffline } from '$lib/offline/sync-health';
  import { OfflinePinError } from '$lib/offline/pin/verify';
  import { db } from '$lib/offline/db';
  import {
    isOrderFinanciallyLocked,
    orderCancelVoidLockHint,
  } from '$lib/offline/repositories/guards';
  import { isPaymentSettled } from '$lib/utils/payment-status';
  import {
    parsedRefundAmountForTender,
    tenderRefundableForUi,
  } from '$lib/utils/order-refund-display';
  import { offlineMutationBus } from '$lib/offline/mutation-bus';
  import { getOutboxDraining } from '$lib/offline/sync/drain-ui';
  import { get } from 'svelte/store';
  import type { ApiOrder, ApiOrderStatus, ApiOrderTender } from '$lib/types/order.types';
  import type { RestaurantTable } from '$lib/types/table.types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import SyncActivityPill from '$lib/components/shared/SyncActivityPill.svelte';
  import PinConfirmModal from '$lib/components/shared/PinConfirmModal.svelte';
  import MarkAsWastedModal from '$lib/components/shared/MarkAsWastedModal.svelte';
  import OrderPaymentsRefunds from '$lib/components/orders/OrderPaymentsRefunds.svelte';

  type ChannelFilter = 'all' | 'dine_in' | 'takeout' | 'qr-order' | 'delivery';
  type PayFilter = 'all' | 'paid' | 'pending' | 'unpaid' | 'voided';
  type SortCol = 'order_number' | 'table_label' | 'total_amount' | 'created_at' | 'staff';

  let searchQuery = '';
  let filterStatus: 'all' | ApiOrderStatus = 'all';
  /** Maps to API type + client refinement (QR vs floor). */
  let filterChannel: ChannelFilter = 'all';
  let filterPay: PayFilter = 'all';
  let filterTableId: string | 'all' = 'all';
  let sortKey: SortCol = 'created_at';
  let sortDir: 'asc' | 'desc' = 'desc';
  let currentPage = 1;
  let itemsPerPage = 15;
  let branchTables: RestaurantTable[] = [];
  let showReportModal = false;
  let reportFormat: 'csv' | 'pdf' | 'print' = 'csv';
  let liveClock = '';
  let statusUpdating = false;
  let confirmServed = false;

  const _today = new Date();
  let dateTo = _today.toISOString().split('T')[0];
  let dateFrom = new Date(_today.getTime() - 30 * 86400000).toISOString().split('T')[0];
  let exportBusy = false;

  function localYmd(d: Date): string {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  }

  function presetToday() {
    const t = new Date();
    const s = localYmd(t);
    dateFrom = s;
    dateTo = s;
    void load();
  }

  function presetYesterday() {
    const t = new Date();
    t.setDate(t.getDate() - 1);
    const s = localYmd(t);
    dateFrom = s;
    dateTo = s;
    void load();
  }

  function presetThisWeek() {
    const end = new Date();
    const start = new Date(end);
    const day = end.getDay();
    const diff = day === 0 ? 6 : day - 1;
    start.setDate(end.getDate() - diff);
    dateFrom = localYmd(start);
    dateTo = localYmd(end);
    void load();
  }

  function presetThisMonth() {
    const end = new Date();
    const start = new Date(end.getFullYear(), end.getMonth(), 1);
    dateFrom = localYmd(start);
    dateTo = localYmd(end);
    void load();
  }

  function downloadBlob(blob: Blob, name: string) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.click();
    URL.revokeObjectURL(url);
  }

  function typeForApiLoad(): 'dine_in' | 'takeout' | undefined {
    if (filterChannel === 'takeout' || filterChannel === 'delivery') return 'takeout';
    if (filterChannel === 'dine_in' || filterChannel === 'qr-order') return 'dine_in';
    return undefined;
  }

  async function exportOrders(format: 'csv' | 'pdf') {
    const b = $activeBranch;
    if (!b?.id || exportBusy) return;
    exportBusy = true;
    try {
      const ext = format === 'csv' ? 'csv' : 'pdf';
      const t = typeForApiLoad();
      const blob = await orderService.exportBlob({
        branch_id: b.id,
        from: dateFrom,
        to: dateTo,
        format,
        ...(filterStatus !== 'all' ? { status: filterStatus } : {}),
        ...(t ? { type: t } : {}),
        ...(searchQuery.trim() ? { q: searchQuery.trim() } : {}),
        ...(filterTableId !== 'all' ? { table_id: filterTableId } : {}),
      });
      downloadBlob(blob, `orders-${dateFrom}-${dateTo}.${ext}`);
    } catch (e: unknown) {
      alert(e instanceof Error ? e.message : 'Export failed');
    } finally {
      exportBusy = false;
    }
  }

  function reportConfirm() {
    showReportModal = false;
    if (reportFormat === 'print') {
      window.print();
      return;
    }
    void exportOrders(reportFormat);
  }

  let orders: ApiOrder[] = [];
  let ordersLoading = true;
  let loadError = '';
  let showOrderDrawer = false;
  let selectedOrder: ApiOrder | null = null;
  let cancelReason = '';
  let cancelBusy = false;
  let paymentBusy = false;
  let voidReason = '';
  let voidBusy = false;
  let refundReasons: Record<string, string> = {};
  /** Explicit refund amounts per tender id (blank → max refundable). */
  let refundAmounts: Record<string, string> = {};
  let refundBusy = false;
  let ordersLoadSeq = 0;
  let lastLoadedBranchId: string | null = null;

  let showPinModal = false;
  let pinModalAction: 'cancel' | 'void' | 'refund' | null = null;
  let pinPendingTender: ApiOrderTender | null = null;
  let pinError = '';
  let pinBusy = false;
  let pinShowSuccess = false;
  let showMarkWastedModal = false;
  let wasteDispositionAction: 'cancel' | 'void' | null = null;
  let pendingMarkAsWasted = false;

  $: pinModalTitle =
    pinModalAction === 'cancel'
      ? 'Cancel Order'
      : pinModalAction === 'void'
        ? 'Void Order'
        : pinModalAction === 'refund'
          ? 'Refund Payment'
          : '';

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

  $: pinSuccessMessage =
    pinModalAction === 'cancel'
      ? 'Order canceled'
      : pinModalAction === 'void'
        ? 'Order voided'
        : pinModalAction === 'refund'
          ? 'Refund recorded'
          : '';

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
      pinError = apiErr(e, pinModalAction === 'refund' ? 'refund' : 'order');
      pinBusy = false;
    }
  }

  function apiErr(e: unknown, key: 'refund' | 'order' = 'order'): string {
    // Offline PIN failures carry a server-mirroring message directly.
    if (e instanceof OfflinePinError) return e.message;
    const x = e as { body?: { errors?: Record<string, string[]> }; message?: string };
    const errs = x.body?.errors?.[key];
    if (errs?.[0]) return errs[0];
    if (e instanceof Error) return e.message;
    return 'Request failed';
  }

  function resetOrdersBranchState() {
    orders = [];
    currentPage = 1;
    loadError = '';
    showOrderDrawer = false;
    selectedOrder = null;
    cancelReason = '';
    voidReason = '';
    refundReasons = {};
    refundAmounts = {};
    closePinModal();
    closeMarkWastedModal();
  }

  async function load(seq = ordersLoadSeq) {
    const silent = getOutboxDraining() && orders.length > 0;
    if (!silent) {
      ordersLoading = true;
    }
    currentPage = 1;
    try {
      const b = $activeBranch;
      if (!b?.id) {
        if (seq !== ordersLoadSeq) return;
        loadError = 'Select a branch first.';
        return;
      }
      loadError = '';
      const t = typeForApiLoad();
      const res = await orderService.list({
        branch_id: b.id,
        from: dateFrom,
        to: dateTo,
        ...(filterStatus !== 'all' ? { status: filterStatus } : {}),
        ...(t ? { type: t } : {}),
        ...(filterTableId !== 'all' ? { table_id: filterTableId } : {}),
      });
      if (seq !== ordersLoadSeq) return;
      orders = res.data ?? [];
    } catch (e: unknown) {
      if (seq === ordersLoadSeq) loadError = e instanceof Error ? e.message : 'Failed to load orders';
    } finally {
      if (seq === ordersLoadSeq) ordersLoading = false;
    }
  }

  function channelKey(o: ApiOrder): 'dine-in' | 'takeout' | 'qr-order' {
    if (o.type === 'takeout') return 'takeout';
    if (o.source === 'qr_customer') return 'qr-order';
    return 'dine-in';
  }

  function payKey(o: ApiOrder): PayFilter {
    if (o.status === 'voided' || o.status === 'canceled') return 'voided';
    // Treat `paid_pending` (offline cash awaiting server confirmation or
    // freshly-captured online cash) as fully paid in the list filter — the
    // cashier has already collected the tender.
    if (isPaymentSettled(o.payment_status)) return 'paid';
    const ps = (o.payment_status ?? '').toLowerCase();
    if (ps === 'pending') return 'pending';
    return 'unpaid';
  }

  function matchesChannelFilter(o: ApiOrder): boolean {
    if (filterChannel === 'all') return true;
    const k = channelKey(o);
    if (filterChannel === 'takeout') return k === 'takeout';
    if (filterChannel === 'delivery') return k === 'takeout';
    if (filterChannel === 'dine_in') return k === 'dine-in';
    if (filterChannel === 'qr-order') return k === 'qr-order';
    return true;
  }

  function cmpNum(a: number, b: number): number {
    return a === b ? 0 : a < b ? -1 : 1;
  }

  function cmpStr(a: string, b: string): number {
    return a.localeCompare(b, undefined, { sensitivity: 'base' });
  }

  function sortOrders(list: ApiOrder[]): ApiOrder[] {
    const dir = sortDir === 'asc' ? 1 : -1;
    return [...list].sort((a, b) => {
      let r = 0;
      if (sortKey === 'order_number') r = cmpStr(a.order_number, b.order_number);
      else if (sortKey === 'table_label')
        r = cmpStr(a.table_label ?? '', b.table_label ?? '');
      else if (sortKey === 'total_amount')
        r = cmpNum(Number(a.total_amount), Number(b.total_amount));
      else if (sortKey === 'created_at')
        r = cmpStr(a.created_at ?? '', b.created_at ?? '');
      else if (sortKey === 'staff')
        r = cmpStr(a.created_by_name ?? '', b.created_by_name ?? '');
      return r * dir;
    });
  }

  $: filteredOrders = orders.filter((o) => {
    const q = searchQuery.trim().toLowerCase();
    const matchesSearch =
      !q ||
      o.order_number.toLowerCase().includes(q) ||
      o.id.toLowerCase().includes(q) ||
      (o.table_label ?? '').toLowerCase().includes(q) ||
      (o.created_by_name ?? '').toLowerCase().includes(q) ||
      (o.items ?? []).some((it) => it.name.toLowerCase().includes(q));
    const matchesPay = filterPay === 'all' || payKey(o) === filterPay;
    return matchesSearch && matchesChannelFilter(o) && matchesPay;
  });

  $: sortedOrders = sortOrders(filteredOrders);

  $: activeCount = filteredOrders.filter((o) =>
    ['received', 'preparing', 'ready'].includes(o.status),
  ).length;
  $: revenueSum = filteredOrders
    .filter((o) => o.status === 'served')
    .reduce((acc, o) => acc + Number(o.total_amount), 0);
  $: servedCount = filteredOrders.filter((o) => o.status === 'served').length;
  $: avgOrderValue = servedCount > 0 ? revenueSum / servedCount : 0;
  $: cancelledCount = filteredOrders.filter((o) => o.status === 'canceled').length;

  $: totalPages = Math.max(1, Math.ceil(sortedOrders.length / itemsPerPage));
  $: paginatedOrders = sortedOrders.slice(
    (currentPage - 1) * itemsPerPage,
    currentPage * itemsPerPage,
  );

  $: if (searchQuery) currentPage = 1;

  function toggleSort(col: SortCol) {
    if (sortKey === col) sortDir = sortDir === 'asc' ? 'desc' : 'asc';
    else {
      sortKey = col;
      sortDir = col === 'order_number' || col === 'table_label' || col === 'staff' ? 'asc' : 'desc';
    }
  }

  async function openOrderDetails(order: ApiOrder) {
    selectedOrder = order;
    cancelReason = '';
    voidReason = '';
    refundReasons = {};
    refundAmounts = {};
    closeMarkWastedModal();
    showOrderDrawer = true;
    confirmServed = false;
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
        // Re-read the updated order from Dexie so the refunded amounts reflect.
        const fresh = await db.orders.get(selectedOrder.id);
        if (fresh?.payload) {
          selectedOrder = fresh.payload as ApiOrder;
          orders = orders.map((o) => (o.id === selectedOrder!.id ? (fresh.payload as ApiOrder) : o));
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

  const VOIDABLE_STATUSES = ['preparing', 'ready', 'served', 'received'];

  function canVoid(order: ApiOrder): boolean {
    if (!userCan('orders.void')) return false;
    if (!VOIDABLE_STATUSES.includes(order.status)) return false;
    if (order.status === 'received' && !order.kitchen_accepted_at) return false;
    if (orderIsLocked(order)) return false;
    return true;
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
        selectedOrder = { ...selectedOrder, status: 'voided' as ApiOrder['status'] };
        orders = orders.map((o) =>
          o.id === selectedOrder!.id ? { ...o, status: 'voided' as ApiOrder['status'] } : o,
        );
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

  function statusColor(status: string) {
    if (status === 'preparing') return '#F59E0B';
    if (status === 'ready') return '#3B82F6';
    if (status === 'served') return '#10B981';
    if (status === 'canceled' || status === 'voided') return '#64748B';
    return '#E34234';
  }

  function formatWhen(iso: string | null) {
    if (!iso) return '—';
    try {
      return new Date(iso).toLocaleString();
    } catch {
      return iso;
    }
  }

  function formatTime(iso: string | null) {
    if (!iso) return '—';
    try {
      return new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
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
        selectedOrder = { ...selectedOrder, status: 'canceled' as ApiOrder['status'] };
        orders = orders.map((o) =>
          o.id === selectedOrder!.id ? { ...o, status: 'canceled' as ApiOrder['status'] } : o,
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

  async function handleCashPayment() {
    const b = $activeBranch;
    if (!selectedOrder || !b?.id) return;
    paymentBusy = true;
    try {
      // Use the same offline signal as the rest of the app: `navigator.onLine`
      // is a weak indicator (e.g. unreachable server on a live network), and
      // the previous `navigator.onLine === false`-only gate silently let the
      // cash payment fall through to `paymentService.recordCash`, which the
      // api interceptor enqueues as a placeholder without writing a local
      // payment row — so the order never showed as paid offline.
      if (isEffectiveOffline()) {
        const user = get(currentUser);
        const due = Math.max(
          0,
          Number(selectedOrder.total_amount ?? 0) - Number(selectedOrder.amount_paid ?? 0),
        );
        await recordCashOffline({
          order_uuid: selectedOrder.id,
          amount: due,
          branch_id: b.id,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
        });
        // Rehydrate from Dexie so the UI reads the full server-shaped payload
        // that `recordCashOffline` writes (amount_paid, amount_due,
        // payment_state, payments[]). Avoids drift between in-memory patches
        // and the cached row that gets mirrored on the next online pull.
        const fresh = await db.orders.get(selectedOrder.id);
        if (fresh?.payload) {
          selectedOrder = fresh.payload as ApiOrder;
          orders = orders.map((o) => (o.id === selectedOrder!.id ? (fresh.payload as ApiOrder) : o));
        } else {
          selectedOrder = {
            ...selectedOrder,
            payment_status: 'paid_pending' as ApiOrder['payment_status'],
            amount_paid: due.toFixed(2) as ApiOrder['amount_paid'],
            amount_due: '0.00' as ApiOrder['amount_due'],
          };
          orders = orders.map((o) =>
            o.id === selectedOrder!.id
              ? { ...o, payment_status: 'paid_pending' as ApiOrder['payment_status'] }
              : o,
          );
        }
      } else {
        await paymentService.recordCash({
          order_id: selectedOrder.id,
          branch_id: b.id,
          idempotency_key: crypto.randomUUID(),
        });
        selectedOrder = { ...selectedOrder, payment_status: 'paid' };
        orders = orders.map((o) =>
          o.id === selectedOrder!.id ? { ...o, payment_status: 'paid' } : o,
        );
      }
    } catch (e: unknown) {
      alert(e instanceof Error ? e.message : 'Payment failed');
    } finally {
      paymentBusy = false;
    }
  }

  /**
   * Order blocks cancel/void when net captured balance remains (numeric when possible).
   */
  function orderIsLocked(order: ApiOrder): boolean {
    return isOrderFinanciallyLocked({
      uuid: order.id,
      branch_id: order.branch_id,
      payload: order as unknown as Record<string, unknown>,
      version: 0,
      updated_at: 0,
    });
  }

  function cancelVoidLockTitle(order: ApiOrder): string {
    return (
      orderCancelVoidLockHint({
        uuid: order.id,
        branch_id: order.branch_id,
        payload: order as unknown as Record<string, unknown>,
        version: 0,
        updated_at: 0,
      }) ?? ''
    );
  }

  function moneyFmtShort(n: number): string {
    if (!Number.isFinite(n)) return $moneyDisplay.format(0);
    return $moneyDisplay.format(n);
  }

  function clearFilters() {
    searchQuery = '';
    filterStatus = 'all';
    filterChannel = 'all';
    filterPay = 'all';
    filterTableId = 'all';
    currentPage = 1;
    void load();
  }

  $: hasActiveFilters =
    !!searchQuery.trim() ||
    filterStatus !== 'all' ||
    filterChannel !== 'all' ||
    filterPay !== 'all' ||
    filterTableId !== 'all';

  async function loadTables() {
    const b = $activeBranch;
    if (!b?.id) {
      branchTables = [];
      return;
    }
    try {
      const res = await tableService.getAll(b.id);
      branchTables = res.data ?? [];
    } catch {
      branchTables = [];
    }
  }

  async function advanceOrderStatus() {
    const nextMap: Partial<Record<ApiOrderStatus, ApiOrderStatus>> = {
      received: 'preparing',
      preparing: 'ready',
      ready: 'served',
    };
    const b = $activeBranch;
    if (!selectedOrder || !b?.id) return;
    const next = nextMap[selectedOrder.status];
    if (!next) return;
    statusUpdating = true;
    try {
      const res = await orderService.updateStatus(selectedOrder.id, { status: next, branch_id: b.id });
      selectedOrder = res.data;
      await load();
    } catch (e: unknown) {
      alert(e instanceof Error ? e.message : 'Failed to update status');
    } finally {
      statusUpdating = false;
      confirmServed = false;
    }
  }

  function formatDateShort(iso: string | null) {
    if (!iso) return '—';
    try {
      return new Date(iso).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' });
    } catch {
      return iso;
    }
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

  function channelUiLabel(o: ApiOrder): string {
    const k = channelKey(o);
    if (k === 'takeout') return 'TAKEOUT';
    if (k === 'qr-order') return 'QR ORDER';
    return 'DINE-IN';
  }

  function payDisplayLabel(o: ApiOrder): string {
    const k = payKey(o);
    if (k === 'paid') return 'PAID';
    if (k === 'pending') return 'PENDING';
    if (k === 'voided') return 'VOIDED';
    return 'UNPAID';
  }

  function statusPillTheme(status: string): { bg: string; fg: string; dot: string } {
    if (status === 'received') return { bg: '#EFF6FF', fg: '#2563EB', dot: '#3B82F6' };
    if (status === 'preparing') return { bg: '#FFFBEB', fg: '#CA8A04', dot: '#F59E0B' };
    if (status === 'ready') return { bg: '#DCFCE7', fg: '#16A34A', dot: '#22C55E' };
    if (status === 'served') return { bg: '#F0EEE9', fg: '#858481', dot: '#DEDBD3' };
    return { bg: '#FEF2F2', fg: '#DC2626', dot: '#F87171' };
  }

  function elapsedSince(iso: string | null): string {
    if (!iso) return '—';
    const s = Math.floor((Date.now() - new Date(iso).getTime()) / 1000);
    const m = Math.floor(s / 60);
    return `${m}m ${String(s % 60).padStart(2, '0')}s`;
  }

  function nextActionLabel(status: string): string {
    if (status === 'received') return 'Start Preparing';
    if (status === 'preparing') return 'Mark Ready';
    if (status === 'ready') return 'Mark Served';
    return '';
  }

  function pageButtonRange(page: number, tp: number): number[] {
    const max = 7;
    if (tp <= max) return Array.from({ length: tp }, (_, i) => i + 1);
    if (page <= 4) return Array.from({ length: max }, (_, i) => i + 1);
    if (page >= tp - 3) return Array.from({ length: max }, (_, i) => tp - 6 + i);
    return Array.from({ length: max }, (_, i) => page - 3 + i);
  }

  $: todayLabel = localYmd(new Date());
  $: paginationButtons = pageButtonRange(currentPage, totalPages);

  function channelPillTheme(o: ApiOrder): { bg: string; fg: string } {
    const k = channelKey(o);
    if (k === 'takeout') return { bg: '#F5F3FF', fg: '#6366F1' };
    if (k === 'qr-order') return { bg: '#EFF6FF', fg: '#0EA5E9' };
    return { bg: '#F0FDF4', fg: '#10B981' };
  }

  function payPillTheme(o: ApiOrder): { bg: string; fg: string } {
    const k = payKey(o);
    if (k === 'paid') return { bg: '#DCFCE7', fg: '#16A34A' };
    if (k === 'pending') return { bg: '#FFFBEB', fg: '#CA8A04' };
    if (k === 'voided') return { bg: '#FEF2F2', fg: '#DC2626' };
    return { bg: '#F0EEE9', fg: '#858481' };
  }

  onMount(() => {
    const tick = () => {
      liveClock = new Date().toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
      });
    };
    tick();
    const clock = setInterval(tick, 30_000);
    const unsub = activeBranch.subscribe((branch) => {
      const nextBranchId = branch?.id ?? null;
      if (nextBranchId !== lastLoadedBranchId) {
        lastLoadedBranchId = nextBranchId;
        ordersLoadSeq += 1;
        resetOrdersBranchState();
      }
      void loadTables();
      void load(ordersLoadSeq);
    });

    // Offline sibling mutations (cash, cancel, void, status change, new order
    // from POS) should refresh this list the same way an Echo broadcast would
    // online. Without this, a POS cash tender taken offline did not propagate
    // to /orders until the next manual reload.
    const mutationUnsub = offlineMutationBus.subscribe((evt) => {
      if (!evt) return;
      const b = $activeBranch;
      if (!b?.id || evt.branch_id !== b.id) return;
      if (getOutboxDraining() && evt.origin === 'broadcast') return;
      if (
        evt.kind === 'order.create' ||
        evt.kind === 'order.transition' ||
        evt.kind === 'order.advance' ||
        evt.kind === 'order.cancel' ||
        evt.kind === 'order.void' ||
        evt.kind === 'payment.cash' ||
        evt.kind === 'payment.refund'
      ) {
        void load(ordersLoadSeq);
      }
    });

    return () => {
      clearInterval(clock);
      unsub();
      mutationUnsub();
    };
  });
</script>

<svelte:head>
  <title>Orders | DigiDining</title>
</svelte:head>

<div class="page-viewport ord-page-viewport">
  <header class="ord-topbar">
    <button type="button" class="ord-topbar-back" on:click={() => goto('/dashboard')} aria-label="Back to dashboard">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
        <path d="M19 12H5M12 19l-7-7 7-7"/>
      </svg>
    </button>
    <div class="ord-topbar-sep ord-topbar-sep--hide-sm" aria-hidden="true"></div>
    <AppBrandLogo variant="horizontal" forceWhite class="ord-topbar-logo ord-topbar-logo--wide" alt="DigiDining" />
    <AppBrandLogo variant="mark" forceWhite class="ord-topbar-logo ord-topbar-logo--mark" alt="DigiDining" />
    <div class="ord-topbar-sep ord-topbar-sep--hide-sm" aria-hidden="true"></div>
    <div class="ord-topbar-title-cluster">
      <div class="ord-topbar-icon-wrap">
        <span style="color: #818cf8"><AppStrokeIcon name="clipboard-list" size={14} strokeWidth={2} /></span>
      </div>
      <div class="ord-topbar-title-text">
        <span class="ord-topbar-page-name">All Orders</span>
        <span class="ord-topbar-tagline">History &amp; management</span>
      </div>
    </div>
    <div class="ord-topbar-spacer ord-topbar-spacer--hide-sm" aria-hidden="true"></div>
    <div class="ord-topbar-actions">
      <SyncActivityPill className="ord-sync-pill" title="View sync activity" />
      <span class="ord-clock ord-clock--topbar">{liveClock}</span>
      <div class="ord-topbar-sep ord-topbar-sep--hide-sm ord-topbar-sep--in-actions" aria-hidden="true"></div>
      <a href="/table-orders" class="ord-table-view ord-table-view--topbar">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M20 10V5a2 2 0 00-2-2H6a2 2 0 00-2 2v5M2 12h20M4 12v8M20 12v8M7 12v8M17 12v8"/>
        </svg>
        <span class="ord-hide-xs">Table View</span>
      </a>
    </div>
  </header>

  <div class="page-scroll-area">
    <div class="page-canvas ord-page">
      <header class="ord-sticky-head">
        <div class="ord-page-head">
          <div class="ord-title-block">
            <span class="ord-kicker">Operations</span>
            <h1 class="ord-title">All Orders</h1>
            <p class="ord-sub">
              {filteredOrders.length} orders{#if hasActiveFilters} · filtered{/if} · {todayLabel}
            </p>
          </div>
          <div class="ord-report-actions">
            <button type="button" class="ord-report-btn" on:click={() => window.print()}>
              <AppStrokeIcon name="printer" size={14} strokeWidth={2} />
              Print
            </button>
            <button
              type="button"
              class="ord-report-btn"
              disabled={exportBusy || ordersLoading}
              on:click={() => exportOrders('csv')}
            >
              <AppStrokeIcon name="receipt" size={14} strokeWidth={2} />
              Export CSV
            </button>
            <button type="button" class="ord-report-btn ord-report-btn--primary" on:click={() => (showReportModal = true)}>
              <AppStrokeIcon name="clipboard-list" size={14} strokeWidth={2} />
              Generate Report
            </button>
          </div>
        </div>
      </header>

      <div class="ord-stats-desktop">
        {#each [
          { label: 'TOTAL ORDERS', val: String(filteredOrders.length), color: '#6366F1', name: 'clipboard-list' as const },
          { label: 'ACTIVE', val: String(activeCount), color: '#E34234', name: 'clock' as const },
          { label: 'SERVED', val: String(servedCount), color: '#16A34A', name: 'check' as const },
          { label: 'CANCELLED', val: String(cancelledCount), color: '#DC2626', name: 'warning' as const },
          { label: 'REVENUE', val: moneyFmtShort(revenueSum), color: '#E34234', name: 'currency' as const },
          { label: 'AVG ORDER', val: moneyFmtShort(avgOrderValue), color: '#0EA5E9', name: 'chart-bar' as const },
        ] as s}
          <div class="ord-stat-card">
            <div class="ord-stat-ic" style="background: {s.color}18; color: {s.color}">
              <AppStrokeIcon name={s.name} size={15} strokeWidth={2} />
            </div>
            <div>
              <div class="ord-stat-val">{s.val}</div>
              <div class="ord-stat-lbl">{s.label}</div>
            </div>
          </div>
        {/each}
      </div>

      <div class="ord-stats-mobile">
        {#each [
          { label: 'Total', val: String(filteredOrders.length), color: '#6366F1' },
          { label: 'Active', val: String(activeCount), color: '#E34234' },
          { label: 'Revenue', val: moneyFmtShort(revenueSum), color: '#16A34A' },
        ] as m}
          <div class="ord-stat-mini">
            <div class="ord-stat-mini-val" style="color: {m.color}">{m.val}</div>
            <div class="ord-stat-mini-lbl">{m.label}</div>
          </div>
        {/each}
      </div>

      <div class="ord-filter-card">
        <div class="ord-filter-row">
          <div class="ord-search">
            <AppStrokeIcon name="search" size={14} strokeWidth={2.25} />
            <input type="search" placeholder="Search order#, table, item, staff…" bind:value={searchQuery} />
            {#if searchQuery}
              <button type="button" class="ord-search-clear" on:click={() => (searchQuery = '')} aria-label="Clear search"
                >×</button
              >
            {/if}
          </div>
          <div class="ord-date-range">
            <AppStrokeIcon name="clock" size={13} strokeWidth={2} />
            <input type="date" bind:value={dateFrom} />
            <span class="ord-dash">–</span>
            <input type="date" bind:value={dateTo} />
            <button type="button" class="ord-apply-dates" on:click={() => load()}>Apply</button>
          </div>
          <div class="ord-presets">
            <button type="button" on:click={presetToday}>Today</button>
            <button type="button" on:click={presetYesterday}>Yesterday</button>
            <button type="button" on:click={presetThisWeek}>Week</button>
            <button type="button" on:click={presetThisMonth}>Month</button>
          </div>
          {#if hasActiveFilters}
            <button type="button" class="ord-clear-filters" on:click={clearFilters}>
              <AppStrokeIcon name="close" size={12} strokeWidth={2.5} />
              Clear
            </button>
          {/if}
        </div>

        <div class="ord-filter-row ord-filter-row--wrap">
          <div class="ord-chips">
            {#each [['all', 'All'], ['received', 'New'], ['preparing', 'Cooking'], ['ready', 'Ready'], ['served', 'Served'], ['canceled', 'Cancelled']] as [val, lbl]}
              <button
                type="button"
                class="ord-chip"
                class:ord-chip--active={filterStatus === val}
                on:click={() => {
                  filterStatus = val as typeof filterStatus;
                  void load();
                }}
              >
                {lbl}
              </button>
            {/each}
          </div>

          <select
            class="ord-select"
            bind:value={filterChannel}
            on:change={() => {
              currentPage = 1;
              void load();
            }}
          >
            <option value="all">All Channels</option>
            <option value="dine_in">Dine-in</option>
            <option value="takeout">Takeout</option>
            <option value="delivery">Delivery</option>
            <option value="qr-order">QR Order</option>
          </select>

          <select class="ord-select" bind:value={filterTableId} on:change={() => void load()}>
            <option value="all">All Tables</option>
            {#each branchTables as t}
              <option value={t.id}>{t.name}</option>
            {/each}
          </select>

          <select class="ord-select" bind:value={filterPay}>
            <option value="all">All Payments</option>
            <option value="paid">Paid</option>
            <option value="pending">Pending</option>
            <option value="unpaid">Unpaid</option>
            <option value="voided">Voided</option>
          </select>
        </div>

        {#if hasActiveFilters}
          <div class="ord-active-tags">
            <span class="ord-tags-label">Active filters:</span>
            {#if filterStatus !== 'all'}
              <span class="ord-tag ord-tag--brand">Status: {filterStatus}</span>
            {/if}
            {#if filterChannel !== 'all'}
              <span class="ord-tag ord-tag--vio">Channel: {filterChannel}</span>
            {/if}
            {#if filterTableId !== 'all'}
              <span class="ord-tag ord-tag--blue"
                >Table: {branchTables.find((x) => x.id === filterTableId)?.name ?? filterTableId}</span
              >
            {/if}
            {#if filterPay !== 'all'}
              <span class="ord-tag ord-tag--amber">Payment: {filterPay}</span>
            {/if}
            {#if searchQuery.trim()}
              <span class="ord-tag">"{searchQuery.trim()}"</span>
            {/if}
          </div>
        {/if}
      </div>

      {#if loadError}
        <p class="load-err">{loadError}</p>
      {/if}

      {#if ordersLoading}
        <div class="ord-table-wrap">
          <div class="ord-loading">
            {#each { length: 8 } as _}
              <div class="ord-sk-row"><div class="ord-sk"></div><div class="ord-sk ord-sk--sm"></div></div>
            {/each}
          </div>
        </div>
      {:else if filteredOrders.length === 0}
        <div class="ord-empty">
          <AppStrokeIcon name="search" size={28} strokeWidth={1.5} />
          <p>No orders match your filters.</p>
          {#if hasActiveFilters}
            <button type="button" class="ord-empty-clear" on:click={clearFilters}>Clear filters</button>
          {/if}
        </div>
      {:else}
        <div class="ord-table-wrap ord-table-desktop">
          <div class="ord-table-scroll">
            <table class="ord-table">
              <thead>
                <tr>
                  <th class="ord-th-padl" on:click={() => toggleSort('order_number')}>
                    <span class="ord-th-inner"
                      >ORDER <span class="ord-sort">{sortKey === 'order_number' ? (sortDir === 'asc' ? '↑' : '↓') : '↕'}</span></span
                    >
                  </th>
                  <th on:click={() => toggleSort('table_label')}>
                    <span class="ord-th-inner"
                      >TABLE <span class="ord-sort">{sortKey === 'table_label' ? (sortDir === 'asc' ? '↑' : '↓') : '↕'}</span></span
                    >
                  </th>
                  <th class="col-zone">ZONE</th>
                  <th class="col-channel">CHANNEL</th>
                  <th>STATUS</th>
                  <th class="col-items">ITEMS</th>
                  <th class="col-guests">GUESTS</th>
                  <th on:click={() => toggleSort('total_amount')}>
                    <span class="ord-th-inner"
                      >TOTAL <span class="ord-sort">{sortKey === 'total_amount' ? (sortDir === 'asc' ? '↑' : '↓') : '↕'}</span></span
                    >
                  </th>
                  <th>PAYMENT</th>
                  <th class="col-time" on:click={() => toggleSort('created_at')}>
                    <span class="ord-th-inner"
                      >TIME <span class="ord-sort">{sortKey === 'created_at' ? (sortDir === 'asc' ? '↑' : '↓') : '↕'}</span></span
                    >
                  </th>
                  <th class="ord-th-padr" on:click={() => toggleSort('staff')}>
                    <span class="ord-th-inner"
                      >STAFF <span class="ord-sort">{sortKey === 'staff' ? (sortDir === 'asc' ? '↑' : '↓') : '↕'}</span></span
                    >
                  </th>
                </tr>
              </thead>
              <tbody>
                {#each paginatedOrders as order (order.id)}
                  {@const st = statusPillTheme(order.status)}
                  {@const ch = channelPillTheme(order)}
                  {@const py = payPillTheme(order)}
                  <tr
                    class:ord-row-sel={selectedOrder?.id === order.id}
                    on:click={() => openOrderDetails(order)}
                    on:keydown={(e) => e.key === 'Enter' && openOrderDetails(order)}
                    role="button"
                    tabindex="0"
                  >
                    <td class="ord-th-padl">
                      <span class="ord-num">#{order.order_number}</span>
                      {#if order.note}
                        <span class="ord-note-ic" title={order.note} aria-label="Has note">
                          <AppStrokeIcon name="warning" size={12} strokeWidth={2.25} />
                        </span>
                      {/if}
                    </td>
                    <td>{order.table_label ?? '—'}</td>
                    <td class="col-zone"><span class="ord-muted">—</span></td>
                    <td class="col-channel">
                      <span class="ord-pill" style="background:{ch.bg};color:{ch.fg}">{channelUiLabel(order)}</span>
                    </td>
                    <td>
                      <span class="ord-pill ord-pill--dot" style="background:{st.bg};color:{st.fg}">
                        <span class="ord-dot" style="background:{st.dot}"></span>
                        {statusDisplayLabel(order.status)}
                      </span>
                    </td>
                    <td class="col-items">
                      <span class="ord-items-preview"
                        >{(order.items ?? []).map((i) => `${i.quantity}× ${i.name}`).join(', ')}</span
                      >
                    </td>
                    <td class="col-guests"><span class="ord-muted">—</span></td>
                    <td class="ord-total-cell">{$moneyDisplay.format(order.total_amount)}</td>
                    <td>
                      <span class="ord-pill" style="background:{py.bg};color:{py.fg}">{payDisplayLabel(order)}</span>
                    </td>
                    <td class="col-time">
                      <div class="ord-time-stack">
                        <span>{formatTime(order.created_at)}</span>
                        <span class="ord-muted-sm">{formatDateShort(order.created_at)}</span>
                      </div>
                    </td>
                    <td class="ord-th-padr ord-staff">{order.created_by_name ?? '—'}</td>
                  </tr>
                {/each}
              </tbody>
            </table>
          </div>

          {#if totalPages > 1}
            <div class="ord-pager">
              <span class="ord-pager-info">
                {(currentPage - 1) * itemsPerPage + 1}–{Math.min(currentPage * itemsPerPage, sortedOrders.length)} of {sortedOrders.length}
              </span>
              <div class="ord-pager-btns">
                <button type="button" disabled={currentPage === 1} on:click|stopPropagation={() => currentPage--}
                  >‹</button
                >
                {#each paginationButtons as p}
                  <button
                    type="button"
                    class:ord-pager-active={p === currentPage}
                    on:click|stopPropagation={() => (currentPage = p)}>{p}</button
                  >
                {/each}
                <button
                  type="button"
                  disabled={currentPage === totalPages}
                  on:click|stopPropagation={() => currentPage++}>›</button
                >
              </div>
              <div class="ord-pager-rows">
                <span>Rows</span>
                <select
                  value={itemsPerPage}
                  on:change={(e) => {
                    itemsPerPage = Number(e.currentTarget.value);
                    currentPage = 1;
                  }}
                >
                  <option value={12}>12</option>
                  <option value={15}>15</option>
                  <option value={25}>25</option>
                  <option value={50}>50</option>
                </select>
              </div>
            </div>
          {/if}
        </div>

        <div class="ord-mobile-cards">
          {#each paginatedOrders as order (order.id)}
            {@const mSt = statusPillTheme(order.status)}
            {@const mCh = channelPillTheme(order)}
            <button
              type="button"
              class="ord-m-card"
              class:ord-m-card--sel={selectedOrder?.id === order.id}
              on:click={() => openOrderDetails(order)}
            >
              <div class="ord-m-top">
                <div>
                  <div class="ord-m-num-row">
                    <span class="ord-num">#{order.order_number}</span>
                    <span class="ord-pill ord-pill--dot" style="background:{mSt.bg};color:{mSt.fg}">
                      <span class="ord-dot" style="background:{mSt.dot}"></span>
                      {statusDisplayLabel(order.status)}
                    </span>
                  </div>
                  <div class="ord-muted-sm">
                    {order.table_label ?? '—'} · {formatTime(order.created_at)}
                  </div>
                </div>
                <div class="ord-m-right">
                  <div class="ord-m-amt">{$moneyDisplay.format(order.total_amount)}</div>
                  <span class="ord-pill" style="background:{mCh.bg};color:{mCh.fg}">{channelUiLabel(order)}</span>
                </div>
              </div>
              <div class="ord-m-items">
                {#each (order.items ?? []).slice(0, 3) as item}
                  <span>{item.quantity}× {item.name}</span>
                {/each}
                {#if (order.items?.length ?? 0) > 3}
                  <span class="ord-m-more">+{(order.items?.length ?? 0) - 3} more</span>
                {/if}
              </div>
            </button>
          {/each}
          {#if totalPages > 1}
            <div class="ord-m-pager">
              <button type="button" disabled={currentPage === 1} on:click={() => currentPage--}>← Prev</button>
              <span>{currentPage} / {totalPages}</span>
              <button type="button" disabled={currentPage === totalPages} on:click={() => currentPage++}
                >Next →</button
              >
            </div>
          {/if}
        </div>
      {/if}
    </div>
  </div>
</div>

{#if showOrderDrawer && selectedOrder}
  {@const dp = statusPillTheme(selectedOrder.status)}
  {@const cp = channelPillTheme(selectedOrder)}
  {@const pp = payPillTheme(selectedOrder)}
  <div
    class="ord-drawer-overlay"
    transition:fade
    role="presentation"
    on:click={() => (showOrderDrawer = false)}
  ></div>
  <div class="ord-drawer-panel" transition:fly={{ x: 420, duration: 220 }} aria-modal="true" role="dialog">
    <div class="ord-drawer-sheet">
      <header class="ord-drawer-head">
        <div>
          <h2 class="ord-drawer-title">Order #{selectedOrder.order_number}</h2>
          <div class="ord-drawer-badges">
            <span class="ord-pill ord-pill--dot" style="background:{dp.bg};color:{dp.fg}">
              <span class="ord-dot" style="background:{dp.dot}"></span>
              {statusDisplayLabel(selectedOrder.status)}
            </span>
            <span class="ord-pill" style="background:{cp.bg};color:{cp.fg}">{channelUiLabel(selectedOrder)}</span>
            <span class="ord-pill" style="background:{pp.bg};color:{pp.fg}">{payDisplayLabel(selectedOrder)}</span>
          </div>
        </div>
        <button type="button" class="ord-drawer-close" aria-label="Close" on:click={() => (showOrderDrawer = false)}>
          <AppStrokeIcon name="close" size={22} strokeWidth={2.25} />
        </button>
      </header>

      <div class="ord-drawer-scroll">
        <div class="ord-drawer-meta">
          {#each [
            { l: 'TABLE', v: selectedOrder.table_label ?? '—' },
            { l: 'ZONE', v: '—' },
            { l: 'CHANNEL', v: channelUiLabel(selectedOrder) },
            { l: 'GUESTS', v: '—' },
            { l: 'PLACED AT', v: formatTime(selectedOrder.created_at) },
            { l: 'DATE', v: formatDateShort(selectedOrder.created_at) },
            { l: 'STAFF', v: selectedOrder.created_by_name ?? '—' },
            { l: 'PAYMENT', v: payDisplayLabel(selectedOrder) },
          ] as row}
            <div>
              <div class="ord-meta-lbl">{row.l}</div>
              <div class="ord-meta-val">{row.v}</div>
            </div>
          {/each}
        </div>

        <p class="ord-draw-section-title">Order Items</p>
        <div class="ord-item-cards">
          {#each selectedOrder.items as item (item.id)}
            <div class="ord-item-line">
              <div class="ord-item-qty">{item.quantity}×</div>
              <div class="ord-item-body">
                <div class="ord-item-title">{item.name}</div>
                {#if item.modifiers?.length}
                  <div class="ord-item-mods">{item.modifiers.map((m) => m.name).join(', ')}</div>
                {/if}
                {#if item.note}
                  <div class="ord-item-line-note">"{item.note}"</div>
                {/if}
              </div>
              <div class="ord-item-line-price">{$moneyDisplay.format(item.line_total)}</div>
            </div>
          {/each}
        </div>

        {#if selectedOrder.note && selectedOrder.note.trim()}
          <div class="ord-order-note-banner">
            <AppStrokeIcon name="warning" size={14} strokeWidth={2} />
            <span>{selectedOrder.note}</span>
          </div>
        {/if}

        <div class="ord-totals-block">
          <div class="ord-totals-row">
            <span>Subtotal</span><span>{$moneyDisplay.format(selectedOrder.subtotal)}</span>
          </div>
          {#if selectedOrder.taxes && selectedOrder.taxes.length > 0}
            {#each selectedOrder.taxes as t (t.name)}
              <div class="ord-totals-row">
                <span>{t.name}</span><span>{$moneyDisplay.format(t.amount)}</span>
              </div>
            {/each}
          {:else if Number(selectedOrder.tax_amount) > 0}
            <div class="ord-totals-row">
              <span>Tax</span><span>{$moneyDisplay.format(selectedOrder.tax_amount)}</span>
            </div>
          {/if}
          {#if Number(selectedOrder.discount_amount) > 0}
            <div class="ord-totals-row ord-totals-row--discount">
              <span>Discount</span><span>-{$moneyDisplay.format(selectedOrder.discount_amount)}</span>
            </div>
          {/if}
          <div class="ord-totals-divider"></div>
          <div class="ord-totals-grand">
            <span>Total</span><span>{$moneyDisplay.format(selectedOrder.total_amount)}</span>
          </div>
        </div>

        <p class="ord-draw-detail">Created {formatWhen(selectedOrder.created_at)}</p>
        {#if selectedOrder.kitchen_accepted_at}
          <p class="ord-draw-detail">Kitchen {formatWhen(selectedOrder.kitchen_accepted_at)}</p>
        {/if}

        {#if selectedOrder.payments?.length}
          <OrderPaymentsRefunds
            payments={selectedOrder.payments}
            bind:refundAmounts
            bind:refundReasons
            refundBusy={refundBusy}
            idNamespace="orders-drawer"
            noRefundPermissionHint="Refund permission is required to issue refunds before voiding."
            on:refund={(e) => openPinModal('refund', e.detail)}
          />
        {/if}

        {#if !isPaymentSettled(selectedOrder.payment_status) && !['canceled', 'voided'].includes(selectedOrder.status)}
          <button
            type="button"
            class="btn-pay-cash"
            disabled={paymentBusy}
            on:click={handleCashPayment}
          >
            {#if paymentBusy}
              Processing…
            {:else}
              <span class="pay-row"><AppStrokeIcon name="banknotes" size={18} strokeWidth={2} /> Record Cash Payment</span>
            {/if}
          </button>
        {/if}

        {#if selectedOrder.status === 'received' && !selectedOrder.kitchen_accepted_at}
          {#if !orderIsLocked(selectedOrder)}
            <div class="cancel-box" transition:slide>
              <label class="section-label" for="cancel-r">Cancel order</label>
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
            <p class="ord-draw-detail cancel-unavail-hint" title={cancelVoidLockTitle(selectedOrder)}>
              Cancel unavailable — full refund required first.
            </p>
          {/if}
        {/if}

        {#if canVoid(selectedOrder)}
          <div class="cancel-box void-box" transition:slide>
            {#if isPaymentSettled(selectedOrder.payment_status)}
              <p class="void-prereq" title={cancelVoidLockTitle(selectedOrder)}>
                This order was paid. Refund each payment above before voiding (required by policy).
              </p>
            {/if}
            <label class="section-label" for="void-r">Void order <span class="void-tag">Manager</span></label>
            <textarea
              id="void-r"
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
      </div>

      <footer class="ord-drawer-ft">
        {#if selectedOrder.status === 'canceled'}
          <div class="ord-ft-msg ord-ft-msg--bad">This order was canceled.</div>
        {:else if selectedOrder.status === 'voided'}
          <div class="ord-ft-msg ord-ft-msg--bad">This order was voided.</div>
        {:else if selectedOrder.status === 'served'}
          <div class="ord-ft-row">
            <button type="button" class="ord-ft-secondary" on:click={() => window.print()}>Reprint</button>
            <button type="button" class="ord-ft-success" disabled>Served</button>
          </div>
        {:else}
          {#if !confirmServed}
            <button
              type="button"
              class="ord-ft-primary"
              disabled={statusUpdating || !nextActionLabel(selectedOrder.status)}
              on:click={() => {
                const o = selectedOrder;
                if (!o) return;
                if (o.status === 'ready') confirmServed = true;
                else void advanceOrderStatus();
              }}
            >
              <span>{nextActionLabel(selectedOrder.status)}</span>
              <span class="ord-ft-elapsed">{elapsedSince(selectedOrder.created_at)}</span>
            </button>
          {:else}
            <div class="ord-ft-confirm">
              <p>Mark order as served?</p>
              <div class="ord-ft-row">
                <button type="button" class="ord-ft-secondary" on:click={() => (confirmServed = false)}>Cancel</button>
                <button type="button" class="ord-ft-danger" disabled={statusUpdating} on:click={() => void advanceOrderStatus()}
                  >Yes, Served</button
                >
              </div>
            </div>
          {/if}
        {/if}
      </footer>
    </div>
  </div>
{/if}

{#if showReportModal}
  <div class="ord-report-backdrop" transition:fade>
    <div
      class="ord-modal-overlay"
      on:click={() => (showReportModal = false)}
      on:keydown={(e) => e.key === 'Escape' && (showReportModal = false)}
      role="presentation"
    ></div>
    <div class="ord-modal" transition:fly={{ y: 12, duration: 180 }} role="document">
    <div class="ord-modal-head">
      <div>
        <div class="ord-modal-kicker">Export</div>
        <h3 class="ord-modal-title">Generate Report</h3>
      </div>
      <button type="button" class="ord-drawer-close" aria-label="Close" on:click={() => (showReportModal = false)}
        >×</button
      >
    </div>
    <div class="ord-modal-body">
      <p class="ord-modal-section-label">Format</p>
      <div class="ord-modal-formats">
        <button
          type="button"
          class:ord-fmt-on={reportFormat === 'csv'}
          on:click={() => (reportFormat = 'csv')}>CSV Export</button
        >
        <button
          type="button"
          class:ord-fmt-on={reportFormat === 'pdf'}
          on:click={() => (reportFormat = 'pdf')}>PDF</button
        >
        <button
          type="button"
          class:ord-fmt-on={reportFormat === 'print'}
          on:click={() => (reportFormat = 'print')}>Print</button
        >
      </div>
      <p class="ord-modal-hint">
        Uses branch export for CSV/PDF with your current date range and server filters (status, table, channel type).
      </p>
    </div>
    <div class="ord-modal-actions">
      <button type="button" class="ord-ft-secondary" on:click={() => (showReportModal = false)}>Cancel</button>
      <button
        type="button"
        class="ord-report-btn ord-report-btn--primary"
        disabled={exportBusy}
        on:click={reportConfirm}>Export</button
      >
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

<style>
  :global(.page-scroll-area) > .page-canvas.ord-page {
    max-width: min(1400px, 100%);
  }

  /* No gap between slate topbar and sticky operations header (override pages.css scroll padding). */
  :global(.ord-page-viewport > .page-scroll-area) {
    padding-top: 0;
  }

  @media (max-width: 768px) {
    :global(.ord-page-viewport > .page-scroll-area) {
      padding-top: 0;
    }
  }

  .ord-page {
    width: 100%;
    padding-bottom: 48px;
  }

  /* ── Slate topbar (aligned with /table-orders .page-header responsiveness) ── */
  .ord-topbar {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 10px;
    row-gap: 8px;
    min-height: 56px;
    padding: max(0px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left));
    box-sizing: border-box;
    background: var(--color-nav-slate);
    z-index: 100;
  }

  .ord-topbar-back {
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

  .ord-topbar-back:hover {
    background: rgba(255, 255, 255, 0.14);
  }

  .ord-topbar-sep {
    flex-shrink: 0;
    width: 1px;
    height: 18px;
    background: rgba(255, 255, 255, 0.12);
    align-self: center;
  }

  .ord-topbar-sep--in-actions {
    height: 22px;
  }

  .ord-topbar :global(.ord-topbar-logo) {
    flex-shrink: 0;
    display: block;
  }

  .ord-topbar :global(.ord-topbar-logo--wide) {
    height: 22px;
    width: auto;
  }

  .ord-topbar :global(.ord-topbar-logo--mark) {
    height: 28px;
    width: auto;
    display: none;
  }

  .ord-topbar-title-cluster {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1 1 auto;
    min-width: 0;
  }

  .ord-topbar-title-text {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 1px;
    min-width: 0;
  }

  .ord-topbar-icon-wrap {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border-radius: 8px;
    background: rgba(99, 102, 241, 0.18);
    display: flex;
    align-items: center;
    justify-content: center;
  }

  .ord-topbar-page-name {
    font-size: 13px;
    font-weight: 900;
    color: #fff;
    letter-spacing: -0.01em;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 52vw;
  }

  .ord-topbar-tagline {
    font-size: 11px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.35);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 70vw;
  }

  .ord-topbar-spacer {
    flex: 1;
    min-width: 8px;
  }

  .ord-topbar-spacer--hide-sm {
    display: block;
  }

  .ord-topbar-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    margin-left: auto;
    flex-wrap: nowrap;
  }

  .ord-topbar-actions :global(.ord-sync-pill) {
    flex-shrink: 0;
  }

  .ord-clock--topbar {
    font-size: 12px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.45);
    white-space: nowrap;
    flex-shrink: 0;
    font-variant-numeric: tabular-nums;
  }

  .ord-table-view--topbar {
    flex-shrink: 0;
    transition: transform 0.15s ease, box-shadow 0.15s ease;
    touch-action: manipulation;
    min-height: 36px;
    box-sizing: border-box;
  }

  .ord-table-view--topbar:hover {
    transform: translateY(-1px);
    box-shadow: 0 6px 16px rgba(227, 66, 52, 0.4);
  }

  .ord-hide-xs {
    display: inline;
  }

  /* Tablet */
  @media (max-width: 1024px) {
    .ord-topbar {
      padding-left: max(12px, env(safe-area-inset-left));
      padding-right: max(12px, env(safe-area-inset-right));
      gap: 6px 8px;
    }

    .ord-topbar :global(.ord-topbar-logo--wide) {
      height: 20px;
    }

    .ord-topbar-page-name {
      font-size: 12px;
      max-width: 38vw;
    }

    .ord-topbar-tagline {
      font-size: 10px;
    }

    .ord-topbar-actions {
      gap: 6px;
    }
  }

  /* Narrow tablet: mark logo, hide decorative chrome */
  @media (max-width: 900px) and (min-width: 641px) {
    .ord-topbar-sep--hide-sm {
      display: none;
    }

    .ord-topbar-spacer--hide-sm {
      display: none;
    }

    .ord-topbar :global(.ord-topbar-logo--wide) {
      display: none;
    }

    .ord-topbar :global(.ord-topbar-logo--mark) {
      display: block;
      height: 26px;
    }

    .ord-topbar-title-cluster {
      flex: 1 1 min(0, 200px);
    }

    .ord-topbar-tagline {
      display: none;
    }

    .ord-topbar-page-name {
      max-width: none;
    }

    .ord-topbar-icon-wrap {
      width: 26px;
      height: 26px;
    }

    .ord-topbar-icon-wrap :global(svg) {
      width: 13px;
      height: 13px;
    }
  }

  /* Mobile: compact bar — time only in actions (matches table-orders) */
  @media (max-width: 640px) {
    .ord-topbar {
      flex-flow: nowrap;
      align-items: center;
      gap: 10px;
      row-gap: 0;
      padding: max(8px, env(safe-area-inset-top)) max(12px, env(safe-area-inset-right)) 10px max(12px, env(safe-area-inset-left));
      min-height: 52px;
    }

    .ord-topbar :global(.ord-topbar-logo--wide),
    .ord-topbar :global(.ord-topbar-logo--mark) {
      display: none !important;
    }

    .ord-topbar-sep,
    .ord-topbar-sep--hide-sm,
    .ord-topbar-sep--in-actions {
      display: none !important;
    }

    .ord-topbar-spacer,
    .ord-topbar-spacer--hide-sm {
      display: none !important;
    }

    .ord-topbar-icon-wrap {
      display: flex !important;
      width: 30px;
      height: 30px;
      border-radius: 9px;
      flex-shrink: 0;
    }

    .ord-topbar-icon-wrap :global(svg) {
      width: 14px;
      height: 14px;
    }

    .ord-topbar-actions :global(.ord-sync-pill),
    .ord-table-view--topbar {
      display: none !important;
    }

    .ord-topbar-title-cluster {
      flex: 1 1 auto;
      min-width: 0;
      align-items: center;
      gap: 8px;
    }

    .ord-topbar-title-text {
      gap: 2px;
    }

    .ord-topbar-page-name {
      font-size: 17px;
      font-weight: 900;
      letter-spacing: -0.02em;
      line-height: 1.2;
      max-width: 100%;
    }

    .ord-topbar-tagline {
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

    .ord-topbar-actions {
      flex-shrink: 0;
      margin-left: auto;
      flex-basis: auto;
      padding-top: 0;
      gap: 0;
    }

    .ord-clock--topbar {
      display: block !important;
      font-size: 13px;
      font-weight: 600;
      color: rgba(255, 255, 255, 0.5);
      padding-top: 2px;
    }

    .ord-topbar-back {
      width: 40px;
      height: 40px;
      border-radius: 12px;
    }
  }

  .ord-sticky-head {
    position: sticky;
    top: 0;
    z-index: 40;
    background: var(--color-canvas-bone);
    margin: 0 0 12px;
    padding: 12px 0 14px;
    border-bottom: 1px solid var(--color-stroke-sand);
  }

  .ord-sticky-head .ord-page-head {
    margin-bottom: 0;
  }

  .ord-page-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 16px;
  }

  .ord-kicker {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.2em;
    color: var(--color-brand-persimmon);
    margin-bottom: 4px;
    display: block;
  }

  .ord-title {
    margin: 0;
    font-size: 24px;
    font-weight: 900;
    letter-spacing: -0.03em;
    color: var(--color-text-ink);
    line-height: 1;
  }

  .ord-sub {
    margin: 4px 0 0;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .ord-report-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  .ord-clock {
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .ord-report-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 14px;
    border-radius: 11px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-size: 11px;
    font-weight: 800;
    color: var(--color-text-ink);
    cursor: pointer;
    font-family: inherit;
  }

  .ord-report-btn:hover:not(:disabled) {
    background: #f0eee9;
  }

  .ord-report-btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .ord-report-btn--primary {
    background: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
    color: #fff;
    box-shadow: 0 4px 12px rgba(227, 66, 52, 0.25);
  }

  .ord-report-btn--primary :global(svg) {
    color: #fff;
  }

  .ord-table-view {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 14px;
    border-radius: 10px;
    background: var(--color-brand-persimmon);
    color: #fff;
    font-size: 11px;
    font-weight: 900;
    text-decoration: none;
    box-shadow: 0 4px 12px rgba(227, 66, 52, 0.3);
  }

  .ord-stats-desktop {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 12px;
  }

  .ord-stat-card {
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    padding: 10px 14px;
    flex: 1 1 auto;
    min-width: 110px;
    box-shadow: 0 2px 8px rgba(26, 26, 26, 0.03);
  }

  .ord-stat-ic {
    width: 32px;
    height: 32px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  .ord-stat-val {
    font-size: 16px;
    font-weight: 900;
    color: var(--color-text-ink);
    line-height: 1;
    letter-spacing: -0.02em;
  }

  .ord-stat-lbl {
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble);
    margin-top: 2px;
  }

  .ord-stats-mobile {
    display: none;
    gap: 8px;
    margin-bottom: 10px;
    overflow-x: auto;
    padding-bottom: 4px;
  }

  .ord-stat-mini {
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

  .ord-stat-mini-val {
    font-size: 17px;
    font-weight: 900;
  }

  .ord-stat-mini-lbl {
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    margin-top: 2px;
  }

  .ord-filter-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 18px;
    padding: 14px 16px;
    margin-bottom: 12px;
    box-shadow: 0 2px 8px rgba(26, 26, 26, 0.03);
  }

  .ord-filter-row {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 10px;
    align-items: center;
  }

  .ord-filter-row--wrap {
    margin-bottom: 0;
    align-items: center;
  }

  .ord-search {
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
  }

  .ord-search input {
    border: none;
    outline: none;
    background: transparent;
    font-size: 13px;
    font-weight: 600;
    width: 100%;
    font-family: inherit;
    color: var(--color-text-ink);
  }

  .ord-search-clear {
    background: none;
    border: none;
    cursor: pointer;
    color: var(--color-text-pebble);
    font-size: 16px;
    flex-shrink: 0;
  }

  .ord-date-range {
    display: flex;
    align-items: center;
    gap: 6px;
    background: #f0eee9;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 0 10px;
    height: 38px;
    flex-shrink: 0;
  }

  .ord-date-range input[type='date'] {
    border: none;
    outline: none;
    background: transparent;
    font-size: 12px;
    font-weight: 600;
    font-family: inherit;
    width: 110px;
    color: var(--color-text-ink);
  }

  .ord-dash {
    font-size: 11px;
    color: var(--color-text-pebble);
  }

  .ord-apply-dates {
    margin-left: 4px;
    padding: 4px 10px;
    border-radius: 8px;
    border: none;
    background: var(--color-brand-persimmon);
    color: #fff;
    font-weight: 800;
    font-size: 11px;
    cursor: pointer;
    font-family: inherit;
  }

  .ord-presets {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  .ord-presets button {
    padding: 8px 12px;
    border-radius: var(--radius-bento-sm);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    font-weight: 800;
    font-size: var(--text-xs);
    cursor: pointer;
    font-family: inherit;
  }

  .ord-clear-filters {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 0 12px;
    height: 38px;
    border-radius: 12px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    font-size: 11px;
    font-weight: 800;
    color: var(--color-text-pebble);
    cursor: pointer;
    font-family: inherit;
  }

  .ord-chips {
    display: flex;
    gap: 4px;
    flex-wrap: wrap;
  }

  .ord-chip {
    padding: 5px 12px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: #e8e5df;
    color: var(--color-text-pebble);
    font-size: 10px;
    font-weight: 900;
    cursor: pointer;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    font-family: inherit;
  }

  .ord-chip--active {
    background: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
    color: #fff;
  }

  .ord-select {
    appearance: none;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 0 32px 0 12px;
    height: 38px;
    font-size: 12px;
    font-weight: 700;
    font-family: inherit;
    color: var(--color-text-ink);
    cursor: pointer;
    min-width: 120px;
    background-image: url("data:image/svg+xml,%3Csvg width='10' height='6' viewBox='0 0 10 6' fill='none' xmlns='http://www.w3.org/2000/svg'%3E%3Cpath d='M1 1l4 4 4-4' stroke='%23858481' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 10px center;
  }

  .ord-active-tags {
    margin-top: 10px;
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    align-items: center;
  }

  .ord-tags-label {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble);
  }

  .ord-tag {
    border-radius: 999px;
    padding: 2px 9px;
    font-size: 11px;
    font-weight: 800;
    background: #f0eee9;
    color: var(--color-text-pebble);
  }

  .ord-tag--brand {
    background: #fef4f2;
    color: var(--color-brand-persimmon);
  }

  .ord-tag--vio {
    background: #f5f3ff;
    color: #6366f1;
  }

  .ord-tag--blue {
    background: #eff6ff;
    color: #3b82f6;
  }

  .ord-tag--amber {
    background: #fffbeb;
    color: #ca8a04;
  }

  .load-err {
    color: var(--color-error-fg);
    font-weight: 700;
    margin-bottom: var(--space-md);
  }

  .ord-loading {
    padding: 16px;
  }

  .ord-sk-row {
    display: flex;
    gap: 12px;
    margin-bottom: 12px;
  }

  .ord-sk {
    height: 14px;
    border-radius: 6px;
    background: linear-gradient(90deg, #e8e5df 25%, #f5f3ef 50%, #e8e5df 75%);
    background-size: 200% 100%;
    animation: ord-shimmer 1.2s infinite;
    flex: 1;
  }

  .ord-sk--sm {
    flex: 0.4;
  }

  @keyframes ord-shimmer {
    0% {
      background-position: 200% 0;
    }
    100% {
      background-position: -200% 0;
    }
  }

  .ord-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    padding: 48px;
    color: var(--color-text-pebble);
    font-weight: 700;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 18px;
  }

  .ord-empty-clear {
    margin-top: 4px;
    font-size: 12px;
    font-weight: 800;
    color: var(--color-brand-persimmon);
    background: none;
    border: none;
    cursor: pointer;
    text-decoration: underline;
    font-family: inherit;
  }

  .ord-table-wrap {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 18px;
    box-shadow: 0 2px 8px rgba(26, 26, 26, 0.03);
    overflow: hidden;
  }

  .ord-table-scroll {
    overflow-x: auto;
  }

  .ord-table {
    width: 100%;
    border-collapse: collapse;
  }

  .ord-table thead tr {
    background: #f0eee9;
  }

  .ord-table th {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #858481;
    padding: 10px 14px;
    text-align: left;
    border-bottom: 2px solid #dedbd3;
    white-space: nowrap;
    cursor: pointer;
    user-select: none;
  }

  .ord-table th:hover {
    color: var(--color-text-ink);
  }

  .ord-table td {
    padding: 12px 14px;
    border-bottom: 1px solid #dedbd3;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-ink);
    vertical-align: middle;
  }

  .ord-table tbody tr {
    cursor: pointer;
    transition: background 0.12s;
  }

  .ord-table tbody tr:hover td {
    background: #f8f6f1;
  }

  .ord-row-sel td {
    background: #fef4f2 !important;
  }

  .ord-th-padl {
    padding-left: 20px !important;
  }

  .ord-th-padr {
    padding-right: 20px !important;
  }

  .ord-num {
    font-weight: 900;
  }

  .ord-note-ic {
    display: inline-flex;
    margin-left: 4px;
    vertical-align: middle;
    color: #f97316;
  }

  .ord-muted {
    color: var(--color-text-pebble);
    font-weight: 700;
  }

  .ord-muted-sm {
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .ord-items-preview {
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
    max-width: 180px;
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .ord-total-cell {
    font-weight: 900;
    color: var(--color-brand-persimmon);
  }

  .ord-time-stack {
    display: flex;
    flex-direction: column;
    gap: 1px;
  }

  .ord-staff {
    max-width: 120px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .ord-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    white-space: nowrap;
  }

  .ord-pill--dot {
    gap: 5px;
  }

  .ord-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    flex-shrink: 0;
  }

  .ord-pager {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 20px;
    border-top: 1px solid var(--color-stroke-sand);
    background: #f0eee9;
    flex-wrap: wrap;
    gap: 8px;
  }

  .ord-pager-info {
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .ord-pager-btns {
    display: flex;
    gap: 4px;
    align-items: center;
  }

  .ord-pager-btns button {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    cursor: pointer;
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    color: var(--color-text-ink);
  }

  .ord-pager-btns button:disabled {
    opacity: 0.4;
    cursor: default;
  }

  .ord-pager-active {
    background: var(--color-brand-persimmon) !important;
    border-color: var(--color-brand-persimmon) !important;
    color: #fff !important;
  }

  .ord-pager-rows {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .ord-pager-rows select {
    height: 32px;
    border-radius: 9px;
    border: 1px solid var(--color-stroke-sand);
    padding: 0 8px;
    font-family: inherit;
    font-weight: 700;
    font-size: 12px;
  }

  .ord-mobile-cards {
    display: none;
    flex-direction: column;
    gap: 10px;
  }

  .ord-m-card {
    text-align: left;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 16px;
    padding: 14px 16px;
    cursor: pointer;
    font-family: inherit;
    width: 100%;
    box-shadow: 0 2px 8px rgba(26, 26, 26, 0.04);
    transition: box-shadow 0.15s;
  }

  .ord-m-card:hover {
    box-shadow: 0 6px 20px rgba(26, 26, 26, 0.08);
  }

  .ord-m-card--sel {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 1px rgba(227, 66, 52, 0.25);
  }

  .ord-m-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 8px;
  }

  .ord-m-num-row {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 4px;
    flex-wrap: wrap;
  }

  .ord-m-right {
    text-align: right;
  }

  .ord-m-amt {
    font-size: 15px;
    font-weight: 900;
    color: var(--color-brand-persimmon);
    margin-bottom: 4px;
  }

  .ord-m-items {
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
    display: flex;
    gap: 4px;
    flex-wrap: wrap;
  }

  .ord-m-more {
    color: var(--color-brand-persimmon);
    font-weight: 800;
  }

  .ord-m-pager {
    display: flex;
    justify-content: center;
    gap: 8px;
    padding: 8px 0;
    align-items: center;
    font-size: 12px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }

  .ord-m-pager button {
    padding: 8px 18px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
  }

  .ord-drawer-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    backdrop-filter: blur(6px);
    z-index: 1200;
  }

  .ord-drawer-panel {
    position: fixed;
    top: 0;
    right: 0;
    width: min(420px, 100vw);
    height: 100vh;
    height: 100dvh;
    z-index: 1201;
    display: flex;
    flex-direction: column;
    background: var(--color-surface-pure);
    box-shadow: -20px 0 60px rgba(26, 26, 26, 0.12);
  }

  .ord-drawer-sheet {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
  }

  .ord-drawer-head {
    padding: 18px 20px 14px;
    border-bottom: 1px solid var(--color-stroke-sand);
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    flex-shrink: 0;
  }

  .ord-drawer-title {
    margin: 0 0 10px;
    font-size: 17px;
    font-weight: 900;
    letter-spacing: -0.02em;
  }

  .ord-drawer-badges {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
  }

  .ord-drawer-close {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    border: none;
    background: #e8e5df;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
    flex-shrink: 0;
  }

  .ord-drawer-scroll {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    overflow-x: hidden;
    padding: 16px 20px 28px;
    -webkit-overflow-scrolling: touch;
  }

  .ord-drawer-meta {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    padding: 14px;
    margin-bottom: 16px;
    background: #f0eee9;
    border-radius: 14px;
  }

  .ord-draw-section-title {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble);
    margin: 0 0 8px;
  }

  .ord-item-cards {
    display: flex;
    flex-direction: column;
    gap: 7px;
    margin-bottom: 16px;
  }

  .ord-item-line {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 10px 12px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
  }

  .ord-item-qty {
    width: 26px;
    height: 26px;
    border-radius: 8px;
    background: #e8e5df;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 900;
    color: var(--color-brand-persimmon);
    flex-shrink: 0;
    line-height: 1;
  }

  .ord-item-body {
    flex: 1;
    min-width: 0;
  }

  .ord-item-title {
    font-size: 13px;
    font-weight: 700;
    color: var(--color-text-ink);
    line-height: 1.3;
  }

  .ord-item-mods {
    font-size: 11px;
    color: var(--color-text-pebble);
    font-weight: 600;
    margin-top: 2px;
  }

  .ord-item-line-note {
    font-size: 11px;
    color: var(--color-brand-persimmon);
    font-style: italic;
    margin-top: 4px;
  }

  .ord-item-line-price {
    font-size: 13px;
    font-weight: 900;
    color: var(--color-text-ink);
    flex-shrink: 0;
    white-space: nowrap;
  }

  .ord-order-note-banner {
    display: flex;
    gap: 8px;
    align-items: flex-start;
    background: #fff7ed;
    border: 1px solid #fed7aa;
    border-radius: 12px;
    padding: 10px 12px;
    margin-bottom: 16px;
    font-size: 12px;
    font-weight: 600;
    color: #92400e;
    line-height: 1.4;
  }

  .ord-order-note-banner :global(svg) {
    flex-shrink: 0;
    margin-top: 2px;
    color: #f97316;
  }

  .ord-totals-block {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    padding: 12px 14px;
    margin-bottom: 16px;
  }

  .ord-totals-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 12px;
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 600;
    margin-bottom: 6px;
  }

  .ord-totals-row--discount {
    color: #16a34a;
    font-weight: 700;
  }

  .ord-totals-divider {
    height: 1px;
    background: var(--color-stroke-sand);
    margin: 10px 0;
  }

  .ord-totals-grand {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    font-size: 16px;
    font-weight: 900;
    color: var(--color-text-ink);
  }

  .ord-totals-grand span:last-child {
    color: var(--color-brand-persimmon);
  }

  .ord-draw-detail {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 700;
    margin: 0 0 6px;
    line-height: 1.35;
  }

  .ord-meta-lbl {
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: var(--color-text-pebble);
    margin-bottom: 2px;
  }

  .ord-meta-val {
    font-size: 13px;
    font-weight: 800;
    color: var(--color-text-ink);
  }

  .ord-drawer-ft {
    padding: 12px 20px 20px;
    border-top: 1px solid var(--color-stroke-sand);
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .ord-ft-msg {
    padding: 10px 14px;
    border-radius: 12px;
    text-align: center;
    font-size: 12px;
    font-weight: 700;
  }

  .ord-ft-msg--bad {
    background: #fef2f2;
    color: #dc2626;
  }

  .ord-ft-row {
    display: flex;
    gap: 8px;
  }

  .ord-ft-row > * {
    flex: 1;
  }

  .ord-ft-primary {
    width: 100%;
    border: none;
    border-radius: 12px;
    padding: 13px;
    font-size: 13px;
    font-weight: 900;
    font-family: inherit;
    color: #fff;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: space-between;
    background: var(--color-brand-persimmon);
    box-shadow: 0 6px 16px rgba(227, 66, 52, 0.25);
  }

  .ord-ft-primary:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .ord-ft-elapsed {
    opacity: 0.7;
    font-size: 11px;
    font-weight: 700;
  }

  .ord-ft-secondary {
    padding: 11px;
    border-radius: 12px;
    border: 1px solid var(--color-stroke-sand);
    background: #e8e5df;
    font-size: 12px;
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    color: var(--color-text-ink);
  }

  .ord-ft-success {
    padding: 11px;
    border-radius: 12px;
    border: none;
    background: #16a34a;
    color: #fff;
    font-size: 12px;
    font-weight: 900;
    font-family: inherit;
    cursor: default;
  }

  .ord-ft-danger {
    padding: 9px;
    border-radius: 10px;
    border: none;
    background: #dc2626;
    color: #fff;
    font-size: 12px;
    font-weight: 900;
    font-family: inherit;
    cursor: pointer;
  }

  .ord-ft-confirm {
    background: #fef2f2;
    border: 1px solid #fca5a5;
    border-radius: 12px;
    padding: 12px 14px;
  }

  .ord-ft-confirm p {
    margin: 0 0 10px;
    font-size: 12px;
    font-weight: 700;
    color: #991b1b;
  }

  .ord-report-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1300;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 16px;
  }

  .ord-modal-overlay {
    position: absolute;
    inset: 0;
    background: rgba(15, 23, 42, 0.6);
    backdrop-filter: blur(8px);
  }

  .ord-modal {
    position: relative;
    z-index: 1;
    background: var(--color-surface-pure);
    border-radius: 24px;
    width: 100%;
    max-width: 520px;
    max-height: 90vh;
    overflow: hidden;
    box-shadow: 0 24px 64px rgba(26, 26, 26, 0.18);
  }

  .ord-modal-head {
    padding: 24px 24px 0;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
  }

  .ord-modal-kicker {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.2em;
    color: var(--color-brand-persimmon);
    margin-bottom: 4px;
  }

  .ord-modal-title {
    margin: 0;
    font-size: 20px;
    font-weight: 900;
    letter-spacing: -0.02em;
  }

  .ord-modal-body {
    padding: 16px 24px 24px;
  }

  .ord-modal-section-label {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble);
    margin-bottom: 8px;
  }

  .ord-modal-formats {
    display: flex;
    gap: 8px;
    margin-bottom: 12px;
  }

  .ord-modal-formats button {
    flex: 1;
    padding: 10px;
    border-radius: 12px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    color: var(--color-text-pebble);
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
  }

  .ord-fmt-on {
    border-color: var(--color-brand-persimmon) !important;
    background: #fef4f2 !important;
    color: var(--color-brand-persimmon) !important;
  }

  .ord-modal-hint {
    font-size: 12px;
    color: var(--color-text-pebble);
    line-height: 1.45;
    margin: 0;
  }

  .ord-modal-actions {
    padding: 0 24px 24px;
    display: flex;
    gap: 8px;
  }

  .ord-modal-actions .ord-ft-secondary {
    flex: 1;
  }

  .ord-modal-actions .ord-report-btn {
    flex: 2;
    justify-content: center;
  }

  @media (max-width: 900px) {
    .col-zone,
    .col-channel {
      display: none;
    }
  }

  @media (max-width: 700px) {
    .col-items,
    .col-guests {
      display: none;
    }
  }

  @media (max-width: 520px) {
    .col-time {
      display: none;
    }
  }

  @media (max-width: 480px) {
    .ord-hide-xs {
      display: none;
    }

    .ord-stats-desktop {
      display: none;
    }

    .ord-stats-mobile {
      display: flex;
    }

    .ord-table-desktop {
      display: none;
    }

    .ord-mobile-cards {
      display: flex;
    }

    .ord-drawer-panel {
      top: auto;
      bottom: 0;
      height: 92vh;
      width: 100vw;
      border-radius: 24px 24px 0 0;
    }
  }

  @media print {
    .ord-topbar,
    .ord-report-actions,
    .ord-filter-card,
    .ord-stats-desktop,
    .ord-stats-mobile,
    .ord-mobile-cards,
    .ord-drawer-overlay,
    .ord-drawer-panel,
    .ord-report-backdrop {
      display: none !important;
    }

    .ord-table-desktop {
      display: block !important;
    }
  }
  .pay-row {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
  }

  .section-label { display: block; font-size: var(--text-xs); font-weight: 900; color: var(--color-text-pebble); margin-bottom: var(--space-sm); text-transform: uppercase; letter-spacing: 0.06em; }

  .cancel-unavail-hint {
    margin-top: var(--space-md);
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

  .btn-pay-cash { width: 100%; padding: var(--space-md); border-radius: var(--radius-bento-sm); border: none; background: var(--color-success-fg); color: var(--color-text-inverse); font-weight: 900; cursor: pointer; margin: var(--space-md) 0; font-family: inherit; min-height: 44px; font-size: var(--text-sm); }
  .btn-pay-cash:disabled { opacity: 0.45; cursor: not-allowed; }

  .cancel-box { margin-top: var(--space-md); }
  .cancel-box textarea { width: 100%; box-sizing: border-box; border-radius: var(--radius-bento-sm); border: 2px solid var(--color-stroke-sand); padding: var(--space-sm); font-family: inherit; margin-bottom: var(--space-sm); }
  .btn-cancel-order { width: 100%; padding: var(--space-sm); border-radius: var(--radius-bento-sm); border: none; background: #64748b; color: var(--color-text-inverse); font-weight: 900; cursor: pointer; min-height: 44px; font-family: inherit; }
  .btn-cancel-order:disabled { opacity: 0.45; cursor: not-allowed; }
  .void-box { border-top: 1px dashed var(--color-stroke-sand); padding-top: var(--space-md); }
  .void-tag { display: inline-block; font-size: 9px; font-weight: 900; background: #7c3aed22; color: #7c3aed; padding: 2px 7px; border-radius: 6px; text-transform: uppercase; letter-spacing: 0.05em; margin-left: 6px; vertical-align: middle; }

</style>
