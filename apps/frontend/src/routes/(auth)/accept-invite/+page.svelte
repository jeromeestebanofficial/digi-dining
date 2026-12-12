<script lang="ts">
  import { onMount } from 'svelte';
  import { fly, fade } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { page } from '$app/stores';
  import { APP_CONFIG } from '$lib/config/app.config';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import { buildTenantRedirectOrigin, isOwnerRole } from '$lib/utils/host-access';
  import { PERMISSIONS } from '$lib/config/permissions.config';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  let token = '';
  let name = '';
  let password = '';
  let passwordConfirmation = '';
  let loading = false;
  let error = '';
  let success = false;

  $: canSubmit = name.length >= 2 && password.length >= 8 && password === passwordConfirmation;

  function defaultAppPathForPermissions(perms: string[] | undefined): string {
    const p = perms ?? [];
    if (p.includes(PERMISSIONS.DASHBOARD_VIEW)) return '/dashboard';
    if (p.includes(PERMISSIONS.ORDERS_CREATE)) return '/point-of-sale';
    if (p.includes(PERMISSIONS.ORDERS_VIEW)) return '/orders';
    if (p.includes(PERMISSIONS.MENU_VIEW)) return '/menus';
    if (p.includes(PERMISSIONS.KDS_VIEW)) return '/kds';
    return '/dashboard';
  }

  onMount(() => {
    token = $page.url.searchParams.get('token') ?? '';
    if (!token) {
      error = 'Invalid invitation link. Please check the URL from your email.';
    }
  });

  async function handleAccept() {
    if (!canSubmit || loading) return;
    loading = true;
    error = '';
    try {
      const res = await fetch(`${API}/v1/auth/accept-invitation`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          token,
          name,
          password,
          password_confirmation: passwordConfirmation,
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) {
        throw new Error(json.message ?? json.errors?.token?.[0] ?? 'Failed to accept invitation.');
      }

      localStorage.setItem('dd_token', json.token);
      success = true;
      const userRole = json?.user?.role as string | undefined;
      const portalSubdomain =
        (json?.user?.branch_subdomain as string | undefined)
        ?? (json?.user?.tenant_subdomain as string | undefined);
      const fallbackPath = defaultAppPathForPermissions(json?.user?.permissions as string[] | undefined);

      setTimeout(() => {
        // Invited users are non-owner by design; force to tenant subdomain.
        if (!isOwnerRole(userRole)) {
          const tenantOrigin = buildTenantRedirectOrigin(portalSubdomain);
          if (tenantOrigin) {
            // Remove from main domain localStorage — token must only live in
            // the subdomain's localStorage to avoid a post-logout redirect loop.
            localStorage.removeItem('dd_token');
            window.location.replace(`${tenantOrigin}${fallbackPath}?handoff_token=${encodeURIComponent(json.token)}`);
            return;
          }
        }
        goto(fallbackPath, { replaceState: true });
      }, 800);
    } catch (e: any) {
      error = e?.message ?? 'Something went wrong.';
    } finally {
      loading = false;
    }
  }
</script>

<svelte:head>
  <title>Accept Invitation | DigiDining</title>
</svelte:head>

<div class="accept-page">
  <div class="accept-card" in:fly={{ y: 20, duration: 500 }}>
    {#if success}
      <div class="success" in:fade>
        <div class="success-icon">&#10003;</div>
        <h1>Welcome aboard!</h1>
        <p>Your account has been created. Redirecting to your dashboard...</p>
      </div>
    {:else}
      <header>
        <div class="invite-brand">
          <AppBrandLogo variant="vertical" class="invite-brand-logo" alt="DigiDining" />
        </div>
        <span class="kicker">Team Invitation</span>
        <h1>Set up your account</h1>
        <p>Complete your profile to join the team.</p>
      </header>

      <div class="form">
        <div class="field">
          <input type="text" bind:value={name} placeholder=" " id="name" autocomplete="name" />
          <label for="name">Full Name</label>
        </div>

        <div class="field">
          <input type="password" bind:value={password} placeholder=" " id="password" autocomplete="new-password" />
          <label for="password">Password (min 8 characters)</label>
        </div>

        <div class="field">
          <input type="password" bind:value={passwordConfirmation} placeholder=" " id="confirm" autocomplete="new-password" />
          <label for="confirm">Confirm Password</label>
        </div>

        {#if error}
          <div class="alert-error" in:fly={{ y: 4, duration: 200 }}>{error}</div>
        {/if}

        <button class="btn-submit" on:click={handleAccept} disabled={!canSubmit || loading}>
          {loading ? 'Creating account...' : 'Create Account'}
        </button>
      </div>
    {/if}
  </div>
</div>

<style>
  .accept-page {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--space-lg);
    background: var(--color-canvas-bone);
  }
  .accept-card {
    max-width: 440px;
    width: 100%;
    background: var(--color-surface-pure);
    border-radius: var(--radius-bento-lg);
    padding: var(--space-2xl);
    box-shadow: var(--shadow-lifted);
  }
  header { text-align: center; margin-bottom: var(--space-xl); }
  .invite-brand {
    display: flex;
    justify-content: center;
    margin-bottom: var(--space-lg);
  }
  :global(.invite-brand-logo) {
    height: 72px;
    width: auto;
    max-width: 160px;
    object-fit: contain;
  }
  .kicker {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.2em;
    color: var(--color-brand-persimmon);
  }
  h1 {
    font-size: 28px;
    font-weight: 900;
    margin: var(--space-sm) 0 0;
    letter-spacing: -0.02em;
  }
  header p {
    font-size: var(--text-base);
    color: var(--color-text-pebble);
    margin: var(--space-sm) 0 0;
  }
  .field {
    position: relative;
    margin-bottom: 20px;
  }
  .field input {
    width: 100%;
    padding: var(--space-md) 0 var(--space-sm);
    border: none;
    border-bottom: 2px solid var(--color-stroke-sand);
    font-size: 16px;
    background: transparent;
    outline: none;
    transition: border-color 0.2s;
  }
  .field input:focus { border-color: var(--color-brand-persimmon); }
  .field label {
    position: absolute;
    top: 12px;
    left: 0;
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    pointer-events: none;
    transition: all 0.2s;
  }
  .field input:focus + label,
  .field input:not(:placeholder-shown) + label {
    top: -4px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-brand-persimmon);
  }
  .btn-submit {
    width: 100%;
    padding: var(--space-md);
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-base);
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    margin-top: var(--space-sm);
    min-height: 44px;
  }
  .btn-submit:disabled { opacity: 0.4; cursor: not-allowed; }
  .alert-error {
    background: var(--color-error-bg);
    border: 1px solid var(--color-error-bg);
    color: var(--color-error-fg);
    padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    margin-bottom: var(--space-md);
  }
  .success { text-align: center; padding: 20px 0; }
  .success-icon {
    width: 56px;
    height: 56px;
    margin: 0 auto var(--space-md);
    background: var(--color-success-fg);
    color: var(--color-text-inverse);
    border-radius: 999px;
    font-size: 28px;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .success p { color: var(--color-text-pebble); margin-top: var(--space-sm); }
</style>
