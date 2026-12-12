<script lang="ts">
  import { fade, fly, scale, slide } from 'svelte/transition';
  import { flip } from 'svelte/animate';
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { branchService } from '$lib/services/branch.service';
  import type { Branch } from '$lib/types';
  import { activeBranch, switchBranch } from '$lib/stores/branch.store';
  import { currentUser, userCan } from '$lib/stores/auth.store';
  import { PERMISSIONS } from '$lib/config/permissions.config';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';

  // --- BRANCH DATA ---
  let searchQuery = "";
  let branches: Branch[] = [];
  let isLoading = true;
  let loadError = '';
  let deletingId: string | null = null;
  let showDeleteModal = false;
  let deleteTargetBranch: Branch | null = null;
  let deletePassword = '';
  let deleteError = '';

  onMount(async () => {
    await loadBranches();
  });

  async function loadBranches() {
    isLoading = true;
    loadError = '';
    try {
      const res = await branchService.getAll();
      branches = res.data ?? [];
    } catch (e: any) {
      loadError = e?.message ?? 'Failed to load branches.';
    } finally {
      isLoading = false;
    }
  }

  // --- UI LOGIC ---
  $: filteredBranches = branches.filter((b) =>
    b.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
    b.city.toLowerCase().includes(searchQuery.toLowerCase())
  );
  $: canCreateBranch = $currentUser != null && userCan(PERMISSIONS.BRANCHES_CREATE);
  $: canUpdateBranch = $currentUser != null && userCan(PERMISSIONS.BRANCHES_UPDATE);

  function getStatus(branch: Branch) {
    return branch.is_active ? 'Open' : 'Closed';
  }

  function googleMapsUrl(lat: number, lng: number): string {
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${lat},${lng}`)}`;
  }

  async function selectBranch(branch: Branch) {
    await switchBranch(branch);
  }

  function openDeleteModal(branch: Branch) {
    if (branches.length <= 1) return;
    deleteTargetBranch = branch;
    deletePassword = '';
    deleteError = '';
    showDeleteModal = true;
  }

  function closeDeleteModal() {
    if (deletingId) return;
    showDeleteModal = false;
    deleteTargetBranch = null;
    deletePassword = '';
    deleteError = '';
  }

  async function deleteBranch() {
    if (!deleteTargetBranch) return;
    const target = deleteTargetBranch;
    if (!deletePassword.trim()) {
      deleteError = 'Please enter your password to confirm deletion.';
      return;
    }
    deletingId = target.id;
    try {
      await branchService.delete(target.id, deletePassword.trim());
      branches = branches.filter((b) => b.id !== target.id);
      if ($activeBranch?.id === target.id) {
        await switchBranch(branches[0] ?? null);
      }
      closeDeleteModal();
    } catch (e: any) {
      deleteError = e?.message ?? 'Failed to delete branch.';
    } finally {
      deletingId = null;
    }
  }
</script>

<div class="branch-viewport app-page-shell">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
  </button>

  <main class="scroll-container">
    <div class="bento-canvas">

      <section class="insight-card bento-item">
        <div class="insight-main">
            <div class="title-cluster">
                <span class="kicker">System Overview</span>
                <h1>Branch Network</h1>
            </div>
            <div class="main-stat">
                <span class="main-stat-label">Total Branches</span>
                <div class="value">{branches.length}</div>
            </div>
        </div>
        <div class="insight-grid">
            <div class="mini-stat">
                <span class="s-label">Active Sites</span>
                <span class="s-value">{branches.filter((b) => b.is_active).length}</span>
            </div>
            <div class="mini-stat">
                <span class="s-label">Countries</span>
                <span class="s-value">{new Set(branches.map((b) => b.country)).size}</span>
            </div>
        </div>
      </section>

      <section class="filter-card bento-item">
        <div class="search-wrapper">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
            <input type="text" placeholder="Quick search..." bind:value={searchQuery} />
        </div>
        <div class="quick-actions">
            <button class="btn-ghost" on:click={() => goto('/reports/sales')}>Sales Report</button>
            <button class="btn-ghost" on:click={() => goto('/settings/tenant')}>Tenant Settings</button>
            {#if canCreateBranch}
              <button class="btn-solid-dark" on:click={() => goto('/branch/create')}>+ New Branch</button>
            {/if}
        </div>
      </section>

      {#if isLoading}
        <section class="bento-item">
          <div class="sk-branch__grid">
            {#each { length: 4 } as _}
              <div class="sk-surface"><div class="sk sk-card" style="height:160px"></div></div>
            {/each}
          </div>
        </section>
      {:else if loadError}
        <section class="bento-item app-state error">{loadError}</section>
      {:else if filteredBranches.length === 0}
        <section class="bento-item app-state empty">No branches found.</section>
      {:else}

      {#each filteredBranches as branch, i (branch.id)}
        <div 
            class="branch-node bento-item {getStatus(branch).toLowerCase()}"
            in:fly={{ y: 20, duration: 400, delay: i * 100 }}
        >
            <div class="node-top">
                <div class="node-identity">
                    <span class="id-badge">{branch.id.slice(0, 8).toUpperCase()}</span>
                    <h3>{branch.name}</h3>
                </div>
                <div class="node-status">
                    <span class="status-pill">{getStatus(branch)}</span>
                </div>
            </div>

            <div class="node-content">
                <div class="revenue-row">
                    <span class="revenue-row-label">Location</span>
                    <div class="rev-val">{branch.city}</div>
                </div>

                <div class="detail-list">
                    <div class="detail-item">
                      <span class="detail-key">Address</span>
                      <span class="detail-val" title={branch.address}>{branch.address || '—'}</span>
                    </div>
                    <div class="detail-item">
                      <span class="detail-key">Map</span>
                      <span class="detail-val">
                        {#if branch.latitude != null && branch.longitude != null}
                          <a href={googleMapsUrl(branch.latitude, branch.longitude)} target="_blank" rel="noreferrer">Open map</a>
                        {:else}
                          —
                        {/if}
                      </span>
                    </div>
                    <div class="detail-item">
                      <span class="detail-key">Phone</span>
                      <span class="detail-val">{branch.phone?.trim() ? branch.phone : '—'}</span>
                    </div>
                    <div class="detail-item">
                      <span class="detail-key">Email</span>
                      <span class="detail-val">{branch.email?.trim() ? branch.email : '—'}</span>
                    </div>
                </div>

                <div class="health-gauge">
                    <div class="gauge-label">
                        <span>Timezone</span>
                        <span>{branch.timezone}</span>
                    </div>
                    <div class="gauge-track">
                        <div class="gauge-fill" style="width: {branch.is_active ? '100%' : '20%'}"></div>
                    </div>
                </div>

                <div class="meta-grid">
                    <div class="meta-box">
                        <span class="m-icon" aria-hidden="true"><AppStrokeIcon name="globe" size={20} strokeWidth={2} /></span>
                        <div class="m-data"><b>{branch.country}</b> Country</div>
                    </div>
                    <div class="meta-box">
                        <span class="m-icon" aria-hidden="true"><AppStrokeIcon name="arrows-exchange" size={20} strokeWidth={2} /></span>
                        <div class="m-data"><b>{branch.currency}</b> Currency</div>
                    </div>
                </div>
            </div>

            <div class="node-footer">
                <button
                  class="btn-action secondary"
                  class:is-selected={$activeBranch?.id === branch.id}
                  on:click={() => selectBranch(branch)}
                  disabled={$activeBranch?.id === branch.id}
                >
                  {$activeBranch?.id === branch.id ? 'Selected' : 'Select'}
                </button>
                <button class="btn-action primary" on:click={() => goto('/point-of-sale')}>POS</button>
                {#if canUpdateBranch}
                  <button class="btn-action icon-btn" title="Edit branch" on:click={() => goto(`/branch/${branch.id}`)}>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                  </button>
                  <button
                    class="btn-action icon-btn danger-ghost"
                    title={branches.length <= 1 ? 'At least one branch is required' : 'Delete branch'}
                    on:click={() => openDeleteModal(branch)}
                    disabled={branches.length <= 1}
                  >
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                  </button>
                {/if}
            </div>
        </div>
      {/each}
      {/if}
    </div>
  </main>
</div>

{#if showDeleteModal && deleteTargetBranch}
  <button type="button" class="delete-modal-backdrop" on:click={closeDeleteModal} aria-label="Close delete modal"></button>
  <div class="delete-modal-wrap">
    <div class="delete-modal" role="dialog" aria-modal="true" aria-label="Confirm branch deletion" tabindex="-1">
      <h3>Delete branch</h3>
      <p>
        You are about to delete <strong>{deleteTargetBranch.name}</strong>. This action cannot be undone.
        Enter your password to continue.
      </p>
      <label class="delete-modal-label" for="delete-password">Password</label>
      <input
        id="delete-password"
        class="delete-modal-input"
        type="password"
        bind:value={deletePassword}
        placeholder="Enter your account password"
      />
      {#if deleteError}
        <p class="delete-modal-error">{deleteError}</p>
      {/if}
      <div class="delete-modal-actions">
        <button class="btn-action secondary" on:click={closeDeleteModal} disabled={!!deletingId}>Cancel</button>
        <button class="btn-action danger" on:click={deleteBranch} disabled={!!deletingId}>
          {deletingId ? 'Deleting...' : 'Delete Branch'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  /* ── Viewport ─────────────────────────────────── */
  .branch-viewport {
    height: 100vh;
    width: 100vw;
    display: flex;
    flex-direction: column;
    background: var(--color-canvas-bone);
  }

  .scroll-container {
    flex: 1;
    overflow-y: auto;
    padding: var(--space-xl) var(--space-xl) 56px;
  }

  .bento-canvas {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: var(--space-md);
    max-width: 1120px;
    margin: 0 auto;
  }

  /* ── Insight Card (full-width hero) ───────────── */
  .insight-card {
    grid-column: 1 / -1;
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    display: flex;
    justify-content: space-between;
    align-items: center;
    border: none;
    position: relative;
    overflow: hidden;
  }

  .insight-card::after {
    content: '';
    position: absolute;
    top: -50%;
    right: -10%;
    width: 300px;
    height: 300px;
    background: var(--color-brand-persimmon);
    filter: blur(120px);
    opacity: 0.2;
    pointer-events: none;
  }

  .insight-card h1 {
    font-size: clamp(32px, 4vw, 42px);
    font-weight: 900;
    margin: 4px 0 12px;
    letter-spacing: -1px;
  }

  .main-stat .main-stat-label {
    font-size: var(--text-sm);
    font-weight: 700;
    opacity: 0.5;
    display: block;
  }

  .main-stat .value {
    font-size: 34px;
    font-weight: 900;
    color: var(--color-brand-persimmon);
  }

  .insight-grid {
    display: flex;
    gap: 20px;
  }

  .mini-stat {
    background: rgba(255,255,255,0.06);
    padding: 14px 18px;
    border-radius: var(--radius-bento-lg);
    text-align: center;
    border: 1px solid rgba(255,255,255,0.1);
  }

  .s-label {
    display: block;
    font-size: 11px;
    font-weight: 800;
    opacity: 0.6;
    margin-bottom: 5px;
    text-transform: uppercase;
    letter-spacing: 1px;
  }

  .s-value {
    font-size: var(--text-2xl);
    font-weight: 900;
  }

  /* ── Filter Card ──────────────────────────────── */
  .filter-card {
    grid-column: span 1;
    display: flex;
    flex-direction: column;
    gap: 12px;
    background: rgba(255,255,255,0.7);
    backdrop-filter: blur(10px);
  }

  .search-wrapper {
    background: var(--color-surface-pure);
    border-radius: var(--radius-bento-md);
    padding: 0 20px;
    display: flex;
    align-items: center;
    gap: 12px;
    height: 48px;
    border: 2px solid var(--color-stroke-sand);
    transition: 0.2s;
  }

  .search-wrapper:focus-within {
    border-color: var(--color-brand-persimmon);
  }

  .search-wrapper input {
    background: transparent;
    border: none;
    outline: none;
    font-weight: 700;
    width: 100%;
    font-family: inherit;
    font-size: var(--text-base);
  }

  .quick-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
  }

  .btn-ghost {
    flex: 1 1 140px;
    padding: 10px;
    border-radius: 12px;
    border: 2px solid var(--color-stroke-sand);
    background: transparent;
    font-weight: 800;
    cursor: pointer;
    font-size: var(--text-xs);
    font-family: inherit;
    color: var(--color-text-ink);
    transition: 0.2s;
    min-height: 40px;
  }

  .btn-ghost:hover {
    border-color: var(--color-text-ink);
  }

  .btn-solid-dark {
    flex: 1 1 160px;
    padding: 10px 12px;
    border-radius: 12px;
    border: none;
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    font-weight: 800;
    cursor: pointer;
    font-size: var(--text-xs);
    font-family: inherit;
    transition: 0.2s;
    min-height: 40px;
  }

  .btn-solid-dark:hover {
    background: var(--color-brand-persimmon);
  }

  /* ── Branch Node Card ─────────────────────────── */
  .branch-node {
    display: flex;
    flex-direction: column;
    position: relative;
    transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
  }

  .branch-node:hover {
    transform: translateY(-4px);
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 18px 36px rgba(0,0,0,0.06);
  }

  .node-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 16px;
  }

  .id-badge {
    font-size: 10px;
    font-weight: 900;
    background: var(--color-field-mist);
    padding: 5px 10px;
    border-radius: var(--space-sm);
    color: var(--color-text-pebble);
    text-transform: uppercase;
  }

  .node-identity h3 {
    font-size: var(--text-xl);
    font-weight: 900;
    margin: 8px 0 0;
  }

  .status-pill {
    padding: 6px 14px;
    border-radius: var(--radius-bento-sm);
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.5px;
  }

  .open .status-pill  { background: var(--color-success-bg); color: var(--color-success-fg); }
  .busy .status-pill  { background: var(--color-error-bg);   color: var(--color-error-fg); }
  .closed .status-pill { background: var(--color-field-mist); color: var(--color-text-pebble); }

  .node-content { flex: 1; }

  .rev-val {
    font-size: var(--text-2xl);
    font-weight: 900;
    color: var(--color-text-ink);
    margin-top: 5px;
  }

  .revenue-row .revenue-row-label {
    font-size: 11px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    display: block;
  }

  .detail-list {
    margin-top: 10px;
    display: grid;
    grid-template-columns: 1fr;
    gap: 7px;
  }
  .detail-item {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    border-bottom: 1px dashed rgba(26, 26, 26, 0.08);
    padding-bottom: 5px;
  }
  .detail-key {
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.05em;
    flex-shrink: 0;
  }
  .detail-val {
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-ink);
    text-align: right;
    min-width: 0;
    overflow-wrap: anywhere;
  }

  /* ── Health Gauge ─────────────────────────────── */
  .health-gauge { margin: 25px 0; }
  .health-gauge { margin: 16px 0; }

  .gauge-label {
    display: flex;
    justify-content: space-between;
    font-size: var(--text-xs);
    font-weight: 800;
    margin-bottom: var(--space-sm);
    color: var(--color-text-pebble);
  }

  .gauge-track {
    height: 8px;
    background: var(--color-field-mist);
    border-radius: 10px;
    overflow: hidden;
  }

  .gauge-fill {
    height: 100%;
    background: linear-gradient(90deg, var(--color-brand-persimmon), var(--color-primary-400));
    border-radius: 10px;
    transition: width 1s ease-out;
  }

  /* ── Meta Grid ────────────────────────────────── */
  .meta-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
  }

  .meta-box {
    background: var(--color-field-mist);
    padding: 11px;
    border-radius: var(--radius-bento-md);
    display: flex;
    align-items: center;
    gap: 10px;
  }

  .m-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    color: var(--color-text-pebble);
  }

  .m-data {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
  }

  .m-data b { color: var(--color-text-ink); }

  /* ── Node Footer Actions ──────────────────────── */
  .node-footer {
    margin-top: 18px;
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    align-items: center;
  }

  .btn-action {
    padding: 10px 12px;
    border-radius: var(--radius-bento-sm);
    border: none;
    font-weight: 800;
    font-size: var(--text-sm);
    font-family: inherit;
    cursor: pointer;
    transition: 0.2s;
    min-height: 38px;
    flex: 1;
  }

  .btn-action.primary {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    box-shadow: 0 8px 20px rgba(227, 66, 52, 0.2);
  }

  .btn-action.secondary {
    background: var(--color-field-mist);
    color: var(--color-text-ink);
  }
  .btn-action.secondary.is-selected {
    background: rgba(16, 185, 129, 0.16);
    color: #047857;
    border: 1px solid rgba(4, 120, 87, 0.28);
    cursor: default;
  }

  .btn-action.danger {
    background: var(--color-error-bg);
    color: var(--color-error-fg);
    flex: none;
  }

  .btn-action.icon-btn {
    flex: none;
    width: 44px;
    padding: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }

  .btn-action.icon-btn:hover {
    background: var(--color-stroke-sand);
    color: var(--color-text-ink);
  }
  .btn-action:disabled {
    opacity: 0.5;
    cursor: not-allowed;
    pointer-events: none;
  }

  .btn-action.danger-ghost {
    background: transparent;
    border: 1.5px solid var(--color-stroke-sand);
    color: var(--color-text-pebble);
  }

  .btn-action.danger-ghost:hover {
    background: var(--color-error-bg);
    border-color: var(--color-error-fg);
    color: var(--color-error-fg);
  }

  .btn-action:active { transform: scale(0.96); }

  .delete-modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.45);
    border: none;
    padding: 0;
    cursor: pointer;
    z-index: 200;
  }
  .delete-modal-wrap {
    position: fixed;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    pointer-events: none;
    z-index: 201;
    padding: 16px;
  }
  .delete-modal {
    width: min(520px, 100%);
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    padding: 18px;
    box-shadow: 0 16px 42px rgba(15, 23, 42, 0.25);
    pointer-events: auto;
  }
  .delete-modal h3 {
    margin: 0 0 8px;
    font-size: var(--text-lg);
    font-weight: 900;
  }
  .delete-modal p {
    margin: 0 0 12px;
    color: var(--color-text-pebble);
    font-size: var(--text-sm);
    line-height: 1.5;
  }
  .delete-modal-label {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    display: block;
    margin-bottom: 6px;
    text-transform: uppercase;
    letter-spacing: 0.05em;
  }
  .delete-modal-input {
    width: 100%;
    min-height: 42px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    padding: 10px 12px;
    font-family: inherit;
    font-size: var(--text-sm);
    box-sizing: border-box;
  }
  .delete-modal-input:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
  }
  .delete-modal-error {
    margin: 8px 0 0;
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-error-fg);
  }
  .delete-modal-actions {
    margin-top: 14px;
    display: flex;
    gap: 10px;
    justify-content: flex-end;
  }

  /* ── Responsive ───────────────────────────────── */
  @media (max-width: 900px) {
    .scroll-container { padding: var(--space-lg) var(--space-md) 40px; }
    .insight-card { flex-direction: column; align-items: flex-start; gap: 20px; }
    .bento-canvas { grid-template-columns: 1fr; }
    .quick-actions { width: 100%; }
    .btn-ghost, .btn-solid-dark { flex: 1 1 calc(50% - 6px); }
    .node-footer .btn-action.secondary,
    .node-footer .btn-action.primary {
      flex: 1 1 calc(50% - 6px);
    }
    .node-footer .btn-action.icon-btn {
      flex: 0 0 40px;
      width: 40px;
      min-height: 40px;
    }
  }

  @media (max-width: 640px) {
    .insight-grid { width: 100%; }
    .mini-stat { flex: 1; }
    .btn-ghost, .btn-solid-dark { flex: 1 1 100%; }
    .meta-grid { grid-template-columns: 1fr; }
    .gauge-label { gap: 10px; }
    .gauge-label span:last-child {
      max-width: 65%;
      text-align: right;
      overflow-wrap: anywhere;
    }
    .detail-item {
      flex-direction: column;
      align-items: flex-start;
      gap: 3px;
    }
    .detail-val { text-align: left; width: 100%; }
    .node-footer .btn-action.secondary,
    .node-footer .btn-action.primary {
      flex: 1 1 100%;
    }
    .node-footer .btn-action.icon-btn {
      flex: 0 0 40px;
      width: 40px;
      min-height: 40px;
    }
  }

  .sk-branch__grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: var(--space-md);
  }
  .sk-surface {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    padding: var(--space-lg);
  }
  .sk {
    background: linear-gradient(
      90deg,
      var(--color-field-mist) 25%,
      var(--color-surface-pure) 37%,
      var(--color-field-mist) 63%
    );
    background-size: 400% 100%;
    animation: sk-shimmer 1.2s ease infinite;
  }
  .sk-card {
    height: 110px;
    border-radius: var(--radius-bento-sm);
  }
  @keyframes sk-shimmer {
    0% {
      background-position: 100% 0;
    }
    100% {
      background-position: -100% 0;
    }
  }
</style>
