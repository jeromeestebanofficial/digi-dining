<script lang="ts">
  import { onMount } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { supplierService } from '$lib/services/supplier.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { getCurrencySymbol, resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { Supplier, SupplierPrimaryCategory, WeekdayKey } from '$lib/types';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';

  let suppliers: Supplier[] = [];
  let isLoading = true;
  let search = '';
  let currentPage = 1;
  let lastPage = 1;
  let total = 0;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  let showModal = false;
  let editing: Supplier | null = null;
  let saving = false;
  let formError = '';

  const CATEGORY_OPTIONS: { value: SupplierPrimaryCategory; label: string }[] = [
    { value: 'meat', label: 'Meat' },
    { value: 'dairy', label: 'Dairy' },
    { value: 'produce', label: 'Produce' },
    { value: 'dry_goods', label: 'Dry Goods' },
    { value: 'packaging', label: 'Packaging' },
  ];

  const PAYMENT_TERMS_OPTS = [
    { days: 0, label: 'COD' },
    { days: 7, label: 'Net 7' },
    { days: 15, label: 'Net 15' },
    { days: 30, label: 'Net 30' },
    { days: 60, label: 'Net 60' },
  ];

  const WEEK_TOGGLES: { key: WeekdayKey; label: string }[] = [
    { key: 'mon', label: 'Mon' },
    { key: 'tue', label: 'Tue' },
    { key: 'wed', label: 'Wed' },
    { key: 'thu', label: 'Thu' },
    { key: 'fri', label: 'Fri' },
    { key: 'sat', label: 'Sat' },
    { key: 'sun', label: 'Sun' },
  ];

  type FormState = {
    name: string;
    supplier_code: string;
    primary_category: '' | SupplierPrimaryCategory;
    contact_name: string;
    email: string;
    phone: string;
    whatsapp: string;
    delivery_days: WeekdayKey[];
    order_cutoff_time: string;
    lead_time_days: number | '';
    min_order_value: number;
    payment_terms_days: number;
    tax_registration: string;
    bank_details: string;
    default_tax_rate: number | '';
    address: string;
    notes: string;
  };

  let form: FormState = resetForm();

  function resetForm(): FormState {
    return {
      name: '',
      supplier_code: '',
      primary_category: '',
      contact_name: '',
      email: '',
      phone: '',
      whatsapp: '',
      delivery_days: [],
      order_cutoff_time: '',
      lead_time_days: '',
      min_order_value: 0,
      payment_terms_days: 30,
      tax_registration: '',
      bank_details: '',
      default_tax_rate: '',
      address: '',
      notes: '',
    };
  }

  function catLabel(v: SupplierPrimaryCategory | null | '' | undefined): string {
    if (!v) return '—';
    return CATEGORY_OPTIONS.find((c) => c.value === v)?.label ?? v;
  }

  function toggleDay(k: WeekdayKey) {
    if (form.delivery_days.includes(k)) {
      form.delivery_days = form.delivery_days.filter((d) => d !== k);
    } else {
      form.delivery_days = [...form.delivery_days, k];
    }
  }

  onMount(() => {
    loadAll();
  });

  async function loadAll() {
    isLoading = true;
    try {
      const res = await supplierService.getAll(search || undefined, currentPage);
      suppliers = res.data ?? [];
      currentPage = res.current_page;
      lastPage = res.last_page;
      total = res.total;
    } catch (e: any) {
      console.error('Suppliers load error:', e);
    } finally {
      isLoading = false;
    }
  }

  function doSearch() {
    currentPage = 1;
    loadAll();
  }
  function goPage(p: number) {
    if (p < 1 || p > lastPage) return;
    currentPage = p;
    loadAll();
  }

  function openCreate() {
    editing = null;
    form = resetForm();
    formError = '';
    showModal = true;
  }

  function openEdit(s: Supplier) {
    editing = s;
    form = {
      name: s.name,
      supplier_code: s.supplier_code ?? '',
      primary_category: (s.primary_category as FormState['primary_category']) ?? '',
      contact_name: s.contact_name ?? '',
      email: s.email ?? '',
      phone: s.phone ?? '',
      whatsapp: s.whatsapp ?? '',
      delivery_days: [...(s.delivery_days ?? [])],
      order_cutoff_time: s.order_cutoff_time ? String(s.order_cutoff_time).slice(0, 5) : '',
      lead_time_days: s.lead_time_days ?? '',
      min_order_value: Number(s.min_order_value ?? 0),
      payment_terms_days: s.payment_terms_days ?? 30,
      tax_registration: s.tax_registration ?? '',
      bank_details: s.bank_details ?? '',
      default_tax_rate: s.default_tax_rate != null ? Number(s.default_tax_rate) : '',
      address: s.address ?? '',
      notes: s.notes ?? '',
    };
    formError = '';
    showModal = true;
  }

  function buildPayload(): Parameters<typeof supplierService.create>[0] {
    return {
      name: form.name.trim(),
      supplier_code: form.supplier_code.trim() || undefined,
      primary_category: form.primary_category || undefined,
      contact_name: form.contact_name.trim() || undefined,
      email: form.email.trim() || undefined,
      phone: form.phone.trim() || undefined,
      whatsapp: form.whatsapp.trim() || undefined,
      address: form.address.trim() || undefined,
      delivery_days: form.delivery_days.length ? form.delivery_days : undefined,
      order_cutoff_time: form.order_cutoff_time.trim() || undefined,
      lead_time_days: form.lead_time_days === '' ? undefined : Number(form.lead_time_days),
      min_order_value: form.min_order_value,
      payment_terms_days: form.payment_terms_days,
      tax_registration: form.tax_registration.trim() || undefined,
      bank_details: form.bank_details.trim() || undefined,
      default_tax_rate: form.default_tax_rate === '' ? undefined : Number(form.default_tax_rate),
      notes: form.notes.trim() || undefined,
    };
  }

  async function handleSave() {
    if (!form.name.trim()) {
      formError = 'Supplier name is required.';
      return;
    }
    saving = true;
    formError = '';
    try {
      const payload = buildPayload();
      if (editing) {
        await supplierService.update(editing.id, payload);
      } else {
        await supplierService.create(payload);
        currentPage = 1;
      }
      showModal = false;
      await loadAll();
    } catch (e: any) {
      formError = e?.body?.message ?? e.message ?? 'Failed to save.';
    } finally {
      saving = false;
    }
  }

  async function handleDelete(s: Supplier) {
    if (!confirm(`Delete supplier "${s.name}"?`)) return;
    try {
      await supplierService.delete(s.id);
      await loadAll();
    } catch (e: any) {
      alert(e?.body?.message ?? e.message ?? 'Delete failed.');
    }
  }
</script>

<svelte:head>
  <title>Suppliers | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button class="nav-back" aria-label="Back to inventory" on:click={() => goto('/inventory')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7" />
    </svg>
  </button>

  <div class="page-scroll-area">
    <section class="hero bento-item" in:fly={{ y: 20, duration: 500 }}>
      <div class="hero-left">
        <span class="kicker">Inventory</span>
        <h1 class="hero-title">Suppliers</h1>
        <p class="hero-sub">
          Vendor profiles with payment terms, minimum orders, and delivery schedules — powering PO checks and payables.
        </p>
      </div>
      <div class="hero-stats">
        <div class="stat-block">
          <span class="stat-num">{total}</span>
          <span class="stat-lbl">Total Suppliers</span>
        </div>
      </div>
    </section>

    <section class="toolbar-row" in:fly={{ y: 15, duration: 500, delay: 80 }}>
      <div class="search-box bento-item">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
          ><circle cx="11" cy="11" r="8" /><path d="M21 21l-4.3-4.3" /></svg
        >
        <input type="text" placeholder="Search name, code, contact..." bind:value={search} on:input={doSearch} />
      </div>
      <div class="toolbar-actions">
        <button class="btn-primary" on:click={openCreate}>+ Add Supplier</button>
      </div>
    </section>

    {#if isLoading}
      <div class="sk-root" in:fade>
        <div class="sk sk-card" style="height:48px;margin-bottom:8px;"></div>
        {#each Array(4) as _}
          <div class="sk sk-card" style="height:52px;margin-bottom:4px;"></div>
        {/each}
      </div>
    {:else if suppliers.length === 0}
      <div class="items-empty bento-item" in:fly={{ y: 15, duration: 400 }}>
        <span class="suppliers-empty-ico" aria-hidden="true"><AppStrokeIcon name="users" size={48} strokeWidth={1.5} /></span>
        <h3>No suppliers yet</h3>
        <p>Add your vendors to manage purchase orders and deliveries.</p>
      </div>
    {:else}
      <div class="table-wrap" in:fly={{ y: 15, duration: 500, delay: 160 }}>
        <table class="table-recipes">
          <thead>
            <tr>
              <th>Name</th>
              <th>Code</th>
              <th>Category</th>
              <th>Contact</th>
              <th class="th-num">Min. order</th>
              <th>Terms</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            {#each suppliers as s (s.id)}
              <tr in:fade={{ duration: 150 }}>
                <td class="td-name"><span>{s.name}</span></td>
                <td class="td-mono">{s.supplier_code ?? '—'}</td>
                <td>{catLabel(s.primary_category)}</td>
                <td>
                  <div class="td-contact">{s.contact_name ?? '—'}</div>
                  <div class="td-contact-sub">{s.email ?? ''}</div>
                </td>
                <td class="th-num td-mov">{$moneyDisplay.format(s.min_order_value ?? 0)}</td>
                <td class="td-terms"
                  >{PAYMENT_TERMS_OPTS.find((p) => p.days === (s.payment_terms_days ?? 0))?.label ??
                    `Net ${s.payment_terms_days}`}</td
                >
                <td class="td-actions" on:click|stopPropagation>
                  <button type="button" class="action-btn" on:click={() => openEdit(s)} title="Edit" aria-label="Edit"><AppStrokeIcon name="pencil" size={16} strokeWidth={2.25} /></button>
                  <button type="button" class="action-btn action-btn--danger" on:click={() => handleDelete(s)} title="Delete" aria-label="Delete"><AppStrokeIcon name="trash" size={16} strokeWidth={2.25} /></button>
                </td>
              </tr>
            {/each}
          </tbody>
        </table>
      </div>

      {#if lastPage > 1}
        <div class="pagination-row">
          <button class="btn-outline btn--sm" disabled={currentPage <= 1} on:click={() => goPage(currentPage - 1)}>Prev</button>
          <span class="pg-info">Page {currentPage} of {lastPage} ({total} suppliers)</span>
          <button class="btn-outline btn--sm" disabled={currentPage >= lastPage} on:click={() => goPage(currentPage + 1)}>Next</button>
        </div>
      {/if}
    {/if}
  </div>
</div>

{#if showModal}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    tabindex="-1"
    transition:fade={{ duration: 200 }}
  >
    <div class="modal-card bento-item modal-card--wide" in:fly={{ y: 30, duration: 350 }}>
      <div class="modal-header">
        <h2>{editing ? 'Edit Supplier' : 'Add Supplier'}</h2>
        <button type="button" class="modal-close" on:click={() => (showModal = false)}>&times;</button>
      </div>
      <form on:submit|preventDefault={handleSave} class="page-form modal-form">
        {#if formError}
          <div class="alert-error">{formError}</div>
        {/if}

        <div class="form-section">
          <h3 class="form-section-title">A. General information</h3>
          <div class="field">
            <label for="sf-name">Supplier name <span class="req">*</span></label>
            <input id="sf-name" type="text" bind:value={form.name} placeholder='e.g. Grand Food Imports' required />
          </div>
          <div class="input-group">
            <div class="field">
              <label for="sf-code">Supplier code / ID</label>
              <input id="sf-code" type="text" bind:value={form.supplier_code} placeholder="Unique slug, e.g. grand-food" />
            </div>
            <div class="field">
              <label for="sf-cat">Primary category</label>
              <select id="sf-cat" bind:value={form.primary_category}>
                <option value="">— Select —</option>
                {#each CATEGORY_OPTIONS as c}
                  <option value={c.value}>{c.label}</option>
                {/each}
              </select>
            </div>
          </div>
          <div class="field">
            <label for="sf-contact">Contact person</label>
            <input id="sf-contact" type="text" bind:value={form.contact_name} placeholder="Sales representative" />
          </div>
          <div class="input-group">
            <div class="field">
              <label for="sf-email">Email</label>
              <input id="sf-email" type="email" bind:value={form.email} />
            </div>
            <div class="field">
              <label for="sf-phone">Phone</label>
              <input id="sf-phone" type="text" bind:value={form.phone} />
            </div>
          </div>
          <div class="field">
            <label for="sf-wa">WhatsApp</label>
            <input id="sf-wa" type="text" bind:value={form.whatsapp} placeholder="Optional" />
          </div>
          <div class="field">
            <label for="sf-addr">Address</label>
            <input id="sf-addr" type="text" bind:value={form.address} />
          </div>
        </div>

        <div class="form-section">
          <h3 class="form-section-title">B. Logistics &amp; purchasing</h3>
          <span class="section-hint">Used for PO minimum-order warnings and delivery day hints.</span>
          <div class="field">
            <span class="fake-label">Delivery days</span>
            <div class="day-grid" role="group" aria-label="Delivery days">
              {#each WEEK_TOGGLES as d}
                <button
                  type="button"
                  class="day-pill"
                  class:day-pill--on={form.delivery_days.includes(d.key)}
                  on:click={() => toggleDay(d.key)}
                >
                  {d.label}
                </button>
              {/each}
            </div>
          </div>
          <div class="input-group">
            <div class="field">
              <label for="sf-cutoff">Order cut-off time</label>
              <input id="sf-cutoff" type="time" bind:value={form.order_cutoff_time} />
            </div>
            <div class="field">
              <label for="sf-lead">Lead time (days)</label>
              <input id="sf-lead" type="number" min="0" step="1" bind:value={form.lead_time_days} placeholder="e.g. 2" />
            </div>
          </div>
          <div class="field">
            <label for="sf-mov">Minimum order value (MOV)</label>
            <div class="money-wrap">
              <span class="money-prefix">{getCurrencySymbol(branchCurrency)}</span>
              <input id="sf-mov" type="number" min="0" step="0.01" bind:value={form.min_order_value} />
            </div>
            <span class="field-hint">Orders below this on a PO will show a warning in Purchase Orders.</span>
          </div>
        </div>

        <div class="form-section">
          <h3 class="form-section-title">C. Financial settings</h3>
          <div class="field">
            <label for="sf-terms">Payment terms</label>
            <select id="sf-terms" bind:value={form.payment_terms_days}>
              {#each PAYMENT_TERMS_OPTS as p}
                <option value={p.days}>{p.label}</option>
              {/each}
            </select>
            <span class="field-hint">Used when recording supplier invoices (due date = invoice date + terms).</span>
          </div>
          <div class="input-group">
            <div class="field">
              <label for="sf-taxid">Tax ID / business registration</label>
              <input id="sf-taxid" type="text" bind:value={form.tax_registration} />
            </div>
            <div class="field">
              <label for="sf-taxrate">Default tax rate (%)</label>
              <input id="sf-taxrate" type="number" min="0" max="100" step="0.001" bind:value={form.default_tax_rate} placeholder="Optional" />
            </div>
          </div>
          <div class="field">
            <label for="sf-bank">Bank account / payment details</label>
            <textarea id="sf-bank" rows="3" bind:value={form.bank_details} placeholder="IBAN, SWIFT, PayNow reference…"></textarea>
          </div>
          <div class="field">
            <label for="sf-notes">Internal notes</label>
            <textarea id="sf-notes" rows="2" bind:value={form.notes} placeholder="Anything else your team should know"></textarea>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-soft" on:click={() => (showModal = false)}>Cancel</button>
          <button type="submit" class="btn-primary" disabled={saving}>
            {saving ? 'Saving...' : editing ? 'Update' : 'Create'}
          </button>
        </div>
      </form>
    </div>
  </div>
{/if}

<style>
  .hero {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: var(--space-xl);
    background: linear-gradient(135deg, var(--color-nav-slate) 0%, #1e293b 100%);
    color: var(--color-text-inverse);
    border: none;
    padding: var(--space-xl) var(--space-2xl);
    border-radius: 24px;
    box-shadow: 0 8px 32px rgba(15, 23, 42, 0.18);
    margin-bottom: var(--space-lg);
  }
  .hero .kicker {
    color: rgba(255, 255, 255, 0.5);
  }
  .hero-title {
    font-size: clamp(24px, 2.5vw, 34px);
    font-weight: 900;
    margin: var(--space-xs) 0;
    letter-spacing: -1px;
  }
  .hero-sub {
    margin: 0;
    font-size: var(--text-sm);
    opacity: 0.55;
    font-weight: 600;
    max-width: 480px;
    line-height: 1.6;
  }
  .hero-stats {
    display: flex;
    align-items: center;
    gap: 28px;
  }
  .stat-block {
    text-align: center;
  }
  .stat-num {
    display: block;
    font-size: 28px;
    font-weight: 900;
    line-height: 1.2;
  }
  .stat-lbl {
    font-size: var(--text-xs);
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    opacity: 0.5;
    margin-top: 2px;
  }

  .toolbar-row {
    display: flex;
    gap: 12px;
    align-items: center;
    flex-wrap: wrap;
    margin-bottom: var(--space-lg);
  }
  .toolbar-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-left: auto;
  }
  .search-box {
    flex: 0 1 auto;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px var(--space-md);
    min-width: 200px;
  }
  .search-box svg {
    color: var(--color-text-pebble);
    flex-shrink: 0;
  }
  .search-box input {
    border: none;
    background: transparent;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text-ink);
    outline: none;
    flex: 1;
    min-height: 28px;
  }
  .search-box input::placeholder {
    color: var(--color-text-pebble);
    font-weight: 500;
  }

  .table-wrap {
    overflow-x: auto;
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
  }
  table {
    width: 100%;
    border-collapse: collapse;
    font-size: var(--text-sm);
  }
  th {
    text-align: left;
    padding: 12px var(--space-md);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.4);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  th.th-num {
    text-align: right;
  }
  td {
    padding: 14px var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.04);
  }
  tbody tr {
    transition: background 0.12s;
  }
  tbody tr:hover {
    background: var(--color-field-mist);
  }
  .td-name {
    font-weight: 700;
  }
  .td-mono {
    font-family: monospace;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
  }
  .td-contact {
    font-weight: 600;
    font-size: var(--text-sm);
  }
  .td-contact-sub {
    font-size: 11px;
    color: var(--color-text-pebble);
    margin-top: 2px;
  }
  .td-mov {
    font-weight: 800;
    font-variant-numeric: tabular-nums;
  }
  .td-terms {
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .td-actions {
    text-align: right;
    white-space: nowrap;
  }
  .action-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 5px 10px;
    border: 1px solid rgba(26, 26, 26, 0.1);
    border-radius: 8px;
    background: var(--color-surface-pure);
    font-size: var(--text-xs);
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.15s;
    min-height: 32px;
    color: var(--color-text-pebble);
  }
  .action-btn:hover {
    border-color: var(--color-brand-persimmon);
  }
  .action-btn--danger:hover {
    border-color: var(--color-error-fg);
  }

  .pagination-row {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--space-md);
    margin-top: var(--space-lg);
    padding: var(--space-sm) 0;
  }
  .pg-info {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 700;
  }

  .suppliers-empty-ico {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 4px;
    color: rgba(26, 26, 26, 0.28);
  }
  .items-empty {
    text-align: center;
    padding: 60px var(--space-2xl);
  }
  .items-empty h3 {
    font-size: 22px;
    font-weight: 900;
    margin: var(--space-md) 0 var(--space-sm);
  }
  .items-empty p {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin: 0;
  }

  .btn-primary,
  .btn-outline,
  .btn-soft {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 12px 24px;
    border-radius: 14px;
    border: 2px solid transparent;
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    transition: all 0.2s ease;
    min-height: 44px;
    white-space: nowrap;
  }
  .btn-primary {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border-color: var(--color-brand-persimmon);
  }
  .btn-primary:hover:not(:disabled) {
    transform: translateY(-1px);
    box-shadow: 0 8px 24px rgba(227, 66, 52, 0.35);
  }
  .btn-primary:disabled {
    opacity: 0.45;
    pointer-events: none;
  }
  .btn-outline {
    background: transparent;
    border-color: var(--color-stroke-sand);
    color: var(--color-text-ink);
  }
  .btn-outline:hover:not(:disabled) {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
    background: rgba(227, 66, 52, 0.04);
  }
  .btn-outline:disabled {
    opacity: 0.45;
    pointer-events: none;
  }
  .btn-soft {
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    border-color: transparent;
  }
  .btn-soft:hover {
    background: var(--color-stroke-sand);
  }
  .btn--sm {
    padding: 8px 16px;
    font-size: var(--text-xs);
    min-height: 36px;
  }

  .modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.6);
    backdrop-filter: blur(12px);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 1000;
    padding: 20px;
  }
  .modal-card {
    width: 100%;
    max-width: 520px;
    box-shadow: 0 32px 80px rgba(0, 0, 0, 0.18);
    padding: var(--space-xl);
  }
  .modal-card--wide {
    max-width: 680px;
    max-height: 90vh;
    overflow-y: auto;
  }
  .modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: var(--space-lg);
  }
  .modal-header h2 {
    margin: 0;
    font-size: var(--text-xl);
    font-weight: 900;
    letter-spacing: -0.5px;
  }
  .modal-close {
    background: var(--color-field-mist);
    border: none;
    width: 40px;
    height: 40px;
    border-radius: 12px;
    font-size: var(--text-lg);
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    font-family: inherit;
    color: var(--color-text-ink);
    transition: all 0.15s;
  }
  .modal-close:hover {
    background: var(--color-error-bg);
    color: var(--color-error-fg);
  }
  .modal-form {
    margin-bottom: var(--space-lg);
  }
  .modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
  }
  .alert-error {
    background: var(--color-error-bg);
    border: 1px solid #fecaca;
    color: var(--color-error-fg);
    padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
  }
  .page-form {
    display: flex;
    flex-direction: column;
    gap: var(--space-lg);
  }
  .form-section {
    padding: var(--space-md) 0;
    border-top: 1px solid rgba(26, 26, 26, 0.06);
  }
  .form-section:first-of-type {
    border-top: none;
    padding-top: 0;
  }
  .form-section-title {
    margin: 0 0 var(--space-sm);
    font-size: var(--text-sm);
    font-weight: 900;
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
  }
  .section-hint {
    display: block;
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
    margin: -4px 0 var(--space-md);
    line-height: 1.4;
  }
  .field {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .field label,
  .fake-label {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }
  .req {
    color: var(--color-brand-persimmon);
  }
  .field input,
  .field select,
  .field textarea {
    background: var(--color-field-mist);
    border: 2px solid transparent;
    padding: 14px 18px;
    border-radius: 16px;
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
    color: var(--color-text-ink);
    outline: none;
    transition:
      border-color 0.15s,
      background 0.15s;
    min-height: 48px;
    width: 100%;
    box-sizing: border-box;
  }
  .field textarea {
    resize: vertical;
    min-height: 80px;
    line-height: 1.5;
  }
  .field input:focus,
  .field select:focus,
  .field textarea:focus {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }
  .field-hint {
    font-size: 11px;
    color: var(--color-text-pebble);
    font-weight: 500;
    line-height: 1.4;
    opacity: 0.85;
  }
  .input-group {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-md);
  }
  .money-wrap {
    position: relative;
    display: flex;
    align-items: center;
  }
  .money-prefix {
    position: absolute;
    left: 16px;
    font-weight: 800;
    color: var(--color-text-pebble);
    pointer-events: none;
  }
  .money-wrap input {
    padding-left: 32px;
  }
  .day-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }
  .day-pill {
    padding: 8px 12px;
    border-radius: 999px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    color: var(--color-text-pebble);
    cursor: pointer;
    transition: all 0.15s;
  }
  .day-pill:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-text-ink);
  }
  .day-pill--on {
    border-color: var(--color-brand-persimmon);
    background: rgba(227, 66, 52, 0.08);
    color: var(--color-brand-persimmon);
  }

  .sk-root {
    padding: var(--space-md) 0;
  }
  .sk {
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-sm);
    animation: sk-shimmer 1.8s ease-in-out infinite;
  }
  .sk-card {
    border-radius: var(--radius-bento-md);
  }
  @keyframes sk-shimmer {
    0%,
    100% {
      opacity: 1;
    }
    50% {
      opacity: 0.4;
    }
  }

  @media (max-width: 768px) {
    .hero {
      padding: var(--space-lg);
      flex-direction: column;
      align-items: flex-start;
    }
    .toolbar-row {
      flex-direction: column;
      align-items: stretch;
    }
    .input-group {
      grid-template-columns: 1fr;
    }
  }
</style>
