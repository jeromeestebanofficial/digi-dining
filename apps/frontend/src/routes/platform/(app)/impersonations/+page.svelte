<script lang="ts">
  import { onMount } from 'svelte';
  import {
    platformService,
    type ImpersonationLogRecord,
    type Paginated,
  } from '$lib/services/platform.service';

  let logs = $state<ImpersonationLogRecord[]>([]);
  let pagination = $state<{ current: number; last: number; total: number } | null>(null);
  let activeFilter = $state(''); // '', '1', '0'
  let tenantId = $state('');
  let adminId = $state('');
  let loading = $state(true);
  let error = $state('');

  // Start form
  let targetUserId = $state('');
  let reason = $state('');
  let startError = $state('');
  let startResult = $state<{ logId: string; expiresAt: string; token: string } | null>(null);
  let starting = $state(false);

  async function load(page = 1) {
    loading = true;
    error = '';
    try {
      const res: Paginated<ImpersonationLogRecord> = await platformService.listImpersonations({
        active: activeFilter || undefined,
        tenant_id: tenantId || undefined,
        admin_id: adminId || undefined,
        page,
      });
      logs = res.data;
      pagination = { current: res.current_page, last: res.last_page, total: res.total };
    } catch (e) {
      error = (e as Error).message;
    } finally {
      loading = false;
    }
  }

  async function startImpersonation(e: Event) {
    e.preventDefault();
    if (starting) return;
    if (!targetUserId || !reason.trim()) {
      startError = 'Target user ID and reason required.';
      return;
    }
    starting = true;
    startError = '';
    startResult = null;
    try {
      const res = await platformService.startImpersonation(Number(targetUserId), reason.trim());
      startResult = { logId: res.log.id, expiresAt: res.expires_at, token: res.token };
      targetUserId = '';
      reason = '';
      await load(1);
    } catch (err) {
      startError = (err as Error).message;
    } finally {
      starting = false;
    }
  }

  async function endSession(log: ImpersonationLogRecord) {
    if (!confirm(`End impersonation session ${log.id}?`)) return;
    try {
      const res = await platformService.endImpersonation(log.id);
      const idx = logs.findIndex((l) => l.id === log.id);
      if (idx >= 0) logs[idx] = res.log;
    } catch (e) {
      alert((e as Error).message);
    }
  }

  async function copyToken() {
    if (!startResult?.token) return;
    try {
      await navigator.clipboard.writeText(startResult.token);
      alert('Token copied to clipboard.');
    } catch {
      prompt('Copy token:', startResult.token);
    }
  }

  function fmtDate(iso: string | null): string {
    if (!iso) return '—';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
  }

  onMount(() => void load(1));
</script>

<svelte:head><title>Impersonation | DigiDining Platform</title></svelte:head>

<h1>Impersonation</h1>

<section class="panel">
  <h2>Start new session</h2>
  <p class="muted small">
    Issues a 2-hour token on the target user. Does <strong>not</strong> switch your own session —
    use the token with a compatible client (or hand off via a sandbox) and end the session when done.
  </p>

  <form class="form" onsubmit={startImpersonation}>
    <div class="row">
      <label>
        Target user ID
        <input type="number" min="1" bind:value={targetUserId} required />
      </label>
      <label class="grow">
        Reason (3–500 chars — audited)
        <input type="text" bind:value={reason} required minlength="3" maxlength="500" />
      </label>
      <button type="submit" disabled={starting}>
        {starting ? 'Starting…' : 'Start'}
      </button>
    </div>
    {#if startError}<p class="error">{startError}</p>{/if}
    {#if startResult}
      <div class="success">
        <div><strong>Session started.</strong> Log #{startResult.logId}</div>
        <div class="small">Expires: {fmtDate(startResult.expiresAt)}</div>
        <div class="token-row">
          <code>{startResult.token.slice(0, 24)}…</code>
          <button type="button" onclick={copyToken}>Copy token</button>
        </div>
      </div>
    {/if}
  </form>
</section>

<section class="panel">
  <header class="toolbar">
    <h2>All sessions</h2>
    <div class="filters">
      <select bind:value={activeFilter} onchange={() => void load(1)}>
        <option value="">All</option>
        <option value="1">Active only</option>
        <option value="0">Ended only</option>
      </select>
      <input type="text" placeholder="Tenant ID" bind:value={tenantId} onchange={() => void load(1)} />
      <input type="text" placeholder="Admin ID"  bind:value={adminId}  onchange={() => void load(1)} />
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
          <th>Started</th>
          <th>Admin</th>
          <th>Tenant</th>
          <th>Target user</th>
          <th>Reason</th>
          <th>Ended</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        {#each logs as log}
          <tr class:active={!log.ended_at}>
            <td>{fmtDate(log.started_at)}</td>
            <td>{log.admin?.email ?? log.admin_id}</td>
            <td>{log.tenant?.name ?? log.tenant_id}</td>
            <td>
              {#if log.target_user}
                {log.target_user.email} <span class="muted small">#{log.target_user.id}</span>
              {:else}
                #{log.target_user_id}
              {/if}
            </td>
            <td class="reason" title={log.reason ?? ''}>{log.reason ?? '—'}</td>
            <td>{fmtDate(log.ended_at)}</td>
            <td class="right">
              {#if !log.ended_at}
                <button onclick={() => endSession(log)}>End</button>
              {:else}
                <span class="muted small">closed</span>
              {/if}
            </td>
          </tr>
        {/each}
        {#if logs.length === 0}
          <tr><td colspan="7" class="muted center">No impersonation sessions.</td></tr>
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
</section>

<style>
  h1 { margin: 0 0 1.2rem; font-size: 1.5rem; }

  .panel { background: #0f172a; border: 1px solid #1e293b; border-radius: 10px; padding: 1.2rem 1.4rem; margin-bottom: 1.4rem; }
  .panel h2 { margin: 0 0 0.8rem; font-size: 1.05rem; color: #e4e7ec; }

  .toolbar { display: flex; justify-content: space-between; align-items: center; gap: 1rem; margin-bottom: 0.9rem; }
  .filters { display: flex; gap: 0.5rem; }

  .form { display: flex; flex-direction: column; gap: 0.8rem; }
  .row { display: flex; gap: 0.6rem; align-items: flex-end; flex-wrap: wrap; }
  .row .grow { flex: 1; min-width: 240px; }
  label { display: flex; flex-direction: column; gap: 0.25rem; color: #cbd5e1; font-size: 0.85rem; }

  input, select {
    background: #0b1220; border: 1px solid #334155; color: #e4e7ec;
    padding: 0.45rem 0.7rem; border-radius: 6px; font-size: 0.9rem;
  }
  input:focus, select:focus { outline: none; border-color: #22d3ee; }

  button {
    background: #1e293b; color: #e4e7ec; border: 1px solid #334155;
    padding: 0.45rem 0.9rem; border-radius: 6px; cursor: pointer; font-size: 0.9rem;
  }
  button[type="submit"] { background: #22d3ee; color: #0b1220; border-color: #22d3ee; font-weight: 600; }
  button:hover:not(:disabled) { filter: brightness(1.1); }
  button:disabled { opacity: 0.4; cursor: not-allowed; }

  table { width: 100%; border-collapse: collapse; background: #0b1220; border-radius: 8px; overflow: hidden; border: 1px solid #1e293b; }
  th, td { padding: 0.65rem 0.9rem; text-align: left; border-bottom: 1px solid #1e293b; font-size: 0.85rem; }
  th { background: #162033; color: #94a3b8; font-weight: 600; letter-spacing: 0.3px; text-transform: uppercase; font-size: 0.7rem; }
  tr:last-child td { border-bottom: none; }
  tr.active { background: #0a2033; }
  .reason { max-width: 240px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .right { text-align: right; }
  .center { text-align: center; }

  .muted { color: #94a3b8; }
  .muted.small { font-size: 0.8rem; }
  .error { color: #fecaca; }

  .success {
    margin-top: 0.5rem;
    background: #064e3b; color: #bbf7d0;
    padding: 0.7rem 0.9rem; border-radius: 6px; font-size: 0.9rem;
    display: flex; flex-direction: column; gap: 0.35rem;
  }
  .success .small { font-size: 0.8rem; color: #d1fae5; }
  .token-row { display: flex; gap: 0.5rem; align-items: center; }
  .token-row code { background: #022c22; padding: 0.25rem 0.5rem; border-radius: 4px; }

  .pager { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; color: #94a3b8; font-size: 0.9rem; }
</style>
