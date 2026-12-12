<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { fly } from 'svelte/transition';
  import { APP_CONFIG } from '$lib/config/app.config';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  type BillingCycle = 'monthly' | 'yearly';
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
  };

  let billingCycle: BillingCycle = 'monthly';
  let plans: PlanView[] = [];
  let plansLoading = false;
  let plansError = '';

  function isPopular(index: number, total: number): boolean {
    return total >= 3 && index === Math.floor(total / 2);
  }

  function annualSaving(plan: PlanView): number {
    const m = Number(plan.price_monthly) * 12;
    const y = Number(plan.price_yearly);
    if (!m || !y) return 0;
    return Math.round((1 - y / m) * 100);
  }

  async function loadPlans() {
    plansLoading = true;
    plansError = '';
    try {
      const res = await fetch(`${API}/v1/auth/plans`, { headers: { Accept: 'application/json' } });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to load plans.');
      plans = json.plans ?? [];
    } catch (e: unknown) {
      plansError = e instanceof Error ? e.message : 'Failed to load plans.';
    } finally {
      plansLoading = false;
    }
  }

  onMount(() => {
    void loadPlans();
  });
</script>

<div class="mps">
  <div class="mps-header reveal">
    <span class="mps-kicker">Simple pricing</span>
    <h2 class="mps-title">Plans that grow <span class="mps-title-accent">with you.</span></h2>
    <p class="mps-sub">Start with a trial where available. Upgrade or cancel anytime. No hidden fees.</p>

    <div class="mps-billing-toggle">
      <button
        type="button"
        class="mps-toggle-opt"
        class:mps-toggle-active={billingCycle === 'monthly'}
        on:click={() => (billingCycle = 'monthly')}
      >
        Monthly
      </button>
      <button
        type="button"
        class="mps-toggle-opt"
        class:mps-toggle-active={billingCycle === 'yearly'}
        on:click={() => (billingCycle = 'yearly')}
      >
        Yearly
        <span class="mps-toggle-save">Save 20%</span>
      </button>
    </div>
  </div>

  {#if plansLoading}
    <div class="mps-loading">
      {#each { length: 4 } as _}
        <div class="mps-card-sk"></div>
      {/each}
    </div>
  {:else if plansError}
    <div class="mps-error">
      {plansError}
      <button type="button" class="mps-retry" on:click={loadPlans}>Retry</button>
    </div>
  {:else}
    <div class="mps-grid">
      {#each plans as plan, i}
        {@const featured = isPopular(i, plans.length)}
        <div
          class="mps-card reveal"
          class:mps-card-featured={featured}
          style="--delay:{i * 40}ms"
        >
          {#if featured}
            <div class="mps-badge">Most Popular</div>
          {/if}

          <div class="mps-card-top">
            <div class="mps-name-row">
              <span class="mps-name">{plan.name}</span>
            </div>

            <div class="mps-price-row">
              <span class="mps-currency">$</span>
              <span class="mps-amount">
                {billingCycle === 'yearly'
                  ? Number(plan.price_yearly).toFixed(0)
                  : Number(plan.price_monthly).toFixed(0)}
              </span>
              <span class="mps-period">/{billingCycle === 'yearly' ? 'yr' : 'mo'}</span>
            </div>

            {#if billingCycle === 'yearly' && annualSaving(plan) > 0}
              <div class="mps-saving" in:fly={{ y: 4, duration: 200 }}>
                ~${(Number(plan.price_yearly) / 12).toFixed(0)}/mo · <strong>Save {annualSaving(plan)}%</strong>
              </div>
            {/if}

            <div class="mps-trial">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                ><circle cx="12" cy="12" r="10" /><polyline points="12 6 12 12 16 14" /></svg
              >
              {plan.trial_days}-day free trial
            </div>
          </div>

          <div class="mps-divider"></div>

          <ul class="mps-features">
            <li class="mps-feat">
              <span class="mps-feat-check">✓</span>
              {plan.max_branches === 999 ? 'Unlimited branches' : `${plan.max_branches} branch${plan.max_branches > 1 ? 'es' : ''}`}
            </li>
            <li class="mps-feat">
              <span class="mps-feat-check">✓</span>
              {plan.max_users === 9999 ? 'Unlimited users' : `${plan.max_users} team members`}
            </li>
            {#each (plan.features ?? []).slice(0, 4) as feat}
              <li class="mps-feat"><span class="mps-feat-check">✓</span>{feat}</li>
            {/each}
          </ul>

          <button type="button" class="mps-cta" class:mps-cta-featured={featured} on:click={() => goto('/register')}>
            Register now
          </button>
        </div>
      {/each}
    </div>
  {/if}

  <p class="mps-foot reveal">
    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
      ><path
        d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"
      /></svg
    >
    Payments are secured by Stripe when you subscribe during registration.
  </p>
</div>

<style>
  .mps {
    max-width: 1200px;
    margin: 0 auto;
    padding: 0 24px 100px;
  }

  .mps-header {
    text-align: center;
    margin-bottom: 40px;
  }

  .mps-kicker {
    display: inline-block;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-brand-persimmon);
    margin-bottom: 12px;
  }

  .mps-title {
    font-size: clamp(28px, 4vw, 44px);
    font-weight: 900;
    line-height: 1.12;
    letter-spacing: -0.03em;
    margin: 0 0 16px;
    color: var(--color-text-ink);
  }

  .mps-title-accent {
    color: var(--color-brand-persimmon);
  }

  .mps-sub {
    font-size: 16px;
    color: var(--color-text-pebble);
    font-weight: 500;
    max-width: 560px;
    margin: 0 auto 28px;
    line-height: 1.6;
  }

  .mps-billing-toggle {
    display: inline-flex;
    background: var(--color-surface-pure);
    border: 1.5px solid rgba(26, 26, 26, 0.1);
    border-radius: 999px;
    padding: 5px;
    gap: 2px;
  }

  .mps-toggle-opt {
    padding: 8px 20px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    border: none;
    cursor: pointer;
    font-family: inherit;
    background: transparent;
    color: rgba(26, 26, 26, 0.45);
    transition: all 0.2s;
    display: flex;
    align-items: center;
    gap: 6px;
  }

  .mps-toggle-opt.mps-toggle-active {
    background: #1a1a1a;
    color: #fff;
  }

  .mps-toggle-save {
    background: #e34234;
    color: #fff;
    font-size: 9px;
    font-weight: 900;
    padding: 2px 7px;
    border-radius: 999px;
    letter-spacing: 0.08em;
  }

  .mps-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 16px;
    max-width: 1100px;
    margin: 0 auto;
  }

  .mps-card {
    position: relative;
    background: #fff;
    border: 2px solid rgba(26, 26, 26, 0.07);
    border-radius: 22px;
    padding: 28px 24px;
    text-align: left;
    transition: all 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
    display: flex;
    flex-direction: column;
    gap: 20px;
    min-height: 380px;
  }

  .mps-card:hover {
    border-color: rgba(26, 26, 26, 0.15);
    transform: translateY(-3px);
    box-shadow: 0 12px 40px rgba(0, 0, 0, 0.08);
  }

  .mps-card-featured {
    background: #1a1a1a;
    border-color: #1a1a1a;
    color: #fff;
  }

  .mps-badge {
    position: absolute;
    top: -12px;
    left: 50%;
    transform: translateX(-50%);
    background: #e34234;
    color: #fff;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    padding: 5px 14px;
    border-radius: 999px;
    white-space: nowrap;
  }

  .mps-card-top {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .mps-name-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
  }

  .mps-name {
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.15em;
    opacity: 0.6;
  }

  .mps-card-featured .mps-name {
    opacity: 0.7;
    color: #fff;
  }

  .mps-price-row {
    display: flex;
    align-items: baseline;
    gap: 2px;
  }

  .mps-currency {
    font-size: 20px;
    font-weight: 900;
    line-height: 1;
    color: #1a1a1a;
  }

  .mps-card-featured .mps-currency {
    color: #fff;
  }

  .mps-amount {
    font-size: 44px;
    font-weight: 900;
    line-height: 1;
    letter-spacing: -0.03em;
    color: #1a1a1a;
  }

  .mps-card-featured .mps-amount {
    color: #fff;
  }

  .mps-period {
    font-size: 14px;
    font-weight: 500;
    color: rgba(26, 26, 26, 0.4);
    margin-left: 2px;
  }

  .mps-card-featured .mps-period {
    color: rgba(255, 255, 255, 0.45);
  }

  .mps-saving {
    font-size: 11px;
    font-weight: 600;
    color: #16a34a;
  }

  .mps-card-featured .mps-saving {
    color: #86efac;
  }

  .mps-trial {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 11px;
    font-weight: 700;
    color: rgba(26, 26, 26, 0.4);
    margin-top: 2px;
  }

  .mps-card-featured .mps-trial {
    color: rgba(255, 255, 255, 0.45);
  }

  .mps-divider {
    height: 1px;
    background: rgba(26, 26, 26, 0.08);
  }

  .mps-card-featured .mps-divider {
    background: rgba(255, 255, 255, 0.12);
  }

  .mps-features {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 9px;
    flex: 1;
  }

  .mps-feat {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: rgba(26, 26, 26, 0.75);
    line-height: 1.4;
  }

  .mps-card-featured .mps-feat {
    color: rgba(255, 255, 255, 0.75);
  }

  .mps-feat-check {
    color: #e34234;
    font-weight: 900;
    flex-shrink: 0;
    font-size: 14px;
  }

  .mps-cta {
    margin-top: auto;
    width: 100%;
    padding: 14px 16px;
    border-radius: 12px;
    font-size: 13px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    border: 2px solid rgba(26, 26, 26, 0.12);
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
    cursor: pointer;
    font-family: inherit;
    transition: all 0.2s;
  }

  .mps-cta:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }

  .mps-cta-featured {
    background: #e34234;
    border-color: #e34234;
    color: #fff;
  }

  .mps-cta-featured:hover {
    filter: brightness(1.05);
    color: #fff;
  }

  .mps-loading {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 16px;
  }

  .mps-card-sk {
    height: 380px;
    border-radius: 22px;
    background: linear-gradient(
      90deg,
      rgba(26, 26, 26, 0.05) 25%,
      rgba(26, 26, 26, 0.02) 37%,
      rgba(26, 26, 26, 0.05) 63%
    );
    background-size: 400% 100%;
    animation: mps-shimmer 1.4s ease infinite;
  }

  @keyframes mps-shimmer {
    0% {
      background-position: 100% 0;
    }
    100% {
      background-position: -100% 0;
    }
  }

  .mps-error {
    text-align: center;
    color: #e34234;
    font-weight: 700;
    font-size: 14px;
  }

  .mps-retry {
    margin-left: 8px;
    background: none;
    border: none;
    color: var(--color-brand-persimmon);
    font-weight: 800;
    cursor: pointer;
    text-decoration: underline;
    font-family: inherit;
  }

  .mps-foot {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 600;
    margin-top: 32px;
    text-align: center;
  }

  @media (max-width: 1024px) {
    .mps {
      padding: 0 max(20px, env(safe-area-inset-right, 0px)) 80px max(20px, env(safe-area-inset-left, 0px));
    }
    .mps-header {
      margin-bottom: 32px;
    }
    .mps-billing-toggle {
      flex-wrap: wrap;
      justify-content: center;
      row-gap: 8px;
      max-width: 100%;
    }
    .mps-toggle-opt {
      padding: 8px 16px;
      font-size: 11px;
    }
    .mps-grid {
      gap: 14px;
    }
  }

  @media (max-width: 600px) {
    .mps {
      padding: 0 max(16px, env(safe-area-inset-right, 0px)) 60px max(16px, env(safe-area-inset-left, 0px));
    }
    .mps-grid {
      grid-template-columns: 1fr;
    }
    .mps-foot {
      flex-direction: column;
      gap: 6px;
    }
  }
</style>
