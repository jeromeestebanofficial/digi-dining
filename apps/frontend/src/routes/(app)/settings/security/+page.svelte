<script lang="ts">
  import { onMount } from 'svelte';
  import { fly, fade, scale } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { securityService, type SecurityStatus, type SessionItem } from '$lib/services/security.service';
  import { refreshPinVerifyMaterial, refreshManagerPinBundle } from '$lib/offline/pin/verify';
  import { get } from 'svelte/store';
  import { logoutAndRedirect } from '$lib/services/session.service';
  import { currentUser } from '$lib/stores/auth.store';
  import QRCode from 'qrcode';

  // ── State ──────────────────────────────────────────────────────────────
  let loading        = true;
  let status: SecurityStatus | null = null;
  let sessions: SessionItem[] = [];
  let pageError = '';

  // Password change modal
  let showPasswordModal   = false;
  let currentPassword     = '';
  let newPassword         = '';
  let confirmPassword     = '';
  let passwordSaving      = false;
  let passwordError       = '';
  let passwordSuccess     = '';

  // Sessions
  let sessionsLoading     = false;
  let revoking: number | null = null;
  let revokingOthers      = false;
  let sessionMessage      = '';

  // Session timeout settings
  let timeoutEnabled      = false;
  let timeoutMinutes      = 30;
  let timeoutSaving       = false;
  let timeoutMessage      = '';
  let timeoutError        = '';

  // Sync local timeout state when data loads
  function syncTimeoutState() {
    if (!status) return;
    timeoutEnabled = status.session_timeout_enabled;
    timeoutMinutes = status.session_timeout_minutes;
  }

  async function saveTimeoutSettings() {
    timeoutSaving = true;
    timeoutMessage = '';
    timeoutError   = '';
    try {
      const res = await securityService.updateSettings({
        session_timeout_enabled: timeoutEnabled,
        session_timeout_minutes: timeoutMinutes,
      });
      timeoutMessage = res.message;
      if (status) {
        status = {
          ...status,
          session_timeout_enabled: res.data.session_timeout_enabled,
          session_timeout_minutes: res.data.session_timeout_minutes,
        };
      }
    } catch (e: any) {
      timeoutError = e?.message ?? 'Failed to save settings.';
    } finally {
      timeoutSaving = false;
    }
  }

  // ── Helpers ────────────────────────────────────────────────────────────
  function levelColor(level: string): string {
    return ({ Excellent: '#16a34a', Good: '#2563eb', Fair: '#d97706', 'At Risk': '#dc2626' } as Record<string,string>)[level] ?? '#6b7280';
  }

  function gaugeOffset(score: number): number {
    // circumference for r=45 → 2π×45 ≈ 282.7
    return 282.7 - (282.7 * score / 100);
  }

  function timeAgo(iso: string | null): string {
    if (!iso) return 'Never';
    const diff = Date.now() - new Date(iso).getTime();
    const m = Math.floor(diff / 60000);
    if (m < 1)   return 'Just now';
    if (m < 60)  return `${m}m ago`;
    const h = Math.floor(m / 60);
    if (h < 24)  return `${h}h ago`;
    const d = Math.floor(h / 24);
    if (d < 30)  return `${d}d ago`;
    return new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  /** Human-readable time until a future ISO timestamp (PIN lockout). */
  function unlockInLabel(iso: string | null): string {
    if (!iso) return '';
    const ms = new Date(iso).getTime() - Date.now();
    if (ms <= 0) return 'shortly';
    const m = Math.ceil(ms / 60000);
    if (m <= 1) return 'in about a minute';
    if (m < 60) return `in about ${m} minutes`;
    const h = Math.floor(m / 60);
    return `in about ${h} hour${h === 1 ? '' : 's'}`;
  }

  function deviceLabel(name: string): string {
    const n = name.toLowerCase();
    if (n.includes('kds'))     return 'KDS Device';
    if (n.includes('mobile'))  return 'Mobile';
    if (n.includes('api'))     return 'API Client';
    return 'Browser Session';
  }

  function deviceIcon(name: string): string {
    const n = name.toLowerCase();
    if (n.includes('kds'))    return 'M4 5h16v10H4V5zm2 2v6h12V7H6zm-2 12h16v2H4v-2z';
    if (n.includes('mobile')) return 'M17 2H7C5.9 2 5 2.9 5 4v16c0 1.1.9 2 2 2h10c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H7V6h10v10z';
    // default: monitor/browser
    return 'M20 18c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2H4c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2H0v2h24v-2h-4zM4 6h16v10H4V6z';
  }

  // password strength
  function passwordStrength(pw: string): { label: string; pct: number; color: string } {
    if (!pw) return { label: '', pct: 0, color: '' };
    let s = 0;
    if (pw.length >= 8)              s++;
    if (pw.length >= 12)             s++;
    if (/[A-Z]/.test(pw))           s++;
    if (/[a-z]/.test(pw))           s++;
    if (/[0-9]/.test(pw))           s++;
    if (/[^A-Za-z0-9]/.test(pw))   s++;
    if (s <= 2) return { label: 'Weak',   pct: 33,  color: '#dc2626' };
    if (s <= 4) return { label: 'Fair',   pct: 66,  color: '#d97706' };
    return      { label: 'Strong', pct: 100, color: '#16a34a' };
  }

  // ── Load data ──────────────────────────────────────────────────────────
  async function loadStatus() {
    try {
      const [secRes, sessRes] = await Promise.all([
        securityService.getStatus(),
        securityService.getSessions(),
      ]);
      status   = secRes.data;
      sessions = sessRes.data;
      syncTimeoutState();
    } catch (e: any) {
      pageError = e?.message ?? 'Failed to load security data.';
    } finally {
      loading = false;
    }
  }

  onMount(() => { void loadStatus(); });

  // ── Password change ────────────────────────────────────────────────────
  function openPasswordModal() {
    currentPassword = ''; newPassword = ''; confirmPassword = '';
    passwordError = ''; passwordSuccess = '';
    showPasswordModal = true;
  }

  async function handleChangePassword() {
    passwordError = '';
    if (!currentPassword || !newPassword || !confirmPassword) {
      passwordError = 'All fields are required.'; return;
    }
    if (newPassword !== confirmPassword) {
      passwordError = 'New passwords do not match.'; return;
    }
    if (newPassword.length < 8) {
      passwordError = 'Password must be at least 8 characters.'; return;
    }

    passwordSaving = true;
    try {
      const res = await securityService.changePassword({
        current_password:      currentPassword,
        password:              newPassword,
        password_confirmation: confirmPassword,
      });
      passwordSuccess = res.message;
      // Reload sessions — other sessions were revoked
      const sessRes = await securityService.getSessions();
      sessions = sessRes.data;
      // Reload score — security factors may have changed
      const secRes = await securityService.getStatus();
      status = secRes.data;
      setTimeout(() => { showPasswordModal = false; passwordSuccess = ''; }, 2000);
    } catch (e: any) {
      passwordError = e?.body?.errors?.current_password?.[0] ?? e?.message ?? 'Failed to change password.';
    } finally {
      passwordSaving = false;
    }
  }

  // ── Sessions ───────────────────────────────────────────────────────────
  async function revokeSession(id: number) {
    revoking = id;
    sessionMessage = '';
    try {
      await securityService.revokeSession(id);
      sessions = sessions.filter((s) => s.id !== id);
      if (status) status = { ...status, session_count: status.session_count - 1 };
      sessionMessage = 'Session revoked.';
    } catch (e: any) {
      sessionMessage = e?.message ?? 'Failed to revoke session.';
    } finally {
      revoking = null;
    }
  }

  async function revokeOthers() {
    revokingOthers = true;
    sessionMessage = '';
    try {
      const res = await securityService.revokeOtherSessions();
      sessions = sessions.filter((s) => s.is_current);
      if (status) status = { ...status, session_count: 1 };
      sessionMessage = res.revoked_count > 0
        ? `${res.revoked_count} session(s) revoked.`
        : 'No other sessions to revoke.';
    } catch (e: any) {
      sessionMessage = e?.message ?? 'Failed to revoke sessions.';
    } finally {
      revokingOthers = false;
    }
  }

  // ── Email Verification ────────────────────────────────────────────────
  let emailVerifSending  = false;
  let emailVerifMessage  = '';
  let emailVerifError    = '';

  async function handleResendVerification() {
    emailVerifSending = true;
    emailVerifMessage = '';
    emailVerifError   = '';
    try {
      const res = await securityService.resendVerificationEmail();
      emailVerifMessage = res.message;
    } catch (e: any) {
      emailVerifError = e?.message ?? 'Failed to send verification email.';
    } finally {
      emailVerifSending = false;
    }
  }

  // ── PIN ───────────────────────────────────────────────────────────────
  let showPinModal     = false;
  let pinCurrentPin    = '';
  let pinNewPin        = '';
  let pinConfirmPin    = '';
  let pinSaving        = false;
  let pinError         = '';
  let pinSuccess       = '';

  function openPinModal() {
    pinCurrentPin = ''; pinNewPin = ''; pinConfirmPin = '';
    pinError = ''; pinSuccess = '';
    showPinModal = true;
  }

  async function handleChangePin() {
    pinError = '';
    if (!pinCurrentPin || !pinNewPin || !pinConfirmPin) {
      pinError = 'All fields are required.'; return;
    }
    if (!/^\d{6}$/.test(pinNewPin)) {
      pinError = 'PIN must be exactly 6 digits.'; return;
    }
    if (pinNewPin !== pinConfirmPin) {
      pinError = 'New PINs do not match.'; return;
    }
    if (pinNewPin === '999999') {
      pinError = 'PIN cannot be the default value.'; return;
    }
    pinSaving = true;
    try {
      const res = await securityService.changePin({ current_pin: pinCurrentPin, new_pin: pinNewPin });
      pinSuccess = res.message;
      const secRes = await securityService.getStatus();
      status = secRes.data;
      // Refresh the offline PIN verify material so the cached bcrypt hash
      // matches the new PIN (otherwise offline cancel/void would reject it).
      const u = get(currentUser);
      if (u) {
        void refreshManagerPinBundle(u, () => securityService.getManagerPinVerifyBundle());
        if (u.role === 'owner' || u.role === 'manager') {
          void refreshPinVerifyMaterial(u, () => securityService.getPinVerifyMaterial());
        }
      }
      setTimeout(() => { showPinModal = false; pinSuccess = ''; }, 2000);
    } catch (e: any) {
      pinError = e?.message ?? 'Failed to update PIN.';
    } finally {
      pinSaving = false;
    }
  }

  // ── Forgot PIN (recovery) ─────────────────────────────────────────────
  let showForgotPinModal = false;
  /** pick | email-check | email-otp | email-new | email-done | mgr-done */
  let forgotStep: 'pick' | 'email-check' | 'email-otp' | 'email-new' | 'email-done' | 'mgr-done' = 'pick';
  let forgotBusy = false;
  let forgotErr = '';
  let recoveryMaskedEmail = '';
  let recoveryToken = '';
  let forgotOtp = '';
  let forgotNewPin = '';
  let forgotConfirmPin = '';

  $: userRole = $currentUser?.role ?? 'staff';
  $: canEmailRecovery = userRole === 'owner' || userRole === 'manager';
  $: canManagerRequestPath = userRole === 'staff';

  function openForgotPinModal() {
    forgotErr = '';
    forgotStep = 'pick';
    recoveryMaskedEmail = '';
    recoveryToken = '';
    forgotOtp = '';
    forgotNewPin = '';
    forgotConfirmPin = '';
    showForgotPinModal = true;
  }

  function closeForgotPinModal() {
    showForgotPinModal = false;
  }

  async function recoverySendEmail() {
    forgotErr = '';
    forgotBusy = true;
    try {
      const res = await securityService.pinRecoveryEmailSend();
      recoveryMaskedEmail = res.data.masked_email;
      forgotStep = 'email-check';
      setTimeout(() => {
        forgotStep = 'email-otp';
      }, 1400);
    } catch (e: any) {
      forgotErr = e?.message ?? 'Could not send code.';
    } finally {
      forgotBusy = false;
    }
  }

  async function recoveryVerifyOtp() {
    forgotErr = '';
    if (!/^\d{6}$/.test(forgotOtp)) {
      forgotErr = 'Enter the 6-digit code.';
      return;
    }
    forgotBusy = true;
    try {
      const res = await securityService.pinRecoveryEmailVerify({ otp: forgotOtp });
      recoveryToken = res.data.recovery_token;
      forgotStep = 'email-new';
    } catch (e: any) {
      forgotErr = e?.message ?? 'Invalid code.';
    } finally {
      forgotBusy = false;
    }
  }

  async function recoveryCompleteNewPin() {
    forgotErr = '';
    if (!/^\d{6}$/.test(forgotNewPin) || forgotNewPin !== forgotConfirmPin) {
      forgotErr = 'Enter matching 6-digit PINs.';
      return;
    }
    if (forgotNewPin === '999999') {
      forgotErr = 'Choose a PIN other than the default.';
      return;
    }
    forgotBusy = true;
    try {
      await securityService.pinRecoveryEmailComplete({
        recovery_token: recoveryToken,
        new_pin: forgotNewPin,
        new_pin_confirmation: forgotConfirmPin,
      });
      forgotStep = 'email-done';
      const secRes = await securityService.getStatus();
      status = secRes.data;
    } catch (e: any) {
      forgotErr = e?.message ?? 'Could not save PIN.';
    } finally {
      forgotBusy = false;
    }
  }

  async function recoveryManagerRequest() {
    forgotErr = '';
    forgotBusy = true;
    try {
      await securityService.pinRecoveryManagerRequest();
      forgotStep = 'mgr-done';
    } catch (e: any) {
      forgotErr = e?.message ?? 'Could not send request.';
    } finally {
      forgotBusy = false;
    }
  }

  // ── 2FA ───────────────────────────────────────────────────────────────
  let show2faSetupModal   = false;
  let show2faDisableModal = false;
  let tfaSecret           = '';
  let tfaQrDataUrl        = '';
  let tfaCode             = '';
  let tfaPassword         = '';
  let tfaLoading          = false;
  let tfaError            = '';
  let tfaSuccess          = '';
  let tfaSetupLoading     = false;
  let tfaRecoveryEmailLoading = false;
  let tfaRecoveryAcknowledged = false;
  let tfaRecoveryCodes: string[] = [];

  async function open2faSetup() {
    tfaError = ''; tfaCode = ''; tfaSuccess = ''; tfaRecoveryAcknowledged = false; tfaRecoveryCodes = [];
    tfaSetupLoading = true;
    try {
      const res = await securityService.setup2fa();
      tfaSecret = res.secret;
      tfaQrDataUrl = await QRCode.toDataURL(res.qr_code_uri, { width: 200, margin: 2 });
      show2faSetupModal = true;
    } catch (e: any) {
      pageError = e?.message ?? 'Failed to start 2FA setup.';
    } finally {
      tfaSetupLoading = false;
    }
  }

  async function handle2faEnable() {
    tfaError = '';
    if (!/^\d{6}$/.test(tfaCode)) { tfaError = 'Enter a 6-digit code.'; return; }
    tfaLoading = true;
    try {
      const res = await securityService.enable2fa({ totp_code: tfaCode, recovery_codes_acknowledged: tfaRecoveryAcknowledged });
      tfaSuccess = res.message;
      tfaRecoveryCodes = res.recovery_codes ?? [];
      const secRes = await securityService.getStatus();
      status = secRes.data;
      setTimeout(() => { show2faSetupModal = false; tfaSuccess = ''; }, 2000);
    } catch (e: any) {
      tfaError = e?.message ?? 'Invalid code. Please try again.';
    } finally {
      tfaLoading = false;
    }
  }

  function open2faDisable() {
    tfaCode = ''; tfaPassword = ''; tfaError = ''; tfaSuccess = '';
    show2faDisableModal = true;
  }

  async function handle2faDisable() {
    tfaError = '';
    if (!tfaPassword) { tfaError = 'Password is required.'; return; }
    if (!/^\d{6}$/.test(tfaCode)) { tfaError = 'Enter a 6-digit code.'; return; }
    if (!tfaRecoveryAcknowledged) { tfaError = 'Please confirm that you saved your recovery codes.'; return; }
    tfaLoading = true;
    try {
      const res = await securityService.disable2fa({ totp_code: tfaCode, current_password: tfaPassword });
      tfaSuccess = res.message;
      const secRes = await securityService.getStatus();
      status = secRes.data;
      setTimeout(() => { show2faDisableModal = false; tfaSuccess = ''; }, 2000);
    } catch (e: any) {
      tfaError = e?.message ?? 'Failed to disable 2FA.';
    } finally {
      tfaLoading = false;
    }
  }

  async function send2faRecoveryEmail() {
    if (!$currentUser?.email || tfaRecoveryEmailLoading) return;
    tfaRecoveryEmailLoading = true;
    tfaError = '';
    tfaSuccess = '';
    try {
      const res = await securityService.request2faRecoveryEmail({ email: $currentUser.email });
      tfaSuccess = res.masked_email
        ? `Recovery link sent to ${res.masked_email}.`
        : (res.message ?? 'Recovery link sent if account is eligible.');
    } catch (e: any) {
      tfaError = e?.message ?? 'Failed to send recovery link.';
    } finally {
      tfaRecoveryEmailLoading = false;
    }
  }

  $: pwStrength = passwordStrength(newPassword);
  $: otherSessions = sessions.filter((s) => !s.is_current);
</script>

<svelte:head>
  <title>Security & Privacy | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
  <div class="page">

  {#if loading}
    <div class="sk-settings__cards" in:fade>
      <div class="sk-surface">
        <div class="sk sk-title" style="width:180px;margin-bottom:12px"></div>
        <div class="sk-row">
          <div class="sk sk-circle" style="width:100px;height:100px"></div>
          <div class="sk-stack" style="flex:1">
            <div class="sk sk-line" style="width:120px"></div>
            <div class="sk sk-line" style="width:80px"></div>
          </div>
        </div>
      </div>
      <div class="sk-surface">
        <div class="sk sk-title" style="width:160px;margin-bottom:12px"></div>
        <div class="sk-stack">
          {#each { length: 3 } as _}<div class="sk sk-table-row"></div>{/each}
        </div>
      </div>
    </div>
  {:else if pageError}
    <div class="banner banner-error" in:fade>{pageError}</div>
  {:else if status}
    <div class="grid" in:fly={{ y: 16, duration: 300 }}>

      <!-- ── Hero: Security Score ──────────────────── -->
      <div class="card hero-card">
        <div class="hero-left">
          <p class="kicker">Account Shield</p>
          <h1>Security & Privacy</h1>
          <p class="hero-sub">Manage your access credentials and active sessions.</p>

          <div class="level-tag" style="background:{levelColor(status.level)}20; color:{levelColor(status.level)}">
            {status.level}
          </div>

          <!-- Factor checklist -->
          <ul class="factor-list">
            {#each status.factors as f}
              <li class="factor" class:met={f.met}>
                <div class="factor-icon">
                  {#if f.met}
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                      <polyline points="20 6 9 17 4 12"/>
                    </svg>
                  {:else}
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                      <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
                    </svg>
                  {/if}
                </div>
                <div class="factor-body">
                  <span class="factor-label">{f.label}</span>
                  <span class="factor-detail">{f.detail}</span>
                </div>
                <span class="factor-pts">+{f.points}</span>
              </li>
            {/each}
          </ul>
        </div>

        <!-- Gauge -->
        <div class="hero-right">
          <div class="gauge">
            <svg viewBox="0 0 100 100">
              <circle class="gauge-bg" cx="50" cy="50" r="45"/>
              <circle
                class="gauge-meter"
                cx="50" cy="50" r="45"
                style="stroke:{levelColor(status.level)}; stroke-dashoffset:{gaugeOffset(status.score)}"
              />
            </svg>
            <div class="gauge-inner">
              <span class="gauge-score">{status.score}</span>
              <span class="gauge-label" style="color:{levelColor(status.level)}">{status.level}</span>
            </div>
          </div>
          <p class="gauge-sub">{status.score}/100 security score</p>
        </div>
      </div>

      <!-- ── Password ──────────────────────────────── -->
      <div class="card" in:fly={{ y: 16, duration: 300, delay: 60 }}>
        <div class="card-head">
          <div class="card-icon-wrap">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/>
            </svg>
          </div>
          <div>
            <h3>Password</h3>
            <p>Use a strong, unique password for this account.</p>
          </div>
        </div>
        <button class="btn-outline" on:click={openPasswordModal}>Change Password</button>
      </div>

      <!-- ── Two-Factor Authentication ──────────────── -->
      <div class="card" in:fly={{ y: 16, duration: 300, delay: 75 }}>
        <div class="card-head">
          <div class="card-icon-wrap" class:icon-success={status.totp_enabled}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/>
            </svg>
          </div>
          <div>
            <h3>Two-Factor Authentication</h3>
            <p>
              {#if status.totp_enabled}
                2FA is active. Your account is protected with an authenticator app.
                {#if status.totp_enabled_at}
                  Enabled {timeAgo(status.totp_enabled_at)}.
                {/if}
              {:else}
                Add an extra layer of security with an authenticator app (TOTP).
              {/if}
            </p>
          </div>
        </div>

        {#if status.totp_enabled}
          <div class="tfa-row">
            <span class="status-badge badge-green">Enabled</span>
            <button class="btn-outline" on:click={send2faRecoveryEmail} disabled={tfaRecoveryEmailLoading} style="margin-left:auto">
              {tfaRecoveryEmailLoading ? 'Sending…' : 'Email Recovery Link'}
            </button>
            <button class="btn-danger-soft" on:click={open2faDisable}>
              Disable 2FA
            </button>
          </div>
        {:else}
          <button
            class="btn-outline"
            on:click={open2faSetup}
            disabled={tfaSetupLoading}
          >
            {tfaSetupLoading ? 'Loading…' : 'Set Up 2FA'}
          </button>
        {/if}
      </div>

      <!-- ── Action PIN ───────────────────────────── -->
      <div class="card" in:fly={{ y: 16, duration: 300, delay: 82 }}>
        <div class="card-head">
          <div
            class="card-icon-wrap"
            class:icon-success={status.pin_set && !status.pin_must_change}
            class:icon-warn={status.pin_set && status.pin_must_change}
            class:icon-danger={status.pin_locked}
          >
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M12 2C8.13 2 5 5.13 5 9v3H4a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V9c0-3.87-3.13-7-7-7zm0 2c2.76 0 5 2.24 5 5v3H7V9c0-2.76 2.24-5 5-5zm0 9a2 2 0 1 1 0 4 2 2 0 0 1 0-4z"/>
            </svg>
          </div>
          <div>
            <h3>Action PIN</h3>
            <p>
              {#if status.pin_locked}
                PIN is locked. Too many failed attempts.
                {#if status.pin_locked_until}Try again {unlockInLabel(status.pin_locked_until)}.{/if}
              {:else if !status.pin_set}
                No PIN set. Default PIN is 999999 — change it before use.
              {:else if status.pin_must_change}
                Default PIN detected. Change it to enable cancel, void, and refund actions.
              {:else}
                PIN is configured for cancellations, voids, and refunds.
              {/if}
            </p>
          </div>
        </div>

        {#if status.pin_locked}
          <span class="status-badge badge-red">Locked</span>
        {:else if !status.pin_set || status.pin_must_change}
          <div class="pin-warn-row">
            <span class="status-badge badge-amber">{status.pin_set ? 'Must Change' : 'Not Configured'}</span>
            <button class="btn-outline" on:click={openPinModal} style="margin-left:auto">
              {status.pin_set ? 'Change PIN' : 'Set PIN'}
            </button>
          </div>
        {:else}
          <button class="btn-outline" on:click={openPinModal}>Change PIN</button>
        {/if}
        <p class="forgot-pin-wrap">
          <button type="button" class="link-quiet" on:click={openForgotPinModal}>Forgot PIN?</button>
        </p>
      </div>

      <!-- ── Email Verification ────────────────────── -->
      <div class="card" in:fly={{ y: 16, duration: 300, delay: 90 }}>
        <div class="card-head">
          <div class="card-icon-wrap" class:icon-success={status.email_verified} class:icon-warn={!status.email_verified}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
              <polyline points="22,6 12,13 2,6"/>
            </svg>
          </div>
          <div>
            <h3>Email Verification</h3>
            <p>
              {#if status.email_verified}
                Your email is verified and secure.
              {:else}
                Your email is not yet verified — some features may be limited.
              {/if}
            </p>
          </div>
        </div>
        {#if status.email_verified}
          <span class="status-badge badge-green">Verified</span>
        {:else}
          <div class="email-verif-actions">
            <span class="status-badge badge-amber">Not Verified</span>
            <button
              class="btn-outline"
              on:click={handleResendVerification}
              disabled={emailVerifSending}
            >
              {emailVerifSending ? 'Sending…' : 'Resend Verification Email'}
            </button>
          </div>
          {#if emailVerifMessage}
            <div class="banner banner-success" in:fly={{ y: -4, duration: 150 }}>{emailVerifMessage}</div>
          {/if}
          {#if emailVerifError}
            <div class="banner banner-error" in:fly={{ y: -4, duration: 150 }}>{emailVerifError}</div>
          {/if}
        {/if}
      </div>

      <!-- ── Session Timeout ──────────────────────── -->
      <div class="card timeout-card" in:fly={{ y: 16, duration: 300, delay: 105 }}>
        <div class="card-head">
          <div class="card-icon-wrap">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
            </svg>
          </div>
          <div>
            <h3>Session Timeout</h3>
            <p>Automatically sign out after a period of inactivity.</p>
          </div>
        </div>

        <div class="timeout-body">
          <div class="timeout-toggle-row">
            <div class="timeout-toggle-info">
              <span class="timeout-toggle-label">Auto sign-out after inactivity</span>
              <span class="timeout-toggle-sub">When enabled, your session will expire after the set idle period.</span>
            </div>
            <button
              class="toggle-switch"
              class:toggle-on={timeoutEnabled}
              on:click={() => (timeoutEnabled = !timeoutEnabled)}
              role="switch"
              aria-checked={timeoutEnabled}
              aria-label="Enable session timeout"
            >
              <span class="toggle-thumb"></span>
            </button>
          </div>

          {#if timeoutEnabled}
            <div class="timeout-duration" in:fly={{ y: 8, duration: 200 }}>
              <label class="duration-label" for="timeout-minutes">
                Idle timeout: <strong>{timeoutMinutes} min</strong>
              </label>
              <input
                id="timeout-minutes"
                type="range"
                min="5"
                max="480"
                step="5"
                bind:value={timeoutMinutes}
                class="duration-slider"
              />
              <div class="duration-ticks">
                <span>5 min</span>
                <span>1 hr</span>
                <span>4 hr</span>
              </div>
            </div>
          {/if}

          {#if timeoutMessage}
            <div class="banner banner-success" in:fly={{ y: -4, duration: 150 }}>{timeoutMessage}</div>
          {/if}
          {#if timeoutError}
            <div class="banner banner-error" in:fly={{ y: -4, duration: 150 }}>{timeoutError}</div>
          {/if}

          <button
            class="btn-primary"
            on:click={saveTimeoutSettings}
            disabled={timeoutSaving}
          >
            {timeoutSaving ? 'Saving…' : 'Save Settings'}
          </button>
        </div>
      </div>

      <!-- ── Login Activity ────────────────────────── -->
      <div class="card" in:fly={{ y: 16, duration: 300, delay: 120 }}>
        <div class="card-head">
          <div class="card-icon-wrap" class:icon-danger={status.failed_attempts > 0}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
            </svg>
          </div>
          <div>
            <h3>Login Activity</h3>
            <p>
              {#if status.is_locked}
                Account temporarily locked until {status.locked_until ? new Date(status.locked_until).toLocaleTimeString() : '—'}.
              {:else if status.failed_attempts > 0}
                {status.failed_attempts} failed login attempt{status.failed_attempts > 1 ? 's' : ''} on record.
              {:else}
                No suspicious login activity detected.
              {/if}
            </p>
          </div>
        </div>
        <div class="stat-row">
          <div class="stat">
            <span class="stat-val" class:stat-danger={status.failed_attempts > 0}>{status.failed_attempts}</span>
            <span class="stat-label">Failed Attempts</span>
          </div>
          <div class="stat">
            <span class="stat-val">{status.last_login_at ? timeAgo(status.last_login_at) : '—'}</span>
            <span class="stat-label">Last Login</span>
          </div>
          <div class="stat">
            <span class="stat-val">{status.session_count}</span>
            <span class="stat-label">Active Sessions</span>
          </div>
        </div>
      </div>

      <!-- ── Active Sessions ───────────────────────── -->
      <div class="card sessions-card" in:fly={{ y: 16, duration: 300, delay: 150 }}>
        <div class="sessions-head">
          <div>
            <h3>Active Sessions</h3>
            <p>Devices currently signed into your account.</p>
          </div>
          {#if otherSessions.length > 0}
            <button
              class="btn-danger-soft"
              on:click={revokeOthers}
              disabled={revokingOthers}
            >
              {revokingOthers ? 'Revoking…' : 'Revoke All Others'}
            </button>
          {/if}
        </div>

        {#if sessionMessage}
          <div class="banner banner-info" in:fly={{ y: -4, duration: 150 }}>{sessionMessage}</div>
        {/if}

        <div class="session-list">
          {#each sessions as s (s.id)}
            <div class="session-row" class:session-current={s.is_current} in:fade={{ duration: 150 }}>
              <div class="session-icon">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                  <path d="{deviceIcon(s.name)}"/>
                </svg>
              </div>
              <div class="session-info">
                <span class="session-name">{deviceLabel(s.name)}</span>
                <span class="session-meta">
                  {#if s.is_current}<strong class="current-tag">Current</strong> · {/if}
                  {s.last_used_at ? `Last active ${timeAgo(s.last_used_at)}` : `Created ${timeAgo(s.created_at)}`}
                </span>
              </div>
              {#if !s.is_current}
                <button
                  class="revoke-btn"
                  on:click={() => revokeSession(s.id)}
                  disabled={revoking === s.id}
                >
                  {revoking === s.id ? '…' : 'Revoke'}
                </button>
              {/if}
            </div>
          {:else}
            <p class="empty-msg">No active sessions found.</p>
          {/each}
        </div>
      </div>

      <!-- ── Danger Zone ───────────────────────────── -->
      <div class="card danger-card" in:fly={{ y: 16, duration: 300, delay: 180 }}>
        <div class="card-head">
          <div class="card-icon-wrap icon-danger">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
              <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
          </div>
          <div>
            <h3>Critical Actions</h3>
            <p>Permanent account-level operations. Proceed carefully.</p>
          </div>
        </div>
        <div class="danger-actions">
          <button
            class="btn-danger-soft"
            on:click={revokeOthers}
            disabled={revokingOthers || otherSessions.length === 0}
          >
            Sign Out All Other Devices
          </button>
          <button class="btn-danger" on:click={() => logoutAndRedirect()}>
            Sign Out Everywhere
          </button>
        </div>
      </div>

    </div>
  {/if}
</div><!-- page -->
</div><!-- page-scroll-area -->
</div><!-- page-viewport -->

<!-- ── Change Password Modal ──────────────────────────────────────────── -->
{#if showPasswordModal}
  <div
    class="overlay"
    in:fade={{ duration: 200 }}
    out:fade={{ duration: 150 }}
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="modal" in:fly={{ y: 24, duration: 300 }}>
      <div class="modal-head">
        <h2>Change Password</h2>
        <button type="button" class="modal-close" aria-label="Close" on:click={() => (showPasswordModal = false)} disabled={passwordSaving}>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>

      <p class="modal-sub">After changing your password, all other active sessions will be signed out automatically.</p>

      {#if passwordError}
        <div class="banner banner-error" in:fly={{ y: -4, duration: 150 }}>{passwordError}</div>
      {/if}
      {#if passwordSuccess}
        <div class="banner banner-success" in:fly={{ y: -4, duration: 150 }}>{passwordSuccess}</div>
      {/if}

      <div class="modal-fields">
        <div class="field">
          <label for="cur-pw">Current Password</label>
          <input
            id="cur-pw"
            type="password"
            bind:value={currentPassword}
            placeholder="Enter current password"
            disabled={passwordSaving}
          />
        </div>

        <div class="field-divider"></div>

        <div class="field">
          <label for="new-pw">New Password</label>
          <input
            id="new-pw"
            type="password"
            bind:value={newPassword}
            placeholder="At least 8 characters"
            disabled={passwordSaving}
          />
          {#if newPassword}
            <div class="pw-strength-bar">
              <div class="pw-strength-fill" style="width:{pwStrength.pct}%; background:{pwStrength.color}"></div>
            </div>
            <span class="pw-strength-label" style="color:{pwStrength.color}">{pwStrength.label}</span>
          {/if}
        </div>

        <div class="field">
          <label for="conf-pw">Confirm New Password</label>
          <input
            id="conf-pw"
            type="password"
            bind:value={confirmPassword}
            placeholder="Repeat new password"
            disabled={passwordSaving}
            class:input-error={confirmPassword && newPassword !== confirmPassword}
          />
          {#if confirmPassword && newPassword !== confirmPassword}
            <span class="field-error">Passwords do not match</span>
          {/if}
        </div>
      </div>

      <div class="modal-actions">
        <button class="btn-secondary" on:click={() => (showPasswordModal = false)} disabled={passwordSaving}>
          Cancel
        </button>
        <button
          class="btn-primary"
          on:click={handleChangePassword}
          disabled={passwordSaving || !currentPassword || !newPassword || !confirmPassword}
        >
          {passwordSaving ? 'Updating…' : 'Update Password'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- ── Change PIN Modal ──────────────────────────────────────────────── -->
{#if showPinModal}
  <div
    class="overlay"
    in:fade={{ duration: 200 }}
    out:fade={{ duration: 150 }}
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="modal" in:fly={{ y: 24, duration: 300 }}>
      <div class="modal-head">
        <h2>Action PIN</h2>
        <button type="button" class="modal-close" aria-label="Close" on:click={() => (showPinModal = false)} disabled={pinSaving}>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>

      <p class="modal-sub">Enter your current PIN (or <strong>999999</strong> if you haven't changed it), then set a new 6-digit PIN.</p>

      {#if pinError}
        <div class="banner banner-error" in:fly={{ y: -4, duration: 150 }}>{pinError}</div>
      {/if}
      {#if pinSuccess}
        <div class="banner banner-success" in:fly={{ y: -4, duration: 150 }}>{pinSuccess}</div>
      {/if}

      <div class="modal-fields">
        <div class="field">
          <label for="cur-pin">Current PIN</label>
          <input
            id="cur-pin"
            type="password"
            inputmode="numeric"
            maxlength="6"
            bind:value={pinCurrentPin}
            placeholder="6-digit PIN"
            disabled={pinSaving}
          />
        </div>
        <div class="field-divider"></div>
        <div class="field">
          <label for="new-pin">New PIN</label>
          <input
            id="new-pin"
            type="password"
            inputmode="numeric"
            maxlength="6"
            bind:value={pinNewPin}
            placeholder="6-digit PIN"
            disabled={pinSaving}
          />
        </div>
        <div class="field">
          <label for="confirm-pin">Confirm New PIN</label>
          <input
            id="confirm-pin"
            type="password"
            inputmode="numeric"
            maxlength="6"
            bind:value={pinConfirmPin}
            placeholder="Repeat new PIN"
            disabled={pinSaving}
            class:input-error={pinConfirmPin && pinNewPin !== pinConfirmPin}
          />
          {#if pinConfirmPin && pinNewPin !== pinConfirmPin}
            <span class="field-error">PINs do not match</span>
          {/if}
        </div>
      </div>

      <div class="modal-actions">
        <button class="btn-secondary" on:click={() => (showPinModal = false)} disabled={pinSaving}>
          Cancel
        </button>
        <button
          class="btn-primary"
          on:click={handleChangePin}
          disabled={pinSaving || !pinCurrentPin || !pinNewPin || !pinConfirmPin}
        >
          {pinSaving ? 'Saving…' : 'Update PIN'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- ── Forgot PIN recovery ─────────────────────────────────────────────── -->
{#if showForgotPinModal}
  <div
    class="overlay"
    in:fade={{ duration: 200 }}
    out:fade={{ duration: 150 }}
    role="dialog"
    aria-modal="true"
    aria-labelledby="forgot-pin-title"
    tabindex="-1"
  >
    <div class="modal modal-wide" in:fly={{ y: 24, duration: 300 }}>
      <div class="modal-head">
        <h2 id="forgot-pin-title">Recover action PIN</h2>
        <button
          type="button"
          class="modal-close"
          aria-label="Close"
          on:click={closeForgotPinModal}
          disabled={forgotBusy}
        >
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>

      {#if forgotErr}
        <div class="banner banner-error" in:fly={{ y: -4, duration: 150 }}>{forgotErr}</div>
      {/if}

      {#if forgotStep === 'pick'}
        <p class="modal-sub">
          {#if canEmailRecovery}
            We will send a verification code to your registered email address.
          {:else}
            Ask a manager or owner at your branch to approve a PIN reset. They will get a notification.
          {/if}
        </p>
        <div class="recovery-cards" class:recovery-cards--single={!canEmailRecovery || !canManagerRequestPath}>
          {#if canEmailRecovery}
            <button
              type="button"
              class="recovery-card"
              on:click={() => void recoverySendEmail()}
              disabled={forgotBusy}
              aria-label="Recover PIN via email"
            >
              <span class="recovery-card-icon" aria-hidden="true">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                  <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                  <polyline points="22,6 12,13 2,6"/>
                </svg>
              </span>
              <span class="recovery-card-title">Via email</span>
              <span class="recovery-card-desc">We will send a 6-digit code to your registered email.</span>
            </button>
          {/if}
          {#if canManagerRequestPath}
            <button
              type="button"
              class="recovery-card"
              on:click={() => void recoveryManagerRequest()}
              disabled={forgotBusy}
              aria-label="Recover PIN via manager or owner"
            >
              <span class="recovery-card-icon" aria-hidden="true">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                  <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                  <circle cx="9" cy="7" r="4"/>
                  <path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
              </span>
              <span class="recovery-card-title">Via manager or owner</span>
              <span class="recovery-card-desc">Notify managers at your branch to approve a reset.</span>
            </button>
          {/if}
        </div>
        {#if !canEmailRecovery}
          <p class="recovery-hint muted">Email recovery is only available for owner and manager accounts.</p>
        {/if}
      {:else if forgotStep === 'email-check'}
        <div class="recovery-success-anim" in:fade={{ duration: 200 }}>
          <div class="recovery-check-ring" in:scale={{ duration: 280, start: 0.85 }}>
            <svg class="recovery-check-ico" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <polyline points="20 6 9 17 4 12"/>
            </svg>
          </div>
          <p class="recovery-sent-title">Code sent</p>
          <p class="modal-sub">We sent a code to <strong>{recoveryMaskedEmail}</strong></p>
        </div>
      {:else if forgotStep === 'email-otp'}
        <p class="modal-sub">Enter the code we sent to <strong>{recoveryMaskedEmail}</strong></p>
        <div class="modal-fields">
          <div class="field">
            <label for="rec-otp">6-digit code</label>
            <input
              id="rec-otp"
              type="text"
              inputmode="numeric"
              maxlength="6"
              bind:value={forgotOtp}
              disabled={forgotBusy}
              autocomplete="one-time-code"
            />
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn-secondary" type="button" on:click={() => (forgotStep = 'pick')} disabled={forgotBusy}>Back</button>
          <button class="btn-primary" type="button" on:click={() => void recoveryVerifyOtp()} disabled={forgotBusy || forgotOtp.length < 6}>
            {forgotBusy ? 'Checking…' : 'Continue'}
          </button>
        </div>
      {:else if forgotStep === 'email-new'}
        <p class="modal-sub">Choose a new 6-digit PIN (not 999999).</p>
        <div class="modal-fields">
          <div class="field">
            <label for="rec-np">New PIN</label>
            <input
              id="rec-np"
              type="password"
              inputmode="numeric"
              maxlength="6"
              bind:value={forgotNewPin}
              disabled={forgotBusy}
            />
          </div>
          <div class="field">
            <label for="rec-nc">Confirm PIN</label>
            <input
              id="rec-nc"
              type="password"
              inputmode="numeric"
              maxlength="6"
              bind:value={forgotConfirmPin}
              disabled={forgotBusy}
            />
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn-secondary" type="button" on:click={() => (forgotStep = 'email-otp')} disabled={forgotBusy}>Back</button>
          <button
            class="btn-primary"
            type="button"
            on:click={() => void recoveryCompleteNewPin()}
            disabled={forgotBusy || forgotNewPin.length < 6 || forgotConfirmPin.length < 6}
          >
            {forgotBusy ? 'Saving…' : 'Save PIN'}
          </button>
        </div>
      {:else if forgotStep === 'email-done'}
        <div class="recovery-success-anim" in:fade={{ duration: 200 }}>
          <div class="recovery-check-ring recovery-check-ring--green" in:scale={{ duration: 280, start: 0.85 }}>
            <svg class="recovery-check-ico" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <polyline points="20 6 9 17 4 12"/>
            </svg>
          </div>
          <p class="recovery-sent-title">PIN updated</p>
          <p class="modal-sub">Your new PIN is ready for voids, refunds, and cancellations.</p>
        </div>
        <div class="modal-actions">
          <button class="btn-primary" type="button" on:click={closeForgotPinModal}>Done</button>
        </div>
      {:else if forgotStep === 'mgr-done'}
        <div class="recovery-success-anim" in:fade={{ duration: 200 }}>
          <div class="recovery-check-ring recovery-check-ring--green" in:scale={{ duration: 280, start: 0.85 }}>
            <svg class="recovery-check-ico" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <polyline points="20 6 9 17 4 12"/>
            </svg>
          </div>
          <p class="recovery-sent-title">Request sent</p>
          <p class="modal-sub">
            A manager or owner will approve this on their device. Ask them to open notifications, or use Staff Management if they reset your PIN directly.
          </p>
        </div>
        <div class="modal-actions">
          <button class="btn-primary" type="button" on:click={closeForgotPinModal}>Close</button>
        </div>
      {/if}

      {#if forgotStep === 'pick' || forgotStep === 'email-otp' || forgotStep === 'email-new'}
        <div class="modal-actions modal-actions--footer">
          <button class="btn-text" type="button" on:click={closeForgotPinModal} disabled={forgotBusy}>Cancel</button>
        </div>
      {/if}
    </div>
  </div>
{/if}

<!-- ── 2FA Setup Modal ────────────────────────────────────────────────── -->
{#if show2faSetupModal}
  <div
    class="overlay"
    in:fade={{ duration: 200 }}
    out:fade={{ duration: 150 }}
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="modal modal-wide" in:fly={{ y: 24, duration: 300 }}>
      <div class="modal-head">
        <h2>Enable 2FA</h2>
        <button type="button" class="modal-close" aria-label="Close" on:click={() => (show2faSetupModal = false)} disabled={tfaLoading}>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>

      <p class="modal-sub">
        Scan the QR code with <strong>Google Authenticator</strong>, Authy, or any TOTP app.
        Then enter the 6-digit code to confirm.
      </p>

      {#if tfaError}
        <div class="banner banner-error" in:fly={{ y: -4, duration: 150 }}>{tfaError}</div>
      {/if}
      {#if tfaSuccess}
        <div class="banner banner-success" in:fly={{ y: -4, duration: 150 }}>{tfaSuccess}</div>
      {/if}

      <div class="tfa-setup-body">
        {#if tfaQrDataUrl}
          <div class="qr-wrap">
            <img src={tfaQrDataUrl} alt="2FA QR Code" class="qr-img" />
          </div>
        {/if}

        <div class="tfa-setup-right">
          <p class="tfa-manual-label">Manual setup key</p>
          <code class="tfa-secret">{tfaSecret}</code>
          <p class="tfa-manual-hint">Can't scan? Enter this key manually in your app.</p>

          <div class="field" style="margin-top:16px">
            <label for="tfa-code">Authenticator Code</label>
            <input
              id="tfa-code"
              type="text"
              inputmode="numeric"
              maxlength="6"
              bind:value={tfaCode}
              placeholder="6-digit code"
              disabled={tfaLoading}
              autocomplete="one-time-code"
            />
          </div>
          <label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px;font-size:13px;color:#475569;">
            <input type="checkbox" bind:checked={tfaRecoveryAcknowledged} disabled={tfaLoading} />
            <span>I understand this step generates one-time recovery codes and I will save them securely.</span>
          </label>
          {#if tfaRecoveryCodes.length > 0}
            <div class="banner" style="margin-top:12px;background:#f8fafc;border:1px solid #cbd5e1;">
              <strong>Backup recovery codes (save now):</strong>
              <pre style="margin-top:8px;white-space:pre-wrap;font-size:12px;">{tfaRecoveryCodes.join('\n')}</pre>
            </div>
          {/if}
        </div>
      </div>

      <div class="modal-actions">
        <button class="btn-secondary" on:click={() => (show2faSetupModal = false)} disabled={tfaLoading}>
          Cancel
        </button>
        <button
          class="btn-primary"
          on:click={handle2faEnable}
          disabled={tfaLoading || tfaCode.length !== 6 || !tfaRecoveryAcknowledged}
        >
          {tfaLoading ? 'Verifying…' : 'Enable 2FA'}
        </button>
      </div>
    </div>
  </div>
{/if}

<!-- ── 2FA Disable Modal ──────────────────────────────────────────────── -->
{#if show2faDisableModal}
  <div
    class="overlay"
    in:fade={{ duration: 200 }}
    out:fade={{ duration: 150 }}
    role="dialog"
    aria-modal="true"
    tabindex="-1"
  >
    <div class="modal" in:fly={{ y: 24, duration: 300 }}>
      <div class="modal-head">
        <h2>Disable 2FA</h2>
        <button type="button" class="modal-close" aria-label="Close" on:click={() => (show2faDisableModal = false)} disabled={tfaLoading}>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>

      <p class="modal-sub">Confirm your password and enter a code from your authenticator app to disable 2FA.</p>

      {#if tfaError}
        <div class="banner banner-error" in:fly={{ y: -4, duration: 150 }}>{tfaError}</div>
      {/if}
      {#if tfaSuccess}
        <div class="banner banner-success" in:fly={{ y: -4, duration: 150 }}>{tfaSuccess}</div>
      {/if}

      <div class="modal-fields">
        <div class="field">
          <label for="dis-password">Current Password</label>
          <input
            id="dis-password"
            type="password"
            bind:value={tfaPassword}
            placeholder="Enter your password"
            disabled={tfaLoading}
          />
        </div>
        <div class="field">
          <label for="dis-code">Authenticator Code</label>
          <input
            id="dis-code"
            type="text"
            inputmode="numeric"
            maxlength="6"
            bind:value={tfaCode}
            placeholder="6-digit code"
            disabled={tfaLoading}
            autocomplete="one-time-code"
          />
        </div>
      </div>

      <div class="modal-actions">
        <button class="btn-secondary" on:click={() => (show2faDisableModal = false)} disabled={tfaLoading}>
          Cancel
        </button>
        <button
          class="btn-danger"
          on:click={handle2faDisable}
          disabled={tfaLoading || !tfaPassword || tfaCode.length !== 6}
        >
          {tfaLoading ? 'Disabling…' : 'Disable 2FA'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  .page {
    max-width: 1100px;
  }

  /* Skeleton loading */
  .sk-settings__cards { display: flex; flex-direction: column; gap: var(--space-md); }
  .sk-surface { background: var(--color-surface-pure); border: 1px solid var(--color-stroke-sand); border-radius: var(--radius-bento-lg); padding: var(--space-lg); }
  .sk-row { display: flex; gap: var(--space-md); align-items: center; }
  .sk-stack { display: flex; flex-direction: column; gap: 10px; }
  .sk { background: linear-gradient(90deg, var(--color-field-mist) 25%, var(--color-surface-pure) 37%, var(--color-field-mist) 63%); background-size: 400% 100%; animation: sk-shimmer 1.2s ease infinite; }
  .sk-circle { width: 42px; height: 42px; border-radius: 999px; }
  .sk-title { height: 24px; border-radius: 10px; }
  .sk-line { height: 14px; border-radius: 8px; }
  .sk-table-row { height: 44px; border-radius: 6px; }
  @keyframes sk-shimmer { 0% { background-position: 100% 0; } 100% { background-position: -100% 0; } }

  /* Grid */
  .grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 20px;
  }

  /* Card base */
  .card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 28px;
    display: flex;
    flex-direction: column;
    gap: 20px;
  }

  /* Hero card */
  .hero-card {
    grid-column: 1 / -1;
    flex-direction: row;
    justify-content: space-between;
    align-items: flex-start;
    background: var(--color-nav-slate-deep);
    color: var(--color-text-inverse);
    border-color: transparent;
    gap: var(--space-2xl);
  }
  .hero-left { flex: 1; }
  .kicker {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(255,255,255,0.45);
    display: block;
    margin-bottom: var(--space-sm);
  }
  h1 {
    font-size: 36px;
    font-weight: 900;
    letter-spacing: -0.03em;
    margin: 0 0 var(--space-sm);
  }
  .hero-sub {
    font-size: 14px;
    color: rgba(255,255,255,0.5);
    margin: 0 0 var(--space-md);
    font-weight: 500;
  }
  .level-tag {
    display: inline-block;
    padding: var(--space-xs) 14px;
    border-radius: 999px;
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    margin-bottom: var(--space-lg);
  }

  /* Factor list */
  .factor-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }
  .factor {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px var(--space-md);
    border-radius: var(--radius-bento-sm);
    background: rgba(255,255,255,0.05);
    border: 1px solid rgba(255,255,255,0.06);
  }
  .factor.met { background: rgba(22,163,74,0.1); border-color: rgba(22,163,74,0.2); }
  .factor-icon {
    width: 28px;
    height: 28px;
    border-radius: var(--space-sm);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: rgba(255,255,255,0.06);
    color: rgba(255,255,255,0.35);
  }
  .factor.met .factor-icon { background: rgba(22,163,74,0.2); color: var(--color-success-bg); }
  .factor-body { flex: 1; display: flex; flex-direction: column; gap: 1px; }
  .factor-label { font-size: var(--text-sm); font-weight: 700; color: rgba(255,255,255,0.9); }
  .factor-detail { font-size: 11px; font-weight: 500; color: rgba(255,255,255,0.4); }
  .factor-pts {
    font-size: 11px;
    font-weight: 800;
    color: rgba(255,255,255,0.25);
    font-variant-numeric: tabular-nums;
  }
  .factor.met .factor-pts { color: var(--color-success-bg); }

  /* Gauge */
  .hero-right {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    flex-shrink: 0;
  }
  .gauge {
    position: relative;
    width: 150px;
    height: 150px;
  }
  .gauge svg {
    width: 100%;
    height: 100%;
    transform: rotate(-90deg);
  }
  .gauge-bg   { fill: none; stroke: rgba(255,255,255,0.08); stroke-width: 8; }
  .gauge-meter {
    fill: none;
    stroke-width: 8;
    stroke-linecap: round;
    stroke-dasharray: 282.7;
    transition: stroke-dashoffset 1s ease-out, stroke 0.4s;
  }
  .gauge-inner {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2px;
  }
  .gauge-score {
    font-size: 36px;
    font-weight: 900;
    color: var(--color-text-inverse);
    line-height: 1;
    letter-spacing: -0.02em;
  }
  .gauge-label {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }
  .gauge-sub {
    font-size: var(--text-xs);
    color: rgba(255,255,255,0.35);
    font-weight: 600;
    margin: 0;
    text-align: center;
  }

  /* Card head */
  .card-head {
    display: flex;
    align-items: flex-start;
    gap: 14px;
  }
  .card-icon-wrap {
    width: var(--space-2xl);
    height: var(--space-2xl);
    border-radius: var(--radius-bento-sm);
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .icon-success { background: var(--color-success-bg); color: var(--color-success-fg); }
  .icon-warn    { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .icon-danger  { background: var(--color-error-bg); color: var(--color-error-fg); }

  .card-head > div h3 { font-size: var(--text-lg); font-weight: 800; margin: 0 0 3px; }
  .card-head > div p  { font-size: var(--text-sm); color: var(--color-text-pebble); margin: 0; font-weight: 500; }

  /* Status badges */
  .status-badge {
    display: inline-block;
    padding: var(--space-xs) 12px;
    border-radius: 999px;
    font-size: var(--text-xs);
    font-weight: 800;
    align-self: flex-start;
  }
  .badge-green { background: var(--color-success-bg); color: var(--color-success-fg); }
  .badge-amber { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .badge-red   { background: var(--color-error-bg); color: var(--color-error-fg); }

  /* Stats row */
  .stat-row {
    display: flex;
    gap: 0;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    overflow: hidden;
  }
  .stat {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    padding: var(--space-md) 12px;
    border-right: 1px solid var(--color-stroke-sand);
  }
  .stat:last-child { border-right: none; }
  .stat-val {
    font-size: 22px;
    font-weight: 900;
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
  }
  .stat-danger { color: var(--color-error-fg); }
  .stat-label {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    text-align: center;
  }

  /* Sessions card */
  .sessions-card { grid-column: 1 / -1; }
  .sessions-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: var(--space-md);
  }
  .sessions-head h3 { font-size: var(--text-lg); font-weight: 800; margin: 0 0 3px; }
  .sessions-head p  { font-size: var(--text-sm); color: var(--color-text-pebble); margin: 0; font-weight: 500; }

  .session-list { display: flex; flex-direction: column; gap: var(--space-sm); }
  .session-row {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px var(--space-md);
    border-radius: 14px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    transition: background 0.15s;
  }
  .session-current {
    background: rgba(227,66,52,0.03);
    border-color: rgba(227,66,52,0.12);
  }
  .session-icon {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    background: var(--color-stroke-sand);
    color: var(--color-text-pebble);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .session-current .session-icon { background: rgba(227,66,52,0.08); color: var(--color-brand-persimmon); }
  .session-info { flex: 1; display: flex; flex-direction: column; gap: 2px; }
  .session-name { font-size: 14px; font-weight: 700; color: var(--color-text-ink); }
  .session-meta { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 500; }
  .current-tag  { color: var(--color-brand-persimmon); font-weight: 800; }
  .empty-msg    { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; text-align: center; padding: 20px 0; }

  .revoke-btn {
    padding: 6px 14px;
    border: 1px solid rgba(220,38,38,0.2);
    border-radius: var(--space-sm);
    background: transparent;
    color: var(--color-error-fg);
    font-size: var(--text-xs);
    font-weight: 700;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.15s;
    min-height: 44px;
  }
  .revoke-btn:hover:not(:disabled) { background: var(--color-error-bg); }
  .revoke-btn:disabled { opacity: 0.4; cursor: not-allowed; }

  /* Danger card */
  .danger-actions { display: flex; gap: 10px; flex-wrap: wrap; }

  /* Buttons */
  .btn-outline {
    padding: 10px 20px;
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    background: transparent;
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.15s;
    color: var(--color-text-ink);
    align-self: flex-start;
    min-height: 44px;
  }
  .btn-outline:hover { border-color: var(--color-text-ink); }

  .btn-primary {
    padding: 11px var(--space-lg);
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    transition: opacity 0.15s;
    min-height: 44px;
  }
  .btn-primary:hover:not(:disabled) { opacity: 0.9; }
  .btn-primary:disabled { opacity: 0.45; cursor: not-allowed; }

  .btn-secondary {
    padding: 11px 20px;
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
    cursor: pointer;
    font-family: inherit;
    transition: background 0.15s;
    min-height: 44px;
  }
  .btn-secondary:disabled { opacity: 0.45; cursor: not-allowed; }

  .btn-danger-soft {
    padding: 10px 20px;
    background: var(--color-error-bg);
    color: var(--color-error-fg);
    border: 1px solid rgba(220,38,38,0.15);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.15s;
    min-height: 44px;
  }
  .btn-danger-soft:hover:not(:disabled) { background: var(--color-error-bg); opacity: 0.85; }
  .btn-danger-soft:disabled { opacity: 0.45; cursor: not-allowed; }

  .btn-danger {
    padding: 10px 20px;
    background: var(--color-error-fg);
    color: var(--color-text-inverse);
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    transition: opacity 0.15s;
    min-height: 44px;
  }
  .btn-danger:hover { opacity: 0.85; }

  /* Banners */
  .banner {
    padding: 11px var(--space-md);
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
  }
  .banner-error   { background: var(--color-error-bg); border: 1px solid var(--color-error-bg); color: var(--color-error-fg); }
  .banner-success { background: var(--color-success-bg); border: 1px solid var(--color-success-bg); color: var(--color-success-fg); }
  .banner-info    { background: var(--color-info-bg); border: 1px solid var(--color-info-bg); color: var(--color-info-fg); }

  /* Modal overlay */
  .overlay {
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.45);
    backdrop-filter: blur(4px);
    z-index: 100;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--space-lg);
  }
  .modal {
    background: var(--color-surface-pure);
    border-radius: 20px;
    padding: 28px;
    width: 100%;
    max-width: 440px;
    box-shadow: var(--shadow-lifted);
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }
  .modal-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
  }
  .modal-head h2 { font-size: var(--text-xl); font-weight: 900; margin: 0; letter-spacing: -0.02em; }
  .modal-close {
    width: var(--space-xl);
    height: var(--space-xl);
    border: none;
    background: var(--color-field-mist);
    border-radius: var(--space-sm);
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
    transition: background 0.15s;
    min-height: 44px;
  }
  .modal-close:hover { background: var(--color-stroke-sand); }
  .modal-sub { font-size: var(--text-sm); color: var(--color-text-pebble); margin: 0; font-weight: 500; line-height: 1.5; }

  .modal-fields { display: flex; flex-direction: column; gap: 14px; }
  .field { display: flex; flex-direction: column; gap: 6px; }
  .field-divider { height: 1px; background: var(--color-stroke-sand); margin: 2px 0; }
  label {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  input[type='password'] {
    width: 100%;
    padding: 12px 14px;
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    font-size: 14px;
    font-weight: 600;
    font-family: inherit;
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    box-sizing: border-box;
    transition: border-color 0.15s;
    min-height: 44px;
  }
  input[type='password']:focus { outline: none; border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }
  input.input-error { border-color: var(--color-error-fg); }

  /* Password strength */
  .pw-strength-bar {
    height: 4px;
    background: var(--color-stroke-sand);
    border-radius: 999px;
    overflow: hidden;
    margin-top: var(--space-xs);
  }
  .pw-strength-fill {
    height: 100%;
    border-radius: 999px;
    transition: width 0.3s, background 0.3s;
  }
  .pw-strength-label { font-size: 11px; font-weight: 700; }
  .field-error { font-size: 11px; font-weight: 700; color: var(--color-error-fg); }

  .modal-actions {
    display: flex;
    gap: var(--space-sm);
    justify-content: flex-end;
    margin-top: var(--space-xs);
  }
  .modal-actions--footer {
    justify-content: center;
    margin-top: var(--space-md);
  }
  .modal-wide {
    max-width: 520px;
  }
  .btn-text {
    border: none;
    background: none;
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-pebble);
    cursor: pointer;
    padding: 8px 12px;
    border-radius: var(--radius-bento-sm);
  }
  .btn-text:hover {
    color: var(--color-text-ink);
    background: var(--color-field-mist);
  }

  .forgot-pin-wrap {
    margin: 12px 0 0;
    text-align: center;
  }
  .link-quiet {
    border: none;
    background: none;
    padding: 0;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-brand-persimmon);
    cursor: pointer;
    text-decoration: underline;
    text-underline-offset: 3px;
  }
  .link-quiet:hover {
    opacity: 0.9;
  }

  .recovery-cards {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
  }
  .recovery-cards--single {
    grid-template-columns: 1fr;
  }
  @media (max-width: 520px) {
    .recovery-cards:not(.recovery-cards--single) {
      grid-template-columns: 1fr;
    }
  }
  .recovery-card {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
    padding: 16px;
    border-radius: var(--radius-bento-sm);
    border: 1.5px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    cursor: pointer;
    text-align: left;
    transition: border-color 0.15s, background 0.15s;
    min-height: 44px;
  }
  .recovery-card:hover:not(:disabled) {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }
  .recovery-card:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
  .recovery-card-icon {
    color: var(--color-brand-persimmon);
  }
  .recovery-card-title {
    font-size: var(--text-md);
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .recovery-card-desc {
    font-size: var(--text-sm);
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.45;
  }
  .recovery-hint {
    font-size: var(--text-sm);
    margin: 8px 0 0;
  }
  .recovery-hint.muted {
    color: var(--color-text-pebble);
  }
  .recovery-success-anim {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    gap: 10px;
    padding: 8px 0 4px;
  }
  .recovery-check-ring {
    width: 72px;
    height: 72px;
    border-radius: 50%;
    background: rgba(22, 163, 74, 0.12);
    border: 2px solid rgba(22, 163, 74, 0.35);
    display: flex;
    align-items: center;
    justify-content: center;
    color: #16a34a;
  }
  .recovery-check-ring--green {
    background: rgba(22, 163, 74, 0.15);
    border-color: rgba(22, 163, 74, 0.5);
  }
  .recovery-check-ico {
    animation: recovery-pop 0.45s ease-out;
  }
  @keyframes recovery-pop {
    from {
      transform: scale(0.6);
      opacity: 0;
    }
    70% {
      transform: scale(1.05);
    }
    to {
      transform: scale(1);
      opacity: 1;
    }
  }
  .recovery-sent-title {
    font-size: var(--text-lg);
    font-weight: 900;
    margin: 0;
    color: var(--color-text-ink);
  }

  input[type='text'] {
    width: 100%;
    padding: 12px 14px;
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    font-size: 18px;
    font-weight: 700;
    letter-spacing: 0.2em;
    font-family: inherit;
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    box-sizing: border-box;
    min-height: 44px;
  }
  input[type='text']:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  /* Session timeout card */
  .timeout-card { gap: 0; }
  .timeout-body { display: flex; flex-direction: column; gap: 16px; }

  .timeout-toggle-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-md);
    padding: 16px 0;
    border-top: 1px solid var(--color-stroke-sand);
  }
  .timeout-toggle-info { display: flex; flex-direction: column; gap: 4px; }
  .timeout-toggle-label { font-size: var(--text-sm); font-weight: 700; color: var(--color-text-ink); }
  .timeout-toggle-sub { font-size: 12px; color: var(--color-text-pebble); font-weight: 500; line-height: 1.4; }

  /* Toggle switch */
  .toggle-switch {
    position: relative;
    width: 44px;
    height: 24px;
    border-radius: 999px;
    background: var(--color-stroke-sand);
    border: none;
    cursor: pointer;
    flex-shrink: 0;
    transition: background 0.2s;
    padding: 0;
  }
  .toggle-switch.toggle-on { background: var(--color-brand-persimmon); }
  .toggle-thumb {
    position: absolute;
    top: 3px;
    left: 3px;
    width: 18px;
    height: 18px;
    border-radius: 999px;
    background: #fff;
    transition: transform 0.2s;
    pointer-events: none;
    box-shadow: 0 1px 3px rgba(0,0,0,0.2);
  }
  .toggle-on .toggle-thumb { transform: translateX(20px); }

  /* Duration slider */
  .timeout-duration { display: flex; flex-direction: column; gap: 10px; }
  .duration-label { font-size: 13px; font-weight: 600; color: var(--color-text-pebble); }
  .duration-label strong { color: var(--color-text-ink); }
  .duration-slider {
    -webkit-appearance: none;
    appearance: none;
    width: 100%;
    height: 6px;
    border-radius: 999px;
    background: var(--color-stroke-sand);
    outline: none;
    cursor: pointer;
  }
  .duration-slider::-webkit-slider-thumb {
    -webkit-appearance: none;
    width: 20px;
    height: 20px;
    border-radius: 999px;
    background: var(--color-brand-persimmon);
    cursor: pointer;
    box-shadow: 0 1px 4px rgba(0,0,0,0.2);
  }
  .duration-ticks {
    display: flex;
    justify-content: space-between;
    font-size: 11px;
    color: var(--color-text-pebble);
    font-weight: 600;
  }

  /* 2FA / PIN / email-verif card helpers */
  .tfa-row { display: flex; align-items: center; gap: 12px; }
  .pin-warn-row { display: flex; align-items: center; gap: 12px; }
  .email-verif-actions { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }

  /* 2FA setup modal wide variant */
  .modal-wide { max-width: 600px; }
  .tfa-setup-body {
    display: flex;
    gap: 24px;
    align-items: flex-start;
  }
  .qr-wrap {
    flex-shrink: 0;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 12px;
    background: #fff;
  }
  .qr-img { display: block; width: 160px; height: 160px; }
  .tfa-setup-right { flex: 1; display: flex; flex-direction: column; gap: 8px; }
  .tfa-manual-label {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .tfa-secret {
    font-family: monospace;
    font-size: 13px;
    font-weight: 700;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 8px;
    padding: 10px 12px;
    word-break: break-all;
    color: var(--color-text-ink);
    letter-spacing: 0.05em;
    display: block;
  }
  .tfa-manual-hint { font-size: 11px; color: var(--color-text-pebble); font-weight: 500; margin: 0; }

  /* Text input (reuse password styles for PIN / code fields) */
  input[type='text'] {
    width: 100%;
    padding: 12px 14px;
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    font-size: 14px;
    font-weight: 600;
    font-family: inherit;
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    box-sizing: border-box;
    transition: border-color 0.15s;
    min-height: 44px;
  }
  input[type='text']:focus { outline: none; border-color: var(--color-brand-persimmon); background: var(--color-surface-pure); }

  @media (max-width: 540px) {
    .tfa-setup-body { flex-direction: column; }
    .qr-wrap { align-self: center; }
  }

  /* Responsive */
  @media (max-width: 860px) {
    .grid { grid-template-columns: 1fr; }
    .sessions-card { grid-column: 1; }
    .hero-card { flex-direction: column; }
    .hero-right { align-self: center; }
  }
  @media (max-width: 560px) {
    .page { max-width: 100%; }
    h1 { font-size: 26px; }
    .stat-row { flex-direction: column; }
    .stat { border-right: none; border-bottom: 1px solid var(--color-stroke-sand); }
    .stat:last-child { border-bottom: none; }
  }
</style>
