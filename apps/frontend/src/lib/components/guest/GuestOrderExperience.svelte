<script lang="ts">
  import { onDestroy, onMount, tick } from 'svelte';
  import type { Stripe, StripeElements } from '@stripe/stripe-js';
  import { fade, fly } from 'svelte/transition';
  import { cubicOut } from 'svelte/easing';
  import { beforeNavigate } from '$app/navigation';
  import { browser } from '$app/environment';
  import type { StorefrontData, StorefrontItem } from '$lib/stores/storefront.store';
  import type { StorefrontModifierGroup } from '$lib/stores/storefront.store';
  import { createGuestCart, type GuestCartApi } from '$lib/guest/guest-cart-store';
  import {
    buildCartLine,
    displayItemFromPrice,
    lineSubtotal,
    priceForItem,
    type GuestCartLine,
  } from '$lib/guest/cart-lines';
  import { suggestUpsellItems } from '$lib/guest/upsell';
  import { ORDER_STEPS, stepIndex, type PublicOrderStatus } from '$lib/guest/order-status';
  import { hasSubmittedFeedback, markFeedbackSubmitted } from '$lib/guest/feedback-session';
  import {
    appendGuestOrderHistory,
    loadGuestOrderHistory,
    updateGuestOrderHistoryFields,
    updateGuestOrderHistoryStatus,
    type GuestOrderHistoryEntry,
  } from '$lib/guest/order-history';
  import { branchSubdomainFromBrowserHost, tenantSubdomainFromBrowserHost } from '$lib/guest/host-subdomain';
  import { buildGuestSessionKey } from '$lib/guest/session-key';
  import { resolveMenuImageUrl } from '$lib/utils/menu-image';
  import {
    connectGuestOrderEcho,
    disconnectGuestOrderEcho,
    isGuestEchoAvailable,
    type GuestOrderStatusPayload,
  } from '$lib/realtime/guest-order-echo';
  import { APP_CONFIG } from '$lib/config/app.config';

  /** Named `storefront` — prop name `data` conflicts with SvelteKit/Svelte 5 page `data` (runtime error: .find is not a function). */
  export let storefront: StorefrontData;
  export let tableLabel: string | null;
  export let sessionToken: string | null = null;
  /** Tenant subdomain for `/v1/storefront/{sub}` APIs (from host). */
  export let apiSubdomain: string | null = null;
  /** Branch subdomain from host (`{branch}.{tenant}.{apex}`), used to lock public ordering to one branch. */
  export let apiBranchSubdomain: string | null = null;

  type View = 'menu' | 'checkout' | 'awaiting_pay' | 'tracking' | 'card_pay';

  $: branchesList = Array.isArray(storefront?.branches) ? storefront.branches : [];
  $: tenantInfo = storefront?.tenant;

  let activeBranchId: string | null = null;
  $: effectiveBranchSub =
    branchSubdomainFromBrowserHost() ||
    (apiBranchSubdomain ?? '').trim() ||
    '';
  $: if (branchesList.length > 0) {
    const matchedBySub = effectiveBranchSub
      ? branchesList.find((b) => (b.subdomain ?? '').toLowerCase() === effectiveBranchSub.toLowerCase())
      : null;
    if (activeBranchId == null || !branchesList.some((b) => b.id === activeBranchId)) {
      activeBranchId = matchedBySub?.id ?? branchesList[0].id;
    } else if (matchedBySub && matchedBySub.id !== activeBranchId) {
      activeBranchId = matchedBySub.id;
    }
  }
  let activeCategoryId: string | null = null;

  let selectedItem: StorefrontItem | null = null;
  /** Empty string = Original (menu base price); otherwise variant id. */
  let selectedVariantId = '';
  /** Flat list of selected modifier UUIDs for the open item modal. */
  let selectedModifierIds: string[] = [];
  let modifierError = '';
  let showModal = false;
  let showCartSheet = false;
  let showHistorySheet = false;
  /** Bumps so `orderHistory` re-reads localStorage after writes (Svelte does not observe storage). */
  let historyBump = 0;
  let historyPanel: 'list' | 'detail' = 'list';
  let historyDetailEntry: GuestOrderHistoryEntry | null = null;
  let historyDetailQrDataUrl = '';
  let historyDetailCopyDone = false;
  let historyDetailLoading = false;
  let historyDetailStatus: PublicOrderStatus = 'received';
  let historyDetailOrderNumber = '';
  /** Poll while history detail shows pay-at-counter QR (clears when payment recorded). */
  let historyDetailPoll: ReturnType<typeof setInterval> | null = null;
  let showFeedback = false;

  let view: View = 'menu';
  let placing = false;
  /** QR image for pay-at-counter step (encodes compact `ddpay:{orderUuid}` for POS scanner). */
  let counterQrDataUrl = '';
  let counterCopyDone = false;

  let orderStatus: PublicOrderStatus = 'received';
  let statusPoll: ReturnType<typeof setInterval> | null = null;
  let placeError = '';
  let trackingOrderNumber = '';
  /** Order id shown on the tracking screen (live WS or slow poll). */
  let trackedOrderId: string | null = null;
  /** Sticky total captured from server after placing order (cart is cleared immediately). */
  let pendingPaymentTotal = 0;
  let livePoll = false;
  let resolvedTableName: string | null = null;
  let assistBusy = false;
  let assistToast = '';

  let feedbackStars = 0;
  let feedbackComment = '';
  let feedbackSending = false;
  let feedbackError = '';

  // Payment method selection
  let selectedPaymentMethod: 'counter_cash' | 'stripe_card' = 'counter_cash';

  // Stripe card payment state (used in 'card_pay' view)
  let cardPayStep: 'loading' | 'ready' | 'paying' | 'confirming' | 'error' = 'loading';
  let cardPayError = '';
  let cardClientSecret = '';
  let cardPaymentId = '';
  let stripeInstance: Stripe | null = null;
  let stripeElements: StripeElements | null = null;

  $: activeBranch = branchesList.find((b) => b.id === activeBranchId) ?? branchesList[0] ?? null;
  $: categories = activeBranch?.categories ?? [];

  $: paymentConfig = (storefront as any)?.payment_config ?? {};
  $: enableCashier = paymentConfig.enable_cashier !== false;
  $: enableCard = paymentConfig.enable_card === true;
  $: stripePublishableKey = (paymentConfig.stripe_publishable_key as string | null) ?? '';
  $: if (!enableCard && selectedPaymentMethod === 'stripe_card') selectedPaymentMethod = 'counter_cash';
  $: if (!enableCashier && enableCard && selectedPaymentMethod === 'counter_cash') selectedPaymentMethod = 'stripe_card';
  $: visibleCategories = categories.filter((c) => (c.items?.length ?? 0) > 0);
  $: currency = activeBranch?.currency ?? tenantInfo?.currency ?? 'USD';
  $: {
    if (visibleCategories.length > 0 && activeCategoryId && !visibleCategories.find((c) => c.id === activeCategoryId)) {
      activeCategoryId = null;
    }
  }
  $: filteredCategories = activeCategoryId
    ? visibleCategories.filter((c) => c.id === activeCategoryId)
    : visibleCategories;

  /** Active branch menu — all visible items (for “All” category count). */
  $: totalMenuItemCount = visibleCategories.reduce((acc, c) => acc + (c.items?.length ?? 0), 0);

  $: linesStore = cart ? cart.lines : null;
  $: cartTotalStore = cart ? cart.total : null;
  $: cartCountStore = cart ? cart.count : null;

  let lineSnap: GuestCartLine[] = [];
  $: lineSnap = (linesStore ? $linesStore ?? [] : []) as GuestCartLine[];
  $: totalSnap = (cartTotalStore ? $cartTotalStore ?? 0 : 0) as number;
  $: countSnap = (cartCountStore ? $cartCountStore ?? 0 : 0) as number;
  $: upsellItems = suggestUpsellItems(categories, lineSnap, 8);
  $: cartQtyByMenuItem = lineSnap.reduce<Record<string, number>>((acc, line) => {
    const key = String(line.menuItemId ?? '');
    if (!key) return acc;
    const qty = Number(line.quantity);
    acc[key] = (acc[key] ?? 0) + (Number.isFinite(qty) ? qty : 0);
    return acc;
  }, {});
  $: upsellInCart = upsellItems
    .map((item) => ({ item, qty: cartQtyByMenuItem[item.id] ?? 0 }))
    .filter((entry) => entry.qty > 0);

  /** Re-reads when `sessionKey` or `historyBump` changes — not on status poll (poll does not touch this). */
  let orderHistory: GuestOrderHistoryEntry[] = [];
  $: {
    historyBump;
    sessionKey;
    orderHistory = loadGuestOrderHistory(sessionKey);
  }

  let echoBoundKey = '';
  $: echoKey =
    (view === 'tracking' || view === 'awaiting_pay') &&
    livePoll &&
    trackedOrderId &&
    apiSubdomain &&
    sessionToken &&
    tableLabel &&
    isGuestEchoAvailable()
      ? `${trackedOrderId}|${apiSubdomain}`
      : '';

  $: if (echoKey !== echoBoundKey) {
    disconnectGuestOrderEcho();
    echoBoundKey = echoKey;
    if (echoKey && trackedOrderId && apiSubdomain && sessionToken && tableLabel) {
      connectGuestOrderEcho(
        apiSubdomain,
        trackedOrderId,
        sessionToken,
        tableLabel,
        (payload: { order: GuestOrderStatusPayload }) => {
          applyGuestOrderFromServer(payload.order);
        },
      );
    }
  }

  let pollBoundKey = '';
  /** HTTP poll when Reverb is off, plus backup while awaiting counter payment (Echo can miss events). */
  $: pollKey =
    (view === 'tracking' || view === 'awaiting_pay') &&
    livePoll &&
    trackedOrderId &&
    apiSubdomain &&
    sessionToken &&
    tableLabel &&
    (!isGuestEchoAvailable() || view === 'awaiting_pay')
      ? `${trackedOrderId}|${view}`
      : '';

  $: if (pollKey !== pollBoundKey) {
    stopStatusPoll();
    pollBoundKey = pollKey;
    if (pollKey && trackedOrderId) {
      void fetchOrderStatusOnce(trackedOrderId);
      const echoOn = isGuestEchoAvailable();
      const ms =
        view === 'awaiting_pay' ? (echoOn ? 6000 : 4000) : 12000;
      statusPoll = setInterval(() => {
        void fetchOrderStatusOnce(trackedOrderId!);
      }, ms);
    }
  }

  /**
   * Prefer synchronous host-derived slug (same as layout) before store/API hydration — avoids cart destroy/recreate
   * when `detectedSubdomain` flips from null → value (fixes FAB / cart line flicker).
   */
  $: effectiveTenantSub =
    tenantSubdomainFromBrowserHost() ||
    (apiSubdomain ?? '').trim() ||
    (tenantInfo?.subdomain ?? '').trim() ||
    '';

  $: sessionKey = buildGuestSessionKey({
    subdomain: effectiveTenantSub,
    branchId: activeBranchId ?? branchesList[0]?.id ?? '',
    table: tableLabel,
    sessionToken,
  });

  let cart!: GuestCartApi;
  let lastCartKey = '';

  $: if (sessionKey !== lastCartKey) {
    lastCartKey = sessionKey;
    cart?.destroy();
    cart = createGuestCart(sessionKey);
    cart.init();
  }

  /** Order status polling must only run on the tracking screen — otherwise it re-renders the whole view every few seconds (FAB / buttons “blink”). */
  function stopStatusPoll() {
    if (statusPoll !== null) {
      clearInterval(statusPoll);
      statusPoll = null;
    }
  }

  $: if (view !== 'tracking' && view !== 'awaiting_pay') {
    stopStatusPoll();
  }

  function defaultModifierSelection(item: StorefrontItem): string[] {
    const out: string[] = [];
    for (const g of item.modifier_groups) {
      if (g.min_selections < 1) continue;
      const n = Math.min(g.min_selections, g.modifiers.length);
      for (let i = 0; i < n; i++) out.push(g.modifiers[i].id);
    }
    return out;
  }

  function selectedCountInGroup(g: StorefrontModifierGroup): number {
    return selectedModifierIds.filter((id) => g.modifiers.some((m) => m.id === id)).length;
  }

  function toggleModifier(g: StorefrontModifierGroup, modId: string) {
    const rest = selectedModifierIds.filter((id) => !g.modifiers.some((m) => m.id === id));
    const inG = selectedModifierIds.filter((id) => g.modifiers.some((m) => m.id === id));
    if (g.max_selections <= 1) {
      selectedModifierIds = [...rest, modId];
      return;
    }
    if (inG.includes(modId)) {
      selectedModifierIds = [...rest, ...inG.filter((x) => x !== modId)];
    } else if (inG.length < g.max_selections) {
      selectedModifierIds = [...rest, ...inG, modId];
    }
  }

  function modifiersValid(item: StorefrontItem, ids: string[]): boolean {
    for (const g of item.modifier_groups) {
      const n = ids.filter((mid) => g.modifiers.some((m) => m.id === mid)).length;
      if (n < g.min_selections || n > g.max_selections) return false;
    }
    return true;
  }

  function isPublicStatus(s: string): s is 'received' | 'preparing' | 'ready' | 'served' {
    return s === 'received' || s === 'preparing' || s === 'ready' || s === 'served';
  }

  $: modalPreviewUnit = (() => {
    const item = selectedItem;
    if (!item) return 0;
    const v =
      item.variants.length === 0 || selectedVariantId === ''
        ? null
        : item.variants.find((x) => x.id === selectedVariantId) ?? null;
    const unitBase = priceForItem(item, v);
    const modExtra = selectedModifierIds.reduce((acc, mid) => {
      const hit = item.modifier_groups.flatMap((gr) => gr.modifiers).find((m) => m.id === mid);
      return acc + (hit ? Number(hit.price_adjustment) : 0);
    }, 0);
    return Math.round((unitBase + modExtra) * 100) / 100;
  })();

  /** Avoid stale closures in visibility handler (view / id change after mount). */
  const orderTrackRef = { view: 'menu' as View, id: null as string | null };
  $: {
    orderTrackRef.view = view;
    orderTrackRef.id = trackedOrderId;
  }

  function refetchOrderOnTabVisible() {
    if (typeof document === 'undefined' || document.visibilityState !== 'visible') return;
    const v = orderTrackRef.view;
    const id = orderTrackRef.id;
    if ((v !== 'tracking' && v !== 'awaiting_pay') || !id) return;
    void fetchOrderStatusOnce(id);
  }

  onMount(() => {
    void (async () => {
      if (!apiSubdomain || !sessionToken || !tableLabel) return;
      try {
        const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');
        const u = new URL(`${api}/v1/storefront/${encodeURIComponent(apiSubdomain)}/qr-context`);
        u.searchParams.set('qr_token', sessionToken);
        u.searchParams.set('table_id', tableLabel);
        if (effectiveBranchSub) u.searchParams.set('branch_subdomain', effectiveBranchSub);
        const res = await fetch(u.toString(), { headers: { Accept: 'application/json' } });
        if (res.ok) {
          const j = (await res.json()) as { data?: { table_label?: string } };
          resolvedTableName = j.data?.table_label ?? null;
        }
      } catch {
        /* ignore */
      }
    })();
    document.addEventListener('visibilitychange', refetchOrderOnTabVisible);
    return () => document.removeEventListener('visibilitychange', refetchOrderOnTabVisible);
  });

  function stopHistoryDetailPoll() {
    if (historyDetailPoll !== null) {
      clearInterval(historyDetailPoll);
      historyDetailPoll = null;
    }
  }

  async function refreshHistoryDetailFromServer(orderId: string) {
    const p = await fetchGuestOrderStatusPayload(orderId);
    if (!p) return;
    const paid = p.payment_status === 'paid';
    const awaiting = p.awaiting_counter_payment === true && !paid;
    if (p.order_number) historyDetailOrderNumber = p.order_number;
    const pst = p.status;
    if (pst === 'canceled' || pst === 'voided') {
      historyDetailStatus = 'canceled';
    } else if (pst && isPublicStatus(pst)) {
      historyDetailStatus = pst;
    }
    updateGuestOrderHistoryFields(sessionKey, orderId, {
      lastStatus: p.status,
      awaitingCounterPayment: awaiting,
    });
    historyBump++;
    if (!awaiting) {
      historyDetailQrDataUrl = '';
      stopHistoryDetailPoll();
    }
  }

  onDestroy(() => {
    cart?.destroy();
    stopStatusPoll();
    stopHistoryDetailPoll();
    disconnectGuestOrderEcho();
  });

  beforeNavigate(() => {
    /* cart persists via store subscription */
  });

  function formatPrice(amount: number, curr: string): string {
    try {
      return new Intl.NumberFormat(undefined, { style: 'currency', currency: curr }).format(amount);
    } catch {
      return `${curr} ${amount.toFixed(2)}`;
    }
  }

  function imgUrl(path: string | null | undefined): string | null {
    return resolveMenuImageUrl(path);
  }

  function openItem(item: StorefrontItem) {
    selectedItem = item;
    selectedVariantId = '';
    selectedModifierIds = defaultModifierSelection(item);
    modifierError = '';
    showModal = true;
  }

  function closeModal() {
    showModal = false;
    selectedItem = null;
    selectedVariantId = '';
    selectedModifierIds = [];
    modifierError = '';
  }

  function addToCartFromModal() {
    if (!selectedItem) return;
    if (!modifiersValid(selectedItem, selectedModifierIds)) {
      modifierError = 'Choose the required add-ons before adding to cart.';
      return;
    }
    const v =
      selectedItem.variants.length === 0
        ? null
        : selectedVariantId === ''
          ? null
          : selectedItem.variants.find((x) => x.id === selectedVariantId) ?? null;
    cart.add(buildCartLine(selectedItem, currency, v, selectedModifierIds));
    closeModal();
  }

  function scrollToCategory(catId: string) {
    const el = document.getElementById(`go-cat-${catId}`);
    el?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function openCheckout() {
    if (lineSnap.length === 0) return;
    showCartSheet = false;
    view = 'checkout';
  }

  function cartDecQty(line: GuestCartLine) {
    const q = Number(line.quantity);
    cart.updateQty(line.id, (Number.isFinite(q) ? q : 1) - 1);
  }

  function cartIncQty(line: GuestCartLine) {
    const q = Number(line.quantity);
    cart.updateQty(line.id, (Number.isFinite(q) ? q : 1) + 1);
  }

  function cartRemoveLine(lineId: string) {
    cart.remove(lineId);
  }

  async function buildPayQrDataUrl(orderId: string): Promise<string> {
    if (!browser || !orderId) return '';
    const payload = `ddpay:${orderId}`;
    try {
      const QRCode = (await import('qrcode')).default;
      return await QRCode.toDataURL(payload, { margin: 2, width: 240 });
    } catch {
      return '';
    }
  }

  async function buildCounterPayQr(orderId: string) {
    counterCopyDone = false;
    counterQrDataUrl = await buildPayQrDataUrl(orderId);
  }

  async function initStripeCardPay(orderId: string) {
    cardPayError = '';
    cardPayStep = 'loading';
    try {
      const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

      let pubKey = stripePublishableKey;

      if (!pubKey) {
        cardPayError = 'This restaurant has not configured card payments yet. You can pay at the counter instead.';
        cardPayStep = 'error';
        return;
      }

      const idempotencyKey =
        typeof crypto !== 'undefined' && crypto.randomUUID
          ? crypto.randomUUID()
          : `idem_${Date.now()}_${Math.random().toString(36).slice(2)}`;

      const intentUrl = new URL(
        `${api}/v1/storefront/${encodeURIComponent(apiSubdomain!)}/orders/${encodeURIComponent(orderId)}/payment-intent`,
      );
      if (effectiveBranchSub) intentUrl.searchParams.set('branch_subdomain', effectiveBranchSub);

      const intentRes = await fetch(intentUrl.toString(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ qr_token: sessionToken, table_id: tableLabel, idempotency_key: idempotencyKey }),
      });

      const intentJson = (await intentRes.json().catch(() => ({}))) as {
        payment_id?: string;
        client_secret?: string;
        message?: string;
      };

      if (!intentRes.ok || !intentJson.client_secret) {
        cardPayError = intentJson.message ?? 'Could not initialise card payment. Please try again.';
        cardPayStep = 'error';
        return;
      }

      cardClientSecret = intentJson.client_secret;
      cardPaymentId = intentJson.payment_id ?? '';

      const { loadStripe } = await import('@stripe/stripe-js');
      stripeInstance = await loadStripe(pubKey);

      if (!stripeInstance) {
        cardPayError = 'Could not load Stripe. Please try again.';
        cardPayStep = 'error';
        return;
      }

      stripeElements = stripeInstance.elements({ clientSecret: cardClientSecret });
      const paymentEl = stripeElements.create('payment');

      await tick();
      const mountTarget = document.getElementById('stripe-payment-element');
      if (mountTarget) {
        paymentEl.mount(mountTarget);
        cardPayStep = 'ready';
      } else {
        cardPayError = 'Payment form could not load. Please try again.';
        cardPayStep = 'error';
      }
    } catch {
      cardPayError = 'Failed to initialise card payment. Please try again.';
      cardPayStep = 'error';
    }
  }

  async function confirmCardPay() {
    if (!stripeInstance || !stripeElements || !cardClientSecret || !trackedOrderId) return;
    cardPayStep = 'paying';
    cardPayError = '';
    try {
      const { error } = await stripeInstance.confirmPayment({
        elements: stripeElements,
        redirect: 'if_required',
      });

      if (error) {
        cardPayError = error.message ?? 'Card payment failed. Please try again.';
        cardPayStep = 'error';
        return;
      }

      cardPayStep = 'confirming';
      const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');
      const confirmUrl = new URL(
        `${api}/v1/storefront/${encodeURIComponent(apiSubdomain!)}/orders/${encodeURIComponent(trackedOrderId)}/payment-confirm`,
      );
      if (effectiveBranchSub) confirmUrl.searchParams.set('branch_subdomain', effectiveBranchSub);
      const confirmRes = await fetch(confirmUrl.toString(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ qr_token: sessionToken, table_id: tableLabel, payment_id: cardPaymentId }),
      });

      const confirmJson = (await confirmRes.json().catch(() => ({}))) as { paid?: boolean; message?: string };

      if (!confirmRes.ok || !confirmJson.paid) {
        cardPayError = confirmJson.message ?? 'Payment confirmation failed. Please contact staff.';
        cardPayStep = 'error';
        return;
      }

      // Payment confirmed — transition to live tracking
      stripeElements = null;
      stripeInstance = null;
      cardClientSecret = '';
      cardPaymentId = '';
      view = 'tracking';
    } catch {
      cardPayError = 'Network error during payment. Please contact staff if your card was charged.';
      cardPayStep = 'error';
    }
  }

  async function copyOrderNumberForCounter() {
    if (!trackingOrderNumber) return;
    try {
      await navigator.clipboard.writeText(trackingOrderNumber);
      counterCopyDone = true;
      setTimeout(() => (counterCopyDone = false), 2000);
    } catch {
      /* ignore */
    }
  }

  async function placeOrder() {
    placeError = '';
    if (!apiSubdomain || !sessionToken || !tableLabel || !activeBranchId) {
      placeError = 'Open the menu from your table QR link so we can send orders to the kitchen.';
      return;
    }
    placing = true;
    try {
      const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');
      const idempotency_key =
        typeof crypto !== 'undefined' && crypto.randomUUID
          ? crypto.randomUUID()
          : `idem_${Date.now()}_${Math.random().toString(36).slice(2)}`;
      const orderUrl = new URL(`${api}/v1/storefront/${encodeURIComponent(apiSubdomain)}/orders`);
      if (effectiveBranchSub) orderUrl.searchParams.set('branch_subdomain', effectiveBranchSub);
      const res = await fetch(orderUrl.toString(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          qr_token: sessionToken,
          table_id: tableLabel,
          branch_subdomain: effectiveBranchSub || undefined,
          branch_id: activeBranchId,
          type: 'dine_in',
          checkout_mode: selectedPaymentMethod,
          idempotency_key,
          note: null,
          items: lineSnap.map((line) => ({
            menu_item_id: line.menuItemId,
            quantity: line.quantity,
            variant_id: line.variantId,
            modifier_ids: line.modifierIds?.length ? line.modifierIds : [],
            note: null,
          })),
        }),
      });
      const json = (await res.json().catch(() => ({}))) as {
        message?: string;
        errors?: Record<string, string[]>;
        data?: { id?: string; order_number?: string; status?: string; awaiting_counter_payment?: boolean; checkout_mode?: string };
      };
      if (!res.ok) {
        const msg =
          json.errors?.order?.[0] ??
          json.message ??
          (typeof json === 'object' ? JSON.stringify(json) : 'Could not place order.');
        placeError = msg;
        return;
      }
      const d = json.data;
      trackingOrderNumber = d?.order_number ?? '';
      pendingPaymentTotal = Number.parseFloat(String((d as any)?.total_amount ?? totalSnap)) || totalSnap || 0;
      if (d?.status === 'canceled' || d?.status === 'voided') {
        orderStatus = 'canceled';
      } else if (d?.status && isPublicStatus(d.status)) {
        orderStatus = d.status;
      } else {
        orderStatus = 'received';
      }
      cart.clear();
      livePoll = true;
      if (d?.id) {
        trackedOrderId = d.id;
        appendGuestOrderHistory(sessionKey, {
          id: d.id,
          orderNumber: d.order_number ?? '',
          placedAt: new Date().toISOString(),
          lastStatus: typeof d.status === 'string' ? d.status : undefined,
          awaitingCounterPayment: !!d.awaiting_counter_payment,
        });
        historyBump++;
        if (d.checkout_mode === 'stripe_card' && d.awaiting_counter_payment) {
          view = 'card_pay';
          cardPayStep = 'loading';
          cardPayError = '';
          void initStripeCardPay(d.id);
        } else if (d.awaiting_counter_payment) {
          view = 'awaiting_pay';
          void buildCounterPayQr(d.id);
        } else {
          view = 'tracking';
        }
      } else {
        trackedOrderId = null;
        view = 'tracking';
        startMockStatusPoll();
      }
    } catch {
      placeError = 'Network error — check your connection and try again.';
    } finally {
      placing = false;
    }
  }

  function startMockStatusPoll() {
    livePoll = false;
    trackedOrderId = null;
    stopStatusPoll();
    const seq: PublicOrderStatus[] = ['received', 'preparing', 'ready', 'served'];
    let i = 0;
    statusPoll = setInterval(() => {
      i = Math.min(i + 1, seq.length - 1);
      orderStatus = seq[i];
      if (orderStatus === 'served') {
        stopStatusPoll();
        if (!hasSubmittedFeedback(sessionKey)) showFeedback = true;
      }
    }, 5200);
  }

  function applyGuestOrderFromServer(o: GuestOrderStatusPayload) {
    if (
      view === 'awaiting_pay' &&
      (o.awaiting_counter_payment === false || o.payment_status === 'paid')
    ) {
      view = 'tracking';
      counterQrDataUrl = '';
    }
    if (o.order_number) trackingOrderNumber = o.order_number;
    const st = o.status;
    if (st === 'canceled' || st === 'voided') {
      orderStatus = 'canceled';
      if (o.id) {
        updateGuestOrderHistoryStatus(sessionKey, o.id, st);
        if (o.awaiting_counter_payment === false || o.payment_status === 'paid') {
          updateGuestOrderHistoryFields(sessionKey, o.id, { awaitingCounterPayment: false });
        }
        historyBump++;
      }
      return;
    }
    if (st && isPublicStatus(st)) {
      orderStatus = st;
      if (o.id) {
        updateGuestOrderHistoryStatus(sessionKey, o.id, st);
        if (o.awaiting_counter_payment === false || o.payment_status === 'paid') {
          updateGuestOrderHistoryFields(sessionKey, o.id, { awaitingCounterPayment: false });
        }
        historyBump++;
      }
      if (st === 'served' && !hasSubmittedFeedback(sessionKey)) showFeedback = true;
    }
  }

  async function fetchGuestOrderStatusPayload(orderId: string): Promise<GuestOrderStatusPayload | null> {
    if (!apiSubdomain || !sessionToken || !tableLabel) return null;
    try {
      const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');
      const q = new URLSearchParams({ qr_token: sessionToken, table_id: tableLabel });
      if (effectiveBranchSub) q.set('branch_subdomain', effectiveBranchSub);
      const res = await fetch(
        `${api}/v1/storefront/${encodeURIComponent(apiSubdomain)}/orders/${encodeURIComponent(orderId)}?${q}`,
        { headers: { Accept: 'application/json' } },
      );
      if (!res.ok) return null;
      const json = (await res.json()) as { data?: GuestOrderStatusPayload };
      return json.data ?? null;
    } catch {
      return null;
    }
  }

  async function fetchOrderStatusOnce(orderId: string) {
    if ((view !== 'tracking' && view !== 'awaiting_pay') || !apiSubdomain || !sessionToken || !tableLabel) return;
    const d = await fetchGuestOrderStatusPayload(orderId);
    if (d) applyGuestOrderFromServer(d);
  }

  function closeHistorySheet() {
    stopHistoryDetailPoll();
    showHistorySheet = false;
    historyPanel = 'list';
    historyDetailEntry = null;
    historyDetailQrDataUrl = '';
    historyDetailCopyDone = false;
    historyDetailLoading = false;
  }

  function openHistorySheetFromHeader() {
    showCartSheet = false;
    historyPanel = 'list';
    historyDetailEntry = null;
    historyBump++;
    showHistorySheet = true;
  }

  async function openHistoryOrderDetail(entry: GuestOrderHistoryEntry) {
    stopHistoryDetailPoll();
    historyDetailEntry = entry;
    historyDetailOrderNumber = entry.orderNumber;
    historyDetailCopyDone = false;
    historyDetailQrDataUrl = '';
    historyPanel = 'detail';
    historyDetailLoading = true;

    const ls = entry.lastStatus;
    if (ls === 'canceled' || ls === 'voided') {
      historyDetailStatus = 'canceled';
    } else if (ls && isPublicStatus(ls)) {
      historyDetailStatus = ls;
    } else {
      historyDetailStatus = 'received';
    }

    const payload = await fetchGuestOrderStatusPayload(entry.id);
    historyDetailLoading = false;

    if (payload) {
      if (payload.order_number) historyDetailOrderNumber = payload.order_number;
      const pst = payload.status;
      if (pst === 'canceled' || pst === 'voided') {
        historyDetailStatus = 'canceled';
      } else if (pst && isPublicStatus(pst)) {
        historyDetailStatus = pst;
      }
      const paid = payload.payment_status === 'paid';
      const awaiting =
        payload.awaiting_counter_payment === true && !paid;
      updateGuestOrderHistoryFields(sessionKey, entry.id, {
        lastStatus: payload.status,
        awaitingCounterPayment: awaiting,
      });
      historyBump++;
      if (awaiting) {
        historyDetailQrDataUrl = await buildPayQrDataUrl(entry.id);
        historyDetailPoll = setInterval(() => {
          void refreshHistoryDetailFromServer(entry.id);
        }, 4000);
      }
    } else if (entry.awaitingCounterPayment) {
      historyDetailQrDataUrl = await buildPayQrDataUrl(entry.id);
      historyDetailPoll = setInterval(() => {
        void refreshHistoryDetailFromServer(entry.id);
      }, 4000);
    }
  }

  async function copyHistoryOrderNumber() {
    if (!historyDetailOrderNumber) return;
    try {
      await navigator.clipboard.writeText(historyDetailOrderNumber);
      historyDetailCopyDone = true;
      setTimeout(() => (historyDetailCopyDone = false), 2000);
    } catch {
      /* ignore */
    }
  }

  async function openTrackingFromHistory(entry: GuestOrderHistoryEntry) {
    closeHistorySheet();
    placeError = '';
    trackedOrderId = entry.id;
    trackingOrderNumber = entry.orderNumber;
    const ls = entry.lastStatus;
    if (ls === 'canceled' || ls === 'voided') {
      orderStatus = 'canceled';
    } else if (ls && isPublicStatus(ls)) {
      orderStatus = ls;
    } else {
      orderStatus = 'received';
    }
    livePoll = true;
    view = 'tracking';
    stopStatusPoll();
    await fetchOrderStatusOnce(entry.id);
  }

  function formatHistStatus(h: GuestOrderHistoryEntry): string {
    if (h.awaitingCounterPayment) return 'Awaiting payment';
    const s = h.lastStatus;
    if (!s || s === 'received') return 'Received';
    if (s === 'preparing') return 'Preparing';
    if (s === 'ready') return 'Ready';
    if (s === 'served') return 'Served';
    if (s === 'canceled' || s === 'voided') return 'Canceled';
    return s;
  }

  async function callWaiter() {
    assistBusy = true;
    assistToast = '';
    await new Promise((r) => setTimeout(r, 400));
    assistBusy = false;
    assistToast = 'Request sent — a team member will check on you.';
    const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');
    try {
      await fetch(`${api}/v1/customer/table-assist`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ session_key: sessionKey, table: tableLabel }),
      }).catch(() => {});
    } catch {
      /* endpoint not deployed yet — toast still shown for UX */
    }
  }

  async function submitFeedback() {
    if (feedbackStars < 1 || !trackedOrderId || !apiSubdomain || !sessionToken || !tableLabel) return;
    feedbackSending = true;
    feedbackError = '';
    try {
      const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');
      const u = new URL(
        `${api}/v1/storefront/${encodeURIComponent(apiSubdomain)}/orders/${encodeURIComponent(trackedOrderId)}/feedback`,
      );
      if (effectiveBranchSub) u.searchParams.set('branch_subdomain', effectiveBranchSub);
      const res = await fetch(u.toString(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          qr_token: sessionToken,
          table_id: tableLabel,
          rating: feedbackStars,
          comment: feedbackComment.trim() || null,
        }),
      });

      const json = (await res.json().catch(() => ({}))) as {
        message?: string;
        errors?: Record<string, string[]>;
      };

      if (!res.ok) {
        feedbackError =
          json.errors?.rating?.[0] ??
          json.errors?.comment?.[0] ??
          json.message ??
          'Could not submit feedback. Please try again.';
        return;
      }

      markFeedbackSubmitted(sessionKey);
      showFeedback = false;
      feedbackComment = '';
      feedbackStars = 0;
    } catch {
      feedbackError = 'Network error while submitting feedback.';
    } finally {
      feedbackSending = false;
    }
  }

  function addUpsell(it: StorefrontItem) {
    const mods = defaultModifierSelection(it);
    cart.add(buildCartLine(it, currency, null, mods));
  }

  function upsellQtyInCart(itemId: string): number {
    return cartQtyByMenuItem[itemId] ?? 0;
  }

  let menuSearch = '';

  $: searchFilteredCategories = menuSearch.trim()
    ? filteredCategories
        .map((c) => ({
          ...c,
          items: (c.items ?? []).filter((i) =>
            i.name.toLowerCase().includes(menuSearch.trim().toLowerCase()),
          ),
        }))
        .filter((c) => (c.items ?? []).length > 0)
    : filteredCategories;

  function quickAddOrOpenItem(item: StorefrontItem) {
    if (item.modifier_groups.length > 0 || item.variants.length >= 1) {
      openItem(item);
    } else {
      cart.add(buildCartLine(item, currency, null, []));
    }
  }

  function cartDecByItemId(itemId: string) {
    const line = [...lineSnap].reverse().find((l) => String(l.menuItemId ?? '') === itemId);
    if (line) cartDecQty(line);
  }

  const TRACK_LABELS: Record<string, string> = {
    received: 'Order Received',
    preparing: 'Being Prepared',
    ready: 'Ready to Serve!',
    served: 'Enjoy your meal!',
    canceled: 'Order Canceled',
  };
  const TRACK_DESCS: Record<string, string> = {
    received: 'Your order has been sent to the kitchen.',
    preparing: 'The kitchen is working on your order.',
    ready: 'Your order is ready! A server will bring it shortly.',
    served: 'We hope you enjoyed your meal. Thank you!',
    canceled: 'This order was canceled.',
  };
</script>

<div class="go">
  <header class="go-head">
    <div class="go-head-row">
      <div class="go-brand">
        {#if tenantInfo?.logo_path}
          <img src={tenantInfo.logo_path} alt="" class="go-logo" />
        {:else}
          <div class="go-logo-ph">{(tenantInfo?.name ?? '?').charAt(0)}</div>
        {/if}
        <div>
          <h1 class="go-title">{tenantInfo?.name ?? 'Menu'}</h1>
          {#if resolvedTableName}
            <p class="go-table">Table {resolvedTableName} · Dine-in</p>
          {:else if tableLabel}
            <p class="go-table">Dine-in</p>
          {:else}
            <p class="go-table go-table--muted">Scan QR to order</p>
          {/if}
        </div>
      </div>
      <button
        type="button"
        class="go-head-hist"
        on:click={openHistorySheetFromHeader}
        aria-label="Order history"
      >
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path
            d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"
            stroke="currentColor"
            stroke-width="2.2"
            stroke-linecap="round"
          />
        </svg>
      </button>
    </div>
    {#if view === 'menu'}
      <div class="go-search">
        <svg class="go-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <circle cx="11" cy="11" r="8" stroke="currentColor" stroke-width="2.5" />
          <path d="M21 21l-4.3-4.3" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" />
        </svg>
        <input
          class="go-search-input"
          type="search"
          bind:value={menuSearch}
          placeholder="Search dishes…"
          aria-label="Search menu items"
        />
      </div>
    {/if}
  </header>

  {#if view === 'menu'}
    {#if branchesList.length > 1 && !effectiveBranchSub}
      <nav class="go-branches" aria-label="Location">
        {#each branchesList as br (br.id)}
          <button
            type="button"
            class="go-pill"
            class:go-pill--on={br.id === activeBranchId}
            on:click={() => { activeBranchId = br.id; }}
          >
            {br.name}
          </button>
        {/each}
      </nav>
    {/if}

    <nav class="go-cats" aria-label="Categories">
      <div class="go-cats-inner">
        <button
          type="button"
          class="go-cat-pill"
          class:go-cat-pill--on={activeCategoryId === null}
          aria-current={activeCategoryId === null ? 'true' : undefined}
          on:click={() => (activeCategoryId = null)}
        >All</button>
        {#each visibleCategories as c (c.id)}
          <button
            type="button"
            class="go-cat-pill"
            class:go-cat-pill--on={activeCategoryId === c.id}
            aria-current={activeCategoryId === c.id ? 'true' : undefined}
            on:click={() => { activeCategoryId = c.id; scrollToCategory(c.id); }}
          >{c.name}</button>
        {/each}
      </div>
    </nav>

    <main class="go-main">
      {#each searchFilteredCategories as category (category.id)}
        <section class="go-sec" id="go-cat-{category.id}">
          {#if activeCategoryId === null}
            <div class="go-sec-label">{category.name}</div>
          {/if}
          {#each category.items as item (item.id)}
            {@const qtyInCart = cartQtyByMenuItem[item.id] ?? 0}
            <div class="go-item-row">
              <button type="button" class="go-item-info" on:click={() => openItem(item)}>
                {#if imgUrl(item.image_path)}
                  <img src={imgUrl(item.image_path)} alt="" class="go-item-thumb" loading="lazy" decoding="async" />
                {:else}
                  <div class="go-item-thumb go-item-thumb--ph" aria-hidden="true">
                    <span>{item.name.split(' ').slice(0, 2).map((w) => w[0]).join('')}</span>
                  </div>
                {/if}
                <div class="go-item-text">
                  <div class="go-item-name">{item.name}</div>
                  {#if item.modifier_groups.length > 0 || item.variants.length >= 1}
                    <span class="go-item-customize">Customize</span>
                  {/if}
                  {#if item.description}
                    <div class="go-item-desc">{item.description}</div>
                  {/if}
                  <div class="go-item-price">
                    {#if item.variants.length >= 1}<span class="go-from">From </span>{/if}{formatPrice(displayItemFromPrice(item), currency)}
                  </div>
                </div>
              </button>
              <div class="go-item-ctrl">
                {#if qtyInCart === 0}
                  <button type="button" class="go-item-add" on:click={() => quickAddOrOpenItem(item)} aria-label="Add {item.name}">+</button>
                {:else}
                  <button type="button" class="go-item-btn go-item-btn--dec" on:click={() => cartDecByItemId(item.id)} aria-label="Remove one {item.name}">−</button>
                  <span class="go-item-qty-num">{qtyInCart}</span>
                  <button type="button" class="go-item-btn go-item-btn--inc" on:click={() => quickAddOrOpenItem(item)} aria-label="Add another {item.name}">+</button>
                {/if}
              </div>
            </div>
          {/each}
        </section>
      {/each}
    </main>

    {#if countSnap > 0}
      <div class="go-fab-wrap">
        <button type="button" class="go-fab" on:click={() => (showCartSheet = true)} aria-label="Open cart">
          <div class="go-fab-count" aria-hidden="true">{countSnap}</div>
          <span class="go-fab-label">View Cart</span>
          <span class="go-fab-total">{formatPrice(totalSnap, currency)}</span>
        </button>
      </div>
    {/if}
  {:else if view === 'checkout'}
    <div class="go-view" in:fly={{ y: 16, duration: 320, easing: cubicOut }}>
      <div class="go-view-header go-view-header--slate">
        <button type="button" class="go-view-back" on:click={() => (view = 'menu')}>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
        </button>
        <span class="go-view-title">Review Order</span>
      </div>
      <div class="go-view-body">
        {#if placeError}
          <p class="go-err" role="alert">{placeError}</p>
        {/if}

        <!-- Items summary -->
        <div class="go-checkout-card">
          <div class="go-checkout-card__label">Your Items</div>
          {#each lineSnap as line (line.id)}
            <div class="go-checkout-line">
              <span>{line.quantity}× {line.name}{line.variantLabel ? ` (${line.variantLabel})` : ''}</span>
              <span class="go-checkout-line-price">{formatPrice(lineSubtotal(line), currency)}</span>
            </div>
          {/each}
          <div class="go-checkout-divider"></div>
          <div class="go-checkout-total-row">
            <span>Estimated total</span>
            <strong>{formatPrice(totalSnap, currency)}</strong>
          </div>
        </div>

        <!-- Upsell -->
        {#if upsellItems.length > 0}
          <div class="go-checkout-card">
            <div class="go-checkout-card__label">Add to your order</div>
            <div class="go-upsell-row">
              {#each upsellItems as u (u.id)}
                {@const inCartQty = upsellQtyInCart(u.id)}
                <button type="button" class="go-upsell-card" class:go-upsell-card--in={inCartQty > 0} on:click={() => addUpsell(u)}>
                  {#if imgUrl(u.image_path)}<img src={imgUrl(u.image_path)} alt="" loading="lazy" />{/if}
                  <span>{u.name}</span>
                  <span class="go-upsell-price">+{formatPrice(displayItemFromPrice(u), currency)}</span>
                  {#if inCartQty > 0}<span class="go-upsell-in">In cart ×{inCartQty}</span>{/if}
                </button>
              {/each}
            </div>
          </div>
        {/if}

        <!-- Payment method -->
        {#if enableCashier || enableCard}
          <div class="go-checkout-card">
            <div class="go-checkout-card__label">Payment Method</div>
            <div class="go-pay-options">
              {#if enableCashier}
                <button
                  type="button"
                  class="go-pay-opt"
                  class:go-pay-opt--on={selectedPaymentMethod === 'counter_cash'}
                  on:click={() => (selectedPaymentMethod = 'counter_cash')}
                >
                  <div class="go-pay-opt__radio" class:go-pay-opt__radio--on={selectedPaymentMethod === 'counter_cash'}>
                    {#if selectedPaymentMethod === 'counter_cash'}<div class="go-pay-opt__radio-dot"></div>{/if}
                  </div>
                  <div>
                    <div class="go-pay-opt__label">Pay at Counter</div>
                    <div class="go-pay-opt__desc">Show QR to staff to collect payment</div>
                  </div>
                </button>
              {/if}
              {#if enableCard}
                <button
                  type="button"
                  class="go-pay-opt"
                  class:go-pay-opt--on={selectedPaymentMethod === 'stripe_card'}
                  on:click={() => (selectedPaymentMethod = 'stripe_card')}
                >
                  <div class="go-pay-opt__radio" class:go-pay-opt__radio--on={selectedPaymentMethod === 'stripe_card'}>
                    {#if selectedPaymentMethod === 'stripe_card'}<div class="go-pay-opt__radio-dot"></div>{/if}
                  </div>
                  <div>
                    <div class="go-pay-opt__label">Pay by Card</div>
                    <div class="go-pay-opt__desc">Stripe · Visa · Mastercard</div>
                  </div>
                </button>
              {/if}
            </div>
          </div>
        {:else}
          <div class="go-checkout-card">
            <p class="go-hint" style="margin:0;">Pay at the counter before your order is sent to the kitchen.</p>
          </div>
        {/if}
      </div>
      <div class="go-view-footer">
        <button type="button" class="go-cta go-cta--full" disabled={placing || lineSnap.length === 0} on:click={placeOrder}>
          {placing ? 'Placing…' : selectedPaymentMethod === 'stripe_card' ? 'Continue to payment' : `Place Order · ${formatPrice(totalSnap, currency)}`}
        </button>
      </div>
    </div>
  {:else if view === 'awaiting_pay'}
    <div class="go-view" in:fly={{ y: 16, duration: 320, easing: cubicOut }}>
      <div class="go-view-header go-view-header--slate">
        <span class="go-view-title">Pay at Counter</span>
        <span class="go-view-subtitle">Show this QR to the cashier</span>
      </div>
      <div class="go-view-body go-view-body--centered">
        <div class="go-qr-card">
          {#if counterQrDataUrl}
            <div class="go-qr-wrap">
              <img src={counterQrDataUrl} alt="" class="go-qr-img" width="180" height="180" />
            </div>
          {:else}
            <div class="go-qr-placeholder" aria-hidden="true">
              <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#DEDBD3" stroke-width="1.5">
                <path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/>
                <path d="M14 14h2v2h-2zM18 14h2v6h-6v-2M14 18h2"/>
              </svg>
            </div>
          {/if}
          {#if trackingOrderNumber}
            <div class="go-qr-num-label">Order Number</div>
            <div class="go-qr-num">#{trackingOrderNumber}</div>
            <button type="button" class="go-qr-copy" on:click={copyOrderNumberForCounter}>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
              {counterCopyDone ? 'Copied!' : 'Copy order number'}
            </button>
          {/if}
        </div>
        <div class="go-await-tip">
          <p>Hand this screen to the cashier or show them your order number to collect payment.</p>
        </div>
        <div class="go-await-wait-row">
          <span class="go-await-dot"></span>
          <span class="go-await-wait">
            {#if isGuestEchoAvailable()}
              Waiting for payment confirmation…
            {:else}
              Checking payment status every few seconds…
            {/if}
          </span>
        </div>
      </div>
    </div>
  {:else if view === 'card_pay'}
    <div class="go-view" in:fly={{ y: 16, duration: 320, easing: cubicOut }}>
      <div class="go-view-header go-view-header--slate">
        <button type="button" class="go-view-back" on:click={() => { view = 'awaiting_pay'; if (trackedOrderId) void buildCounterPayQr(trackedOrderId); }}>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
        </button>
        <span class="go-view-title">Card Payment</span>
      </div>
      <div class="go-view-body">
      <h2 class="go-h2" style="display:none;">Card Payment</h2>
      {#if trackingOrderNumber}
        <p class="go-order-no go-order-no--big">Order #{trackingOrderNumber}</p>
      {/if}

      <div
        id="stripe-payment-element"
        class="go-stripe-el"
        class:go-stripe-el--hidden={cardPayStep === 'loading' || cardPayStep === 'error'}
      ></div>

      {#if cardPayStep === 'loading'}
        <div class="go-card-loading">
          <div class="go-spinner-ring"></div>
          <p class="go-muted">Setting up payment form…</p>
        </div>
      {:else if cardPayStep === 'error'}
        <p class="go-err" role="alert">{cardPayError}</p>
        <p class="go-hint">You can pay at the counter instead — tell staff your order number.</p>
        <button
          type="button"
          class="go-ghost"
          on:click={() => {
            view = 'awaiting_pay';
            if (trackedOrderId) void buildCounterPayQr(trackedOrderId);
          }}
        >
          Switch to pay at counter
        </button>
      {:else}
        {#if cardPayError}
          <p class="go-err" role="alert">{cardPayError}</p>
        {/if}
        <div class="go-total-row">
          <span>Total to pay</span>
          <strong>{formatPrice(pendingPaymentTotal > 0 ? pendingPaymentTotal : totalSnap, currency)}</strong>
        </div>
        <button
          type="button"
          class="go-cta"
          disabled={cardPayStep !== 'ready'}
          on:click={confirmCardPay}
        >
          {cardPayStep === 'paying' || cardPayStep === 'confirming' ? 'Processing…' : 'Pay now'}
        </button>
      {/if}
      </div>
    </div>
  {:else}
    <div class="go-view" in:fade={{ duration: 220 }}>
      <div class="go-track-header" style="background: #E34234;">
        <div class="go-track-eyebrow">ORDER STATUS</div>
        <div class="go-track-status-name">{TRACK_LABELS[orderStatus] ?? 'Order Status'}</div>
        <div class="go-track-status-desc">{TRACK_DESCS[orderStatus] ?? ''}</div>
      </div>
      <div class="go-view-body">
        {#if orderStatus === 'canceled'}
          <div class="go-track-card">
            <p class="go-canceled" role="status">This order was canceled. Place a new order from the menu if you still need items.</p>
          </div>
        {:else}
          <div class="go-track-card">
            {#each ORDER_STEPS.filter((s) => s.id !== 'served') as step, i (step.id)}
              {@const si = stepIndex(orderStatus)}
              {@const done = i <= si}
              {@const active = step.id === orderStatus}
              <div class="go-track-step">
                <div class="go-track-step-left">
                  <div class="go-track-dot" class:go-track-dot--done={done} class:go-track-dot--active={active}>
                    {#if done}
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                    {:else}
                      <div class="go-track-dot-inner"></div>
                    {/if}
                  </div>
                  {#if i < ORDER_STEPS.filter((s) => s.id !== 'served').length - 1}
                    <div class="go-track-line" class:go-track-line--done={i < si}></div>
                  {/if}
                </div>
                <div class="go-track-step-body">
                  <div class="go-track-step-label" class:go-track-step-label--done={done}>{step.label}</div>
                  {#if active}
                    <div class="go-track-step-active">
                      <span class="go-track-pulse"></span> In progress…
                    </div>
                  {/if}
                </div>
              </div>
            {/each}
          </div>
        {/if}

        <div class="go-track-card go-track-card--info">
          {#if trackingOrderNumber}
            <div class="go-track-info-row">
              <span class="go-track-info-key">Order #</span>
              <span class="go-track-info-val">{trackingOrderNumber}</span>
            </div>
            <div class="go-track-divider"></div>
          {/if}
          <div class="go-track-info-row">
            <span class="go-track-info-key">Mode</span>
            <span class="go-track-info-val">
              {#if livePoll}
                {isGuestEchoAvailable() ? 'Live updates' : 'Polling every ~12s'}
              {:else}
                Demo mode
              {/if}
            </span>
          </div>
        </div>

        {#if assistToast}
          <p class="go-toast" role="status">{assistToast}</p>
        {/if}

        <button type="button" class="go-assist" disabled={assistBusy} on:click={callWaiter}>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"/></svg>
          {assistBusy ? 'Sending…' : 'Call a Waiter'}
        </button>

        <button type="button" class="go-ghost" on:click={() => (view = 'menu')}>Order more items</button>
      </div>
    </div>
  {/if}
</div>

{#if showModal && selectedItem}
  <div class="go-overlay" role="presentation" transition:fade={{ duration: 180 }}></div>
  <div class="go-dialog-wrap" transition:fade={{ duration: 180 }}>
    <div class="go-dialog" transition:fly={{ y: 28, duration: 280, easing: cubicOut }}>
      <button type="button" class="go-x" on:click={closeModal} aria-label="Close">×</button>
      {#if imgUrl(selectedItem.image_path)}
        <img class="go-dialog-img" src={imgUrl(selectedItem.image_path)} alt="" />
      {/if}
      <div class="go-dialog-body">
        <h2 class="go-dialog-title">{selectedItem.name}</h2>
        {#if selectedItem.description}
          <p class="go-dialog-desc">{selectedItem.description}</p>
        {/if}

        {#if selectedItem.variants.length > 0}
          <p class="go-label">Size / variant</p>
          <div class="go-vars">
            <label class="go-var" class:go-var--on={selectedVariantId === ''}>
              <input type="radio" name="go-var" bind:group={selectedVariantId} value="" />
              <span>Original</span>
              <span>{formatPrice(Number(selectedItem.base_price), currency)}</span>
            </label>
            {#each selectedItem.variants as v (v.id)}
              {@const vUnit = priceForItem(selectedItem, v)}
              <label class="go-var" class:go-var--on={selectedVariantId === v.id}>
                <input type="radio" name="go-var" bind:group={selectedVariantId} value={v.id} />
                <span>{v.name}</span>
                <span>{formatPrice(vUnit, currency)}</span>
              </label>
            {/each}
          </div>
        {/if}

        {#each selectedItem.modifier_groups as g (g.id)}
          <div class="go-mod-group">
            <p class="go-label">
              {g.name}
              {#if g.is_required}<span class="go-req">Required</span>{/if}
              <span class="go-mod-hint">
                {#if g.max_selections === 1 && g.min_selections >= 1}
                  Pick 1
                {:else}
                  Choose {g.min_selections}{#if g.max_selections !== g.min_selections}–{g.max_selections}{/if}
                {/if}
              </span>
            </p>
            <div class="go-mod-list" class:go-mod-list--row={g.max_selections === 1}>
              {#each g.modifiers as m (m.id)}
                <button
                  type="button"
                  class="go-mod"
                  class:go-mod--on={selectedModifierIds.includes(m.id)}
                  on:click={() => toggleModifier(g, m.id)}
                >
                  <span class="go-mod-name">{m.name}</span>
                  {#if Number(m.price_adjustment) !== 0}
                    <span class="go-mod-price"
                      >{Number(m.price_adjustment) > 0 ? '+' : ''}{formatPrice(Number(m.price_adjustment), currency)}</span
                    >
                  {/if}
                </button>
              {/each}
            </div>
            {#if selectedCountInGroup(g) < g.min_selections}
              <p class="go-mod-warn">Select at least {g.min_selections} in this group.</p>
            {/if}
          </div>
        {/each}

        {#if modifierError}
          <p class="go-mod-err" role="alert">{modifierError}</p>
        {/if}

        <div class="go-dialog-total">
          <span>Item total</span>
          <strong>{formatPrice(modalPreviewUnit, currency)}</strong>
        </div>

        <button type="button" class="go-cta go-cta--full" on:click={addToCartFromModal}>Add to cart</button>
      </div>
    </div>
  </div>
{/if}

{#if showCartSheet}
  <div class="go-overlay" role="presentation" transition:fade={{ duration: 180 }}></div>
  <aside class="go-bottom-sheet" transition:fly={{ y: 400, duration: 280, easing: cubicOut }}>
    <div class="go-sheet-drag"></div>
    <div class="go-sheet-head">
      <h2>Your Cart</h2>
      <button type="button" class="go-x" on:click={() => (showCartSheet = false)} aria-label="Close cart">×</button>
    </div>
    <ul class="go-lines">
      {#each lineSnap as line (line.id)}
        <li class="go-line">
          <div class="go-line-info">
            <span class="go-line-name">{line.name}</span>
            {#if line.variantLabel}<span class="go-line-var">{line.variantLabel}</span>{/if}
            {#if line.modifierSummary}<span class="go-line-mod">+ {line.modifierSummary}</span>{/if}
            <span class="go-line-sub">{formatPrice(lineSubtotal(line), currency)}</span>
          </div>
          <div class="go-line-qty">
            <button type="button" class="go-line-qty-btn" aria-label="Decrease quantity" on:click|stopPropagation={() => cartDecQty(line)}>−</button>
            <span class="go-line-qty-num">{line.quantity}</span>
            <button type="button" class="go-line-qty-btn go-line-qty-btn--inc" aria-label="Increase quantity" on:click|stopPropagation={() => cartIncQty(line)}>+</button>
          </div>
        </li>
      {/each}
    </ul>
    <!-- Upsell -->
    {#if upsellItems.length > 0}
      <div class="go-cart-upsell">
        <div class="go-cart-upsell__label">Add to your order</div>
        <div class="go-upsell-row">
          {#each upsellItems.slice(0, 4) as u (u.id)}
            {@const inCartQty = upsellQtyInCart(u.id)}
            <button type="button" class="go-upsell-card" class:go-upsell-card--in={inCartQty > 0} on:click={() => addUpsell(u)}>
              {#if imgUrl(u.image_path)}<img src={imgUrl(u.image_path)} alt="" loading="lazy" />{/if}
              <span>{u.name}</span>
              <span class="go-upsell-price">+{formatPrice(Number(u.base_price), currency)}</span>
            </button>
          {/each}
        </div>
      </div>
    {/if}
    <div class="go-sheet-foot">
      <div class="go-total-row"><span>Subtotal</span><strong>{formatPrice(totalSnap, currency)}</strong></div>
      <button type="button" class="go-cta go-cta--full" on:click={openCheckout}>Proceed to Checkout</button>
    </div>
  </aside>
{/if}

{#if showHistorySheet}
  <div
    class="go-overlay go-overlay--hist"
    role="presentation"
    on:click={closeHistorySheet}
    transition:fade={{ duration: 180 }}
  ></div>
  <aside class="go-bottom-sheet go-bottom-sheet--hist" transition:fly={{ y: 400, duration: 280, easing: cubicOut }}>
    {#if historyPanel === 'list'}
      <div class="go-sheet-head">
        <h2>Your orders</h2>
        <button type="button" class="go-x" on:click={closeHistorySheet} aria-label="Close order history"
          >×</button
        >
      </div>
      <div class="go-hist-sheet-scroll">
        <p class="go-hist-hint go-hist-hint--sheet">Only this device remembers orders you placed from this QR link.</p>
        {#if orderHistory.length === 0}
          <p class="go-muted go-hist-empty">No orders yet.</p>
        {:else}
          <ul class="go-hist-list go-hist-list--sheet">
            {#each orderHistory as h (h.id)}
              <li>
                <button type="button" class="go-hist-row" on:click={() => void openHistoryOrderDetail(h)}>
                  <span class="go-hist-left">
                    <span class="go-hist-icn" aria-hidden="true">
                      {#if h.awaitingCounterPayment}
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M3 10h18M6 6h12a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2z" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                      {:else if h.lastStatus === 'canceled' || h.lastStatus === 'voided'}
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                      {:else if h.lastStatus === 'served'}
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M5 13l4 4L19 7" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                      {:else}
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 6v6l4 2" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/></svg>
                      {/if}
                    </span>
                    <span class="go-hist-main">
                      <span class="go-hist-no">Order #{h.orderNumber}</span>
                      <span class="go-hist-time">{new Date(h.placedAt).toLocaleString()}</span>
                    </span>
                  </span>
                  <span class="go-hist-right">
                    <span class="go-hist-st">{formatHistStatus(h)}</span>
                    <span class="go-hist-go" aria-hidden="true">
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M9 6l6 6-6 6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                  </span>
                </button>
              </li>
            {/each}
          </ul>
        {/if}
      </div>
    {:else if historyDetailEntry}
      <div class="go-sheet-head go-sheet-head--sub">
        <button
          type="button"
          class="go-hist-back"
          on:click={() => {
            stopHistoryDetailPoll();
            historyPanel = 'list';
            historyDetailEntry = null;
            historyDetailQrDataUrl = '';
          }}>← Orders</button
        >
        <button type="button" class="go-x" on:click={closeHistorySheet} aria-label="Close order history">×</button>
      </div>
      <div class="go-hist-sheet-scroll go-hist-detail">
        <h2 class="go-h2 go-hist-detail-title">Order status</h2>
        {#if historyDetailOrderNumber}
          <p class="go-order-no go-order-no--big">#{historyDetailOrderNumber}</p>
          <button type="button" class="go-ghost go-await-copy" on:click={copyHistoryOrderNumber}>
            {historyDetailCopyDone ? 'Copied' : 'Copy order number'}
          </button>
        {/if}
        {#if historyDetailLoading}
          <p class="go-muted">Loading…</p>
        {:else if historyDetailStatus === 'canceled'}
          <p class="go-canceled" role="status">
            This order was canceled. Place a new order from the menu if you still need items.
          </p>
        {:else}
          <ol class="go-stepper">
            {#each ORDER_STEPS as step, i (step.id)}
              <li
                class="go-step"
                class:go-step--done={i <= stepIndex(historyDetailStatus)}
                class:go-step--current={step.id === historyDetailStatus}
              >
                <span class="go-dot"></span>
                <span class="go-step-label">{step.label}</span>
              </li>
            {/each}
          </ol>
        {/if}
        {#if historyDetailQrDataUrl}
          <div class="go-qr-wrap">
            <img src={historyDetailQrDataUrl} alt="" class="go-qr-img" width="240" height="240" />
          </div>
          <p class="go-qr-caption">Staff: scan with POS camera or enter the order number above.</p>
          <p class="go-await-wait">
            {#if isGuestEchoAvailable()}
              This screen will update after payment.
            {:else}
              Checking payment status — this will update after the cashier completes payment.
            {/if}
          </p>
        {/if}
        <button
          type="button"
          class="go-cta go-cta--full"
          on:click={() => {
            if (historyDetailEntry) void openTrackingFromHistory(historyDetailEntry);
          }}>Open live tracking</button
        >
      </div>
    {/if}
  </aside>
{/if}

{#if showFeedback}
  <div class="go-overlay" transition:fade={{ duration: 180 }}></div>
  <div class="go-feedback" transition:fly={{ y: 20, duration: 280, easing: cubicOut }}>
    <div class="go-feedback-head">
      <div class="go-feedback-head__title">How was your experience?</div>
      <div class="go-feedback-head__sub">Your feedback helps us improve</div>
    </div>
    <div class="go-feedback-body">
      <p class="go-feedback-sub">Tap to rate your meal</p>
      <div class="go-stars" role="group" aria-label="Rating">
        {#each [1, 2, 3, 4, 5] as n}
          <button type="button" class="go-star" class:go-star--on={feedbackStars >= n} on:click={() => (feedbackStars = n)}>{'★'}</button>
        {/each}
      </div>
      {#if feedbackStars > 0}
        <p class="go-stars-label">{['','Poor','Fair','Good','Great','Excellent!'][feedbackStars]}</p>
      {/if}
      <label class="go-fb-label">
        <textarea
          class="go-fb-textarea"
          bind:value={feedbackComment}
          rows="3"
          maxlength="400"
          placeholder="Tell us more (optional)…"
        ></textarea>
      </label>
      {#if feedbackError}
        <p class="go-err" role="alert">{feedbackError}</p>
      {/if}
      <button type="button" class="go-cta go-cta--full" disabled={feedbackStars < 1 || feedbackSending} on:click={submitFeedback}>
        {feedbackSending ? 'Thanks!' : 'Submit Feedback'}
      </button>
      <button type="button" class="go-ghost" on:click={() => (showFeedback = false)}>Skip for now</button>
    </div>
  </div>
{/if}

<style>
  .go {
    min-height: 100vh;
    background: #F0EEE9;
    color: #1a1a1a;
    font-family: system-ui, -apple-system, sans-serif;
    padding-bottom: 100px;
  }
  .go-head {
    position: sticky;
    top: 0;
    z-index: 30;
    background: #E34234;
    padding: 14px 18px 16px;
    color: white;
  }
  .go-head-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
  }
  .go-brand {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    flex: 1;
  }
  .go-head-hist {
    flex-shrink: 0;
    width: 36px;
    height: 36px;
    border-radius: 10px;
    border: none;
    background: rgba(255, 255, 255, 0.18);
    color: white;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    touch-action: manipulation;
    -webkit-tap-highlight-color: transparent;
  }
  .go-head-hist:active {
    opacity: 0.8;
  }
  .go-search {
    background: rgba(255, 255, 255, 0.18);
    border-radius: 12px;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 9px 14px;
  }
  .go-search-icon {
    color: rgba(255, 255, 255, 0.75);
    flex-shrink: 0;
  }
  .go-search-input {
    border: none;
    outline: none;
    background: transparent;
    color: white;
    font-family: inherit;
    font-size: 13px;
    font-weight: 600;
    flex: 1;
    width: 100%;
  }
  .go-search-input::placeholder {
    color: rgba(255, 255, 255, 0.65);
  }
  .go-search-input::-webkit-search-cancel-button {
    filter: invert(1);
  }
  .go-logo,
  .go-logo-ph {
    width: 36px;
    height: 36px;
    border-radius: 12px;
    object-fit: cover;
  }
  .go-logo-ph {
    display: flex;
    align-items: center;
    justify-content: center;
    background: white;
    color: #e34234;
    font-weight: 900;
    border-radius: 10px;
  }
  .go-logo {
    border-radius: 10px;
    object-fit: cover;
  }
  .go-title {
    margin: 0;
    font-size: 15px;
    font-weight: 900;
    color: white;
  }
  .go-table {
    margin: 2px 0 0;
    font-size: 11px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.8);
  }
  .go-table--muted {
    color: rgba(255, 255, 255, 0.6);
  }

  .go-branches {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    max-width: 960px;
    margin: 0 auto;
    padding: 10px 18px 0;
  }
  .go-pill {
    border: 1px solid rgba(0, 0, 0, 0.08);
    background: #fff;
    border-radius: 999px;
    padding: 8px 14px;
    font-size: 0.8rem;
    font-weight: 800;
    cursor: pointer;
  }
  .go-pill--on {
    border-color: #e34234;
    color: #e34234;
    background: rgba(227, 66, 52, 0.06);
  }

  .go-hist-hint {
    margin: 0 0 12px;
    font-size: 0.8rem;
    font-weight: 600;
    color: #9ca3af;
    line-height: 1.35;
  }
  .go-hist-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
  }
  .go-hist-row {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 14px;
    border-radius: 14px;
    border: 1px solid rgba(0, 0, 0, 0.08);
    background: #fff;
    font: inherit;
    cursor: pointer;
    text-align: left;
    transition: transform 0.12s ease, box-shadow 0.12s ease;
  }
  .go-hist-row:hover {
    transform: translateY(-1px);
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.06);
  }
  .go-hist-no {
    font-size: 0.9rem;
    font-weight: 900;
    color: #1a1a1a;
  }
  .go-hist-left {
    min-width: 0;
    display: inline-flex;
    align-items: center;
    gap: 10px;
  }
  .go-hist-main {
    min-width: 0;
    display: inline-flex;
    flex-direction: column;
    gap: 2px;
  }
  .go-hist-time {
    font-size: 0.72rem;
    font-weight: 700;
    color: #9ca3af;
    line-height: 1.25;
  }
  .go-hist-right {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
  }
  .go-hist-icn {
    width: 28px;
    height: 28px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: rgba(227, 66, 52, 0.1);
    color: #e34234;
    flex-shrink: 0;
  }
  .go-hist-st {
    font-size: 0.8rem;
    font-weight: 800;
    color: #e34234;
    background: rgba(227, 66, 52, 0.1);
    border-radius: 999px;
    padding: 4px 8px;
    flex-shrink: 0;
  }
  .go-hist-go {
    color: #9ca3af;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
  .go-hist-hint--sheet {
    margin-top: 0;
  }
  .go-hist-empty {
    margin: 8px 0 0;
  }
  .go-hist-list--sheet {
    padding: 0;
  }
  .go-hist-sheet-scroll {
    flex: 1;
    min-height: 0;
    overflow: auto;
    padding: 12px 18px 24px;
    -webkit-overflow-scrolling: touch;
  }
  .go-sheet-head--sub {
    padding: 12px 14px 12px 18px;
  }
  .go-hist-back {
    border: none;
    background: none;
    font: inherit;
    font-weight: 800;
    cursor: pointer;
    color: #e34234;
    font-size: 0.95rem;
    padding: 4px 0;
  }
  .go-hist-detail-title {
    margin: 0 0 8px;
  }
  .go-hist-detail .go-cta {
    margin-top: 8px;
  }

  /* Category pill nav */
  .go-cats {
    position: sticky;
    top: 96px;
    z-index: 25;
    background: white;
    border-bottom: 1px solid #DEDBD3;
  }
  .go-cats-inner {
    display: flex;
    gap: 6px;
    overflow-x: auto;
    padding: 10px 14px;
    scrollbar-width: none;
    -ms-overflow-style: none;
  }
  .go-cats-inner::-webkit-scrollbar { display: none; }
  .go-cat-pill {
    flex-shrink: 0;
    padding: 6px 14px;
    border-radius: 999px;
    border: 2px solid transparent;
    background: #F0EEE9;
    color: #858481;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    white-space: nowrap;
    transition: all 0.15s;
  }
  .go-cat-pill--on {
    border-color: #e34234;
    background: #fef4f2;
    color: #e34234;
  }

  .go-main {
    padding: 12px 14px 32px;
  }
  .go-sec {
    margin-bottom: 8px;
  }
  .go-sec-label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: #858481;
    padding: 10px 4px 6px;
  }

  /* Horizontal item rows */
  .go-item-row {
    background: var(--color-surface-pure);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: 18px;
    overflow: hidden;
    display: flex;
    align-items: stretch;
    margin-bottom: 8px;
    box-shadow: var(--shadow-xs);
    transition: box-shadow 0.15s, transform 0.15s;
  }
  .go-item-row:hover { box-shadow: var(--shadow-sm); }
  .go-item-info {
    flex: 1;
    display: flex;
    align-items: stretch;
    background: none;
    border: none;
    cursor: pointer;
    padding: 0;
    font-family: inherit;
    text-align: left;
    min-width: 0;
  }
  .go-item-thumb {
    width: 80px;
    height: 80px;
    flex-shrink: 0;
    object-fit: cover;
    display: block;
  }
  .go-item-thumb--ph {
    width: 80px;
    height: 80px;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 22px;
    font-weight: 900;
    color: #858481;
    background: #E8E5DF;
    user-select: none;
  }
  .go-item-text {
    flex: 1;
    padding: 10px 12px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    min-width: 0;
  }
  .go-item-name {
    font-size: 13px;
    font-weight: 800;
    line-height: 1.3;
    margin-bottom: 3px;
    color: #1a1a1a;
  }
  .go-item-customize {
    align-self: flex-start;
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #e34234;
    background: rgba(227, 66, 52, 0.1);
    padding: 3px 7px;
    border-radius: 6px;
    margin: 0 0 6px 0;
  }
  .go-item-desc {
    font-size: 11px;
    color: #858481;
    font-weight: 500;
    line-height: 1.4;
    margin-bottom: 6px;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }
  .go-item-price {
    font-size: 14px;
    font-weight: 900;
    color: #e34234;
  }
  .go-from {
    font-size: 10px;
    font-weight: 700;
    color: #858481;
  }
  .go-item-ctrl {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 12px;
    flex-shrink: 0;
    gap: 6px;
  }
  .go-item-add {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    border: none;
    background: #e34234;
    color: white;
    font-size: 22px;
    font-weight: 900;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 12px rgba(227, 66, 52, 0.35);
    line-height: 1;
    font-family: inherit;
    touch-action: manipulation;
    -webkit-tap-highlight-color: transparent;
  }
  .go-item-btn {
    width: 30px;
    height: 30px;
    border-radius: 9px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    font-weight: 900;
    line-height: 1;
    font-family: inherit;
    touch-action: manipulation;
    -webkit-tap-highlight-color: transparent;
  }
  .go-item-btn--dec {
    border: 2px solid #e34234;
    background: white;
    color: #e34234;
  }
  .go-item-btn--inc {
    border: none;
    background: #e34234;
    color: white;
  }
  .go-item-qty-num {
    font-size: 14px;
    font-weight: 900;
    min-width: 18px;
    text-align: center;
    color: #1a1a1a;
  }

  /* Cart FAB - full width bar */
  .go-fab-wrap {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    z-index: 55;
    padding: 12px 14px 24px;
  }
  .go-fab {
    width: 100%;
    background: var(--color-brand-persimmon);
    color: white;
    border: none;
    border-radius: 16px;
    padding: 15px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    cursor: pointer;
    font-family: inherit;
    box-shadow: 0 10px 28px rgba(227, 66, 52, 0.38), 0 3px 8px rgba(227,66,52,0.20);
    touch-action: manipulation;
    -webkit-tap-highlight-color: transparent;
    transition: transform 0.15s, box-shadow 0.15s;
  }
  .go-fab:active { transform: scale(0.99); opacity: 0.94; }
  .go-fab-count {
    width: 28px;
    height: 28px;
    background: rgba(255, 255, 255, 0.22);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    font-weight: 900;
    flex-shrink: 0;
  }
  .go-fab-label {
    font-size: 14px;
    font-weight: 900;
    flex: 1;
    text-align: center;
  }
  .go-fab-total {
    font-size: 14px;
    font-weight: 900;
    flex-shrink: 0;
  }

  .go-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.6);
    backdrop-filter: blur(8px);
    z-index: 60;
  }
  .go-overlay--hist {
    z-index: 84;
  }
  .go-dialog-wrap {
    position: fixed;
    inset: 0;
    z-index: 70;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    pointer-events: none;
  }
  .go-dialog {
    pointer-events: auto;
    width: 100%;
    max-width: 520px;
    max-height: 85vh;
    overflow: auto;
    background: #fff;
    border-radius: 24px 24px 0 0;
    position: relative;
    box-shadow: 0 -8px 40px rgba(0, 0, 0, 0.15);
  }
  /* Bottom sheet shared */
  .go-bottom-sheet {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    z-index: 80;
    background: white;
    border-radius: 24px 24px 0 0;
    box-shadow: 0 -8px 40px rgba(0, 0, 0, 0.15);
    display: flex;
    flex-direction: column;
    max-height: 82vh;
  }
  .go-bottom-sheet--hist {
    z-index: 85;
  }
  .go-sheet-drag {
    width: 36px;
    height: 4px;
    background: #DEDBD3;
    border-radius: 4px;
    margin: 12px auto 0;
    flex-shrink: 0;
  }
  .go-dialog-img {
    width: 100%;
    max-height: 220px;
    object-fit: cover;
  }
  .go-dialog-body {
    padding: 18px 20px 24px;
  }
  .go-dialog-title {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 900;
  }
  .go-dialog-desc {
    margin: 8px 0 0;
    font-size: 0.9rem;
    color: #4b5563;
    line-height: 1.45;
  }
  .go-x {
    position: absolute;
    top: 10px;
    right: 12px;
    width: 36px;
    height: 36px;
    border: none;
    border-radius: 10px;
    background: rgba(0, 0, 0, 0.06);
    font-size: 1.4rem;
    cursor: pointer;
    line-height: 1;
  }
  .go-label {
    margin: 14px 0 8px;
    font-size: 0.72rem;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: #6b7280;
  }
  .go-vars {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }
  .go-var {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 12px;
    border: 1px solid rgba(0, 0, 0, 0.08);
    cursor: pointer;
    font-size: 0.9rem;
    font-weight: 700;
  }
  .go-var input {
    display: none;
  }
  .go-var--on {
    border-color: #e34234;
    background: rgba(227, 66, 52, 0.06);
  }

  .go-mod-group {
    margin-bottom: 4px;
  }
  .go-req {
    margin-left: 6px;
    font-size: 0.65rem;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #e34234;
  }
  .go-mod-hint {
    display: block;
    margin-top: 4px;
    font-size: 0.7rem;
    font-weight: 600;
    color: #9ca3af;
    text-transform: none;
    letter-spacing: 0;
  }
  .go-mod-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }
  .go-mod-list--row {
    flex-direction: column;
  }
  .go-mod {
    flex: 1 1 45%;
    min-width: 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    padding: 10px 12px;
    border-radius: 12px;
    border: 1px solid rgba(0, 0, 0, 0.08);
    background: #fff;
    cursor: pointer;
    font: inherit;
    font-size: 0.85rem;
    font-weight: 700;
    text-align: left;
  }
  .go-mod--on {
    border-color: #e34234;
    background: rgba(227, 66, 52, 0.06);
  }
  .go-mod-name {
    flex: 1;
    min-width: 0;
  }
  .go-mod-price {
    font-size: 0.78rem;
    font-weight: 800;
    color: #e34234;
    flex-shrink: 0;
  }
  .go-mod-warn {
    margin: 6px 0 0;
    font-size: 0.75rem;
    font-weight: 700;
    color: #b45309;
  }
  .go-mod-err {
    margin: 8px 0 0;
    font-size: 0.82rem;
    font-weight: 700;
    color: #b91c1c;
  }
  .go-dialog-total {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin: 16px 0 12px;
    padding-top: 12px;
    border-top: 1px solid rgba(0, 0, 0, 0.06);
    font-weight: 800;
    font-size: 0.95rem;
  }
  .go-dialog-total strong {
    font-size: 1.1rem;
    color: #e34234;
  }

  .go-sheet-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px 18px 12px;
    border-bottom: 1px solid #DEDBD3;
    flex-shrink: 0;
  }
  .go-sheet-head h2 {
    margin: 0;
    font-size: 16px;
    font-weight: 900;
  }
  .go-cart-upsell {
    padding: 10px 14px;
    border-top: 1px solid #F0EEE9;
    flex-shrink: 0;
  }
  .go-cart-upsell__label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: #858481;
    margin-bottom: 8px;
  }
  .go-lines {
    list-style: none;
    margin: 0;
    padding: 10px 14px;
    flex: 1;
    overflow: auto;
    -webkit-overflow-scrolling: touch;
  }
  .go-line {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 0;
    border-bottom: 1px solid #F0EEE9;
    font-size: 0.88rem;
  }
  .go-line-info {
    flex: 1;
    min-width: 0;
  }
  .go-line-name {
    font-weight: 900;
    display: block;
  }
  .go-line-var {
    display: block;
    font-size: 0.75rem;
    color: #6b7280;
    margin-top: 2px;
  }
  .go-line-mod {
    display: block;
    font-size: 0.72rem;
    color: #4b5563;
    margin-top: 4px;
    font-weight: 600;
  }
  .go-line-qty {
    display: flex;
    align-items: center;
    gap: 8px;
    font-weight: 900;
    flex-shrink: 0;
    position: relative;
    z-index: 1;
  }
  .go-line-qty {
    display: flex;
    align-items: center;
    gap: 5px;
    flex-shrink: 0;
  }
  .go-line-qty-btn {
    width: 26px;
    height: 26px;
    border-radius: 8px;
    border: 1.5px solid #DEDBD3;
    background: #E8E5DF;
    cursor: pointer;
    font-size: 15px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    touch-action: manipulation;
    -webkit-tap-highlight-color: transparent;
    font-family: inherit;
    color: #1a1a1a;
  }
  .go-line-qty-btn--inc {
    border: none;
    background: #e34234;
    color: white;
  }
  .go-line-qty-num {
    min-width: 18px;
    text-align: center;
    font-size: 13px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
  }
  .go-line-name {
    font-weight: 800;
    display: block;
    font-size: 13px;
  }
  .go-line-var, .go-line-mod {
    display: block;
    font-size: 11px;
    color: #858481;
    font-weight: 600;
    margin-top: 2px;
  }
  .go-line-sub {
    display: block;
    font-size: 12px;
    font-weight: 900;
    color: #e34234;
    margin-top: 2px;
  }
  .go-sheet-foot {
    padding: 12px 14px 24px;
    border-top: 1px solid #DEDBD3;
    flex-shrink: 0;
  }

  /* Shared view layout */
  .go-view {
    min-height: calc(100vh - 96px);
    display: flex;
    flex-direction: column;
  }
  .go-view-header {
    padding: 14px 18px;
    display: flex;
    align-items: center;
    gap: 12px;
    flex-shrink: 0;
  }
  .go-view-header--slate {
    background: #1E293B;
    color: white;
  }
  .go-view-back {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.1);
    border: none;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    flex-shrink: 0;
  }
  .go-view-title {
    font-size: 15px;
    font-weight: 900;
    color: white;
  }
  .go-view-subtitle {
    font-size: 11px;
    color: rgba(255, 255, 255, 0.6);
    font-weight: 600;
    margin-top: 2px;
    display: block;
  }
  .go-view-body {
    flex: 1;
    overflow-y: auto;
    padding: 14px 14px 100px;
    -webkit-overflow-scrolling: touch;
  }
  .go-view-body--centered {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 24px 18px 80px;
    gap: 16px;
  }
  .go-view-footer {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    padding: 12px 14px 24px;
    background: white;
    border-top: 1px solid #DEDBD3;
  }

  /* Checkout cards */
  .go-checkout-card {
    background: var(--color-surface-pure);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: 18px;
    padding: 14px 16px;
    margin-bottom: 12px;
    box-shadow: var(--shadow-xs);
  }
  .go-checkout-card__label {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #858481;
    margin-bottom: 10px;
  }
  .go-checkout-line {
    display: flex;
    justify-content: space-between;
    font-size: 13px;
    font-weight: 700;
    margin-bottom: 6px;
    color: #1a1a1a;
    gap: 8px;
  }
  .go-checkout-line-price {
    flex-shrink: 0;
  }
  .go-checkout-divider {
    height: 1px;
    background: #DEDBD3;
    margin: 10px 0;
  }
  .go-checkout-total-row {
    display: flex;
    justify-content: space-between;
    font-size: 16px;
    font-weight: 900;
  }

  /* Payment options redesign */
  .go-pay-opt {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 13px 15px;
    border-radius: 14px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    cursor: pointer;
    font-family: inherit;
    text-align: left;
    margin-bottom: 8px;
    transition: border-color 0.15s, background 0.15s, box-shadow 0.15s;
    box-shadow: var(--shadow-xs);
  }
  .go-pay-opt:hover { border-color: var(--color-stroke-medium); box-shadow: var(--shadow-sm); }
  .go-pay-opt--on {
    border-color: var(--color-brand-persimmon);
    background: var(--color-primary-50);
    box-shadow: 0 4px 14px rgba(227,66,52,0.12);
  }
  .go-pay-opt__radio {
    width: 20px;
    height: 20px;
    border-radius: 50%;
    border: 2px solid #DEDBD3;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .go-pay-opt__radio--on {
    border-color: #e34234;
  }
  .go-pay-opt__radio-dot {
    width: 9px;
    height: 9px;
    background: #e34234;
    border-radius: 50%;
  }
  .go-pay-opt__label {
    font-size: 13px;
    font-weight: 800;
    color: #1a1a1a;
  }
  .go-pay-opt--on .go-pay-opt__label {
    color: #e34234;
  }
  .go-pay-opt__desc {
    font-size: 11px;
    color: #858481;
    font-weight: 600;
    margin-top: 1px;
  }

  /* QR awaiting pay */
  .go-qr-card {
    background: var(--color-surface-pure);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: 24px;
    padding: 24px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 16px;
    width: 100%;
    max-width: 280px;
    box-shadow: var(--shadow-sm);
  }
  .go-qr-placeholder {
    width: 180px;
    height: 180px;
    background: #F0EEE9;
    border-radius: 14px;
    border: 2px dashed #DEDBD3;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .go-qr-wrap {
    display: flex;
    justify-content: center;
  }
  .go-qr-img {
    border-radius: 14px;
  }
  .go-qr-num-label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: #858481;
    text-align: center;
  }
  .go-qr-num {
    font-size: 20px;
    font-weight: 900;
    letter-spacing: 0.06em;
    color: #1a1a1a;
    font-family: monospace;
    text-align: center;
  }
  .go-qr-copy {
    display: flex;
    align-items: center;
    gap: 6px;
    background: #E8E5DF;
    border: none;
    border-radius: 10px;
    padding: 8px 16px;
    cursor: pointer;
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    color: #858481;
  }
  .go-await-tip {
    background: #FFF7ED;
    border: 1px solid #fed7aa;
    border-radius: 16px;
    padding: 12px 16px;
    width: 100%;
    max-width: 280px;
    font-size: 12px;
    font-weight: 700;
    color: #92400e;
    line-height: 1.5;
  }
  .go-await-tip p { margin: 0; }
  .go-await-wait-row {
    display: flex;
    align-items: center;
    gap: 8px;
  }
  .go-await-dot {
    width: 8px;
    height: 8px;
    background: #F97316;
    border-radius: 50%;
    animation: go-pulse 2s infinite;
  }
  @keyframes go-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(249, 115, 22, 0.5); }
    50% { box-shadow: 0 0 0 6px rgba(249, 115, 22, 0); }
  }
  .go-await-wait {
    font-size: 12px;
    font-weight: 600;
    color: #858481;
  }

  /* Tracking */
  .go-track-header {
    padding: 16px 18px 20px;
    flex-shrink: 0;
  }
  .go-track-eyebrow {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.20em;
    color: rgba(255, 255, 255, 0.7);
    margin-bottom: 4px;
  }
  .go-track-status-name {
    font-size: 20px;
    font-weight: 900;
    color: white;
  }
  .go-track-status-desc {
    font-size: 12px;
    color: rgba(255, 255, 255, 0.75);
    font-weight: 600;
    margin-top: 4px;
  }
  .go-track-card {
    background: var(--color-surface-pure);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 20px 18px;
    margin-bottom: 12px;
    box-shadow: var(--shadow-xs);
  }
  .go-track-card--info { padding: 14px 16px; }
  .go-track-step {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 16px;
  }
  .go-track-step:last-child { margin-bottom: 0; }
  .go-track-step-left {
    display: flex;
    flex-direction: column;
    align-items: center;
  }
  .go-track-dot {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: #E8E5DF;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .go-track-dot--done { background: #e34234; }
  .go-track-dot-inner {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #DEDBD3;
  }
  .go-track-line {
    width: 2px;
    height: 20px;
    background: #DEDBD3;
    margin-top: 4px;
  }
  .go-track-line--done { background: #e34234; }
  .go-track-step-body { padding-top: 4px; }
  .go-track-step-label {
    font-size: 13px;
    font-weight: 800;
    color: #858481;
  }
  .go-track-step-label--done { color: #1a1a1a; }
  .go-track-step-active {
    font-size: 11px;
    color: #e34234;
    font-weight: 600;
    margin-top: 2px;
    display: flex;
    align-items: center;
    gap: 5px;
  }
  .go-track-pulse {
    width: 6px;
    height: 6px;
    background: #e34234;
    border-radius: 50%;
    animation: go-pulse 1.5s infinite;
  }
  .go-track-divider {
    height: 1px;
    background: #DEDBD3;
    margin: 10px 0;
  }
  .go-track-info-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
  }
  .go-track-info-key {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #858481;
  }
  .go-track-info-val {
    font-size: 14px;
    font-weight: 900;
    font-family: monospace;
    color: #1a1a1a;
  }

  /* Assist / ghost buttons */
  .go-assist {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    background: var(--color-surface-pure);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: 16px;
    padding: 13px;
    cursor: pointer;
    font-family: inherit;
    font-size: 13px;
    font-weight: 800;
    color: var(--color-text-pebble);
    margin-bottom: 10px;
    transition: border-color 0.14s, background 0.14s, box-shadow 0.14s;
    box-shadow: var(--shadow-xs);
  }
  .go-assist:hover { border-color: var(--color-stroke-medium); box-shadow: var(--shadow-sm); color: var(--color-text-ink); }

  .go-await-copy {
    margin-bottom: 16px;
  }
  .go-h2 {
    margin: 0 0 8px;
    font-size: 1.35rem;
    font-weight: 900;
    letter-spacing: -0.02em;
  }
  .go-hint {
    margin: 0 0 16px;
    font-size: 0.85rem;
    color: #6b7280;
    font-weight: 600;
    line-height: 1.4;
  }
  .go-err {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 12px;
    background: rgba(185, 28, 28, 0.08);
    color: #991b1b;
    font-size: 0.85rem;
    font-weight: 700;
  }
  .go-order-no {
    margin: 0 0 8px;
    font-size: 1rem;
    font-weight: 900;
    letter-spacing: -0.02em;
  }
  .go-order-no--big {
    font-size: 1.65rem;
    letter-spacing: -0.03em;
    margin-bottom: 10px;
  }
  .go-qr-caption {
    margin: 0 0 12px;
    font-size: 0.82rem;
    font-weight: 600;
    color: #6b7280;
    text-align: center;
    line-height: 1.4;
  }
  .go-canceled {
    margin: 0 0 16px;
    padding: 12px 14px;
    border-radius: 14px;
    background: #fef2f2;
    color: #991b1b;
    font-weight: 700;
    font-size: 0.9rem;
    line-height: 1.45;
  }
  .go-muted {
    font-size: 0.85rem;
    color: #9ca3af;
  }
  .go-total-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin: 12px 0 16px;
    font-weight: 800;
  }
  .go-cta {
    width: 100%;
    border: none;
    border-radius: 15px;
    padding: 15px 18px;
    font-size: 1rem;
    font-weight: 900;
    cursor: pointer;
    background: var(--color-brand-persimmon);
    color: #fff;
    box-shadow: 0 8px 24px rgba(227, 66, 52, 0.32), 0 2px 6px rgba(227,66,52,0.16);
    font-family: inherit;
    letter-spacing: -0.01em;
    transition: transform 0.15s, box-shadow 0.15s, opacity 0.15s;
  }
  .go-cta:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 12px 30px rgba(227, 66, 52, 0.38), 0 3px 8px rgba(227,66,52,0.18); }
  .go-cta:active:not(:disabled) { transform: scale(0.99); }
  .go-cta:disabled {
    opacity: 0.45;
    cursor: not-allowed;
    box-shadow: none;
  }
  .go-cta--full {
    width: 100%;
  }

  .go-stepper {
    list-style: none;
    margin: 0 0 20px;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }
  .go-step {
    display: flex;
    align-items: center;
    gap: 12px;
    font-weight: 800;
    color: #9ca3af;
    font-size: 0.92rem;
  }
  .go-step--done {
    color: #1a1a1a;
  }
  .go-step--current .go-dot {
    background: #e34234;
    box-shadow: 0 0 0 4px rgba(227, 66, 52, 0.25);
  }
  .go-dot {
    width: 12px;
    height: 12px;
    border-radius: 999px;
    background: #e5e7eb;
    flex-shrink: 0;
  }
  .go-step--done .go-dot {
    background: #22c55e;
  }
  .go-ghost {
    width: 100%;
    border: none;
    background: none;
    font-weight: 800;
    color: #6b7280;
    cursor: pointer;
    padding: 12px;
  }
  .go-toast {
    font-size: 0.85rem;
    font-weight: 700;
    color: #15803d;
    margin: 0 0 12px;
  }

  .go-feedback {
    position: fixed;
    inset: 0;
    z-index: 90;
    display: flex;
    flex-direction: column;
    background: #F0EEE9;
    overflow: hidden;
  }
  .go-feedback-head {
    background: #E34234;
    padding: 40px 20px 24px;
    flex-shrink: 0;
  }
  .go-feedback-head__title {
    font-size: 22px;
    font-weight: 900;
    color: white;
    margin-bottom: 4px;
  }
  .go-feedback-head__sub {
    font-size: 13px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.75);
  }
  .go-feedback-body {
    flex: 1;
    overflow-y: auto;
    padding: 20px 18px;
    overscroll-behavior: contain;
    -ms-overflow-style: none;
    scrollbar-width: none;
  }
  .go-feedback-body::-webkit-scrollbar { width: 0; height: 0; }
  .go-feedback-sub {
    margin: 0 0 12px;
    font-size: 0.82rem;
    line-height: 1.4;
    color: #6b7280;
    font-weight: 600;
  }
  .go-stars-label {
    font-size: 13px;
    font-weight: 800;
    color: #e34234;
    margin: -6px 0 12px;
  }
  .go-stars {
    display: flex;
    gap: 6px;
    margin-bottom: 12px;
    flex-wrap: wrap;
  }
  .go-star {
    border: none;
    background: none;
    font-size: 1.7rem;
    cursor: pointer;
    color: #e5e7eb;
    line-height: 1;
    padding: 2px;
    min-width: 34px;
    min-height: 34px;
    border-radius: 10px;
  }
  .go-star--on {
    color: #f59e0b;
  }
  .go-fb-label {
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 0.8rem;
    font-weight: 800;
    color: #4b5563;
    margin-bottom: 8px;
  }
  .go-fb-textarea {
    width: 100%;
    border-radius: 12px;
    border: 1px solid rgba(0, 0, 0, 0.1);
    padding: 10px;
    font-family: inherit;
    font-weight: 600;
    line-height: 1.35;
    resize: vertical;
    min-height: 92px;
    max-height: 150px;
    overflow-y: auto;
    -ms-overflow-style: none;
    scrollbar-width: none;
  }
  .go-fb-textarea::-webkit-scrollbar {
    width: 0;
    height: 0;
  }



  /* ── Stripe card pay view ─────────────────────────── */
  .go-card-loading {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 16px;
    padding: 40px 0;
    color: var(--color-text-pebble, #888);
  }

  .go-spinner-ring {
    width: 36px;
    height: 36px;
    border: 4px solid var(--color-stroke-sand, #e5e0d8);
    border-top-color: var(--color-brand-persimmon, #e34234);
    border-radius: 50%;
    animation: spin 0.8s linear infinite;
  }

  .go-stripe-el {
    margin: 20px 0;
    min-height: 120px;
  }

  .go-stripe-el--hidden {
    visibility: hidden;
    height: 0;
    margin: 0;
    min-height: 0;
    overflow: hidden;
  }
</style>
