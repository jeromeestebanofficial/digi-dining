<script lang="ts">
  import { onMount } from 'svelte';
  import { platformService, type PlatformTenant, type Paginated } from '$lib/services/platform.service';

  let tenants = $state<PlatformTenant[]>([]);
  let pagination = $state<{ current: number; last: number; total: number } | null>(null);
  let q = $state('');
  let isActive = $state('');
  let loading = $state(true);
  let error = $state('');

  let searchTimer: ReturnType<typeof setTimeout> | null = null;

  async function load(page = 1) {
    loading = true;
    error = '';
    try {
      const res: Paginated<PlatformTenant> = await platformService.listTenants({
        q: q || undefined,
        is_active: isActive || undefined,
        page,
      });
      tenants = res.data;
      pagination = { current: res.current_page, last: res.last_page, total: res.total };
    } catch (e) {
      error = (e as Error).message;
    } finally {
      loading = false;
    }
  }

  function onSearch() {
    if (searchTimer) clearTimeout(searchTimer);
    searchTimer = setTimeout(() => void load(1), 250);
  }

  async function toggleActive(t: PlatformTenant) {
    try {
      const res = t.is_active
        ? await platformService.deactivateTenant(t.id)
        : await platformService.activateTenant(t.id);
      const idx = tenants.findIndex((x) => x.id === t.id);
      if (idx >= 0) tenants[idx] = res.tenant;
    } catch (e) {
      alert((e as Error).message);
    }
  }

  onMount(() => void load(1));
</script>

<svelte:head><title>Tenants | DigiDining Platform</title></svelte:head>

<header class="toolbar">
  <h1>Tenants</h1>

  <div class="controls">
    <input type="search" placeholder="Search name, slug, subdomain, email" bind:value={q} oninput={onSearch} />
    <select bind:value={isActive} onchange={() => void load(1)}>
      <option value="">All statuses</option>
      <option value="1">Active</option>
      <option value="0">Inactive</option>
    </select>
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
        <th>Subdomain</th>
        <th>Email</th>
        <th>Country</th>
        <th>Branches</th>
        <th>Status</th>
        <th class="right">Actions</th>
      </tr>
    </thead>
    <tbody>
      {#each tenants as t}
        <tr>
          <td><a href={`/platform/tenants/${t.id}`}>{t.name}</a></td>
          <td class="mono">{t.subdomain}</td>
          <td>{t.email}</td>
          <td>{t.country}</td>
          <td>{t.branches_count ?? 0}</td>
          <td>
            {#if t.is_active}
              <span class="pill green">active</span>
            {:else}
              <span class="pill red">inactive</span>
            {/if}
          </td>
          <td class="right">
            <button onclick={() => toggleActive(t)}>
              {t.is_active ? 'Deactivate' : 'Activate'}
            </button>
          </td>
        </tr>
      {/each}
      {#if tenants.length === 0}
        <tr><td colspan="7" class="muted center">No tenants found.</td></tr>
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

<style>
  .toolbar { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1.2rem; }
  h1 { margin: 0; font-size: 1.5rem; }
  .controls { display: flex; gap: 0.5rem; }
  input, select {
    background: #0f172a; border: 1px solid #334155; color: #e4e7ec;
    padding: 0.45rem 0.75rem; border-radius: 6px; font-size: 0.9rem;
  }
  input:focus, select:focus { outline: none; border-color: #22d3ee; }

  table { width: 100%; border-collapse: collapse; background: #0f172a; border-radius: 10px; overflow: hidden; border: 1px solid #1e293b; }
  th, td { padding: 0.7rem 1rem; text-align: left; border-bottom: 1px solid #1e293b; font-size: 0.9rem; }
  th { background: #162033; color: #94a3b8; font-weight: 600; letter-spacing: 0.3px; text-transform: uppercase; font-size: 0.75rem; }
  tr:last-child td { border-bottom: none; }
  td a { color: #22d3ee; text-decoration: none; }
  td a:hover { text-decoration: underline; }
  .mono { font-family: ui-monospace, 'SFMono-Regular', Menlo, monospace; color: #cbd5e1; }
  .right { text-align: right; }
  .center { text-align: center; }
  .muted { color: #64748b; }
  .error { color: #fecaca; }
  .pill { font-size: 0.75rem; padding: 2px 8px; border-radius: 99px; text-transform: uppercase; letter-spacing: 0.4px; }
  .pill.green { background: #14532d; color: #bbf7d0; }
  .pill.red { background: #7f1d1d; color: #fecaca; }

  button {
    background: #1e293b; color: #e4e7ec; border: 1px solid #334155;
    padding: 0.35rem 0.75rem; border-radius: 6px; cursor: pointer; font-size: 0.85rem;
  }
  button:hover:not(:disabled) { background: #293548; }
  button:disabled { opacity: 0.4; cursor: not-allowed; }

  .pager { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; color: #94a3b8; font-size: 0.9rem; }
</style>
