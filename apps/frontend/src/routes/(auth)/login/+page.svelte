<script lang="ts">
  import { Spinner } from 'flowbite-svelte';
  import { fly, fade, scale } from 'svelte/transition';
  import { cubicOut } from 'svelte/easing';
  import { goto } from '$app/navigation';
  import { page } from '$app/stores';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { buildTenantRedirectOrigin, isOwnerRole } from '$lib/utils/host-access';
  import { PERMISSIONS } from '$lib/config/permissions.config';
  import { currentUser, authReady } from '$lib/stores/auth.store';
  import { setBranchList, setActiveBranch, getStoredActiveBranchId, pickActiveBranch } from '$lib/stores/branch.store';
  import type { AuthUser, Branch } from '$lib/types';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  let email = '';
  let password = '';
  let isLoading = false;
  let isGoogleLoading = false;
  let errorMessage = '';
  let showPassword = false;

  // ── 2FA challenge step ─────────────────────────────────────────────
  let twoFactorRequired = false;
  let challengeToken    = '';
  let totpCode          = '';
  let recoveryCode      = '';
  let useRecoveryCode   = false;
  let recoveryEmailBusy = false;
  let recoveryEmailMessage = '';
  let recoveryTokenHandled = false;

  $: isValidEmailFormat = /^\S+@\S+\.\S+$/.test(email);
  $: canSubmit = isValidEmailFormat && password.length >= 8;
  $: redirectTo = $page.url.searchParams.get('redirect') || '/dashboard';
  $: recoveryTokenFromQuery = $page.url.searchParams.get('recovery_token') || '';

  const REASON_MESSAGES: Record<string, string> = {
    session_conflict:    'Your account was signed in on another device. You have been logged out.',
    account_deactivated: 'Your account has been deactivated. Please contact your administrator.',
    session_expired:     'Your session expired due to inactivity. Please sign in again.',
  };
  $: reasonBanner = REASON_MESSAGES[$page.url.searchParams.get('reason') ?? ''] ?? '';

  async function completeLogin(json: any) {
    localStorage.setItem('dd_token', json.token);

    if (json.user) {
      currentUser.set(json.user as AuthUser);

      const list: Branch[] = Array.isArray(json.branches) ? json.branches : [];
      setBranchList(list);

      const selected = pickActiveBranch(
        list,
        (json.user as AuthUser).branch_id,
        getStoredActiveBranchId(),
      );
      setActiveBranch(selected);

      authReady.set(true);
    }

    const userRole = (json?.user as any)?.role as string | undefined;
    const portalSubdomain =
      ((json?.user as any)?.branch_subdomain as string | undefined)
      ?? ((json?.user as any)?.tenant_subdomain as string | undefined);
    const fallbackPath = defaultAppPathForPermissions((json?.user as any)?.permissions as string[] | undefined);
    const targetPath = redirectTo.startsWith('/') ? redirectTo : fallbackPath;

    if (!isOwnerRole(userRole)) {
      const tenantOrigin = buildTenantRedirectOrigin(portalSubdomain);
      if (tenantOrigin) {
        const separator = targetPath.includes('?') ? '&' : '?';
        localStorage.removeItem('dd_token');
        window.location.href = `${tenantOrigin}${targetPath}${separator}handoff_token=${encodeURIComponent(json.token)}`;
        return;
      }
    }

    await goto(targetPath, { replaceState: true });
  }

  async function handleLogin() {
    if (!canSubmit || isLoading || isGoogleLoading) return;
    isLoading = true;
    errorMessage = '';
    try {
      const res = await fetch(`${API}/v1/auth/login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ email, password }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) {
        throw new Error(json.message ?? 'Invalid email or password. Please try again.');
      }

      // 2FA challenge
      if (json.two_factor_required) {
        challengeToken    = json.challenge_token;
        twoFactorRequired = true;
        totpCode          = '';
        return;
      }

      if (!json.token) throw new Error('Login failed. Please try again.');
      await completeLogin(json);
    } catch (e: any) {
      errorMessage = e?.message ?? 'Invalid email or password. Please try again.';
    } finally {
      isLoading = false;
    }
  }

  async function handleTotpSubmit() {
    const cleanCode = totpCode.replace(/\D/g, '');
    const cleanRecoveryCode = recoveryCode.trim().toUpperCase();
    if (isLoading || (!useRecoveryCode && cleanCode.length !== 6) || (useRecoveryCode && cleanRecoveryCode.length < 6)) return;
    isLoading = true;
    errorMessage = '';
    try {
      const res = await fetch(`${API}/v1/auth/2fa/challenge`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          challenge_token: challengeToken,
          totp_code: useRecoveryCode ? undefined : cleanCode,
          recovery_code: useRecoveryCode ? cleanRecoveryCode : undefined,
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok || !json.token) {
        throw new Error(json.message ?? 'Invalid code. Please try again.');
      }
      await completeLogin(json);
    } catch (e: any) {
      errorMessage = e?.message ?? 'Invalid code. Please try again.';
    } finally {
      isLoading = false;
    }
  }

  async function requestRecoveryEmail() {
    if (!email || recoveryEmailBusy) return;
    recoveryEmailBusy = true;
    recoveryEmailMessage = '';
    errorMessage = '';
    try {
      const res = await fetch(`${API}/v1/auth/2fa/recovery/email/request`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ email }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Could not send recovery email.');
      recoveryEmailMessage = json.masked_email
        ? `Recovery email sent to ${json.masked_email}.`
        : 'If your account is eligible, a recovery email has been sent.';
    } catch (e: any) {
      errorMessage = e?.message ?? 'Could not send recovery email.';
    } finally {
      recoveryEmailBusy = false;
    }
  }

  async function completeRecoveryFromToken(token: string) {
    if (!token) return;
    isLoading = true;
    errorMessage = '';
    try {
      const res = await fetch(`${API}/v1/auth/2fa/recovery/email/complete`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ recovery_token: token }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Recovery link is invalid or expired.');
      recoveryEmailMessage = json.message ?? 'Recovery complete. Please sign in again.';
      twoFactorRequired = false;
      challengeToken = '';
    } catch (e: any) {
      errorMessage = e?.message ?? 'Recovery link is invalid or expired.';
    } finally {
      isLoading = false;
    }
  }

  $: if (recoveryTokenFromQuery && !recoveryTokenHandled) {
    recoveryTokenHandled = true;
    void completeRecoveryFromToken(recoveryTokenFromQuery);
  }

  function handleGoogleLogin() {
    if (isGoogleLoading || isLoading) return;
    isGoogleLoading = true;
    errorMessage = '';
    window.location.href = `${API}/v1/auth/google/redirect`;
  }

  function handleKeydown(e: KeyboardEvent) {
    if (e.key !== 'Enter') return;
    if (twoFactorRequired) {
      void handleTotpSubmit();
    } else if (canSubmit) {
      void handleLogin();
    }
  }

  function defaultAppPathForPermissions(perms: string[] | undefined): string {
    const p = perms ?? [];
    if (p.includes(PERMISSIONS.DASHBOARD_VIEW)) return '/dashboard';
    if (p.includes(PERMISSIONS.ORDERS_CREATE)) return '/point-of-sale';
    if (p.includes(PERMISSIONS.ORDERS_VIEW)) return '/orders';
    if (p.includes(PERMISSIONS.MENU_VIEW)) return '/menus';
    if (p.includes(PERMISSIONS.KDS_VIEW)) return '/kds';
    return '/dashboard';
  }
</script>

<svelte:head>
  <title>Sign In | DigiDining</title>
</svelte:head>

<div class="shell" on:keydown={handleKeydown} role="presentation">

  <!-- ── Exit button ────────────────────────────────────────────── -->
  <div class="nav-corner" in:fly={{ x: -20, duration: 400, easing: cubicOut }}>
    <button class="back-btn" on:click={() => goto('/')}>
      <span class="back-icon">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </span>
      <span class="back-label">Exit</span>
    </button>
  </div>

  <!-- ── Main ──────────────────────────────────────────────────── -->
  <main class="main">
    <div class="form-shell" in:fly={{ y: 32, duration: 700, easing: cubicOut }}>

      <div class="auth-brand">
        <AppBrandLogo variant="horizontal" class="auth-brand-logo" alt="DigiDining" />
      </div>

      <!-- Header -->
      <header class="form-header">
        <span class="eyebrow">Secure Access</span>
        <h1 class="display-title">Welcome back.</h1>
        <p class="display-sub">Sign in to your restaurant dashboard.</p>
      </header>

      <!-- Reason banner -->
      {#if reasonBanner}
        <div class="reason-banner" in:fly={{ y: -6, duration: 300 }} role="alert">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
            <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
          </svg>
          {reasonBanner}
        </div>
      {/if}

      {#if twoFactorRequired}
        <!-- ── 2FA Step ──────────────────────────────────────── -->
        <div class="fields" in:fly={{ y: 16, duration: 300 }}>
          <div class="tfa-icon-wrap">
            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#E34234" stroke-width="1.8">
              <rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18" stroke-width="3"/>
            </svg>
          </div>
          <p class="tfa-prompt">Enter the 6-digit code from your authenticator app.</p>
          <button class="forgot-link" style="background:none;border:none;cursor:pointer;font-family:inherit;text-align:center" on:click={() => { useRecoveryCode = !useRecoveryCode; errorMessage = ''; }}>
            {useRecoveryCode ? 'Use authenticator code instead' : 'Use a recovery code instead'}
          </button>

          <div class="field-line">
            {#if useRecoveryCode}
              <input
                id="totp"
                type="text"
                maxlength="9"
                bind:value={recoveryCode}
                class="line-input line-input-otp"
                placeholder=" "
                autocomplete="one-time-code"
              />
            {:else}
              <input
                id="totp"
                type="text"
                inputmode="numeric"
                maxlength="6"
                bind:value={totpCode}
                class="line-input line-input-otp"
                placeholder=" "
                autocomplete="one-time-code"
              />
            {/if}
            <label for="totp" class="line-label">{useRecoveryCode ? 'Recovery Code (XXXX-XXXX)' : 'Authenticator Code'}</label>
          </div>

          {#if errorMessage}
            <div class="alert-error" in:fly={{ y: 4, duration: 250 }} role="alert">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
              </svg>
              {errorMessage}
            </div>
          {/if}

          <button
            on:click={handleTotpSubmit}
            disabled={(!useRecoveryCode && totpCode.replace(/\D/g, '').length !== 6) || (useRecoveryCode && recoveryCode.trim().length < 6) || isLoading}
            class="btn-primary"
            class:btn-ready={((!useRecoveryCode && totpCode.replace(/\D/g, '').length === 6) || (useRecoveryCode && recoveryCode.trim().length >= 6)) && !isLoading}
          >
            {#if isLoading}
              <Spinner size="5" color="primary" class="text-white" /> Verifying…
            {:else}
              {useRecoveryCode ? 'Verify Recovery Code' : 'Verify Code'}
            {/if}
          </button>
          <button class="forgot-link" style="background:none;border:none;cursor:pointer;font-family:inherit;text-align:center" on:click={requestRecoveryEmail} disabled={recoveryEmailBusy}>
            {recoveryEmailBusy ? 'Sending recovery email…' : 'Lost your device? Recover via email'}
          </button>
          {#if recoveryEmailMessage}
            <div class="reason-banner">{recoveryEmailMessage}</div>
          {/if}

          <button
            class="forgot-link"
            style="background:none;border:none;cursor:pointer;font-family:inherit;text-align:center"
            on:click={() => { twoFactorRequired = false; challengeToken = ''; errorMessage = ''; }}
          >
            ← Back to login
          </button>
        </div>

      {:else}
        <!-- ── Credentials Step ───────────────────────────────── -->
        <div class="fields">

          <!-- Email -->
          <div class="field-line">
            <input
              id="email"
              type="email"
              bind:value={email}
              autocomplete="email"
              spellcheck="false"
              class="line-input"
              placeholder=" "
            />
            <label for="email" class="line-label">Email Address</label>
          </div>

          <!-- Password -->
          <div class="field-line">
            <input
              id="password"
              type={showPassword ? 'text' : 'password'}
              bind:value={password}
              autocomplete="current-password"
              class="line-input"
              placeholder=" "
              style="padding-right: 64px"
            />
            <label for="password" class="line-label">Password</label>
            <button
              type="button"
              class="show-toggle"
              on:click={() => (showPassword = !showPassword)}
              aria-label={showPassword ? 'Hide password' : 'Show password'}
            >
              {showPassword ? 'Hide' : 'Show'}
            </button>
          </div>

          <!-- Forgot password -->
          <div class="forgot-row">
            <a href="/forgot-password" class="forgot-link">Forgot password?</a>
          </div>

          <!-- Error -->
          {#if errorMessage}
            <div class="alert-error" in:fly={{ y: 4, duration: 250 }} role="alert">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
              </svg>
              {errorMessage}
            </div>
          {/if}

          <!-- Sign in button -->
          <button
            on:click={handleLogin}
            disabled={!canSubmit || isLoading || isGoogleLoading}
            class="btn-primary"
            class:btn-ready={canSubmit && !isGoogleLoading}
          >
            {#if isLoading}
              <Spinner size="5" color="primary" class="text-white" /> Signing in…
            {:else}
              Sign In
              {#if canSubmit}
                <span class="btn-arrow" in:scale={{ duration: 200 }}>→</span>
              {/if}
            {/if}
          </button>

          <!-- Divider -->
          <div class="divider">
            <div class="divider-line"></div>
            <span class="divider-text">or</span>
            <div class="divider-line"></div>
          </div>

          <!-- Google -->
          <button
            on:click={handleGoogleLogin}
            disabled={isGoogleLoading || isLoading}
            class="btn-google"
            class:btn-google-loading={isGoogleLoading}
          >
            {#if isGoogleLoading}
              <Spinner size="4" color="gray" />
              Redirecting to Google…
            {:else}
              <svg viewBox="0 0 24 24" class="google-icon" aria-hidden="true">
                <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.2-2.27H12v4.3h6.45a5.52 5.52 0 0 1-2.4 3.63v3h3.88c2.27-2.09 3.56-5.17 3.56-8.66Z"/>
                <path fill="#34A853" d="M12 24c3.24 0 5.96-1.08 7.95-2.92l-3.88-3A7.15 7.15 0 0 1 12 19.3a7.2 7.2 0 0 1-6.77-4.96H1.2v3.08A12 12 0 0 0 12 24Z"/>
                <path fill="#FBBC05" d="M5.23 14.34A7.2 7.2 0 0 1 4.85 12c0-.81.14-1.6.38-2.34V6.58H1.2A12 12 0 0 0 0 12c0 1.94.47 3.77 1.2 5.42l4.03-3.08Z"/>
                <path fill="#EA4335" d="M12 4.7c1.76 0 3.34.6 4.58 1.78l3.43-3.43C17.95 1.19 15.23 0 12 0A12 12 0 0 0 1.2 6.58l4.03 3.08A7.2 7.2 0 0 1 12 4.7Z"/>
              </svg>
              Continue with Google
            {/if}
          </button>

        </div>
      {/if}

      <!-- Footer -->
      <footer class="form-foot">
        Don't have an account?
        <a href="/register" class="form-link">Create one</a>
      </footer>

    </div>
  </main>
</div>

<style>
  /* ── Shell ──────────────────────────────────────────────────── */
  .shell {
    position: fixed;
    inset: 0;
    background: #F0EEE9;
    display: flex;
    flex-direction: column;
    overflow-x: hidden;
    overflow-y: auto;
    font-family: inherit;
    color: #1a1a1a;
  }

  /* ── Nav / Exit button ──────────────────────────────────────── */
  .nav-corner {
    position: fixed;
    top: 24px;
    left: 24px;
    z-index: 60;
  }
  .back-btn {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 16px 8px 10px;
    border-radius: 999px;
    background: rgba(255,255,255,0.7);
    backdrop-filter: blur(12px);
    border: 1px solid rgba(26,26,26,0.07);
    cursor: pointer;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: rgba(26,26,26,0.55);
    transition: background 0.2s, color 0.2s;
  }
  .back-btn:hover { background: #fff; color: #1a1a1a; }
  .back-icon {
    width: 28px;
    height: 28px;
    border-radius: 999px;
    background: #fff;
    box-shadow: 0 1px 4px rgba(0,0,0,0.1);
    display: flex;
    align-items: center;
    justify-content: center;
    color: #1a1a1a;
    flex-shrink: 0;
  }
  .back-label { color: inherit; }

  /* ── Main ───────────────────────────────────────────────────── */
  .main {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 80px 24px 48px;
    width: 100%;
    box-sizing: border-box;
  }

  /* ── Form shell ─────────────────────────────────────────────── */
  .form-shell {
    width: 100%;
    max-width: 440px;
    display: flex;
    flex-direction: column;
    gap: 36px;
  }

  /* ── Typography ─────────────────────────────────────────────── */
  .eyebrow {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.25em;
    color: #E34234;
    margin-bottom: 10px;
  }
  .display-title {
    font-size: clamp(36px, 6vw, 52px);
    font-weight: 900;
    letter-spacing: -0.04em;
    line-height: 1.05;
    margin: 0 0 12px;
    color: #1a1a1a;
  }
  .display-sub {
    font-size: 15px;
    color: rgba(26,26,26,0.5);
    font-weight: 500;
    margin: 0;
    line-height: 1.5;
  }
  .auth-brand {
    display: flex;
    justify-content: center;
    margin-bottom: 4px;
  }
  :global(.auth-brand-logo) {
    height: 40px;
    width: auto;
    max-width: min(240px, 70vw);
    object-fit: contain;
  }
  .form-header { margin: 0; }
  .form-foot {
    font-size: 13px;
    color: rgba(26,26,26,0.45);
    text-align: center;
    font-weight: 500;
    margin: 0;
    padding-top: 8px;
    border-top: 1px solid rgba(26,26,26,0.08);
  }
  .form-link { color: #E34234; font-weight: 800; text-decoration: none; margin-left: 4px; }
  .form-link:hover { text-decoration: underline; }

  /* ── Fields ─────────────────────────────────────────────────── */
  .fields { display: flex; flex-direction: column; gap: 24px; }
  .field-line { position: relative; }

  .line-input {
    display: block;
    width: 100%;
    padding: 18px 0 10px;
    font-size: 18px;
    font-weight: 600;
    color: #1a1a1a;
    background: transparent;
    border: none;
    border-bottom: 2px solid rgba(26,26,26,0.12);
    outline: none;
    transition: border-color 0.2s;
    font-family: inherit;
    box-sizing: border-box;
  }
  .line-input:focus { border-color: #E34234; }

  .line-label {
    position: absolute;
    top: 18px;
    left: 0;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.15em;
    color: rgba(26,26,26,0.35);
    pointer-events: none;
    transition: all 0.2s;
  }
  .line-input:focus ~ .line-label,
  .line-input:not(:placeholder-shown) ~ .line-label {
    top: 2px;
    font-size: 9px;
    letter-spacing: 0.2em;
    color: #E34234;
  }

  /* Show/hide toggle */
  .show-toggle {
    position: absolute;
    right: 0;
    bottom: 12px;
    background: none;
    border: none;
    cursor: pointer;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.15em;
    color: rgba(26,26,26,0.4);
    padding: 0;
    font-family: inherit;
    transition: color 0.2s;
  }
  .show-toggle:hover { color: #E34234; }

  /* Forgot password */
  .forgot-row { display: flex; justify-content: flex-end; margin-top: -8px; }
  .forgot-link {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: #E34234;
    text-decoration: none;
  }
  .forgot-link:hover { text-decoration: underline; }

  /* ── Banners ─────────────────────────────────────────────────── */
  .reason-banner {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    background: #fffbeb;
    border: 1.5px solid #fde68a;
    color: #92400e;
    border-radius: 14px;
    padding: 14px 16px;
    font-size: 13px;
    font-weight: 600;
    line-height: 1.5;
  }
  .reason-banner svg { flex-shrink: 0; margin-top: 1px; }

  .alert-error {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    background: #fff1f0;
    border: 1.5px solid rgba(227,66,52,0.25);
    color: #E34234;
    border-radius: 14px;
    padding: 14px 16px;
    font-size: 13px;
    font-weight: 700;
    line-height: 1.4;
  }
  .alert-error svg { flex-shrink: 0; margin-top: 1px; }

  /* ── Buttons ─────────────────────────────────────────────────── */
  .btn-primary {
    width: 100%;
    padding: 17px 24px;
    border-radius: 16px;
    font-size: 14px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    border: none;
    cursor: not-allowed;
    font-family: inherit;
    background: rgba(26,26,26,0.07);
    color: rgba(26,26,26,0.25);
    transition: all 0.3s;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 54px;
  }
  .btn-primary.btn-ready {
    background: #E34234;
    color: #F0EEE9;
    cursor: pointer;
    box-shadow: 0 8px 30px rgba(227,66,52,0.3);
  }
  .btn-primary.btn-ready:hover { background: #cf3a2e; transform: translateY(-1px); }
  .btn-arrow { font-size: 18px; }

  /* Google button */
  .btn-google {
    width: 100%;
    padding: 15px 24px;
    border-radius: 16px;
    font-size: 13px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    border: 1.5px solid rgba(26,26,26,0.1);
    cursor: pointer;
    font-family: inherit;
    background: #fff;
    color: #1a1a1a;
    transition: all 0.25s;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    min-height: 52px;
  }
  .btn-google:hover:not(:disabled) {
    border-color: rgba(227,66,52,0.35);
    box-shadow: 0 4px 16px rgba(0,0,0,0.08);
  }
  .btn-google:disabled { opacity: 0.6; cursor: not-allowed; }
  .btn-google-loading { opacity: 0.7; }
  .google-icon { width: 18px; height: 18px; flex-shrink: 0; }

  /* 2FA step */
  .tfa-icon-wrap {
    display: flex;
    justify-content: center;
    padding: 8px 0;
  }
  .tfa-prompt {
    font-size: 15px;
    color: rgba(26,26,26,0.6);
    font-weight: 500;
    text-align: center;
    margin: 0;
    line-height: 1.5;
  }
  .line-input-otp {
    font-size: 24px;
    letter-spacing: 0.25em;
    text-align: center;
    font-variant-numeric: tabular-nums;
  }

  /* Divider */
  .divider {
    display: flex;
    align-items: center;
    gap: 12px;
  }
  .divider-line {
    flex: 1;
    height: 1px;
    background: rgba(26,26,26,0.1);
  }
  .divider-text {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.2em;
    color: rgba(26,26,26,0.3);
  }
</style>
