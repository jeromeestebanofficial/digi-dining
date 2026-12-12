<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { page } from '$app/stores';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { currentUser, authReady } from '$lib/stores/auth.store';
  import { setBranchList, setActiveBranch, getStoredActiveBranchId, pickActiveBranch } from '$lib/stores/branch.store';
  import type { AuthUser, Branch } from '$lib/types';
  import { buildTenantRedirectOrigin, isOwnerRole } from '$lib/utils/host-access';
  import { PERMISSIONS } from '$lib/config/permissions.config';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  let status: 'loading' | 'error' = 'loading';
  let errorMessage = '';

  const ERROR_MESSAGES: Record<string, string> = {
    oauth_failed:        'Google sign-in failed. Please try again.',
    no_account:          'No DigiDining account found for this Google address. Please register first.',
    account_deactivated: 'Your account has been deactivated. Please contact your administrator.',
  };

  function defaultAppPathForPermissions(perms: string[] | undefined): string {
    const p = perms ?? [];
    if (p.includes(PERMISSIONS.DASHBOARD_VIEW)) return '/dashboard';
    if (p.includes(PERMISSIONS.ORDERS_CREATE)) return '/point-of-sale';
    if (p.includes(PERMISSIONS.ORDERS_VIEW)) return '/orders';
    if (p.includes(PERMISSIONS.MENU_VIEW)) return '/menus';
    if (p.includes(PERMISSIONS.KDS_VIEW)) return '/kds';
    return '/dashboard';
  }

  onMount(async () => {
    const params = $page.url.searchParams;
    const token = params.get('token');
    const error = params.get('error');

    if (error || !token) {
      status = 'error';
      errorMessage = ERROR_MESSAGES[error ?? ''] ?? 'Google sign-in failed. Please try again.';
      return;
    }

    localStorage.setItem('dd_token', token);

    try {
      const res = await fetch(`${API}/v1/auth/session`, {
        headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
      });

      if (!res.ok) throw new Error('Session load failed.');

      const json = await res.json().catch(() => ({}));

      if (json.user) {
        currentUser.set(json.user as AuthUser);
        const list: Branch[] = Array.isArray(json.data) ? json.data : [];
        setBranchList(list);
        const selected = pickActiveBranch(list, (json.user as AuthUser).branch_id, getStoredActiveBranchId());
        setActiveBranch(selected);
        authReady.set(true);
      }

      const userRole = (json?.user as any)?.role as string | undefined;
      const portalSubdomain =
        ((json?.user as any)?.branch_subdomain as string | undefined)
        ?? ((json?.user as any)?.tenant_subdomain as string | undefined);
      const fallbackPath = defaultAppPathForPermissions((json?.user as any)?.permissions as string[] | undefined);

      if (!isOwnerRole(userRole)) {
        const tenantOrigin = buildTenantRedirectOrigin(portalSubdomain);
        if (tenantOrigin) {
          localStorage.removeItem('dd_token');
          window.location.href = `${tenantOrigin}${fallbackPath}?handoff_token=${encodeURIComponent(token)}`;
          return;
        }
      }

      await goto(fallbackPath, { replaceState: true });
    } catch {
      status = 'error';
      errorMessage = 'Failed to complete sign-in. Please try again.';
      localStorage.removeItem('dd_token');
    }
  });
</script>

<svelte:head><title>Signing in… | DigiDining</title></svelte:head>

<div class="shell">
  {#if status === 'loading'}
    <div class="card">
      <div class="spinner"></div>
      <p class="msg">Completing Google sign-in…</p>
    </div>
  {:else}
    <div class="card">
      <div class="error-icon">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
      </div>
      <p class="msg error">{errorMessage}</p>
      <a href="/login" class="back-link">Back to sign in</a>
    </div>
  {/if}
</div>

<style>
  .shell {
    position: fixed;
    inset: 0;
    background: #F0EEE9;
    display: flex;
    align-items: center;
    justify-content: center;
    font-family: inherit;
  }

  .card {
    background: #fff;
    border: 1px solid rgba(26,26,26,0.08);
    border-radius: 24px;
    padding: 48px 40px;
    max-width: 400px;
    width: 90%;
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 20px;
    box-shadow: 0 20px 50px rgba(0,0,0,0.07);
  }

  .spinner {
    width: 36px;
    height: 36px;
    border: 3px solid rgba(227,66,52,0.15);
    border-top-color: #E34234;
    border-radius: 50%;
    animation: spin 0.7s linear infinite;
  }
  @keyframes spin { to { transform: rotate(360deg); } }

  .error-icon { color: #E34234; }

  .msg {
    font-size: 15px;
    font-weight: 600;
    color: rgba(26,26,26,0.65);
    margin: 0;
    line-height: 1.5;
  }
  .msg.error { color: #E34234; }

  .back-link {
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: #E34234;
    text-decoration: none;
  }
  .back-link:hover { text-decoration: underline; }
</style>
