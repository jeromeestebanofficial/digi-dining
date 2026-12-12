<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { page } from '$app/stores';
  import { fly, fade } from 'svelte/transition';
  import { branchService } from '$lib/services/branch.service';
  import { taxService, type TaxRate, type TaxGroup } from '$lib/services/tax.service';
  import type { Branch, DayHours } from '$lib/types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import CurrencySelect from '$lib/components/ui/CurrencySelect.svelte';
  import TimezoneSelect from '$lib/components/ui/TimezoneSelect.svelte';
  import BranchAddressFields from '$lib/components/features/branch/BranchAddressFields.svelte';

  const branchId = $page.params.id ?? '';

  // ── Tab state ────────────────────────────────────────────────────────────
  type Tab = 'overview' | 'info' | 'hours' | 'tax' | 'settings';
  let activeTab: Tab = 'overview';
  const TAB_STORAGE_KEY = `dd_branch_detail_tab_${branchId}`;

  // ── Branch data ───────────────────────────────────────────────────────────
  let branch: Branch | null = null;
  let isLoading = true;
  let loadError = '';

  // ── Info edit ─────────────────────────────────────────────────────────────
  let infoForm = {
    name: '', address: '', city: '', state: '', country: '', timezone: '',
    currency: '', exchange_rate_strategy: 'per_transaction' as 'per_transaction' | 'daily_snapshot',
    phone: '', email: '', is_active: true,
    latitude: null as number | null, longitude: null as number | null, location_notes: '',
  };
  let infoSaving = false;
  let infoError = '';
  let infoSuccess = '';
  let infoErrors: Record<string, string> = {};

  // ── Operating hours ───────────────────────────────────────────────────────
  const DAYS = ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
  const DAY_LABELS: Record<string, string> = {
    monday:'Monday', tuesday:'Tuesday', wednesday:'Wednesday',
    thursday:'Thursday', friday:'Friday', saturday:'Saturday', sunday:'Sunday',
  };
  let hoursForm: Record<string, DayHours> = {};
  let hoursSaving = false;
  let hoursError = '';
  let hoursSuccess = '';

  function initHours(oh: Record<string, DayHours> | null | undefined) {
    const result: Record<string, DayHours> = {};
    for (const d of DAYS) {
      result[d] = oh?.[d] ?? { is_open: d !== 'sunday', open: '08:00', close: '22:00' };
    }
    return result;
  }

  // ── Tax rates ─────────────────────────────────────────────────────────────
  let taxRates: TaxRate[] = [];
  let taxLoading = false;
  let taxError = '';
  let showTaxForm = false;
  let taxForm = {
    name: '',
    rate: '',
    type: 'exclusive' as 'inclusive' | 'exclusive',
    category: 'tax' as 'tax' | 'fee',
    application: 'all' as 'all' | 'dine_in' | 'takeaway' | 'delivery',
    is_active: true,
  };
  let taxSaving = false;
  let taxFormError = '';
  let editingTaxId: string | null = null;

  // ── Tax Groups ────────────────────────────────────────────────────────────
  let taxGroups: TaxGroup[] = [];
  let showGroupForm = false;
  let groupForm = { name: '', description: '', is_active: true, rate_ids: [] as string[] };
  let groupSaving = false;
  let groupFormError = '';
  let editingGroupId: string | null = null;

  // ── Branch settings (KV) ──────────────────────────────────────────────────
  let branchSettings: Record<string, string> = {};
  let settingsForm = {
    receipt_header: '',
    receipt_footer: '',
    receipt_paper_size: '80mm',
    support_email: '',
    qr_code_expiry_days: '',
    seat_timer_enabled: false,
    seat_timer_limit_minutes: '',
    seat_timer_auto_start_on_served: false,
  };
  let settingsSaving = false;
  let settingsError = '';
  let settingsSuccess = '';
  const tabList: readonly [Tab, string][] = [
    ['overview', 'Overview'],
    ['info', 'Info'],
    ['hours', 'Hours'],
    ['tax', 'Tax Rates'],
    ['settings', 'Settings'],
  ];

  $: openDays = DAYS.filter((d) => hoursForm[d]?.is_open).length;
  $: weekendOpen = !!hoursForm.saturday?.is_open || !!hoursForm.sunday?.is_open;
  $: avgTaxRatePct =
    taxRates.length > 0
      ? (
          taxRates.reduce((sum, t) => sum + parseFloat(t.rate || '0'), 0) / taxRates.length
        ) * 100
      : 0;

  function googleMapsUrl(lat: number, lng: number): string {
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${lat},${lng}`)}`;
  }

  // ── Load ──────────────────────────────────────────────────────────────────
  onMount(async () => {
    if (typeof localStorage !== 'undefined') {
      const saved = localStorage.getItem(TAB_STORAGE_KEY) as Tab | null;
      if (saved && tabList.some(([t]) => t === saved)) activeTab = saved;
    }
    isLoading = true;
    try {
      const res = await branchService.get(branchId);
      branch = res.data;
      infoForm = {
        name: branch.name,
        address: branch.address,
        city: branch.city,
        state: '',
        country: branch.country,
        latitude: branch.latitude,
        longitude: branch.longitude,
        location_notes: branch.location_notes ?? '',
        timezone: branch.timezone,
        currency: branch.currency,
        exchange_rate_strategy: branch.exchange_rate_strategy ?? 'per_transaction',
        phone: branch.phone ?? '',
        email: branch.email ?? '',
        is_active: branch.is_active,
      };
      try {
        const settingsRes = await branchService.getSettings(branchId);
        infoForm.state = settingsRes.data?.profile_state ?? '';
      } catch {}
      hoursForm = initHours(branch.operating_hours as Record<string, DayHours> | null);
    } catch (e: any) {
      loadError = e?.message ?? 'Failed to load branch.';
    } finally {
      isLoading = false;
    }
    await loadTab(activeTab);
  });

  async function loadTab(tab: Tab) {
    activeTab = tab;
    if (typeof localStorage !== 'undefined') localStorage.setItem(TAB_STORAGE_KEY, tab);
    if (tab === 'tax' && taxRates.length === 0 && !taxLoading) {
      taxLoading = true;
      taxError = '';
      try {
        const [rateRes, groupRes] = await Promise.all([
          taxService.getAll(branchId),
          taxService.getGroups(branchId),
        ]);
        taxRates  = rateRes.data  ?? [];
        taxGroups = groupRes.data ?? [];
      } catch (e: any) {
        taxError = e?.message ?? 'Failed to load tax rates.';
      } finally {
        taxLoading = false;
      }
    }
    if (tab === 'settings' && Object.keys(branchSettings).length === 0) {
      try {
        const res = await branchService.getSettings(branchId);
        branchSettings = res.data ?? {};
        settingsForm = {
          receipt_header: branchSettings['receipt_header'] ?? '',
          receipt_footer:  branchSettings['receipt_footer'] ?? '',
          receipt_paper_size: branchSettings['receipt_paper_size'] ?? '80mm',
          support_email:   branchSettings['support_email'] ?? '',
          qr_code_expiry_days: branchSettings['qr_code_expiry_days'] ?? '',
          seat_timer_enabled: branchSettings['seat_timer_enabled'] === 'true',
          seat_timer_limit_minutes: branchSettings['seat_timer_limit_minutes'] ?? '',
          seat_timer_auto_start_on_served: branchSettings['seat_timer_auto_start_on_served'] === 'true',
        };
      } catch {}
    }
  }

  // ── Save info ─────────────────────────────────────────────────────────────
  async function saveInfo() {
    infoErrors = {};
    infoError = '';
    infoSuccess = '';
    if (!infoForm.name.trim()) infoErrors.name = 'Name is required.';
    if (!infoForm.address.trim()) infoErrors.address = 'Address is required.';
    if (!infoForm.city.trim()) infoErrors.city = 'City is required.';
    if (infoForm.latitude == null || infoForm.longitude == null) infoErrors.latitude = 'Pin the branch location on the map.';
    if (Object.keys(infoErrors).length) return;

    infoSaving = true;
    try {
      const currencyLocked = !!branch?.currency_locked_at;
      const res = await branchService.update(branchId, {
        name:                   infoForm.name.trim(),
        address:                infoForm.address.trim(),
        city:                   infoForm.city.trim(),
        country:                infoForm.country.trim().toUpperCase(),
        latitude:               infoForm.latitude as number,
        longitude:              infoForm.longitude as number,
        location_notes:         infoForm.location_notes.trim() || null,
        timezone:               infoForm.timezone.trim(),
        // Only send currency if it hasn't been locked yet
        ...(currencyLocked ? {} : { currency: infoForm.currency.trim().toUpperCase() }),
        exchange_rate_strategy: infoForm.exchange_rate_strategy,
        phone:                  infoForm.phone.trim() || null,
        email:                  infoForm.email.trim() || null,
        is_active:              infoForm.is_active,
      });
      await branchService.updateSettings(branchId, {
        profile_state: infoForm.state.trim() || null,
      });
      branch = res.data;
      infoSuccess = 'Branch info saved.';
      setTimeout(() => (infoSuccess = ''), 3000);
    } catch (e: any) {
      infoError = e?.message ?? 'Failed to save.';
    } finally {
      infoSaving = false;
    }
  }

  // ── Save operating hours ──────────────────────────────────────────────────
  async function saveHours() {
    hoursSaving = true;
    hoursError = '';
    hoursSuccess = '';
    try {
      const res = await branchService.update(branchId, { operating_hours: hoursForm });
      if (branch) branch = { ...branch, operating_hours: res.data.operating_hours };
      hoursSuccess = 'Operating hours saved.';
      setTimeout(() => (hoursSuccess = ''), 3000);
    } catch (e: any) {
      hoursError = e?.message ?? 'Failed to save hours.';
    } finally {
      hoursSaving = false;
    }
  }

  // ── Tax rate CRUD ─────────────────────────────────────────────────────────
  function openNewTax() {
    editingTaxId = null;
    taxForm = { name: '', rate: '', type: 'exclusive', category: 'tax', application: 'all', is_active: true };
    taxFormError = '';
    showTaxForm = true;
    showGroupForm = false;
  }

  function openEditTax(t: TaxRate) {
    editingTaxId = t.id;
    taxForm = {
      name: t.name,
      rate: String(Math.round(parseFloat(t.rate) * 10000) / 100),
      type: t.type,
      category: t.category ?? 'tax',
      application: t.application ?? 'all',
      is_active: t.is_active,
    };
    taxFormError = '';
    showTaxForm = true;
    showGroupForm = false;
  }

  async function saveTax() {
    taxFormError = '';
    const rateNum = parseFloat(taxForm.rate) / 100;
    if (!taxForm.name.trim()) { taxFormError = 'Name is required.'; return; }
    if (isNaN(rateNum) || rateNum < 0 || rateNum > 1) { taxFormError = 'Rate must be 0–100%.'; return; }

    taxSaving = true;
    try {
      if (editingTaxId) {
        const res = await taxService.update(editingTaxId, {
          name: taxForm.name, rate: rateNum, type: taxForm.type,
          category: taxForm.category, application: taxForm.application, is_active: taxForm.is_active,
        });
        taxRates = taxRates.map(t => t.id === editingTaxId ? res.data : t);
      } else {
        const res = await taxService.create({
          branch_id: branchId, name: taxForm.name, rate: rateNum, type: taxForm.type,
          category: taxForm.category, application: taxForm.application, is_active: taxForm.is_active,
        });
        taxRates = [...taxRates, res.data];
      }
      showTaxForm = false;
    } catch (e: any) {
      taxFormError = e?.message ?? 'Failed to save.';
    } finally {
      taxSaving = false;
    }
  }

  async function deleteTax(id: string) {
    if (!confirm('Delete this tax rate? It will also be removed from any tax groups.')) return;
    try {
      await taxService.delete(id);
      taxRates  = taxRates.filter(t => t.id !== id);
      // Remove the rate from any group in memory
      taxGroups = taxGroups.map(g => ({ ...g, rates: g.rates.filter(r => r.id !== id) }));
    } catch (e: any) {
      alert(e?.message ?? 'Failed to delete.');
    }
  }

  async function toggleTax(t: TaxRate) {
    try {
      const res = await taxService.update(t.id, { is_active: !t.is_active });
      taxRates = taxRates.map(x => x.id === t.id ? res.data : x);
    } catch {}
  }

  // ── Tax Group CRUD ────────────────────────────────────────────────────────
  function openNewGroup() {
    editingGroupId = null;
    groupForm = { name: '', description: '', is_active: true, rate_ids: [] };
    groupFormError = '';
    showGroupForm = true;
    showTaxForm = false;
  }

  function openEditGroup(g: TaxGroup) {
    editingGroupId = g.id;
    groupForm = {
      name: g.name,
      description: g.description ?? '',
      is_active: g.is_active,
      rate_ids: g.rates.map(r => r.id),
    };
    groupFormError = '';
    showGroupForm = true;
    showTaxForm = false;
  }

  function toggleGroupRate(rateId: string) {
    if (groupForm.rate_ids.includes(rateId)) {
      groupForm.rate_ids = groupForm.rate_ids.filter(id => id !== rateId);
    } else {
      groupForm.rate_ids = [...groupForm.rate_ids, rateId];
    }
  }

  async function saveGroup() {
    groupFormError = '';
    if (!groupForm.name.trim()) { groupFormError = 'Name is required.'; return; }

    groupSaving = true;
    try {
      if (editingGroupId) {
        const res = await taxService.updateGroup(editingGroupId, {
          name: groupForm.name,
          description: groupForm.description || null,
          is_active: groupForm.is_active,
          rate_ids: groupForm.rate_ids,
        });
        taxGroups = taxGroups.map(g => g.id === editingGroupId ? res.data : g);
      } else {
        const res = await taxService.createGroup({
          branch_id: branchId,
          name: groupForm.name,
          description: groupForm.description || undefined,
          is_active: groupForm.is_active,
          rate_ids: groupForm.rate_ids,
        });
        taxGroups = [...taxGroups, res.data];
      }
      showGroupForm = false;
    } catch (e: any) {
      groupFormError = e?.message ?? 'Failed to save group.';
    } finally {
      groupSaving = false;
    }
  }

  async function deleteGroup(id: string) {
    if (!confirm('Delete this tax group? Menu items using it will lose their tax assignment.')) return;
    try {
      await taxService.deleteGroup(id);
      taxGroups = taxGroups.filter(g => g.id !== id);
    } catch (e: any) {
      alert(e?.message ?? 'Failed to delete group.');
    }
  }

  // ── Save branch settings ──────────────────────────────────────────────────
  async function saveSettings() {
    settingsSaving = true;
    settingsError = '';
    settingsSuccess = '';
    try {
      await branchService.updateSettings(branchId, {
        receipt_header: settingsForm.receipt_header || null,
        receipt_footer: settingsForm.receipt_footer || null,
        receipt_paper_size: settingsForm.receipt_paper_size || '80mm',
        support_email: settingsForm.support_email || null,
        qr_code_expiry_days:
          settingsForm.qr_code_expiry_days === '' || settingsForm.qr_code_expiry_days === null || settingsForm.qr_code_expiry_days === undefined
            ? null
            : String(settingsForm.qr_code_expiry_days),
        seat_timer_enabled: settingsForm.seat_timer_enabled ? 'true' : null,
        seat_timer_limit_minutes:
          settingsForm.seat_timer_limit_minutes === '' || settingsForm.seat_timer_limit_minutes === null || settingsForm.seat_timer_limit_minutes === undefined
            ? null
            : String(settingsForm.seat_timer_limit_minutes),
        seat_timer_auto_start_on_served: settingsForm.seat_timer_auto_start_on_served ? 'true' : null,
      });
      settingsSuccess = 'Settings saved.';
      setTimeout(() => (settingsSuccess = ''), 3000);
    } catch (e: any) {
      settingsError = e?.message ?? 'Failed to save.';
    } finally {
      settingsSaving = false;
    }
  }
</script>

<div class="branch-detail-viewport app-page-shell">
  <button type="button" class="nav-back" aria-label="Back to branches" on:click={() => goto('/branch')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="scroll-area">
    {#if isLoading}
      <div class="state-area">
        <div class="spinner-lg"></div>
        <p>Loading branch…</p>
      </div>
    {:else if loadError}
      <div class="state-area error">{loadError}</div>
    {:else if branch}
      <div class="page-canvas" in:fly={{ y: 20, duration: 400 }}>

        <!-- ── Hero Header ────────────────────────────────────────── -->
        <header class="branch-hero bento-item">
          <div class="hero-left">
            <span class="kicker">Branch Management</span>
            <h1>{branch.name}</h1>
            <div class="hero-meta">
              <span class="meta-chip">{branch.city}, {branch.country}</span>
              <span class="meta-chip tz">{branch.timezone}</span>
              <span class="meta-chip currency">{branch.currency}</span>
              <span class="status-pill {branch.is_active ? 'active' : 'inactive'}">{branch.is_active ? 'Active' : 'Inactive'}</span>
            </div>
          </div>
          <div class="hero-right">
            <div class="hero-stat">
              <span class="hs-label">Branch ID</span>
              <span class="hs-val mono">{branch.id.slice(0, 8).toUpperCase()}</span>
            </div>
          </div>
        </header>

        <!-- ── Tab Navigation ─────────────────────────────────────── -->
        <nav class="tab-nav bento-item">
          {#each tabList as [t, label]}
            <button
              class="tab-btn {activeTab === t ? 'active' : ''}"
              on:click={() => loadTab(t as Tab)}
            >{label}</button>
          {/each}
        </nav>

        <!-- ── Tab: Overview ──────────────────────────────────────── -->
        {#if activeTab === 'overview'}
          <div class="tab-body" in:fly={{ y: 12, duration: 300 }}>
            <section class="overview-grid">
              <article class="overview-stat bento-item">
                <span class="os-label">Branch Status</span>
                <span class="os-value">{branch.is_active ? 'Active' : 'Inactive'}</span>
                <span class="os-sub">{branch.city}, {branch.country}</span>
              </article>
              <article class="overview-stat bento-item">
                <span class="os-label">Operating Days</span>
                <span class="os-value">{openDays} / 7</span>
                <span class="os-sub">{weekendOpen ? 'Weekend coverage enabled' : 'Weekend coverage disabled'}</span>
              </article>
              <article class="overview-stat bento-item">
                <span class="os-label">Tax Rates</span>
                <span class="os-value">{taxRates.length}</span>
                <span class="os-sub">Average {avgTaxRatePct.toFixed(2)}%</span>
              </article>
              <article class="overview-stat bento-item">
                <span class="os-label">Tax Groups</span>
                <span class="os-value">{taxGroups.length}</span>
                <span class="os-sub">{branch.currency} · {branch.timezone}</span>
              </article>
            </section>

            <section class="form-card bento-item">
              <div class="card-header">
                <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="clipboard-list" size={24} strokeWidth={1.75} /></span>
                <h3>Branch Snapshot</h3>
              </div>
              <div class="overview-summary-grid">
                <div class="summary-row"><span>Name</span><b>{branch.name}</b></div>
                <div class="summary-row"><span>Address</span><b>{branch.address}</b></div>
                <div class="summary-row">
                  <span>Map Pin</span>
                  <b>
                    {#if branch.latitude != null && branch.longitude != null}
                      <a href={googleMapsUrl(branch.latitude, branch.longitude)} target="_blank" rel="noreferrer">
                        {branch.latitude.toFixed(7)}, {branch.longitude.toFixed(7)}
                      </a>
                    {:else}
                      —
                    {/if}
                  </b>
                </div>
                <div class="summary-row"><span>Phone</span><b>{branch.phone || '—'}</b></div>
                <div class="summary-row"><span>Email</span><b>{branch.email || '—'}</b></div>
                <div class="summary-row"><span>Currency</span><b>{branch.currency}</b></div>
                <div class="summary-row"><span>Timezone</span><b>{branch.timezone}</b></div>
              </div>
            </section>
          </div>
        {/if}

        <!-- ── Tab: Branch Info ───────────────────────────────────── -->
        {#if activeTab === 'info'}
          <div class="tab-body" in:fly={{ y: 12, duration: 300 }}>
            <div class="form-grid">

              <section class="form-card bento-item">
                <div class="card-header">
                  <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="map-pin" size={24} strokeWidth={1.75} /></span>
                  <h3>Branch Profile</h3>
                  <span class="card-hint">Keep branch location in sync with registration and tenant profile.</span>
                </div>
                <div class="input-grid">
                  <div class="field">
                    <label for="b-currency">Currency (ISO3)</label>
                    {#if branch?.currency_locked_at}
                      <div class="currency-locked-display">
                        <span class="currency-locked-value">{infoForm.currency}</span>
                        <span class="currency-locked-badge">
                          <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                          Locked — cannot be changed
                        </span>
                      </div>
                    {:else}
                      <CurrencySelect id="b-currency" bind:value={infoForm.currency} required />
                      <span class="currency-lock-note">
                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                        Currency can only be set once and cannot be changed after the first order.
                      </span>
                    {/if}
                  </div>
                  <div class="field">
                    <label for="b-timezone">Timezone</label>
                    <TimezoneSelect id="b-timezone" bind:value={infoForm.timezone} required />
                  </div>
                </div>
              </section>

              <section class="form-card bento-item">
                <div class="card-header">
                  <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="building" size={24} strokeWidth={1.75} /></span>
                  <h3>Identity & Currency</h3>
                </div>
                <div class="input-grid">
                  <div class="field span-2">
                    <label for="b-name">Branch Name</label>
                    <input id="b-name" type="text" bind:value={infoForm.name} class:error={!!infoErrors.name} />
                    {#if infoErrors.name}<span class="err-msg">{infoErrors.name}</span>{/if}
                  </div>
                  <div class="field span-2">
                    <span class="field-label-static">Exchange Rate Strategy</span>
                    <p class="strategy-desc">How exchange rates are captured when an order is placed.</p>
                    <div class="strategy-options">
                      <label class="strategy-opt" class:strategy-opt--active={infoForm.exchange_rate_strategy === 'per_transaction'}>
                        <input type="radio" name="b-fx-strategy" value="per_transaction" bind:group={infoForm.exchange_rate_strategy} />
                        <div class="strategy-opt-body">
                          <span class="strategy-opt-name">Per-Transaction Rate <span class="strategy-badge">Recommended</span></span>
                          <span class="strategy-opt-detail">Exchange rate captured on every order. Highest accuracy.</span>
                        </div>
                      </label>
                      <label class="strategy-opt" class:strategy-opt--active={infoForm.exchange_rate_strategy === 'daily_snapshot'}>
                        <input type="radio" name="b-fx-strategy" value="daily_snapshot" bind:group={infoForm.exchange_rate_strategy} />
                        <div class="strategy-opt-body">
                          <span class="strategy-opt-name">Daily Snapshot Rate</span>
                          <span class="strategy-opt-detail">One rate per day used for all orders. Simpler, slightly less precise.</span>
                        </div>
                      </label>
                    </div>
                  </div>
                </div>
              </section>

              <section class="form-card bento-item">
                <div class="card-header">
                  <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="clipboard-list" size={24} strokeWidth={1.75} /></span>
                  <h3>Location Details</h3>
                </div>
                <BranchAddressFields
                  idPrefix="branch-edit"
                  bind:country={infoForm.country}
                  bind:state={infoForm.state}
                  bind:city={infoForm.city}
                  bind:address={infoForm.address}
                  bind:latitude={infoForm.latitude}
                  bind:longitude={infoForm.longitude}
                  bind:locationNotes={infoForm.location_notes}
                  cityError={infoErrors.city || ''}
                  locationError={infoErrors.latitude || infoErrors.longitude || infoErrors.address || ''}
                />
              </section>

              <section class="form-card bento-item">
                <div class="card-header">
                  <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="cog" size={24} strokeWidth={1.75} /></span>
                  <h3>Contact & Status</h3>
                </div>
                <div class="input-grid">
                  <div class="field">
                    <label for="b-phone">Phone</label>
                    <input id="b-phone" type="tel" bind:value={infoForm.phone} placeholder="+65 XXXX XXXX" />
                  </div>
                  <div class="field">
                    <label for="b-email">Email</label>
                    <input id="b-email" type="email" bind:value={infoForm.email} />
                  </div>
                  <div class="field">
                    <label for="b-status">Status</label>
                    <select id="b-status" bind:value={infoForm.is_active}>
                      <option value={true}>Active</option>
                      <option value={false}>Inactive</option>
                    </select>
                  </div>
                </div>
              </section>

            </div>

            {#if infoError}<div class="alert alert-error">{infoError}</div>{/if}
            {#if infoSuccess}<div class="alert alert-success">{infoSuccess}</div>{/if}

            <button class="btn-save" class:loading={infoSaving} on:click={saveInfo} disabled={infoSaving}>
              {#if infoSaving}<div class="spinner"></div>{:else}Save Changes{/if}
            </button>
          </div>
        {/if}

        <!-- ── Tab: Operating Hours ───────────────────────────────── -->
        {#if activeTab === 'hours'}
          <div class="tab-body" in:fly={{ y: 12, duration: 300 }}>
            <section class="form-card bento-item hours-card">
              <div class="card-header">
                <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="clock" size={24} strokeWidth={1.75} /></span>
                <h3>Operating Hours</h3>
                <span class="card-hint">Set open/close times for each day of the week</span>
              </div>

              <div class="hours-grid">
                {#each DAYS as day}
                  <div class="day-row {hoursForm[day]?.is_open ? 'open' : 'closed'}">
                    <div class="day-left">
                      <button
                        class="toggle-btn {hoursForm[day]?.is_open ? 'on' : 'off'}"
                        aria-label="Toggle {DAY_LABELS[day]}"
                        on:click={() => hoursForm[day] = { ...hoursForm[day], is_open: !hoursForm[day]?.is_open }}
                      >
                        <div class="toggle-knob"></div>
                      </button>
                      <span class="day-name">{DAY_LABELS[day]}</span>
                    </div>
                    {#if hoursForm[day]?.is_open}
                      <div class="day-times">
                        <div class="time-field">
                          <label for="open-{day}">Open</label>
                          <input id="open-{day}" type="time" bind:value={hoursForm[day].open} />
                        </div>
                        <span class="time-sep">—</span>
                        <div class="time-field">
                          <label for="close-{day}">Close</label>
                          <input id="close-{day}" type="time" bind:value={hoursForm[day].close} />
                        </div>
                      </div>
                    {:else}
                      <span class="closed-label">Closed</span>
                    {/if}
                  </div>
                {/each}
              </div>
            </section>

            {#if hoursError}<div class="alert alert-error">{hoursError}</div>{/if}
            {#if hoursSuccess}<div class="alert alert-success">{hoursSuccess}</div>{/if}

            <button class="btn-save" class:loading={hoursSaving} on:click={saveHours} disabled={hoursSaving}>
              {#if hoursSaving}<div class="spinner"></div>{:else}Save Hours{/if}
            </button>
          </div>
        {/if}

        <!-- ── Tab: Tax Rates ─────────────────────────────────────── -->
        {#if activeTab === 'tax'}
          <div class="tab-body" in:fly={{ y: 12, duration: 300 }}>

            {#if showTaxForm}
              <section class="form-card bento-item" in:fly={{ y: 10, duration: 200 }}>
                <div class="card-header">
                  <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="clipboard-list" size={24} strokeWidth={1.75} /></span>
                  <h3>{editingTaxId ? 'Edit Tax Rate' : 'New Tax Rate'}</h3>
                </div>
                <div class="input-grid">
                  <div class="field">
                    <label for="tax-name">Name</label>
                    <input id="tax-name" type="text" bind:value={taxForm.name} placeholder="e.g. GST, VAT, Service Charge" />
                  </div>
                  <div class="field">
                    <label for="tax-rate">Rate (%)</label>
                    <input id="tax-rate" type="number" bind:value={taxForm.rate} min="0" max="100" step="0.01" placeholder="e.g. 9" />
                  </div>
                  <div class="field">
                    <label for="tax-type">Type</label>
                    <select id="tax-type" bind:value={taxForm.type}>
                      <option value="exclusive">Exclusive (added on top)</option>
                      <option value="inclusive">Inclusive (embedded in price)</option>
                    </select>
                  </div>
                  <div class="field">
                    <label for="tax-category">Category</label>
                    <select id="tax-category" bind:value={taxForm.category}>
                      <option value="tax">Tax</option>
                      <option value="fee">Fee</option>
                    </select>
                  </div>
                  <div class="field">
                    <label for="tax-application">Applies To</label>
                    <select id="tax-application" bind:value={taxForm.application}>
                      <option value="all">All Order Types</option>
                      <option value="dine_in">Dine-in Only</option>
                      <option value="takeaway">Takeaway Only</option>
                      <option value="delivery">Delivery Only</option>
                    </select>
                  </div>
                  <div class="field">
                    <label for="tax-active">Active</label>
                    <select id="tax-active" bind:value={taxForm.is_active}>
                      <option value={true}>Yes</option>
                      <option value={false}>No</option>
                    </select>
                  </div>
                </div>
                {#if taxFormError}<div class="alert alert-error">{taxFormError}</div>{/if}
                <div class="form-actions">
                  <button class="btn-save small" on:click={saveTax} disabled={taxSaving}>
                    {taxSaving ? '...' : editingTaxId ? 'Update' : 'Create'}
                  </button>
                  <button class="btn-cancel" on:click={() => showTaxForm = false}>Cancel</button>
                </div>
              </section>
            {/if}

            <section class="form-card bento-item">
              <div class="card-header">
                <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="currency" size={24} strokeWidth={1.75} /></span>
                <h3>Tax Rates</h3>
                <button class="btn-add-tax" on:click={openNewTax}>+ Add Rate</button>
              </div>

              {#if taxLoading}
                <div class="state-mini">Loading…</div>
              {:else if taxError}
                <div class="alert alert-error">{taxError}</div>
              {:else if taxRates.length === 0}
                <div class="empty-state">
                  <div class="es-icon" aria-hidden="true"><AppStrokeIcon name="receipt" size={40} strokeWidth={1.5} /></div>
                  <p>No tax rates configured for this branch.</p>
                  <button class="btn-save small" on:click={openNewTax}>Add First Tax Rate</button>
                </div>
              {:else}
                <div class="tax-list">
                  {#each taxRates as tax (tax.id)}
                    <div class="tax-row" in:fly={{ y: 8, duration: 200 }}>
                      <div class="tax-info">
                        <span class="tax-name">{tax.name}</span>
                        <div class="tax-badges">
                          <span class="tax-type-badge {tax.type}">{tax.type}</span>
                          <span class="tax-cat-badge {tax.category ?? 'tax'}">{tax.category ?? 'tax'}</span>
                          {#if (tax.application ?? 'all') !== 'all'}
                            <span class="tax-app-badge">{(tax.application ?? 'all').replace('_', '-')}</span>
                          {/if}
                        </div>
                      </div>
                      <div class="tax-rate-val">{(parseFloat(tax.rate) * 100).toFixed(2)}%</div>
                      <div class="tax-actions">
                        <button
                          class="status-toggle {tax.is_active ? 'active' : 'inactive'}"
                          on:click={() => toggleTax(tax)}
                          title="{tax.is_active ? 'Deactivate' : 'Activate'}"
                        >{tax.is_active ? 'Active' : 'Inactive'}</button>
                        <button class="icon-btn-sm" on:click={() => openEditTax(tax)} title="Edit">
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        </button>
                        <button class="icon-btn-sm danger" on:click={() => deleteTax(tax.id)} title="Delete">
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                        </button>
                      </div>
                    </div>
                  {/each}
                </div>
              {/if}
            </section>

            <!-- ── Tax Groups ─────────────────────────────────────── -->
            {#if showGroupForm}
              <section class="form-card bento-item" in:fly={{ y: 10, duration: 200 }}>
                <div class="card-header">
                  <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="cube" size={24} strokeWidth={1.75} /></span>
                  <h3>{editingGroupId ? 'Edit Tax Group' : 'New Tax Group'}</h3>
                </div>
                <div class="input-grid">
                  <div class="field">
                    <label for="grp-name">Group Name</label>
                    <input id="grp-name" type="text" bind:value={groupForm.name} placeholder="e.g. Standard Restaurant Tax" />
                  </div>
                  <div class="field">
                    <label for="grp-active">Active</label>
                    <select id="grp-active" bind:value={groupForm.is_active}>
                      <option value={true}>Yes</option>
                      <option value={false}>No</option>
                    </select>
                  </div>
                  <div class="field span-2">
                    <label for="grp-desc">Description</label>
                    <input id="grp-desc" type="text" bind:value={groupForm.description} placeholder="Optional description" />
                  </div>
                </div>
                <div class="group-rates-section">
                  <p class="group-rates-label">Include Tax Rates</p>
                  {#if taxRates.length === 0}
                    <p class="hint-text">No tax rates defined — create some above first.</p>
                  {:else}
                    <div class="rate-checkboxes">
                      {#each taxRates as rate (rate.id)}
                        <label class="rate-checkbox-row {groupForm.rate_ids.includes(rate.id) ? 'selected' : ''}">
                          <input
                            type="checkbox"
                            checked={groupForm.rate_ids.includes(rate.id)}
                            on:change={() => toggleGroupRate(rate.id)}
                          />
                          <span class="rcb-name">{rate.name}</span>
                          <span class="rcb-pct">{(parseFloat(rate.rate) * 100).toFixed(2)}%</span>
                          <span class="tax-type-badge {rate.type}">{rate.type}</span>
                          {#if (rate.application ?? 'all') !== 'all'}
                            <span class="tax-app-badge">{(rate.application ?? 'all').replace('_', '-')}</span>
                          {/if}
                        </label>
                      {/each}
                    </div>
                  {/if}
                </div>
                {#if groupFormError}<div class="alert alert-error">{groupFormError}</div>{/if}
                <div class="form-actions">
                  <button class="btn-save small" on:click={saveGroup} disabled={groupSaving}>
                    {groupSaving ? '...' : editingGroupId ? 'Update Group' : 'Create Group'}
                  </button>
                  <button class="btn-cancel" on:click={() => showGroupForm = false}>Cancel</button>
                </div>
              </section>
            {/if}

            <section class="form-card bento-item">
              <div class="card-header">
                <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="cube" size={24} strokeWidth={1.75} /></span>
                <h3>Tax Groups</h3>
                <span class="card-hint">Bundle multiple rates to assign to menu items</span>
                <button class="btn-add-tax" on:click={openNewGroup}>+ New Group</button>
              </div>

              {#if taxLoading}
                <div class="state-mini">Loading…</div>
              {:else if taxGroups.length === 0}
                <div class="empty-state">
                  <div class="es-icon" aria-hidden="true"><AppStrokeIcon name="cube" size={40} strokeWidth={1.5} /></div>
                  <p>No tax groups yet. Create a group to bundle rates for menu items.</p>
                  <button class="btn-save small" on:click={openNewGroup}>Create First Group</button>
                </div>
              {:else}
                <div class="group-list">
                  {#each taxGroups as group (group.id)}
                    <div class="group-row" in:fly={{ y: 8, duration: 200 }}>
                      <div class="group-info">
                        <div class="group-name-row">
                          <span class="group-name">{group.name}</span>
                          {#if !group.is_active}
                            <span class="badge-inactive">Inactive</span>
                          {/if}
                        </div>
                        {#if group.description}
                          <span class="group-desc">{group.description}</span>
                        {/if}
                        <div class="group-rate-chips">
                          {#if group.rates.length === 0}
                            <span class="chip-empty">No rates</span>
                          {:else}
                            {#each group.rates as r (r.id)}
                              <span class="rate-chip">
                                {r.name} · {(parseFloat(r.rate) * 100).toFixed(2)}%
                              </span>
                            {/each}
                          {/if}
                        </div>
                      </div>
                      <div class="group-actions">
                        <button class="icon-btn-sm" on:click={() => openEditGroup(group)} title="Edit">
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        </button>
                        <button class="icon-btn-sm danger" on:click={() => deleteGroup(group.id)} title="Delete">
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                        </button>
                      </div>
                    </div>
                  {/each}
                </div>
              {/if}
            </section>

          </div>
        {/if}

        <!-- ── Tab: Branch Settings ───────────────────────────────── -->
        {#if activeTab === 'settings'}
          <div class="tab-body" in:fly={{ y: 12, duration: 300 }}>
            <section class="form-card bento-item">
              <div class="card-header">
                <span class="ch-icon" aria-hidden="true"><AppStrokeIcon name="wrench" size={24} strokeWidth={1.75} /></span>
                <h3>Branch Configuration</h3>
              </div>
              <div class="settings-groups">
                <section class="settings-group">
                  <h4>Contact & Support</h4>
                  <p class="settings-group-hint">How guests and staff can reach this branch.</p>
                  <div class="input-grid">
                    <div class="field">
                      <label for="bs-email">Support Email</label>
                      <input id="bs-email" type="email" bind:value={settingsForm.support_email} placeholder="support@example.com" />
                    </div>
                  </div>
                </section>

                <section class="settings-group">
                  <h4>Receipt Content</h4>
                  <p class="settings-group-hint">Text shown on printed receipts.</p>
                  <div class="input-grid">
                    <div class="field">
                      <label for="bs-receipt-paper-size">Receipt Paper Size</label>
                      <select id="bs-receipt-paper-size" bind:value={settingsForm.receipt_paper_size}>
                        <option value="58mm">58mm</option>
                        <option value="80mm">80mm</option>
                        <option value="88mm">88mm</option>
                      </select>
                    </div>
                    <div class="field span-2">
                      <label for="bs-receipt-header">Receipt Header</label>
                      <textarea id="bs-receipt-header" bind:value={settingsForm.receipt_header} placeholder="Text shown at top of receipts…"></textarea>
                    </div>
                    <div class="field span-2">
                      <label for="bs-receipt-footer">Receipt Footer</label>
                      <textarea id="bs-receipt-footer" bind:value={settingsForm.receipt_footer} placeholder="Thank you message, policies…"></textarea>
                    </div>
                  </div>
                </section>

                <section class="settings-group">
                  <h4>Table & QR Setup</h4>
                  <p class="settings-group-hint">Dining capacity and QR behavior at this branch.</p>
                  <div class="input-grid">
                    <div class="field">
                      <label for="bs-qr-expiry">QR Code Expiry (days)</label>
                      <input id="bs-qr-expiry" type="number" bind:value={settingsForm.qr_code_expiry_days} min="0" placeholder="e.g. 30" />
                    </div>
                  </div>
                </section>

                <section class="settings-group">
                  <h4>Seat Timer</h4>
                  <p class="settings-group-hint">Control automatic seating timers for table service.</p>
                  <div class="input-grid">
                    <div class="field">
                      <label for="bs-seat-timer-minutes">Seat Timer Limit (minutes)</label>
                      <input id="bs-seat-timer-minutes" type="number" bind:value={settingsForm.seat_timer_limit_minutes} min="1" placeholder="e.g. 90" />
                    </div>
                    <div class="field span-2">
                      <label class="toggle-row" for="bs-seat-timer-enabled">
                        <span class="toggle-copy">
                          <strong>Enable Seat Timer</strong>
                          <small>Track seated duration and enforce branch timer rules.</small>
                        </span>
                        <input id="bs-seat-timer-enabled" type="checkbox" bind:checked={settingsForm.seat_timer_enabled} />
                      </label>
                    </div>
                    <div class="field span-2">
                      <label class="toggle-row" for="bs-seat-timer-autostart">
                        <span class="toggle-copy">
                          <strong>Auto-start Seat Timer on Served</strong>
                          <small>Automatically start timer when table status changes to served.</small>
                        </span>
                        <input id="bs-seat-timer-autostart" type="checkbox" bind:checked={settingsForm.seat_timer_auto_start_on_served} />
                      </label>
                    </div>
                  </div>
                </section>
              </div>
            </section>

            {#if settingsError}<div class="alert alert-error">{settingsError}</div>{/if}
            {#if settingsSuccess}<div class="alert alert-success">{settingsSuccess}</div>{/if}

            <button class="btn-save" class:loading={settingsSaving} on:click={saveSettings} disabled={settingsSaving}>
              {#if settingsSaving}<div class="spinner"></div>{:else}Save Settings{/if}
            </button>
          </div>
        {/if}

      </div>
    {/if}
  </main>
</div>

<style>
  /* ── Viewport ─────────────────────────────────── */
  .branch-detail-viewport {
    height: 100vh;
    width: 100vw;
    display: flex;
    flex-direction: column;
    background: var(--color-canvas-bone);
  }

  .scroll-area {
    flex: 1;
    overflow-y: auto;
    padding: var(--space-xl) var(--space-xl) 56px;
  }

  .page-canvas {
    max-width: 980px;
    margin: 0 auto;
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }

  /* ── State ────────────────────────────────────── */
  .state-area {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 16px;
    min-height: 300px;
    color: var(--color-text-pebble);
    font-weight: 700;
  }

  .state-mini {
    padding: var(--space-xl);
    text-align: center;
    color: var(--color-text-pebble);
    font-weight: 600;
  }

  /* ── Hero ─────────────────────────────────────── */
  .branch-hero {
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: var(--space-lg) var(--space-xl);
    border: none;
    position: relative;
    overflow: hidden;
    border: 1px solid rgba(255,255,255,0.08);
    box-shadow: 0 16px 36px rgba(15, 23, 42, 0.18);
  }

  .branch-hero::after {
    content: '';
    position: absolute;
    top: -40%;
    right: -5%;
    width: 250px;
    height: 250px;
    background: var(--color-brand-persimmon);
    filter: blur(100px);
    opacity: 0.25;
    pointer-events: none;
  }

  .hero-left { position: relative; z-index: 1; }

  .branch-hero h1 {
    font-size: clamp(28px, 3.6vw, 36px);
    font-weight: 900;
    margin: 6px 0 14px;
    letter-spacing: -1.5px;
  }

  .hero-meta {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    align-items: center;
  }

  .meta-chip {
    background: rgba(255,255,255,0.1);
    padding: 5px 12px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 700;
  }
  .meta-chip.tz,
  .meta-chip.currency {
    background: rgba(255,255,255,0.14);
  }

  .status-pill {
    padding: 5px 12px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.5px;
  }

  .status-pill.active  { background: var(--color-success-bg); color: var(--color-success-fg); }
  .status-pill.inactive { background: rgba(255,255,255,0.08); color: rgba(255,255,255,0.5); }

  .hero-right { position: relative; z-index: 1; }

  .hs-label {
    display: block;
    font-size: 10px;
    font-weight: 800;
    opacity: 0.5;
    text-transform: uppercase;
    letter-spacing: 1px;
    margin-bottom: 4px;
  }

  .hs-val {
    font-size: 22px;
    font-weight: 900;
    color: var(--color-brand-persimmon);
  }

  .mono { font-family: monospace; }

  /* ── Tab Nav ──────────────────────────────────── */
  .tab-nav {
    display: flex;
    gap: 6px;
    padding: 8px;
    background: rgba(255,255,255,0.7);
    backdrop-filter: blur(8px);
    overflow-x: auto;
    scrollbar-width: none;
    border: 1px solid var(--color-stroke-sand);
    box-shadow: 0 6px 18px rgba(15, 23, 42, 0.06);
  }
  .tab-nav::-webkit-scrollbar { display: none; }

  .tab-btn {
    flex: 1 0 auto;
    padding: 10px 14px;
    border-radius: var(--radius-bento-md);
    border: none;
    background: transparent;
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    cursor: pointer;
    transition: 0.2s;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    border-radius: 10px;
    border: 1px solid transparent;
  }

  .tab-btn:hover { background: var(--color-field-mist); color: var(--color-text-ink); }

  .tab-btn.active {
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    border-color: rgba(255,255,255,0.14);
    box-shadow: 0 8px 18px rgba(15, 23, 42, 0.2);
  }

  .overview-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: var(--space-sm);
  }
  .overview-stat {
    padding: 14px;
    display: flex;
    flex-direction: column;
    gap: 4px;
    border: 1px solid var(--color-stroke-sand);
    box-shadow: 0 6px 14px rgba(15, 23, 42, 0.06);
  }
  .os-label {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--color-text-pebble);
  }
  .os-value {
    font-size: var(--text-xl);
    font-weight: 900;
    color: var(--color-nav-slate-deep);
  }
  .os-sub {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .overview-summary-grid {
    display: grid;
    gap: 8px;
  }
  .summary-row {
    display: grid;
    grid-template-columns: 140px 1fr;
    align-items: baseline;
    gap: 12px;
    border-bottom: 1px dashed rgba(26,26,26,0.1);
    padding-bottom: 6px;
  }
  .summary-row span {
    font-size: 11px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.05em;
  }
  .summary-row b {
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-text-ink);
    overflow-wrap: anywhere;
  }

  /* ── Tab Body ─────────────────────────────────── */
  .tab-body {
    display: flex;
    flex-direction: column;
    gap: var(--space-lg);
  }

  /* ── Form Cards ───────────────────────────────── */
  .form-grid {
    display: flex;
    flex-direction: column;
    gap: var(--space-lg);
  }

  .form-card { padding: var(--space-lg); }
  .form-card {
    border: 1px solid var(--color-stroke-sand);
    box-shadow: 0 8px 20px rgba(15, 23, 42, 0.05);
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
  }
  .form-card:focus-within { border-color: var(--color-brand-persimmon); }
  .form-card:hover { box-shadow: 0 12px 24px rgba(15, 23, 42, 0.08); }

  .card-header {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
  }

  .ch-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
  }

  .card-header h3 {
    font-size: var(--text-base);
    font-weight: 900;
    margin: 0;
    text-transform: uppercase;
    letter-spacing: 1px;
    color: var(--color-text-pebble);
    flex: 1;
  }

  .card-hint {
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 600;
  }

  .input-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-md);
  }

  .span-2 { grid-column: span 2; }

  .field { display: flex; flex-direction: column; gap: 8px; }
  .field label { font-size: 12px; font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.5px; }
  .field-label-static { font-size: 12px; font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; letter-spacing: 0.5px; }
  .settings-groups {
    display: flex;
    flex-direction: column;
    gap: 14px;
  }
  .settings-group {
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 12px;
    background: rgba(255, 255, 255, 0.55);
  }
  .settings-group h4 {
    margin: 0;
    font-size: var(--text-sm);
    font-weight: 900;
    color: var(--color-nav-slate-deep);
    letter-spacing: 0.02em;
  }
  .settings-group-hint {
    margin: 4px 0 10px;
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .toggle-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    padding: 10px 12px;
    background: var(--color-surface-pure);
  }
  .toggle-copy {
    display: flex;
    flex-direction: column;
    gap: 2px;
    text-transform: none;
    letter-spacing: 0;
    color: var(--color-text-ink);
    flex: 1;
  }
  .toggle-copy strong {
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .toggle-copy small {
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .toggle-row input[type="checkbox"] {
    width: 18px;
    height: 18px;
    min-height: unset;
    accent-color: var(--color-brand-persimmon);
    flex-shrink: 0;
  }

  input, select, textarea {
    background: var(--color-field-mist);
    border: 2px solid transparent;
    padding: var(--space-md) 16px;
    border-radius: var(--radius-bento-md);
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
    color: var(--color-text-ink);
    transition: 0.2s;
    width: 100%;
    box-sizing: border-box;
    min-height: 42px;
  }

  /* CurrencySelect (and any slotted select) inside .field */
  .field :global(select) {
    background: var(--color-field-mist);
    border: 2px solid transparent;
    padding: var(--space-md) 16px;
    border-radius: var(--radius-bento-md);
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
    color: var(--color-text-ink);
    transition: 0.2s;
    width: 100%;
    box-sizing: border-box;
    min-height: 44px;
  }

  textarea { min-height: 80px; resize: vertical; }

  input:focus, select:focus, textarea:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  .field :global(select:focus) {
    outline: none;
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  input.error { border-color: var(--color-error-fg); }
  .field :global(select.error) { border-color: var(--color-error-fg); }

  .err-msg { font-size: 12px; color: var(--color-error-fg); font-weight: 700; }

  /* ── Alerts ───────────────────────────────────── */
  .alert {
    padding: var(--space-md) var(--space-lg);
    border-radius: var(--radius-bento-md);
    font-size: var(--text-sm);
    font-weight: 700;
  }

  .alert-error   { background: var(--color-error-bg);   color: var(--color-error-fg); }
  .alert-success { background: var(--color-success-bg); color: var(--color-success-fg); }

  /* ── Buttons ──────────────────────────────────── */
  .btn-save {
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    border: none;
    padding: var(--space-lg) var(--space-2xl);
    border-radius: 12px;
    font-size: var(--text-base);
    font-weight: 900;
    font-family: inherit;
    cursor: pointer;
    transition: 0.3s;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 52px;
    align-self: flex-start;
  }

  .btn-save.small { padding: var(--space-md) var(--space-xl); min-height: 44px; font-size: var(--text-sm); }
  .btn-save:hover { background: var(--color-brand-persimmon); transform: translateY(-3px); box-shadow: 0 10px 30px rgba(227,66,52,0.25); }
  .btn-save:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }

  .btn-cancel {
    background: transparent;
    border: 2px solid var(--color-stroke-sand);
    padding: var(--space-md) var(--space-xl);
    border-radius: 12px;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    color: var(--color-text-pebble);
    transition: 0.2s;
    min-height: 44px;
  }

  .btn-cancel:hover { border-color: var(--color-text-ink); color: var(--color-text-ink); }

  .form-actions { display: flex; gap: 12px; margin-top: var(--space-lg); align-items: center; }

  /* ── Operating Hours ──────────────────────────── */
  .hours-card { padding: var(--space-2xl); }

  .hours-grid {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .day-row {
    display: flex;
    align-items: center;
    gap: 20px;
    padding: 16px 20px;
    border-radius: var(--radius-bento-md);
    background: var(--color-field-mist);
    transition: 0.2s;
  }

  .day-row.open { background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand); }

  .day-left {
    display: flex;
    align-items: center;
    gap: 14px;
    min-width: 160px;
  }

  .day-name {
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-text-ink);
  }

  .toggle-btn {
    width: 44px;
    height: 26px;
    border-radius: 13px;
    border: none;
    cursor: pointer;
    position: relative;
    transition: 0.25s;
    flex-shrink: 0;
  }

  .toggle-btn.on  { background: var(--color-brand-persimmon); }
  .toggle-btn.off { background: var(--color-stroke-sand); }

  .toggle-knob {
    width: 20px;
    height: 20px;
    border-radius: 50%;
    background: white;
    position: absolute;
    top: 3px;
    transition: 0.25s;
    box-shadow: 0 1px 4px rgba(0,0,0,0.2);
  }

  .toggle-btn.on  .toggle-knob { left: 21px; }
  .toggle-btn.off .toggle-knob { left: 3px; }

  .day-times {
    display: flex;
    align-items: center;
    gap: 12px;
    flex: 1;
  }

  .time-field {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  .time-field label {
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
  }

  .time-field input[type="time"] {
    min-height: 38px;
    padding: 6px 12px;
    font-size: var(--text-sm);
    width: 130px;
  }

  .time-sep {
    font-size: var(--text-lg);
    color: var(--color-text-pebble);
    margin-top: 18px;
    font-weight: 300;
  }

  .closed-label {
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-pebble);
    font-style: italic;
  }

  /* ── Tax Rates ────────────────────────────────── */
  .btn-add-tax {
    margin-left: auto;
    background: var(--color-brand-persimmon);
    color: white;
    border: none;
    padding: 8px 18px;
    border-radius: var(--radius-bento-sm);
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: 0.2s;
  }

  .btn-add-tax:hover { opacity: 0.85; }

  .tax-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .tax-row {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 14px 18px;
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-md);
    transition: 0.18s;
    border: 1px solid transparent;
  }

  .tax-row:hover {
    background: var(--color-surface-pure);
    border-color: var(--color-stroke-sand);
    box-shadow: 0 8px 18px rgba(15, 23, 42, 0.06);
  }

  .tax-info {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  .tax-badges {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
  }

  .tax-name {
    font-size: var(--text-base);
    font-weight: 800;
    color: var(--color-text-ink);
  }

  .tax-type-badge {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 3px 8px;
    border-radius: 20px;
  }

  .tax-type-badge.inclusive { background: var(--color-field-mist); border: 1px solid var(--color-stroke-sand); color: var(--color-text-pebble); }
  .tax-type-badge.exclusive { background: rgba(227,66,52,0.08); border: 1px solid rgba(227,66,52,0.2); color: var(--color-brand-persimmon); }

  .tax-cat-badge {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 3px 8px;
    border-radius: 20px;
  }
  .tax-cat-badge.tax { background: rgba(59,130,246,0.08); border: 1px solid rgba(59,130,246,0.2); color: #2563eb; }
  .tax-cat-badge.fee { background: rgba(168,85,247,0.08); border: 1px solid rgba(168,85,247,0.2); color: #7c3aed; }

  .tax-app-badge {
    font-size: 10px;
    font-weight: 700;
    padding: 3px 8px;
    border-radius: 20px;
    background: rgba(0,0,0,0.05);
    border: 1px solid rgba(0,0,0,0.08);
    color: var(--color-text-pebble);
    text-transform: capitalize;
  }

  /* ── Tax Groups ───────────────────────────────── */
  .group-rates-section {
    margin-top: var(--space-lg);
    padding-top: var(--space-lg);
    border-top: 1px solid var(--color-stroke-sand);
  }

  .group-rates-label {
    font-size: 12px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin: 0 0 12px;
  }

  .hint-text {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-style: italic;
  }

  .rate-checkboxes {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .rate-checkbox-row {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    border-radius: var(--radius-bento-md);
    background: var(--color-field-mist);
    border: 2px solid transparent;
    cursor: pointer;
    transition: 0.15s;
    user-select: none;
  }

  .rate-checkbox-row:hover { background: var(--color-surface-pure); border-color: var(--color-stroke-sand); }
  .rate-checkbox-row.selected { background: var(--color-surface-pure); border-color: var(--color-brand-persimmon); }

  .rate-checkbox-row input[type="checkbox"] {
    width: 18px;
    min-height: unset;
    height: 18px;
    accent-color: var(--color-brand-persimmon);
    flex-shrink: 0;
    cursor: pointer;
  }

  .rcb-name {
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-text-ink);
    flex: 1;
  }

  .rcb-pct {
    font-size: var(--text-sm);
    font-weight: 900;
    color: var(--color-brand-persimmon);
    min-width: 48px;
    text-align: right;
  }

  .group-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .group-row {
    display: flex;
    align-items: flex-start;
    gap: 16px;
    padding: 16px 18px;
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-md);
    transition: 0.18s;
    border: 1px solid transparent;
  }

  .group-row:hover {
    background: var(--color-surface-pure);
    border-color: var(--color-stroke-sand);
    box-shadow: 0 8px 18px rgba(15, 23, 42, 0.06);
  }

  .group-info { flex: 1; }

  .group-name-row {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 4px;
  }

  .group-name {
    font-size: var(--text-base);
    font-weight: 900;
    color: var(--color-text-ink);
  }

  .badge-inactive {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    padding: 2px 8px;
    border-radius: 20px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    color: var(--color-text-pebble);
  }

  .group-desc {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    display: block;
    margin-bottom: 8px;
  }

  .group-rate-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 6px;
  }

  .rate-chip {
    font-size: 11px;
    font-weight: 800;
    padding: 3px 10px;
    border-radius: 20px;
    background: rgba(227,66,52,0.08);
    border: 1px solid rgba(227,66,52,0.2);
    color: var(--color-brand-persimmon);
  }

  .chip-empty {
    font-size: 11px;
    color: var(--color-text-pebble);
    font-style: italic;
  }

  .group-actions {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-shrink: 0;
  }

  .tax-rate-val {
    font-size: var(--text-xl);
    font-weight: 900;
    color: var(--color-text-ink);
    min-width: 60px;
    text-align: right;
  }

  .tax-actions {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .status-toggle {
    padding: 5px 12px;
    border-radius: 20px;
    border: none;
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    transition: 0.2s;
  }

  .status-toggle.active   { background: var(--color-success-bg); color: var(--color-success-fg); }
  .status-toggle.inactive { background: var(--color-field-mist); color: var(--color-text-pebble); }

  .icon-btn-sm {
    width: 34px;
    height: 34px;
    border-radius: var(--radius-bento-sm);
    border: 1.5px solid var(--color-stroke-sand);
    background: transparent;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    color: var(--color-text-pebble);
    transition: 0.2s;
  }

  .icon-btn-sm:hover { background: var(--color-field-mist); color: var(--color-text-ink); }
  .icon-btn-sm.danger:hover { background: var(--color-error-bg); border-color: var(--color-error-fg); color: var(--color-error-fg); }

  /* ── Empty State ──────────────────────────────── */
  .empty-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: var(--space-3xl);
    gap: var(--space-lg);
    text-align: center;
  }

  .es-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 8px;
    color: rgba(26, 26, 26, 0.28);
  }
  .empty-state p { color: var(--color-text-pebble); font-weight: 600; }

  /* ── Spinners ─────────────────────────────────── */
  .spinner {
    width: 20px;
    height: 20px;
    border: 3px solid rgba(255,255,255,0.3);
    border-top-color: white;
    border-radius: 50%;
    animation: spin 0.8s linear infinite;
  }

  .spinner-lg {
    width: 40px;
    height: 40px;
    border: 4px solid var(--color-stroke-sand);
    border-top-color: var(--color-brand-persimmon);
    border-radius: 50%;
    animation: spin 0.8s linear infinite;
  }

  @keyframes spin { to { transform: rotate(360deg); } }

  /* ── Responsive ───────────────────────────────── */
  @media (max-width: 900px) {
    .scroll-area { padding: var(--space-lg) var(--space-md) 40px; }
    .branch-hero { flex-direction: column; align-items: flex-start; gap: 20px; }
    .tab-btn { font-size: 11px; padding: 10px; }
    .input-grid { grid-template-columns: 1fr; }
    .span-2 { grid-column: span 1; }
    .day-left { min-width: 120px; }
    .overview-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .summary-row { grid-template-columns: 120px 1fr; }
  }

  @media (max-width: 640px) {
    .scroll-area { padding: var(--space-md) var(--space-sm) 30px; }
    .branch-hero { padding: var(--space-md); }
    .hero-meta { gap: 6px; }
    .tab-nav { padding: 6px; gap: 4px; }
    .tab-btn {
      min-height: 34px;
      white-space: nowrap;
      padding: 8px 12px;
      font-size: 10px;
    }
    .overview-grid { grid-template-columns: 1fr; }
    .summary-row {
      grid-template-columns: 1fr;
      gap: 4px;
    }
    .day-row {
      flex-direction: column;
      align-items: stretch;
      gap: 12px;
      padding: 12px;
    }
    .day-left {
      min-width: 0;
      justify-content: space-between;
    }
    .day-times {
      width: 100%;
      justify-content: space-between;
      gap: 8px;
    }
    .time-field input[type="time"] { width: 100%; min-width: 110px; }
    .form-actions { flex-wrap: wrap; }
    .btn-save, .btn-cancel { width: 100%; justify-content: center; }
    .form-card { padding: var(--space-md); }
    .card-header { margin-bottom: 12px; }
  }

  /* ── Currency lock ────────────────────────────────────────────────── */
  .currency-locked-display {
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--color-field-mist);
    border: 2px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    padding: var(--space-md) 20px;
    min-height: 44px;
  }
  .currency-locked-value {
    font-size: var(--text-base);
    font-weight: 800;
    color: var(--color-text-ink);
    flex: 1;
  }
  .currency-locked-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
    background: var(--color-stroke-sand);
    padding: 3px 10px;
    border-radius: 999px;
  }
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

  /* ── FX Strategy ──────────────────────────────────────────────────── */
  .strategy-desc { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 500; margin: 0 0 16px; line-height: 1.5; }
  .strategy-options { display: flex; flex-direction: column; gap: 10px; }
  .strategy-opt {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: var(--space-md) var(--space-lg);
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
  .strategy-opt-body { display: flex; flex-direction: column; gap: 3px; }
  .strategy-opt-name { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .strategy-badge { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-brand-persimmon); background: rgba(227,66,52,0.1); padding: 2px 8px; border-radius: 999px; }
  .strategy-opt-detail { font-size: 12px; font-weight: 500; color: var(--color-text-pebble); line-height: 1.5; }
</style>
