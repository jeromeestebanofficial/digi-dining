<script lang="ts">
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import { fly, fade } from 'svelte/transition';
  import { securityService, type PinRecoveryRequestRow } from '$lib/services/security.service';
  import { userCan } from '$lib/stores/auth.store';

  let loading = true;
  let error = '';
  let row: PinRecoveryRequestRow | null = null;
  let authorizerPin = '';
  let busy = false;
  /** Which action is in flight so only that button shows a spinner */
  let pendingAction: null | 'approve' | 'reject' = null;
  let feedback: { text: string; ok: boolean } | null = null;

  $: canAct = userCan('staff.update');
  $: requestId = $page.params.id ?? '';

  function statusBadge(status: string): { label: string; cls: string } {
    const map: Record<string, { label: string; cls: string }> = {
      pending: { label: 'Pending', cls: 'badge-warning' },
      approved: { label: 'Approved', cls: 'badge-success' },
      rejected: { label: 'Declined', cls: 'badge-error' },
    };
    return map[status] ?? { label: status, cls: 'badge-neutral' };
  }

  function goBack() {
    if (typeof history !== 'undefined' && history.length > 1) {
      history.back();
    } else {
      void goto('/staff');
    }
  }

  function handlePinInput(e: Event) {
    const t = e.currentTarget as HTMLInputElement;
    authorizerPin = t.value.replace(/\D/g, '').slice(0, 6);
    feedback = null;
  }

  async function load() {
    if (!requestId) return;
    loading = true;
    error = '';
    try {
      const res = await securityService.pinRecoveryManagerRequestDetail(requestId);
      row = res.data;
    } catch (e: unknown) {
      error = e instanceof Error ? e.message : 'Could not load request.';
      row = null;
    } finally {
      loading = false;
    }
  }

  $: if (requestId) {
    void load();
  }

  async function approve() {
    if (!/^\d{6}$/.test(authorizerPin)) {
      feedback = { text: 'Enter your 6-digit manager or owner PIN.', ok: false };
      return;
    }
    pendingAction = 'approve';
    busy = true;
    feedback = null;
    try {
      const res = await securityService.approvePinRecoveryRequest(requestId, authorizerPin);
      feedback = { text: res.message, ok: true };
      await load();
    } catch (e: unknown) {
      feedback = {
        text: e instanceof Error ? e.message : 'Could not approve.',
        ok: false,
      };
    } finally {
      busy = false;
      pendingAction = null;
    }
  }

  async function reject() {
    if (!/^\d{6}$/.test(authorizerPin)) {
      feedback = { text: 'Enter your 6-digit manager or owner PIN.', ok: false };
      return;
    }
    pendingAction = 'reject';
    busy = true;
    feedback = null;
    try {
      const res = await securityService.rejectPinRecoveryRequest(requestId, authorizerPin);
      feedback = { text: res.message, ok: true };
      await load();
    } catch (e: unknown) {
      feedback = {
        text: e instanceof Error ? e.message : 'Could not decline.',
        ok: false,
      };
    } finally {
      busy = false;
      pendingAction = null;
    }
  }

  $: requestedLabel =
    row?.created_at != null
      ? new Date(row.created_at).toLocaleString('en-PH', {
          dateStyle: 'medium',
          timeStyle: 'short',
        })
      : '—';

  $: badge = row ? statusBadge(row.status) : { label: '', cls: 'badge-neutral' };
  $: isPending = row?.status === 'pending';
  $: showActionZone = isPending && canAct;
  $: showNoPerm = isPending && !canAct;
  $: showClosed = row && !isPending;
</script>

<svelte:head>
  <title>PIN reset request | DigiDining</title>
</svelte:head>

<div class="pinreq-page">
  <div class="pinreq-inner">
    <button type="button" class="pinreq-back" on:click={goBack} aria-label="Back">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
        <path d="M19 12H5M12 19l-7-7 7-7" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
      <span>Back</span>
    </button>

    {#if loading}
      <div class="pinreq-sk-wrap" in:fade={{ duration: 180 }}>
        <div class="sk sk-title pinreq-sk-title"></div>
        <div class="sk sk-line"></div>
        <div class="sk sk-line pinreq-sk-short"></div>
      </div>
    {:else if error}
      <div class="pinreq-banner pinreq-banner--error" in:fade>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <circle cx="12" cy="12" r="10" stroke-linecap="round" />
          <path d="M12 8v4M12 16h.01" stroke-linecap="round" />
        </svg>
        {error}
      </div>
    {:else if row}
      <div class="pinreq-card" in:fly={{ y: 10, duration: 220 }}>
        <div class="pinreq-card-header">
          <div>
            <p class="pinreq-kicker">PIN reset request</p>
            <h1 class="pinreq-name">{row.requestor_name ?? 'Staff member'}</h1>
          </div>
          <span class="pinreq-status {badge.cls}">{badge.label}</span>
        </div>

        <div class="pinreq-meta">
          <div class="pinreq-meta-row">
            <span class="pinreq-meta-label">Role</span>
            <span class="pinreq-meta-value">{row.requestor_role ?? '—'}</span>
          </div>
          <div class="pinreq-meta-row">
            <span class="pinreq-meta-label">Branch</span>
            <span class="pinreq-meta-value">{row.branch_name ?? row.branch_id}</span>
          </div>
          <div class="pinreq-meta-row">
            <span class="pinreq-meta-label">Requested</span>
            <span class="pinreq-meta-value">{requestedLabel}</span>
          </div>
        </div>

        <div class="pinreq-divider"></div>

        {#if showActionZone}
          <div class="pinreq-action-zone">
            <p class="pinreq-hint">
              Enter <strong>your</strong> PIN to authorize. The staff member's PIN will reset to default until they set
              a new one.
            </p>

            <div class="pinreq-field">
              <label class="pinreq-ui-label" for="auth-pin">Your PIN</label>
              <div class="pinreq-pin-wrap">
                <input
                  id="auth-pin"
                  class="pinreq-input"
                  type="password"
                  inputmode="numeric"
                  maxlength="6"
                  placeholder="••••••"
                  value={authorizerPin}
                  on:input={handlePinInput}
                  disabled={busy}
                  autocomplete="off"
                />
                {#if authorizerPin.length > 0}
                  <span class="pinreq-pin-count">{authorizerPin.length}/6</span>
                {/if}
              </div>
            </div>

            {#if feedback}
              <p class="pinreq-feedback" class:pinreq-feedback--ok={feedback.ok} class:pinreq-feedback--err={!feedback.ok}>
                {#if feedback.ok}
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
                  </svg>
                {:else}
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <circle cx="12" cy="12" r="10" stroke-linecap="round" />
                    <path d="M12 8v4M12 16h.01" stroke-linecap="round" />
                  </svg>
                {/if}
                {feedback.text}
              </p>
            {/if}

            <div class="pinreq-actions">
              <button
                type="button"
                class="btn btn--outline pinreq-btn-decline"
                on:click={() => void reject()}
                disabled={busy || authorizerPin.length < 6}
              >
                {#if busy && pendingAction === 'reject'}
                  <svg class="pinreq-spinner" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <path d="M12 2a10 10 0 1 0 10 10" stroke-linecap="round" />
                  </svg>
                {:else}
                  Decline
                {/if}
              </button>
              <button
                type="button"
                class="btn btn--primary pinreq-btn-approve"
                on:click={() => void approve()}
                disabled={busy || authorizerPin.length < 6}
              >
                {#if busy && pendingAction === 'approve'}
                  <svg class="pinreq-spinner pinreq-spinner--light" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <path d="M12 2a10 10 0 1 0 10 10" stroke-linecap="round" />
                  </svg>
                {:else}
                  Approve
                {/if}
              </button>
            </div>
          </div>
        {:else if showNoPerm}
          <p class="pinreq-closed-note pinreq-closed-note--solo">You don't have permission to act on this request.</p>
        {:else if showClosed}
          <div class="pinreq-closed-wrap">
            {#if feedback}
              <p class="pinreq-feedback" class:pinreq-feedback--ok={feedback.ok} class:pinreq-feedback--err={!feedback.ok}>
                {#if feedback.ok}
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
                  </svg>
                {/if}
                {feedback.text}
              </p>
            {/if}
            <p class="pinreq-closed-note">This request is closed.</p>
          </div>
        {/if}
      </div>
    {/if}
  </div>
</div>

<style>
  @keyframes pinreq-fade-up {
    from {
      opacity: 0;
      transform: translateY(10px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }

  @keyframes pinreq-spin {
    to {
      transform: rotate(360deg);
    }
  }

  .pinreq-page {
    min-height: 100vh;
    display: flex;
    justify-content: center;
    padding: 32px 16px 64px;
    animation: pinreq-fade-up 0.22s ease both;
  }

  .pinreq-inner {
    width: 100%;
    max-width: 480px;
    display: flex;
    flex-direction: column;
    gap: 20px;
  }

  .pinreq-back {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    padding: 9px 14px;
    font-size: var(--text-sm);
    font-weight: 700;
    color: var(--color-text-ink);
    cursor: pointer;
    width: fit-content;
    font-family: inherit;
    transition:
      border-color var(--duration-base) var(--ease-default, ease),
      color var(--duration-base) var(--ease-default, ease);
  }

  .pinreq-back:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }

  .pinreq-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    box-shadow: var(--shadow-organic);
    overflow: hidden;
  }

  .pinreq-card-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding: 24px 24px 20px;
  }

  .pinreq-kicker {
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-brand-persimmon);
    margin: 0;
  }

  .pinreq-name {
    font-size: var(--text-2xl);
    font-weight: 900;
    letter-spacing: -0.02em;
    margin: 6px 0 0;
    line-height: var(--leading-tight);
    color: var(--color-text-ink);
  }

  .pinreq-status {
    display: inline-flex;
    align-items: center;
    padding: 5px 12px;
    border-radius: var(--radius-full);
    font-size: var(--text-xs);
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    white-space: nowrap;
    flex-shrink: 0;
    margin-top: 2px;
  }

  .badge-warning {
    background: var(--color-warning-bg);
    color: var(--color-warning-fg);
  }
  .badge-success {
    background: var(--color-success-bg);
    color: var(--color-success-fg);
  }
  .badge-error {
    background: var(--color-error-bg);
    color: var(--color-error-fg);
  }
  .badge-neutral {
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }

  .pinreq-meta {
    padding: 0 24px 20px;
  }

  .pinreq-meta-row {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 0;
    border-bottom: 1px solid var(--color-stroke-sand);
  }

  .pinreq-meta-row:last-child {
    border-bottom: none;
  }

  .pinreq-meta-label {
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    flex-shrink: 0;
  }

  .pinreq-meta-value {
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text-ink);
    text-align: right;
  }

  .pinreq-divider {
    height: 1px;
    background: var(--color-stroke-sand);
  }

  .pinreq-action-zone {
    padding: 20px 24px 24px;
    display: flex;
    flex-direction: column;
    gap: 14px;
  }

  .pinreq-hint {
    font-size: var(--text-sm);
    line-height: var(--leading-normal);
    color: var(--color-text-pebble);
    margin: 0;
  }

  .pinreq-hint strong {
    color: var(--color-text-ink);
    font-weight: 700;
  }

  .pinreq-field {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .pinreq-ui-label {
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }

  .pinreq-pin-wrap {
    position: relative;
  }

  .pinreq-input {
    width: 100%;
    box-sizing: border-box;
    padding: 12px 52px 12px 14px;
    border-radius: var(--radius-bento-sm);
    border: 1.5px solid var(--color-stroke-sand);
    font-size: var(--text-lg);
    font-weight: 700;
    letter-spacing: 0.2em;
    font-family: inherit;
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
    min-height: 48px;
    transition: border-color var(--duration-base), box-shadow var(--duration-base);
  }

  .pinreq-input:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 3px rgba(227, 66, 52, 0.15);
  }

  .pinreq-input:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }

  .pinreq-pin-count {
    position: absolute;
    right: 14px;
    top: 50%;
    transform: translateY(-50%);
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    pointer-events: none;
  }

  .pinreq-feedback {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: var(--text-sm);
    font-weight: 600;
    padding: 10px 14px;
    border-radius: var(--radius-bento-sm);
    margin: 0;
  }

  .pinreq-feedback--ok {
    background: var(--color-success-bg);
    color: var(--color-success-fg);
  }

  .pinreq-feedback--err {
    background: var(--color-error-bg);
    color: var(--color-error-fg);
  }

  .pinreq-actions {
    display: flex;
    gap: 10px;
    align-items: stretch;
  }

  .pinreq-btn-decline {
    flex: 0 0 auto;
  }

  .pinreq-btn-approve {
    flex: 1;
  }

  .pinreq-closed-wrap {
    padding: 20px 24px 24px;
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .pinreq-closed-note {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin: 0;
  }

  .pinreq-closed-note--solo {
    padding: 20px 24px 24px;
  }

  .pinreq-banner--error {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 14px 16px;
    border-radius: var(--radius-bento-md);
    background: var(--color-error-bg);
    color: var(--color-error-fg);
    font-size: var(--text-sm);
    font-weight: 600;
  }

  .pinreq-sk-wrap {
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding: 8px 0;
  }

  .pinreq-sk-title {
    height: 28px;
    width: 55%;
    border-radius: 8px;
  }

  .pinreq-sk-short {
    width: 70%;
  }

  .pinreq-spinner {
    animation: pinreq-spin 0.7s linear infinite;
    flex-shrink: 0;
  }

  .pinreq-spinner--light {
    stroke: rgba(255, 255, 255, 0.92);
  }
</style>
