<script lang="ts">
  import { fly, fade } from 'svelte/transition';
  import { page } from '$app/stores';
  import { currentUser } from '$lib/stores/auth.store';
  import { activeBranch, branches, switchBranch } from '$lib/stores/branch.store';
  import type { Branch } from '$lib/types';

  let open = false;

  $: isOwner = $currentUser?.role === 'owner';
  $: hasManyBranches = $branches.length > 1;
  $: isDashboard =
    String($page.url.pathname) === '/dashboard' || String($page.url.pathname) === '/';

  $: visible = isOwner && hasManyBranches && !isDashboard;

  async function select(b: Branch) {
    if (b.id === $activeBranch?.id) { open = false; return; }
    open = false;
    await switchBranch(b);
  }

  function handleClickOutside(e: MouseEvent) {
    const target = e.target as HTMLElement;
    if (!target.closest('.branch-switcher')) open = false;
  }
</script>

<svelte:window on:click={handleClickOutside} />

{#if visible}
  <div class="branch-switcher" in:fly={{ y: 8, duration: 250 }}>
    <button
      type="button"
      class="bs-trigger"
      aria-label="Switch branch"
      aria-haspopup="menu"
      aria-expanded={open}
      on:click|stopPropagation={() => (open = !open)}
    >
      <svg class="bs-pin" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
        <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/>
      </svg>

    </button>

    {#if open}
      <div
        class="bs-dropdown"
        in:fly={{ y: -6, duration: 180 }}
        out:fade={{ duration: 100 }}
        role="menu"
        tabindex="-1"
        on:pointerdown|stopPropagation
        on:keydown|stopPropagation
      >
        <div class="bs-dd-title">Switch Location</div>
        {#each $branches as b (b.id)}
          <button
            class="bs-dd-item"
            class:bs-dd-item--active={b.id === $activeBranch?.id}
            on:click={() => select(b)}
          >
            <span class="bs-dd-dot"></span>
            <span class="bs-dd-name">{b.name}</span>
            {#if b.id === $activeBranch?.id}
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
            {/if}
          </button>
        {/each}
      </div>
    {/if}
  </div>
{/if}

<style>
  @media print {
    .branch-switcher {
      display: none !important;
    }
  }

  .branch-switcher {
    position: relative;
    z-index: 1;
  }

  .bs-trigger {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 9px 16px;
    min-height: 44px;
    background: linear-gradient(165deg, var(--color-nav-slate) 0%, var(--color-nav-slate-deep) 100%);
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 999px;
    cursor: pointer;
    font-family: inherit;
    color: var(--color-text-inverse);
    transition: background 0.18s ease, filter 0.18s ease;
  }
  .bs-trigger:hover {
    background: linear-gradient(165deg, var(--color-nav-slate-deep) 0%, #141c24 100%);
    filter: brightness(1.04);
  }

  .bs-pin { color: var(--color-brand-persimmon); flex-shrink: 0; }

  .bs-dropdown {
    position: absolute;
    bottom: calc(100% + 8px);
    top: auto;
    left: 0;
    min-width: 230px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    box-shadow: 0 12px 40px rgba(0, 0, 0, 0.12);
    padding: 6px;
    overflow: hidden;
  }

  .bs-dd-title {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    padding: 8px 10px 6px;
  }

  .bs-dd-item {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    padding: 10px 12px;
    border: none;
    background: none;
    font-size: 13px;
    font-weight: 700;
    color: var(--color-text-ink);
    cursor: pointer;
    border-radius: 10px;
    font-family: inherit;
    transition: background 0.12s;
    text-align: left;
  }
  .bs-dd-item:hover { background: var(--color-hover-lift); }
  .bs-dd-item--active {
    background: var(--color-error-bg);
    color: var(--color-brand-persimmon);
  }
  .bs-dd-item--active .bs-dd-dot { background: var(--color-brand-persimmon); }

  .bs-dd-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--color-stroke-sand);
    flex-shrink: 0;
  }
  .bs-dd-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

  @media (max-width: 640px) {
    .bs-trigger { padding: 8px 12px; min-height: 42px; }
  }
</style>
