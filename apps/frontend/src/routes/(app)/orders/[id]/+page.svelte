<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import { onMount } from 'svelte';
  import { orderService } from '$lib/services/order.service';
  import { paymentService } from '$lib/services/payment.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { userCan, currentUser } from '$lib/stores/auth.store';
  import { get } from 'svelte/store';
  import { cancelOrderOffline, voidOrderOffline } from '$lib/offline/repositories/orders.repo';
  import { isOrderFinanciallyLocked, orderCancelVoidLockHint } from '$lib/offline/repositories/guards';
  import { isEffectiveOffline } from '$lib/offline/sync-health';
  import { OfflinePinError } from '$lib/offline/pin/verify';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import PinConfirmModal from '$lib/components/shared/PinConfirmModal.svelte';
  import MarkAsWastedModal from '$lib/components/shared/MarkAsWastedModal.svelte';
  import type { ApiOrder, ApiOrderStatus } from '$lib/types/order.types';
  import type { ApiPayment } from '$lib/types/payment.types';

  $: orderId = $page.params.id;
  $: branchCurrency = resolveBranchCurrency($activeBranch);

  let order: ApiOrder | null = null;
  let payment: ApiPayment | null = null;
  let isLoading = true;
  let toast: { msg: string; type: 'success' | 'error' } | null = null;
  let statusUpdating = false;
  let showCancelModal = false;
  let cancelReason = '';
  let showVoidModal = false;
  let voidReason = '';
  let showPinModal = false;
  let pinModalAction: 'cancel' | 'void' | null = null;
  let pinError = '';
  let pinBusy = false;
  let pinShowSuccess = false;
  let showMarkWastedModal = false;
  /** True when the wast disposition follows Cancel reason modal; false when it follows Void. */
  let markWastedFollowsCancel: boolean | null = null;
  let pendingMarkAsWasted = false;

  $: canVoid = order !== null
    && userCan('orders.void')
    && ['preparing', 'ready', 'served', 'received'].includes(order.status)
    && !(order.status === 'received' && !order.kitchen_accepted_at)
    && !orderIsLocked(order);

  const STATUS_FLOW: ApiOrderStatus[] = ['received', 'preparing', 'ready', 'served'];

  $: nextStatus = order ? getNextStatus(order.status) : null;
  $: statusColor = order ? getStatusColor(order.status) : '';

  function getNextStatus(current: string): ApiOrderStatus | null {
    const idx = STATUS_FLOW.indexOf(current as ApiOrderStatus);
    if (idx === -1 || idx >= STATUS_FLOW.length - 1) return null;
    return STATUS_FLOW[idx + 1];
  }

  function getStatusColor(status: string): string {
    const map: Record<string, string> = {
      received: 'info', preparing: 'warning', ready: 'success',
      served: 'success', canceled: 'error', voided: 'error',
    };
    return map[status] ?? 'info';
  }

  function getStatusLabel(status: string): string {
    const map: Record<string, string> = {
      received: 'Received', preparing: 'Preparing', ready: 'Ready',
      served: 'Served', canceled: 'Canceled', voided: 'Voided',
    };
    return map[status] ?? status;
  }

  /** Numeric-aware PaidOrderGuard mirror — locks cancel/void while funds remain captured. */
  function orderIsLocked(order: ApiOrder): boolean {
    return isOrderFinanciallyLocked({
      uuid: order.id,
      branch_id: order.branch_id,
      payload: order as unknown as Record<string, unknown>,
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

  onMount(async () => {
    if (!orderId) {
      isLoading = false;
      showToast('Missing order id', 'error');
      return;
    }
    try {
      const branchId = $activeBranch?.id ?? '';
      const [orderRes, paymentRes] = await Promise.all([
        orderService.get(orderId, branchId || undefined),
        paymentService.forOrder(orderId, branchId || undefined).catch(() => ({ data: null })),
      ]);
      order = orderRes.data;
      payment = paymentRes.data;
    } catch {
      showToast('Failed to load order', 'error');
    } finally {
      isLoading = false;
    }
  });

  function showToast(msg: string, type: 'success' | 'error' = 'success') {
    toast = { msg, type };
    setTimeout(() => (toast = null), 3000);
  }

  async function advanceStatus() {
    if (!order || !nextStatus) return;
    statusUpdating = true;
    try {
      const res = await orderService.updateStatus(order.id, {
        status: nextStatus,
        branch_id: $activeBranch?.id,
      });
      order = res.data;
      showToast(`Status updated to ${getStatusLabel(order.status)}`);
    } catch {
      showToast('Failed to update status', 'error');
    } finally {
      statusUpdating = false;
    }
  }

  function closeMarkWastedModal() {
    showMarkWastedModal = false;
    markWastedFollowsCancel = null;
  }

  function proceedCancelToMarkWasted() {
    if (!cancelReason.trim()) return;
    showCancelModal = false;
    markWastedFollowsCancel = true;
    showMarkWastedModal = true;
  }

  function proceedVoidToMarkWasted() {
    if (!voidReason.trim()) return;
    showVoidModal = false;
    markWastedFollowsCancel = false;
    showMarkWastedModal = true;
  }

  function onMarkWastedBack() {
    showMarkWastedModal = false;
    if (markWastedFollowsCancel === true) showCancelModal = true;
    else if (markWastedFollowsCancel === false) showVoidModal = true;
    markWastedFollowsCancel = null;
  }

  function onMarkWastedContinue(e: CustomEvent<{ mark_as_wasted: boolean }>) {
    pendingMarkAsWasted = e.detail.mark_as_wasted;
    const follows = markWastedFollowsCancel;
    const next = follows === true ? 'cancel' : follows === false ? 'void' : null;
    closeMarkWastedModal();
    if (next) openPinModal(next);
  }

  function openPinModal(action: 'cancel' | 'void') {
    pinModalAction = action;
    pinError = '';
    pinBusy = false;
    pinShowSuccess = false;
    showPinModal = true;
  }

  function closePinModal() {
    showPinModal = false;
    pinModalAction = null;
    pinError = '';
    pinBusy = false;
    pinShowSuccess = false;
    pendingMarkAsWasted = false;
  }

  async function cancelOrder(pin: string) {
    if (!order || !cancelReason.trim()) return;
    const branchId = $activeBranch?.id;
    if (isEffectiveOffline()) {
      const user = get(currentUser);
      await cancelOrderOffline({
        order_uuid: order.id,
        reason: cancelReason.trim(),
        branch_id: branchId ?? '',
        tenant_id: String(user?.tenant_id ?? ''),
        user_id: String(user?.id ?? ''),
        pin,
        mark_as_wasted: pendingMarkAsWasted,
        acting_user: user,
      });
      order = { ...order, status: 'canceled' as ApiOrderStatus };
    } else {
      const res = await orderService.cancel(order.id, {
        reason: cancelReason.trim(),
        branch_id: branchId,
        pin,
        mark_as_wasted: pendingMarkAsWasted,
      });
      order = res.data;
    }
    showCancelModal = false;
    cancelReason = '';
    showToast('Order canceled');
  }

  async function voidOrder(pin: string) {
    if (!order || !voidReason.trim()) return;
    const branchId = $activeBranch?.id;
    if (isEffectiveOffline()) {
      const user = get(currentUser);
      await voidOrderOffline({
        order_uuid: order.id,
        reason: voidReason.trim(),
        branch_id: branchId ?? '',
        tenant_id: String(user?.tenant_id ?? ''),
        user_id: String(user?.id ?? ''),
        pin,
        mark_as_wasted: pendingMarkAsWasted,
        acting_user: user,
      });
      order = { ...order, status: 'voided' as ApiOrderStatus };
    } else {
      const res = await orderService.void(order.id, {
        reason: voidReason.trim(),
        branch_id: branchId,
        pin,
        mark_as_wasted: pendingMarkAsWasted,
      });
      order = res.data;
    }
    showVoidModal = false;
    voidReason = '';
    showToast('Order voided');
  }

  async function submitPin(pin: string) {
    pinBusy = true;
    pinError = '';
    pinShowSuccess = false;
    try {
      if (pinModalAction === 'cancel') {
        await cancelOrder(pin);
      } else if (pinModalAction === 'void') {
        await voidOrder(pin);
      }
      pinBusy = false;
      pinShowSuccess = true;
    } catch (e: unknown) {
      pinBusy = false;
      showToast(pinModalAction === 'cancel' ? 'Failed to cancel order' : 'Failed to void order', 'error');
      pinError = e instanceof Error ? e.message : 'PIN verification failed';
    }
  }

  async function recordCashPayment() {
    if (!order) return;
    try {
      const res = await paymentService.recordCash({
        order_id: order.id,
        branch_id: $activeBranch?.id,
        idempotency_key: `cash_${order.id}_${Date.now()}`,
      });
      payment = res.data;
      showToast('Cash payment recorded');
    } catch {
      showToast('Failed to record payment', 'error');
    }
  }

  function formatDate(d: string | null) {
    if (!d) return '—';
    return new Date(d).toLocaleString([], {
      month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
    });
  }
</script>

<svelte:head>
  <title>Order {order?.order_number ?? ''} | DigiDining</title>
</svelte:head>

{#if toast}
  <div class="dd-toast {toast.type}" in:fly={{ y: 20, duration: 300 }} out:fade>
    {toast.msg}
  </div>
{/if}

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to orders" on:click={() => goto('/orders')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <main class="page-scroll-area">
    {#if isLoading}
      <div class="loading-state">
        <div class="sk sk-circle"></div>
        <p>Loading order...</p>
      </div>
    {:else if !order}
      <div class="error-state bento-item">
        <h2>Order not found</h2>
        <button class="btn-primary" on:click={() => goto('/orders')}>Back to Orders</button>
      </div>
    {:else}
      <div class="detail-canvas" in:fly={{ y: 20, duration: 400 }}>

        <!-- Header -->
        <section class="detail-hero bento-item">
          <div class="hero-main">
            <span class="kicker">Order Detail</span>
            <h1 class="hero-title">#{order.order_number}</h1>
            <div class="hero-meta">
              <span class="status-badge {statusColor}">{getStatusLabel(order.status)}</span>
              <span class="meta-sep">|</span>
              <span class="meta-text">{order.type === 'dine_in' ? 'Dine In' : 'Takeout'}</span>
              <span class="meta-sep">|</span>
              <span class="meta-text">{formatDate(order.created_at)}</span>
            </div>
          </div>
          <div class="hero-actions">
            {#if nextStatus && order.status !== 'canceled' && order.status !== 'voided'}
              <button class="btn-primary" on:click={advanceStatus} disabled={statusUpdating}>
                {statusUpdating ? 'Updating...' : `Mark ${getStatusLabel(nextStatus)}`}
              </button>
            {/if}
            {#if order.status === 'received' && !order.kitchen_accepted_at}
              {#if !orderIsLocked(order)}
                <button class="btn-danger-sm" on:click={() => (showCancelModal = true)}>Cancel</button>
              {:else}
                <button
                  class="btn-danger-sm"
                  type="button"
                  disabled
                  title={cancelVoidLockTitle(order)}>Cancel</button>
              {/if}
            {/if}
            {#if canVoid}
              <button
                class="btn-danger-sm"
                on:click={() => (showVoidModal = true)}
                title={cancelVoidLockTitle(order)}>Void</button>
            {/if}
          </div>
        </section>

        <div class="detail-grid">
          <!-- Left: Order Items -->
          <div class="col-main">
            <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 100 }}>
              <div class="card-title"><h3>Order Items ({order.items.length})</h3></div>
              <div class="items-list">
                {#each order.items as line}
                  <div class="item-row">
                    <div class="item-qty">{line.quantity}x</div>
                    <div class="item-details">
                      <span class="item-name">{line.name}</span>
                      {#if line.variants?.length}
                        <span class="item-mods">
                          {line.variants.map(v => v.name).join(', ')}
                        </span>
                      {/if}
                      {#if line.modifiers?.length}
                        <span class="item-mods">
                          + {line.modifiers.map(m => m.name).join(', ')}
                        </span>
                      {/if}
                      {#if line.note}
                        <span class="item-note">Note: {line.note}</span>
                      {/if}
                    </div>
                    <div class="item-price">{$moneyDisplay.format(line.line_total)}</div>
                  </div>
                {/each}
              </div>

              <!-- Totals -->
              <div class="totals">
                <div class="total-row">
                  <span>Subtotal</span>
                  <span>{$moneyDisplay.format(order.subtotal)}</span>
                </div>
                {#if order.taxes && order.taxes.length > 0}
                  {#each order.taxes as t (t.name)}
                    <div class="total-row {t.category === 'fee' ? 'row-fee' : 'row-tax'}">
                      <span>{t.name}</span>
                      <span>{$moneyDisplay.format(t.amount)}</span>
                    </div>
                  {/each}
                {:else if Number(order.tax_amount) > 0}
                  <div class="total-row">
                    <span>Tax</span>
                    <span>{$moneyDisplay.format(order.tax_amount)}</span>
                  </div>
                {/if}
                {#if Number(order.discount_amount) > 0}
                  <div class="total-row discount">
                    <span>Discount</span>
                    <span>-{$moneyDisplay.format(order.discount_amount)}</span>
                  </div>
                {/if}
                <div class="total-row grand">
                  <span>Total</span>
                  <span>{$moneyDisplay.format(order.total_amount)}</span>
                </div>
              </div>
            </section>

            {#if order.note}
              <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 150 }}>
                <div class="card-title"><h3>Order Notes</h3></div>
                <p class="order-note">{order.note}</p>
              </section>
            {/if}
          </div>

          <!-- Right: Info + Payment -->
          <div class="col-side">
            <!-- Status Timeline -->
            <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 120 }}>
              <div class="card-title"><h3>Status</h3></div>
              <div class="timeline">
                {#each STATUS_FLOW as s, i}
                  {@const isCurrent = order.status === s}
                  {@const isPast = STATUS_FLOW.indexOf(order.status) > i}
                  <div class="timeline-step" class:past={isPast} class:current={isCurrent}>
                    <div class="timeline-dot" class:active={isPast || isCurrent}></div>
                    {#if i < STATUS_FLOW.length - 1}
                      <div class="timeline-line" class:filled={isPast}></div>
                    {/if}
                    <span class="timeline-label">{getStatusLabel(s)}</span>
                  </div>
                {/each}
              </div>
            </section>

            <!-- Payment -->
            <section class="bento-item" in:fly={{ y: 20, duration: 400, delay: 180 }}>
              <div class="card-title"><h3>Payment</h3></div>
              {#if payment}
                <div class="pay-info">
                  <div class="pay-row">
                    <span class="pay-label">Method</span>
                    <span class="pay-value">{payment.method === 'stripe' ? 'Card' : payment.method}</span>
                  </div>
                  <div class="pay-row">
                    <span class="pay-label">Status</span>
                    <span class="pay-badge {payment.status === 'paid' ? 'success' : payment.status === 'failed' ? 'error' : 'info'}">
                      {payment.status}
                    </span>
                  </div>
                  <div class="pay-row">
                    <span class="pay-label">Amount</span>
                    <span class="pay-value fw-bold">{$moneyDisplay.format(payment.amount)}</span>
                  </div>
                  {#if payment.paid_at}
                    <div class="pay-row">
                      <span class="pay-label">Paid At</span>
                      <span class="pay-value">{formatDate(payment.paid_at)}</span>
                    </div>
                  {/if}
                </div>
              {:else if order.status !== 'canceled' && order.status !== 'voided'}
                <div class="pay-empty">
                  <p>No payment recorded yet.</p>
                  <button class="btn-primary btn-sm" on:click={recordCashPayment}>Record Cash Payment</button>
                </div>
              {:else}
                <div class="pay-empty">
                  <p>Order was {order.status}. No payment needed.</p>
                </div>
              {/if}
            </section>

            <!-- Order Info -->
            <section class="bento-item info-card" in:fly={{ y: 20, duration: 400, delay: 220 }}>
              <div class="card-title"><h3>Details</h3></div>
              <div class="meta-list">
                <div class="meta-row">
                  <span class="meta-label">Order ID</span>
                  <span class="meta-val mono">{order.id.slice(0, 12)}...</span>
                </div>
                <div class="meta-row">
                  <span class="meta-label">Source</span>
                  <span class="meta-val">{order.source ?? 'POS'}</span>
                </div>
                {#if order.table_id}
                  <div class="meta-row">
                    <span class="meta-label">Table</span>
                    <span class="meta-val">{order.table_id.slice(0, 8)}...</span>
                  </div>
                {/if}
                <div class="meta-row">
                  <span class="meta-label">Created</span>
                  <span class="meta-val">{formatDate(order.created_at)}</span>
                </div>
                <div class="meta-row">
                  <span class="meta-label">Updated</span>
                  <span class="meta-val">{formatDate(order.updated_at)}</span>
                </div>
              </div>
            </section>
          </div>
        </div>
      </div>
    {/if}
  </main>
</div>

<!-- Cancel Modal -->
{#if showCancelModal}
  <div
    class="modal-overlay"
    transition:fade
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="modal-card modal-sm bento-item" in:fly={{ y: 20, duration: 300 }}>
      <h2>Cancel Order?</h2>
      <p>Please provide a reason for canceling order <strong>#{order?.order_number}</strong>.</p>
      <div class="page-form">
        <div class="field">
          <label for="cancel-reason">Reason <span class="req">*</span></label>
          <textarea id="cancel-reason" bind:value={cancelReason} rows="3" placeholder="e.g. Customer changed mind"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button class="btn-soft" on:click={() => (showCancelModal = false)}>Keep Order</button>
        <button class="btn-danger" on:click={proceedCancelToMarkWasted} disabled={!cancelReason.trim()}
          >Continue</button
        >
      </div>
    </div>
  </div>
{/if}

<!-- Void Modal (manager only) -->
{#if showVoidModal}
  <div
    class="modal-overlay"
    transition:fade
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="modal-card modal-sm bento-item" in:fly={{ y: 20, duration: 300 }}>
      <h2>Void Order?</h2>
      <p>Please provide a reason for voiding order <strong>#{order?.order_number}</strong>. This action is restricted to managers.</p>
      <div class="page-form">
        <div class="field">
          <label for="void-reason">Reason <span class="req">*</span></label>
          <textarea id="void-reason" bind:value={voidReason} rows="3" placeholder="e.g. Wrong items prepared"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button class="btn-soft" on:click={() => (showVoidModal = false)}>Keep Order</button>
        <button class="btn-danger" on:click={proceedVoidToMarkWasted} disabled={!voidReason.trim()}>Continue</button>
      </div>
    </div>
  </div>
{/if}

<MarkAsWastedModal
  open={showMarkWastedModal}
  on:close={closeMarkWastedModal}
  on:back={onMarkWastedBack}
  on:continue={onMarkWastedContinue}
/>

<PinConfirmModal
  open={showPinModal}
  title={pinModalAction === 'cancel' ? 'Cancel Order' : 'Void Order'}
  error={pinError}
  busy={pinBusy}
  success={pinShowSuccess}
  successMessage={pinModalAction === 'cancel' ? 'Order canceled' : 'Order voided'}
  on:close={closePinModal}
  on:confirm={(e) => void submitPin(e.detail.pin)}
/>

<style>
  .detail-canvas { display: flex; flex-direction: column; gap: 20px; max-width: 1200px; margin: 0 auto; }

  .detail-hero { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 20px; background: var(--color-nav-slate); color: var(--color-text-inverse); border: none; }
  .hero-title { font-size: 34px; font-weight: 900; margin: var(--space-sm) 0; letter-spacing: -1px; color: var(--color-text-inverse); }
  .hero-meta { display: flex; align-items: center; gap: 8px; font-size: var(--text-sm); font-weight: 600; opacity: 0.7; }
  .meta-sep { opacity: 0.3; }
  .hero-actions { display: flex; gap: 10px; flex-shrink: 0; align-items: flex-start; }

  .btn-danger-sm { background: rgba(227,66,52,0.15); color: var(--color-brand-persimmon); border: 1px solid rgba(227,66,52,0.3); padding: 12px 18px; border-radius: var(--radius-bento-sm); font-weight: 800; font-family: inherit; cursor: pointer; transition: 0.2s; min-height: 44px; }
  .btn-danger-sm:hover { background: var(--color-brand-persimmon); color: var(--color-text-inverse); }
  .btn-sm { padding: 10px 16px; font-size: var(--text-xs); }

  .detail-grid { display: grid; grid-template-columns: 1fr 360px; gap: 20px; align-items: start; }
  .col-main { display: flex; flex-direction: column; gap: 20px; }
  .col-side { display: flex; flex-direction: column; gap: 20px; }

  .card-title h3 { font-size: var(--text-base); font-weight: 800; margin: 0 0 var(--space-md); }

  .items-list { display: flex; flex-direction: column; gap: 0; }
  .item-row { display: flex; align-items: flex-start; gap: 14px; padding: 14px 0; border-bottom: 1px solid var(--color-stroke-sand); }
  .item-row:last-child { border-bottom: none; }
  .item-qty { font-weight: 900; font-size: var(--text-base); color: var(--color-text-ink); min-width: 30px; }
  .item-details { flex: 1; display: flex; flex-direction: column; gap: 2px; }
  .item-name { font-weight: 800; font-size: var(--text-sm); color: var(--color-text-ink); }
  .item-mods { font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); }
  .item-note { font-size: var(--text-xs); font-weight: 600; color: var(--color-status-terracotta); font-style: italic; }
  .item-price { font-weight: 800; font-size: var(--text-sm); white-space: nowrap; }

  .totals { border-top: 2px solid var(--color-stroke-sand); margin-top: var(--space-sm); padding-top: var(--space-sm); }
  .total-row { display: flex; justify-content: space-between; padding: 6px 0; font-size: var(--text-sm); font-weight: 700; }
  .total-row.discount { color: var(--color-status-jade); }
  .total-row.grand { font-size: var(--text-lg); font-weight: 900; padding-top: var(--space-sm); border-top: 2px solid var(--color-stroke-sand); }

  .order-note { font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble); line-height: 1.6; margin: 0; }

  /* Status Badge */
  .status-badge { display: inline-block; padding: 4px 12px; border-radius: 99px; font-size: var(--text-xs); font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; }
  .status-badge.success { background: var(--color-success-bg); color: var(--color-success-fg); }
  .status-badge.warning { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .status-badge.error { background: var(--color-error-bg); color: var(--color-error-fg); }
  .status-badge.info { background: var(--color-info-bg); color: var(--color-info-fg); }

  /* Timeline */
  .timeline { display: flex; flex-direction: column; gap: 0; }
  .timeline-step { display: flex; align-items: center; gap: 10px; position: relative; padding: 8px 0; }
  .timeline-dot { width: 12px; height: 12px; border-radius: 50%; background: var(--color-stroke-sand); flex-shrink: 0; transition: 0.2s; }
  .timeline-dot.active { background: var(--color-status-jade); }
  .timeline-line { position: absolute; left: 5px; top: 26px; width: 2px; height: 20px; background: var(--color-stroke-sand); }
  .timeline-line.filled { background: var(--color-status-jade); }
  .timeline-label { font-size: var(--text-sm); font-weight: 700; color: var(--color-text-pebble); }
  .timeline-step.current .timeline-label { color: var(--color-text-ink); font-weight: 900; }
  .timeline-step.past .timeline-label { color: var(--color-status-jade); }

  /* Payment */
  .pay-info { display: flex; flex-direction: column; gap: 10px; }
  .pay-row { display: flex; justify-content: space-between; align-items: center; }
  .pay-label { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.5px; }
  .pay-value { font-size: var(--text-sm); font-weight: 700; }
  .fw-bold { font-weight: 900; }
  .pay-badge { display: inline-block; padding: 3px 10px; border-radius: 8px; font-size: var(--text-xs); font-weight: 800; text-transform: capitalize; }
  .pay-badge.success { background: var(--color-success-bg); color: var(--color-success-fg); }
  .pay-badge.error { background: var(--color-error-bg); color: var(--color-error-fg); }
  .pay-badge.info { background: var(--color-info-bg); color: var(--color-info-fg); }
  .pay-empty { background: var(--color-field-mist); border-radius: 12px; padding: 20px; text-align: center; }
  .pay-empty p { font-size: var(--text-sm); font-weight: 700; margin: 0 0 10px; color: var(--color-text-pebble); }

  /* Info Card */
  .info-card { background: var(--color-field-mist); border-color: transparent; }
  .meta-list { display: flex; flex-direction: column; gap: 10px; }
  .meta-row { display: flex; justify-content: space-between; align-items: center; }
  .meta-label { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.5px; }
  .meta-val { font-size: var(--text-sm); font-weight: 700; }
  .meta-val.mono { font-family: monospace; font-size: var(--text-xs); background: var(--color-surface-pure); padding: 3px var(--space-sm); border-radius: 6px; }

  /* Loading / Error */
  .loading-state { display: flex; flex-direction: column; align-items: center; justify-content: center; height: 50vh; gap: var(--space-md); color: var(--color-text-pebble); font-weight: 600; }
  .error-state { text-align: center; padding: 60px; max-width: 400px; margin: 60px auto; }
  .error-state h2 { margin-bottom: 20px; }

  /* Modal */
  .modal-overlay { position: fixed; inset: 0; background: rgba(15,23,42,0.65); backdrop-filter: blur(10px); display: flex; align-items: center; justify-content: center; z-index: 1000; padding: 20px; }
  .modal-sm { max-width: 420px; padding: var(--space-xl); }
  .modal-sm h2 { font-size: 22px; font-weight: 900; margin: 0 0 10px; }
  .modal-sm p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; line-height: 1.5; margin: 0 0 var(--space-md); }
  .modal-footer { display: flex; justify-content: flex-end; gap: 10px; margin-top: var(--space-md); }
  textarea { background: var(--color-field-mist); border: 2px solid transparent; padding: 14px 18px; border-radius: 16px; font-family: inherit; font-size: var(--text-sm); font-weight: 600; resize: vertical; outline: none; width: 100%; box-sizing: border-box; transition: 0.2s; }
  textarea:focus { border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .req { color: var(--color-brand-persimmon); }

  .dd-toast { position: fixed; bottom: 30px; right: 30px; z-index: 2000; background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 14px 20px; border-radius: 14px; font-size: var(--text-sm); font-weight: 700; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
  .dd-toast.error { background: var(--color-brand-persimmon); }

  @media (max-width: 900px) {
    .detail-grid { grid-template-columns: 1fr; }
    .detail-hero { flex-direction: column; }
  }
</style>
