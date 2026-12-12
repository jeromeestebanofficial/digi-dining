<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import {
    platformService,
    type PlatformFeedbackReport,
    type Paginated,
  } from '$lib/services/platform.service';

  let tenantFilter = $state('');
  let rows = $state<PlatformFeedbackReport[]>([]);
  let pagination = $state<{ current: number; last: number; total: number } | null>(null);
  let loading = $state(true);
  let error = $state('');

  async function load(page = 1) {
    loading = true;
    error = '';
    try {
      const res: Paginated<PlatformFeedbackReport> = await platformService.listFeedbackReports({
        tenant_id: tenantFilter.trim() || undefined,
        page,
        per_page: 25,
      });
      rows = res.data;
      pagination = { current: res.current_page, last: res.last_page, total: res.total };
    } catch (e) {
      error = (e as Error).message;
      rows = [];
      pagination = null;
    } finally {
      loading = false;
    }
  }

  function fmt(iso: string): string {
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
  }

  function shortTenant(t: PlatformFeedbackReport): string {
    return t.tenant?.name ?? t.tenant_id.slice(0, 8) + '…';
  }

  onMount(() => void load(1));
</script>

<svelte:head><title>Feedback reports | DigiDining Platform</title></svelte:head>

<h1>Feedback reports</h1>
<p class="lead">In-app bug reports and feedback from tenant staff (cross-tenant).</p>

<section class="panel">
  <form
    class="filters"
    onsubmit={(e) => {
      e.preventDefault();
      void load(1);
    }}
  >
    <label>
      Tenant ID
      <input type="text" bind:value={tenantFilter} placeholder="filter by tenant UUID" />
    </label>
    <div class="btns">
      <button type="submit" class="primary">Apply</button>
      <button type="button" onclick={() => { tenantFilter = ''; void load(1); }}>Reset</button>
    </div>
  </form>
</section>

{#if loading}
  <p class="muted">Loading…</p>
{:else if error}
  <p class="error">{error}</p>
{:else}
  <table>
    <thead>
      <tr>
        <th>When</th>
        <th>Tenant</th>
        <th>Type</th>
        <th>Severity</th>
        <th>Status</th>
        <th>Preview</th>
        <th class="right">Open</th>
      </tr>
    </thead>
    <tbody>
      {#each rows as r (r.id)}
        <tr class="row-link" onclick={() => goto(`/platform/feedback-reports/${r.id}`)}>
          <td>{fmt(r.created_at)}</td>
          <td class="mono small" title={r.tenant_id}>{shortTenant(r)}</td>
          <td><span class="pill">{r.type}</span></td>
          <td>{r.severity ?? '—'}</td>
          <td><span class="pill soft">{r.status}</span></td>
          <td class="clip">{r.description.slice(0, 96)}{r.description.length > 96 ? '…' : ''}</td>
          <td class="right">
            <button
              type="button"
              onclick={(e) => {
                e.stopPropagation();
                goto(`/platform/feedback-reports/${r.id}`);
              }}>View</button
            >
          </td>
        </tr>
      {/each}
      {#if rows.length === 0}
        <tr><td colspan="7" class="muted center">No reports.</td></tr>
      {/if}
    </tbody>
  </table>

  {#if pagination && pagination.last > 1}
    <nav class="pager">
      <button disabled={pagination.current <= 1} onclick={() => void load(pagination!.current - 1)}>← Prev</button>
      <span>Page {pagination.current} of {pagination.last} — {pagination.total} total</span>
      <button disabled={pagination.current >= pagination.last} onclick={() => void load(pagination!.current + 1)}
        >Next →</button
      >
    </nav>
  {/if}
{/if}

<style>
  h1 {
    margin: 0 0 0.35rem;
    font-size: 1.5rem;
  }
  .lead {
    margin: 0 0 1.2rem;
    color: #94a3b8;
    font-size: 0.9rem;
  }

  .panel {
    background: #0f172a;
    border: 1px solid #1e293b;
    border-radius: 10px;
    padding: 1rem 1.2rem;
    margin-bottom: 1.2rem;
  }

  .filters {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 0.7rem;
    align-items: end;
  }
  .filters label {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    font-size: 0.8rem;
    color: #cbd5e1;
  }
  .filters .btns {
    display: flex;
    gap: 0.4rem;
    align-items: end;
  }

  input {
    background: #0b1220;
    border: 1px solid #334155;
    color: #e4e7ec;
    padding: 0.4rem 0.6rem;
    border-radius: 6px;
    font-size: 0.85rem;
  }
  input:focus {
    outline: none;
    border-color: #22d3ee;
  }

  button {
    background: #1e293b;
    color: #e4e7ec;
    border: 1px solid #334155;
    padding: 0.4rem 0.8rem;
    border-radius: 6px;
    cursor: pointer;
    font-size: 0.85rem;
  }
  button.primary {
    background: #22d3ee;
    color: #0b1220;
    border-color: #22d3ee;
    font-weight: 600;
  }
  button:hover:not(:disabled) {
    filter: brightness(1.1);
  }
  button:disabled {
    opacity: 0.4;
    cursor: not-allowed;
  }

  table {
    width: 100%;
    border-collapse: collapse;
    background: #0f172a;
    border-radius: 10px;
    overflow: hidden;
    border: 1px solid #1e293b;
  }
  th,
  td {
    padding: 0.6rem 0.9rem;
    text-align: left;
    border-bottom: 1px solid #1e293b;
    font-size: 0.85rem;
  }
  th {
    background: #162033;
    color: #94a3b8;
    font-weight: 600;
    letter-spacing: 0.3px;
    text-transform: uppercase;
    font-size: 0.7rem;
  }
  tr:last-child td {
    border-bottom: none;
  }
  .row-link {
    cursor: pointer;
  }
  .row-link:hover {
    background: rgba(34, 211, 238, 0.06);
  }
  .right {
    text-align: right;
  }
  .center {
    text-align: center;
  }
  .mono {
    font-family: ui-monospace, 'SFMono-Regular', Menlo, monospace;
    color: #cbd5e1;
  }
  .muted {
    color: #94a3b8;
  }
  .small {
    font-size: 0.8rem;
  }
  .error {
    color: #fecaca;
  }

  .pill {
    font-size: 0.7rem;
    padding: 2px 6px;
    border-radius: 99px;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    background: #334155;
    color: #e4e7ec;
  }
  .pill.soft {
    background: #1e293b;
    text-transform: none;
  }

  .clip {
    max-width: 320px;
    color: #cbd5e1;
  }

  .pager {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 1rem;
    color: #94a3b8;
    font-size: 0.9rem;
  }
</style>
