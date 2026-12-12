<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { get } from 'svelte/store';
  import { page } from '$app/stores';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { buildTenantRedirectOrigin, isOwnerRole, shouldBlockAuthRoutesOnHost } from '$lib/utils/host-access';
  import { PERMISSIONS } from '$lib/config/permissions.config';
  import StatusState from '$lib/components/ui/StatusState.svelte';

  let { children } = $props();

  // Auth pages (login, register, etc.) only live on the marketing host (apex or www).
  // On tenant subdomains, render a 404 instead.
  let isSubdomainAccess = $state(false);

  function defaultAppPathForPermissions(perms: unknown): string {
    const p = Array.isArray(perms) ? perms as string[] : [];
    if (p.includes(PERMISSIONS.DASHBOARD_VIEW)) return '/dashboard';
    if (p.includes(PERMISSIONS.ORDERS_CREATE)) return '/point-of-sale';
    if (p.includes(PERMISSIONS.ORDERS_VIEW)) return '/orders';
    if (p.includes(PERMISSIONS.MENU_VIEW)) return '/menus';
    if (p.includes(PERMISSIONS.KDS_VIEW)) return '/kds';
    return '/dashboard';
  }

  onMount(async () => {
    const root = (APP_CONFIG.rootDomain ?? '').trim();
    if (typeof window === 'undefined') return;

    // Block auth pages when not on marketing host (tenant subdomain, wrong host, etc.).
    if (shouldBlockAuthRoutesOnHost(window.location.hostname, root)) {
      isSubdomainAccess = true;
      return;
    }

    // If already authenticated, redirect away from auth screens.
    const token = localStorage.getItem('dd_token');
    if (!token) return;

    const res = await fetch(`${APP_CONFIG.apiBaseUrl}/v1/auth/me`, {
      headers: {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
      },
    });

    if (res.ok) {
      const json = await res.json().catch(() => ({} as Record<string, unknown>));
      const path = String(get(page).url.pathname);
      const isAuthPath =
        path === '/login' ||
        path === '/register' ||
        path === '/forgot-password' ||
        path.startsWith('/reset-password') ||
        path.startsWith('/verify-email');

      if (!isAuthPath) return;

      const role = (json?.user as Record<string, unknown>)?.role as string | undefined;
      const sub =
        (json?.user as Record<string, unknown>)?.branch_subdomain as string | undefined
        ?? (json?.user as Record<string, unknown>)?.tenant_subdomain as string | undefined;
      const fallbackPath = defaultAppPathForPermissions((json?.user as Record<string, unknown>)?.permissions);

      // Non-owner with a subdomain → send to their tenant portal dashboard.
      if (!isOwnerRole(role) && sub) {
        const tenantOrigin = buildTenantRedirectOrigin(sub);
        if (!tenantOrigin) {
          await goto(fallbackPath, { replaceState: true });
          return;
        }
        const target = new URL(tenantOrigin);
        target.pathname = fallbackPath;
        target.search = `?handoff_token=${encodeURIComponent(token)}`;
        // Remove from main domain localStorage — token must only live in
        // the subdomain's localStorage to avoid a post-logout redirect loop.
        localStorage.removeItem('dd_token');
        window.location.replace(target.toString());
        return;
      }

      // Owner → stay on main domain, go to dashboard.
      await goto(fallbackPath, { replaceState: true, invalidateAll: true });
    } else {
      // Token rejected — wipe it so the login form doesn't loop.
      localStorage.removeItem('dd_token');
    }
  });
</script>

{#if isSubdomainAccess}
  <StatusState
    code="404"
    title="Page not found"
    message="Login and registration are only available at the main site address."
    backLabel="Go Back"
    backHref="/"
    homeHref="/"
    homeLabel="Home"
  />
{:else}
  {@render children()}
{/if}
