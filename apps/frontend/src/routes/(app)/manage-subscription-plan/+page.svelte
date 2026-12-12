<script lang="ts">
  import { fade, fly, scale, slide } from 'svelte/transition';
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { loadStripe, type Stripe, type StripeElements } from '@stripe/stripe-js';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { effectiveOffline } from '$lib/offline/sync-health';

  // --- SUBSCRIPTION STATE ---
  let isYearly = false;
  let currentPlan = 'Pro';
  let isChangingPlan = false;
  let plansLoading = false;
  let plansError = '';
  let actionError = '';
  let actionSuccess = '';
  let isLoadingSubscription = false;
  let isLoadingInvoices = false;
  let isCanceling = false;
  let cancelAtPeriodEnd = false;
  let scheduledCancelAt = '';
  let showPendingStripeSync = false;
  let renewalDateLabel = '';
  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  // --- PAYMENT METHOD STATE ---
  type PaymentMethod = {
    type: string;
    brand: string;
    last4: string;
    exp_month: number | null;
    exp_year: number | null;
  };
  let paymentMethod: PaymentMethod | null = null;
  let isLoadingPM = false;
  let showUpdatePMModal = false;
  let isPreparingSetup = false;
  let isConfirmingSetup = false;
  let pmError = '';
  let pmSuccess = '';
  let stripe: Stripe | null = null;
  let setupElements: StripeElements | null = null;
  let setupMounted = false;

  type PlanView = {
    id: number;
    name: string;
    slug: string;
    price_monthly: string;
    price_yearly: string;
    currency: string;
    trial_days: number;
    features: string[];
    max_branches: number;
    max_users: number;
    sort_order: number;
  };

  type InvoiceView = {
    id: string;
    invoice_no: string;
    date: string;
    amount: number;
    currency: string;
    status: string;
    invoice_pdf_url?: string | null;
  };

  let plans: PlanView[] = [];
  let billingHistory: InvoiceView[] = [];
  let showConfirmModal = false;
  let pendingPlanName = '';

  function toArray<T>(value: unknown): T[] {
    return Array.isArray(value) ? (value as T[]) : [];
  }

  const colorBySlug: Record<string, string> = {
    macro: '#94A3B8',
    starter: '#1E293B',
    pro: '#E8382B',
    enterprise: '#0F172A'
  };

  $: mappedPlans = plans.map((plan) => ({
    ...plan,
    color: colorBySlug[plan.slug] ?? '#1E293B',
    popular: plan.slug === 'pro',
    amount: Number(isYearly ? plan.price_yearly : plan.price_monthly),
    monthlyEquivalent: Number(plan.price_yearly) / 12
  }));
  $: currentPlanOrder = plans.find((p) => p.name === currentPlan)?.sort_order ?? 0;
  $: pendingPlan = mappedPlans.find((p) => p.name === pendingPlanName);
  $: pendingPlanOrder = pendingPlan?.sort_order ?? 0;
  $: pendingActionType = pendingPlanOrder > currentPlanOrder ? 'upgrade' : 'downgrade';

  function authHeaders() {
    const token = localStorage.getItem('dd_token');
    return {
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    };
  }

  onMount(async () => {
    if (!APP_CONFIG.features.subscriptionBilling) {
      goto('/dashboard', { replaceState: true });
      return;
    }
    await Promise.all([loadPlans(), loadCurrentSubscription(), loadInvoices(), loadPaymentMethod()]);
    await loadStripeClient();
  });

  async function loadStripeClient() {
    try {
      const res = await fetch(`${API}/v1/auth/stripe-config`, { headers: { Accept: 'application/json' } });
      const json = await res.json().catch(() => ({}));
      if (json.publishable_key) stripe = await loadStripe(json.publishable_key);
    } catch { /* no-op */ }
  }

  async function loadPaymentMethod() {
    isLoadingPM = true;
    try {
      const res = await fetch(`${API}/v1/auth/billing/payment-method`, { headers: authHeaders() });
      const json = await res.json().catch(() => ({}));
      if (res.ok) paymentMethod = json.payment_method ?? null;
    } catch { /* no-op */ } finally {
      isLoadingPM = false;
    }
  }

  async function openUpdatePMModal() {
    pmError = '';
    pmSuccess = '';
    showUpdatePMModal = true;
    if (!stripe) return;
    if (setupMounted) return; // already initialised

    isPreparingSetup = true;
    try {
      const res = await fetch(`${API}/v1/auth/billing/create-setup-intent`, {
        method: 'POST',
        headers: authHeaders(),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok || !json.client_secret) throw new Error(json.message ?? 'Could not initialise payment form.');

      setupElements = stripe.elements({ clientSecret: json.client_secret, appearance: { theme: 'stripe' } });
      const el = setupElements.create('payment', { layout: 'tabs' });
      el.mount('#setup-payment-element');
      setupMounted = true;
    } catch (e: any) {
      pmError = e?.message ?? 'Failed to load payment form.';
    } finally {
      isPreparingSetup = false;
    }
  }

  function closeUpdatePMModal() {
    showUpdatePMModal = false;
    pmError = '';
    pmSuccess = '';
    // don't destroy the element — re-use it if user reopens
  }

  async function handleUpdatePaymentMethod() {
    if (!stripe || !setupElements || isConfirmingSetup) return;
    isConfirmingSetup = true;
    pmError = '';
    try {
      const result = await stripe.confirmSetup({
        elements: setupElements,
        redirect: 'if_required',
      });

      if (result.error) throw new Error(result.error.message ?? 'Setup failed.');

      const pmId = result.setupIntent?.payment_method as string | undefined;
      if (!pmId) throw new Error('No payment method returned from Stripe.');

      const res = await fetch(`${API}/v1/auth/billing/update-payment-method`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...authHeaders() },
        body: JSON.stringify({ payment_method_id: pmId }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to save payment method.');

      paymentMethod = json.payment_method ?? paymentMethod;
      pmSuccess = 'Payment method updated successfully.';
      setupMounted = false; // reset so next open re-creates element
      setupElements = null;
      setTimeout(() => closeUpdatePMModal(), 1800);
    } catch (e: any) {
      pmError = e?.message ?? 'Something went wrong.';
    } finally {
      isConfirmingSetup = false;
    }
  }

  function cardBrandLabel(brand: string): string {
    const map: Record<string, string> = {
      visa: 'VISA', mastercard: 'MC', amex: 'AMEX',
      discover: 'DISC', jcb: 'JCB', unionpay: 'UP', diners: 'DC',
    };
    return map[brand?.toLowerCase()] ?? brand?.toUpperCase() ?? '••••';
  }

  function cardExpiry(m: number | null, y: number | null): string {
    if (!m || !y) return '—';
    return `${String(m).padStart(2, '0')}/${String(y).slice(-2)}`;
  }

  async function loadPlans() {
    plansLoading = true;
    plansError = '';
    try {
      const res = await fetch(`${API}/v1/auth/plans`, { headers: { Accept: 'application/json' } });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to load plans.');
      // Backend can return plans as either { plans: [...] } or { data: [...] }.
      plans = toArray<PlanView>(json.plans ?? json.data);
      if (!plans.find((p) => p.name === currentPlan) && plans.length > 0) {
        currentPlan = plans[0].name;
      }
    } catch (e: any) {
      plansError = e?.message ?? 'Failed to load plans.';
    } finally {
      plansLoading = false;
    }
  }

  async function loadCurrentSubscription() {
    isLoadingSubscription = true;
    actionError = '';
    try {
      const res = await fetch(`${API}/v1/auth/billing/subscription`, {
        headers: authHeaders(),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to load subscription.');
      const sub = json.subscription;
      if (sub?.plan?.name) currentPlan = sub.plan.name;
      isYearly = sub?.billing_cycle === 'yearly';
      renewalDateLabel = sub?.current_period_end
        ? new Date(sub.current_period_end).toLocaleDateString()
        : '';
      cancelAtPeriodEnd = !!sub?.cancel_at_period_end;
      scheduledCancelAt = sub?.scheduled_cancel_at
        ? new Date(sub.scheduled_cancel_at).toLocaleDateString()
        : '';
    } catch (e: any) {
      actionError = e?.message ?? 'Failed to load subscription.';
    } finally {
      isLoadingSubscription = false;
    }
  }

  async function loadInvoices() {
    isLoadingInvoices = true;
    try {
      const res = await fetch(`${API}/v1/auth/billing/invoices`, {
        headers: authHeaders(),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to load invoices.');
      const invoices = toArray<any>(json.invoices ?? json.data);
      billingHistory = invoices.map((inv: any) => ({
        id: String(inv.id),
        invoice_no: String(inv.invoice_no ?? ''),
        date: new Date(inv.date).toLocaleDateString(),
        amount: Number(inv.amount ?? 0),
        currency: String(inv.currency ?? 'USD'),
        status: String(inv.status ?? 'Paid'),
        invoice_pdf_url: inv.invoice_pdf_url ?? null,
      }));
    } catch {
      billingHistory = [];
    } finally {
      isLoadingInvoices = false;
    }
  }

  // --- INVOICE & PAGINATION STATE ---
  let currentPage = 1;
  const itemsPerPage = 3;
  $: totalPages = Math.ceil(billingHistory.length / itemsPerPage);
  $: paginatedInvoices = billingHistory.slice((currentPage - 1) * itemsPerPage, currentPage * itemsPerPage);

  function openPlanConfirmation(planName: string) {
    if (planName === currentPlan || isChangingPlan) return;
    pendingPlanName = planName;
    showConfirmModal = true;
  }

  const handleUpgrade = async (planName: string) => {
    if (planName === currentPlan) return;
    actionError = '';
    actionSuccess = '';
    showPendingStripeSync = false;

    if (planName === 'Enterprise') {
      alert("Redirecting to sales inquiry...");
      return;
    }

    const selectedPlan = plans.find((p) => p.name === planName);
    if (!selectedPlan) return;

    isChangingPlan = true;
    try {
      const res = await fetch(`${API}/v1/auth/billing/change-plan`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...authHeaders(),
        },
        body: JSON.stringify({
          plan_id: selectedPlan.id,
          billing_cycle: isYearly ? 'yearly' : 'monthly',
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to change plan.');
      currentPlan = planName;
      actionSuccess = json.message ?? 'Plan updated successfully.';
      showPendingStripeSync = json.stripe_synced === false;
      await loadCurrentSubscription();
    } catch (e: any) {
      actionError = e?.message ?? 'Failed to change plan.';
    } finally {
      isChangingPlan = false;
    }
  };

  function getPlanActionLabel(plan: (PlanView & { popular: boolean; color: string; amount: number; monthlyEquivalent: number })) {
    if (plan.name === currentPlan) return 'Current Plan';
    if (plan.name === 'Enterprise') return 'Contact Sales';
    return plan.sort_order > currentPlanOrder ? 'Upgrade' : 'Downgrade';
  }

  function getPlanEffectLabel(plan: (PlanView & { popular: boolean; color: string; amount: number; monthlyEquivalent: number })) {
    if (plan.name === currentPlan) {
      if (cancelAtPeriodEnd) return `Active until ${scheduledCancelAt || 'period end'}`;
      return 'Active now';
    }
    if (plan.name === 'Enterprise') return 'Sales-assisted migration';
    if (plan.sort_order > currentPlanOrder) return 'Immediate access. New price on next billing';
    return 'Downgrade applies on next billing';
  }

  const handleCancelAtPeriodEnd = async () => {
    if (cancelAtPeriodEnd || isCanceling) return;
    actionError = '';
    actionSuccess = '';
    isCanceling = true;
    try {
      const res = await fetch(`${API}/v1/auth/billing/cancel-at-period-end`, {
        method: 'POST',
        headers: authHeaders(),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to schedule cancellation.');
      actionSuccess = json.message ?? 'Cancellation scheduled.';
      await loadCurrentSubscription();
    } catch (e: any) {
      actionError = e?.message ?? 'Failed to schedule cancellation.';
    } finally {
      isCanceling = false;
    }
  };
</script>

<div class="billing-viewport app-page-shell">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="scroll-area">
    <header class="billing-header" in:fade>
        <span class="kicker">Billing & Usage</span>
        <h1>Manage Subscription</h1>
        <p>Choose the plan that best scales with your business network.</p>

        <div class="billing-toggle">
            <span class:active={!isYearly}>Monthly</span>
            <button type="button" class="toggle-switch" aria-label="Toggle yearly billing" on:click={() => (isYearly = !isYearly)}>
                <div class="knob" class:right={isYearly}></div>
            </button>
            <span class:active={isYearly}>Yearly <small class="save-tag">Save 20%</small></span>
        </div>
        {#if isLoadingSubscription}
          <div class="subtle-note sk-stack sk-root" id="sk-root">
            <div class="sk sk-line" style="width:240px;"></div>
            <div class="sk sk-line" style="width:170px;"></div>
          </div>
        {/if}
        {#if actionError}
          <p class="error-note">{actionError}</p>
        {/if}
        {#if actionSuccess}
          <p class="ok-note">{actionSuccess}</p>
        {/if}
        {#if showPendingStripeSync}
          <p class="sync-note">
            <span class="sync-dot"></span>
            Pending Stripe sync. Local plan is updated, but Stripe mapping needs configuration.
          </p>
        {/if}
    </header>

    <div class="pricing-grid">
        {#if plansLoading}
          <div class="sk-billing__plans">
            {#each { length: 3 } as _}
              <div class="sk-surface"><div class="sk sk-card" style="height:200px"></div></div>
            {/each}
          </div>
        {:else if plansError}
          <div class="bento-item error-card">{plansError}</div>
        {:else}
        {#each mappedPlans as plan, i}
            <div class="plan-card bento-item" 
                 class:popular={plan.popular}
                 class:current={currentPlan === plan.name}
                 in:fly={{y: 30, duration: 600, delay: i * 100}}>
                
                {#if plan.popular}
                    <div class="popular-badge">Most Popular</div>
                {/if}

                <div class="plan-top">
                    <h3 style="color: {plan.color}">{plan.name}</h3>
                    <div class="price-box">
                        <span class="currency">$</span>
                        <span class="amount">{plan.amount.toFixed(0)}</span>
                        <span class="period">/{isYearly ? 'yr' : 'mo'}</span>
                    </div>
                    <p
                      class="effect-label"
                      class:current={plan.name === currentPlan}
                      class:upgrade={plan.sort_order > currentPlanOrder && plan.name !== currentPlan}
                      class:downgrade={plan.sort_order < currentPlanOrder}
                    >
                      {getPlanEffectLabel(plan)}
                    </p>
                    <p class="desc">
                      {plan.max_branches >= 999 ? 'Unlimited' : plan.max_branches} branches ·
                      {plan.max_users >= 9999 ? ' Unlimited users' : ` ${plan.max_users} users`}
                      {#if isYearly}
                        <br />~${plan.monthlyEquivalent.toFixed(2)}/mo equivalent
                      {/if}
                    </p>
                </div>

                <div class="divider"></div>

                <ul class="feature-list">
                    {#each plan.features as feature}
                        <li>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke={plan.color} stroke-width="3"><path d="M20 6L9 17l-5-5"/></svg>
                            {feature}
                        </li>
                    {/each}
                </ul>

                <button class="btn-plan" 
                        class:active={currentPlan === plan.name}
                        disabled={isChangingPlan || $effectiveOffline}
                        style="background: {plan.color}"
                        title={$effectiveOffline ? 'Reconnect to the server to change plans.' : ''}
                        on:click={() => openPlanConfirmation(plan.name)}>
                    {#if isChangingPlan && currentPlan !== plan.name}
                        <span class="loader"></span>
                    {:else}
                        {getPlanActionLabel(plan)}
                    {/if}
                </button>
            </div>
        {/each}
        {/if}
    </div>

    <div class="billing-footer">
        <section class="payment-card bento-item" in:fly={{y: 20, duration: 600, delay: 500}}>
            <div class="section-title">
                <h3>Payment Method</h3>
                <button class="btn-text" disabled={$effectiveOffline} title={$effectiveOffline ? 'Requires connection to billing.' : ''} on:click={openUpdatePMModal}>
                  {paymentMethod ? 'Update' : 'Add Card'}
                </button>
            </div>

            {#if isLoadingPM}
              <div class="card-display card-display-skeleton">
                <div class="card-chip"></div>
                <div class="card-info">
                  <div class="sk sk-line" style="width:160px;height:14px;margin-bottom:8px;"></div>
                  <div class="sk sk-line" style="width:120px;height:11px;"></div>
                </div>
              </div>
            {:else if paymentMethod}
              <div class="card-display" in:fade>
                <div class="card-chip"></div>
                <div class="card-info">
                  <b>•••• •••• •••• {paymentMethod.last4 || '••••'}</b>
                  <span>{cardBrandLabel(paymentMethod.brand)} · Expires {cardExpiry(paymentMethod.exp_month, paymentMethod.exp_year)}</span>
                </div>
                <div class="card-brand-badge">{cardBrandLabel(paymentMethod.brand)}</div>
              </div>
            {:else}
              <div class="card-empty" in:fade>
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                <span>No payment method on file.</span>
                <button class="btn-add-card" disabled={$effectiveOffline} on:click={openUpdatePMModal}>Add a card</button>
              </div>
            {/if}
        </section>

        <section class="invoice-card bento-item" in:fly={{y: 20, duration: 600, delay: 600}}>
            <div class="section-title">
                <h3>Recent Invoices</h3>
                <div class="pagination-controls">
                    <button disabled={currentPage === 1} on:click={() => currentPage--}>Prev</button>
                    <span>{currentPage} / {totalPages}</span>
                    <button disabled={currentPage === totalPages} on:click={() => currentPage++}>Next</button>
                </div>
            </div>
            <div class="invoice-list">
                {#if isLoadingInvoices}
                    <div class="invoice-row sk-stack sk-root" id="sk-root">
                      <div class="sk sk-line" style="height:16px;"></div>
                      <div class="sk sk-line" style="height:16px;width:82%;"></div>
                      <div class="sk sk-line" style="height:16px;width:64%;"></div>
                    </div>
                {:else if billingHistory.length === 0}
                    <div class="invoice-row">No invoices available yet.</div>
                {:else}
                {#each paginatedInvoices as inv (inv.id)}
                    <div class="invoice-row" transition:slide>
                        <span class="inv-id">{inv.invoice_no || inv.id}</span>
                        <span class="inv-date">{inv.date}</span>
                        <span class="inv-amt">{inv.currency} {inv.amount.toFixed(2)}</span>
                        <span class="inv-status">{inv.status}</span>
                        <button type="button" class="dl-btn" aria-label="Download invoice PDF" disabled={!inv.invoice_pdf_url} on:click={() => inv.invoice_pdf_url && window.open(inv.invoice_pdf_url, '_blank')}>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>
                        </button>
                    </div>
                {/each}
                {/if}
            </div>
        </section>
    </div>

    <section class="cancel-card bento-item" in:fly={{y: 20, duration: 600, delay: 650}}>
      <div class="section-title">
        <h3>Cancellation</h3>
      </div>
      {#if cancelAtPeriodEnd}
        <p class="cancel-note ok">Cancellation is scheduled for {scheduledCancelAt || 'period end'}.</p>
      {:else}
        <p class="cancel-note">Need to stop your plan? You can cancel at the end of the current billing period.</p>
        <button class="btn-cancel" disabled={isCanceling || $effectiveOffline} title={$effectiveOffline ? 'Requires connection to billing.' : ''} on:click={handleCancelAtPeriodEnd}>
          {isCanceling ? 'Scheduling...' : 'Cancel at Period End'}
        </button>
      {/if}
    </section>
  </main>
</div>

{#if showUpdatePMModal}
  <div
    class="modal-overlay"
    transition:fade
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="confirm-modal bento-item pm-modal" in:fly={{ y: 20, duration: 220 }}>
      <div class="pm-modal-header">
        <h3>Update Payment Method</h3>
        <button class="pm-close-btn" on:click={closeUpdatePMModal} aria-label="Close">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>
      <p class="pm-modal-sub">Your card details go directly to Stripe — we never see or store your full card number.</p>

      {#if pmSuccess}
        <div class="pm-success" in:fly={{ y: -4 }}>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
          {pmSuccess}
        </div>
      {:else}
        {#if isPreparingSetup}
          <div class="pm-loading">
            <div class="pm-spinner"></div>
            <span>Preparing secure payment form…</span>
          </div>
        {:else if !stripe}
          <div class="pm-loading">
            <span>Stripe is not configured. Check VITE_STRIPE_KEY.</span>
          </div>
        {/if}
        <div id="setup-payment-element" style="min-height: 40px; margin: 16px 0;"></div>

        {#if pmError}
          <div class="pm-error" in:fly={{ y: 4 }}>{pmError}</div>
        {/if}

        <div class="confirm-actions">
          <button class="btn-secondary" on:click={closeUpdatePMModal} disabled={isConfirmingSetup}>Cancel</button>
          <button
            class="btn-primary"
            disabled={isPreparingSetup || isConfirmingSetup || !setupMounted || $effectiveOffline}
            on:click={handleUpdatePaymentMethod}
          >
            {isConfirmingSetup ? 'Saving…' : 'Save Card'}
          </button>
        </div>
      {/if}
    </div>
  </div>
{/if}

{#if showConfirmModal}
  <div
    class="modal-overlay"
    transition:fade
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="confirm-modal bento-item" in:fly={{ y: 20, duration: 220 }}>
      <h3>Confirm Plan Change</h3>
      <p>
        You are about to switch from <strong>{currentPlan}</strong> to <strong>{pendingPlanName}</strong>
        on <strong>{isYearly ? 'yearly' : 'monthly'}</strong> billing.
      </p>
      {#if pendingPlan}
        {#if pendingActionType === 'upgrade'}
          <p class="impact-note">
            This is an <strong>upgrade</strong>. Your plan access will update now, and your
            <strong> next billing on {renewalDateLabel || 'the renewal date'}</strong> will be
            <strong> {pendingPlan.currency} {pendingPlan.amount.toFixed(2)}</strong>.
          </p>
        {:else}
          <p class="impact-note">
            This is a <strong>downgrade</strong>. Your subscription will continue as-is for the current cycle.
            The <strong>new lower price</strong> takes effect on
            <strong> {renewalDateLabel || 'the next billing date'}</strong>:
            <strong> {pendingPlan.currency} {pendingPlan.amount.toFixed(2)}</strong>.
          </p>
        {/if}
      {/if}
      <div class="confirm-actions">
        <button class="btn-secondary" on:click={() => (showConfirmModal = false)}>Cancel</button>
        <button
          class="btn-primary"
          disabled={isChangingPlan || $effectiveOffline}
          title={$effectiveOffline ? 'Reconnect to confirm plan changes.' : ''}
          on:click={async () => {
            showConfirmModal = false;
            await handleUpgrade(pendingPlanName);
          }}
        >
          {isChangingPlan ? 'Updating...' : 'Confirm Update'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  /* .nav-back, .kicker, .bento-item, .divider, .btn-text come from pages.css */

  /* ── Viewport ─────────────────────────────────── */
  .billing-viewport { height: 100vh; width: 100vw; display: flex; background: var(--color-canvas-bone); }
  .scroll-area { flex: 1; overflow-y: auto; padding: var(--space-3xl) var(--space-2xl) 100px; scroll-behavior: smooth; }

  /* ── Header ───────────────────────────────────── */
  .billing-header { text-align: center; margin-bottom: 50px; }
  .billing-header h1 { font-size: var(--text-3xl); font-weight: 900; margin: 10px 0; letter-spacing: -2px; color: var(--color-text-ink); }
  .billing-header p { color: var(--color-text-pebble); font-weight: 500; font-size: var(--text-lg); }
  .subtle-note { margin-top: 10px; font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 700; }
  .error-note { margin-top: 12px; font-size: var(--text-xs); color: var(--color-brand-persimmon); font-weight: 800; }
  .ok-note { margin-top: 12px; font-size: var(--text-xs); color: var(--color-success-fg); font-weight: 800; }
  .sync-note {
    margin-top: 10px;
    display: inline-flex;
    align-items: center;
    gap: var(--space-sm);
    padding: var(--space-sm) 12px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    color: var(--color-warning-fg);
    background: var(--color-warning-bg);
    border: 1px solid var(--color-warning-bg);
  }
  .sync-dot {
    width: var(--space-sm);
    height: var(--space-sm);
    border-radius: 999px;
    background: var(--color-warning-fg);
  }

  /* ── Billing Toggle (monthly/yearly) ─────────── */
  .billing-toggle { display: flex; align-items: center; justify-content: center; gap: 15px; margin-top: 30px; }
  .billing-toggle span { font-weight: 800; color: var(--color-text-pebble); transition: 0.3s; }
  .billing-toggle span.active { color: var(--color-text-ink); }
  .toggle-switch { width: 60px; height: var(--space-xl); background: var(--color-nav-slate); border-radius: 20px; border: none; padding: var(--space-xs); cursor: pointer; position: relative; min-height: 44px; }
  .knob { width: var(--space-lg); height: var(--space-lg); background: var(--color-surface-pure); border-radius: 50%; transition: 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
  .knob.right { transform: translateX(28px); background: var(--color-brand-persimmon); }
  .save-tag { background: var(--color-success-bg); color: var(--color-success-fg); font-size: 10px; padding: 2px var(--space-sm); border-radius: 6px; margin-left: 5px; font-weight: 800; }

  /* ── Pricing Grid ─────────────────────────────── */
  .pricing-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: var(--space-lg); max-width: 1200px; margin: 0 auto; }

  /* Override .bento-item for plan cards */
  .plan-card { position: relative; padding: var(--space-2xl); display: flex; flex-direction: column; }
  .plan-card:hover { transform: translateY(-5px); border-color: var(--color-stroke-sand); }
  .plan-card.popular { border: 2px solid var(--color-brand-persimmon); box-shadow: 0 20px 40px rgba(227,66,52,0.1); z-index: 10; }
  .plan-card.current { border: 2px solid var(--color-nav-slate); background: var(--color-field-mist); }

  .popular-badge { position: absolute; top: -15px; left: 50%; transform: translateX(-50%); background: var(--color-brand-persimmon); color: var(--color-text-inverse); padding: 6px 15px; border-radius: var(--radius-bento-sm); font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: 1px; white-space: nowrap; }

  .plan-top h3 { font-size: var(--text-xl); font-weight: 900; text-transform: uppercase; margin: 0 0 15px; letter-spacing: 1px; }
  .price-box { display: flex; align-items: flex-end; gap: var(--space-xs); margin-bottom: 15px; }
  .currency { font-size: var(--text-xl); font-weight: 800; margin-bottom: var(--space-sm); color: var(--color-text-ink); }
  .amount { font-size: 48px; font-weight: 900; letter-spacing: -2px; color: var(--color-text-ink); }
  .period { font-size: 16px; font-weight: 700; color: var(--color-text-pebble); margin-bottom: 10px; }
  .effect-label {
    display: inline-block;
    margin: 2px 0 10px;
    font-size: 11px;
    font-weight: 800;
    color: var(--color-text-pebble);
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 999px;
    padding: 5px 10px;
  }
  .effect-label.current {
    color: var(--color-success-fg);
    background: var(--color-success-bg);
    border-color: var(--color-success-bg);
  }
  .effect-label.upgrade {
    color: var(--color-info-fg);
    background: var(--color-info-bg);
    border-color: var(--color-info-bg);
  }
  .effect-label.downgrade {
    color: var(--color-warning-fg);
    background: var(--color-warning-bg);
    border-color: var(--color-warning-bg);
  }
  .desc { font-size: 14px; color: var(--color-text-pebble); font-weight: 500; line-height: 1.5; margin: 0; min-height: 42px; }

  .feature-list { list-style: none; padding: 0; margin: 0 0 35px; flex: 1; }
  .feature-list li { display: flex; align-items: center; gap: 12px; font-size: 14px; font-weight: 700; color: var(--color-text-ink); margin-bottom: 14px; }

  .btn-plan { width: 100%; padding: var(--space-md); border-radius: var(--radius-bento-md); border: none; color: var(--color-text-inverse); font-weight: 800; font-size: var(--text-base); font-family: inherit; cursor: pointer; transition: 0.3s; display: flex; align-items: center; justify-content: center; min-height: 44px; }
  .btn-plan:hover:not(:disabled) { transform: scale(1.02) translateY(-1px); opacity: 0.95; box-shadow: var(--shadow-lifted); }
  .btn-plan:disabled { opacity: 0.7; cursor: not-allowed; }
  .btn-plan.active { cursor: default; filter: grayscale(0.5); opacity: 0.85; }

  /* ── Footer (payment + invoices) ─────────────── */
  .billing-footer { display: grid; grid-template-columns: 450px 1fr; gap: var(--space-lg); max-width: 1200px; margin: var(--space-2xl) auto 0; }
  .section-title { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; }
  .section-title h3 { font-size: var(--text-lg); font-weight: 900; margin: 0; }

  .card-display { background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 30px; border-radius: 25px; display: flex; align-items: center; gap: 20px; position: relative; overflow: hidden; }
  .card-display-skeleton { opacity: 0.6; }
  .card-chip { width: var(--space-2xl); height: 30px; background: var(--color-field-mist); border-radius: 6px; opacity: 0.3; flex-shrink: 0; }
  .card-info { flex: 1; }
  .card-info b { display: block; font-size: 16px; letter-spacing: 2px; margin-bottom: var(--space-xs); }
  .card-info span { font-size: var(--text-xs); color: rgba(255,255,255,0.5); }
  .card-brand-badge { font-style: italic; font-weight: 900; font-size: var(--text-lg); opacity: 0.45; letter-spacing: 1px; }

  .card-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 10px;
    padding: 32px;
    border-radius: 20px;
    border: 2px dashed var(--color-stroke-sand);
    color: var(--color-text-pebble);
    font-size: 14px;
    font-weight: 600;
    text-align: center;
  }
  .btn-add-card {
    background: var(--color-brand-persimmon);
    color: #fff;
    border: none;
    border-radius: 10px;
    padding: 9px 20px;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    margin-top: 4px;
    min-height: 44px;
  }

  /* PM Modal */
  .pm-modal { max-width: 520px; }
  .pm-modal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
  .pm-modal-header h3 { margin: 0; font-size: var(--text-xl); font-weight: 900; letter-spacing: -0.5px; }
  .pm-close-btn { background: none; border: none; cursor: pointer; color: var(--color-text-pebble); display: flex; align-items: center; padding: 4px; border-radius: 6px; transition: 0.15s; }
  .pm-close-btn:hover { color: var(--color-brand-persimmon); }
  .pm-modal-sub { font-size: 13px; color: var(--color-text-pebble); font-weight: 500; margin: 0 0 4px; line-height: 1.5; }
  .pm-loading { display: flex; align-items: center; gap: 10px; padding: 20px 0; font-size: 13px; color: var(--color-text-pebble); font-weight: 600; }
  .pm-spinner { width: 18px; height: 18px; border: 2px solid var(--color-stroke-sand); border-top-color: var(--color-brand-persimmon); border-radius: 50%; animation: spin 0.7s linear infinite; flex-shrink: 0; }
  @keyframes spin { to { transform: rotate(360deg); } }
  .pm-error { display: flex; gap: 8px; background: #fff1f0; border: 1.5px solid rgba(227,66,52,0.2); color: var(--color-brand-persimmon); border-radius: 10px; padding: 11px 14px; font-size: 13px; font-weight: 700; margin-bottom: 8px; }
  .pm-success { display: flex; align-items: center; gap: 8px; background: var(--color-success-bg); color: var(--color-success-fg); border-radius: 12px; padding: 16px; font-size: 14px; font-weight: 800; margin: 12px 0; }

  /* ── Invoice Pagination ───────────────────────── */
  .pagination-controls { display: flex; align-items: center; gap: 12px; }
  .pagination-controls button { background: var(--color-field-mist); border: none; padding: 5px 12px; border-radius: var(--space-sm); font-weight: 800; font-size: var(--text-xs); cursor: pointer; font-family: inherit; transition: 0.2s; min-height: 44px; }
  .pagination-controls button:disabled { opacity: 0.4; cursor: default; }
  .pagination-controls span { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); }

  .invoice-list { display: flex; flex-direction: column; gap: 12px; }
  .invoice-row { display: flex; align-items: center; background: var(--color-field-mist); padding: var(--space-md) 25px; border-radius: 20px; font-size: 14px; font-weight: 700; border: 1px solid transparent; transition: 0.2s; }
  .invoice-row:hover { border-color: var(--color-stroke-sand); background: var(--color-surface-pure); }
  .inv-id { flex: 1; color: var(--color-text-ink); }
  .inv-date { flex: 1; color: var(--color-text-pebble); }
  .inv-amt { flex: 1; font-weight: 800; color: var(--color-text-ink); }
  .inv-status { background: var(--color-success-bg); color: var(--color-success-fg); padding: var(--space-xs) 10px; border-radius: var(--space-sm); font-size: 11px; margin-right: 20px; font-weight: 800; }
  .dl-btn { background: transparent; border: none; cursor: pointer; color: var(--color-text-pebble); transition: 0.2s; min-height: 44px; }
  .dl-btn:hover { color: var(--color-brand-persimmon); }
  .cancel-card { max-width: 1200px; margin: var(--space-lg) auto 0; }
  .cancel-note { margin: 0 0 14px; font-size: 14px; color: var(--color-text-pebble); font-weight: 600; }
  .cancel-note.ok { color: var(--color-success-fg); }
  .btn-cancel {
    background: var(--color-brand-persimmon);
    border: none;
    color: var(--color-text-inverse);
    border-radius: 14px;
    padding: 12px var(--space-md);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    min-height: 44px;
  }
  .btn-cancel:disabled { opacity: 0.6; cursor: not-allowed; }

  .modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(20, 20, 20, 0.45);
    backdrop-filter: blur(4px);
    z-index: 1200;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
  }
  .confirm-modal {
    width: min(560px, 100%);
    border-radius: var(--radius-bento-lg);
    background: var(--color-surface-pure);
  }
  .confirm-modal h3 {
    margin: 0 0 10px;
    font-size: var(--text-2xl);
    font-weight: 900;
    letter-spacing: -0.8px;
  }
  .confirm-modal p {
    margin: 0;
    color: var(--color-text-pebble);
    font-weight: 600;
    line-height: 1.6;
  }
  .impact-note {
    margin-top: 12px !important;
    padding: 10px 12px;
    border-radius: var(--radius-bento-sm);
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    color: var(--color-text-ink) !important;
    font-size: var(--text-sm);
  }
  .confirm-actions {
    margin-top: 22px;
    display: flex;
    justify-content: flex-end;
    gap: 10px;
  }
  .btn-secondary, .btn-primary {
    border: none;
    border-radius: var(--radius-bento-sm);
    padding: 10px 14px;
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    min-height: 44px;
  }
  .btn-secondary {
    background: var(--color-field-mist);
    color: var(--color-text-ink);
  }
  .btn-primary {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
  }

  /* ── Loader ───────────────────────────────────── */
  .loader { width: 20px; height: 20px; border: 3px solid rgba(255,255,255,0.3); border-radius: 50%; border-top-color: var(--color-text-inverse); animation: spin 0.8s linear infinite; }
  .sk-billing__plans { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--space-md); grid-column: 1 / -1; }
  .sk-surface { background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-lg); padding: var(--space-lg); }
  .sk { background: linear-gradient(90deg, var(--color-field-mist) 25%, var(--color-surface-pure) 37%, var(--color-field-mist) 63%); background-size: 400% 100%; animation: sk-shimmer 1.2s ease infinite; }
  .sk-card { height: 110px; border-radius: var(--radius-bento-sm); }
  @keyframes sk-shimmer { 0% { background-position: 100% 0; } 100% { background-position: -100% 0; } }
  .error-card { grid-column: 1 / -1; text-align: center; padding: var(--space-xl); font-weight: 700; color: var(--color-brand-persimmon); }
  @keyframes spin { to { transform: rotate(360deg); } }

  /* ── Responsive ───────────────────────────────── */
  @media (max-width: 1100px) {
    .billing-footer { grid-template-columns: 1fr; }
    .scroll-area { padding: var(--space-xl) var(--space-md) 80px; }
  }

  @media (max-width: 768px) {
    .scroll-area { padding: var(--space-2xl) 20px 100px 80px; }
    .billing-header h1 { font-size: var(--text-3xl); }
    .plan-card { padding: 25px; }
  }
</style>