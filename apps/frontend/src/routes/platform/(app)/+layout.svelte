<script lang="ts">
  import { onMount } from 'svelte';
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import { platformService } from '$lib/services/platform.service';
  import { currentAdmin, adminReady } from '$lib/stores/platform.store';
  import { clearPlatformToken } from '$lib/services/platform-api';
  import type { ImpersonationLogRecord } from '$lib/services/platform.service';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';

  let { children } = $props();

  let activeImpersonation = $state<ImpersonationLogRecord | null>(null);
  let loading = $state(true);

  const NAV = [
    { href: '/platform',                  label: 'Dashboard' },
    { href: '/platform/tenants',          label: 'Tenants' },
    { href: '/platform/whitelist',         label: 'Whitelist' },
    { href: '/platform/plans',            label: 'Plans' },
    { href: '/platform/impersonations',   label: 'Impersonation' },
    { href: '/platform/audit',            label: 'Audit' },
    { href: '/platform/feedback-reports', label: 'Feedback' },
    { href: '/platform/settings',         label: 'Settings' },
    { href: '/platform/security',         label: 'Security' },
  ];

  onMount(async () => {
    try {
      const res = await platformService.me();
      currentAdmin.set(res.admin);
      adminReady.set(true);
      const imp = await platformService.activeImpersonation();
      activeImpersonation = imp.log;
    } catch {
      // platform-api handles 401 redirect automatically
    } finally {
      loading = false;
    }
  });

  async function handleLogout() {
    try {
      await platformService.logout();
    } catch {
      clearPlatformToken();
    }
    currentAdmin.set(null);
    adminReady.set(false);
    await goto('/platform/login');
  }

  async function endImpersonation() {
    if (!activeImpersonation) return;
    try {
      await platformService.endImpersonation(activeImpersonation.id);
      activeImpersonation = null;
    } catch (e) {
      console.error(e);
    }
  }

  function isActive(href: string): boolean {
    const path = $page.url.pathname as string;
    if (href === '/platform') return path === '/platform';
    return path.startsWith(href);
  }
</script>

<div class="platform-shell">
  <header class="topbar">
    <div class="brand">
      <AppBrandLogo variant="horizontal" class="platform-header-logo" alt="DigiDining" />
      <span class="badge">Platform</span>
    </div>

    <nav class="nav">
      {#each NAV as link}
        <a href={link.href} class:active={isActive(link.href)}>{link.label}</a>
      {/each}
    </nav>

    <div class="user">
      {#if $currentAdmin}
        <span class="email">{$currentAdmin.email}</span>
      {/if}
      <button class="btn-logout" onclick={handleLogout}>Logout</button>
    </div>
  </header>

  {#if activeImpersonation}
    <div class="banner">
      <div>
        <strong>Impersonating user #{activeImpersonation.target_user_id}</strong>
        <span>— reason: {activeImpersonation.reason ?? 'n/a'}</span>
        <span>— tenant {activeImpersonation.tenant?.name ?? activeImpersonation.tenant_id}</span>
      </div>
      <button class="btn-end" onclick={endImpersonation}>End session</button>
    </div>
  {/if}

  <main class="content">
    {#if loading}
      <p class="muted">Loading…</p>
    {:else}
      {@render children()}
    {/if}
  </main>
</div>

<style>
  .platform-shell {
    min-height: 100vh;
    background: #0b1220;
    color: #e4e7ec;
    font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
  }
  .topbar {
    display: flex;
    align-items: center;
    gap: 2rem;
    padding: 0.9rem 1.5rem;
    background: #0f172a;
    border-bottom: 1px solid #1e293b;
    position: sticky;
    top: 0;
    z-index: 10;
  }
  .brand {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex-shrink: 0;
  }
  :global(.platform-header-logo) {
    height: 28px;
    width: auto;
    max-width: min(200px, 40vw);
    object-fit: contain;
  }
  .brand .badge {
    margin-left: 0.4rem; background: #1e293b; color: #94a3b8;
    font-size: 0.7rem; padding: 2px 6px; border-radius: 4px;
    text-transform: uppercase; letter-spacing: 0.8px;
  }
  .nav { display: flex; gap: 0.4rem; flex: 1; }
  .nav a {
    color: #94a3b8; text-decoration: none; padding: 0.4rem 0.85rem;
    border-radius: 6px; font-size: 0.95rem; transition: background 0.15s;
  }
  .nav a:hover { background: #1e293b; color: #e4e7ec; }
  .nav a.active { background: #1e293b; color: #fff; }
  .user { display: flex; align-items: center; gap: 0.8rem; }
  .email { color: #94a3b8; font-size: 0.9rem; }
  .btn-logout {
    background: transparent; color: #94a3b8; border: 1px solid #334155;
    padding: 0.35rem 0.85rem; border-radius: 6px; cursor: pointer;
  }
  .btn-logout:hover { color: #fff; background: #1e293b; }
  .banner {
    background: #7c2d12; color: #fff7ed;
    padding: 0.7rem 1.5rem;
    display: flex; align-items: center; justify-content: space-between;
    gap: 1rem; border-bottom: 1px solid #9a3412;
  }
  .btn-end {
    background: #fff7ed; color: #7c2d12; border: none;
    padding: 0.35rem 0.85rem; border-radius: 6px; cursor: pointer;
    font-weight: 600;
  }
  .content { padding: 1.6rem 2rem; max-width: 1200px; margin: 0 auto; }
  .muted { color: #64748b; }
</style>
