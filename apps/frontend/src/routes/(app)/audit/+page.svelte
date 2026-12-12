<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { currentUser } from '$lib/stores/auth.store';
  import {
    auditService,
    normalizeAuditFilters,
    type AuditEntry,
    type AuditFilters,
  } from '$lib/services/audit.service';

  let rows: AuditEntry[] = [];
  let loading = true;
  let error = '';
  let exporting = false;

  let selected: AuditEntry | null = null;

  let page = 1;
  let lastPage = 1;
  let total = 0;
  let perPage = 30;

  let event: '' | 'view' | 'create' | 'update' | 'delete' = '';
  let actorQuery = '';
  let action = '';
  let actorId = '';
  let resourceType = '';
  let resourceId = '';
  let branchId = '';
  let from = '';
  let to = '';

  $: isOwner = $currentUser?.role === 'owner';
  $: startItem = total === 0 ? 0 : (page - 1) * perPage + 1;
  $: endItem = Math.min(page * perPage, total);
  $: visiblePageNumbers = getVisiblePages(page, lastPage);

  function currentFilters(nextPage = page): AuditFilters {
    return normalizeAuditFilters({
      page: nextPage,
      per_page: perPage,
      event,
      actor_q: actorQuery,
      action,
      actor_id: actorId,
      resource_type: resourceType,
      resource_id: resourceId,
      branch_id: branchId,
      from: from || undefined,
      to: to || undefined,
    });
  }

  async function load(nextPage = page) {
    if (!isOwner) return;
    loading = true;
    error = '';
    try {
      const res = await auditService.list(currentFilters(nextPage));
      rows = res.data;
      page = res.current_page;
      lastPage = res.last_page;
      total = res.total;
    } catch (e: unknown) {
      error = e instanceof Error ? e.message : 'Failed to load audit logs.';
    } finally {
      loading = false;
    }
  }

  function resetFilters() {
    event = '';
    actorQuery = '';
    action = '';
    actorId = '';
    resourceType = '';
    resourceId = '';
    branchId = '';
    from = '';
    to = '';
    perPage = 30;
    void load(1);
  }

  async function downloadCsv() {
    exporting = true;
    try {
      await auditService.exportCsv(currentFilters(1));
    } catch (e: unknown) {
      error = e instanceof Error ? e.message : 'Failed to download CSV.';
    } finally {
      exporting = false;
    }
  }

  function fmtDate(iso: string): string {
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
  }

  function eventLabel(actionName: string): 'View' | 'Create' | 'Update' | 'Delete' | 'Other' {
    const prefix = actionName.split('.')[0];
    if (prefix === 'view') return 'View';
    if (prefix === 'create') return 'Create';
    if (prefix === 'update') return 'Update';
    if (prefix === 'delete') return 'Delete';
    return 'Other';
  }

  function getVisiblePages(current: number, max: number): number[] {
    if (max <= 7) return Array.from({ length: max }, (_, i) => i + 1);
    const pages = new Set<number>([1, max, current, current - 1, current + 1]);
    if (current <= 3) pages.add(2).add(3).add(4);
    if (current >= max - 2) pages.add(max - 1).add(max - 2).add(max - 3);
    return [...pages].filter((p) => p >= 1 && p <= max).sort((a, b) => a - b);
  }

  onMount(() => {
    if (isOwner) {
      void load(1);
    }
  });
</script>

<svelte:head>
  <title>Audit Log | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <div class="audit-page">
      <header class="audit-header">
        <div>
          <span class="kicker">Owner Tools</span>
          <h1>Audit Log</h1>
          <p class="sub">Track staff and manager actions across all branches.</p>
        </div>
        {#if isOwner}
          <button class="btn-primary" type="button" on:click={downloadCsv} disabled={exporting || loading}>
            {exporting ? 'Exporting...' : 'Download CSV'}
          </button>
        {/if}
      </header>

      {#if !isOwner}
        <div class="alert error">Only owners can access the audit log.</div>
      {:else}
        <form class="filters" on:submit|preventDefault={() => load(1)}>
          <div class="filters-main">
            <label>
              Activity type
              <select bind:value={event}>
                <option value="">All</option>
                <option value="view">View</option>
                <option value="create">Create</option>
                <option value="update">Update</option>
                <option value="delete">Delete</option>
              </select>
              <small>Choose what kind of action happened.</small>
            </label>
            <label>
              Staff name or email
              <input bind:value={actorQuery} placeholder="e.g. Sarah, sarah@..." />
              <small>Search by staff name, email, or user ID.</small>
            </label>
            <label>
              Module / resource
              <input bind:value={resourceType} placeholder="e.g. orders, menu, inventory" />
              <small>Filter by area of the system.</small>
            </label>
            <label>
              Branch ID
              <input bind:value={branchId} placeholder="Branch UUID" />
              <small>Optional branch filter.</small>
            </label>
          </div>

          <div class="filters-time">
            <label>
              From
              <input type="datetime-local" bind:value={from} />
            </label>
            <label>
              To
              <input type="datetime-local" bind:value={to} />
            </label>
            <label>
              Rows per page
              <select bind:value={perPage}>
                <option value={15}>15</option>
                <option value={30}>30</option>
                <option value={50}>50</option>
                <option value={100}>100</option>
              </select>
              <small>More rows can load slower on weak devices.</small>
            </label>
          </div>

          <details class="advanced-filters">
            <summary>Advanced filters</summary>
            <div class="advanced-grid">
              <label>
                Action starts with
                <input bind:value={action} placeholder="e.g. update.orders_index" />
              </label>
              <label>
                Actor ID
                <input bind:value={actorId} placeholder="Exact user UUID" />
              </label>
              <label>
                Resource ID
                <input bind:value={resourceId} placeholder="Exact record UUID" />
              </label>
            </div>
          </details>
          <div class="filter-actions">
            <button type="submit" class="btn-primary">Apply</button>
            <button type="button" class="btn-secondary" on:click={resetFilters}>Reset</button>
          </div>
        </form>

        {#if error}
          <div class="alert error">{error}</div>
        {/if}

        {#if loading}
          <div class="loading">Loading audit logs...</div>
        {:else}
          <div class="result-meta">
            <span>Showing {startItem}-{endItem} of {total}</span>
            <span>Page {page} of {lastPage}</span>
          </div>

          <div class="table-wrap">
            <table class="table-recipes">
              <thead>
                <tr>
                  <th>Time</th>
                  <th>Event</th>
                  <th>Actor</th>
                  <th>Role</th>
                  <th>Action</th>
                  <th>Resource</th>
                  <th>Branch</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                {#each rows as row (row.id)}
                  <tr>
                    <td>{fmtDate(row.created_at)}</td>
                    <td>
                      <span class="event-pill event-{eventLabel(row.action).toLowerCase()}">
                        {eventLabel(row.action)}
                      </span>
                    </td>
                    <td>
                      <div class="actor">{row.actor_name ?? 'Unknown'}</div>
                      <div class="muted">{row.actor_email ?? row.actor_id ?? '—'}</div>
                    </td>
                    <td>{row.actor_role ?? '—'}</td>
                    <td class="mono">{row.action}</td>
                    <td class="mono">{row.resource_type}{row.resource_id ? `/${row.resource_id}` : ''}</td>
                    <td class="mono">{(row.metadata?.branch_id as string | undefined) ?? '—'}</td>
                    <td class="right">
                      <button type="button" class="btn-link" on:click={() => (selected = row)}>View</button>
                    </td>
                  </tr>
                {:else}
                  <tr><td class="empty" colspan="8">No audit records found.</td></tr>
                {/each}
              </tbody>
            </table>
          </div>

          <div class="mobile-list">
            {#each rows as row (row.id)}
              <article class="mobile-card">
                <div class="mobile-card-top">
                  <span class="event-pill event-{eventLabel(row.action).toLowerCase()}">{eventLabel(row.action)}</span>
                  <span class="mobile-time">{fmtDate(row.created_at)}</span>
                </div>
                <div class="mobile-main">
                  <strong>{row.actor_name ?? 'Unknown'}</strong>
                  <span>{row.actor_email ?? row.actor_id ?? '—'}</span>
                </div>
                <div class="mobile-grid mono">
                  <span>Action: {row.action}</span>
                  <span>Resource: {row.resource_type}{row.resource_id ? `/${row.resource_id}` : ''}</span>
                  <span>Role: {row.actor_role ?? '—'}</span>
                  <span>Branch: {(row.metadata?.branch_id as string | undefined) ?? '—'}</span>
                </div>
                <button type="button" class="btn-link mobile-view" on:click={() => (selected = row)}>View details</button>
              </article>
            {:else}
              <div class="empty">No audit records found.</div>
            {/each}
          </div>

          {#if lastPage > 1}
            <nav class="pager">
              <div class="pager-edge">
                <button type="button" class="btn-secondary" disabled={page <= 1} on:click={() => load(1)}>First</button>
                <button type="button" class="btn-secondary" disabled={page <= 1} on:click={() => load(page - 1)}>Prev</button>
              </div>
              <div class="pager-pages">
                {#each visiblePageNumbers as p}
                  <button
                    type="button"
                    class="pager-page"
                    class:pager-page-active={p === page}
                    on:click={() => load(p)}
                    disabled={p === page}
                  >
                    {p}
                  </button>
                {/each}
              </div>
              <div class="pager-edge pager-edge-right">
                <button type="button" class="btn-secondary" disabled={page >= lastPage} on:click={() => load(page + 1)}>Next</button>
                <button type="button" class="btn-secondary" disabled={page >= lastPage} on:click={() => load(lastPage)}>Last</button>
              </div>
            </nav>
          {/if}
        {/if}
      {/if}
    </div>
  </div>
</div>

{#if selected}
  <div
    class="modal-overlay"
    role="button"
    tabindex="0"
    aria-label="Close details modal"
  >
    <div class="modal">
      <div class="modal-head">
        <h2>{selected.action}</h2>
        <button type="button" class="btn-secondary" on:click={() => (selected = null)}>Close</button>
      </div>
      <div class="meta">
        <div><strong>Time:</strong> {fmtDate(selected.created_at)}</div>
        <div><strong>Actor:</strong> {selected.actor_name ?? selected.actor_id ?? '—'} ({selected.actor_role ?? '—'})</div>
        <div><strong>Resource:</strong> {selected.resource_type} / {selected.resource_id ?? '—'}</div>
      </div>
      {#if selected.before}
        <h3>Before</h3>
        <pre>{JSON.stringify(selected.before, null, 2)}</pre>
      {/if}
      {#if selected.after}
        <h3>After</h3>
        <pre>{JSON.stringify(selected.after, null, 2)}</pre>
      {/if}
      {#if selected.metadata}
        <h3>Metadata</h3>
        <pre>{JSON.stringify(selected.metadata, null, 2)}</pre>
      {/if}
    </div>
  </div>
{/if}

<style>
  .audit-page { max-width: 1180px; }
  .audit-header { display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; margin-bottom: 16px; }
  h1 { margin: 4px 0 0; font-size: clamp(1.6rem, 1.3rem + 1.2vw, 2.1rem); }
  .sub { margin: 8px 0 0; color: rgba(26, 26, 26, 0.6); }
  .filters {
    display: grid;
    gap: 12px;
    margin-bottom: 14px;
    border: 1px solid rgba(26, 26, 26, 0.08);
    border-radius: 12px;
    padding: 12px;
    background: rgba(26, 26, 26, 0.015);
  }
  .filters-main {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 10px;
  }
  .filters-time {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 10px;
    align-items: end;
  }
  .filters label { display: grid; gap: 6px; font-size: 12px; font-weight: 700; color: rgba(26, 26, 26, 0.6); }
  .filters small { font-weight: 600; font-size: 11px; color: rgba(26, 26, 26, 0.5); }
  input, select { min-height: 42px; border: 1px solid rgba(26, 26, 26, 0.14); border-radius: 10px; padding: 0 12px; font-family: inherit; font-size: 14px; }
  .filter-actions { display: flex; gap: 8px; align-items: end; }
  .advanced-filters { grid-column: 1 / -1; border: 1px dashed rgba(26, 26, 26, 0.2); border-radius: 10px; padding: 8px 10px; background: rgba(26, 26, 26, 0.015); }
  .advanced-filters summary { cursor: pointer; font-size: 12px; font-weight: 800; color: rgba(26, 26, 26, 0.75); }
  .advanced-grid { margin-top: 8px; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; }
  .btn-primary, .btn-secondary { min-height: 42px; border-radius: 10px; font-family: inherit; padding: 0 14px; font-weight: 700; cursor: pointer; border: none; }
  .btn-primary { background: var(--color-brand-persimmon); color: var(--color-text-inverse); }
  .btn-secondary { background: rgba(26, 26, 26, 0.08); color: var(--color-text-ink); }
  .btn-link { border: none; background: none; color: var(--color-brand-persimmon); font-weight: 700; cursor: pointer; }
  .btn-primary:disabled, .btn-secondary:disabled { opacity: 0.5; cursor: not-allowed; }
  .result-meta { display: flex; justify-content: space-between; gap: 10px; margin: 0 0 10px; color: rgba(26, 26, 26, 0.6); font-size: 12px; font-weight: 700; }
  .table-wrap { overflow: auto; border: 1px solid rgba(26, 26, 26, 0.08); border-radius: 14px; background: #fff; }
  .mobile-list { display: none; }
  table { width: 100%; border-collapse: collapse; }
  th, td { padding: 10px 12px; border-bottom: 1px solid rgba(26, 26, 26, 0.06); vertical-align: top; font-size: 13px; }
  th { font-size: 11px; letter-spacing: 0.05em; text-transform: uppercase; color: rgba(26, 26, 26, 0.45); }
  .event-pill { display: inline-flex; align-items: center; border-radius: 999px; padding: 3px 8px; font-size: 10px; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; }
  .event-view { background: #e0f2fe; color: #0369a1; }
  .event-create { background: #dcfce7; color: #166534; }
  .event-update { background: #ede9fe; color: #5b21b6; }
  .event-delete { background: #fee2e2; color: #991b1b; }
  .event-other { background: #e5e7eb; color: #374151; }
  .actor { font-weight: 700; }
  .muted { color: rgba(26, 26, 26, 0.55); font-size: 12px; }
  .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
  .right { text-align: right; }
  .empty { text-align: center; color: rgba(26, 26, 26, 0.5); padding: 22px; }
  .loading { padding: 16px; color: rgba(26, 26, 26, 0.6); font-weight: 700; }
  .alert { border-radius: 10px; padding: 10px 12px; margin-bottom: 10px; }
  .alert.error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
  .pager { display: flex; align-items: center; justify-content: space-between; margin-top: 12px; }
  .pager-edge { display: flex; align-items: center; gap: 6px; }
  .pager-edge-right { justify-content: flex-end; }
  .pager-pages { display: flex; gap: 6px; align-items: center; overflow-x: auto; }
  .pager-page { min-width: 34px; height: 34px; border: 1px solid rgba(26, 26, 26, 0.14); border-radius: 8px; background: #fff; font-weight: 700; font-family: inherit; cursor: pointer; }
  .pager-page-active { background: var(--color-brand-persimmon); border-color: var(--color-brand-persimmon); color: #fff; }
  .modal-overlay { position: fixed; inset: 0; z-index: 1000; background: rgba(0, 0, 0, 0.45); padding: 16px; display: flex; justify-content: center; align-items: center; }
  .modal { width: min(760px, 100%); max-height: 88vh; overflow: auto; background: #fff; border-radius: 14px; padding: 14px; }
  .modal-head { display: flex; justify-content: space-between; gap: 8px; align-items: center; margin-bottom: 8px; }
  .meta { display: grid; gap: 4px; font-size: 13px; margin-bottom: 10px; }
  h3 { margin: 10px 0 6px; font-size: 12px; text-transform: uppercase; letter-spacing: 0.05em; color: rgba(26, 26, 26, 0.6); }
  pre { margin: 0; background: rgba(26, 26, 26, 0.04); border: 1px solid rgba(26, 26, 26, 0.1); border-radius: 8px; padding: 10px; white-space: pre-wrap; font-size: 12px; }
  @media (max-width: 720px) {
    .audit-header { flex-direction: column; }
    .audit-header .btn-primary { width: 100%; }
    .filters-main,
    .filters-time { grid-template-columns: 1fr; }
    .filter-actions { width: 100%; display: grid; grid-template-columns: 1fr 1fr; }
    .result-meta { flex-direction: column; }
    .table-wrap { display: none; }
    .mobile-list { display: grid; gap: 10px; }
    .mobile-card { border: 1px solid rgba(26, 26, 26, 0.1); background: #fff; border-radius: 12px; padding: 10px; }
    .mobile-card-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 8px; }
    .mobile-time { font-size: 11px; color: rgba(26, 26, 26, 0.6); }
    .mobile-main { display: grid; gap: 2px; margin-bottom: 8px; }
    .mobile-main strong { font-size: 14px; }
    .mobile-main span { font-size: 12px; color: rgba(26, 26, 26, 0.6); overflow-wrap: anywhere; }
    .mobile-grid { display: grid; gap: 4px; font-size: 12px; color: rgba(26, 26, 26, 0.75); margin-bottom: 8px; overflow-wrap: anywhere; }
    .mobile-view { padding: 0; font-size: 12px; justify-self: start; }
    .pager { gap: 8px; }
    .pager-edge { display: contents; }
    .pager .btn-secondary { min-width: 72px; }
  }
</style>

