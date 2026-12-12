<script lang="ts">
  import { onMount } from 'svelte';
  import { platformService, type PlatformAuditEntry, type Paginated } from '$lib/services/platform.service';

  let entries = $state<PlatformAuditEntry[]>([]);
  let pagination = $state<{ current: number; last: number; total: number } | null>(null);

  let actorType = $state('');
  let action = $state('');
  let resourceType = $state('');
  let resourceId = $state('');
  let tenantId = $state('');
  let from = $state('');
  let to = $state('');

  let loading = $state(true);
  let error = $state('');
  let selected = $state<PlatformAuditEntry | null>(null);

  async function load(page = 1) {
    loading = true;
    error = '';
    try {
      const res: Paginated<PlatformAuditEntry> = await platformService.listAudit({
        actor_type: actorType || undefined,
        action: action || undefined,
        resource_type: resourceType || undefined,
        resource_id: resourceId || undefined,
        tenant_id: tenantId || undefined,
        from: from || undefined,
        to: to || undefined,
        page,
      });
      entries = res.data;
      pagination = { current: res.current_page, last: res.last_page, total: res.total };
    } catch (e) {
      error = (e as Error).message;
    } finally {
      loading = false;
    }
  }

  function reset() {
    actorType = '';
    action = '';
    resourceType = '';
    resourceId = '';
    tenantId = '';
    from = '';
    to = '';
    void load(1);
  }

  function fmt(iso: string): string {
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
  }

  function short(v: string | null): string {
    if (!v) return '—';
    return v.length > 16 ? v.slice(0, 16) + '…' : v;
  }

  onMount(() => void load(1));
</script>

<svelte:head><title>Audit Log | DigiDining Platform</title></svelte:head>

<h1>Audit Log</h1>

<section class="panel">
  <form class="filters" onsubmit={(e) => { e.preventDefault(); void load(1); }}>
    <label>Actor type
      <select bind:value={actorType}>
        <option value="">any</option>
        <option value="admin">admin</option>
        <option value="user">user</option>
        <option value="system">system</option>
      </select>
    </label>
    <label>Action prefix
      <input type="text" bind:value={action} placeholder="platform.tenant" />
    </label>
    <label>Resource type
      <input type="text" bind:value={resourceType} placeholder="tenants" />
    </label>
    <label>Resource ID
      <input type="text" bind:value={resourceId} />
    </label>
    <label>Tenant ID
      <input type="text" bind:value={tenantId} />
    </label>
    <label>From
      <input type="datetime-local" bind:value={from} />
    </label>
    <label>To
      <input type="datetime-local" bind:value={to} />
    </label>
    <div class="btns">
      <button type="submit" class="primary">Apply</button>
      <button type="button" onclick={reset}>Reset</button>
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
        <th>Time</th>
        <th>Actor</th>
        <th>Action</th>
        <th>Resource</th>
        <th>Tenant</th>
        <th>IP</th>
        <th class="right">Details</th>
      </tr>
    </thead>
    <tbody>
      {#each entries as e}
        <tr>
          <td>{fmt(e.created_at)}</td>
          <td>
            <span class="pill" class:admin={e.actor_type === 'admin'} class:user={e.actor_type === 'user'}>
              {e.actor_type}
            </span>
            <span class="mono muted small">{short(e.actor_id)}</span>
          </td>
          <td class="mono">{e.action}</td>
          <td class="mono small">{e.resource_type}{e.resource_id ? `/${short(e.resource_id)}` : ''}</td>
          <td class="mono small">{short(e.tenant_id)}</td>
          <td class="mono small">{e.ip_address ?? '—'}</td>
          <td class="right">
            {#if e.before || e.after || e.metadata}
              <button onclick={() => (selected = e)}>View</button>
            {:else}
              <span class="muted small">—</span>
            {/if}
          </td>
        </tr>
      {/each}
      {#if entries.length === 0}
        <tr><td colspan="7" class="muted center">No audit entries.</td></tr>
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

{#if selected}
  <aside class="drawer">
    <div class="drawer-body">
      <header>
        <h2>{selected.action}</h2>
        <button onclick={() => (selected = null)}>Close</button>
      </header>
      <div class="meta">
        <div><span>Time:</span> {fmt(selected.created_at)}</div>
        <div><span>Actor:</span> {selected.actor_type} · <code>{selected.actor_id ?? '—'}</code></div>
        <div><span>Resource:</span> {selected.resource_type} · <code>{selected.resource_id ?? '—'}</code></div>
        {#if selected.tenant_id}<div><span>Tenant:</span> <code>{selected.tenant_id}</code></div>{/if}
        <div><span>IP / UA:</span> {selected.ip_address ?? '—'} · {selected.user_agent ?? '—'}</div>
      </div>

      {#if selected.before}
        <section>
          <h3>Before</h3>
          <pre>{JSON.stringify(selected.before, null, 2)}</pre>
        </section>
      {/if}
      {#if selected.after}
        <section>
          <h3>After</h3>
          <pre>{JSON.stringify(selected.after, null, 2)}</pre>
        </section>
      {/if}
      {#if selected.metadata}
        <section>
          <h3>Metadata</h3>
          <pre>{JSON.stringify(selected.metadata, null, 2)}</pre>
        </section>
      {/if}
    </div>
  </aside>
{/if}

<style>
  h1 { margin: 0 0 1.2rem; font-size: 1.5rem; }

  .panel { background: #0f172a; border: 1px solid #1e293b; border-radius: 10px; padding: 1rem 1.2rem; margin-bottom: 1.2rem; }

  .filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.7rem; align-items: end; }
  .filters label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.8rem; color: #cbd5e1; }
  .filters .btns { display: flex; gap: 0.4rem; align-items: end; }

  input, select {
    background: #0b1220; border: 1px solid #334155; color: #e4e7ec;
    padding: 0.4rem 0.6rem; border-radius: 6px; font-size: 0.85rem;
  }
  input:focus, select:focus { outline: none; border-color: #22d3ee; }

  button {
    background: #1e293b; color: #e4e7ec; border: 1px solid #334155;
    padding: 0.4rem 0.8rem; border-radius: 6px; cursor: pointer; font-size: 0.85rem;
  }
  button.primary { background: #22d3ee; color: #0b1220; border-color: #22d3ee; font-weight: 600; }
  button:hover:not(:disabled) { filter: brightness(1.1); }
  button:disabled { opacity: 0.4; cursor: not-allowed; }

  table { width: 100%; border-collapse: collapse; background: #0f172a; border-radius: 10px; overflow: hidden; border: 1px solid #1e293b; }
  th, td { padding: 0.6rem 0.9rem; text-align: left; border-bottom: 1px solid #1e293b; font-size: 0.85rem; }
  th { background: #162033; color: #94a3b8; font-weight: 600; letter-spacing: 0.3px; text-transform: uppercase; font-size: 0.7rem; }
  tr:last-child td { border-bottom: none; }
  .right { text-align: right; }
  .center { text-align: center; }
  .mono { font-family: ui-monospace, 'SFMono-Regular', Menlo, monospace; color: #cbd5e1; }
  .muted { color: #94a3b8; }
  .small { font-size: 0.8rem; }
  .error { color: #fecaca; }

  .pill { font-size: 0.7rem; padding: 2px 6px; border-radius: 99px; text-transform: uppercase; letter-spacing: 0.4px; margin-right: 0.4rem; background: #334155; color: #e4e7ec; }
  .pill.admin { background: #5b21b6; color: #ede9fe; }
  .pill.user  { background: #1e3a8a; color: #dbeafe; }

  .pager { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; color: #94a3b8; font-size: 0.9rem; }

  .drawer {
    position: fixed; top: 0; right: 0; bottom: 0; width: min(560px, 100%);
    background: #0f172a; border-left: 1px solid #1e293b;
    box-shadow: -10px 0 30px rgba(0,0,0,0.5);
    overflow-y: auto; z-index: 20;
  }
  .drawer-body { padding: 1.5rem; color: #e4e7ec; display: flex; flex-direction: column; gap: 1rem; }
  .drawer-body header { display: flex; justify-content: space-between; align-items: center; }
  .drawer-body h2 { margin: 0; font-size: 1.1rem; font-family: ui-monospace, 'SFMono-Regular', Menlo, monospace; }
  .drawer-body h3 { margin: 0 0 0.35rem; font-size: 0.8rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.4px; }
  .meta { display: flex; flex-direction: column; gap: 0.3rem; font-size: 0.85rem; color: #cbd5e1; }
  .meta span { color: #94a3b8; margin-right: 0.3rem; }
  .meta code { background: #0b1220; padding: 1px 5px; border-radius: 3px; font-family: ui-monospace, Menlo, monospace; }
  pre {
    background: #0b1220; border: 1px solid #1e293b; border-radius: 6px;
    padding: 0.7rem; font-size: 0.78rem; color: #e4e7ec;
    max-height: 240px; overflow: auto; margin: 0;
  }
</style>
