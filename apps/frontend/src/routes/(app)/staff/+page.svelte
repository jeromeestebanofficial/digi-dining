<script lang="ts">
  import { onDestroy, onMount } from 'svelte';
  import { fly, fade } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { currentUser } from '$lib/stores/auth.store';
  import { userCan } from '$lib/stores/auth.store';
  import { activeBranch, branches as branchList } from '$lib/stores/branch.store';
  import { branchService } from '$lib/services/branch.service';
  import {
    getStaffList,
    getStaffRoles,
    inviteStaff,
    getInvitations,
    resendInvitation,
    deactivateStaff,
    activateStaff,
    resetStaffMemberPin,
    transferStaff,
    updateStaffRole,
    getStaffPermissions,
    updateStaffPermissions,
    type StaffRole,
    type StaffMember,
    type StaffInvitation,
    type StaffPermissionsResponse,
    type PermissionOverride,
    type PermissionItem,
  } from '$lib/services/staff.service';
  import type { Branch } from '$lib/types';
  import PinConfirmModal from '$lib/components/shared/PinConfirmModal.svelte';

  let staff: StaffMember[] = [];
  let invitations: StaffInvitation[] = [];
  let roles: StaffRole[] = [];
  let transferBranches: Branch[] = [];
  let loading = true;
  let error = '';
  let notice = '';
  let activeTab: 'staff' | 'invitations' = 'staff';
  let staffSearch = '';
  let roleFilter = 'all';
  let statusFilter = 'all';
  let invitationFilter = 'all';
  let actionBusyId = '';
  let lastLoadedBranchId: string | null = null;
  let branchUnsub: (() => void) | null = null;

  // Invite modal
  let showInviteModal = false;
  let inviteEmail = '';
  let inviteRoleId = '';
  let inviteBranchId = '';
  let inviting = false;
  let inviteError = '';

  // Transfer modal
  let showTransferModal = false;
  let transferTarget: StaffMember | null = null;
  let transferBranchId = '';
  let transferring = false;
  let transferError = '';

  // Role change modal
  let showRoleModal = false;
  let roleTarget: StaffMember | null = null;
  let newRoleId = '';
  let changingRole = false;
  let roleError = '';

  // Deactivate modal
  let showDeactivateModal = false;
  let deactivateTarget: StaffMember | null = null;
  let deactivating = false;
  let deactivateError = '';

  // Activate modal (PIN + audit)
  let showActivateModal = false;
  let activateTarget: StaffMember | null = null;
  let activateBusy = false;
  let activateError = '';
  let activateShowSuccess = false;

  // Reset staff PIN (manager/owner)
  let showResetPinModal = false;
  let resetPinTarget: StaffMember | null = null;
  let resetPinBusy = false;
  let resetPinError = '';
  let resetPinShowSuccess = false;

  // Permissions modal
  let showPermissionsModal = false;
  let permissionsTarget: StaffMember | null = null;
  let permissionsData: StaffPermissionsResponse | null = null;
  let permissionsLoading = false;
  let permissionsError = '';
  let permissionsSaving = false;
  // local edit state: name → override value ('grant' | 'deny' | 'inherit')
  let permEdits: Record<string, 'grant' | 'deny' | 'inherit'> = {};
  const EMAIL_REGEX = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

  $: activeCount = staff.filter((member) => member.is_active).length;
  $: inactiveCount = staff.length - activeCount;
  $: pendingInvitations = invitations.filter((inv) => inv.status === 'pending').length;
  $: isOwner = $currentUser?.role === 'owner';
  $: editableRoles = roles.filter((role) => (isOwner ? role.name !== 'owner' : role.name === 'staff'));
  $: inviteRoles = editableRoles;
  $: currentBranchLabel = $activeBranch?.name ?? 'All accessible branches';
  $: roleCounts = roles
    .map((role) => ({
      ...role,
      count: staff.filter((member) => member.role === role.name).length,
    }))
    .filter((role) => role.count > 0);
  $: normalizedInviteEmail = inviteEmail.trim().toLowerCase();
  $: inviteFormValid =
    EMAIL_REGEX.test(normalizedInviteEmail) && Boolean(inviteRoleId) && Boolean(inviteBranchId);
  $: inviteBranchOptions = isOwner ? $branchList : $branchList.filter((branch) => branch.id === $currentUser?.branch_id);

  function canResetStaffPin(member: StaffMember): boolean {
    if (!userCan('staff.update') || !member.is_active || member.role !== 'staff') return false;
    const r = $currentUser?.role;
    return r === 'owner' || r === 'manager';
  }
  $: transferBranchOptions = transferBranches.length > 0 ? transferBranches : $branchList;
  $: filteredStaff = staff.filter((member) => {
    const q = staffSearch.trim().toLowerCase();
    const matchesSearch =
      !q ||
      member.name.toLowerCase().includes(q) ||
      member.email.toLowerCase().includes(q) ||
      (member.branch ?? '').toLowerCase().includes(q);
    const matchesRole = roleFilter === 'all' || member.role === roleFilter;
    const matchesStatus =
      statusFilter === 'all' ||
      (statusFilter === 'active' && member.is_active) ||
      (statusFilter === 'inactive' && !member.is_active);
    return matchesSearch && matchesRole && matchesStatus;
  });
  $: filteredInvitations = invitations.filter((inv) =>
    invitationFilter === 'all' ? true : inv.status === invitationFilter,
  );

  async function loadData() {
    loading = true;
    error = '';
    try {
      const [staffData, invData, transferBranchData] = await Promise.all([
        getStaffList($activeBranch?.id),
        userCan('staff.invite') ? getInvitations() : Promise.resolve([]),
        userCan('staff.transfer')
          ? branchService.getStaffTransferOptions().then((res) => res.data ?? [])
          : Promise.resolve([]),
      ]);
      staff = staffData;
      invitations = invData;
      transferBranches = transferBranchData;

      // Load roles for the tenant.
      if (roles.length === 0) {
        roles = await getStaffRoles();
      }
    } catch (e: any) {
      error = e?.message ?? 'Failed to load staff.';
    } finally {
      loading = false;
    }
  }

  onMount(() => {
    branchUnsub = activeBranch.subscribe((branch) => {
      const nextBranchId = branch?.id ?? null;
      if (nextBranchId === lastLoadedBranchId) return;
      lastLoadedBranchId = nextBranchId;
      void loadData();
    });
  });

  onDestroy(() => {
    branchUnsub?.();
  });

  function openInviteModal() {
    inviteError = '';
    inviteEmail = '';
    inviteRoleId = inviteRoleId || inviteRoles[0]?.id || '';
    inviteBranchId = inviteBranchId || $activeBranch?.id || inviteBranchOptions[0]?.id || '';
    showInviteModal = true;
  }

  async function handleInvite() {
    if (!inviteFormValid) {
      inviteError = 'Enter a valid email, role, and branch.';
      return;
    }
    inviting = true;
    inviteError = '';
    notice = '';
    try {
      const res = await inviteStaff({
        email: normalizedInviteEmail,
        role_id: inviteRoleId,
        branch_id: inviteBranchId,
      });
      showInviteModal = false;
      inviteEmail = '';
      inviteRoleId = '';
      inviteBranchId = '';
      if (res?.data?.delivery_mode === 'queued') {
        notice = res.message || 'Invitation queued. Email will be delivered shortly.';
      }
      await loadData();
    } catch (e: any) {
      inviteError = e?.message ?? 'Failed to send invitation.';
    } finally {
      inviting = false;
    }
  }

  async function handleResend(id: string) {
    notice = '';
    try {
      const res = await resendInvitation(id);
      if (res?.data?.delivery_mode === 'queued') {
        notice = res.message || 'Invitation re-queued. Email will be delivered shortly.';
      }
      await loadData();
    } catch (e: any) {
      error = e?.message ?? 'Failed to resend.';
    }
  }

  function openDeactivate(member: StaffMember) {
    deactivateTarget = member;
    deactivateError = '';
    showDeactivateModal = true;
  }

  function closeDeactivateModal() {
    if (deactivating) return;
    showDeactivateModal = false;
    deactivateTarget = null;
    deactivateError = '';
  }

  async function handleDeactivate() {
    if (!deactivateTarget) return;
    deactivating = true;
    actionBusyId = `deactivate:${deactivateTarget.id}`;
    deactivateError = '';
    try {
      await deactivateStaff(deactivateTarget.id);
      closeDeactivateModal();
      await loadData();
    } catch (e: any) {
      deactivateError = e?.message ?? 'Failed to deactivate.';
    }
    finally {
      deactivating = false;
      actionBusyId = '';
    }
  }

  function openActivate(member: StaffMember) {
    activateTarget = member;
    activateError = '';
    activateShowSuccess = false;
    showActivateModal = true;
  }

  function closeActivateModal() {
    if (activateBusy) return;
    showActivateModal = false;
    activateTarget = null;
    activateError = '';
    activateShowSuccess = false;
  }

  async function handleActivate(pin: string) {
    if (!activateTarget) return;
    activateBusy = true;
    activateError = '';
    activateShowSuccess = false;
    actionBusyId = `activate:${activateTarget.id}`;
    try {
      await activateStaff(activateTarget.id, pin);
      notice = 'Staff member activated.';
      await loadData();
      activateShowSuccess = true;
    } catch (e: any) {
      activateError = e?.message ?? 'Could not activate staff.';
    } finally {
      activateBusy = false;
      actionBusyId = '';
    }
  }

  function openResetPin(member: StaffMember) {
    resetPinTarget = member;
    resetPinError = '';
    resetPinShowSuccess = false;
    showResetPinModal = true;
  }

  function closeResetPinModal() {
    if (resetPinBusy) return;
    showResetPinModal = false;
    resetPinTarget = null;
    resetPinError = '';
    resetPinShowSuccess = false;
  }

  async function handleResetStaffPin(pin: string) {
    if (!resetPinTarget) return;
    resetPinBusy = true;
    resetPinError = '';
    resetPinShowSuccess = false;
    actionBusyId = `resetpin:${resetPinTarget.id}`;
    try {
      await resetStaffMemberPin(resetPinTarget.id, pin);
      notice = 'Staff PIN reset. They must set a new PIN in Security settings.';
      await loadData();
      resetPinShowSuccess = true;
    } catch (e: any) {
      resetPinError = e?.message ?? 'Could not reset PIN.';
    } finally {
      resetPinBusy = false;
      actionBusyId = '';
    }
  }

  async function handleTransfer() {
    if (!transferTarget || !transferBranchId) return;
    transferring = true;
    transferError = '';
    actionBusyId = `transfer:${transferTarget.id}`;
    try {
      await transferStaff(transferTarget.id, transferBranchId);
      showTransferModal = false;
      transferTarget = null;
      await loadData();
    } catch (e: any) {
      transferError = e?.message ?? 'Failed to transfer.';
    } finally {
      transferring = false;
      actionBusyId = '';
    }
  }

  async function handleRoleChange() {
    if (!roleTarget || !newRoleId) return;
    changingRole = true;
    roleError = '';
    actionBusyId = `role:${roleTarget.id}`;
    try {
      await updateStaffRole(roleTarget.id, newRoleId);
      showRoleModal = false;
      roleTarget = null;
      await loadData();
    } catch (e: any) {
      roleError = e?.message ?? 'Failed to change role.';
    } finally {
      changingRole = false;
      actionBusyId = '';
    }
  }

  function openTransfer(member: StaffMember) {
    transferTarget = member;
    transferBranchId = member.branch_id ?? '';
    transferError = '';
    showTransferModal = true;
  }

  function openRoleChange(member: StaffMember) {
    roleTarget = member;
    newRoleId = member.role_id;
    roleError = '';
    showRoleModal = true;
  }

  async function openPermissions(member: StaffMember) {
    permissionsTarget = member;
    permissionsData = null;
    permEdits = {};
    permissionsError = '';
    permissionsLoading = true;
    showPermissionsModal = true;
    try {
      permissionsData = await getStaffPermissions(member.id);
      for (const o of permissionsData.overrides) {
        permEdits[o.name] = o.granted === 1 ? 'grant' : 'deny';
      }
    } catch (e: any) {
      permissionsError = e?.message ?? 'Failed to load permissions.';
    } finally {
      permissionsLoading = false;
    }
  }

  function groupedPermissions(data: StaffPermissionsResponse): Record<string, PermissionItem[]> {
    const groups: Record<string, PermissionItem[]> = {};
    for (const p of data.all_permissions) {
      if (!groups[p.group]) groups[p.group] = [];
      groups[p.group].push(p);
    }
    return groups;
  }

  function setPermissionEdit(name: string, next: 'grant' | 'deny' | 'inherit') {
    if (next === 'inherit') {
      const { [name]: _, ...rest } = permEdits;
      permEdits = rest;
      return;
    }
    permEdits = { ...permEdits, [name]: next };
  }

  async function handleSavePermissions() {
    if (!permissionsTarget || !permissionsData) return;
    permissionsSaving = true;
    permissionsError = '';
    try {
      const overrides: PermissionOverride[] = Object.entries(permEdits)
        .filter(([, v]) => v !== 'inherit')
        .map(([name, v]) => ({ name, granted: v === 'grant' ? 1 : 0 }));
      permissionsData = await updateStaffPermissions(permissionsTarget.id, overrides);
      showPermissionsModal = false;
    } catch (e: any) {
      permissionsError = e?.message ?? 'Failed to save permissions.';
    } finally {
      permissionsSaving = false;
    }
  }

  function closeInviteModal() {
    if (inviting) return;
    showInviteModal = false;
    inviteError = '';
  }

  function closeTransferModal() {
    if (transferring) return;
    showTransferModal = false;
    transferTarget = null;
    transferError = '';
  }

  function closeRoleModal() {
    if (changingRole) return;
    showRoleModal = false;
    roleTarget = null;
    roleError = '';
  }

  function closePermissionsModal() {
    if (permissionsSaving) return;
    showPermissionsModal = false;
    permissionsTarget = null;
    permissionsData = null;
    permissionsError = '';
  }

  function canTransfer(member: StaffMember): boolean {
    if (!userCan('staff.transfer')) return false;
    if (member.id === $currentUser?.id) return false;
    return isOwner || member.branch_id === $currentUser?.branch_id;
  }
</script>

<svelte:head>
  <title>Staff Management | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
  <div class="staff-page">
  <div class="staff-header">
    <div>
      <span class="kicker">Team & Access</span>
      <h1>Staff Management</h1>
      <p class="header-subtitle">Manage roles, branch assignments, invitations, and permission overrides for {currentBranchLabel}.</p>
    </div>
    <div class="header-actions">
      {#if userCan('staff.update')}
        <button class="btn-secondary" on:click={() => goto('/staff/roles')}>Roles & Permissions</button>
      {/if}
      {#if userCan('staff.invite')}
        <button class="btn-primary" on:click={openInviteModal}>
          <svg class="btn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
          <span>Invite Staff</span>
        </button>
      {/if}
    </div>
  </div>

  <div class="stats-grid">
    <article class="stat-card">
      <span class="stat-label">
        <svg class="icon-svg icon-label" viewBox="0 0 24 24" aria-hidden="true"><path d="M16 19v-1a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v1"/><circle cx="9" cy="7" r="4"/><path d="M22 19v-1a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        Total Staff
      </span>
      <strong class="stat-value">{staff.length}</strong>
    </article>
    <article class="stat-card">
      <span class="stat-label">
        <svg class="icon-svg icon-label" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
        Active
      </span>
      <strong class="stat-value">{activeCount}</strong>
    </article>
    <article class="stat-card">
      <span class="stat-label">
        <svg class="icon-svg icon-label" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg>
        Inactive
      </span>
      <strong class="stat-value">{inactiveCount}</strong>
    </article>
    {#if userCan('staff.invite')}
      <article class="stat-card">
        <span class="stat-label">
          <svg class="icon-svg icon-label" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
          Pending Invites
        </span>
        <strong class="stat-value">{pendingInvitations}</strong>
      </article>
    {/if}
  </div>

  {#if roleCounts.length}
    <div class="role-summary">
      {#each roleCounts as role (role.id)}
        <span class="role-chip">
          <span class="role-badge role-{role.name}">{role.display_name}</span>
          <strong>{role.count}</strong>
        </span>
      {/each}
    </div>
  {/if}

  <!-- Tabs -->
  <div class="tabs">
    <button class="tab" class:active={activeTab === 'staff'} on:click={() => (activeTab = 'staff')}>
      <svg class="icon-svg tab-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 21a8 8 0 0 0-16 0"/><circle cx="12" cy="8" r="4"/></svg>
      Staff ({staff.length})
    </button>
    {#if userCan('staff.invite')}
      <button class="tab" class:active={activeTab === 'invitations'} on:click={() => (activeTab = 'invitations')}>
        <svg class="icon-svg tab-icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
        Invitations ({invitations.length})
      </button>
    {/if}
  </div>

  {#if error}
    <div class="alert-error app-state error" in:fly={{ y: 4, duration: 200 }}>{error}</div>
  {/if}
  {#if notice}
    <div class="alert-info app-state" in:fly={{ y: 4, duration: 200 }}>{notice}</div>
  {/if}

  {#if loading}
    <div class="loading app-state loading sk-root" id="sk-root">
      <div class="sk-grid cols-3">
        <div class="sk sk-card"></div>
        <div class="sk sk-card"></div>
        <div class="sk sk-card"></div>
      </div>
      <div class="sk sk-card" style="margin-top:12px;height:180px;"></div>
    </div>
  {:else if activeTab === 'staff'}
    <div class="filter-bar">
      <label class="filter-search">
        <span>Search staff</span>
        <input type="search" bind:value={staffSearch} placeholder="Name, email, or branch" />
      </label>
      <label>
        <span>Role</span>
        <select bind:value={roleFilter}>
          <option value="all">All roles</option>
          {#each roles as role (role.id)}
            <option value={role.name}>{role.display_name}</option>
          {/each}
        </select>
      </label>
      <label>
        <span>Status</span>
        <select bind:value={statusFilter}>
          <option value="all">All status</option>
          <option value="active">Active</option>
          <option value="inactive">Inactive</option>
        </select>
      </label>
    </div>
    <!-- Staff table -->
    <div class="table-wrap">
      <table class="table-recipes">
        <thead>
          <tr>
            <th>Name</th>
            <th>Email</th>
            <th>Role</th>
            <th>Branch</th>
            <th>Status</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          {#each filteredStaff as member (member.id)}
            <tr in:fade={{ duration: 150 }}>
              <td class="td-name">{member.name}</td>
              <td>{member.email}</td>
              <td><span class="role-badge role-{member.role}">{member.role}</span></td>
              <td>{member.branch ?? '—'}</td>
              <td>
                <span class="status-dot" class:active={member.is_active} class:inactive={!member.is_active}></span>
                {member.is_active ? 'Active' : 'Inactive'}
              </td>
              <td class="td-actions">
                {#if member.id !== $currentUser?.id}
                  {#if userCan('staff.update')}
                    <button class="action-btn" on:click={() => openRoleChange(member)} title="Change role"><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 7v6c0 5 3.4 7.9 8 8 4.6-.1 8-3 8-8V7z"/></svg>Role</button>
                    <button class="action-btn" on:click={() => openPermissions(member)} title="Permission overrides"><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V8a5 5 0 0 1 10 0v3"/></svg>Permissions</button>
                  {/if}
                  {#if canTransfer(member)}
                    <button class="action-btn" on:click={() => openTransfer(member)} disabled={actionBusyId === `transfer:${member.id}`} title="Transfer branch"><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7h11"/><path d="m13 3 5 4-5 4"/><path d="M17 17H6"/><path d="m11 21-5-4 5-4"/></svg>Transfer</button>
                  {/if}
                  {#if canResetStaffPin(member)}
                    <button class="action-btn" on:click={() => openResetPin(member)} disabled={actionBusyId === `resetpin:${member.id}`} title="Reset action PIN to default"><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2C8.13 2 5 5.13 5 9v3H4a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V9c0-3.87-3.13-7-7-7z"/></svg>Reset PIN</button>
                  {/if}
                  {#if userCan('staff.deactivate') && member.is_active}
                    <button class="action-btn danger" on:click={() => openDeactivate(member)} disabled={actionBusyId === `deactivate:${member.id}`} title="Deactivate"><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M6 6l12 12"/></svg>Deactivate</button>
                  {/if}
                  {#if userCan('staff.deactivate') && !member.is_active}
                    <button class="action-btn" on:click={() => openActivate(member)} disabled={actionBusyId === `activate:${member.id}`} title="Re-activate this staff account"><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>Activate</button>
                  {/if}
                {/if}
              </td>
            </tr>
          {:else}
            <tr><td colspan="6" class="empty">No staff members match the current filters.</td></tr>
          {/each}
        </tbody>
      </table>
    </div>
    <div class="mobile-list">
      {#each filteredStaff as member (member.id)}
        <article class="mobile-card" in:fade={{ duration: 150 }}>
          <div class="mobile-card-head">
            <h3>{member.name}</h3>
            <span class="role-badge role-{member.role}">{member.role}</span>
          </div>
          <dl>
            <div><dt>Email</dt><dd>{member.email}</dd></div>
            <div><dt>Branch</dt><dd>{member.branch ?? '—'}</dd></div>
            <div>
              <dt>Status</dt>
              <dd>
                <span class="status-dot" class:active={member.is_active} class:inactive={!member.is_active}></span>
                {member.is_active ? 'Active' : 'Inactive'}
              </dd>
            </div>
          </dl>
          {#if member.id !== $currentUser?.id}
            <div class="td-actions">
              {#if userCan('staff.update')}
                <button class="action-btn" on:click={() => openRoleChange(member)}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 7v6c0 5 3.4 7.9 8 8 4.6-.1 8-3 8-8V7z"/></svg>Role</button>
                <button class="action-btn" on:click={() => openPermissions(member)}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V8a5 5 0 0 1 10 0v3"/></svg>Permissions</button>
              {/if}
              {#if canTransfer(member)}
                <button class="action-btn" on:click={() => openTransfer(member)} disabled={actionBusyId === `transfer:${member.id}`}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7h11"/><path d="m13 3 5 4-5 4"/><path d="M17 17H6"/><path d="m11 21-5-4 5-4"/></svg>Transfer</button>
              {/if}
              {#if canResetStaffPin(member)}
                <button class="action-btn" on:click={() => openResetPin(member)} disabled={actionBusyId === `resetpin:${member.id}`}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2C8.13 2 5 5.13 5 9v3H4a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V9c0-3.87-3.13-7-7-7z"/></svg>Reset PIN</button>
              {/if}
              {#if userCan('staff.deactivate') && member.is_active}
                <button class="action-btn danger" on:click={() => openDeactivate(member)} disabled={actionBusyId === `deactivate:${member.id}`}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M6 6l12 12"/></svg>Deactivate</button>
              {/if}
              {#if userCan('staff.deactivate') && !member.is_active}
                <button class="action-btn" on:click={() => openActivate(member)} disabled={actionBusyId === `activate:${member.id}`}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>Activate</button>
              {/if}
            </div>
          {/if}
        </article>
      {:else}
        <div class="empty mobile-empty">No staff members match the current filters.</div>
      {/each}
    </div>
  {:else}
    <div class="filter-bar compact">
      <label>
        <span>Invitation status</span>
        <select bind:value={invitationFilter}>
          <option value="all">All invitations</option>
          <option value="pending">Pending</option>
          <option value="expired">Expired</option>
        </select>
      </label>
    </div>
    <!-- Invitations table -->
    <div class="table-wrap">
      <table class="table-recipes">
        <thead>
          <tr>
            <th>Email</th>
            <th>Role</th>
            <th>Branch</th>
            <th>Status</th>
            <th>Sent</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          {#each filteredInvitations as inv (inv.id)}
            <tr in:fade={{ duration: 150 }}>
              <td>{inv.email}</td>
              <td><span class="role-badge role-{inv.role}">{inv.role}</span></td>
              <td>{inv.branch}</td>
              <td>
                <span class="inv-status inv-{inv.status}">{inv.status}</span>
                {#if inv.resend_count > 0}
                  <span class="resend-count">(resent {inv.resend_count}x)</span>
                {/if}
              </td>
              <td>{new Date(inv.created_at).toLocaleDateString()}</td>
              <td>
                {#if inv.status === 'pending' || inv.status === 'expired'}
                  <button class="action-btn" on:click={() => handleResend(inv.id)}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.3-6.3"/><path d="M21 4v6h-6"/><path d="M21 12a9 9 0 0 1-15.3 6.3"/><path d="M3 20v-6h6"/></svg>Resend</button>
                {/if}
              </td>
            </tr>
          {:else}
            <tr><td colspan="6" class="empty">No invitations match the current filter.</td></tr>
          {/each}
        </tbody>
      </table>
    </div>
    <div class="mobile-list">
      {#each filteredInvitations as inv (inv.id)}
        <article class="mobile-card" in:fade={{ duration: 150 }}>
          <div class="mobile-card-head">
            <h3>{inv.email}</h3>
            <span class="role-badge role-{inv.role}">{inv.role}</span>
          </div>
          <dl>
            <div><dt>Branch</dt><dd>{inv.branch}</dd></div>
            <div>
              <dt>Status</dt>
              <dd>
                <span class="inv-status inv-{inv.status}">{inv.status}</span>
                {#if inv.resend_count > 0}
                  <span class="resend-count">(resent {inv.resend_count}x)</span>
                {/if}
              </dd>
            </div>
            <div><dt>Sent</dt><dd>{new Date(inv.created_at).toLocaleDateString()}</dd></div>
          </dl>
          {#if inv.status === 'pending' || inv.status === 'expired'}
            <div class="td-actions">
              <button class="action-btn" on:click={() => handleResend(inv.id)}><svg class="icon-svg icon-action" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.3-6.3"/><path d="M21 4v6h-6"/><path d="M21 12a9 9 0 0 1-15.3 6.3"/><path d="M3 20v-6h6"/></svg>Resend</button>
            </div>
          {/if}
        </article>
      {:else}
        <div class="empty mobile-empty">No invitations match the current filter.</div>
      {/each}
    </div>
  {/if}
</div><!-- staff-page -->
</div><!-- page-scroll-area -->
</div><!-- page-viewport -->

<!-- Invite Modal -->
{#if showInviteModal}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" in:fade={{ duration: 200 }}>
    <div class="modal" role="document" on:pointerdown|stopPropagation in:fly={{ y: 20, duration: 300 }}>
      <h2>Invite Staff Member</h2>
      <p class="modal-subtitle">Send an access invite with role and branch assignment.</p>

      <form class="modal-form" on:submit|preventDefault={handleInvite}>
        <label>
          <span class="label-with-icon"><svg class="icon-svg icon-input" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg> Email</span>
          <input type="email" bind:value={inviteEmail} placeholder="team@example.com" autocomplete="email" required />
        </label>

        <label>
          <span class="label-with-icon"><svg class="icon-svg icon-input" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 7v6c0 5 3.4 7.9 8 8 4.6-.1 8-3 8-8V7z"/></svg> Role</span>
          <select bind:value={inviteRoleId} required>
            <option value="">Select role...</option>
            {#each inviteRoles as role (role.id)}
              <option value={role.id}>{role.display_name}</option>
            {/each}
          </select>
        </label>

        <label>
          <span class="label-with-icon"><svg class="icon-svg icon-input" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V7l7-4 7 4v14"/><path d="M9 21v-6h6v6"/></svg> Branch</span>
          <select bind:value={inviteBranchId} required>
            <option value="">Select branch...</option>
            {#each inviteBranchOptions as branch (branch.id)}
              <option value={branch.id}>{branch.name}</option>
            {/each}
          </select>
        </label>

        {#if inviteError}
          <div class="alert-error">{inviteError}</div>
        {/if}

        <div class="modal-actions">
          <button type="button" class="btn-secondary" on:click={closeInviteModal}>Cancel</button>
          <button type="submit" class="btn-primary" disabled={inviting || !inviteFormValid}>
            {inviting ? 'Sending...' : 'Send Invitation'}
          </button>
        </div>
      </form>
    </div>
  </div>
{/if}

<!-- Transfer Modal -->
{#if showTransferModal && transferTarget}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" in:fade={{ duration: 200 }}>
    <div class="modal" role="document" on:pointerdown|stopPropagation in:fly={{ y: 20, duration: 300 }}>
      <h2>Transfer {transferTarget.name}</h2>
      <p class="modal-subtitle">Move this user to another branch you are allowed to manage.</p>

      <label>
        New Branch
        <select bind:value={transferBranchId}>
          {#each transferBranchOptions as branch (branch.id)}
            <option value={branch.id}>{branch.name}</option>
          {/each}
        </select>
      </label>

      {#if transferError}
        <div class="alert-error">{transferError}</div>
      {/if}

      <div class="modal-actions">
        <button class="btn-secondary" on:click={closeTransferModal}>Cancel</button>
        <button class="btn-primary" on:click={handleTransfer} disabled={transferring}>
          {transferring ? 'Transferring...' : 'Transfer'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- Role Change Modal -->
{#if showRoleModal && roleTarget}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" in:fade={{ duration: 200 }}>
    <div class="modal" role="document" on:pointerdown|stopPropagation in:fly={{ y: 20, duration: 300 }}>
      <h2>Change Role for {roleTarget.name}</h2>
      <p class="modal-subtitle">Managers can only assign staff-level access. Owners can assign manager or staff roles.</p>

      <label>
        New Role
        <select bind:value={newRoleId}>
          {#each editableRoles as role (role.id)}
            <option value={role.id}>{role.display_name}</option>
          {/each}
        </select>
      </label>

      {#if roleError}
        <div class="alert-error">{roleError}</div>
      {/if}

      <div class="modal-actions">
        <button class="btn-secondary" on:click={closeRoleModal}>Cancel</button>
        <button class="btn-primary" on:click={handleRoleChange} disabled={changingRole}>
          {changingRole ? 'Updating...' : 'Update Role'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- Permissions Modal -->
{#if showPermissionsModal && permissionsTarget}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" in:fade={{ duration: 200 }}>
    <div class="modal modal-wide" role="document" on:pointerdown|stopPropagation in:fly={{ y: 20, duration: 300 }}>
      <h2>Permission Overrides — {permissionsTarget.name}</h2>
      <p class="perm-subtitle">Overrides add or deny permissions beyond the <strong>{permissionsTarget.role}</strong> role defaults.</p>

      {#if permissionsLoading}
        <div class="perm-loading">Loading…</div>
      {:else if permissionsData}
        <div class="perm-groups">
          {#each Object.entries(groupedPermissions(permissionsData)) as [group, perms]}
            <div class="perm-group">
              <div class="perm-group-title">{group}</div>
              {#each perms as perm}
                {@const inRole = permissionsData.role_permissions.includes(perm.name)}
                {@const current = permEdits[perm.name] ?? 'inherit'}
                <div class="perm-row">
                  <div class="perm-info">
                    <span class="perm-name">{perm.name}</span>
                    {#if inRole}
                      <span class="perm-tag in-role">role default</span>
                    {/if}
                  </div>
                  <div class="perm-controls">
                    <button class="perm-btn" class:active={current === 'grant'} on:click={() => setPermissionEdit(perm.name, current === 'grant' ? 'inherit' : 'grant')}>Grant</button>
                    <button class="perm-btn perm-btn-deny" class:active={current === 'deny'} on:click={() => setPermissionEdit(perm.name, current === 'deny' ? 'inherit' : 'deny')}>Deny</button>
                  </div>
                </div>
              {/each}
            </div>
          {/each}
        </div>
      {/if}

      {#if permissionsError}
        <div class="alert-error">{permissionsError}</div>
      {/if}

      <div class="modal-actions">
        <button class="btn-secondary" on:click={closePermissionsModal}>Cancel</button>
        <button class="btn-primary" on:click={handleSavePermissions} disabled={permissionsSaving || permissionsLoading}>
          {permissionsSaving ? 'Saving…' : 'Save Overrides'}
        </button>
      </div>
    </div>
  </div>
{/if}

<PinConfirmModal
  open={showResetPinModal && resetPinTarget !== null}
  title={resetPinTarget ? `Reset PIN for ${resetPinTarget.name}?` : ''}
  description="Their action PIN will return to the default (999999) until they set a new one in Security. Enter your manager or owner PIN to confirm."
  error={resetPinError}
  busy={resetPinBusy}
  success={resetPinShowSuccess}
  successMessage="PIN reset"
  confirmLabel="Reset PIN"
  busyConfirmLabel="Resetting…"
  on:close={closeResetPinModal}
  on:confirm={(e) => void handleResetStaffPin(e.detail.pin)}
/>

<PinConfirmModal
  open={showActivateModal && activateTarget !== null}
  title={activateTarget ? `Activate ${activateTarget.name}?` : ''}
  description="This will allow them to sign in again. Enter your manager or owner PIN to confirm."
  error={activateError}
  busy={activateBusy}
  success={activateShowSuccess}
  successMessage="Staff activated"
  confirmLabel="Activate"
  busyConfirmLabel="Activating…"
  on:close={closeActivateModal}
  on:confirm={(e) => void handleActivate(e.detail.pin)}
/>

<!-- Deactivate Modal -->
{#if showDeactivateModal && deactivateTarget}
  <div class="modal-overlay" role="dialog" aria-modal="true" tabindex="-1" in:fade={{ duration: 200 }}>
    <div class="modal" role="document" on:pointerdown|stopPropagation in:fly={{ y: 20, duration: 300 }}>
      <h2>Deactivate {deactivateTarget.name}?</h2>
      <p class="modal-subtitle">This will revoke active sessions and prevent this staff member from accessing the tenant until reactivated by an admin flow.</p>

      {#if deactivateError}
        <div class="alert-error">{deactivateError}</div>
      {/if}

      <div class="modal-actions">
        <button class="btn-secondary" on:click={closeDeactivateModal}>Cancel</button>
        <button class="btn-primary danger-primary" on:click={handleDeactivate} disabled={deactivating}>
          {deactivating ? 'Deactivating...' : 'Deactivate Staff'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  .staff-page {
    max-width: 1100px;
  }
  .staff-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    margin-bottom: var(--space-lg);
    gap: var(--space-md);
  }
  .staff-header h1 {
    font-size: clamp(1.6rem, 1.3rem + 1.5vw, 2.4rem);
    font-weight: 900;
    letter-spacing: -0.03em;
    margin: var(--space-xs) 0 0;
  }
  .header-subtitle {
    margin: 8px 0 0;
    color: rgba(26, 26, 26, 0.6);
    font-size: var(--text-sm);
    max-width: 50ch;
  }
  .header-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    justify-content: flex-end;
  }

  .stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 10px;
    margin-bottom: 18px;
  }
  .stat-card {
    background: var(--color-surface-pure);
    border: 1px solid rgba(26, 26, 26, 0.08);
    border-radius: 14px;
    padding: 12px 14px;
    box-shadow: 0 6px 14px rgba(26, 26, 26, 0.03);
  }
  .stat-label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.48);
  }
  .stat-value {
    display: block;
    margin-top: 4px;
    font-size: clamp(1.1rem, 0.9rem + 1vw, 1.45rem);
    font-weight: 900;
  }

  .role-summary {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin: -6px 0 18px;
  }
  .role-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px 6px 6px;
    border: 1px solid rgba(26, 26, 26, 0.08);
    border-radius: 999px;
    background: var(--color-surface-pure);
    font-size: 12px;
    font-weight: 800;
  }

  .tabs {
    display: flex;
    gap: var(--space-xs);
    margin-bottom: 20px;
    border-bottom: 2px solid rgba(26, 26, 26, 0.06);
  }
  .tab {
    padding: 10px 20px;
    border: none;
    background: none;
    font-size: var(--text-sm);
    font-weight: 700;
    font-family: inherit;
    color: rgba(26, 26, 26, 0.45);
    cursor: pointer;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    transition: all 0.2s;
    min-height: 44px;
  }
  .tab-icon {
    margin-right: 6px;
    display: inline-flex;
    width: 14px;
    height: 14px;
  }
  .tab:hover { color: var(--color-text-ink); }
  .tab.active {
    color: var(--color-brand-persimmon);
    border-bottom-color: var(--color-brand-persimmon);
  }

  .table-wrap {
    overflow-x: auto;
    border: 1px solid rgba(26, 26, 26, 0.06);
    border-radius: 16px;
    background: var(--color-surface-pure);
  }
  .filter-bar {
    display: grid;
    grid-template-columns: minmax(220px, 1fr) minmax(150px, 190px) minmax(150px, 190px);
    gap: 10px;
    padding: 12px;
    margin-bottom: 14px;
    border: 1px solid rgba(26, 26, 26, 0.06);
    border-radius: 16px;
    background: var(--color-surface-pure);
  }
  .filter-bar.compact {
    grid-template-columns: minmax(180px, 240px);
  }
  .filter-bar label {
    display: grid;
    gap: 6px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.46);
  }
  .filter-bar input,
  .filter-bar select {
    min-height: 42px;
    border: 1px solid rgba(26, 26, 26, 0.1);
    border-radius: 12px;
    background: var(--color-field-mist);
    padding: 0 12px;
    font: inherit;
    color: var(--color-text-ink);
    text-transform: none;
    letter-spacing: normal;
    font-weight: 650;
  }
  .mobile-list {
    display: none;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    font-size: var(--text-sm);
  }
  th {
    text-align: left;
    padding: 12px var(--space-md);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(26, 26, 26, 0.4);
    border-bottom: 1px solid rgba(26, 26, 26, 0.06);
  }
  td {
    padding: 14px var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.04);
  }
  .td-name { font-weight: 700; }
  .td-actions { display: flex; gap: 6px; flex-wrap: wrap; }
  .empty {
    text-align: center;
    color: rgba(26, 26, 26, 0.35);
    padding: var(--space-2xl) var(--space-md);
    font-weight: 600;
  }

  .role-badge {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .role-owner { background: var(--color-error-bg); color: var(--color-brand-persimmon); }
  .role-manager { background: var(--color-info-bg); color: var(--color-info-fg); }
  .role-staff { background: var(--color-success-bg); color: var(--color-success-fg); }

  .status-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 999px;
    margin-right: 6px;
  }
  .status-dot.active { background: var(--color-success-fg); }
  .status-dot.inactive { background: var(--color-kds-muted); }

  .inv-status {
    font-size: var(--text-xs);
    font-weight: 700;
    text-transform: uppercase;
  }
  .inv-pending { color: var(--color-warning-fg); }
  .inv-expired { color: var(--color-error-fg); }
  .resend-count { font-size: 11px; color: rgba(26, 26, 26, 0.4); }

  .action-btn {
    padding: 5px 12px;
    border: 1px solid rgba(26, 26, 26, 0.1);
    border-radius: 8px;
    background: var(--color-surface-pure);
    font-size: var(--text-xs);
    font-weight: 700;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.15s;
    min-height: 44px;
    display: inline-flex;
    align-items: center;
    gap: 6px;
  }
  .action-btn:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }
  .action-btn:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
  .action-btn.danger:hover {
    background: var(--color-error-bg);
    border-color: var(--color-error-fg);
    color: var(--color-error-fg);
  }

  .btn-primary {
    padding: 10px var(--space-lg);
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.2s;
    min-height: 44px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
  }
  .btn-icon {
    width: 16px;
    height: 16px;
    fill: none;
    stroke: currentColor;
    stroke-width: 2.2;
    stroke-linecap: round;
  }
  .icon-svg {
    fill: none;
    stroke: currentColor;
    stroke-width: 2;
    stroke-linecap: round;
    stroke-linejoin: round;
  }
  .icon-label {
    width: 13px;
    height: 13px;
    margin-right: 4px;
  }
  .icon-action {
    width: 13px;
    height: 13px;
    flex-shrink: 0;
  }
  .btn-primary:hover { opacity: 0.9; }
  .btn-primary:disabled { opacity: 0.5; cursor: not-allowed; }
  .btn-primary.danger-primary {
    background: var(--color-error-fg);
  }
  .btn-secondary {
    padding: 10px var(--space-lg);
    background: rgba(26, 26, 26, 0.05);
    color: var(--color-text-ink);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    font-family: inherit;
    cursor: pointer;
    min-height: 44px;
  }

  .alert-error {
    background: var(--color-error-bg);
    border: 1px solid #fecaca;
    color: var(--color-error-fg);
    padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    margin-bottom: var(--space-md);
  }
  .alert-info {
    background: var(--color-info-bg);
    border: 1px solid #bfdbfe;
    color: var(--color-info-fg);
    padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    margin-bottom: var(--space-md);
  }
  .loading {
    text-align: center;
    padding: var(--space-2xl);
    color: rgba(26, 26, 26, 0.4);
    font-weight: 600;
  }

  /* Modals */
  .modal-overlay {
    position: fixed;
    inset: 0;
    z-index: 1000;
    background: rgba(0, 0, 0, 0.4);
    backdrop-filter: blur(4px);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--space-lg);
  }
  .modal {
    background: var(--color-surface-pure);
    border-radius: 20px;
    padding: 28px;
    max-width: 440px;
    width: 100%;
    box-shadow: var(--shadow-lifted);
  }
  .modal h2 {
    font-size: var(--text-xl);
    font-weight: 900;
    margin: 0 0 20px;
  }
  .modal-subtitle {
    margin: -10px 0 18px;
    color: rgba(26, 26, 26, 0.55);
    font-size: var(--text-sm);
  }
  .sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
  }
  .modal-pin-input {
    width: 100%;
    box-sizing: border-box;
    padding: 12px 14px;
    margin-bottom: 12px;
    border-radius: 12px;
    border: 1.5px solid rgba(26, 26, 26, 0.12);
    font-size: 16px;
    font-weight: 700;
    letter-spacing: 0.1em;
    font-family: inherit;
  }
  .modal-form {
    display: grid;
    gap: 10px;
  }
  .modal label {
    display: block;
    margin-bottom: 14px;
    font-size: var(--text-xs);
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: rgba(26, 26, 26, 0.5);
  }
  .label-with-icon {
    display: inline-flex;
    align-items: center;
    gap: 6px;
  }
  .icon-input {
    width: 14px;
    height: 14px;
  }
  .modal input,
  .modal select {
    display: block;
    width: 100%;
    margin-top: 6px;
    padding: 10px 14px;
    border: 1px solid rgba(26, 26, 26, 0.12);
    border-radius: 10px;
    font-size: var(--text-sm);
    font-family: inherit;
    background: var(--color-field-mist);
    min-height: 44px;
  }
  .modal input:focus,
  .modal select:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
  }
  .modal-actions {
    display: flex;
    gap: 10px;
    justify-content: flex-end;
    margin-top: 20px;
  }

  /* Permissions modal */
  .modal-wide { max-width: 680px; }
  .perm-subtitle {
    font-size: var(--text-sm);
    color: rgba(26, 26, 26, 0.5);
    margin: -12px 0 20px;
  }
  .perm-loading {
    text-align: center;
    padding: var(--space-xl);
    color: rgba(26, 26, 26, 0.4);
  }
  .perm-groups {
    max-height: 55vh;
    overflow-y: auto;
    border: 1px solid rgba(26, 26, 26, 0.07);
    border-radius: 12px;
    margin-bottom: var(--space-md);
  }
  .perm-group { border-bottom: 1px solid rgba(26, 26, 26, 0.06); }
  .perm-group:last-child { border-bottom: none; }
  .perm-group-title {
    padding: 8px 14px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(26, 26, 26, 0.35);
    background: rgba(26, 26, 26, 0.02);
  }
  .perm-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 8px 14px;
    gap: var(--space-md);
    border-bottom: 1px solid rgba(26, 26, 26, 0.04);
  }
  .perm-row:last-child { border-bottom: none; }
  .perm-info { display: flex; align-items: center; gap: 8px; flex: 1; min-width: 0; }
  .perm-name { font-size: var(--text-xs); font-weight: 700; font-family: monospace; }
  .perm-tag {
    font-size: 10px;
    font-weight: 700;
    padding: 2px 7px;
    border-radius: 999px;
  }
  .perm-tag.in-role {
    background: var(--color-success-bg);
    color: var(--color-success-fg);
  }
  .perm-controls { display: flex; gap: 4px; flex-shrink: 0; }
  .perm-btn {
    padding: 4px 10px;
    border: 1px solid rgba(26, 26, 26, 0.12);
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
    font-family: inherit;
    background: none;
    cursor: pointer;
    color: rgba(26, 26, 26, 0.5);
    transition: all 0.15s;
  }
  .perm-btn.active {
    background: var(--color-success-bg);
    border-color: var(--color-success-fg);
    color: var(--color-success-fg);
  }
  .perm-btn-deny.active {
    background: var(--color-error-bg);
    border-color: var(--color-error-fg);
    color: var(--color-error-fg);
  }
  .perm-btn:hover:not(.active) {
    border-color: rgba(26, 26, 26, 0.25);
    color: var(--color-text-ink);
  }

  @media (max-width: 1024px) {
    .staff-header {
      flex-direction: column;
      align-items: stretch;
    }
    .staff-header .btn-primary,
    .staff-header .btn-secondary {
      width: 100%;
    }
    .header-actions {
      width: 100%;
    }
    .stats-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .table-wrap {
      display: none;
    }
    .mobile-list {
      display: grid;
      gap: 10px;
    }
    .mobile-card {
      border: 1px solid rgba(26, 26, 26, 0.08);
      border-radius: 14px;
      background: var(--color-surface-pure);
      padding: 12px;
      box-shadow: 0 8px 16px rgba(26, 26, 26, 0.03);
    }
    .mobile-card-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      margin-bottom: 10px;
    }
    .mobile-card-head h3 {
      margin: 0;
      font-size: var(--text-md);
      font-weight: 800;
      overflow-wrap: anywhere;
    }
    .mobile-card dl {
      margin: 0;
      display: grid;
      gap: 8px;
    }
    .mobile-card dl div {
      display: flex;
      align-items: baseline;
      justify-content: space-between;
      gap: 10px;
      border-top: 1px solid rgba(26, 26, 26, 0.05);
      padding-top: 7px;
    }
    .mobile-card dt {
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: rgba(26, 26, 26, 0.45);
      margin: 0;
    }
    .mobile-card dd {
      margin: 0;
      text-align: right;
      overflow-wrap: anywhere;
      font-size: var(--text-sm);
    }
    .mobile-empty {
      border: 1px dashed rgba(26, 26, 26, 0.16);
      border-radius: 14px;
      background: var(--color-surface-pure);
    }
  }

  @media (max-width: 680px) {
    .filter-bar,
    .filter-bar.compact {
      grid-template-columns: 1fr;
    }
    .tabs {
      overflow-x: auto;
      scrollbar-width: thin;
      padding-bottom: 4px;
    }
    .tab {
      white-space: nowrap;
      padding-inline: 14px;
    }
    .stats-grid {
      grid-template-columns: 1fr;
    }
    .modal {
      padding: 20px;
      border-radius: 16px;
    }
    .modal-actions {
      flex-direction: column-reverse;
    }
    .modal-actions .btn-primary,
    .modal-actions .btn-secondary {
      width: 100%;
    }
  }
</style>
