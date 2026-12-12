<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { fly } from 'svelte/transition';
  import { tenantSettingsService } from '$lib/services/tenantSettings.service';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import CurrencySelect from '$lib/components/ui/CurrencySelect.svelte';
  import BranchAddressFields from '$lib/components/features/branch/BranchAddressFields.svelte';
  import TimezoneSelect from '$lib/components/ui/TimezoneSelect.svelte';
  import { effectiveOffline } from '$lib/offline/sync-health';

  let form: Record<string, string> = {
    business_name: '',
    hq_country: '',
    hq_state: '',
    hq_city: '',
    hq_address: '',
    hq_location_notes: '',
    hq_timezone: '',
    hq_latitude: '',
    hq_longitude: '',
    support_email: '',
    order_prefix: '',
    default_currency: '',
    default_timezone: '',
    receipt_footer: '',
    low_stock_threshold: '',
    guest_payment_enable_cashier: 'true',
    guest_payment_enable_card: 'false',
  };

  let isLoading = true;
  let isSaving = false;
  let loadError = '';
  let saveError = '';
  let saveSuccess = '';

  // ── Base currency (system-wide aggregation currency) ─────────────────
  let baseCurrency = '';
  let baseCurrencyOriginal = '';
  let baseCurrencySaving = false;
  let baseCurrencySuccess = '';
  let baseCurrencyError = '';

  let publishableConfigured = false;
  let publishableLast4 = '';
  let secretConfigured = false;

  let editPublishable = false;
  let editSecret = false;
  let newPublishable = '';
  let newSecret = '';
  let revealSecret = false;
  let hqLatitude: number | null = null;
  let hqLongitude: number | null = null;
  // Keep timezone fields unified: tenant default timezone == headquarters timezone.
  $: if (form.default_timezone && form.hq_timezone !== form.default_timezone) {
    form.hq_timezone = form.default_timezone;
  }
  $: cardPaymentEnabled = isTruthySetting(form.guest_payment_enable_card);

  function isTruthySetting(value: unknown): boolean {
    const normalized = String(value ?? '').trim().toLowerCase();
    return normalized === 'true' || normalized === '1' || normalized === 'yes' || normalized === 'on';
  }

  function bool(key: string): boolean {
    return isTruthySetting(form[key]);
  }

  function toggle(key: string): void {
    form[key] = bool(key) ? 'false' : 'true';
  }

  onMount(async () => {
    try {
      const [res, baseCcyRes] = await Promise.all([
        tenantSettingsService.getAll(),
        tenantSettingsService.getBaseCurrency().catch(() => null),
      ]);
      const d = res.data ?? {};
      for (const key of Object.keys(form)) {
        if (d[key] != null && d[key] !== '') form[key] = String(d[key]);
      }
      if (!d.guest_payment_enable_cashier) form.guest_payment_enable_cashier = 'true';
      if (!d.guest_payment_enable_card) form.guest_payment_enable_card = 'false';

      publishableConfigured = d['stripe_publishable_key_configured'] === 'true';
      publishableLast4 = d['stripe_publishable_key_last4'] ?? '';
      secretConfigured = d['stripe_secret_key_configured'] === 'true';

      if (baseCcyRes?.base_currency) {
        baseCurrency = baseCcyRes.base_currency;
        baseCurrencyOriginal = baseCcyRes.base_currency;
      }
      if (form.hq_timezone && !form.default_timezone) {
        form.default_timezone = form.hq_timezone;
      } else if (form.default_timezone && !form.hq_timezone) {
        form.hq_timezone = form.default_timezone;
      }
      hqLatitude = form.hq_latitude ? Number.parseFloat(form.hq_latitude) : null;
      hqLongitude = form.hq_longitude ? Number.parseFloat(form.hq_longitude) : null;
    } catch (e: any) {
      loadError = e?.message ?? 'Failed to load settings.';
    } finally {
      isLoading = false;
    }
  });

  async function saveBaseCurrency() {
    if (!baseCurrency || baseCurrency === baseCurrencyOriginal) return;
    baseCurrencySaving = true;
    baseCurrencySuccess = '';
    baseCurrencyError = '';
    try {
      const res = await tenantSettingsService.updateBaseCurrency(baseCurrency);
      baseCurrencyOriginal = res.base_currency;
      baseCurrencySuccess = 'System base currency updated. Historical orders are not recomputed.';
      setTimeout(() => (baseCurrencySuccess = ''), 4000);
    } catch (e: any) {
      baseCurrencyError = e?.message ?? 'Failed to update base currency.';
    } finally {
      baseCurrencySaving = false;
    }
  }

  async function save() {
    isSaving = true;
    saveError = '';
    saveSuccess = '';
    try {
      form.hq_latitude = hqLatitude == null ? '' : String(hqLatitude);
      form.hq_longitude = hqLongitude == null ? '' : String(hqLongitude);
      const cashierOn = form.guest_payment_enable_cashier !== 'false';
      const cardOn = isTruthySetting(form.guest_payment_enable_card);

      if (!cashierOn && !cardOn) {
        saveError = 'At least one guest payment method must be enabled (Cashier or Card).';
        return;
      }
      if (cardOn) {
        const hasPub = publishableConfigured || (editPublishable && newPublishable.trim() !== '');
        const hasSec = secretConfigured || (editSecret && newSecret.trim() !== '');
        if (!hasPub || !hasSec) {
          saveError = 'Both Stripe keys are required when card payment is enabled.';
          return;
        }
      }

      const payload: Record<string, string | null> = {};
      for (const [k, v] of Object.entries(form)) {
        payload[k] = v?.trim() || null;
      }
      if (editPublishable && newPublishable.trim()) {
        payload['stripe_publishable_key'] = newPublishable.trim();
      }
      if (editSecret && newSecret.trim()) {
        payload['stripe_secret_key'] = newSecret.trim();
      }

      await tenantSettingsService.update(payload);

      if (editPublishable && newPublishable.trim()) {
        publishableConfigured = true;
        publishableLast4 = newPublishable.trim().slice(-4);
        editPublishable = false;
        newPublishable = '';
      }
      if (editSecret && newSecret.trim()) {
        secretConfigured = true;
        editSecret = false;
        newSecret = '';
        revealSecret = false;
      }

      saveSuccess = 'Settings saved successfully.';
      setTimeout(() => (saveSuccess = ''), 5000);
    } catch (e: any) {
      saveError = e?.message ?? 'Failed to save settings.';
    } finally {
      isSaving = false;
    }
  }

</script>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <div class="canvas">

      <!-- ── Hero ──────────────────────────────────────── -->
      <header class="hero" in:fly={{ y: -8, duration: 320 }}>
        <div class="hero-text">
          <p class="hero-kicker">Organization · Global Configuration</p>
          <h1 class="hero-title">Tenant Settings</h1>
          <p class="hero-sub">Platform-wide defaults applied across all branches and storefronts.</p>
        </div>
        <div class="hero-icon" aria-hidden="true">
          <AppStrokeIcon name="cog" size={56} strokeWidth={1.3} />
        </div>
      </header>

      {#if isLoading}
        <div class="state-loading">
          <div class="spin-lg"></div>
          <span>Loading settings…</span>
        </div>

      {:else if loadError}
        <div class="banner banner-error">{loadError}</div>

      {:else}
        <div in:fly={{ y: 8, duration: 250 }}>

          <section class="card">
            <div class="card-head">
              <span class="c-icon"><AppStrokeIcon name="map-pin" size={16} strokeWidth={2}/></span>
              <div>
                <h3>Business Profile</h3>
                <p>Business HQ location used in registration profile.</p>
              </div>
            </div>
            <div class="card-body">
              <BranchAddressFields
                idPrefix="tenant-hq"
                bind:country={form.hq_country}
                bind:state={form.hq_state}
                bind:city={form.hq_city}
                bind:address={form.hq_address}
                bind:latitude={hqLatitude}
                bind:longitude={hqLongitude}
                bind:locationNotes={form.hq_location_notes}
              />
              <div class="field">
                <label for="hq-timezone">Headquarters Timezone</label>
                <TimezoneSelect
                  id="hq-timezone"
                  bind:value={form.hq_timezone}
                  class="settings-select"
                  onValueChange={(tz) => {
                    form.hq_timezone = tz;
                    form.default_timezone = tz;
                  }}
                />
              </div>
            </div>
          </section>

          <!-- ── Row 1: Branding + Localization ──────── -->
          <div class="two-col">

            <section class="card">
              <div class="card-head">
                <span class="c-icon"><AppStrokeIcon name="tag" size={16} strokeWidth={2}/></span>
                <div>
                  <h3>Branding</h3>
                  <p>How your business appears platform-wide</p>
                </div>
              </div>
              <div class="card-body">
                <div class="field">
                  <label for="business_name">Business Name</label>
                  <input id="business_name" type="text" bind:value={form.business_name} placeholder="Your Restaurant Brand" />
                </div>
                <div class="field">
                  <label for="support_email">Support Email</label>
                  <input id="support_email" type="email" bind:value={form.support_email} placeholder="help@example.com" />
                </div>
                <div class="field">
                  <label for="order_prefix">Order Number Prefix</label>
                  <input id="order_prefix" type="text" bind:value={form.order_prefix} placeholder="ORD-" />
                  <span class="hint">Prepended to every order number</span>
                </div>
              </div>
            </section>

            <section class="card">
              <div class="card-head">
                <span class="c-icon"><AppStrokeIcon name="globe" size={16} strokeWidth={2}/></span>
                <div>
                  <h3>Localization</h3>
                  <p>Regional defaults for new branches</p>
                </div>
              </div>
              <div class="card-body">
                <div class="field">
                  <label for="default_timezone">Default Timezone</label>
                  <TimezoneSelect
                    id="default_timezone"
                    bind:value={form.default_timezone}
                    class="settings-select"
                    onValueChange={(tz) => {
                      form.default_timezone = tz;
                      form.hq_timezone = tz;
                    }}
                  />
                  <span class="hint">IANA timezone identifier</span>
                </div>
              </div>
            </section>

          </div>

          <!-- ── System Base Currency ──────────────── -->
          <section class="card base-currency-card">
            <div class="card-head">
              <span class="c-icon"><AppStrokeIcon name="arrows-exchange" size={16} strokeWidth={2}/></span>
              <div>
                <h3>System Base Currency</h3>
                <p>Used to normalise revenue across branches for the owner eagle-view dashboard</p>
              </div>
            </div>
            <div class="card-body">
              <div class="base-ccy-notice">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                  <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
                <span>
                  All future orders will be converted to this currency using the stored exchange rate at the time of the order.
                  <strong>Historical orders are not recomputed.</strong>
                  Changing this mid-operation will break the accuracy of combined-revenue aggregations.
                </span>
              </div>
              <div class="field">
                <label for="base_currency">System Base Currency</label>
                <CurrencySelect
                  id="base_currency"
                  value={baseCurrency}
                  class="settings-select"
                  onSelectChange={(code) => (baseCurrency = code)}
                />
              </div>
              {#if baseCurrencySuccess}
                <div class="banner banner-success">{baseCurrencySuccess}</div>
              {/if}
              {#if baseCurrencyError}
                <div class="banner banner-error">{baseCurrencyError}</div>
              {/if}
              <button
                class="btn-save-inline"
                on:click={saveBaseCurrency}
                disabled={baseCurrencySaving || !baseCurrency || baseCurrency === baseCurrencyOriginal}
              >
                {baseCurrencySaving ? 'Saving…' : 'Save Base Currency'}
              </button>
            </div>
          </section>

          <!-- ── Guest Payment Methods ──────────────── -->
          <section class="card">
            <div class="card-head">
              <span class="c-icon"><AppStrokeIcon name="credit-card" size={16} strokeWidth={2}/></span>
              <div>
                <h3>Guest Payment Methods</h3>
                <p>Control how guests pay at checkout — at least one must be enabled</p>
              </div>
            </div>
            <div class="card-body">
              <div class="pay-grid">

                <div class="pay-card" class:pay-card--on={bool('guest_payment_enable_cashier')}>
                  <div class="pay-info">
                    <span class="pay-ico cashier">
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="7" width="20" height="14" rx="2"/>
                        <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                      </svg>
                    </span>
                    <div>
                      <strong>Cashier Payment</strong>
                      <span>Guests pay at the counter</span>
                    </div>
                  </div>
                  <button
                    class="toggle" class:toggle--on={bool('guest_payment_enable_cashier')}
                    on:click={() => toggle('guest_payment_enable_cashier')}
                    role="switch" aria-checked={bool('guest_payment_enable_cashier')}
                    type="button" aria-label="Toggle cashier payment"
                  ><span class="knob"></span></button>
                </div>

                <div class="pay-card" class:pay-card--on={bool('guest_payment_enable_card')}>
                  <div class="pay-info">
                    <span class="pay-ico stripe">
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="1" y="4" width="22" height="16" rx="2"/>
                        <line x1="1" y1="10" x2="23" y2="10"/>
                      </svg>
                    </span>
                    <div>
                      <strong>Card Payment</strong>
                      <span>Guests pay online via Stripe</span>
                    </div>
                  </div>
                  <button
                    class="toggle" class:toggle--on={bool('guest_payment_enable_card')}
                    on:click={() => toggle('guest_payment_enable_card')}
                    role="switch" aria-checked={bool('guest_payment_enable_card')}
                    type="button" aria-label="Toggle card payment"
                  ><span class="knob"></span></button>
                </div>

              </div>
              {#if cardPaymentEnabled}
                <p class="hint">Stripe keys are required before saving with Card Payment enabled.</p>
              {/if}
            </div>
          </section>

          <!-- ── Stripe Integration ─────────────────── -->
          {#if cardPaymentEnabled}
          <section class="card card-stripe">
            <div class="card-head">
              <span class="c-icon c-icon--lock">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                  <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                </svg>
              </span>
              <div>
                <h3>Stripe Integration</h3>
                <p>Keys are encrypted at rest — only the last 4 characters are visible after saving</p>
              </div>
              <span class="enc-badge">
                <svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                  <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                </svg>
                Encrypted
              </span>
            </div>

            <div class="card-body" style="gap: 0; padding: 0;">

              <!-- Publishable Key -->
              <div class="key-row">
                <div class="key-meta">
                  <span class="key-label">Publishable Key</span>
                  <span class="key-type">Public · safe to expose client-side</span>
                </div>
                {#if editPublishable}
                  <div class="key-edit" in:fly={{ y: -4, duration: 140 }}>
                    <input
                      class="key-input"
                      type="text"
                      bind:value={newPublishable}
                      placeholder="pk_live_..."
                      autocomplete="off"
                      spellcheck="false"
                    />
                    <button class="btn-cancel" type="button" on:click={() => { editPublishable = false; newPublishable = ''; }}>
                      Cancel
                    </button>
                  </div>
                {:else}
                  <div class="key-display">
                    {#if publishableConfigured}
                      <span class="key-mask">pk_live_<span class="key-dots">••••••••••••</span><span class="key-last4">{publishableLast4}</span></span>
                    {:else}
                      <span class="key-empty">Not configured</span>
                    {/if}
                    <button class="btn-setkey" type="button" on:click={() => { editPublishable = true; newPublishable = ''; }}>
                      <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                      </svg>
                      {publishableConfigured ? 'Replace' : 'Set Key'}
                    </button>
                  </div>
                {/if}
              </div>

              <div class="key-divider"></div>

              <!-- Secret Key -->
              <div class="key-row">
                <div class="key-meta">
                  <span class="key-label">Secret Key</span>
                  <span class="key-type">Private · never expose client-side</span>
                </div>
                {#if editSecret}
                  <div class="key-edit" in:fly={{ y: -4, duration: 140 }}>
                    <div class="key-input-wrap">
                      <input
                        class="key-input"
                        type={revealSecret ? 'text' : 'password'}
                        bind:value={newSecret}
                        placeholder="sk_live_..."
                        autocomplete="new-password"
                        spellcheck="false"
                      />
                      <button
                        class="key-eye"
                        type="button"
                        on:click={() => (revealSecret = !revealSecret)}
                        aria-label={revealSecret ? 'Hide key' : 'Reveal key'}
                      >
                        {#if revealSecret}
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/>
                            <line x1="1" y1="1" x2="23" y2="23"/>
                          </svg>
                        {:else}
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                            <circle cx="12" cy="12" r="3"/>
                          </svg>
                        {/if}
                      </button>
                    </div>
                    <button class="btn-cancel" type="button" on:click={() => { editSecret = false; newSecret = ''; revealSecret = false; }}>
                      Cancel
                    </button>
                  </div>
                {:else}
                  <div class="key-display">
                    {#if secretConfigured}
                      <span class="key-mask">sk_live_<span class="key-dots">••••••••••••••••••••</span></span>
                      <span class="key-ok">
                        <svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                          <polyline points="20 6 9 17 4 12"/>
                        </svg>
                        Configured
                      </span>
                    {:else}
                      <span class="key-empty">Not configured</span>
                    {/if}
                    <button class="btn-setkey" type="button" on:click={() => { editSecret = true; newSecret = ''; }}>
                      <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                      </svg>
                      {secretConfigured ? 'Replace' : 'Set Key'}
                    </button>
                  </div>
                {/if}
              </div>

            </div>
          </section>
          {/if}

          <!-- ── Save Bar ────────────────────────────── -->
          {#if saveError}
            <div class="banner banner-error" in:fly={{ y: -4, duration: 160 }}>{saveError}</div>
          {/if}
          {#if saveSuccess}
            <div class="banner banner-success" in:fly={{ y: -4, duration: 160 }}>{saveSuccess}</div>
          {/if}

          <footer class="save-bar">
            <p class="save-note">Changes apply across all branches immediately after saving.</p>
            <button class="btn-save" type="button" on:click={save} disabled={isSaving || $effectiveOffline} title={$effectiveOffline ? 'Reconnect to save settings.' : ''}>
              {#if isSaving}
                <span class="spin-sm"></span> Saving…
              {:else}
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                  <polyline points="20 6 9 17 4 12"/>
                </svg>
                Save Settings
              {/if}
            </button>
          </footer>

        </div>
      {/if}

    </div>
  </div>
</div>

<style>
  /* ── Canvas ──────────────────────────────────────── */
  .canvas {
    max-width: 920px;
    display: flex;
    flex-direction: column;
    gap: 20px;
  }

  /* ── Hero ────────────────────────────────────────── */
  .hero {
    background: var(--color-nav-slate);
    color: white;
    border-radius: var(--radius-bento-lg);
    padding: 36px 40px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    position: relative;
    overflow: hidden;
    box-shadow: 0 10px 30px rgba(30,41,59,0.2);
  }

  .hero::before {
    content: '';
    position: absolute;
    top: -40%;
    right: -5%;
    width: 280px;
    height: 280px;
    background: var(--color-brand-persimmon);
    filter: blur(90px);
    opacity: 0.12;
    pointer-events: none;
    border-radius: 50%;
  }

  .hero-text { position: relative; z-index: 1; }

  .hero-kicker {
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    opacity: 0.4;
    margin: 0 0 10px;
  }

  .hero-title {
    font-size: 40px;
    font-weight: 900;
    letter-spacing: -1.5px;
    margin: 0 0 10px;
    line-height: 1;
  }

  .hero-sub {
    font-size: 13px;
    opacity: 0.5;
    font-weight: 500;
    margin: 0;
    max-width: 400px;
    line-height: 1.5;
  }

  .hero-icon {
    position: relative;
    z-index: 1;
    opacity: 0.18;
    color: white;
    flex-shrink: 0;
  }

  /* ── Cards ───────────────────────────────────────── */
  .card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    overflow: hidden;
    box-shadow: var(--shadow-organic);
  }

  .card-stripe {
    border-color: rgba(227, 66, 52, 0.15);
  }

  .card-head {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 20px 24px;
    border-bottom: 1px solid var(--color-stroke-sand);
  }

  .card-body {
    padding: 20px 24px;
    display: flex;
    flex-direction: column;
    gap: 18px;
  }

  .card-head h3 {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.7px;
    color: var(--color-text-ink);
    margin: 0 0 3px;
  }

  .card-head p {
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 500;
    margin: 0;
    line-height: 1.5;
  }

  .c-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    min-width: 30px;
    border-radius: 8px;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    margin-top: 1px;
  }

  .c-icon--lock {
    background: #fff2f0;
    color: var(--color-brand-persimmon);
  }

  .enc-badge {
    margin-left: auto;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    color: var(--color-brand-persimmon);
    background: #fff2f0;
    padding: 4px 10px;
    border-radius: 100px;
    border: 1px solid rgba(227,66,52,0.2);
    white-space: nowrap;
    align-self: flex-start;
  }

  /* ── Two-column layout ───────────────────────────── */
  .two-col {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
    align-items: start;
  }

  /* ── Fields ──────────────────────────────────────── */
  .field {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .field label {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    display: block;
  }
  .field input,
  .field :global(select.settings-select) {
    background: var(--color-field-mist);
    border: 1.5px solid transparent;
    padding: 10px 14px;
    border-radius: 10px;
    font-family: inherit;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-ink);
    transition: border-color 0.15s, background 0.15s;
    width: 100%;
    box-sizing: border-box;
    min-height: 40px;
  }

  .field input:focus,
  .field :global(select.settings-select:focus) {
    outline: none;
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  .hint {
    font-size: 11px;
    color: var(--color-text-pebble);
    font-weight: 500;
  }

  /* ── Toggle switch ───────────────────────────────── */
  .toggle {
    position: relative;
    width: 48px;
    min-width: 48px;
    height: 26px;
    border-radius: 13px;
    border: none;
    padding: 0;
    cursor: pointer;
    background: var(--color-stroke-sand);
    transition: background 0.2s;
  }

  .toggle--on {
    background: var(--color-brand-persimmon);
  }

  .knob {
    position: absolute;
    top: 3px;
    left: 3px;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    background: white;
    box-shadow: 0 1px 4px rgba(0,0,0,0.22);
    transition: left 0.2s;
  }

  .toggle--on .knob {
    left: 25px;
  }

  /* ── Payment cards ───────────────────────────────── */
  .pay-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px;
  }

  .pay-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 16px;
    border-radius: 14px;
    background: var(--color-field-mist);
    border: 1.5px solid transparent;
    transition: border-color 0.15s, background 0.15s;
  }

  .pay-card--on {
    border-color: rgba(227,66,52,0.18);
    background: #fff9f8;
  }

  .pay-info {
    display: flex;
    align-items: center;
    gap: 10px;
  }

  .pay-ico {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    min-width: 34px;
    border-radius: 9px;
    flex-shrink: 0;
  }

  .pay-ico.cashier { background: #eff6ff; color: #3b82f6; }
  .pay-ico.stripe  { background: #f0fdf4; color: #22c55e; }

  .pay-info strong {
    display: block;
    font-size: 13px;
    font-weight: 800;
    color: var(--color-text-ink);
    margin-bottom: 2px;
  }

  .pay-info span {
    font-size: 11px;
    color: var(--color-text-pebble);
    font-weight: 500;
  }

  /* ── API Key rows ────────────────────────────────── */
  .key-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 20px 24px;
  }

  .key-divider {
    height: 1px;
    background: var(--color-stroke-sand);
    margin: 0 24px;
  }

  .key-meta { flex-shrink: 0; }

  .key-label {
    display: block;
    font-size: 13px;
    font-weight: 800;
    color: var(--color-text-ink);
    margin-bottom: 3px;
  }

  .key-type {
    font-size: 11px;
    color: var(--color-text-pebble);
    font-weight: 500;
  }

  .key-display {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    justify-content: flex-end;
  }

  .key-mask {
    font-family: 'SF Mono', 'Fira Code', 'Fira Mono', monospace;
    font-size: 13px;
    font-weight: 600;
    background: var(--color-field-mist);
    padding: 6px 12px;
    border-radius: 8px;
    letter-spacing: 0.5px;
    color: var(--color-text-pebble);
  }

  .key-dots { color: var(--color-text-pebble); }
  .key-last4 { color: var(--color-text-ink); font-weight: 800; }

  .key-empty {
    font-size: 13px;
    color: var(--color-text-pebble);
    font-weight: 500;
    opacity: 0.6;
  }

  .key-ok {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 11px;
    font-weight: 700;
    color: #059669;
    background: #dcfce7;
    padding: 4px 10px;
    border-radius: 100px;
    border: 1px solid #bbf7d0;
  }

  .btn-setkey {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 12px;
    font-weight: 700;
    font-family: inherit;
    color: var(--color-text-pebble);
    background: var(--color-field-mist);
    border: 1.5px solid var(--color-stroke-sand);
    padding: 6px 12px;
    border-radius: 8px;
    cursor: pointer;
    transition: all 0.15s;
    white-space: nowrap;
    min-height: unset;
  }

  .btn-setkey:hover {
    color: var(--color-text-ink);
    border-color: var(--color-text-pebble);
  }

  .key-edit {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1;
    max-width: 400px;
    justify-content: flex-end;
  }

  .key-input-wrap {
    position: relative;
    flex: 1;
  }

  .key-input {
    width: 100%;
    background: var(--color-field-mist);
    border: 1.5px solid var(--color-stroke-sand);
    padding: 8px 12px;
    border-radius: 10px;
    font-family: 'SF Mono', 'Fira Code', 'Fira Mono', monospace;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-ink);
    transition: border-color 0.15s, background 0.15s;
    box-sizing: border-box;
    min-height: unset;
    height: 38px;
  }

  .key-input:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  .key-input-wrap .key-input {
    padding-right: 38px;
  }

  .key-eye {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    background: none;
    border: none;
    cursor: pointer;
    color: var(--color-text-pebble);
    padding: 4px;
    display: flex;
    align-items: center;
    min-height: unset;
    transition: color 0.15s;
  }

  .key-eye:hover { color: var(--color-text-ink); }

  .btn-cancel {
    font-size: 12px;
    font-weight: 700;
    font-family: inherit;
    color: var(--color-text-pebble);
    background: none;
    border: none;
    cursor: pointer;
    padding: 6px 4px;
    transition: color 0.15s;
    white-space: nowrap;
    min-height: unset;
  }

  .btn-cancel:hover { color: var(--color-text-ink); }

  /* ── Loading state ───────────────────────────────── */
  .state-loading {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 14px;
    min-height: 220px;
    color: var(--color-text-pebble);
    font-weight: 700;
    font-size: 13px;
  }

  /* ── Banners ─────────────────────────────────────── */
  .banner {
    padding: 12px 16px;
    border-radius: 12px;
    font-size: 13px;
    font-weight: 700;
  }

  .banner-error   { background: var(--color-error-bg);   color: var(--color-error-fg); }
  .banner-success { background: var(--color-success-bg); color: var(--color-success-fg); }

  /* ── Save bar ────────────────────────────────────── */
  .save-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
  }

  .save-note {
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 500;
    margin: 0;
  }

  .btn-save {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: var(--color-nav-slate);
    color: white;
    border: none;
    font-family: inherit;
    font-size: 13px;
    font-weight: 800;
    padding: 14px 28px;
    border-radius: 12px;
    cursor: pointer;
    transition: all 0.2s;
    min-height: 48px;
    min-width: 160px;
    justify-content: center;
    white-space: nowrap;
  }

  .btn-save:hover:not(:disabled) {
    background: var(--color-brand-persimmon);
    transform: translateY(-2px);
    box-shadow: 0 8px 24px rgba(227,66,52,0.25);
  }

  .btn-save:disabled { opacity: 0.55; cursor: not-allowed; }

  /* ── Spinners ────────────────────────────────────── */
  .spin-sm {
    width: 14px;
    height: 14px;
    border: 2.5px solid rgba(255,255,255,0.3);
    border-top-color: white;
    border-radius: 50%;
    animation: spin 0.7s linear infinite;
    flex-shrink: 0;
  }

  .spin-lg {
    width: 36px;
    height: 36px;
    border: 3px solid var(--color-stroke-sand);
    border-top-color: var(--color-brand-persimmon);
    border-radius: 50%;
    animation: spin 0.7s linear infinite;
  }

  @keyframes spin { to { transform: rotate(360deg); } }

  /* ── Responsive ──────────────────────────────────── */
  @media (max-width: 820px) {
    .hero { padding: 28px 24px; }
    .hero-title { font-size: 32px; }
    .hero-icon { display: none; }

    .two-col,
    .pay-grid {
      grid-template-columns: 1fr;
    }

    .key-row {
      flex-direction: column;
      align-items: flex-start;
      gap: 10px;
    }

    .key-display { justify-content: flex-start; }

    .key-edit {
      max-width: 100%;
      width: 100%;
      justify-content: flex-start;
    }

    .save-bar {
      flex-direction: column;
      align-items: stretch;
    }

    .btn-save { width: 100%; }
  }

  /* ── Base currency card ────────────────────────────────────────────── */
  .base-currency-card .card-body { display: flex; flex-direction: column; gap: 16px; }

  .base-ccy-notice {
    display: flex;
    gap: 10px;
    align-items: flex-start;
    background: rgba(234, 179, 8, 0.08);
    border: 1px solid rgba(234, 179, 8, 0.25);
    border-radius: var(--radius-bento-sm);
    padding: var(--space-md);
    font-size: var(--text-sm);
    font-weight: 500;
    color: var(--color-text-ink);
    line-height: 1.5;
  }
  .base-ccy-notice svg { flex-shrink: 0; margin-top: 2px; color: #92640a; }

  .btn-save-inline {
    align-self: flex-start;
    padding: 10px 20px;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    transition: opacity 0.15s;
    min-height: 44px;
  }
  .btn-save-inline:hover:not(:disabled) { opacity: 0.9; }
  .btn-save-inline:disabled { opacity: 0.45; cursor: not-allowed; }

</style>
