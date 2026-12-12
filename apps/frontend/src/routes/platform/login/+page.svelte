<script lang="ts">
  import { goto } from '$app/navigation';
  import { page } from '$app/stores';
  import { platformService } from '$lib/services/platform.service';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';

  let email = $state('');
  let password = $state('');
  let totpCode = $state('');
  let isLoading = $state(false);
  let errorMessage = $state('');
  let errorCode = $state('');
  let retryAfter = $state('');
  let requiresTotp = $state(false);
  let attemptsRemaining = $state<number | null>(null);

  const redirectTo = $derived($page.url.searchParams.get('redirect') ?? '/platform');

  function formatLockoutTime(isoString: string): string {
    const d = new Date(isoString);
    return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }

  async function handleLogin(e: Event) {
    e.preventDefault();
    if (isLoading) return;
    isLoading = true;
    errorMessage = '';
    errorCode = '';
    retryAfter = '';
    attemptsRemaining = null;

    try {
      await platformService.login(
        email.trim(),
        password,
        requiresTotp ? totpCode.trim() : undefined,
      );
      await goto(redirectTo, { replaceState: true });
    } catch (err: unknown) {
      const body = (err as { body?: Record<string, unknown> })?.body ?? {};
      const msg = (body.message ?? (err as Error).message ?? 'Login failed.') as string;
      errorCode = (body.error_code ?? '') as string;
      errorMessage = msg;

      if (errorCode === 'totp_required') {
        requiresTotp = true;
        errorMessage = '';
      } else if (errorCode === 'account_locked') {
        retryAfter = (body.retry_after ?? '') as string;
      } else if (typeof body.attempts_remaining === 'number') {
        attemptsRemaining = body.attempts_remaining;
      }
    } finally {
      isLoading = false;
    }
  }

  function resetTotp() {
    requiresTotp = false;
    totpCode = '';
    errorMessage = '';
    errorCode = '';
  }
</script>

<svelte:head>
  <title>Platform Sign In | DigiDining</title>
</svelte:head>

<div class="shell">
  <form class="card" onsubmit={handleLogin}>
    <header>
      <div class="brand">
        <AppBrandLogo variant="horizontal" class="platform-login-logo" alt="DigiDining" />
        <span class="badge">Platform</span>
      </div>
      <h1>Super Admin Sign In</h1>
      <p>Internal use only. Actions are audited.</p>
    </header>

    {#if errorCode === 'account_locked'}
      <div class="alert alert--locked">
        <strong>Account temporarily locked.</strong>
        {#if retryAfter}
          <span>Try again after {formatLockoutTime(retryAfter)}.</span>
        {:else}
          <span>Too many failed attempts. Please wait 15 minutes.</span>
        {/if}
      </div>
    {:else if errorCode === 'account_deactivated'}
      <div class="alert alert--error">
        Your account has been deactivated. Contact your system administrator.
      </div>
    {:else if errorMessage}
      <div class="alert alert--error">
        {errorMessage}
        {#if attemptsRemaining !== null && attemptsRemaining > 0}
          <span class="attempts"> · {attemptsRemaining} attempt{attemptsRemaining !== 1 ? 's' : ''} remaining before lockout.</span>
        {/if}
      </div>
    {/if}

    {#if !requiresTotp}
      <label>
        Email
        <input
          type="email"
          bind:value={email}
          autocomplete="email"
          placeholder="you@example.com"
          required
        />
      </label>
      <label>
        Password
        <input type="password" bind:value={password} autocomplete="current-password" required />
      </label>
    {:else}
      <div class="totp-section">
        <p class="totp-hint">Enter the 6-digit code from your authenticator app.</p>
        <label>
          Authentication Code
          <input
            type="text"
            inputmode="numeric"
            pattern="[0-9]{6}"
            maxlength="6"
            bind:value={totpCode}
            autocomplete="one-time-code"
            placeholder="000000"
            required
          />
        </label>
        <button type="button" class="btn-link" onclick={resetTotp}>← Back to login</button>
      </div>
    {/if}

    <button
      type="submit"
      disabled={isLoading || (!requiresTotp && (!email || !password)) || (requiresTotp && totpCode.length !== 6)}
    >
      {#if isLoading}
        Signing in…
      {:else if requiresTotp}
        Verify Code
      {:else}
        Sign in
      {/if}
    </button>

    <p class="domain-note">Only <strong>@digidining.com</strong> accounts are permitted.</p>
  </form>
</div>

<style>
  .shell {
    min-height: 100vh;
    display: flex; align-items: center; justify-content: center;
    background: #0b1220;
    font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
  }
  .card {
    width: 100%; max-width: 400px;
    background: #0f172a; border: 1px solid #1e293b;
    border-radius: 12px; padding: 2rem;
    display: flex; flex-direction: column; gap: 1rem;
    color: #e4e7ec;
  }
  header { display: flex; flex-direction: column; gap: 0.4rem; margin-bottom: 0.25rem; }
  .brand { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
  :global(.platform-login-logo) {
    height: 32px; width: auto;
    max-width: min(220px, 85vw); object-fit: contain;
  }
  .brand .badge {
    margin-left: 0.4rem; background: #1e293b; color: #94a3b8;
    font-size: 0.7rem; padding: 2px 6px; border-radius: 4px;
    text-transform: uppercase; letter-spacing: 0.8px;
  }
  h1 { font-size: 1.3rem; margin: 0.3rem 0 0; }
  header p { color: #94a3b8; font-size: 0.85rem; margin: 0; }
  label { display: flex; flex-direction: column; gap: 0.3rem; color: #cbd5e1; font-size: 0.9rem; }
  input {
    background: #0b1220; border: 1px solid #334155; color: #e4e7ec;
    padding: 0.6rem 0.8rem; border-radius: 6px; font-size: 0.95rem;
    transition: border-color 0.15s;
  }
  input:focus { outline: none; border-color: #22d3ee; }
  input::placeholder { color: #475569; }
  button[type="submit"] {
    background: #22d3ee; color: #0b1220; border: none; font-weight: 600;
    padding: 0.65rem; border-radius: 6px; cursor: pointer;
    font-size: 0.95rem; transition: opacity 0.15s;
  }
  button[type="submit"]:disabled { opacity: 0.5; cursor: not-allowed; }
  .alert {
    padding: 0.65rem 0.9rem; border-radius: 6px; font-size: 0.88rem;
    line-height: 1.5;
  }
  .alert--error   { background: #7f1d1d; color: #fecaca; border: 1px solid #991b1b; }
  .alert--locked  { background: #451a03; color: #fed7aa; border: 1px solid #7c2d12; }
  .attempts { color: #fca5a5; font-size: 0.83rem; }
  .totp-section { display: flex; flex-direction: column; gap: 0.7rem; }
  .totp-hint { margin: 0; color: #94a3b8; font-size: 0.88rem; }
  .btn-link {
    background: none; border: none; color: #38bdf8; cursor: pointer;
    font-size: 0.85rem; padding: 0; text-align: left;
  }
  .btn-link:hover { color: #7dd3fc; }
  .domain-note { margin: 0; font-size: 0.78rem; color: #475569; text-align: center; }
  .domain-note strong { color: #64748b; }
</style>
