<script lang="ts">
  import { fade, fly, scale, slide } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { branchService } from '$lib/services/branch.service';
  import { taxService } from '$lib/services/tax.service';
  import type { DayHours } from '$lib/types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import CurrencySelect from '$lib/components/ui/CurrencySelect.svelte';
  import TimezoneSelect from '$lib/components/ui/TimezoneSelect.svelte';
  import BranchAddressFields from '$lib/components/features/branch/BranchAddressFields.svelte';
  import { getCountryLocaleDefaults } from '$lib/services/locale-defaults.service';

  // --- FORM STATE ---
  let branchData = {
    name: "",
    address: "",
    city: "",
    state: "",
    country: "",
    latitude: null as number | null,
    longitude: null as number | null,
    location_notes: "",
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'Asia/Singapore',
    currency: "SGD",
    exchange_rate_strategy: "per_transaction" as "per_transaction" | "daily_snapshot",
    phone: "",
    email: "",
    is_active: true,
  };

  let isSubmitting = false;
  let submitError = '';
  let errors: Record<string, string> = {};
  let prevCountry = '';
  let currentStep = 1;
  const totalSteps = 4;

  type StepItem = { id: number; label: string };
  const stepList: StepItem[] = [
    { id: 1, label: 'Branch Profile' },
    { id: 2, label: 'Identity & Currency' },
    { id: 3, label: 'Location Details' },
    { id: 4, label: 'Contact & Status' },
    { id: 5, label: 'Hours & Tax' },
  ];
  const DAYS = ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'] as const;
  const DAY_LABELS: Record<(typeof DAYS)[number], string> = {
    monday:'Monday', tuesday:'Tuesday', wednesday:'Wednesday', thursday:'Thursday',
    friday:'Friday', saturday:'Saturday', sunday:'Sunday',
  };
  let hoursForm: Record<string, DayHours> = Object.fromEntries(
    DAYS.map((d) => [d, { is_open: d !== 'sunday', open: '08:00', close: '22:00' }]),
  );
  let settingsForm = {
    support_email: '',
  };
  let taxDraft = {
    name: '',
    rate: '',
    type: 'exclusive' as 'inclusive' | 'exclusive',
    category: 'tax' as 'tax' | 'fee',
    application: 'all' as 'all' | 'dine_in' | 'takeaway' | 'delivery',
    is_active: true,
  };
  let taxFormError = '';
  let createdTaxes: Array<{
    name: string;
    rate: string;
    type: 'inclusive' | 'exclusive';
    category: 'tax' | 'fee';
    application: 'all' | 'dine_in' | 'takeaway' | 'delivery';
    is_active: boolean;
  }> = [];

  function applyCountryDefaults(code: string) {
    const defaults = getCountryLocaleDefaults(code);
    if (!defaults) return;
    branchData.timezone = defaults.timezone;
    branchData.currency = defaults.currency;
  }

  $: if (branchData.country !== prevCountry) {
    prevCountry = branchData.country;
    if (branchData.country) applyCountryDefaults(branchData.country);
  }

  function validateStep(step: number): boolean {
    if (step === 1) {
      if (!branchData.name.trim()) errors.name = 'Branch name is required.';
    }
    if (step === 2) {
      if (!branchData.currency.trim()) errors.currency = 'Currency is required.';
      if (!branchData.timezone.trim()) errors.timezone = 'Timezone is required.';
    }
    if (step === 3) {
      if (!branchData.country.trim()) errors.country = 'Country is required.';
      if (!branchData.city.trim()) errors.city = 'City is required.';
      if (!branchData.address.trim()) errors.address = 'Address is required.';
      if (branchData.latitude == null || branchData.longitude == null) {
        errors.latitude = 'Pin the branch location on the map.';
      }
    }
    return Object.keys(errors).length === 0;
  }

  function goStep(step: number) {
    if (step < 1 || step > totalSteps) return;
    if (step > currentStep) {
      errors = {};
      if (!validateStep(currentStep)) return;
    }
    currentStep = step;
  }

  function nextStep() {
    if (currentStep >= totalSteps) return;
    goStep(currentStep + 1);
  }

  function prevStep() {
    if (currentStep <= 1) return;
    currentStep -= 1;
  }

  function addTaxDraft() {
    taxFormError = '';
    const rateNum = parseFloat(taxDraft.rate);
    if (!taxDraft.name.trim()) {
      taxFormError = 'Tax name is required.';
      return;
    }
    if (Number.isNaN(rateNum) || rateNum < 0 || rateNum > 100) {
      taxFormError = 'Tax rate must be 0–100.';
      return;
    }
    createdTaxes = [
      ...createdTaxes,
      {
        name: taxDraft.name.trim(),
        rate: (rateNum / 100).toFixed(4),
        type: taxDraft.type,
        category: taxDraft.category,
        application: taxDraft.application,
        is_active: taxDraft.is_active,
      },
    ];
    taxDraft = {
      name: '',
      rate: '',
      type: 'exclusive',
      category: 'tax',
      application: 'all',
      is_active: true,
    };
  }

  function removeDraftTax(index: number) {
    createdTaxes = createdTaxes.filter((_, i) => i !== index);
  }

  const handleSubmit = async () => {
    errors = {};
    submitError = '';
    const allStepsValid = [1, 2, 3, 4].every((step) => validateStep(step));
    if (Object.keys(errors).length > 0) return;
    if (!allStepsValid) return;

    isSubmitting = true;
    try {
      const created = await branchService.create({
        name: branchData.name.trim(),
        address: branchData.address.trim(),
        city: branchData.city.trim(),
        country: branchData.country.trim().toUpperCase(),
        latitude: branchData.latitude as number,
        longitude: branchData.longitude as number,
        location_notes: branchData.location_notes.trim() || null,
        timezone: branchData.timezone.trim(),
        currency: branchData.currency.trim().toUpperCase(),
        exchange_rate_strategy: branchData.exchange_rate_strategy,
        phone: branchData.phone.trim() || undefined,
        email: branchData.email.trim() || undefined,
        is_active: branchData.is_active,
        operating_hours: hoursForm,
      });
      await branchService.updateSettings(created.data.id, {
        profile_state: branchData.state.trim() || null,
        support_email: settingsForm.support_email.trim() || null,
      });
      if (createdTaxes.length > 0) {
        for (const tax of createdTaxes) {
          await taxService.create({
            branch_id: created.data.id,
            name: tax.name,
            rate: Number(tax.rate),
            type: tax.type,
            category: tax.category,
            application: tax.application,
            is_active: tax.is_active,
          });
        }
      }
      alert(`Branch ${branchData.name} created successfully!`);
      goto('/branch');
    } catch (e: any) {
      submitError = e?.message ?? 'Failed to create branch.';
    } finally {
      isSubmitting = false;
    }
  };
</script>

<div class="create-viewport app-page-shell">
  <button type="button" class="nav-back" aria-label="Back to branches" on:click={() => goto('/branch')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="scroll-area">
    <div class="form-canvas">
      
      <div class="form-sections">
        <header class="form-intro" in:fly={{y: 20, duration: 500}}>
            <span class="kicker">Network Expansion</span>
            <h1>New Branch Setup</h1>
            <p>Configure your new location's identity and operational capacity.</p>
        </header>

        <nav class="tab-nav bento-item" in:fly={{ y: 10, duration: 250, delay: 80 }}>
          {#each stepList as step}
            <button
              type="button"
              class="tab-btn {currentStep === step.id ? 'active' : ''}"
              on:click={() => goStep(step.id)}
            >
              <span class="tab-step-num">{step.id}</span>
              <span>{step.label}</span>
            </button>
          {/each}
        </nav>

        {#if currentStep === 1}
          <section class="form-card bento-item" in:fly={{ y: 18, duration: 260 }}>
            <div class="card-header">
              <span class="icon" aria-hidden="true"><AppStrokeIcon name="building" size={24} strokeWidth={1.75} /></span>
              <h3>Branch Profile</h3>
            </div>
            <div class="input-grid">
              <div class="field span-2">
                <label for="create-branch-name">Branch Name</label>
                <input id="create-branch-name" type="text" bind:value={branchData.name} placeholder="e.g. Orchard Gateway" class:error={!!errors.name} />
                {#if errors.name}<span class="err-msg">{errors.name}</span>{/if}
              </div>
            </div>
          </section>
        {/if}

        {#if currentStep === 2}
          <section class="form-card bento-item" in:fly={{ y: 18, duration: 260 }}>
            <div class="card-header">
              <span class="icon" aria-hidden="true"><AppStrokeIcon name="credit-card" size={24} strokeWidth={1.75} /></span>
              <h3>Identity & Currency</h3>
            </div>
            <div class="input-grid">
              <div class="field">
                <label for="create-branch-currency">Currency (ISO3)</label>
                <CurrencySelect
                  id="create-branch-currency"
                  bind:value={branchData.currency}
                  fieldError={!!errors.currency}
                  required
                />
                {#if errors.currency}<span class="err-msg">{errors.currency}</span>{/if}
                <span class="currency-lock-note">
                  <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                  Currency can only be set once and cannot be changed after the first order.
                </span>
              </div>
              <div class="field">
                <label for="create-branch-timezone">Timezone</label>
                <TimezoneSelect
                  id="create-branch-timezone"
                  bind:value={branchData.timezone}
                  fieldError={!!errors.timezone}
                  required
                />
                {#if errors.timezone}<span class="err-msg">{errors.timezone}</span>{/if}
              </div>
            </div>
            <p class="strategy-desc">How exchange rates are captured when an order is placed. This affects how combined multi-currency revenue is reported.</p>
            <div class="strategy-options">
              <label class="strategy-opt" class:strategy-opt--active={branchData.exchange_rate_strategy === 'per_transaction'}>
                <input type="radio" name="fx-strategy" value="per_transaction" bind:group={branchData.exchange_rate_strategy} />
                <div class="strategy-opt-body">
                  <span class="strategy-opt-name">Per-Transaction Rate <span class="strategy-badge">Recommended</span></span>
                  <span class="strategy-opt-detail">Exchange rate is captured fresh on every order. Highest accuracy and auditability.</span>
                </div>
              </label>
              <label class="strategy-opt" class:strategy-opt--active={branchData.exchange_rate_strategy === 'daily_snapshot'}>
                <input type="radio" name="fx-strategy" value="daily_snapshot" bind:group={branchData.exchange_rate_strategy} />
                <div class="strategy-opt-body">
                  <span class="strategy-opt-name">Daily Snapshot Rate</span>
                  <span class="strategy-opt-detail">One rate stored per day; all orders that day use the same rate.</span>
                </div>
              </label>
            </div>
          </section>
        {/if}

        {#if currentStep === 3}
          <section class="form-card bento-item" in:fly={{ y: 18, duration: 260 }}>
            <div class="card-header">
              <span class="icon" aria-hidden="true"><AppStrokeIcon name="map-pin" size={24} strokeWidth={1.75} /></span>
              <h3>Location Details</h3>
            </div>
            <BranchAddressFields
              idPrefix="create-branch"
              bind:country={branchData.country}
              bind:state={branchData.state}
              bind:city={branchData.city}
              bind:address={branchData.address}
              bind:latitude={branchData.latitude}
              bind:longitude={branchData.longitude}
              bind:locationNotes={branchData.location_notes}
              countryError={errors.country || ''}
              stateError={errors.state || ''}
              cityError={errors.city || ''}
              locationError={errors.latitude || errors.longitude || errors.address || ''}
            />
          </section>
        {/if}

        {#if currentStep === 4}
          <section class="form-card bento-item" in:fly={{ y: 18, duration: 260 }}>
            <div class="card-header">
              <span class="icon" aria-hidden="true"><AppStrokeIcon name="users" size={24} strokeWidth={1.75} /></span>
              <h3>Contact & Status</h3>
            </div>
            <div class="input-grid">
              <div class="field">
                <label for="create-branch-phone">Contact Number</label>
                <input id="create-branch-phone" type="tel" bind:value={branchData.phone} placeholder="+65 XXXX XXXX" />
              </div>
              <div class="field">
                <label for="create-branch-email">Contact Email</label>
                <input id="create-branch-email" type="email" bind:value={branchData.email} placeholder="branch@example.com" />
              </div>
              <div class="field">
                <label for="create-branch-active">Active</label>
                <select id="create-branch-active" bind:value={branchData.is_active}>
                  <option value={true}>Yes</option>
                  <option value={false}>No</option>
                </select>
              </div>
              <div class="field">
                <label for="create-branch-support-email">Support Email</label>
                <input id="create-branch-support-email" type="email" bind:value={settingsForm.support_email} placeholder="support@example.com" />
              </div>
            </div>
          </section>
        {/if}

        {#if currentStep === 5}
          <section class="form-card bento-item" in:fly={{ y: 18, duration: 260 }}>
            <div class="card-header">
              <span class="icon" aria-hidden="true"><AppStrokeIcon name="clock" size={24} strokeWidth={1.75} /></span>
              <h3>Operating Hours</h3>
            </div>
            <div class="hours-grid">
              {#each DAYS as day}
                <div class="hours-row">
                  <label class="hours-day">
                    <input type="checkbox" bind:checked={hoursForm[day].is_open} />
                    <span>{DAY_LABELS[day]}</span>
                  </label>
                  <div class="hours-time">
                    <input type="time" bind:value={hoursForm[day].open} disabled={!hoursForm[day].is_open} />
                    <span>to</span>
                    <input type="time" bind:value={hoursForm[day].close} disabled={!hoursForm[day].is_open} />
                  </div>
                </div>
              {/each}
            </div>
          </section>

          <section class="form-card bento-item" in:fly={{ y: 18, duration: 260 }}>
            <div class="card-header">
              <span class="icon" aria-hidden="true"><AppStrokeIcon name="receipt" size={24} strokeWidth={1.75} /></span>
              <h3>Create Tax Rates</h3>
            </div>
            <div class="input-grid">
              <div class="field">
                <label for="create-tax-name">Tax Name</label>
                <input id="create-tax-name" type="text" bind:value={taxDraft.name} placeholder="VAT / Service Charge" />
              </div>
              <div class="field">
                <label for="create-tax-rate">Rate (%)</label>
                <input id="create-tax-rate" type="number" min="0" max="100" step="0.01" bind:value={taxDraft.rate} placeholder="e.g. 10" />
              </div>
              <div class="field">
                <label for="create-tax-type">Type</label>
                <select id="create-tax-type" bind:value={taxDraft.type}>
                  <option value="exclusive">Exclusive</option>
                  <option value="inclusive">Inclusive</option>
                </select>
              </div>
              <div class="field">
                <label for="create-tax-category">Category</label>
                <select id="create-tax-category" bind:value={taxDraft.category}>
                  <option value="tax">Tax</option>
                  <option value="fee">Fee</option>
                </select>
              </div>
            </div>
            <div class="tax-actions">
              <button type="button" class="btn-secondary" on:click={addTaxDraft}>Add tax</button>
            </div>
            {#if taxFormError}
              <p class="err-msg">{taxFormError}</p>
            {/if}
            {#if createdTaxes.length > 0}
              <div class="tax-chip-list">
                {#each createdTaxes as tax, idx}
                  <div class="tax-chip">
                    <span>{tax.name} ({(Number(tax.rate) * 100).toFixed(2)}%)</span>
                    <button type="button" on:click={() => removeDraftTax(idx)} aria-label="Remove tax">Remove</button>
                  </div>
                {/each}
              </div>
            {/if}
          </section>
        {/if}

        {#if submitError}
          <div class="form-card bento-item err-msg">{submitError}</div>
        {/if}

        <div class="wizard-actions">
          <button type="button" class="btn-secondary" on:click={prevStep} disabled={currentStep === 1 || isSubmitting}>
            Back
          </button>
          {#if currentStep < totalSteps}
            <button type="button" class="btn-submit" on:click={nextStep}>
              Continue
            </button>
          {:else}
            <button class="btn-submit" class:loading={isSubmitting} on:click={handleSubmit}>
              {#if isSubmitting}
                <div class="spinner"></div>
              {:else}
                Deploy New Branch
              {/if}
            </button>
          {/if}
        </div>
      </div>

      <aside class="preview-sidebar">
          <div class="sticky-wrap">
              <span class="preview-label">Live Preview</span>
              <div class="preview-card {branchData.name ? 'active' : ''}">
                  <div class="p-header">
                      <span class="p-id">{branchData.country}-{branchData.currency}</span>
                      <span class="p-status">DRAFT</span>
                  </div>
                  <div class="p-body">
                      <h2>{branchData.name || 'Untitled Branch'}</h2>
                      <p class="p-addr">{branchData.address || 'Address not set'} {branchData.city}</p>
                      
                      <div class="p-metrics">
                          <div class="p-m">
                              <span class="m-val">{branchData.country || '--'}</span>
                              <span class="m-lbl">Country</span>
                          </div>
                          <div class="p-m">
                              <span class="m-val">{branchData.currency || '--'}</span>
                              <span class="m-lbl">Currency</span>
                          </div>
                      </div>
                  </div>
                  <div class="p-footer">
                      <span class="p-tz"><AppStrokeIcon name="clock" size={14} strokeWidth={2} /> {branchData.timezone}</span>
                  </div>
              </div>
              
              <div class="help-box">
                  <h4>Pro Tip</h4>
                  <p>Ensure the Manager assigned has administrative clearance to access the POS terminal.</p>
              </div>
          </div>
      </aside>

    </div>
  </main>
</div>

<style>
  /* ── Viewport ─────────────────────────────────── */
  .create-viewport {
    min-height: 100vh;
    width: 100%;
    display: flex;
    background: var(--color-canvas-bone);
  }

  /* ── Scroll + Layout ──────────────────────────── */
  .scroll-area { flex: 1; overflow-y: auto; padding: var(--space-3xl) var(--space-2xl) 100px; }
  .form-canvas { display: grid; grid-template-columns: 1fr 400px; gap: 60px; max-width: 1200px; margin: 0 auto; }

  /* ── Form Sections ────────────────────────────── */
  .form-sections { display: flex; flex-direction: column; gap: 30px; }
  .tab-nav {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 6px;
    padding: 6px;
  }
  .tab-btn {
    border: none;
    background: transparent;
    border-radius: var(--radius-bento-sm);
    color: var(--color-text-pebble);
    font-family: inherit;
    font-size: 11px;
    font-weight: 800;
    min-height: 40px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    cursor: pointer;
  }
  .tab-btn:hover { background: var(--color-field-mist); color: var(--color-text-ink); }
  .tab-btn.active {
    background: rgba(227, 66, 52, 0.12);
    color: var(--color-brand-persimmon);
    font-weight: 900;
  }
  .tab-step-num {
    width: 18px;
    height: 18px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 900;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .tab-btn.active .tab-step-num {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
  }
  .form-intro { margin-bottom: 20px; }
  .form-intro h1 { font-size: clamp(34px, 5vw, 48px); font-weight: 900; margin: 5px 0 10px; letter-spacing: -1.5px; color: var(--color-text-ink); }
  .form-intro p { font-size: 16px; color: var(--color-text-pebble); font-weight: 500; }

  /* .bento-item and .kicker come from pages.css */
  .form-card { padding: var(--space-2xl); }
  .form-card:focus-within { border-color: var(--color-brand-persimmon); box-shadow: 0 20px 40px rgba(227,66,52,0.05); }

  .card-header { display: flex; align-items: center; gap: 12px; margin-bottom: 30px; }
  .card-header .icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
  }
  .card-header h3 { font-size: var(--text-lg); font-weight: 900; margin: 0; text-transform: uppercase; letter-spacing: 1px; color: var(--color-text-pebble); }

  .input-grid { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-lg); }
  .span-2 { grid-column: span 2; }

  /* .field and .field > label come from pages.css */
  input, select { background: var(--color-field-mist); border: 2px solid transparent; padding: var(--space-md) 20px; border-radius: var(--radius-bento-md); font-family: inherit; font-size: var(--text-base); font-weight: 700; color: var(--color-text-ink); transition: 0.2s; width: 100%; box-sizing: border-box; min-height: 44px; }
  .field :global(select) { background: var(--color-field-mist); border: 2px solid transparent; padding: var(--space-md) 20px; border-radius: var(--radius-bento-md); font-family: inherit; font-size: var(--text-base); font-weight: 700; color: var(--color-text-ink); transition: 0.2s; width: 100%; box-sizing: border-box; min-height: 44px; }
  input:focus, select:focus { outline: none; border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .field :global(select:focus) { outline: none; border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  .field :global(select.error) { border-color: var(--color-error-fg); }

  .btn-submit { background: var(--color-nav-slate); color: var(--color-text-inverse); border: none; padding: var(--space-lg); border-radius: var(--radius-bento-lg); font-size: var(--text-lg); font-weight: 900; font-family: inherit; cursor: pointer; transition: 0.3s; margin-top: 20px; display: flex; justify-content: center; align-items: center; width: 100%; min-height: 44px; }
  .btn-submit:hover { background: var(--color-brand-persimmon); transform: translateY(-5px); box-shadow: 0 15px 35px rgba(227,66,52,0.3); }
  .wizard-actions {
    display: grid;
    grid-template-columns: 1fr 1.4fr;
    gap: 10px;
    align-items: center;
  }
  .btn-secondary {
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
    border-radius: var(--radius-bento-lg);
    min-height: 44px;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
  }
  .btn-secondary:disabled { opacity: 0.5; cursor: not-allowed; }

  /* ── Preview Sidebar ──────────────────────────── */
  .preview-sidebar { position: relative; }
  .sticky-wrap { position: sticky; top: 0; display: flex; flex-direction: column; gap: 20px; }
  .preview-label { font-size: var(--text-xs); font-weight: 900; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 1px; }

  .preview-card { background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 35px; border-radius: var(--radius-bento-xl); border: 1px solid rgba(255,255,255,0.05); transition: 0.5s; opacity: 0.6; transform: scale(0.95); }
  .preview-card.active { opacity: 1; transform: scale(1); border-color: var(--color-brand-persimmon); box-shadow: 0 30px 60px rgba(0,0,0,0.2); }

  .p-header { display: flex; justify-content: space-between; margin-bottom: 30px; }
  .p-id { font-size: 11px; font-weight: 900; background: rgba(255,255,255,0.1); padding: 5px 10px; border-radius: 8px; }
  .p-status { color: var(--color-brand-persimmon); font-weight: 900; font-size: 11px; }

  .preview-card h2 { font-size: 28px; font-weight: 900; margin: 0 0 10px; line-height: var(--leading-tight); }
  .p-addr { font-size: var(--text-sm); opacity: 0.5; margin-bottom: 30px; }

  .p-metrics { display: flex; gap: 25px; margin-bottom: 30px; }
  .p-m { display: flex; flex-direction: column; }
  .m-val { font-size: var(--text-2xl); font-weight: 900; color: var(--color-brand-persimmon); }
  .m-lbl { font-size: 11px; font-weight: 700; opacity: 0.5; text-transform: uppercase; }
  .p-footer { padding-top: 20px; border-top: 1px solid rgba(255,255,255,0.1); font-size: var(--text-sm); font-weight: 700; }
  .p-tz { display: inline-flex; align-items: center; gap: 6px; }

  .help-box { background: var(--color-surface-pure); padding: var(--space-lg); border-radius: var(--radius-bento-lg); border: 1px solid var(--color-stroke-sand); }
  .help-box h4 { margin: 0 0 10px; font-size: var(--text-sm); font-weight: 900; color: var(--color-brand-persimmon); }
  .help-box p { font-size: var(--text-sm); margin: 0; color: var(--color-text-pebble); font-weight: 600; line-height: var(--leading-normal); }

  .currency-lock-note {
    display: flex;
    align-items: flex-start;
    gap: 5px;
    margin-top: 6px;
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.4;
  }
  .currency-lock-note svg { flex-shrink: 0; margin-top: 2px; }

  /* FX Strategy selector */
  .strategy-desc { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 500; margin: 0 0 20px; line-height: 1.5; }
  .strategy-options { display: flex; flex-direction: column; gap: 12px; }
  .strategy-opt {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    padding: var(--space-lg);
    border-radius: var(--radius-bento-md);
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    cursor: pointer;
    transition: border-color 0.2s, background 0.2s, box-shadow 0.2s;
  }
  .strategy-opt:hover { background: var(--color-surface-pure); border-color: rgba(227,66,52,0.3); }
  .strategy-opt input[type="radio"] {
    appearance: none;
    -webkit-appearance: none;
    width: 18px;
    height: 18px;
    min-width: 18px;
    border: 2px solid var(--color-stroke-sand);
    border-radius: 50%;
    background: var(--color-surface-pure);
    margin-top: 2px;
    flex-shrink: 0;
    cursor: pointer;
    transition: border-color 0.2s;
    position: relative;
  }
  .strategy-opt input[type="radio"]:checked {
    border-color: var(--color-brand-persimmon);
  }
  .strategy-opt input[type="radio"]:checked::after {
    content: '';
    display: block;
    position: absolute;
    inset: 3px;
    border-radius: 50%;
    background: var(--color-brand-persimmon);
  }
  .strategy-opt--active { border-color: var(--color-brand-persimmon); background: rgba(227,66,52,0.04); box-shadow: 0 0 0 1px rgba(227,66,52,0.12); }
  .strategy-opt-body { display: flex; flex-direction: column; gap: 4px; }
  .strategy-opt-name { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .strategy-badge { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-brand-persimmon); background: rgba(227,66,52,0.1); padding: 2px 8px; border-radius: 999px; }
  .strategy-opt-detail { font-size: 12px; font-weight: 500; color: var(--color-text-pebble); line-height: 1.5; }
  .hours-grid {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }
  .hours-row {
    display: grid;
    grid-template-columns: 170px 1fr;
    gap: 12px;
    align-items: center;
    padding: 10px 12px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    background: var(--color-field-mist);
  }
  .hours-day {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .hours-time {
    display: inline-flex;
    align-items: center;
    gap: 8px;
  }
  .hours-time input {
    min-height: 38px;
    padding: 8px 10px;
  }
  .tax-actions { margin-top: 8px; }
  .tax-chip-list {
    margin-top: 12px;
    display: flex;
    flex-direction: column;
    gap: 8px;
  }
  .tax-chip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 9px 12px;
    border-radius: var(--radius-bento-sm);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-size: var(--text-sm);
    font-weight: 700;
  }
  .tax-chip button {
    border: none;
    background: transparent;
    color: var(--color-brand-persimmon);
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
  }

  .spinner { width: 24px; height: 24px; border: 3px solid rgba(255,255,255,0.3); border-top-color: var(--color-text-inverse); border-radius: 50%; animation: spin 0.8s linear infinite; }
  @keyframes spin { to { transform: rotate(360deg); } }

  @media (max-width: 1100px) {
    .form-canvas {
      grid-template-columns: 1fr;
      gap: var(--space-2xl);
      max-width: 860px;
    }
    .scroll-area {
      padding: var(--space-2xl) var(--space-lg) 96px;
    }
    .preview-sidebar {
      display: block;
    }
    .sticky-wrap {
      position: static;
    }
    .preview-card {
      padding: var(--space-xl);
      border-radius: var(--radius-bento-lg);
    }
    .preview-card h2 {
      font-size: clamp(24px, 4vw, 30px);
    }
    .p-metrics {
      gap: 16px;
    }
  }

  @media (max-width: 768px) {
    .scroll-area { padding: var(--space-2xl) var(--space-md) 100px 76px; }
    .form-sections {
      gap: var(--space-lg);
    }
    .form-card {
      padding: var(--space-lg);
    }
    .form-intro {
      margin-bottom: var(--space-md);
    }
    .form-intro p {
      font-size: var(--text-sm);
      line-height: var(--leading-normal);
    }
    .card-header {
      margin-bottom: var(--space-lg);
    }
    .input-grid { grid-template-columns: 1fr; }
    .span-2 { grid-column: span 1; }
    .tab-nav { grid-template-columns: 1fr 1fr; }
    .hours-row { grid-template-columns: 1fr; }
    .hours-time { width: 100%; }
    .hours-time input { width: 100%; }
    .wizard-actions { grid-template-columns: 1fr; }
    .btn-submit {
      margin-top: var(--space-md);
      font-size: var(--text-base);
    }
    .strategy-opt {
      padding: var(--space-md);
    }
    .strategy-opt-name {
      font-size: var(--text-xs);
    }
    .strategy-opt-detail {
      font-size: 11px;
    }
    .preview-label {
      font-size: 10px;
    }
    .help-box {
      padding: var(--space-md);
    }
    .help-box p {
      font-size: var(--text-xs);
    }
  }

  @media (max-width: 480px) {
    .scroll-area {
      padding: var(--space-lg) var(--space-sm) 92px 68px;
    }
    .form-card {
      border-radius: var(--radius-bento-md);
    }
    .card-header h3 {
      font-size: var(--text-base);
      letter-spacing: 0.6px;
    }
    input,
    select,
    .field :global(select) {
      padding-inline: 14px;
      font-size: var(--text-sm);
    }
    .p-header {
      margin-bottom: var(--space-md);
    }
    .preview-card h2 {
      font-size: var(--text-xl);
    }
    .m-val {
      font-size: var(--text-xl);
    }
  }
</style>