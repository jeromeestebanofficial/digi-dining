<script lang="ts">
  import { onMount } from 'svelte';
  import { fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { currentUser } from '$lib/stores/auth.store';
  import {
    getRolePermissions,
    updateRolePermissions,
    type PermissionItem,
    type RolePermissionsRole,
  } from '$lib/services/staff.service';

  const ROLE_COLORS: Record<string, { bg: string; text: string; border: string }> = {
    owner: { bg: '#fef2f1', text: '#e34234', border: '#fecaca' },
    manager: { bg: '#eff6ff', text: '#2563eb', border: '#bfdbfe' },
    staff: { bg: '#f0fdf4', text: '#16a34a', border: '#bbf7d0' },
  };

  const GROUP_LABELS: Record<string, string> = { kds: 'KDS' };

  let roles: RolePermissionsRole[] = [];
  let groupedPermissions: { key: string; name: string; items: PermissionItem[] }[] = [];
  let draftPermissions: Record<string, Set<string>> = {};
  let dirtyRoles = new Set<string>();
  let loading = true;
  let savingRole = '';
  let error = '';
  let success = '';
  $: isOwner = $currentUser?.role === 'owner';
  $: totalEditablePermissions = roles
    .filter((role) => role.name !== 'owner')
    .reduce((sum, role) => sum + (draftPermissions[role.id]?.size ?? 0), 0);

  function toTitleCase(text: string): string {
    return text
      .split('_')
      .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
      .join(' ');
  }

  function groupLabel(group: string): string {
    return GROUP_LABELS[group] ?? toTitleCase(group);
  }

  function isEditableRole(roleName: string): boolean {
    return roleName !== 'owner';
  }

  function hasPermission(roleId: string, permission: string): boolean {
    return draftPermissions[roleId]?.has(permission) ?? false;
  }

  function togglePermission(role: RolePermissionsRole, permission: string): void {
    if (!isEditableRole(role.name) || savingRole) return;
    const current = new Set(draftPermissions[role.id] ?? []);
    if (current.has(permission)) current.delete(permission);
    else current.add(permission);
    draftPermissions = { ...draftPermissions, [role.id]: current };
    dirtyRoles = new Set([...dirtyRoles, role.id]);
  }

  function formatPermission(permissionName: string): string {
    const [, action = permissionName] = permissionName.split('.');
    return toTitleCase(action);
  }

  function resetRole(roleId: string): void {
    const source = roles.find((r) => r.id === roleId);
    if (!source) return;
    draftPermissions = { ...draftPermissions, [roleId]: new Set(source.permissions) };
    const next = new Set(dirtyRoles);
    next.delete(roleId);
    dirtyRoles = next;
  }

  async function saveRole(role: RolePermissionsRole): Promise<void> {
    if (!dirtyRoles.has(role.id) || savingRole) return;
    try {
      savingRole = role.id;
      error = '';
      success = '';
      const payload = Array.from(draftPermissions[role.id] ?? []);
      const updated = await updateRolePermissions(role.id, payload);
      roles = roles.map((r) => (r.id === updated.id ? { ...r, permissions: updated.permissions } : r));
      draftPermissions = { ...draftPermissions, [updated.id]: new Set(updated.permissions) };
      const next = new Set(dirtyRoles);
      next.delete(updated.id);
      dirtyRoles = next;
      success = `${role.display_name} permissions updated.`;
    } catch (e: any) {
      error = e?.message ?? 'Failed to save role permissions.';
    } finally {
      savingRole = '';
    }
  }

  onMount(async () => {
    if (!isOwner) {
      loading = false;
      return;
    }
    try {
      const data = await getRolePermissions();
      roles = data.roles;
      groupedPermissions = Object.entries(
        data.all_permissions.reduce((acc, item) => {
          if (!acc[item.group]) acc[item.group] = [];
          acc[item.group].push(item);
          return acc;
        }, {} as Record<string, PermissionItem[]>),
      ).map(([key, items]) => ({ key, name: groupLabel(key), items }));

      draftPermissions = Object.fromEntries(data.roles.map((role) => [role.id, new Set(role.permissions)]));
    } catch (e: any) {
      error = e?.message ?? 'Failed to load role permissions.';
    } finally {
      loading = false;
    }
  });
</script>

<svelte:head>
  <title>Roles & Permissions | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to staff" on:click={() => goto('/staff')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
  <div class="page">
    <div class="roles-header">
      <div>
        <span class="kicker">Team & Access</span>
        <h1 class="pg-title">Roles & Permissions Control</h1>
        <p class="pg-subtitle">Review system roles and tune the permission template applied to new managers and staff.</p>
      </div>
      <button type="button" class="btn-ghost header-btn" on:click={() => goto('/staff')}>Back to staff</button>
    </div>

  {#if error}
    <div class="alert-error" in:fly={{ y: 4, duration: 200 }}>{error}</div>
  {/if}
  {#if success}
    <div class="alert-success" in:fly={{ y: 4, duration: 200 }}>{success}</div>
  {/if}

  {#if !isOwner}
    <section class="locked-card" in:fly={{ y: 12, duration: 240 }}>
      <span class="locked-kicker">Owner access required</span>
      <h2>Role templates affect every branch.</h2>
      <p>Managers can adjust individual staff permissions from the Staff page, but only owners can change tenant-wide role templates.</p>
      <button type="button" class="btn-save" on:click={() => goto('/staff')}>Return to Staff</button>
    </section>
  {:else if loading}
    <div id="sk-root" class="loading sk-root">
      <div class="sk-grid cols-3">
        <div class="sk sk-card"></div>
        <div class="sk sk-card"></div>
        <div class="sk sk-card"></div>
      </div>
      <div class="sk sk-card" style="margin-top:14px;height:220px;"></div>
    </div>
  {:else}
    <div class="permission-summary" in:fly={{ y: 12, duration: 240 }}>
      <article>
        <span>System roles</span>
        <strong>{roles.length}</strong>
      </article>
      <article>
        <span>Permission groups</span>
        <strong>{groupedPermissions.length}</strong>
      </article>
      <article>
        <span>Editable grants</span>
        <strong>{totalEditablePermissions}</strong>
      </article>
    </div>

    <!-- Role summary cards -->
    <div class="role-cards" in:fly={{ y: 16, duration: 300 }}>
      {#each roles as role (role.id)}
        {@const colors = ROLE_COLORS[role.name] ?? { bg: '#f4f4f4', text: '#555', border: '#ddd' }}
        {@const count = draftPermissions[role.id]?.size ?? 0}
        <div class="role-card" style="border-color: {colors.border}">
          <div class="role-card-top">
            <span class="role-badge" style="background:{colors.bg}; color:{colors.text}; border-color:{colors.border}">
              {role.display_name}
            </span>
            {#if role.name === 'owner'}
              <span class="perm-count full">Full Access</span>
            {:else}
              <span class="perm-count">{count} permissions</span>
            {/if}
          </div>
          <p class="role-desc">
            {#if role.name === 'owner'}
              Complete access to all features and settings. This system role is locked.
            {:else if role.name === 'manager'}
              Can manage daily operations across assigned permissions.
            {:else}
              Front-of-house access configured by your selected permission set.
            {/if}
          </p>
          {#if role.name !== 'owner'}
            <div class="role-actions">
              <button type="button" class="btn-ghost" on:click={() => resetRole(role.id)} disabled={!dirtyRoles.has(role.id) || savingRole === role.id}>
                Reset
              </button>
              <button type="button" class="btn-save" on:click={() => saveRole(role)} disabled={!dirtyRoles.has(role.id) || !!savingRole}>
                {savingRole === role.id ? 'Saving...' : 'Save changes'}
              </button>
            </div>
          {/if}
        </div>
      {/each}
    </div>

    <!-- Permission matrix table -->
    <div class="matrix-wrap" in:fly={{ y: 16, duration: 300, delay: 80 }}>
      <table class="matrix-table table-recipes">
        <thead>
          <tr>
            <th class="th-group">Module / Permission</th>
            {#each roles as role (role.id)}
              {@const colors = ROLE_COLORS[role.name] ?? { bg: '#f4f4f4', text: '#555', border: '#ddd' }}
              <th class="th-role">
                <span class="role-badge sm" style="background:{colors.bg}; color:{colors.text}; border-color:{colors.border}">
                  {role.display_name}
                </span>
              </th>
            {/each}
          </tr>
        </thead>
        <tbody>
          {#each groupedPermissions as group}
            <tr class="group-row">
              <td colspan={roles.length + 1} class="group-label">{group.name}</td>
            </tr>
            {#each group.items as perm}
              <tr class="perm-row">
                <td class="perm-name">
                  <div>{formatPermission(perm.name)}</div>
                  <div class="perm-desc">{perm.description}</div>
                </td>
                {#each roles as role (role.id)}
                  <td class="perm-cell">
                    <label class="tick-wrap">
                      <input
                        type="checkbox"
                        class="tick"
                        checked={hasPermission(role.id, perm.name)}
                        disabled={!isEditableRole(role.name) || !!savingRole}
                        on:change={() => togglePermission(role, perm.name)}
                      />
                      <span class="tick-ui" aria-hidden="true"></span>
                    </label>
                  </td>
                {/each}
              </tr>
            {/each}
          {/each}
        </tbody>
      </table>
    </div>
  {/if}
</div><!-- page -->
</div><!-- page-scroll-area -->
</div><!-- page-viewport -->

<style>
  .page {
    max-width: 1040px;
  }

  .roles-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--space-md);
    margin-bottom: 24px;
  }
  .pg-title {
    margin: 6px 0 8px;
    font-size: clamp(1.6rem, 1.3rem + 1.5vw, 2.4rem);
    font-weight: 900;
    letter-spacing: -0.03em;
    color: var(--color-text-ink);
  }
  .pg-subtitle {
    margin: 0;
    max-width: 58ch;
    color: rgba(26, 26, 26, 0.6);
    font-size: var(--text-sm);
    line-height: var(--leading-normal);
  }
  .header-btn {
    flex-shrink: 0;
  }

  .alert-error {
    background: var(--color-error-bg);
    border: 1px solid #fecaca;
    color: var(--color-error-fg);
    padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    margin-bottom: 20px;
  }
  .alert-success {
    background: #ecfdf3;
    border: 1px solid #a7f3d0;
    color: #065f46;
    padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    margin-bottom: 20px;
  }

  .loading {
    text-align: center;
    padding: var(--space-3xl);
    color: rgba(26, 26, 26, 0.4);
    font-weight: 600;
  }

  .permission-summary {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 18px;
  }
  .permission-summary article,
  .locked-card {
    background: var(--color-surface-pure);
    border: 1px solid rgba(26, 26, 26, 0.08);
    border-radius: 16px;
    box-shadow: 0 8px 18px rgba(26, 26, 26, 0.03);
  }
  .permission-summary article {
    padding: 14px 16px;
  }
  .permission-summary span,
  .locked-kicker {
    display: block;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.46);
  }
  .permission-summary strong {
    display: block;
    margin-top: 4px;
    font-size: 1.45rem;
    font-weight: 900;
  }
  .locked-card {
    padding: 28px;
    max-width: 620px;
  }
  .locked-card h2 {
    margin: 8px 0;
    font-size: var(--text-xl);
    font-weight: 900;
  }
  .locked-card p {
    margin: 0 0 18px;
    color: rgba(26, 26, 26, 0.62);
    line-height: var(--leading-normal);
  }

  /* Role summary cards */
  .role-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: var(--space-md);
    margin-bottom: 28px;
  }

  .role-card {
    background: var(--color-surface-pure);
    border: 1px solid;
    border-radius: 16px;
    padding: 20px;
  }

  .role-card-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 10px;
    gap: var(--space-sm);
    flex-wrap: wrap;
  }

  .role-badge {
    display: inline-block;
    padding: var(--space-xs) 12px;
    border-radius: 999px;
    border: 1px solid;
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .role-badge.sm {
    padding: 3px 10px;
    font-size: 11px;
  }

  .perm-count {
    font-size: var(--text-xs);
    font-weight: 700;
    color: rgba(26, 26, 26, 0.4);
  }
  .perm-count.full {
    color: #7c3aed;
    background: #f5f3ff;
    padding: 2px var(--space-sm);
    border-radius: 999px;
    font-size: 11px;
  }

  .role-desc {
    font-size: var(--text-sm);
    color: rgba(26, 26, 26, 0.55);
    margin: 0;
    line-height: var(--leading-normal);
  }
  .role-actions {
    display: flex;
    gap: 10px;
    margin-top: 14px;
  }
  .btn-ghost,
  .btn-save {
    border-radius: 10px;
    min-height: 38px;
    padding: 0 14px;
    border: 1px solid transparent;
    font-weight: 800;
    font-size: 12px;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    cursor: pointer;
  }
  .btn-ghost {
    background: #fff;
    border-color: rgba(26, 26, 26, 0.16);
    color: rgba(26, 26, 26, 0.74);
  }
  .btn-save {
    background: linear-gradient(135deg, #e34234 0%, #c63528 100%);
    color: #fff;
    box-shadow: 0 10px 20px rgba(227, 66, 52, 0.26);
  }
  .btn-ghost:disabled,
  .btn-save:disabled {
    opacity: 0.55;
    cursor: not-allowed;
    box-shadow: none;
  }

  /* Matrix table */
  .matrix-wrap {
    overflow-x: auto;
    border: 1px solid rgba(26, 26, 26, 0.06);
    border-radius: 16px;
    background: var(--color-surface-pure);
  }

  .matrix-table {
    width: 100%;
    border-collapse: collapse;
    font-size: var(--text-sm);
  }

  .th-group {
    text-align: left;
    padding: 14px 20px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.4);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
    min-width: 200px;
  }

  .th-role {
    text-align: center;
    padding: 14px 20px;
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
    min-width: 120px;
  }

  .group-row .group-label {
    padding: 10px 20px 6px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(26, 26, 26, 0.35);
    background: rgba(26, 26, 26, 0.02);
    border-top: 1px solid rgba(26, 26, 26, 0.04);
  }

  .perm-row:hover { background: rgba(26, 26, 26, 0.015); }

  .perm-name {
    padding: 11px 20px 11px 28px;
    font-weight: 600;
    color: rgba(26, 26, 26, 0.75);
    text-transform: capitalize;
    border-bottom: 1px solid rgba(26, 26, 26, 0.03);
  }
  .perm-desc {
    margin-top: 2px;
    font-size: 11px;
    color: rgba(26, 26, 26, 0.48);
    line-height: 1.35;
    font-weight: 500;
    text-transform: none;
  }

  .perm-cell {
    text-align: center;
    padding: 11px 20px;
    border-bottom: 1px solid rgba(26, 26, 26, 0.03);
  }

  .tick-wrap {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    width: 20px;
    height: 20px;
  }
  .tick {
    position: absolute;
    inset: 0;
    margin: 0;
    width: 100%;
    height: 100%;
    opacity: 0;
  }
  .tick-ui {
    width: 20px;
    height: 20px;
    border-radius: 7px;
    border: 1.5px solid rgba(26, 26, 26, 0.24);
    background: #fff;
    position: relative;
    transition: all 0.16s ease;
  }
  .tick:checked + .tick-ui {
    border-color: #e34234;
    background: #e34234;
    box-shadow: 0 4px 10px rgba(227, 66, 52, 0.32);
  }
  .tick:checked + .tick-ui::after {
    content: '';
    position: absolute;
    width: 5px;
    height: 9px;
    border-right: 2px solid #fff;
    border-bottom: 2px solid #fff;
    transform: rotate(45deg);
    left: 6px;
    top: 3px;
  }
  .tick:disabled + .tick-ui {
    opacity: 0.45;
    cursor: not-allowed;
  }

  @media (max-width: 760px) {
    .roles-header {
      flex-direction: column;
    }
    .header-btn {
      width: 100%;
    }
    .permission-summary {
      grid-template-columns: 1fr;
    }
  }
</style>
