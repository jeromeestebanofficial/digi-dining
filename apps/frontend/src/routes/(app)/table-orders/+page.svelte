<script lang="ts">
  import { onMount, onDestroy } from 'svelte';
  import { browser } from '$app/environment';
  import { get } from 'svelte/store';
  import { swrFetch, swrGet, swrSet, swrInvalidate } from '$lib/utils/swr-cache';
  import {
    mergeTablesListWithOccupancyIntents,
    mergeSingleTableWithOccupancyIntents,
    recordTableOccupancyIntent,
  } from '$lib/tables/table-occupancy-intent';
  import { fade, fly, scale } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { tableService } from '$lib/services/table.service';
  import { orderService } from '$lib/services/order.service';
  import { paymentService } from '$lib/services/payment.service';
  import { recordCashOffline } from '$lib/offline/repositories/payments.repo';
  import { transitionOrderOffline } from '$lib/offline/repositories/orders.repo';
  import {
    endSessionForTableOffline,
    ensureActiveSessionOffline,
  } from '$lib/offline/repositories/table_sessions.repo';
  import { isBrowserOffline, isEffectiveOffline } from '$lib/offline/sync-health';
  import { offlineMutationBus } from '$lib/offline/mutation-bus';
  import { getOutboxDraining, shouldIgnoreStaleLifecycle } from '$lib/offline/sync/drain-ui';
  import { isPaymentSettled } from '$lib/utils/payment-status';
  import { activeBranch } from '$lib/stores/branch.store';
  import { connectBranchEcho, disconnectBranchEcho } from '$lib/realtime/branch-echo';
  import { branchService } from '$lib/services/branch.service';
  import { userPermissions, currentUser } from '$lib/stores/auth.store';
  import type { TableSessionSummary, TablesApiMeta } from '$lib/types/table.types';
  import type { RestaurantTable } from '$lib/types';
  import type { ApiOrder, ApiOrderStatus } from '$lib/types/order.types';
  import QRCode from 'qrcode';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import SyncActivityPill from '$lib/components/shared/SyncActivityPill.svelte';
  import OrderBill from '$lib/components/print/OrderBill.svelte';
  import { resolveBranchCurrency } from '$lib/utils/format';
  import { runPrintLifecycle } from '$lib/print/printLifecycle';
  import { moneyDisplay } from '$lib/stores/money-display.store';

  /** Must match `point-of-sale/+page.svelte` — survives navigation before `$page` updates. */
  const POS_TABLE_PREF_KEY = 'dd_pos_table_id';

  function stashPosTablePrefForNavigation(tableId: string) {
    if (!browser) return;
    try {
      sessionStorage.setItem(POS_TABLE_PREF_KEY, tableId);
    } catch {
      /* ignore */
    }
  }

  // --- STATE ---
  let tables: RestaurantTable[] = [];
  let isLoading = true;
  let loadError = '';

  let searchQuery = '';
  let filterStatus = 'All';

  let showTableDrawer = false;
  let showTransferModal = false;
  let showAddModal = false;

  let selectedTable: RestaurantTable | null = null;
  let targetTableId = '';

  // Add Table
  let addName = '';
  let addCapacity: number | null = null;
  let addIsActive = true;
  let isAdding = false;
  let addError = '';

  // Inline edit in panel
  let isEditingInline = false;
  let editName = '';
  let editCapacity: number | null = null;
  let isSaving = false;
  let saveError = '';

  // QR
  let qrDataUrl = '';
  let isGeneratingQr = false;
  let qrError = '';
  let qrCopied = false;

  // Deactivate
  let isDeactivating = false;
  let isActivating = false;

  // Active orders for selected table
  let tableOrders: ApiOrder[] = [];
  let ordersLoading = false;
  let tableOrderTotal = 0;
  let payingOrderId = '';
  let paymentBusy = false;

  // All active dine-in orders (for stats bar and table card display)
  let allActiveOrders: ApiOrder[] = [];
  let advanceBusy = '';

  // Transfer
  let isTransferring = false;
  let transferError = '';

  // Clear session
  let showClearSessionModal = false;
  let pendingClearTable: RestaurantTable | null = null;
  let sessionEndBusy = false;

  // Occupy
  let showOccupyModal = false;
  let pendingOccupyTable: RestaurantTable | null = null;
  let sessionStartBusy = false;
  let sessionStartError = '';

  // Print bill
  let showBillPrint = false;
  let billOrder: ApiOrder | null = null;
  let receiptPaperSize: '58mm' | '80mm' | '88mm' = '80mm';

  // Echo
  let echoBranchId = '';

  // Settings
  let settingsLoaded = false;
  let settingsBusy = false;
  let settingsError = '';
  let settingsSuccess = '';
  let qrHasExpiry = false;
  let qrExpiryDays = '';
  let seatTimerEnabled = false;
  let seatTimerMinutes = '';
  let seatTimerAutoStart = false;
  let receiptHeader = '';
  let receiptFooter = '';
  let settingsBranchId = '';

  // Panel section (orders | manage)
  let panelTab: 'orders' | 'manage' = 'orders';

  $: canEditSettings = $userPermissions.includes('branches.update');
  $: canTimer = $userPermissions.includes('tables.timer');
  $: canEndSession = $userPermissions.includes('tables.session.end');
  $: canStartSession = $userPermissions.includes('tables.session.start');
  $: occupyBlockedTitle = canStartSession
    ? 'Start a table session (mark occupied)'
    : 'Requires tables.session.start permission — ask an owner or manager';
  $: {
    const branchId = $activeBranch?.id ?? '';
    if (branchId && settingsBranchId !== branchId) {
      settingsBranchId = branchId;
      settingsLoaded = false;
      void loadSettings();
    }
  }

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  // Timer state
  let timerBusy = false;
  let now = Date.now();
  let timerInterval: ReturnType<typeof setInterval> | null = null;
  let tablesPollInterval: ReturnType<typeof setInterval> | null = null;
  let branchUnsub: (() => void) | null = null;
  let mutationUnsub: (() => void) | null = null;
  let branchLoadSeq = 0;
  let lastLoadedBranchId: string | null = null;

  // --- NEW: Order helpers ---
  function isOrderDelayed(order: ApiOrder): boolean {
    if (order.status !== 'preparing') return false;
    if (!order.created_at) return false;
    return Date.now() - new Date(order.created_at).getTime() > 20 * 60 * 1000;
  }

  function elapsedTime(createdAt: string | null | undefined, _tick: number = 0): string {
    if (!createdAt) return '—';
    const sec = Math.floor((Date.now() - new Date(createdAt).getTime()) / 1000);
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${m}:${s.toString().padStart(2, '0')}`;
  }

  // --- NEW: Computed stats ---
  $: ordersByTableId = (() => {
    const map = new Map<string, ApiOrder>();
    for (const o of allActiveOrders) {
      if (o.table_id && !map.has(o.table_id)) map.set(o.table_id, o);
    }
    return map;
  })();

  $: statOccupied  = tables.filter(t => t.is_active && t.active_session_count > 0).length;
  $: statAvailable = tables.filter(t => t.is_active && t.active_session_count === 0).length;
  $: statInactive  = tables.filter(t => !t.is_active).length;
  $: statReady     = allActiveOrders.filter(o => o.status === 'ready').length;
  $: statDelayed   = allActiveOrders.filter(isOrderDelayed).length;
  $: statRevenue   = allActiveOrders.reduce((a, o) => a + parseFloat(String(o.total_amount || '0')), 0);
  $: timeDisplay   = new Date(now).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: true });
  $: posHref = selectedTable
    ? `/point-of-sale?table=${encodeURIComponent(selectedTable.id)}`
    : '/point-of-sale';

  // --- STATUS HELPERS ---
  function tableStatus(t: RestaurantTable): 'occupied' | 'available' | 'inactive' {
    if (!t.is_active) return 'inactive';
    if (t.active_session_count > 0) return 'occupied';
    return 'available';
  }

  function statusLabel(t: RestaurantTable): string {
    const s = tableStatus(t);
    if (s === 'occupied') return 'Occupied';
    if (s === 'inactive') return 'Inactive';
    return 'Available';
  }

  function isTableInactive(table: RestaurantTable | null | undefined): boolean {
    if (!table) return false;
    return tableStatus(table) === 'inactive';
  }

  const ORDER_STATUS_LABEL: Record<string, string> = {
    received: 'NEW', preparing: 'COOKING', ready: 'READY',
  };
  const ORDER_STATUS_COLOR: Record<string, string> = {
    received: '#2563eb', preparing: '#ca8a04', ready: '#16a34a',
  };
  const ORDER_STATUS_BG: Record<string, string> = {
    received: '#EFF6FF', preparing: '#FFF7ED', ready: '#DCFCE7',
  };

  // --- COMPUTED ---
  $: filteredTables = tables.filter(t => {
    const matchesSearch = t.name.toLowerCase().includes(searchQuery.toLowerCase());
    const s = tableStatus(t);
    const order = ordersByTableId.get(t.id);
    let matchesFilter: boolean;
    switch (filterStatus) {
      case 'Occupied':  matchesFilter = s === 'occupied'; break;
      case 'Available': matchesFilter = s === 'available'; break;
      case 'Inactive':  matchesFilter = s === 'inactive'; break;
      case 'Ready':     matchesFilter = order?.status === 'ready'; break;
      case 'Delayed':   matchesFilter = !!order && isOrderDelayed(order); break;
      default:          matchesFilter = true;
    }
    return matchesSearch && matchesFilter;
  });

  $: availableTables = tables.filter(
    t => tableStatus(t) === 'available' && t.id !== selectedTable?.id,
  );

  $: if (selectedTable?.active_qr_code?.qr_url) {
    void renderQr(selectedTable.active_qr_code.qr_url);
  } else {
    qrDataUrl = '';
  }

  // --- LOAD ---
  onMount(() => {
    branchUnsub = activeBranch.subscribe(branch => {
      const nextBranchId = branch?.id ?? null;
      if (nextBranchId === lastLoadedBranchId) return;
      lastLoadedBranchId = nextBranchId;
      branchLoadSeq += 1;
      resetTablesBranchState();
      disconnectBranchEcho();
      echoBranchId = '';
      if (nextBranchId) {
        void loadTables(branchLoadSeq);
        void loadAllActiveOrders();
        connectEcho();
      } else {
        isLoading = false;
        loadError = 'Select a branch first.';
      }
    });
    timerInterval = setInterval(() => { now = Date.now(); }, 1000);
    tablesPollInterval = setInterval(() => {
      if (!browser || document.visibilityState !== 'visible') return;
      void refreshTablesQuiet();
      void loadAllActiveOrders();
    }, 20000);

    // Live refresh on offline mutations from sibling pages (POS cash, order
    // create / transition / cancel / void, table session ensure / end).
    // Mirrors the realtime Echo path used when online — without this, an
    // offline POS payment only surfaced on the 20-second poll, so the
    // "PAID" chip and table occupancy lagged noticeably behind reality.
    mutationUnsub = offlineMutationBus.subscribe((evt) => {
      if (!evt) return;
      const id = lastLoadedBranchId;
      if (!id || evt.branch_id !== id) return;
      if (getOutboxDraining() && evt.origin === 'broadcast') return;
      if (
        evt.kind === 'order.create' ||
        evt.kind === 'order.transition' ||
        evt.kind === 'order.advance' ||
        evt.kind === 'order.cancel' ||
        evt.kind === 'order.void' ||
        evt.kind === 'payment.cash' ||
        evt.kind === 'table_session.ensure' ||
        evt.kind === 'table_session.end'
      ) {
        void (async () => {
          if (evt.kind === 'table_session.ensure' && evt.table_id) {
            await recordTableOccupancyIntent(evt.branch_id, evt.table_id, 'occupied');
            swrInvalidate(`tables_${evt.branch_id}`);
          } else if (evt.kind === 'table_session.end' && evt.table_id) {
            await recordTableOccupancyIntent(evt.branch_id, evt.table_id, 'available');
            swrInvalidate(`tables_${evt.branch_id}`);
          }
          await refreshTablesQuiet();
          await loadAllActiveOrders();
          if (selectedTable?.id && (!evt.table_id || evt.table_id === selectedTable.id)) {
            await loadTableOrders(selectedTable.id);
          }
        })();
      }
    });
  });

  onDestroy(() => {
    disconnectBranchEcho();
    mutationUnsub?.();
    branchUnsub?.();
    if (timerInterval) clearInterval(timerInterval);
    if (tablesPollInterval) clearInterval(tablesPollInterval);
  });

  function connectEcho() {
    if (!browser) return;
    const branchId = get(activeBranch)?.id;
    const token = localStorage.getItem('dd_token');
    const hasReverb = !!(import.meta.env.VITE_REVERB_APP_KEY as string | undefined);
    if (!token || !hasReverb || !branchId || echoBranchId === branchId) return;
    echoBranchId = branchId;
    connectBranchEcho(token, branchId, order => {
      const prevRow =
        tableOrders.find((o) => o.id === order.id) ??
        allActiveOrders.find((o) => o.id === order.id);
      if (shouldIgnoreStaleLifecycle(prevRow, order)) return;
      tableOrders = tableOrders.map(o => o.id === order.id ? { ...o, ...order } : o);
      tableOrderTotal = tableOrders
        .filter(o => !isPaymentSettled(o.payment_status))
        .reduce((sum, o) => sum + parseFloat(String(o.total_amount || '0')), 0);
      if (order.table_id) void syncTableRow(order.table_id);
      // Update allActiveOrders
      const inactive = ['served', 'canceled', 'voided'].includes(order.status);
      if (inactive) {
        allActiveOrders = allActiveOrders.filter(o => o.id !== order.id);
      } else if (allActiveOrders.some(o => o.id === order.id)) {
        allActiveOrders = allActiveOrders.map(o => o.id === order.id ? { ...o, ...order } : o);
      } else {
        allActiveOrders = [...allActiveOrders, order];
      }
    });
  }

  type TablesApiResponse = { data: RestaurantTable[]; meta?: import('$lib/types/table.types').TablesApiMeta };

  function resetTablesBranchState() {
    tables = [];
    loadError = '';
    searchQuery = '';
    filterStatus = 'All';
    showTableDrawer = false;
    showTransferModal = false;
    showAddModal = false;
    selectedTable = null;
    tableOrders = [];
    tableOrderTotal = 0;
    allActiveOrders = [];
    settingsLoaded = false;
    settingsBranchId = '';
    qrDataUrl = '';
    qrError = '';
    billOrder = null;
    showBillPrint = false;
    receiptPaperSize = '80mm';
  }

  async function loadTables(seq = branchLoadSeq) {
    const branchId = get(activeBranch)?.id;
    const cacheKey = `tables_${branchId ?? 'none'}`;
    if (!swrGet(cacheKey)) isLoading = true;
    loadError = '';
    try {
      const { data: res } = await swrFetch<TablesApiResponse>(
        cacheKey,
        () => tableService.getAll(branchId),
        {
          ttl: 60_000,
          staleTtl: 5 * 60_000,
          onUpdate: (r) => {
            if (seq !== branchLoadSeq) return;
            const bid = get(activeBranch)?.id;
            void (async () => {
              const merged = await mergeTablesListWithOccupancyIntents(bid, r.data ?? []);
              if (seq !== branchLoadSeq) return;
              tables = merged;
              applyBranchTimerMeta(r.meta);
            })();
          },
        },
      );
      if (seq !== branchLoadSeq) return;
      const merged = await mergeTablesListWithOccupancyIntents(branchId, res.data ?? []);
      tables = merged;
      applyBranchTimerMeta(res.meta);
    } catch (e: any) {
      if (seq === branchLoadSeq) loadError = e?.message ?? 'Failed to load tables.';
    } finally {
      if (seq === branchLoadSeq) isLoading = false;
    }
  }

  async function loadAllActiveOrders() {
    const branchId = get(activeBranch)?.id;
    if (!branchId) return;
    try {
      const res = await orderService.list({ branch_id: branchId, active: '1', type: 'dine_in' });
      allActiveOrders = res.data ?? [];
    } catch { /* silently ignore */ }
  }

  async function refreshTablesQuiet() {
    const branchId = get(activeBranch)?.id;
    if (!branchId) return;
    try {
      const res = await tableService.getAll(branchId);
      const next = await mergeTablesListWithOccupancyIntents(branchId, res.data ?? []);
      tables = next;
      applyBranchTimerMeta(res.meta);
      swrSet(`tables_${branchId}`, res, 60_000);
      if (selectedTable) {
        const u = next.find(t => t.id === selectedTable!.id);
        if (u) selectedTable = { ...selectedTable, ...u };
      }
    } catch { /* ignore */ }
  }

  async function renderQr(url: string) {
    try {
      qrDataUrl = await QRCode.toDataURL(url, {
        width: 200, margin: 1,
        color: { dark: '#1a1a1a', light: '#ffffff' },
      });
    } catch {
      qrDataUrl = '';
    }
  }

  async function copyQrUrl() {
    const url = selectedTable?.active_qr_code?.qr_url;
    if (!url) return;
    try {
      await navigator.clipboard.writeText(url);
      qrCopied = true;
      setTimeout(() => (qrCopied = false), 2000);
    } catch {
      qrError = 'Could not copy — select the link and copy manually.';
    }
  }

  async function loadTableOrders(tableId: string) {
    const branchId = get(activeBranch)?.id;
    if (!branchId) return;
    ordersLoading = true;
    tableOrders = [];
    tableOrderTotal = 0;
    try {
      const res = await orderService.list({ branch_id: branchId, table_id: tableId, active: '1' });
      tableOrders = res.data ?? [];
      tableOrderTotal = tableOrders.reduce((sum, o) => sum + parseFloat(o.total_amount || '0'), 0);
    } catch {
      tableOrders = [];
    } finally {
      ordersLoading = false;
    }
  }

  async function syncTableRow(tableId: string) {
    const branchId = get(activeBranch)?.id;
    if (!branchId) return;
    try {
      const res = await tableService.getOne(tableId, branchId);
      const fresh = await mergeSingleTableWithOccupancyIntents(branchId, res.data);
      applyBranchTimerMeta(res.meta);
      tables = tables.map(t => t.id === tableId ? { ...t, ...fresh } : t);
      if (selectedTable?.id === tableId) selectedTable = { ...selectedTable, ...fresh };
    } catch { /* ignore */ }
  }

  async function handleAdvanceOrder(orderId: string) {
    const branchId = get(activeBranch)?.id;
    if (!branchId || advanceBusy) return;
    advanceBusy = orderId;
    const order = tableOrders.find(o => o.id === orderId);
    if (!order) { advanceBusy = ''; return; }
    const nextMap: Record<string, string> = { received: 'preparing', preparing: 'ready' };
    const nextStatus = nextMap[order.status] as ApiOrderStatus | undefined;
    if (!nextStatus) { advanceBusy = ''; return; }
    try {
      if (isEffectiveOffline()) {
        const user = get(currentUser);
        await transitionOrderOffline({
          order_uuid: orderId,
          to_status: nextStatus as 'preparing' | 'ready',
          branch_id: branchId,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
        });
        tableOrders = tableOrders.map(o => o.id === orderId ? { ...o, status: nextStatus } : o);
        allActiveOrders = allActiveOrders.map(o => o.id === orderId ? { ...o, status: nextStatus } : o);
      } else {
        const res = await orderService.updateStatus(orderId, { status: nextStatus, branch_id: branchId });
        tableOrders = tableOrders.map(o => o.id === orderId ? { ...o, ...res.data } : o);
        allActiveOrders = allActiveOrders.map(o => o.id === orderId ? { ...o, ...res.data } : o);
      }
    } catch (e: unknown) {
      saveError = (e as { message?: string })?.message ?? 'Could not update order status.';
    } finally {
      advanceBusy = '';
    }
  }

  async function handlePayOrder(orderId: string) {
    const branchId = get(activeBranch)?.id;
    if (!branchId || paymentBusy) return;
    payingOrderId = orderId;
    paymentBusy = true;
    try {
      const offline = isEffectiveOffline();
      if (offline) {
        const order = tableOrders.find((o) => o.id === orderId);
        const user = get(currentUser);
        const due = Math.max(
          0,
          Number(order?.total_amount ?? 0) - Number(order?.amount_paid ?? 0),
        );
        await recordCashOffline({
          order_uuid: orderId,
          amount: due,
          branch_id: branchId,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
        });
        tableOrders = tableOrders.map(o => o.id === orderId ? { ...o, payment_status: 'paid_pending' as ApiOrder['payment_status'] } : o);
      } else {
        await paymentService.recordCash({
          order_id: orderId,
          branch_id: branchId,
          idempotency_key: crypto.randomUUID(),
        });
        tableOrders = tableOrders.map(o => o.id === orderId ? { ...o, payment_status: 'paid' } : o);
      }
      tableOrderTotal = tableOrders
        .filter(o => !isPaymentSettled(o.payment_status))
        .reduce((sum, o) => sum + parseFloat(o.total_amount || '0'), 0);
    } catch (e: any) {
      alert(e?.message ?? 'Payment failed');
    } finally {
      paymentBusy = false;
      payingOrderId = '';
    }
  }

  // --- SELECT TABLE ---
  const selectTable = (table: RestaurantTable) => {
    if (selectedTable?.id === table.id) {
      selectedTable = null;
      showTableDrawer = false;
      return;
    }
    selectedTable = table;
    isEditingInline = false;
    saveError = '';
    qrError = '';
    panelTab = 'orders';
    showTableDrawer = true;
    loadTableOrders(table.id);
    void syncTableRow(table.id);
  };

  // --- ADD TABLE ---
  async function handleAddTable() {
    if (!addName.trim() || isAdding) return;
    isAdding = true;
    addError = '';
    try {
      const res = await tableService.create({
        name: addName.trim(),
        capacity: addCapacity || null,
        is_active: addIsActive,
        branch_id: get(activeBranch)?.id,
      });
      tables = [res.data, ...tables];
      showAddModal = false;
      addName = '';
      addCapacity = null;
      addIsActive = true;
    } catch (e: any) {
      addError = e?.message ?? 'Failed to create table.';
    } finally {
      isAdding = false;
    }
  }

  // --- EDIT TABLE ---
  function openEditInline() {
    if (!selectedTable) return;
    editName = selectedTable.name;
    editCapacity = selectedTable.capacity;
    saveError = '';
    isEditingInline = true;
  }

  async function handleSaveEdit() {
    if (!selectedTable || isSaving) return;
    isSaving = true;
    saveError = '';
    try {
      const res = await tableService.update(selectedTable.id, {
        name: editName.trim() || selectedTable.name,
        capacity: editCapacity || null,
        branch_id: get(activeBranch)?.id,
      });
      tables = tables.map(t => t.id === res.data.id ? { ...t, ...res.data } : t);
      selectedTable = { ...selectedTable, ...res.data };
      isEditingInline = false;
    } catch (e: any) {
      saveError = e?.message ?? 'Failed to save changes.';
    } finally {
      isSaving = false;
    }
  }

  // --- DEACTIVATE / ACTIVATE ---
  async function handleDeactivate() {
    if (!selectedTable || isDeactivating) return;
    isDeactivating = true;
    saveError = '';
    try {
      const res = await tableService.update(selectedTable.id, {
        is_active: false,
        branch_id: get(activeBranch)?.id,
      });
      tables = tables.map(t => t.id === res.data.id ? { ...t, ...res.data } : t);
      selectedTable = { ...selectedTable, ...res.data };
      showTableDrawer = false;
      selectedTable = null;
    } catch (e: any) {
      saveError = e?.message ?? 'Failed to deactivate table.';
    } finally {
      isDeactivating = false;
    }
  }

  async function handleActivate() {
    if (!selectedTable || isActivating) return;
    isActivating = true;
    saveError = '';
    try {
      const res = await tableService.update(selectedTable.id, {
        is_active: true,
        branch_id: get(activeBranch)?.id,
      });
      tables = tables.map(t => t.id === res.data.id ? { ...t, ...res.data } : t);
      selectedTable = { ...selectedTable, ...res.data };
      showTableDrawer = false;
      selectedTable = null;
    } catch (e: any) {
      saveError = e?.message ?? 'Failed to activate table.';
    } finally {
      isActivating = false;
    }
  }

  // --- QR CODE ---
  async function handleGenerateQr() {
    if (!selectedTable || isGeneratingQr) return;
    isGeneratingQr = true;
    qrError = '';
    try {
      const res = await tableService.generateQr(selectedTable.id, get(activeBranch)?.id);
      selectedTable = { ...selectedTable, active_qr_code: res.data };
      tables = tables.map(t => t.id === selectedTable!.id ? { ...t, active_qr_code: res.data } : t);
    } catch (e: any) {
      qrError = e?.message ?? 'Failed to generate QR code.';
    } finally {
      isGeneratingQr = false;
    }
  }

  async function handleRegenerateQr() {
    if (!selectedTable || isGeneratingQr) return;
    isGeneratingQr = true;
    qrError = '';
    try {
      const res = await tableService.regenerateQr(selectedTable.id, get(activeBranch)?.id);
      selectedTable = { ...selectedTable, active_qr_code: res.data };
      tables = tables.map(t => t.id === selectedTable!.id ? { ...t, active_qr_code: res.data } : t);
    } catch (e: any) {
      qrError = e?.message ?? 'Failed to regenerate QR code.';
    } finally {
      isGeneratingQr = false;
    }
  }

  async function handleDownloadQr() {
    if (!selectedTable?.active_qr_code?.qr_url || !qrDataUrl) return;
    const canvas = document.createElement('canvas');
    const size = 400;
    canvas.width = size;
    canvas.height = size + 60;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    const img = new Image();
    img.src = qrDataUrl;
    await new Promise<void>(resolve => { img.onload = () => resolve(); });
    ctx.drawImage(img, 0, 0, size, size);
    ctx.fillStyle = '#1a1a1a';
    ctx.font = 'bold 22px sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText(selectedTable.name, size / 2, size + 38);
    const link = document.createElement('a');
    link.download = `qr-${selectedTable.name.replace(/\s+/g, '-').toLowerCase()}.png`;
    link.href = canvas.toDataURL('image/png');
    link.click();
  }

  // --- TRANSFER ---
  async function handleTransfer() {
    if (!selectedTable || !targetTableId || isTransferring) return;
    isTransferring = true;
    transferError = '';
    try {
      const branchId = get(activeBranch)?.id;
      const res = await tableService.transfer(selectedTable.id, targetTableId, branchId);
      tables = tables.map(t => {
        if (t.id === res.source_table.id) return { ...t, ...res.source_table };
        if (t.id === res.target_table.id) return { ...t, ...res.target_table };
        return t;
      });
      selectedTable = { ...selectedTable, ...res.source_table };
      await loadTableOrders(res.source_table.id);
      showTransferModal = false;
      targetTableId = '';
    } catch (e: unknown) {
      transferError = (e as { message?: string })?.message ?? 'Transfer failed.';
    } finally {
      isTransferring = false;
    }
  }

  function openClearSessionModal(table: RestaurantTable) {
    pendingClearTable = table;
    saveError = '';
    showClearSessionModal = true;
  }

  function openOccupyModal(table: RestaurantTable) {
    pendingOccupyTable = table;
    sessionStartError = '';
    showOccupyModal = true;
  }

  async function handleSessionStart() {
    const t = pendingOccupyTable ?? selectedTable;
    const branchId = get(activeBranch)?.id;
    if (!t?.id || !branchId || sessionStartBusy) return;
    sessionStartBusy = true;
    sessionStartError = '';
    try {
      if (isEffectiveOffline()) {
        const user = get(currentUser);
        await ensureActiveSessionOffline({
          tenant_id: String(user?.tenant_id ?? ''),
          branch_id: branchId,
          table_id: t.id,
          user_id: user?.id ? String(user.id) : null,
        });
        const optimistic = {
          ...t,
          active_session_count: 1,
        } as typeof t;
        tables = tables.map((row) => (row.id === t.id ? { ...row, ...optimistic } : row));
        if (selectedTable?.id === t.id) selectedTable = { ...selectedTable, ...optimistic };
      } else {
        const res = await tableService.sessionStart(t.id, branchId);
        const fresh = res.data;
        applyBranchTimerMeta(res.meta);
        tables = tables.map(row => row.id === fresh.id ? { ...row, ...fresh } : row);
        if (selectedTable?.id === fresh.id) selectedTable = { ...selectedTable, ...fresh };
        await loadTableOrders(fresh.id);
      }
      await recordTableOccupancyIntent(branchId, t.id, 'occupied');
      swrInvalidate(`tables_${branchId}`);
      showOccupyModal = false;
      pendingOccupyTable = null;
    } catch (e: unknown) {
      sessionStartError = (e as { message?: string })?.message ?? 'Could not mark table occupied.';
    } finally {
      sessionStartBusy = false;
    }
  }

  async function handleSessionEnd() {
    const t = pendingClearTable ?? selectedTable;
    const branchId = get(activeBranch)?.id;
    if (!t?.id || !branchId || sessionEndBusy) return;
    sessionEndBusy = true;
    saveError = '';
    // Use real browser connectivity for this flow — not `isEffectiveOffline()`.
    // When `/v1/sync/health` fails we set `serverReachable: false`, which made
    // the app take the Dexie-only path and either enqueue placeholders or fail
    // a stricter local "open orders" check while the live API would still
    // succeed (`Mark Available` appeared broken "online").
    const browserOffline = isBrowserOffline();
    try {
      /** Session end API rejects while any order is non-terminal; `ready` is still "open". Mark served first (ready→served). */
      const readyById = new Map<string, ApiOrder>();
      for (const o of tableOrders) {
        if (o.table_id === t.id && o.status === 'ready') readyById.set(o.id, o);
      }
      for (const o of allActiveOrders) {
        if (o.table_id === t.id && o.status === 'ready') readyById.set(o.id, o);
      }
      const readyOnTable = [...readyById.values()];
      for (const o of readyOnTable) {
        if (browserOffline) {
          const user = get(currentUser);
          await transitionOrderOffline({
            order_uuid: o.id,
            to_status: 'served',
            branch_id: branchId,
            tenant_id: String(user?.tenant_id ?? ''),
            user_id: String(user?.id ?? ''),
          });
          tableOrders = tableOrders.map((row) => (row.id === o.id ? { ...row, status: 'served' as ApiOrderStatus } : row));
          allActiveOrders = allActiveOrders.filter((x) => x.id !== o.id);
        } else {
          const r = await orderService.updateStatus(o.id, { status: 'served', branch_id: branchId });
          const next = r.data;
          tableOrders = tableOrders.map(row => (row.id === o.id ? { ...row, ...next } : row));
          allActiveOrders = allActiveOrders.filter(x => x.id !== o.id);
        }
      }

      if (browserOffline) {
        // Offline path: close local table_sessions and enqueue the real
        // `POST /v1/tables/{id}/session/end` op. tableService.sessionEnd
        // would instead return a `{_enqueued:true}` placeholder (no
        // session row shape) and the UI would not update.
        const user = get(currentUser);
        await endSessionForTableOffline({
          table_id: t.id,
          branch_id: branchId,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
        });
        const optimisticFresh = {
          ...t,
          active_session_count: 0,
          active_session: null,
        } as typeof t;
        tables = tables.map((row) => (row.id === t.id ? { ...row, ...optimisticFresh } : row));
        if (selectedTable?.id === t.id) selectedTable = { ...selectedTable, ...optimisticFresh };
        tableOrders = [];
        void loadAllActiveOrders();
      } else {
        const res = await tableService.sessionEnd(t.id, branchId);
        let fresh = res.data;
        applyBranchTimerMeta(res.meta);
        if (!fresh?.id) {
          const one = await tableService.getOne(t.id, branchId);
          fresh = one.data;
        }
        if (!fresh?.id) {
          throw new Error('Could not load table after closing session. Try refreshing the page.');
        }
        tables = tables.map(row => row.id === fresh.id ? { ...row, ...fresh } : row);
        if (selectedTable?.id === fresh.id) selectedTable = { ...selectedTable, ...fresh };
        await loadTableOrders(fresh.id);
        void loadAllActiveOrders();
      }
      await recordTableOccupancyIntent(branchId, t.id, 'available');
      swrInvalidate(`tables_${branchId}`);
      showClearSessionModal = false;
      pendingClearTable = null;
    } catch (e: unknown) {
      saveError = (e as { message?: string })?.message ?? 'Could not mark table available.';
    } finally {
      sessionEndBusy = false;
    }
  }

  // --- PRINT BILL ---
  async function handlePrintBill() {
    if (!tableOrders.length) return;
    const unpaid = tableOrders.filter(o => !isPaymentSettled(o.payment_status));
    billOrder = unpaid[0] ?? tableOrders[0];
    const printWidth = receiptPaperSize === '58mm' ? '50mm' : receiptPaperSize === '88mm' ? '80mm' : '72mm';
    document.documentElement.style.setProperty('--dd-print-width', printWidth);
    showBillPrint = true;
    await runPrintLifecycle();
    showBillPrint = false;
    billOrder = null;
    document.documentElement.style.removeProperty('--dd-print-width');
  }

  // --- SETTINGS ---
  async function loadSettings() {
    const branchId = get(activeBranch)?.id;
    if (!branchId || settingsLoaded) return;
    try {
      const res = await branchService.getSettings(branchId);
      const s = res.data ?? {};
      qrExpiryDays       = s['qr_code_expiry_days'] ?? '';
      qrHasExpiry        = !!qrExpiryDays;
      seatTimerEnabled   = s['seat_timer_enabled'] === 'true';
      seatTimerMinutes   = s['seat_timer_limit_minutes'] ?? '';
      seatTimerAutoStart = s['seat_timer_auto_start_on_served'] === 'true';
      receiptHeader      = s['receipt_header'] ?? '';
      receiptFooter      = s['receipt_footer'] ?? '';
      receiptPaperSize =
        s['receipt_paper_size'] === '58mm' || s['receipt_paper_size'] === '88mm'
          ? s['receipt_paper_size']
          : '80mm';
      settingsLoaded = true;
    } catch { /* silently ignore */ }
  }

  async function saveSettings() {
    const branchId = get(activeBranch)?.id;
    if (!branchId || settingsBusy) return;
    settingsBusy = true;
    settingsError = '';
    settingsSuccess = '';
    try {
      await branchService.updateSettings(branchId, {
        qr_code_expiry_days:             qrHasExpiry ? String(qrExpiryDays ?? '').trim() || null : null,
        seat_timer_enabled:              seatTimerEnabled ? 'true' : null,
        seat_timer_limit_minutes:        String(seatTimerMinutes ?? '').trim() || null,
        seat_timer_auto_start_on_served: seatTimerAutoStart ? 'true' : null,
      });
      settingsSuccess = 'Settings saved.';
      void refreshTablesQuiet();
      setTimeout(() => (settingsSuccess = ''), 2500);
    } catch (e: unknown) {
      settingsError = (e as { message?: string })?.message ?? 'Could not save settings.';
    } finally {
      settingsBusy = false;
    }
  }

  // --- TIMER ---
  function applyBranchTimerMeta(meta: TablesApiMeta | undefined) {
    if (!meta) return;
    seatTimerEnabled   = meta.seat_timer_enabled;
    seatTimerMinutes   = meta.seat_timer_limit_minutes ?? '';
    seatTimerAutoStart = meta.seat_timer_auto_start_on_served;
  }

  function shortSessionId(session: TableSessionSummary | null | undefined): string {
    if (!session?.id) return '';
    return session.id.length <= 10 ? session.id : `${session.id.slice(0, 8)}…`;
  }

  function fmtCountdown(deadlineIso: string | null, nowMs: number): string {
    if (!deadlineIso) return '';
    const diff = new Date(deadlineIso).getTime() - nowMs;
    if (diff <= 0) return 'Time up';
    const h = Math.floor(diff / 3600000);
    const m = Math.floor((diff % 3600000) / 60000);
    const s = Math.floor((diff % 60000) / 1000);
    return h > 0 ? `${h}h ${m}m` : `${m}m ${s}s`;
  }

  function sessionTimerLabel(session: TableSessionSummary | null | undefined, nowMs: number): string {
    if (!session?.seat_timer_started_at) return '';
    if (!session.seat_timer_deadline_at) return 'Running';
    return fmtCountdown(session.seat_timer_deadline_at, nowMs);
  }

  function sessionTimerOver(session: TableSessionSummary | null | undefined, nowMs: number): boolean {
    if (!session?.seat_timer_deadline_at) return false;
    return new Date(session.seat_timer_deadline_at).getTime() <= nowMs;
  }

  async function handleTimerStart() {
    if (!selectedTable || timerBusy) return;
    timerBusy = true;
    try {
      const res = await tableService.timerStart(selectedTable.id, get(activeBranch)?.id);
      selectedTable = { ...selectedTable, active_session: res.data };
      tables = tables.map(t => t.id === selectedTable!.id ? { ...t, active_session: res.data } : t);
    } catch (e: unknown) {
      saveError = (e as { message?: string })?.message ?? 'Could not start timer.';
    } finally {
      timerBusy = false;
    }
  }

  async function handleTimerStop() {
    if (!selectedTable || timerBusy) return;
    timerBusy = true;
    try {
      const res = await tableService.timerStop(selectedTable.id, get(activeBranch)?.id);
      selectedTable = { ...selectedTable, active_session: res.data };
      tables = tables.map(t => t.id === selectedTable!.id ? { ...t, active_session: res.data } : t);
    } catch (e: unknown) {
      saveError = (e as { message?: string })?.message ?? 'Could not stop timer.';
    } finally {
      timerBusy = false;
    }
  }
</script>

<!-- ═══════════════════════════════════════════════════════ TEMPLATE -->

<div class="floor-root">

  <!-- ── Header ── -->
  <header class="page-header">
    <button type="button" class="hdr-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
    </button>

    <div class="hdr-divider hdr-divider--hide-sm" aria-hidden="true"></div>

    <AppBrandLogo variant="horizontal" forceWhite class="hdr-logo hdr-logo--wide" alt="DigiDining" />
    <AppBrandLogo variant="mark" forceWhite class="hdr-logo hdr-logo--mark" alt="DigiDining" />

    <div class="hdr-divider hdr-divider--hide-sm" aria-hidden="true"></div>

    <div class="hdr-title-group">
      <div class="hdr-icon-sq">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#34d399" stroke-width="2"><path d="M20 10V5a2 2 0 00-2-2H6a2 2 0 00-2 2v5M2 12h20M4 12v8M20 12v8M7 12v8M17 12v8"/></svg>
      </div>
      <div class="hdr-title-text">
        <span class="hdr-page-name">Table Orders</span>
        <span class="hdr-page-sub">Dine-in floor view</span>
      </div>
    </div>

    <div class="hdr-spacer hdr-spacer--hide-sm"></div>

    <div class="hdr-actions">
      <SyncActivityPill className="table-sync-pill" title="View sync activity" />
      <span class="hdr-time">{timeDisplay}</span>
      <div class="hdr-divider hdr-divider--hide-sm hdr-divider--in-actions" aria-hidden="true"></div>
      <a
        href={posHref}
        class="hdr-pos-btn"
        aria-label="Open point of sale"
        on:click={() => selectedTable && stashPosTablePrefForNavigation(selectedTable.id)}
      >
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v2"/><circle cx="12" cy="14" r="2"/></svg>
        <span class="hdr-pos-label">Open POS</span>
      </a>
    </div>
  </header>

  <!-- ── Body ── -->
  <div class="floor-body">

    <!-- ── Left: Floor View ── -->
    <div class="floor-left">

      <!-- Stats Bar (icon + value + label chips, matches floor prototype) -->
      <div class="stats-bar">
        {#each [
          { label: 'OCCUPIED',  value: String(statOccupied),  color: '#E34234',  icon: 'M20 10V5a2 2 0 00-2-2H6a2 2 0 00-2 2v5M2 12h20M4 12v8M20 12v8M7 12v8M17 12v8' },
          { label: 'AVAILABLE', value: String(statAvailable), color: '#16a34a', icon: 'M9 11l3 3L22 4M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11' },
          { label: 'INACTIVE',  value: String(statInactive),  color: '#858481',  icon: 'M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0zM12 9v4M12 17h.01' },
          { label: 'READY',     value: String(statReady),     color: '#059669', icon: 'M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z' },
          { label: 'DELAYED',   value: String(statDelayed),   color: '#DC2626', icon: 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z' },
          { label: 'REVENUE',   value: $moneyDisplay.format(statRevenue), color: '#E34234', icon: 'M12 2v20M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6' },
        ] as s}
          <div class="stat-chip">
            <div class="stat-ico" style="background:{s.color}15">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke={s.color} stroke-width="2"><path d={s.icon}/></svg>
            </div>
            <div class="stat-text">
              <span class="stat-val">{s.value}</span>
              <span class="stat-lbl">{s.label}</span>
            </div>
          </div>
        {/each}
      </div>

      <!-- Toolbar -->
      <div class="floor-toolbar">
        <div class="fl-search">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
          <input type="text" placeholder="Search table…" bind:value={searchQuery} />
          {#if searchQuery}
            <button type="button" class="search-clear" on:click={() => (searchQuery = '')}>×</button>
          {/if}
        </div>

        <div class="fl-filters">
          {#each [
            { key: 'All',       label: 'All' },
            { key: 'Occupied',  label: 'Occupied' },
            { key: 'Available', label: 'Available' },
            { key: 'Inactive',  label: 'Inactive' },
            { key: 'Ready',     label: 'Ready' },
            { key: 'Delayed',   label: 'Delayed' },
          ] as f}
            <button
              type="button"
              class="filter-pill"
              class:filter-pill--active={filterStatus === f.key}
              on:click={() => (filterStatus = f.key)}
            >{f.label}</button>
          {/each}
        </div>

        <button type="button" class="add-tbl-btn" on:click={() => { showAddModal = true; addError = ''; }}>
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
          Add Table
        </button>
      </div>

      <!-- Table Grid -->
      <div class="table-grid">
        {#if isLoading}
          {#each { length: 8 } as _}
            <div class="tc tc--skeleton">
              <div class="sk sk-line" style="width:60%;height:10px;border-radius:6px;margin-bottom:10px"></div>
              <div class="sk sk-line" style="width:45%;height:22px;border-radius:6px;margin-bottom:8px"></div>
              <div class="sk sk-line" style="width:30%;height:10px;border-radius:6px"></div>
            </div>
          {/each}
        {:else if loadError}
          <div class="grid-message">
            <p style="color:var(--color-brand-persimmon);font-weight:700">{loadError}</p>
            <button class="add-tbl-btn" on:click={() => loadTables()}>Retry</button>
          </div>
        {:else if tables.length === 0}
          <div class="grid-message">
            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity="0.3"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M9 12h6M12 9v6"/></svg>
            <p>No tables yet.</p>
            <button class="add-tbl-btn" on:click={() => (showAddModal = true)}>Add first table</button>
          </div>
        {:else if filteredTables.length === 0}
          <div class="grid-message">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity="0.3"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
            <p>No tables match this filter.</p>
          </div>
        {:else}
          {#each filteredTables as table (table.id)}
            {@const status = tableStatus(table)}
            {@const order = ordersByTableId.get(table.id)}
            {@const delayed = order ? isOrderDelayed(order) : false}
            {@const isSelected = selectedTable?.id === table.id}
            <button
              type="button"
              class="tc tc--{status}"
              class:tc--selected={isSelected}
              class:tc--delayed={delayed}
              on:click={() => selectTable(table)}
              in:scale={{ duration: 200, start: 0.97 }}
            >
              <!-- Status row -->
              <div class="tc-status-row">
                <div class="tc-dot-wrap">
                  <span class="tc-dot tc-dot--{status}"></span>
                  <span class="tc-status-label tc-status-label--{status}">{status.toUpperCase()}</span>
                </div>
                {#if order && ORDER_STATUS_LABEL[order.status]}
                  <span class="tc-order-badge"
                    style="color:{ORDER_STATUS_COLOR[order.status]};background:{ORDER_STATUS_BG[order.status]}"
                  >{ORDER_STATUS_LABEL[order.status]}</span>
                {/if}
              </div>

              <!-- Table name + seats -->
              <div class="tc-name">{table.name}</div>
              {#if table.capacity}
                <div class="tc-seats">{table.capacity} seats</div>
              {/if}
              {#if seatTimerEnabled && status === 'occupied' && table.active_session?.seat_timer_started_at}
                {@const sess = table.active_session}
                {@const timerOver = sessionTimerOver(sess, now)}
                <div class="tc-seat-timer" class:tc-seat-timer--over={timerOver}>
                  {#if !sess.seat_timer_deadline_at}
                    <span class="tc-seat-timer__label">Timer running</span>
                  {:else}
                    <span class="tc-seat-timer__label">
                      {timerOver ? 'Time up' : `${fmtCountdown(sess.seat_timer_deadline_at, now)} left`}
                    </span>
                  {/if}
                </div>
              {/if}

              <!-- Order preview (occupied) -->
              {#if order}
                <div class="tc-order">
                  <div class="tc-order-top">
                    <span class="tc-order-num">#{order.order_number}</span>
                    <span class="tc-elapsed" class:tc-elapsed--late={delayed}>{elapsedTime(order.created_at, now)}</span>
                  </div>
                  {#if order.items?.length}
                    <div class="tc-items">
                      {order.items.slice(0, 2).map(i => `${i.quantity}× ${i.name}`).join(' · ')}
                      {#if order.items.length > 2}<span class="tc-more"> +{order.items.length - 2} more</span>{/if}
                    </div>
                  {/if}
                  <div class="tc-order-foot">
                    <span class="tc-foot-meta">{order.items?.length ?? 0} items</span>
                    <span class="tc-total">{$moneyDisplay.format(order.total_amount)}</span>
                  </div>
                </div>
              {:else}
                <div
                  class="tc-empty-hint"
                  class:tc-empty-hint--muted={status === 'available'}
                >
                  {status === 'available' ? 'Ready to seat' : status === 'inactive' ? 'Inactive' : 'No order'}
                </div>
              {/if}

              {#if delayed}
                <span class="tc-delayed-badge">DELAYED</span>
              {/if}
            </button>
          {/each}
        {/if}
      </div>

      <!-- Legend -->
      <div class="floor-legend">
        <span class="legend-item"><span class="tc-dot tc-dot--available"></span> AVAILABLE</span>
        <span class="legend-item"><span class="tc-dot tc-dot--occupied"></span> OCCUPIED</span>
        <span class="legend-item"><span class="tc-dot tc-dot--inactive"></span> INACTIVE</span>
        <span class="legend-item"><span class="tc-dot" style="background:#DC2626;opacity:0.7"></span> DELAYED</span>
        <span class="legend-count">Showing {filteredTables.length} of {tables.length}</span>
      </div>
    </div>

    <!-- ── Right: Order Panel ── -->
    <aside class="order-panel" class:order-panel--open={showTableDrawer}>
      <!-- Mobile overlay close -->
      <div class="panel-mobile-backdrop" role="presentation" on:click={() => (showTableDrawer = false)}></div>

      <div class="panel-inner">
        {#if !selectedTable}
          <!-- Empty state -->
          <div class="panel-empty">
            <div class="panel-empty-icon">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M20 10V5a2 2 0 00-2-2H6a2 2 0 00-2 2v5M2 12h20M4 12v8M20 12v8M7 12v8M17 12v8"/></svg>
            </div>
            <p>Select a table to view its order</p>
          </div>
        {:else}
          <!-- Panel Header -->
          <div class="panel-header">
            <div class="panel-header-left">
              {#if isEditingInline}
                <input
                  class="panel-edit-name"
                  bind:value={editName}
                  placeholder="Table name"
                  on:keydown={e => e.key === 'Enter' && handleSaveEdit()}
                />
              {:else}
                <span class="panel-table-name">{selectedTable.name}</span>
              {/if}
              {#if selectedTable.capacity && !isEditingInline}
                <span class="panel-seats">{selectedTable.capacity} seats</span>
              {/if}
            </div>
            <div class="panel-header-right">
              {#if !isEditingInline}
                <button type="button" class="panel-icon-btn" title="Edit table" on:click={openEditInline}>
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                </button>
              {/if}
              <button type="button" class="panel-close-btn" on:click={() => { showTableDrawer = false; selectedTable = null; }}>×</button>
            </div>
          </div>

          <!-- Status badges -->
          <div class="panel-badges">
            <span class="pbadge pbadge--{tableStatus(selectedTable)}">{tableStatus(selectedTable).toUpperCase()}</span>
            {#if tableOrders[0] && ORDER_STATUS_LABEL[tableOrders[0].status]}
              <span class="pbadge"
                style="color:{ORDER_STATUS_COLOR[tableOrders[0].status]};background:{ORDER_STATUS_BG[tableOrders[0].status]};border-color:{ORDER_STATUS_BG[tableOrders[0].status]}"
              >{ORDER_STATUS_LABEL[tableOrders[0].status]}</span>
            {/if}
            {#if tableOrders[0] && isOrderDelayed(tableOrders[0])}
              <span class="pbadge pbadge--delayed">DELAYED</span>
            {/if}
          </div>

          <!-- Inline edit form -->
          {#if isEditingInline}
            <div class="panel-edit-form" in:fly={{ y: -6, duration: 180 }}>
              <div class="pef-field">
                <label for="pedit-name">Name</label>
                <input id="pedit-name" class="pef-input" bind:value={editName} placeholder="e.g. Table 4" />
              </div>
              <div class="pef-field">
                <label for="pedit-cap">Capacity</label>
                <input id="pedit-cap" class="pef-input" type="number" bind:value={editCapacity} min="1" max="255" placeholder="e.g. 4" />
              </div>
              {#if saveError}
                <p class="panel-err">{saveError}</p>
              {/if}
              <div class="pef-actions">
                <button class="pef-cancel" on:click={() => (isEditingInline = false)} disabled={isSaving}>Cancel</button>
                <button class="pef-save" on:click={handleSaveEdit} disabled={isSaving}>{isSaving ? 'Saving…' : 'Save'}</button>
              </div>
            </div>
          {:else}

            <!-- Panel Tabs -->
            <div class="panel-tabs">
              <button type="button" class="ptab" class:ptab--active={panelTab === 'orders'} on:click={() => (panelTab = 'orders')}>Orders</button>
              <button type="button" class="ptab" class:ptab--active={panelTab === 'manage'} on:click={() => (panelTab = 'manage')}>Manage</button>
            </div>

            <!-- Panel Scroll Body -->
            <div class="panel-scroll">

              <!-- ── ORDERS TAB ── -->
              {#if panelTab === 'orders'}
                {#if ordersLoading}
                  <div class="panel-loading"><div class="spin-mini"></div></div>
                {:else if tableOrders.length === 0}
                  <!-- No order empty state -->
                  <div class="panel-no-order">
                    <div class="panel-empty-icon">
                      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                    </div>
                    <p class="pno-title">No active orders</p>
                    <p class="pno-sub">
                      {tableStatus(selectedTable) === 'available' ? 'Table is ready to seat' : 'No orders tied to this table yet'}
                    </p>
                    <button
                      class="panel-new-order-btn"
                      on:click={() => {
                        if (!selectedTable) return;
                        stashPosTablePrefForNavigation(selectedTable.id);
                        goto(`/point-of-sale?table=${encodeURIComponent(selectedTable.id)}`);
                      }}
                    >
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                      New Order
                    </button>
                  </div>
                {:else}
                  <!-- Orders list -->
                  {#each tableOrders as order (order.id)}
                    {@const delayed = isOrderDelayed(order)}
                    <!-- Order meta -->
                    <div class="order-meta-grid">
                      {#each [
                        { label: 'ORDER',  value: `#${order.order_number}` },
                        { label: 'ITEMS',  value: `${order.items?.length ?? 0} items` },
                        { label: 'TIME',   value: elapsedTime(order.created_at, now) },
                        { label: 'TOTAL',  value: $moneyDisplay.format(order.total_amount), highlight: true },
                      ] as m}
                        <div class="omg-cell">
                          <span class="omg-label">{m.label}</span>
                          <span class="omg-value" class:omg-value--brand={m.highlight}>{m.value}</span>
                        </div>
                      {/each}
                    </div>

                    <!-- Items -->
                    {#if order.items?.length}
                      <div class="order-items-label">Order Items</div>
                      <div class="order-items-list">
                        {#each order.items as line}
                          <div class="order-line">
                            <span class="ol-qty">{line.quantity}×</span>
                            <div class="ol-main">
                              <span class="ol-name">{line.name}</span>
                              {#if line.modifiers?.length}
                                <div class="ol-mods">{line.modifiers.map(m => m.name).join(', ')}</div>
                              {:else if line.note}
                                <div class="ol-mods">{line.note}</div>
                              {/if}
                            </div>
                            <span class="ol-price">{$moneyDisplay.format(line.line_total)}</span>
                          </div>
                        {/each}
                      </div>
                    {/if}

                    <!-- Note -->
                    {#if order.note}
                      <div class="order-note">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        {order.note}
                      </div>
                    {/if}

                    <!-- Totals -->
                    <div class="order-totals">
                      <div class="ot-row">
                        <span>Subtotal</span>
                        <span>{$moneyDisplay.format(order.subtotal)}</span>
                      </div>
                      {#if parseFloat(String(order.tax_amount || '0')) > 0}
                        <div class="ot-row">
                          <span>Tax</span>
                          <span>{$moneyDisplay.format(order.tax_amount)}</span>
                        </div>
                      {/if}
                      <div class="ot-divider"></div>
                      <div class="ot-row ot-total">
                        <span>Total</span>
                        <span>{$moneyDisplay.format(order.total_amount)}</span>
                      </div>
                    </div>

                    <!-- Order actions -->
                    <div class="order-actions">
                      {#if order.status === 'received'}
                        <button
                          class="oa-btn oa-btn--advance oa-btn--received"
                          disabled={advanceBusy === order.id}
                          on:click={() => handleAdvanceOrder(order.id)}
                        >
                          {advanceBusy === order.id ? 'Updating…' : 'Start Preparing'}
                          <span class="oa-elapsed">{elapsedTime(order.created_at, now)}</span>
                        </button>
                      {:else if order.status === 'preparing'}
                        <button
                          class="oa-btn oa-btn--advance oa-btn--preparing"
                          disabled={advanceBusy === order.id}
                          on:click={() => handleAdvanceOrder(order.id)}
                        >
                          {advanceBusy === order.id ? 'Updating…' : 'Mark Ready'}
                          <span class="oa-elapsed">{elapsedTime(order.created_at, now)}</span>
                        </button>
                      {:else if order.status === 'ready'}
                        <button
                          class="oa-btn oa-btn--complete"
                          disabled={!canEndSession}
                          on:click={() => selectedTable && openClearSessionModal(selectedTable)}
                        >
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 11l3 3L22 4M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>
                          Complete &amp; Clear Table
                        </button>
                      {/if}

                      {#if !isPaymentSettled(order.payment_status)}
                        <button
                          class="oa-btn oa-btn--pay"
                          disabled={paymentBusy && payingOrderId === order.id}
                          on:click={() => handlePayOrder(order.id)}
                        >
                          {paymentBusy && payingOrderId === order.id ? '…' : 'Record Payment'}
                        </button>
                      {:else}
                        <span class="oa-paid-badge">PAID</span>
                      {/if}

                      <button class="oa-btn oa-btn--ghost" on:click={() => goto(`/orders/${order.id}`)}>
                        View Full Order
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                      </button>
                    </div>
                  {/each}

                  <!-- Transfer button -->
                  <button
                    class="oa-btn oa-btn--transfer"
                    on:click={() => { showTransferModal = true; transferError = ''; }}
                  >
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 1l4 4-4 4M3 11V9a4 4 0 014-4h14M7 23l-4-4 4-4M21 13v2a4 4 0 01-4 4H3"/></svg>
                    Transfer Table
                  </button>

                  {#if saveError}
                    <p class="panel-err" style="margin-top:8px">{saveError}</p>
                  {/if}
                {/if}

              <!-- ── MANAGE TAB ── -->
              {:else}
                <!-- Session management -->
                <div class="manage-section">
                  <div class="ms-title">Session</div>
                  <div class="ms-row">
                    {#if tableStatus(selectedTable) === 'available'}
                      <button
                        class="ms-btn ms-btn--occupy"
                        disabled={!canStartSession}
                        title={occupyBlockedTitle}
                        on:click={() => canStartSession && selectedTable && openOccupyModal(selectedTable)}
                      >Mark Occupied</button>
                    {/if}
                    {#if tableStatus(selectedTable) === 'occupied' && canEndSession}
                      <button
                        class="ms-btn ms-btn--avail"
                        on:click={() => selectedTable && openClearSessionModal(selectedTable)}
                      >Mark Available</button>
                    {/if}
                    {#if tableStatus(selectedTable) === 'inactive'}
                      <button class="ms-btn ms-btn--avail" on:click={handleActivate} disabled={isActivating}>
                        {isActivating ? 'Activating…' : 'Set Active'}
                      </button>
                    {:else}
                      <button class="ms-btn ms-btn--danger" on:click={handleDeactivate} disabled={isDeactivating}>
                        {isDeactivating ? 'Deactivating…' : 'Set Inactive'}
                      </button>
                    {/if}
                  </div>
                </div>

                <!-- Seat timer -->
                {#if selectedTable.active_session}
                  <div class="manage-section">
                    <div class="ms-title">
                      Seat Timer
                      {#if canTimer}
                        {#if selectedTable.active_session.seat_timer_started_at}
                          <button class="ms-link" on:click={handleTimerStop} disabled={timerBusy}>Stop</button>
                        {:else}
                          <button class="ms-link" on:click={handleTimerStart} disabled={timerBusy || !seatTimerEnabled}>Start</button>
                        {/if}
                      {/if}
                    </div>
                    {#if seatTimerEnabled && selectedTable.active_session.seat_timer_started_at}
                      {@const over = sessionTimerOver(selectedTable.active_session, now)}
                      <div class="timer-chip" class:timer-chip--over={over}>
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                        {over ? 'Time up' : fmtCountdown(selectedTable.active_session.seat_timer_deadline_at, now) + ' remaining'}
                      </div>
                    {:else}
                      <p class="ms-hint">{seatTimerEnabled ? 'Timer not started' : 'Seat timer is off for this branch'}</p>
                    {/if}
                  </div>
                {/if}

                <!-- QR Code -->
                <div class="manage-section">
                  <div class="ms-title">
                    QR Code
                    {#if selectedTable.active_qr_code}
                      <button class="ms-link" on:click={handleRegenerateQr} disabled={isGeneratingQr}>
                        {isGeneratingQr ? 'Regenerating…' : '↺ Regenerate'}
                      </button>
                    {/if}
                  </div>
                  {#if qrError}<p class="panel-err">{qrError}</p>{/if}
                  {#if selectedTable.active_qr_code}
                    <div class="qr-row" in:fade>
                      {#if qrDataUrl}
                        <img src={qrDataUrl} alt="QR for {selectedTable.name}" class="qr-img" />
                      {:else}
                        <div class="qr-placeholder"><div class="spin-mini"></div></div>
                      {/if}
                      <div class="qr-meta">
                        {#if !isTableInactive(selectedTable)}
                          <p class="qr-url">{selectedTable.active_qr_code.qr_url}</p>
                          <div class="qr-actions-row">
                            <button class="ms-link" on:click={copyQrUrl}>{qrCopied ? 'Copied!' : 'Copy'}</button>
                            <a class="ms-link" href={selectedTable.active_qr_code.qr_url} target="_blank" rel="noopener noreferrer">Open</a>
                            <button class="ms-link" on:click={handleDownloadQr} disabled={!qrDataUrl}>Download</button>
                          </div>
                        {:else}
                          <p class="ms-hint">Table inactive — QR disabled.</p>
                        {/if}
                        <p class="qr-expiry">Expires {new Date(selectedTable.active_qr_code.expires_at).toLocaleDateString()}</p>
                      </div>
                    </div>
                  {:else}
                    <button class="ms-btn ms-btn--neutral" on:click={handleGenerateQr} disabled={isGeneratingQr}>
                      {isGeneratingQr ? 'Generating…' : 'Generate QR Code'}
                    </button>
                  {/if}
                </div>

                <!-- Settings (manager only) -->
                {#if canEditSettings}
                  <div class="manage-section">
                    <div class="ms-title">Branch Settings</div>
                    <div class="stg-group">
                      <div class="stg-toggle-row">
                        <span class="stg-label">QR Expiry</span>
                        <button type="button" class="stg-toggle" class:stg-on={qrHasExpiry} aria-pressed={qrHasExpiry} aria-label="Toggle QR code expiry" on:click={() => (qrHasExpiry = !qrHasExpiry)}>
                          <span class="stg-knob"></span>
                        </button>
                      </div>
                      {#if qrHasExpiry}
                        <div class="stg-field-row">
                          <input class="stg-input" type="number" min="1" max="3650" placeholder="e.g. 30" bind:value={qrExpiryDays} />
                          <span class="stg-unit">days</span>
                        </div>
                      {/if}
                    </div>
                    <div class="stg-group">
                      <div class="stg-toggle-row">
                        <span class="stg-label">Seat Timer</span>
                        <button type="button" class="stg-toggle" class:stg-on={seatTimerEnabled} aria-pressed={seatTimerEnabled} aria-label="Toggle seat timer" on:click={() => (seatTimerEnabled = !seatTimerEnabled)}>
                          <span class="stg-knob"></span>
                        </button>
                      </div>
                      {#if seatTimerEnabled}
                        <div class="stg-field-row">
                          <input class="stg-input" type="number" min="1" max="600" placeholder="e.g. 90" bind:value={seatTimerMinutes} />
                          <span class="stg-unit">min limit</span>
                        </div>
                        <div class="stg-toggle-row" style="margin-top:8px">
                          <span class="stg-hint">Auto-start on served</span>
                          <button type="button" class="stg-toggle" class:stg-on={seatTimerAutoStart} aria-pressed={seatTimerAutoStart} aria-label="Toggle auto-start seat timer on served" on:click={() => (seatTimerAutoStart = !seatTimerAutoStart)}>
                            <span class="stg-knob"></span>
                          </button>
                        </div>
                      {/if}
                    </div>
                    {#if settingsError}<p class="panel-err">{settingsError}</p>{/if}
                    {#if settingsSuccess}<p class="panel-ok">{settingsSuccess}</p>{/if}
                    <button class="ms-btn ms-btn--neutral" on:click={saveSettings} disabled={settingsBusy}>
                      {settingsBusy ? 'Saving…' : 'Save Settings'}
                    </button>
                  </div>
                {/if}

                <!-- Print bill -->
                {#if tableOrders.length}
                  <button class="oa-btn oa-btn--ghost" on:click={handlePrintBill}>
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                    Print Bill
                  </button>
                {/if}
              {/if}

            </div><!-- /panel-scroll -->
          {/if}
        {/if}
      </div><!-- /panel-inner -->
    </aside>
  </div><!-- /floor-body -->
</div><!-- /floor-root -->

<!-- ── Transfer Modal ── -->
{#if showTransferModal && selectedTable}
  <div class="modal-overlay" transition:fade role="presentation">
    <div class="modal-box" in:scale>
      <h3>Move {selectedTable.name}</h3>
      <p>Choose an available destination table</p>
      <div class="table-chips">
        {#each availableTables as avail}
          <button class:active={targetTableId === avail.id} on:click={() => (targetTableId = avail.id)}>{avail.name}</button>
        {/each}
        {#if availableTables.length === 0}
          <p style="grid-column:span 4;color:var(--color-text-pebble);font-size:13px;padding:8px 0;">No available tables to transfer to.</p>
        {/if}
      </div>
      {#if transferError}<p class="modal-err">{transferError}</p>{/if}
      <div class="modal-btns">
        <button on:click={() => { showTransferModal = false; transferError = ''; }} disabled={isTransferring}>Cancel</button>
        <button class="confirm" disabled={!targetTableId || isTransferring} on:click={handleTransfer}>
          {isTransferring ? 'Transferring…' : 'Confirm'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- ── Occupy Modal ── -->
{#if showOccupyModal && pendingOccupyTable}
  <div class="modal-overlay" transition:fade role="presentation">
    <div class="modal-box" in:scale>
      <h3>Mark {pendingOccupyTable.name} occupied?</h3>
      <p class="modal-explainer">This opens an active table session when guests did not scan the QR or no POS order was tied to this table yet.</p>
      {#if sessionStartError}<p class="modal-err">{sessionStartError}</p>{/if}
      <div class="modal-btns">
        <button type="button" on:click={() => { showOccupyModal = false; pendingOccupyTable = null; }} disabled={sessionStartBusy}>Cancel</button>
        <button type="button" class="confirm" disabled={sessionStartBusy} on:click={handleSessionStart}>
          {sessionStartBusy ? 'Updating…' : 'Mark occupied'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- ── Clear Session Modal ── -->
{#if showClearSessionModal && pendingClearTable}
  <div class="modal-overlay" transition:fade role="presentation">
    <div class="modal-box" in:scale>
      <h3>Mark {pendingClearTable.name} available?</h3>
      <p class="modal-explainer">
        Ready orders are marked served first. Then the table session ends and the seat timer clears. You cannot clear the table while orders are still being prepared unless you finish or cancel them elsewhere.
      </p>
      {#if saveError}<p class="modal-err">{saveError}</p>{/if}
      <div class="modal-btns">
        <button type="button" on:click={() => { showClearSessionModal = false; pendingClearTable = null; }} disabled={sessionEndBusy}>Cancel</button>
        <button type="button" class="confirm" disabled={sessionEndBusy} on:click={handleSessionEnd}>
          {sessionEndBusy ? 'Updating…' : 'Mark available'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- Print bill -->
{#if showBillPrint && billOrder}
  <OrderBill
    order={billOrder}
    branchName={get(activeBranch)?.name ?? ''}
    branchAddress={get(activeBranch)?.address ?? ''}
    branchCity={get(activeBranch)?.city ?? ''}
    currency={branchCurrency}
    receiptHeader={receiptHeader}
    receiptFooter={receiptFooter}
  />
{/if}

<!-- ── Add Table Modal ── -->
{#if showAddModal}
  <div class="modal-overlay" transition:fade role="dialog" aria-modal="true" tabindex="-1">
    <div class="modal-box" in:scale>
      <h3>Add Table</h3>
      <p>Set up a new table for your branch</p>
      <div class="add-form">
        <div class="add-field">
          <label for="add-table-name">Table Name <span class="req">*</span></label>
          <input id="add-table-name" class="add-input" bind:value={addName} placeholder="e.g. Table 4, Bar 2, VIP 1" on:keydown={e => e.key === 'Enter' && handleAddTable()} />
        </div>
        <div class="add-field">
          <label for="add-table-cap">Capacity (seats)</label>
          <input id="add-table-cap" class="add-input" type="number" bind:value={addCapacity} min="1" max="255" placeholder="e.g. 4" />
        </div>
        <div class="add-field toggle-field">
          <span class="add-field-label" id="add-active-label">Active</span>
          <button type="button" class="toggle-btn" class:on={addIsActive} aria-labelledby="add-active-label" aria-pressed={addIsActive} on:click={() => (addIsActive = !addIsActive)}>
            <span class="toggle-knob"></span>
          </button>
        </div>
      </div>
      {#if addError}<p class="modal-err">{addError}</p>{/if}
      <div class="modal-btns">
        <button on:click={() => (showAddModal = false)} disabled={isAdding}>Cancel</button>
        <button class="confirm" disabled={!addName.trim() || isAdding} on:click={handleAddTable}>
          {isAdding ? 'Creating…' : 'Create Table'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  /* ── Layout ── */
  .floor-root {
    height: 100dvh;
    display: flex;
    flex-direction: column;
    background: var(--color-canvas-bone);
    overflow: hidden;
  }

  /* ── Header ── */
  .page-header {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 10px;
    row-gap: 8px;
    padding: 0 max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left));
    min-height: 56px;
    padding-top: max(0px, env(safe-area-inset-top));
    box-sizing: border-box;
    background: var(--color-nav-slate);
    flex-shrink: 0;
    z-index: 50;
  }

  .hdr-back {
    display: flex; align-items: center; justify-content: center;
    width: 36px; height: 36px; flex-shrink: 0;
    background: rgba(255,255,255,0.08);
    border: 1px solid rgba(255,255,255,0.1);
    border-radius: 10px;
    color: white; cursor: pointer;
    transition: background 0.15s;
    touch-action: manipulation;
  }
  .hdr-back:hover { background: rgba(255,255,255,0.14); }

  .hdr-divider {
    width: 1px; height: 18px;
    background: rgba(255,255,255,0.12);
    flex-shrink: 0;
    align-self: center;
  }
  .hdr-divider--in-actions { height: 22px; }

  :global(.hdr-logo) { flex-shrink: 0; display: block; }
  :global(.hdr-logo--wide) { height: 22px; width: auto; }
  :global(.hdr-logo--mark) {
    height: 28px;
    width: auto;
    display: none;
  }

  .hdr-title-group {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1 1 auto;
    min-width: 0;
  }
  .hdr-title-text {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 1px;
    min-width: 0;
  }
  .hdr-icon-sq {
    width: 28px; height: 28px; border-radius: 8px;
    background: rgba(16,185,129,0.18);
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0;
  }
  .hdr-page-name {
    font-size: 13px; font-weight: 900; color: white;
    letter-spacing: -0.01em;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 52vw;
  }
  .hdr-page-sub {
    font-size: 11px; font-weight: 600; color: rgba(255,255,255,0.35);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 70vw;
  }

  .hdr-spacer { flex: 1; min-width: 8px; }
  .hdr-spacer--hide-sm { display: block; }

  .hdr-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    margin-left: auto;
    flex-wrap: nowrap;
  }

  .hdr-actions :global(.table-sync-pill) {
    flex-shrink: 0;
  }

  .hdr-time {
    font-size: 12px; font-weight: 600; color: rgba(255,255,255,0.45);
    white-space: nowrap; flex-shrink: 0;
    font-variant-numeric: tabular-nums;
  }

  .hdr-pos-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    flex-shrink: 0;
    background: var(--color-brand-persimmon);
    border-radius: 10px; padding: 7px 14px;
    text-decoration: none; font-size: 11px; font-weight: 900; color: white;
    box-shadow: 0 4px 12px rgba(227,66,52,0.3);
    transition: transform 0.15s, box-shadow 0.15s;
    white-space: nowrap;
    touch-action: manipulation;
    min-height: 36px;
    box-sizing: border-box;
  }
  .hdr-pos-btn:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(227,66,52,0.4); }
  .hdr-pos-label { display: inline; }

  /* ── Header: tablet ── */
  @media (max-width: 1024px) {
    .page-header {
      padding-left: max(12px, env(safe-area-inset-left));
      padding-right: max(12px, env(safe-area-inset-right));
      gap: 6px 8px;
    }
    :global(.hdr-logo--wide) { height: 20px; }
    .hdr-page-name { font-size: 12px; max-width: 38vw; }
    .hdr-page-sub { font-size: 10px; }
    .hdr-actions { gap: 6px; }
    .hdr-actions :global(.table-sync-pill) {
      padding: 3px 8px;
      min-height: 26px;
    }
  }

  /* ── Header: narrow tablet / large phone (not smallest phones — see 640px) ── */
  @media (max-width: 900px) and (min-width: 641px) {
    .hdr-divider--hide-sm { display: none; }
    .hdr-spacer--hide-sm { display: none; }
    :global(.hdr-logo--wide) { display: none; }
    :global(.hdr-logo--mark) { display: block; height: 26px; }
    .hdr-title-group {
      flex: 1 1 min(0, 200px);
    }
    .hdr-page-sub { display: none; }
    .hdr-page-name { max-width: none; }
    .hdr-icon-sq { width: 26px; height: 26px; }
    .hdr-icon-sq svg { width: 13px; height: 13px; }
  }

  /* ── Header: mobile — back + titles + time only ── */
  @media (max-width: 640px) {
    .page-header {
      flex-flow: nowrap;
      align-items: center;
      gap: 10px;
      row-gap: 0;
      padding: max(8px, env(safe-area-inset-top)) max(12px, env(safe-area-inset-right)) 10px max(12px, env(safe-area-inset-left));
      min-height: 52px;
    }
    :global(.hdr-logo--wide),
    :global(.hdr-logo--mark) {
      display: none !important;
    }
    .hdr-divider,
    .hdr-divider--hide-sm,
    .hdr-divider--in-actions {
      display: none !important;
    }
    .hdr-spacer,
    .hdr-spacer--hide-sm {
      display: none !important;
    }
    .hdr-icon-sq {
      display: flex !important;
      align-items: center;
      justify-content: center;
      width: 30px;
      height: 30px;
      border-radius: 9px;
      flex-shrink: 0;
    }
    .hdr-icon-sq svg {
      width: 14px;
      height: 14px;
    }
    .hdr-actions :global(.table-sync-pill),
    .hdr-pos-btn {
      display: none !important;
    }
    .hdr-title-group {
      flex: 1 1 auto;
      min-width: 0;
      align-items: center;
      gap: 8px;
    }
    .hdr-title-text {
      gap: 2px;
    }
    .hdr-page-name {
      font-size: 17px;
      font-weight: 900;
      letter-spacing: -0.02em;
      line-height: 1.2;
      max-width: 100%;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    .hdr-page-sub {
      display: -webkit-box !important;
      font-size: 12px;
      font-weight: 600;
      color: rgba(255, 255, 255, 0.42);
      line-height: 1.25;
      max-width: 100%;
      -webkit-line-clamp: 2;
      line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden;
    }
    .hdr-actions {
      flex-shrink: 0;
      margin-left: auto;
      flex-basis: auto;
      padding-top: 0;
      gap: 0;
    }
    .hdr-time {
      display: block !important;
      font-size: 13px;
      font-weight: 600;
      color: rgba(255, 255, 255, 0.5);
      padding-top: 2px;
    }
    .hdr-back {
      width: 40px;
      height: 40px;
      border-radius: 12px;
    }
  }

  /* ── Stats Bar (prototype: white chips, icon + value + label) ── */
  .stats-bar {
    display: flex;
    align-items: stretch;
    gap: 8px;
    flex-shrink: 0;
    overflow-x: auto;
    flex-wrap: wrap;
    padding: 0;
    margin: 0;
    list-style: none;
    background: transparent;
    border: none;
  }
  .stats-bar::-webkit-scrollbar { height: 4px; }

  .stat-chip {
    display: flex;
    flex-direction: row;
    align-items: center;
    gap: 8px;
    flex: 1 1 auto;
    min-width: 100px;
    padding: 8px 14px;
    border-radius: 12px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    flex-shrink: 0;
  }
  .stat-ico {
    width: 30px;
    height: 30px;
    border-radius: 9px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .stat-text {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
  }
  .stat-val { font-size: 15px; font-weight: 900; line-height: 1; color: var(--color-text-ink); }
  .stat-lbl { font-size: 9px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.1em; color: var(--color-text-pebble); }

  @keyframes pulse { 0%,100%{ box-shadow: 0 0 0 0 rgba(5,150,105,0.5); } 50%{ box-shadow: 0 0 0 5px rgba(5,150,105,0); } }
  @keyframes shimmer { 0%,100%{ opacity: 1; } 50%{ opacity: 0.45; } }
  @keyframes spin { to { transform: rotate(360deg); } }

  /* ── Body ── */
  .floor-body {
    flex: 1;
    display: flex;
    overflow: hidden;
  }

  /* ── Left: Floor View ── */
  .floor-left {
    flex: 1;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    min-width: 0;
    padding: 16px 16px 0 20px;
    gap: 12px;
  }

  /* ── Toolbar ── */
  .floor-toolbar {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    flex-wrap: wrap;
    padding: 0;
    background: transparent;
    border: none;
  }

  .fl-search {
    display: flex; align-items: center; gap: 8px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 0 12px;
    height: 38px;
    flex: 1 1 160px;
    min-width: 140px;
    max-width: 280px;
    transition: border-color 0.15s, box-shadow 0.15s;
  }
  .fl-search:focus-within { border-color: var(--color-brand-persimmon); box-shadow: 0 0 0 1px rgba(227, 66, 52, 0.15); }
  .fl-search svg { flex-shrink: 0; color: var(--color-text-pebble); }
  .fl-search input { flex: 1; border: none; outline: none; background: transparent; font-family: inherit; font-size: 13px; font-weight: 600; color: var(--color-text-ink); min-width: 0; }
  .search-clear { background: none; border: none; cursor: pointer; color: var(--color-text-pebble); font-size: 16px; line-height: 1; padding: 0; }

  .fl-filters { display: flex; gap: 4px; flex-wrap: wrap; }
  .filter-pill {
    padding: 5px 12px; border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    font-family: inherit; font-size: 10px; font-weight: 900;
    text-transform: uppercase; letter-spacing: 0.05em;
    cursor: pointer; white-space: nowrap;
    transition: all 0.15s;
    min-height: 36px;
  }
  .filter-pill:hover { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); }
  .filter-pill--active { background: var(--color-brand-persimmon); border-color: var(--color-brand-persimmon); color: #fff; }

  .add-tbl-btn {
    display: flex; align-items: center; gap: 5px;
    padding: 0 14px; height: 36px;
    background: var(--color-brand-persimmon); color: #fff;
    border: none; border-radius: 10px;
    font-family: inherit; font-size: 11px; font-weight: 900;
    cursor: pointer; white-space: nowrap;
    box-shadow: 0 4px 12px rgba(227,66,52,0.25);
    transition: all 0.15s;
  }
  .add-tbl-btn:hover { opacity: 0.9; box-shadow: 0 6px 16px rgba(227,66,52,0.3); }

  /* ── Table Grid ── */
  .table-grid {
    flex: 1;
    overflow-y: auto;
    padding: 0;
    margin: 0 -4px 0 0;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
    gap: 10px;
    align-content: start;
  }

  .tc {
    position: relative;
    display: flex; flex-direction: column; gap: 10px;
    padding: 14px 16px;
    background: var(--color-surface-pure);
    border: 2px solid var(--color-stroke-sand);
    border-radius: 20px;
    cursor: pointer; text-align: left;
    font-family: inherit;
    transition: all 0.18s;
    box-shadow: 0 2px 8px rgba(26,26,26,0.04);
    outline: none;
  }
  .tc:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(26,26,26,0.08); }
  .tc:focus-visible { outline: 2px solid var(--color-brand-persimmon); outline-offset: 2px; }

  .tc--occupied  { border-color: #fca5a5; }
  .tc--available { border-color: #86efac; }
  .tc--inactive  { opacity: 0.72; }
  .tc--selected.tc--available {
    background: #f0fdf4;
    border-color: #86efac;
    box-shadow: 0 8px 24px rgba(34, 197, 94, 0.14);
  }
  .tc--selected.tc--occupied {
    background: #fef4f2;
    border-color: #fca5a5;
    box-shadow: 0 8px 24px rgba(227, 66, 52, 0.14);
  }
  .tc--selected.tc--inactive {
    background: var(--color-field-mist);
    border-color: var(--color-stroke-sand);
    box-shadow: 0 8px 24px rgba(26, 26, 26, 0.06);
    opacity: 1;
  }
  .tc--delayed   { animation: shimmer 2s ease-in-out infinite; }
  .tc--skeleton  { cursor: default; min-height: 130px; padding: 16px; animation: shimmer 1.5s ease-in-out infinite; }

  .tc-status-row { display: flex; align-items: center; justify-content: space-between; }
  .tc-dot-wrap { display: flex; align-items: center; gap: 5px; }
  .tc-dot {
    width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0;
  }
  .tc-dot--available { background: #22c55e; animation: pulse 2.5s infinite; }
  .tc-dot--occupied  { background: var(--color-brand-persimmon); }
  .tc-dot--inactive  { background: var(--color-stroke-sand); }

  .tc-status-label { font-size: 9px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.1em; }
  .tc-status-label--available { color: #16a34a; }
  .tc-status-label--occupied  { color: var(--color-brand-persimmon); }
  .tc-status-label--inactive  { color: var(--color-text-pebble); }
  .tc-order-badge { font-size: 9px; font-weight: 900; border-radius: 999px; padding: 2px 8px; letter-spacing: 0.05em; }

  .tc-name { font-size: 15px; font-weight: 900; letter-spacing: -0.01em; color: var(--color-text-ink); line-height: 1.2; }
  .tc-seats { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); margin-top: 2px; }

  .tc-seat-timer {
    display: inline-flex;
    align-items: center;
    margin-top: 6px;
    padding: 4px 8px;
    border-radius: 8px;
    font-size: 10px;
    font-weight: 800;
    background: rgba(34, 197, 94, 0.1);
    color: #166534;
    width: fit-content;
    letter-spacing: 0.02em;
  }
  .tc-seat-timer--over {
    background: rgba(227, 66, 52, 0.1);
    color: #a0281f;
  }
  .tc-seat-timer__label { font-variant-numeric: tabular-nums; }

  .tc-order {
    border-top: 1px solid var(--color-stroke-sand);
    padding-top: 10px;
    display: flex; flex-direction: column; gap: 4px;
  }
  .tc-order-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 2px; }
  .tc-order-num { font-size: 11px; font-weight: 800; color: var(--color-text-ink); }
  .tc-elapsed { font-size: 11px; font-weight: 700; color: var(--color-text-pebble); font-variant-numeric: tabular-nums; }
  .tc-elapsed--late { color: #DC2626; }
  .tc-items { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); line-height: 1.4; }
  .tc-more { color: var(--color-brand-persimmon); font-weight: 700; }
  .tc-order-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 6px;
  }
  .tc-foot-meta { font-size: 11px; font-weight: 700; color: var(--color-text-pebble); }
  .tc-total { font-size: 12px; font-weight: 900; color: var(--color-brand-persimmon); }

  .tc-empty-hint {
    border-top: 1px solid var(--color-stroke-sand);
    padding-top: 10px;
    font-size: 11px; font-weight: 600; color: var(--color-text-pebble);
  }
  .tc-empty-hint--muted { opacity: 0.7; }

  .tc-delayed-badge {
    position: absolute; top: 10px; right: 10px;
    background: #FEF2F2; border: 1px solid #fca5a5;
    border-radius: 7px; padding: 2px 6px;
    font-size: 8px; font-weight: 900; color: #DC2626; letter-spacing: 0.05em;
  }

  .grid-message {
    grid-column: 1 / -1;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 10px; padding: 48px; text-align: center;
    color: var(--color-text-pebble); font-size: 13px; font-weight: 600;
  }

  /* ── Legend ── */
  .floor-legend {
    display: flex; align-items: center; gap: 16px;
    padding: 6px 0 10px;
    border-top: 1px solid var(--color-stroke-sand);
    margin-top: auto;
    flex-shrink: 0;
    flex-wrap: wrap;
    background: transparent;
  }
  .legend-item { display: flex; align-items: center; gap: 5px; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); }
  .legend-count { margin-left: auto; font-size: 10px; font-weight: 600; color: var(--color-text-pebble); }

  /* ── Order Panel ── */
  .order-panel {
    width: 320px;
    flex-shrink: 0;
    background: var(--color-surface-pure);
    border-left: 1px solid var(--color-stroke-sand);
    display: flex;
    flex-direction: column;
    overflow: hidden;
    transition: transform 0.3s ease;
  }

  .panel-mobile-backdrop { display: none; }

  .panel-inner {
    flex: 1;
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }

  .panel-empty {
    flex: 1;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 12px; padding: 32px; text-align: center;
    color: var(--color-text-pebble); font-size: 13px; font-weight: 600;
  }
  .panel-empty-icon {
    width: 56px; height: 56px; border-radius: 18px;
    background: var(--color-field-mist);
    display: flex; align-items: center; justify-content: center;
    color: var(--color-text-pebble);
  }

  /* Panel header */
  .panel-header {
    display: flex; align-items: flex-start; justify-content: space-between;
    padding: 16px 16px 10px;
    border-bottom: 1px solid var(--color-stroke-sand);
    flex-shrink: 0;
    gap: 8px;
  }
  .panel-header-left { flex: 1; min-width: 0; }
  .panel-table-name { font-size: 15px; font-weight: 900; color: var(--color-text-ink); display: block; }
  .panel-seats { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); }
  .panel-header-right { display: flex; align-items: center; gap: 4px; flex-shrink: 0; }
  .panel-icon-btn {
    width: 28px; height: 28px; border-radius: 8px;
    background: var(--color-field-mist); border: none; cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    color: var(--color-text-pebble); transition: 0.15s;
  }
  .panel-icon-btn:hover { color: var(--color-brand-persimmon); background: rgba(227,66,52,0.08); }
  .panel-close-btn {
    width: 28px; height: 28px; border-radius: 50%;
    background: var(--color-field-mist); border: none; cursor: pointer;
    font-size: 16px; color: var(--color-text-pebble); line-height: 1;
    display: flex; align-items: center; justify-content: center;
    transition: 0.15s;
  }
  .panel-close-btn:hover { background: var(--color-stroke-sand); }

  /* Status badges */
  .panel-badges {
    display: flex; align-items: center; gap: 5px;
    padding: 8px 16px;
    flex-wrap: wrap;
    flex-shrink: 0;
  }
  .pbadge {
    font-size: 9px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.08em;
    border-radius: 999px; padding: 3px 9px;
    border: 1px solid transparent;
  }
  .pbadge--occupied  { background: #fef4f2; color: var(--color-brand-persimmon); border-color: #fca5a5; }
  .pbadge--available { background: #F0FDF4; color: #16a34a; border-color: #86efac; }
  .pbadge--inactive  { background: var(--color-field-mist); color: var(--color-text-pebble); }
  .pbadge--delayed   { background: #FEF2F2; color: #DC2626; border-color: #fca5a5; }

  /* Inline edit */
  .panel-edit-name {
    width: 100%; font-size: 15px; font-weight: 900; border: none;
    border-bottom: 2px solid var(--color-brand-persimmon);
    background: transparent; outline: none; font-family: inherit;
    color: var(--color-text-ink); padding: 0 0 2px;
  }
  .panel-edit-form {
    padding: 12px 16px;
    display: flex; flex-direction: column; gap: 10px;
    background: var(--color-field-mist);
    border-bottom: 1px solid var(--color-stroke-sand);
    flex-shrink: 0;
  }
  .pef-field { display: flex; flex-direction: column; gap: 4px; }
  .pef-field label { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--color-text-pebble); }
  .pef-input { background: var(--color-surface-pure); border: 2px solid var(--color-stroke-sand); border-radius: 9px; padding: 8px 10px; font-size: 13px; font-weight: 700; color: var(--color-text-ink); outline: none; font-family: inherit; width: 100%; box-sizing: border-box; transition: border-color 0.15s; }
  .pef-input:focus { border-color: var(--color-brand-persimmon); }
  .pef-actions { display: flex; gap: 8px; justify-content: flex-end; }
  .pef-cancel { background: var(--color-stroke-sand); border: none; border-radius: 8px; padding: 8px 14px; font-size: 12px; font-weight: 800; cursor: pointer; font-family: inherit; color: var(--color-text-ink); }
  .pef-save { background: var(--color-brand-persimmon); color: #fff; border: none; border-radius: 8px; padding: 8px 14px; font-size: 12px; font-weight: 900; cursor: pointer; font-family: inherit; }
  .pef-save:disabled { opacity: 0.5; cursor: not-allowed; }

  /* Panel tabs */
  .panel-tabs {
    display: flex;
    border-bottom: 1px solid var(--color-stroke-sand);
    flex-shrink: 0;
  }
  .ptab {
    flex: 1; padding: 10px 8px;
    background: none; border: none; border-bottom: 2px solid transparent;
    font-family: inherit; font-size: 11px; font-weight: 800;
    color: var(--color-text-pebble); cursor: pointer;
    text-transform: uppercase; letter-spacing: 0.05em;
    transition: all 0.15s;
  }
  .ptab--active { color: var(--color-brand-persimmon); border-bottom-color: var(--color-brand-persimmon); }

  /* Panel scroll body */
  .panel-scroll {
    flex: 1;
    overflow-y: auto;
    padding: 14px 16px 24px;
    display: flex;
    flex-direction: column;
    gap: 14px;
  }

  .panel-loading { display: flex; align-items: center; justify-content: center; padding: 40px; }

  /* No order state */
  .panel-no-order {
    display: flex; flex-direction: column; align-items: center;
    gap: 8px; padding: 32px 16px; text-align: center;
  }
  .pno-title { font-size: 13px; font-weight: 800; color: var(--color-text-ink); margin: 0; }
  .pno-sub { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); margin: 0; }
  .panel-new-order-btn {
    display: flex; align-items: center; gap: 6px;
    background: var(--color-brand-persimmon); color: #fff;
    border: none; border-radius: 10px; padding: 10px 20px;
    font-family: inherit; font-size: 12px; font-weight: 900;
    cursor: pointer; margin-top: 8px;
    box-shadow: 0 6px 16px rgba(227,66,52,0.25);
  }

  /* Order meta grid */
  .order-meta-grid {
    display: grid; grid-template-columns: 1fr 1fr;
    gap: 10px;
    background: var(--color-field-mist);
    border-radius: 12px; padding: 12px;
  }
  .omg-cell { display: flex; flex-direction: column; gap: 2px; }
  .omg-label { font-size: 8px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.12em; color: var(--color-text-pebble); }
  .omg-value { font-size: 13px; font-weight: 900; color: var(--color-text-ink); }
  .omg-value--brand { color: var(--color-brand-persimmon); }

  /* Items */
  .order-items-label { font-size: 9px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.1em; color: var(--color-text-pebble); }
  .order-items-list { display: flex; flex-direction: column; gap: 6px; }
  .order-line {
    display: flex; align-items: flex-start; gap: 10px;
    padding: 10px 12px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
  }
  .ol-qty {
    width: 26px; height: 26px; border-radius: 8px;
    background: var(--color-field-mist);
    display: flex; align-items: center; justify-content: center;
    font-size: 11px; font-weight: 900; color: var(--color-brand-persimmon);
    flex-shrink: 0;
  }
  .ol-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
  .ol-name { font-size: 13px; font-weight: 700; color: var(--color-text-ink); line-height: 1.25; }
  .ol-mods { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); line-height: 1.35; }
  .ol-price { font-size: 13px; font-weight: 900; color: var(--color-text-ink); flex-shrink: 0; padding-top: 1px; }

  /* Note */
  .order-note {
    display: flex; align-items: flex-start; gap: 7px;
    background: #FFF7ED; border: 1px solid #fed7aa;
    border-radius: 10px; padding: 9px 10px;
    font-size: 11px; font-weight: 600; color: #92400e;
    line-height: 1.4;
  }
  .order-note svg { flex-shrink: 0; color: #f97316; margin-top: 1px; }

  /* Totals */
  .order-totals {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px; padding: 10px 12px;
    display: flex; flex-direction: column; gap: 5px;
  }
  .ot-row { display: flex; justify-content: space-between; font-size: 11px; font-weight: 600; color: var(--color-text-pebble); }
  .ot-divider { height: 1px; background: var(--color-stroke-sand); margin: 3px 0; }
  .ot-total { font-size: 14px; font-weight: 900; color: var(--color-text-ink); }

  /* Order action buttons */
  .order-actions { display: flex; flex-direction: column; gap: 8px; }
  .oa-btn {
    width: 100%; display: flex; align-items: center; justify-content: center; gap: 6px;
    border: none; border-radius: 10px; padding: 12px;
    font-family: inherit; font-size: 12px; font-weight: 900;
    cursor: pointer; transition: all 0.15s;
    min-height: 44px;
  }
  .oa-btn:disabled { opacity: 0.5; cursor: not-allowed; }
  .oa-btn--advance { justify-content: space-between; color: #fff; }
  .oa-btn--received { background: var(--color-brand-persimmon); box-shadow: 0 6px 16px rgba(227,66,52,0.25); }
  .oa-btn--preparing { background: #ca8a04; box-shadow: 0 6px 16px rgba(202,138,4,0.25); }
  .oa-btn--complete { background: #16a34a; color: #fff; box-shadow: 0 6px 16px rgba(22,163,74,0.2); }
  .oa-btn--pay { background: var(--color-field-mist); color: var(--color-text-ink); border: 1px solid var(--color-stroke-sand); }
  .oa-btn--ghost { background: var(--color-field-mist); color: var(--color-text-pebble); justify-content: center; font-size: 11px; }
  .oa-btn--transfer { background: var(--color-field-mist); color: var(--color-text-pebble); font-size: 11px; }
  .oa-elapsed { font-size: 10px; font-weight: 600; opacity: 0.7; font-variant-numeric: tabular-nums; }
  .oa-paid-badge { text-align: center; font-size: 10px; font-weight: 900; background: #DCFCE7; color: #16a34a; border-radius: 8px; padding: 6px; text-transform: uppercase; letter-spacing: 0.05em; }

  /* Manage tab */
  .manage-section { display: flex; flex-direction: column; gap: 8px; }
  .ms-title {
    display: flex; align-items: center; justify-content: space-between;
    font-size: 10px; font-weight: 900; text-transform: uppercase;
    letter-spacing: 0.08em; color: var(--color-text-pebble);
  }
  .ms-link { background: none; border: none; cursor: pointer; font-family: inherit; font-size: 10px; font-weight: 800; color: var(--color-brand-persimmon); padding: 0; }
  .ms-link:hover { text-decoration: underline; }
  .ms-hint { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); margin: 0; }
  .ms-row { display: flex; gap: 8px; flex-wrap: wrap; }
  .ms-btn {
    flex: 1 1 auto;
    display: flex; align-items: center; justify-content: center;
    border: none; border-radius: 10px; padding: 10px 14px;
    font-family: inherit; font-size: 11px; font-weight: 900;
    cursor: pointer; min-height: 38px; transition: 0.15s;
  }
  .ms-btn:disabled { opacity: 0.5; cursor: not-allowed; }
  .ms-btn--occupy  { background: rgba(227,66,52,0.1); color: var(--color-brand-persimmon); border: 1.5px solid var(--color-brand-persimmon); }
  .ms-btn--avail   { background: var(--color-success-bg, #f0fdf4); color: var(--color-success-fg, #16a34a); border: 1.5px solid var(--color-success-fg, #16a34a); }
  .ms-btn--danger  { background: var(--color-field-mist); color: var(--color-text-pebble); border: 1.5px solid var(--color-stroke-sand); }
  .ms-btn--neutral { background: var(--color-field-mist); color: var(--color-text-ink); border: 1.5px solid var(--color-stroke-sand); }

  /* Timer chip */
  .timer-chip { display: inline-flex; align-items: center; gap: 5px; padding: 6px 10px; border-radius: 8px; font-size: 11px; font-weight: 800; background: rgba(34,197,94,0.1); color: #166534; }
  .timer-chip--over { background: rgba(227,66,52,0.1); color: #a0281f; }

  /* QR */
  .qr-row { display: flex; align-items: flex-start; gap: 10px; background: var(--color-field-mist); border-radius: 10px; padding: 10px; }
  .qr-img { width: 72px; height: 72px; border-radius: 8px; flex-shrink: 0; }
  .qr-placeholder { width: 72px; height: 72px; background: var(--color-stroke-sand); border-radius: 8px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
  .qr-meta { flex: 1; min-width: 0; }
  .qr-url { font-size: 9px; color: var(--color-brand-persimmon); font-weight: 700; word-break: break-all; margin: 0 0 6px; }
  .qr-actions-row { display: flex; gap: 8px; flex-wrap: wrap; }
  .qr-expiry { font-size: 9px; color: var(--color-text-pebble); font-weight: 600; margin: 4px 0 0; }

  /* Settings toggles */
  .stg-group { display: flex; flex-direction: column; gap: 6px; }
  .stg-toggle-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
  .stg-label { font-size: 11px; font-weight: 800; color: var(--color-text-pebble); }
  .stg-hint { font-size: 10px; font-weight: 600; color: var(--color-text-pebble); }
  .stg-toggle { position: relative; width: 40px; height: 22px; border-radius: 11px; border: none; background: rgba(26,26,26,0.15); cursor: pointer; transition: background 0.2s; padding: 0; flex-shrink: 0; }
  .stg-on { background: var(--color-brand-persimmon); }
  .stg-knob { position: absolute; top: 2px; left: 2px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: transform 0.2s; box-shadow: 0 1px 4px rgba(0,0,0,0.18); }
  .stg-on .stg-knob { transform: translateX(18px); }
  .stg-field-row { display: flex; align-items: center; gap: 8px; }
  .stg-input { background: var(--color-field-mist); border: 2px solid transparent; padding: 7px 10px; border-radius: 9px; font-family: inherit; font-size: 12px; font-weight: 700; color: var(--color-text-ink); outline: none; transition: border-color 0.15s; width: 90px; }
  .stg-input:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .stg-unit { font-size: 11px; font-weight: 700; color: var(--color-text-pebble); }

  /* Misc */
  .panel-err { margin: 0; font-size: 11px; font-weight: 700; color: var(--color-brand-persimmon); background: rgba(227,66,52,0.08); padding: 7px 10px; border-radius: 8px; }
  .panel-ok  { margin: 0; font-size: 11px; font-weight: 700; color: #166534; background: rgba(34,197,94,0.1); padding: 7px 10px; border-radius: 8px; }

  .spin-mini { width: 14px; height: 14px; border: 2.5px solid rgba(217,148,65,0.3); border-top-color: var(--color-status-terracotta, #d99441); border-radius: 50%; animation: spin 1s linear infinite; }

  /* ── Modals ── */
  .modal-overlay { position: fixed; inset: 0; background: rgba(15,23,42,0.5); backdrop-filter: blur(8px); z-index: 1000; display: flex; align-items: center; justify-content: center; padding: 16px; }
  .modal-box { background: var(--color-surface-pure); padding: 28px 24px; border-radius: 24px; width: 100%; max-width: 440px; text-align: center; box-shadow: 0 20px 50px rgba(26,26,26,0.15); }
  .modal-box h3 { font-size: 18px; font-weight: 900; margin: 0 0 6px; }
  .modal-box p { color: var(--color-text-pebble); font-size: 13px; margin: 0 0 16px; }
  .table-chips { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin: 16px 0; }
  .table-chips button { padding: 10px 8px; border-radius: 10px; border: 2px solid var(--color-stroke-sand); font-weight: 900; cursor: pointer; font-family: inherit; font-size: 12px; background: var(--color-surface-pure); color: var(--color-text-ink); transition: border-color 0.15s, color 0.15s; min-height: 44px; }
  .table-chips button.active { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); background: rgba(227,66,52,0.06); }
  .modal-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 16px; }
  .modal-btns button { padding: 13px; border-radius: 10px; border: none; font-weight: 800; cursor: pointer; font-family: inherit; background: var(--color-field-mist); color: var(--color-text-ink); min-height: 44px; }
  .modal-btns button.confirm { background: var(--color-brand-persimmon); color: #fff; }
  .modal-btns button:disabled { opacity: 0.4; cursor: not-allowed; }
  .modal-explainer { text-align: left; font-size: 12px; line-height: 1.5; color: var(--color-text-pebble); margin: 0 0 14px; }
  .modal-err { color: var(--color-brand-persimmon); font-size: 12px; font-weight: 700; margin: 8px 0 0; text-align: left; }

  /* Add Table form */
  .add-form { display: flex; flex-direction: column; gap: 14px; margin: 14px 0; text-align: left; }
  .add-field { display: flex; flex-direction: column; gap: 5px; }
  .add-field label, .add-field-label { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--color-text-pebble); }
  .req { color: var(--color-brand-persimmon); }
  .add-input { background: var(--color-field-mist); border: 2px solid transparent; border-radius: 10px; padding: 11px 12px; font-size: 14px; font-weight: 700; color: var(--color-text-ink); outline: none; font-family: inherit; width: 100%; box-sizing: border-box; transition: border-color 0.15s; }
  .add-input:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .toggle-field { flex-direction: row; align-items: center; justify-content: space-between; }
  .toggle-btn { width: 44px; height: 26px; border-radius: 999px; border: none; cursor: pointer; background: var(--color-stroke-sand); padding: 2px; transition: background 0.2s; position: relative; display: flex; align-items: center; }
  .toggle-btn.on { background: var(--color-brand-persimmon); }
  .toggle-knob { width: 22px; height: 22px; border-radius: 50%; background: #fff; box-shadow: 0 1px 4px rgba(0,0,0,0.2); transition: transform 0.2s; }
  .toggle-btn.on .toggle-knob { transform: translateX(18px); }

  /* ── Responsive ── */
  @media (max-width: 900px) {
    .order-panel {
      position: fixed;
      inset: 0;
      width: 100%;
      max-width: 420px;
      right: 0; left: auto;
      z-index: 400;
      transform: translateX(100%);
      box-shadow: -20px 0 60px rgba(0,0,0,0.15);
    }
    .order-panel--open { transform: translateX(0); }
    .panel-mobile-backdrop {
      display: block;
      position: fixed; inset: 0;
      background: rgba(15,23,42,0.4);
      z-index: -1;
    }
  }

  @media (max-width: 700px) {
    .stats-bar {
      flex-wrap: nowrap;
      overflow-x: auto;
      overflow-y: hidden;
      -webkit-overflow-scrolling: touch;
      scroll-snap-type: x proximity;
      padding-bottom: 4px;
      margin: 0 -4px;
      padding-left: max(4px, env(safe-area-inset-left));
      padding-right: max(4px, env(safe-area-inset-right));
    }
    .stat-chip {
      flex: 0 0 auto;
      min-width: 108px;
      scroll-snap-align: start;
    }
    .fl-filters {
      display: flex;
      flex-wrap: nowrap;
      overflow-x: auto;
      overflow-y: hidden;
      -webkit-overflow-scrolling: touch;
      gap: 5px;
      padding-bottom: 4px;
      margin: 0 -2px;
      max-width: 100%;
    }
    .fl-filters .filter-pill { flex: 0 0 auto; }
  }

  @media (max-width: 600px) {
    .order-panel { max-width: 100%; left: 0; }
    .panel-inner {
      padding-bottom: env(safe-area-inset-bottom);
    }
    .floor-left {
      padding: 12px max(12px, env(safe-area-inset-left)) 0 max(12px, env(safe-area-inset-right));
      gap: 10px;
    }
    .stat-chip { min-width: 100px; padding: 6px 10px; }
    .stat-ico { width: 26px; height: 26px; border-radius: 8px; }
    .stat-ico svg { width: 12px; height: 12px; }
    .stat-val { font-size: 14px; }
    .floor-toolbar { gap: 6px; align-items: stretch; }
    .fl-search { max-width: none; flex: 1 1 100%; }
    .add-tbl-btn {
      width: 100%;
      justify-content: center;
      min-height: 40px;
    }
    .table-grid { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 8px; }
    .floor-legend { gap: 10px; }
    .floor-legend .legend-item { font-size: 9px; }
    .modal-box { padding: 20px 16px; }
    .table-chips { grid-template-columns: repeat(3, 1fr); }
  }
</style>
