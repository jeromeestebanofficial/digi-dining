<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { onMount } from 'svelte';
  import { unitService } from '$lib/services/unit.service';
  import type { StandardUnit, UnitsResponse } from '$lib/services/unit.service';
  import type { UnitConversion } from '$lib/types';

  let isLoading = true;
  let saving = false;
  let toast: { msg: string; type: 'success' | 'error' } | null = null;

  let standardUnits: StandardUnit[] = [];
  let conversions: UnitConversion[] = [];
  let activeGroup = 'all';

  let showCreateModal = false;
  let form = { from_unit: '', to_unit: '', factor: '' };
  let errors: Record<string, string> = {};

  $: groups = ['all', ...new Set(standardUnits.map(u => u.group))];
  $: filteredUnits = activeGroup === 'all'
    ? standardUnits
    : standardUnits.filter(u => u.group === activeGroup);

  onMount(() => { loadAll(); });

  async function loadAll() {
    try {
      const res = await unitService.getAll();
      standardUnits = res.data?.units ?? [];
      conversions = res.data?.conversions ?? [];
    } catch (e: any) {
      console.error('Units load error:', e);
      showToast('Failed to load units', 'error');
    } finally {
      isLoading = false;
    }
  }

  function showToast(msg: string, type: 'success' | 'error' = 'success') {
    toast = { msg, type };
    setTimeout(() => (toast = null), 3000);
  }

  function validate(): boolean {
    errors = {};
    if (!form.from_unit) errors.from_unit = 'Required';
    if (!form.to_unit) errors.to_unit = 'Required';
    if (!form.factor || Number(form.factor) <= 0) errors.factor = 'Must be > 0';
    if (form.from_unit && form.to_unit && form.from_unit === form.to_unit) errors.to_unit = 'Must differ from source';
    return Object.keys(errors).length === 0;
  }

  async function createConversion() {
    if (!validate()) return;
    saving = true;
    try {
      await unitService.createConversion({
        from_unit: form.from_unit,
        to_unit: form.to_unit,
        factor: Number(form.factor),
      });
      showToast('Unit conversion created!');
      showCreateModal = false;
      form = { from_unit: '', to_unit: '', factor: '' };
      await loadAll();
    } catch {
      showToast('Failed to create conversion', 'error');
    } finally {
      saving = false;
    }
  }

  async function deleteConversion(id: string) {
    try {
      await unitService.delete(id);
      showToast('Conversion deleted');
      await loadAll();
    } catch {
      showToast('Failed to delete conversion', 'error');
    }
  }
</script>

{#if toast}
  <div class="dd-toast {toast.type}" in:fly={{ y: 20, duration: 300 }} out:fade>
    {toast.msg}
  </div>
{/if}

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to catalog" on:click={() => goto('/inventory/catalog')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="page-scroll-area">
    <div class="page-canvas">

      <section class="page-hero bento-item" in:fly={{ y: 20, duration: 500 }}>
        <div>
          <span class="kicker">Inventory Setup</span>
          <h1 class="hero-title">Units & Conversions</h1>
          <p class="hero-sub">Standard measurement units and custom conversions for your ingredients.</p>
        </div>
        <div class="hero-actions">
          <button class="btn-primary" on:click={() => (showCreateModal = true)}>+ Add Conversion</button>
        </div>
      </section>

      <!-- Group filter chips -->
      <div class="group-chips" in:fly={{ y: 10, duration: 400, delay: 100 }}>
        {#each groups as g}
          <button
            class="group-chip"
            class:active={activeGroup === g}
            on:click={() => (activeGroup = g)}
          >{g === 'all' ? 'All Units' : g.charAt(0).toUpperCase() + g.slice(1)}</button>
        {/each}
      </div>

      {#if isLoading}
        <div class="loading-state bento-item">Loading units...</div>
      {:else}
        <!-- Standard Units Table -->
        <section class="bento-item" in:fly={{ y: 20, duration: 500, delay: 150 }}>
          <div class="card-title"><h3>Standard Units ({filteredUnits.length})</h3></div>
          <div class="table-wrap">
            <table class="table-recipes">
              <thead>
                <tr>
                  <th>Name</th>
                  <th>Symbol</th>
                  <th>Group</th>
                </tr>
              </thead>
              <tbody>
                {#each filteredUnits as unit}
                  <tr>
                    <td class="fw-bold">{unit.name}</td>
                    <td><span class="unit-badge">{unit.symbol}</span></td>
                    <td class="text-muted">{unit.group}</td>
                  </tr>
                {:else}
                  <tr><td colspan="3" class="empty-row">No units in this group</td></tr>
                {/each}
              </tbody>
            </table>
          </div>
        </section>

        <!-- Custom Conversions Table -->
        <section class="bento-item" in:fly={{ y: 20, duration: 500, delay: 250 }}>
          <div class="card-title-row">
            <h3>Custom Conversions ({conversions.length})</h3>
          </div>
          {#if conversions.length === 0}
            <div class="empty-state">
              <p>No custom conversions yet.</p>
              <p class="hint">Add a conversion to define how units relate (e.g., 1 bag = 10 kg).</p>
            </div>
          {:else}
            <div class="table-wrap">
              <table class="table-recipes">
                <thead>
                  <tr>
                    <th>From</th>
                    <th>To</th>
                    <th>Factor</th>
                    <th>Scope</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {#each conversions as conv}
                    <tr>
                      <td><span class="unit-badge">{conv.from_unit}</span></td>
                      <td><span class="unit-badge">{conv.to_unit}</span></td>
                      <td class="fw-bold">{conv.factor}</td>
                      <td class="text-muted">{conv.is_global ? 'Global' : 'Tenant'}</td>
                      <td>
                        <button class="btn-icon-danger" on:click={() => deleteConversion(conv.id)} title="Delete">
                          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg>
                        </button>
                      </td>
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          {/if}
        </section>
      {/if}
    </div>
  </main>
</div>

<!-- Create Conversion Modal -->
{#if showCreateModal}
  <div
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    tabindex="-1"
    transition:fade={{ duration: 200 }}
  >
    <div class="modal-card" in:fly={{ y: 30, duration: 300 }}>
      <div class="modal-header">
        <h2>Add Unit Conversion</h2>
        <button class="modal-close" on:click={() => (showCreateModal = false)}>&times;</button>
      </div>
      <div class="modal-body">
        <p class="section-hint">Define how one unit converts to another (e.g., 1 bag = 10 kg means factor = 10).</p>
        <div class="page-form">
          <div class="field">
            <label for="from_unit">From Unit <span class="req">*</span></label>
            <select id="from_unit" bind:value={form.from_unit} class:error={errors.from_unit}>
              <option value="">Select unit...</option>
              {#each standardUnits as u}
                <option value={u.symbol}>{u.name} ({u.symbol})</option>
              {/each}
            </select>
            {#if errors.from_unit}<span class="err-msg">{errors.from_unit}</span>{/if}
          </div>

          <div class="field">
            <label for="to_unit">To Unit <span class="req">*</span></label>
            <select id="to_unit" bind:value={form.to_unit} class:error={errors.to_unit}>
              <option value="">Select unit...</option>
              {#each standardUnits as u}
                <option value={u.symbol}>{u.name} ({u.symbol})</option>
              {/each}
            </select>
            {#if errors.to_unit}<span class="err-msg">{errors.to_unit}</span>{/if}
          </div>

          <div class="field">
            <label for="factor">Factor <span class="req">*</span></label>
            <input id="factor" type="number" step="any" min="0.000001" bind:value={form.factor} placeholder="e.g. 1000" class:error={errors.factor} />
            {#if form.from_unit && form.to_unit && form.factor}
              <span class="conversion-preview">1 {form.from_unit} = {form.factor} {form.to_unit}</span>
            {/if}
            {#if errors.factor}<span class="err-msg">{errors.factor}</span>{/if}
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button class="btn-soft" on:click={() => (showCreateModal = false)}>Cancel</button>
        <button class="btn-primary" on:click={createConversion} disabled={saving}>
          {saving ? 'Creating...' : 'Create Conversion'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  .page-canvas { display: flex; flex-direction: column; gap: 20px; max-width: 1200px; margin: 0 auto; }

  .page-hero { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 20px; background: var(--color-nav-slate); color: var(--color-text-inverse); border: none; }
  .hero-title { font-size: 34px; font-weight: 900; margin: var(--space-sm) 0; letter-spacing: -1px; color: var(--color-text-inverse); }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.55; font-weight: 600; }
  .hero-actions { display: flex; gap: 10px; flex-shrink: 0; }

  .group-chips { display: flex; gap: 8px; flex-wrap: wrap; }
  .group-chip { padding: 8px 16px; border-radius: 12px; border: 2px solid var(--color-stroke-sand); background: transparent; font-family: inherit; font-size: var(--text-xs); font-weight: 800; cursor: pointer; color: var(--color-text-pebble); transition: 0.15s; text-transform: capitalize; }
  .group-chip.active { background: var(--color-nav-slate); color: var(--color-text-inverse); border-color: var(--color-nav-slate); }

  .card-title h3 { font-size: var(--text-base); font-weight: 800; margin: 0; }
  .card-title-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-sm); }
  .card-title-row h3 { font-size: var(--text-base); font-weight: 800; margin: 0; }

  .table-wrap { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: var(--text-xs); font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; color: var(--color-text-pebble); padding: 10px 14px; border-bottom: 2px solid var(--color-stroke-sand); }
  td { padding: 12px 14px; font-size: var(--text-sm); font-weight: 600; border-bottom: 1px solid var(--color-stroke-sand); }
  .fw-bold { font-weight: 800; }
  .text-muted { color: var(--color-text-pebble); text-transform: capitalize; }
  .empty-row { text-align: center; color: var(--color-text-pebble); padding: 24px 14px; }

  .unit-badge { display: inline-block; background: var(--color-field-mist); padding: 4px 10px; border-radius: 8px; font-size: var(--text-xs); font-weight: 800; }

  .empty-state { background: var(--color-field-mist); border-radius: 14px; padding: 28px; text-align: center; }
  .empty-state p { font-size: var(--text-sm); font-weight: 700; margin: 0 0 4px; }
  .empty-state .hint { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; }

  .loading-state { text-align: center; padding: 40px; font-size: var(--text-sm); font-weight: 700; color: var(--color-text-pebble); }

  .btn-icon-danger { width: 32px; height: 32px; border-radius: 8px; border: none; background: transparent; cursor: pointer; display: flex; align-items: center; justify-content: center; color: var(--color-text-pebble); transition: 0.15s; }
  .btn-icon-danger:hover { background: var(--color-brand-persimmon); color: var(--color-text-inverse); }

  .section-hint { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0 0 var(--space-md); }
  .req { color: var(--color-brand-persimmon); }
  .err-msg { font-size: var(--text-xs); color: var(--color-brand-persimmon); font-weight: 700; }
  input.error, select.error { border-color: var(--color-brand-persimmon) !important; }

  .conversion-preview { display: block; font-size: var(--text-xs); font-weight: 700; color: var(--color-nav-slate); margin-top: 4px; }

  /* Modal */
  .modal-overlay { position: fixed; inset: 0; z-index: 1000; background: rgba(0,0,0,0.5); display: flex; align-items: center; justify-content: center; padding: 20px; }
  .modal-card { background: var(--color-surface-pure); border-radius: var(--radius-bento-md); width: 100%; max-width: 500px; overflow: hidden; box-shadow: 0 20px 60px rgba(0,0,0,0.2); }
  .modal-header { display: flex; justify-content: space-between; align-items: center; padding: 20px 24px; border-bottom: 1px solid var(--color-stroke-sand); }
  .modal-header h2 { font-size: var(--text-lg); font-weight: 900; margin: 0; }
  .modal-close { background: none; border: none; font-size: 24px; cursor: pointer; color: var(--color-text-pebble); padding: 0; line-height: 1; }
  .modal-body { padding: 24px; }
  .modal-footer { display: flex; justify-content: flex-end; gap: 10px; padding: 16px 24px; border-top: 1px solid var(--color-stroke-sand); }

  .dd-toast { position: fixed; bottom: 30px; right: 30px; z-index: 2000; background: var(--color-nav-slate); color: var(--color-text-inverse); padding: 14px 20px; border-radius: 14px; font-size: var(--text-sm); font-weight: 700; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
  .dd-toast.error { background: var(--color-brand-persimmon); }

  @media (max-width: 900px) {
    .page-hero { flex-direction: column; align-items: flex-start; }
  }
</style>
