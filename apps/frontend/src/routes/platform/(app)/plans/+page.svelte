<script lang="ts">
  import { onMount } from 'svelte';
  import { platformService, type PlatformPlan, type Paginated } from '$lib/services/platform.service';
  import CurrencySelect from '$lib/components/ui/CurrencySelect.svelte';

  let plans = $state<PlatformPlan[]>([]);
  let pagination = $state<{ current: number; last: number; total: number } | null>(null);
  let isActive = $state('');
  let loading = $state(true);
  let error = $state('');

  // Edit drawer
  let editing = $state<PlatformPlan | null>(null);
  let form = $state(defaultForm());
  let saving = $state(false);
  let formError = $state('');

  function defaultForm() {
    return {
      id: 0,
      name: '',
      slug: '',
      price_monthly: 0,
      price_yearly: 0,
      currency: 'USD',
      trial_days: 14,
      max_branches: 1,
      max_users: 5,
      stripe_price_id_monthly: '',
      stripe_price_id_yearly: '',
      is_active: true,
      sort_order: 0,
    };
  }

  async function load(page = 1) {
    loading = true;
    error = '';
    try {
      const res: Paginated<PlatformPlan> = await platformService.listPlans({
        is_active: isActive || undefined,
        page,
      });
      plans = res.data;
      pagination = { current: res.current_page, last: res.last_page, total: res.total };
    } catch (e) {
      error = (e as Error).message;
    } finally {
      loading = false;
    }
  }

  function startNew() {
    editing = {} as PlatformPlan;
    form = defaultForm();
    formError = '';
  }

  function startEdit(p: PlatformPlan) {
    editing = p;
    form = {
      id: p.id,
      name: p.name,
      slug: p.slug,
      price_monthly: Number(p.price_monthly),
      price_yearly: Number(p.price_yearly),
      currency: p.currency,
      trial_days: p.trial_days ?? 0,
      max_branches: p.max_branches ?? 0,
      max_users: p.max_users ?? 0,
      stripe_price_id_monthly: p.stripe_price_id_monthly ?? '',
      stripe_price_id_yearly: p.stripe_price_id_yearly ?? '',
      is_active: p.is_active ?? true,
      sort_order: p.sort_order ?? 0,
    };
    formError = '';
  }

  function cancelEdit() {
    editing = null;
  }

  async function save(e: Event) {
    e.preventDefault();
    if (saving) return;
    saving = true;
    formError = '';

    const payload: Record<string, unknown> = {
      name: form.name,
      slug: form.slug,
      price_monthly: Number(form.price_monthly),
      price_yearly: Number(form.price_yearly),
      currency: form.currency,
      trial_days: Number(form.trial_days),
      max_branches: Number(form.max_branches),
      max_users: Number(form.max_users),
      is_active: form.is_active,
      sort_order: Number(form.sort_order),
    };
    if (form.stripe_price_id_monthly) payload.stripe_price_id_monthly = form.stripe_price_id_monthly;
    if (form.stripe_price_id_yearly)  payload.stripe_price_id_yearly  = form.stripe_price_id_yearly;

    try {
      if (form.id) {
        await platformService.updatePlan(form.id, payload);
      } else {
        await platformService.createPlan(payload);
      }
      editing = null;
      await load(pagination?.current ?? 1);
    } catch (e) {
      formError = (e as Error).message;
    } finally {
      saving = false;
    }
  }

  onMount(() => void load(1));
</script>

<svelte:head><title>Plans | DigiDining Platform</title></svelte:head>

<header class="toolbar">
  <h1>Plans</h1>
  <div class="controls">
    <select bind:value={isActive} onchange={() => void load(1)}>
      <option value="">All statuses</option>
      <option value="1">Active</option>
      <option value="0">Inactive</option>
    </select>
    <button class="primary" onclick={startNew}>+ New plan</button>
  </div>
</header>

{#if loading}
  <p class="muted">Loading…</p>
{:else if error}
  <p class="error">{error}</p>
{:else}
  <table>
    <thead>
      <tr>
        <th>Name</th>
        <th>Slug</th>
        <th class="right">Monthly</th>
        <th class="right">Yearly</th>
        <th>Limits</th>
        <th>Status</th>
        <th class="right">Actions</th>
      </tr>
    </thead>
    <tbody>
      {#each plans as p}
        <tr>
          <td>{p.name}</td>
          <td class="mono">{p.slug}</td>
          <td class="right">{p.currency} {Number(p.price_monthly).toFixed(2)}</td>
          <td class="right">{p.currency} {Number(p.price_yearly).toFixed(2)}</td>
          <td class="muted small">{p.max_branches ?? 0} branches · {p.max_users ?? 0} users</td>
          <td>
            {#if p.is_active}
              <span class="pill green">active</span>
            {:else}
              <span class="pill red">inactive</span>
            {/if}
          </td>
          <td class="right">
            <button onclick={() => startEdit(p)}>Edit</button>
          </td>
        </tr>
      {/each}
      {#if plans.length === 0}
        <tr><td colspan="7" class="muted center">No plans.</td></tr>
      {/if}
    </tbody>
  </table>

  {#if pagination && pagination.last > 1}
    <nav class="pager">
      <button disabled={pagination.current <= 1} onclick={() => void load(pagination!.current - 1)}>← Prev</button>
      <span>Page {pagination.current} of {pagination.last} — {pagination.total} total</span>
      <button disabled={pagination.current >= pagination.last} onclick={() => void load(pagination!.current + 1)}>Next →</button>
    </nav>
  {/if}
{/if}

{#if editing}
  <aside class="drawer">
    <form class="drawer-body" onsubmit={save}>
      <header><h2>{form.id ? 'Edit plan' : 'New plan'}</h2></header>

      <div class="row">
        <label>Name<input bind:value={form.name} required maxlength="120" /></label>
        <label>Slug<input bind:value={form.slug} required pattern="[a-z0-9-]+" maxlength="120" /></label>
      </div>

      <div class="row">
        <label class="currency-label">Currency<CurrencySelect bind:value={form.currency} required /></label>
        <label>Monthly price<input type="number" step="0.01" min="0" bind:value={form.price_monthly} required /></label>
        <label>Yearly price<input type="number" step="0.01" min="0" bind:value={form.price_yearly} required /></label>
      </div>

      <div class="row">
        <label>Trial days<input type="number" min="0" max="365" bind:value={form.trial_days} /></label>
        <label>Max branches<input type="number" min="0" bind:value={form.max_branches} required /></label>
        <label>Max users<input type="number" min="0" bind:value={form.max_users} required /></label>
      </div>

      <div class="row">
        <label>Stripe monthly ID<input bind:value={form.stripe_price_id_monthly} /></label>
        <label>Stripe yearly ID<input bind:value={form.stripe_price_id_yearly} /></label>
      </div>

      <div class="row">
        <label>Sort order<input type="number" bind:value={form.sort_order} /></label>
        <label class="check">
          <input type="checkbox" bind:checked={form.is_active} /> Active
        </label>
      </div>

      {#if formError}<p class="error">{formError}</p>{/if}

      <div class="submit">
        <button type="submit" class="primary" disabled={saving}>
          {saving ? 'Saving…' : form.id ? 'Save changes' : 'Create plan'}
        </button>
        <button type="button" onclick={cancelEdit} disabled={saving}>Cancel</button>
      </div>
    </form>
  </aside>
{/if}

<style>
  .toolbar { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1.2rem; }
  h1 { margin: 0; font-size: 1.5rem; }
  .controls { display: flex; gap: 0.5rem; align-items: center; }

  table { width: 100%; border-collapse: collapse; background: #0f172a; border-radius: 10px; overflow: hidden; border: 1px solid #1e293b; }
  th, td { padding: 0.7rem 1rem; text-align: left; border-bottom: 1px solid #1e293b; font-size: 0.9rem; }
  th { background: #162033; color: #94a3b8; font-weight: 600; letter-spacing: 0.3px; text-transform: uppercase; font-size: 0.75rem; }
  tr:last-child td { border-bottom: none; }
  .right { text-align: right; }
  .center { text-align: center; }
  .mono { font-family: ui-monospace, 'SFMono-Regular', Menlo, monospace; color: #cbd5e1; }

  .muted { color: #94a3b8; }
  .muted.small { font-size: 0.85rem; }
  .error { color: #fecaca; }

  .pill { font-size: 0.75rem; padding: 2px 8px; border-radius: 99px; text-transform: uppercase; letter-spacing: 0.4px; }
  .pill.green { background: #14532d; color: #bbf7d0; }
  .pill.red   { background: #7f1d1d; color: #fecaca; }

  select, input,
  .currency-label :global(select) {
    background: #0b1220; border: 1px solid #334155; color: #e4e7ec;
    padding: 0.45rem 0.7rem; border-radius: 6px; font-size: 0.9rem;
  }
  input:focus, select:focus,
  .currency-label :global(select:focus) {
    outline: none; border-color: #22d3ee;
  }

  button {
    background: #1e293b; color: #e4e7ec; border: 1px solid #334155;
    padding: 0.45rem 0.9rem; border-radius: 6px; cursor: pointer; font-size: 0.9rem;
  }
  button.primary { background: #22d3ee; color: #0b1220; border-color: #22d3ee; font-weight: 600; }
  button:hover:not(:disabled) { filter: brightness(1.1); }
  button:disabled { opacity: 0.4; cursor: not-allowed; }

  .pager { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; color: #94a3b8; font-size: 0.9rem; }

  .drawer {
    position: fixed; top: 0; right: 0; bottom: 0; width: min(520px, 100%);
    background: #0f172a; border-left: 1px solid #1e293b;
    box-shadow: -10px 0 30px rgba(0,0,0,0.5);
    overflow-y: auto; z-index: 20;
  }
  .drawer-body { padding: 1.5rem; display: flex; flex-direction: column; gap: 1rem; color: #e4e7ec; }
  .drawer-body header h2 { margin: 0; font-size: 1.2rem; }
  .row { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 0.6rem; }
  label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.85rem; color: #cbd5e1; }
  label.check { flex-direction: row; align-items: center; gap: 0.4rem; padding-top: 1.4rem; }
  .submit { display: flex; gap: 0.5rem; margin-top: 0.5rem; }
</style>
