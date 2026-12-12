<script lang="ts">
  import { onMount } from 'svelte';
  import { platformService } from '$lib/services/platform.service';
  import { currentAdmin } from '$lib/stores/platform.store';

  // ── Change password ──────────────────────────────────────────────
  let pwCurrent = $state('');
  let pwNew     = $state('');
  let pwConfirm = $state('');
  let pwLoading = $state(false);
  let pwSuccess = $state('');
  let pwError   = $state('');

  async function handleChangePassword(e: Event) {
    e.preventDefault();
    if (pwNew !== pwConfirm) { pwError = 'Passwords do not match.'; return; }
    pwLoading = true; pwSuccess = ''; pwError = '';
    try {
      const res = await platformService.changePassword(pwCurrent, pwNew, pwConfirm);
      pwSuccess = res.message;
      pwCurrent = pwNew = pwConfirm = '';
    } catch (err: unknown) {
      pwError = extractMessage(err);
    } finally {
      pwLoading = false;
    }
  }

  // ── Logout all devices ───────────────────────────────────────────
  let logoutLoading = $state(false);
  let logoutSuccess = $state('');
  let logoutError   = $state('');

  async function handleLogoutAll(e: Event) {
    e.preventDefault();
    if (!confirm('This will revoke all active sessions, including this one. Continue?')) return;
    logoutLoading = true; logoutSuccess = ''; logoutError = '';
    try {
      const res = await platformService.logoutAllDevices();
      logoutSuccess = res.message + ` (${res.tokens_revoked} session${res.tokens_revoked !== 1 ? 's' : ''} revoked)`;
    } catch (err: unknown) {
      logoutError = extractMessage(err);
    } finally {
      logoutLoading = false;
    }
  }

  // ── 2FA setup ────────────────────────────────────────────────────
  let totpEnabled   = $state(false);
  let setupSecret   = $state('');
  let setupQr       = $state('');
  let setupCode     = $state('');
  let setupLoading  = $state(false);
  let setupError    = $state('');
  let setupSuccess  = $state('');
  let setupStep     = $state<'idle' | 'scan' | 'verify'>('idle');

  let disableCode    = $state('');
  let disableLoading = $state(false);
  let disableError   = $state('');
  let disableSuccess = $state('');
  let showDisable    = $state(false);

  onMount(() => {
    totpEnabled = $currentAdmin?.totp_enabled ?? false;
  });

  async function startSetup() {
    setupLoading = true; setupError = '';
    try {
      const res = await platformService.setup2FA();
      setupSecret = res.secret;
      setupQr     = res.qr_code_uri;
      setupStep   = 'scan';
    } catch (err: unknown) {
      setupError = extractMessage(err);
    } finally {
      setupLoading = false;
    }
  }

  async function confirmEnable(e: Event) {
    e.preventDefault();
    setupLoading = true; setupError = '';
    try {
      const res = await platformService.enable2FA(setupCode);
      setupSuccess = res.message;
      totpEnabled  = true;
      setupStep    = 'idle';
      setupCode    = '';
      currentAdmin.update(a => a ? { ...a, totp_enabled: true } : a);
    } catch (err: unknown) {
      setupError = extractMessage(err);
    } finally {
      setupLoading = false;
    }
  }

  async function confirmDisable(e: Event) {
    e.preventDefault();
    disableLoading = true; disableError = '';
    try {
      const res = await platformService.disable2FA(disableCode);
      disableSuccess = res.message;
      totpEnabled    = false;
      showDisable    = false;
      disableCode    = '';
      currentAdmin.update(a => a ? { ...a, totp_enabled: false } : a);
    } catch (err: unknown) {
      disableError = extractMessage(err);
    } finally {
      disableLoading = false;
    }
  }

  function extractMessage(err: unknown): string {
    const body = (err as { body?: Record<string, unknown> })?.body;
    if (body?.errors) {
      const first = Object.values(body.errors as Record<string, string[]>)[0];
      if (Array.isArray(first)) return first[0];
    }
    return (body?.message ?? (err as Error)?.message ?? 'Something went wrong.') as string;
  }
</script>

<svelte:head><title>Security | DigiDining Platform</title></svelte:head>

<div class="page">
  <h1>Account Security</h1>

  <!-- Change password -->
  <section class="section">
    <div class="section-header">
      <h2>Change Password</h2>
      <p>Use a strong password with at least 12 characters, mixed case, and numbers.</p>
    </div>
    <form class="form" onsubmit={handleChangePassword}>
      {#if pwSuccess}<div class="alert alert--ok">{pwSuccess}</div>{/if}
      {#if pwError}<div class="alert alert--error">{pwError}</div>{/if}

      <label>
        Current password
        <input type="password" bind:value={pwCurrent} autocomplete="current-password" required />
      </label>
      <label>
        New password
        <input type="password" bind:value={pwNew} autocomplete="new-password" required minlength="12" />
      </label>
      <label>
        Confirm new password
        <input type="password" bind:value={pwConfirm} autocomplete="new-password" required minlength="12" />
      </label>

      <button type="submit" class="btn btn--primary" disabled={pwLoading || !pwCurrent || !pwNew || !pwConfirm}>
        {pwLoading ? 'Updating…' : 'Update password'}
      </button>
    </form>
  </section>

  <!-- 2FA -->
  <section class="section">
    <div class="section-header">
      <h2>Two-Factor Authentication</h2>
      <p>Add an extra layer of security by requiring a TOTP code on login.</p>
    </div>

    {#if setupSuccess}<div class="alert alert--ok">{setupSuccess}</div>{/if}
    {#if disableSuccess}<div class="alert alert--ok">{disableSuccess}</div>{/if}

    {#if totpEnabled}
      <div class="status-row">
        <span class="status-badge status-badge--on">Enabled</span>
        <button class="btn btn--danger-ghost" onclick={() => { showDisable = !showDisable; disableError = ''; }}>
          {showDisable ? 'Cancel' : 'Disable 2FA'}
        </button>
      </div>

      {#if showDisable}
        <form class="form form--inline" onsubmit={confirmDisable}>
          {#if disableError}<div class="alert alert--error">{disableError}</div>{/if}
          <label>
            Enter your authenticator code to confirm
            <input
              type="text"
              inputmode="numeric"
              pattern="[0-9]{6}"
              maxlength="6"
              bind:value={disableCode}
              placeholder="000000"
              required
            />
          </label>
          <button type="submit" class="btn btn--danger" disabled={disableLoading || disableCode.length !== 6}>
            {disableLoading ? 'Disabling…' : 'Confirm disable'}
          </button>
        </form>
      {/if}

    {:else if setupStep === 'idle'}
      <div class="status-row">
        <span class="status-badge status-badge--off">Not enabled</span>
        <button class="btn btn--primary" onclick={startSetup} disabled={setupLoading}>
          {setupLoading ? 'Loading…' : 'Set up 2FA'}
        </button>
      </div>
      {#if setupError}<div class="alert alert--error">{setupError}</div>{/if}

    {:else if setupStep === 'scan'}
      <div class="totp-setup">
        <p class="setup-step">Step 1 — Scan this QR code with Google Authenticator or any TOTP app.</p>

        <!-- QR code via Google Charts API would be external; show the URI directly -->
        <div class="qr-placeholder">
          <p class="qr-uri-label">Authenticator URI:</p>
          <code class="qr-uri">{setupQr}</code>
        </div>

        <p class="setup-step">Or enter the secret manually:</p>
        <code class="secret-key">{setupSecret}</code>

        <p class="setup-step setup-step--next">Step 2 — Enter the 6-digit code from your app to confirm setup.</p>

        <form class="form form--inline" onsubmit={confirmEnable}>
          {#if setupError}<div class="alert alert--error">{setupError}</div>{/if}
          <label>
            Authentication code
            <input
              type="text"
              inputmode="numeric"
              pattern="[0-9]{6}"
              maxlength="6"
              bind:value={setupCode}
              placeholder="000000"
              required
            />
          </label>
          <div class="btn-row">
            <button type="button" class="btn btn--ghost" onclick={() => { setupStep = 'idle'; setupError = ''; }}>Cancel</button>
            <button type="submit" class="btn btn--primary" disabled={setupLoading || setupCode.length !== 6}>
              {setupLoading ? 'Verifying…' : 'Enable 2FA'}
            </button>
          </div>
        </form>
      </div>
    {/if}
  </section>

  <!-- Logout all devices -->
  <section class="section section--danger">
    <div class="section-header">
      <h2>Active Sessions</h2>
      <p>Sign out from all devices. You will need to log in again on each device.</p>
    </div>

    {#if logoutSuccess}<div class="alert alert--ok">{logoutSuccess}</div>{/if}
    {#if logoutError}<div class="alert alert--error">{logoutError}</div>{/if}

    <button class="btn btn--danger" onclick={handleLogoutAll} disabled={logoutLoading}>
      {logoutLoading ? 'Revoking…' : 'Sign out all devices'}
    </button>
  </section>
</div>

<style>
  .page { display: flex; flex-direction: column; gap: 1.6rem; }
  h1 { margin: 0 0 0.25rem; font-size: 1.45rem; font-weight: 700; }

  .section {
    background: #0f172a; border: 1px solid #1e293b; border-radius: 10px;
    padding: 1.4rem 1.6rem;
  }
  .section--danger { border-color: #7f1d1d; }
  .section-header { margin-bottom: 1.2rem; }
  .section-header h2 { margin: 0 0 0.3rem; font-size: 1rem; font-weight: 600; color: #e4e7ec; }
  .section-header p  { margin: 0; font-size: 0.85rem; color: #64748b; }

  .form { display: flex; flex-direction: column; gap: 0.9rem; max-width: 420px; }
  .form--inline { max-width: 340px; }

  label { display: flex; flex-direction: column; gap: 0.3rem; color: #cbd5e1; font-size: 0.9rem; }
  input[type="password"],
  input[type="text"] {
    background: #0b1220; border: 1px solid #334155; color: #e4e7ec;
    padding: 0.6rem 0.8rem; border-radius: 6px; font-size: 0.95rem;
    transition: border-color 0.15s;
  }
  input:focus { outline: none; border-color: #22d3ee; }
  input::placeholder { color: #475569; }

  .btn {
    padding: 0.6rem 1.2rem; border-radius: 6px; cursor: pointer;
    font-size: 0.9rem; font-weight: 600; border: none; transition: opacity 0.15s;
  }
  .btn:disabled { opacity: 0.5; cursor: not-allowed; }
  .btn--primary       { background: #22d3ee; color: #0b1220; }
  .btn--danger        { background: #dc2626; color: #fff; }
  .btn--danger-ghost  { background: transparent; color: #f87171; border: 1px solid #7f1d1d; }
  .btn--ghost         { background: transparent; color: #94a3b8; border: 1px solid #334155; }

  .btn-row { display: flex; gap: 0.7rem; }

  .status-row {
    display: flex; align-items: center; gap: 1rem;
    margin-bottom: 1rem;
  }
  .status-badge {
    font-size: 0.8rem; padding: 3px 10px; border-radius: 20px; font-weight: 600;
  }
  .status-badge--on  { background: rgba(52,211,153,0.15); color: #34d399; border: 1px solid rgba(52,211,153,0.3); }
  .status-badge--off { background: #1e293b; color: #64748b; border: 1px solid #334155; }

  .alert { padding: 0.65rem 0.9rem; border-radius: 6px; font-size: 0.88rem; }
  .alert--ok    { background: rgba(52,211,153,0.12); color: #34d399; border: 1px solid rgba(52,211,153,0.25); }
  .alert--error { background: #7f1d1d; color: #fecaca; border: 1px solid #991b1b; }

  .totp-setup { display: flex; flex-direction: column; gap: 0.9rem; }
  .setup-step { margin: 0; font-size: 0.88rem; color: #94a3b8; }
  .setup-step--next { margin-top: 0.3rem; }

  .qr-placeholder {
    background: #0b1220; border: 1px solid #334155; border-radius: 8px;
    padding: 1rem; max-width: 500px;
  }
  .qr-uri-label { margin: 0 0 0.4rem; font-size: 0.78rem; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; }
  .qr-uri {
    display: block; word-break: break-all; font-size: 0.75rem; color: #38bdf8;
    font-family: 'Courier New', monospace;
  }
  .secret-key {
    display: inline-block; background: #0b1220; border: 1px solid #334155;
    border-radius: 6px; padding: 0.5rem 0.8rem;
    font-family: 'Courier New', monospace; font-size: 1.05rem;
    color: #e4e7ec; letter-spacing: 0.15em;
  }
</style>
