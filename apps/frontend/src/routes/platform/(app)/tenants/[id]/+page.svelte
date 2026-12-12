<script lang="ts">
  import { onMount } from 'svelte';
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import {
    platformService,
    type PlatformTenant,
    type PlatformSubscription,
    type PlatformTenantUser,
  } from '$lib/services/platform.service';

  const tenantId = $derived($page.params.id ?? '');

  let tenant = $state<PlatformTenant | null>(null);
  let subscription = $state<PlatformSubscription | null>(null);
  let loading = $state(true);
  let error = $state('');

  // Override form state
  let status = $state('');
  let planId = $state<string>('');
  let currentPeriodEnd = $state('');
  let gracePeriodEndsAt = $state('');
  let trialEndsAt = $state('');
  let cancelAtPeriodEnd = $state<string>('');
  let reason = $state('');
  let saving = $state(false);
  let saveError = $state('');
  let saveNote = $state('');

  // Users list
  let users = $state<PlatformTenantUser[]>([]);
  let usersLoading = $state(false);
  let usersError = $state('');
  let userSearch = $state('');
  let userActiveFilter = $state('');
  let usersPagination = $state<{ current: number; last: number; total: number } | null>(null);
  let userSearchTimer: ReturnType<typeof setTimeout> | null = null;

  async function loadAll() {
    loading = true;
    error = '';
    try {
      const [t, s] = await Promise.all([
        platformService.showTenant(tenantId),
        platformService.showSubscription(tenantId),
      ]);
      tenant = t.tenant;
      subscription = s.subscription;
      hydrateForm();
      void loadUsers(1);
    } catch (e) {
      error = (e as Error).message;
    } finally {
      loading = false;
    }
  }

  async function loadUsers(page = 1) {
    if (!tenantId) return;
    usersLoading = true;
    usersError = '';
    try {
      const res = await platformService.listTenantUsers(tenantId, {
        q: userSearch || undefined,
        is_active: userActiveFilter || undefined,
        page,
      });
      users = res.data;
      usersPagination = { current: res.current_page, last: res.last_page, total: res.total };
    } catch (e) {
      usersError = (e as Error).message;
    } finally {
      usersLoading = false;
    }
  }

  function onUserSearch() {
    if (userSearchTimer) clearTimeout(userSearchTimer);
    userSearchTimer = setTimeout(() => void loadUsers(1), 250);
  }

  async function toggleUserBlock(u: PlatformTenantUser) {
    const verb = u.is_active ? 'block' : 'unblock';
    const reason = prompt(`Reason for ${verb} (3–500 chars — audited):`);
    if (!reason || reason.trim().length < 3) return;
    try {
      const res = u.is_active
        ? await platformService.blockTenantUser(tenantId, u.id, reason.trim())
        : await platformService.unblockTenantUser(tenantId, u.id, reason.trim());
      const idx = users.findIndex((x) => x.id === u.id);
      if (idx >= 0) users[idx] = res.user;
      if (u.is_active && 'tokens_revoked' in res) {
        alert(`User blocked. ${res.tokens_revoked} token(s) revoked.`);
      }
    } catch (e) {
      alert((e as Error).message);
    }
  }

  function hydrateForm() {
    status = subscription?.status ?? '';
    planId = subscription?.plan_id != null ? String(subscription.plan_id) : '';
    currentPeriodEnd = toDateInput(subscription?.current_period_end);
    gracePeriodEndsAt = toDateInput(subscription?.grace_period_ends_at);
    trialEndsAt = toDateInput(subscription?.trial_ends_at);
    cancelAtPeriodEnd =
      subscription?.cancel_at_period_end == null
        ? ''
        : subscription.cancel_at_period_end
          ? '1'
          : '0';
    reason = '';
    saveError = '';
    saveNote = '';
  }

  function toDateInput(iso: string | null | undefined): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
  }

  async function toggleActive() {
    if (!tenant) return;
    try {
      const res = tenant.is_active
        ? await platformService.deactivateTenant(tenant.id)
        : await platformService.activateTenant(tenant.id);
      tenant = res.tenant;
    } catch (e) {
      alert((e as Error).message);
    }
  }

  async function submitOverride(e: Event) {
    e.preventDefault();
    if (saving) return;
    if (!reason.trim()) {
      saveError = 'Reason is required.';
      return;
    }
    saving = true;
    saveError = '';
    saveNote = '';

    const payload: Record<string, unknown> = { reason: reason.trim() };
    if (status !== '' && status !== subscription?.status) payload.status = status;
    if (planId !== '' && Number(planId) !== subscription?.plan_id) payload.plan_id = Number(planId);
    if (currentPeriodEnd !== '') payload.current_period_end = new Date(currentPeriodEnd).toISOString();
    if (gracePeriodEndsAt !== '') payload.grace_period_ends_at = new Date(gracePeriodEndsAt).toISOString();
    if (trialEndsAt !== '') payload.trial_ends_at = new Date(trialEndsAt).toISOString();
    if (cancelAtPeriodEnd !== '') payload.cancel_at_period_end = cancelAtPeriodEnd === '1';

    try {
      const res = await platformService.overrideSubscription(tenantId, payload);
      subscription = res.subscription;
      hydrateForm();
      saveNote = res.note ?? 'Saved.';
    } catch (e) {
      saveError = (e as Error).message;
    } finally {
      saving = false;
    }
  }

  async function impersonateFirstOwner() {
    const r = prompt('Reason for impersonation (3-500 chars):');
    if (!r) return;
    try {
      // Find a tenant user via showTenant — we don't have a user list endpoint;
      // prompt for user id instead.
      const uid = prompt('Target user ID (numeric):');
      if (!uid) return;
      const res = await platformService.startImpersonation(Number(uid), r);
      // Save target token? We don't swap session — just log issued; redirect to impersonation list.
      alert(
        `Impersonation started (log ${res.log.id}).\nToken issued on target user; ends in 2h.\nGo to /platform/impersonations to end.`,
      );
      await goto('/platform/impersonations');
    } catch (e) {
      alert((e as Error).message);
    }
  }

  onMount(() => void loadAll());
</script>

<svelte:head><title>Tenant | DigiDining Platform</title></svelte:head>

<nav class="crumbs">
  <a href="/platform/tenants">← Tenants</a>
</nav>

{#if loading}
  <p class="muted">Loading…</p>
{:else if error}
  <p class="error">{error}</p>
{:else if tenant}
  <header class="head">
    <div>
      <h1>{tenant.name}</h1>
      <div class="sub">
        <span class="mono">{tenant.subdomain}</span>
        · {tenant.email}
        · {tenant.country}
        · created {new Date(tenant.created_at).toLocaleDateString()}
      </div>
    </div>
    <div class="actions">
      {#if tenant.is_active}
        <span class="pill green">active</span>
      {:else}
        <span class="pill red">inactive</span>
      {/if}
      <button onclick={toggleActive}>
        {tenant.is_active ? 'Deactivate' : 'Activate'}
      </button>
      <button onclick={impersonateFirstOwner}>Impersonate user…</button>
    </div>
  </header>

  <section class="stats">
    <div class="stat">
      <div class="label">Branches</div>
      <div class="value">{tenant.branches_count ?? 0}</div>
    </div>
    <div class="stat">
      <div class="label">Users</div>
      <div class="value">{tenant.users_count ?? 0}</div>
    </div>
    <div class="stat">
      <div class="label">Subscription</div>
      <div class="value small">
        {#if subscription}
          {subscription.plan?.name ?? `plan ${subscription.plan_id}`} · {subscription.status}
        {:else}
          —
        {/if}
      </div>
    </div>
  </section>

  <section class="panel">
    <h2>Subscription override</h2>
    {#if !subscription}
      <p class="muted">This tenant has no subscription yet.</p>
    {:else}
      {#if subscription.manually_overridden}
        <p class="muted small">
          Manually overridden.
          {#if subscription.override_note}Last reason: <em>{subscription.override_note}</em>{/if}
        </p>
      {/if}

      <form class="form" onsubmit={submitOverride}>
        <div class="row">
          <label>
            Status
            <select bind:value={status}>
              <option value="trialing">trialing</option>
              <option value="active">active</option>
              <option value="past_due">past_due</option>
              <option value="canceled">canceled</option>
              <option value="paused">paused</option>
              <option value="incomplete">incomplete</option>
            </select>
          </label>

          <label>
            Plan ID
            <input type="number" min="1" bind:value={planId} placeholder="e.g. 2" />
          </label>

          <label>
            Cancel at period end
            <select bind:value={cancelAtPeriodEnd}>
              <option value="">(no change)</option>
              <option value="1">yes</option>
              <option value="0">no</option>
            </select>
          </label>
        </div>

        <div class="row">
          <label>
            Current period end
            <input type="datetime-local" bind:value={currentPeriodEnd} />
          </label>

          <label>
            Grace period ends at
            <input type="datetime-local" bind:value={gracePeriodEndsAt} />
          </label>

          <label>
            Trial ends at
            <input type="datetime-local" bind:value={trialEndsAt} />
          </label>
        </div>

        <label>
          Reason (required — audited)
          <textarea rows="2" bind:value={reason} required minlength="3" maxlength="500"></textarea>
        </label>

        {#if saveError}<p class="error">{saveError}</p>{/if}
        {#if saveNote}<p class="muted small">{saveNote}</p>{/if}

        <div class="submit">
          <button type="submit" disabled={saving}>
            {saving ? 'Saving…' : 'Apply override'}
          </button>
          <button type="button" onclick={hydrateForm} disabled={saving}>Reset</button>
        </div>
      </form>
    {/if}
  </section>

  <section class="panel">
    <header class="users-head">
      <h2>Users</h2>
      <div class="filters">
        <input
          type="search"
          placeholder="Search name or email"
          bind:value={userSearch}
          oninput={onUserSearch}
        />
        <select bind:value={userActiveFilter} onchange={() => void loadUsers(1)}>
          <option value="">All</option>
          <option value="1">Active</option>
          <option value="0">Blocked</option>
        </select>
      </div>
    </header>

    {#if usersLoading}
      <p class="muted">Loading users…</p>
    {:else if usersError}
      <p class="error">{usersError}</p>
    {:else}
      <table>
        <thead>
          <tr>
            <th>Name</th>
            <th>Email</th>
            <th>Role</th>
            <th>Branch</th>
            <th>Last login</th>
            <th>Status</th>
            <th class="right">Actions</th>
          </tr>
        </thead>
        <tbody>
          {#each users as u}
            <tr>
              <td>{u.name}</td>
              <td class="mono">{u.email}</td>
              <td>{u.role?.name ?? '—'}</td>
              <td>{u.branch?.name ?? '—'}</td>
              <td>{u.last_login_at ? new Date(u.last_login_at).toLocaleString() : '—'}</td>
              <td>
                {#if u.is_active}
                  <span class="pill green">active</span>
                {:else}
                  <span class="pill red">blocked</span>
                {/if}
              </td>
              <td class="right">
                <button onclick={() => toggleUserBlock(u)}>
                  {u.is_active ? 'Block' : 'Unblock'}
                </button>
              </td>
            </tr>
          {/each}
          {#if users.length === 0}
            <tr><td colspan="7" class="muted center">No users found.</td></tr>
          {/if}
        </tbody>
      </table>

      {#if usersPagination && usersPagination.last > 1}
        <nav class="pager">
          <button
            disabled={usersPagination.current <= 1}
            onclick={() => void loadUsers(usersPagination!.current - 1)}
          >← Prev</button>
          <span>Page {usersPagination.current} of {usersPagination.last} — {usersPagination.total} total</span>
          <button
            disabled={usersPagination.current >= usersPagination.last}
            onclick={() => void loadUsers(usersPagination!.current + 1)}
          >Next →</button>
        </nav>
      {/if}
    {/if}
  </section>
{/if}

<style>
  .crumbs { margin-bottom: 1rem; }
  .crumbs a { color: #22d3ee; text-decoration: none; font-size: 0.9rem; }
  .crumbs a:hover { text-decoration: underline; }

  .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; margin-bottom: 1.4rem; }
  h1 { margin: 0; font-size: 1.5rem; }
  .sub { margin-top: 0.4rem; color: #94a3b8; font-size: 0.9rem; }
  .mono { font-family: ui-monospace, 'SFMono-Regular', Menlo, monospace; }
  .actions { display: flex; gap: 0.5rem; align-items: center; flex-shrink: 0; }

  .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
  .stat { background: #0f172a; border: 1px solid #1e293b; border-radius: 10px; padding: 0.9rem 1.1rem; }
  .stat .label { color: #94a3b8; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.6px; }
  .stat .value { font-size: 1.6rem; font-weight: 700; color: #fff; margin-top: 0.25rem; }
  .stat .value.small { font-size: 1rem; font-weight: 500; }

  .panel { background: #0f172a; border: 1px solid #1e293b; border-radius: 10px; padding: 1.2rem 1.4rem; }
  .panel h2 { margin: 0 0 1rem; font-size: 1.1rem; color: #e4e7ec; }

  .form { display: flex; flex-direction: column; gap: 1rem; }
  .row { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0.8rem; }
  label { display: flex; flex-direction: column; gap: 0.3rem; color: #cbd5e1; font-size: 0.85rem; }
  input, select, textarea {
    background: #0b1220; border: 1px solid #334155; color: #e4e7ec;
    padding: 0.5rem 0.7rem; border-radius: 6px; font-size: 0.9rem; font-family: inherit;
  }
  input:focus, select:focus, textarea:focus { outline: none; border-color: #22d3ee; }
  textarea { resize: vertical; }

  .submit { display: flex; gap: 0.5rem; margin-top: 0.4rem; }
  button {
    background: #1e293b; color: #e4e7ec; border: 1px solid #334155;
    padding: 0.45rem 0.9rem; border-radius: 6px; cursor: pointer; font-size: 0.9rem;
  }
  button[type="submit"] { background: #22d3ee; color: #0b1220; border-color: #22d3ee; font-weight: 600; }
  button:hover:not(:disabled) { filter: brightness(1.1); }
  button:disabled { opacity: 0.4; cursor: not-allowed; }

  .pill { font-size: 0.75rem; padding: 2px 8px; border-radius: 99px; text-transform: uppercase; letter-spacing: 0.4px; }
  .pill.green { background: #14532d; color: #bbf7d0; }
  .pill.red { background: #7f1d1d; color: #fecaca; }

  .muted { color: #94a3b8; }
  .muted.small { font-size: 0.85rem; }
  .error { color: #fecaca; }

  .users-head { display: flex; justify-content: space-between; align-items: center; gap: 1rem; margin-bottom: 0.9rem; }
  .filters { display: flex; gap: 0.5rem; }
  .mono { font-family: ui-monospace, 'SFMono-Regular', Menlo, monospace; color: #cbd5e1; }
  .center { text-align: center; }

  table { width: 100%; border-collapse: collapse; background: #0b1220; border-radius: 8px; overflow: hidden; border: 1px solid #1e293b; }
  th, td { padding: 0.65rem 0.9rem; text-align: left; border-bottom: 1px solid #1e293b; font-size: 0.85rem; }
  th { background: #162033; color: #94a3b8; font-weight: 600; letter-spacing: 0.3px; text-transform: uppercase; font-size: 0.7rem; }
  tr:last-child td { border-bottom: none; }

  .pager { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; color: #94a3b8; font-size: 0.9rem; }
</style>
