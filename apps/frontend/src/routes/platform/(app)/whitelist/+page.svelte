<script lang="ts">
  import { onMount } from 'svelte';
  import {
    platformService,
    type PlatformRegistrationWhitelistEntry,
    type Paginated,
  } from '$lib/services/platform.service';

  type Tab = 'pending' | 'approved' | 'rejected';

  let tab = $state<Tab>('pending');
  let rows = $state<PlatformRegistrationWhitelistEntry[]>([]);
  let pagination = $state<{ current: number; last: number; total: number } | null>(null);
  let loading = $state(true);
  let error = $state('');
  let actionId = $state<string | null>(null);

  async function load(page = 1) {
    loading = true;
    error = '';
    try {
      const res: Paginated<PlatformRegistrationWhitelistEntry> =
        await platformService.listRegistrationWhitelist({
          status: tab,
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

  function setTab(next: Tab) {
    tab = next;
    void load(1);
  }

  async function approve(id: string) {
    actionId = id;
    error = '';
    try {
      await platformService.approveRegistrationWhitelist(id);
      await load(pagination?.current ?? 1);
    } catch (e) {
      error = (e as Error).message;
    } finally {
      actionId = null;
    }
  }

  async function reject(id: string) {
    actionId = id;
    error = '';
    try {
      await platformService.rejectRegistrationWhitelist(id);
      await load(pagination?.current ?? 1);
    } catch (e) {
      error = (e as Error).message;
    } finally {
      actionId = null;
    }
  }

  function fmt(iso: string | null | undefined): string {
    if (!iso) return '—';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
  }

  onMount(() => void load(1));
</script>

<svelte:head><title>Registration whitelist | DigiDining Platform</title></svelte:head>

<h1>Registration whitelist</h1>
<p class="lead">Beta access requests. Approve to email an invite link; reject sends a polite decline.</p>

<div class="tabs">
  <button type="button" class:active={tab === 'pending'} onclick={() => setTab('pending')}>Pending</button>
  <button type="button" class:active={tab === 'approved'} onclick={() => setTab('approved')}>Approved</button>
  <button type="button" class:active={tab === 'rejected'} onclick={() => setTab('rejected')}>Rejected</button>
</div>

{#if loading}
  <p class="muted">Loading…</p>
{:else if error}
  <p class="error">{error}</p>
{:else}
  <table>
    <thead>
      <tr>
        <th>Email</th>
        <th>Role</th>
        <th>Branches</th>
        <th>Pain point</th>
        <th>Status</th>
        <th>Invite / used</th>
        <th>Applied</th>
        <th class="right">Actions</th>
      </tr>
    </thead>
    <tbody>
      {#each rows as r (r.id)}
        <tr>
          <td class="mono small">{r.email}</td>
          <td>{r.job_title}</td>
          <td><span class="pill">{r.branch_band}</span></td>
          <td><span class="pill soft">{r.pain_point}</span></td>
          <td><span class="pill">{r.status}</span></td>
          <td class="small">
            {#if r.used_at}
              Used {fmt(r.used_at)}
            {:else if r.invite_sent_at}
              Sent {fmt(r.invite_sent_at)} · exp {fmt(r.invite_expires_at)}
            {:else}
              —
            {/if}
          </td>
          <td class="small">{fmt(r.created_at)}</td>
          <td class="right actions">
            {#if r.status === 'pending'}
              <button
                type="button"
                class="primary"
                disabled={actionId !== null}
                onclick={() => approve(r.id)}
              >
                {actionId === r.id ? '…' : 'Approve'}
              </button>
              <button
                type="button"
                class="danger"
                disabled={actionId !== null}
                onclick={() => reject(r.id)}
              >
                Reject
              </button>
            {:else if r.status === 'approved' && !r.used_at}
              <button
                type="button"
                class="soft"
                disabled={actionId !== null}
                onclick={() => approve(r.id)}
              >
                {actionId === r.id ? '…' : 'Resend invite'}
              </button>
              <button
                type="button"
                class="danger"
                disabled={actionId !== null}
                onclick={() => reject(r.id)}
              >
                Revoke
              </button>
            {:else}
              —
            {/if}
          </td>
        </tr>
      {/each}
    </tbody>
  </table>

  {#if pagination && pagination.last > 1}
    {@const p = pagination}
    <div class="pager">
      <button type="button" disabled={p.current <= 1} onclick={() => load(p.current - 1)}>
        Prev
      </button>
      <span>Page {p.current} of {p.last}</span>
      <button
        type="button"
        disabled={p.current >= p.last}
        onclick={() => load(p.current + 1)}
      >
        Next
      </button>
    </div>
  {/if}
{/if}

<style>
  .lead {
    color: #9ca3af;
    margin-bottom: 1.25rem;
    max-width: 52rem;
  }
  .tabs {
    display: flex;
    gap: 0.5rem;
    margin-bottom: 1rem;
  }
  .tabs button {
    padding: 0.45rem 0.9rem;
    border-radius: 8px;
    border: 1px solid #374151;
    background: #111827;
    color: #e4e7ec;
    cursor: pointer;
    font-size: 13px;
  }
  .tabs button.active {
    border-color: #e34234;
    color: #fff;
    background: #1f2937;
  }
  .muted {
    color: #9ca3af;
  }
  .error {
    color: #fca5a5;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }
  th,
  td {
    text-align: left;
    padding: 10px 8px;
    border-bottom: 1px solid #1f2937;
  }
  th {
    color: #9ca3af;
    font-weight: 600;
  }
  .mono {
    font-family: ui-monospace, monospace;
  }
  .small {
    font-size: 12px;
    color: #9ca3af;
  }
  .right {
    text-align: right;
  }
  .pill {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 999px;
    background: #1f2937;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .pill.soft {
    background: #0b1220;
    border: 1px solid #374151;
  }
  .actions {
    display: flex;
    gap: 6px;
    justify-content: flex-end;
    flex-wrap: wrap;
  }
  .actions button {
    padding: 4px 10px;
    border-radius: 6px;
    border: 1px solid #374151;
    background: #0b1220;
    color: #e4e7ec;
    cursor: pointer;
    font-size: 12px;
  }
  .actions button.primary {
    border-color: #e34234;
    color: #fff;
  }
  .actions button.danger {
    border-color: #7f1d1d;
    color: #fecaca;
  }
  .actions button.soft {
    border-color: #4b5563;
  }
  .actions button:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }
  .pager {
    display: flex;
    align-items: center;
    gap: 1rem;
    margin-top: 1rem;
    color: #9ca3af;
  }
  .pager button {
    padding: 6px 12px;
    border-radius: 6px;
    border: 1px solid #374151;
    background: #111827;
    color: #e4e7ec;
    cursor: pointer;
  }
  .pager button:disabled {
    opacity: 0.4;
    cursor: not-allowed;
  }
</style>
