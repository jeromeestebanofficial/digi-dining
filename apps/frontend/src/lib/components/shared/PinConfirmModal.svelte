<script lang="ts">
  import { createEventDispatcher, onDestroy } from 'svelte';
  import { fade, scale } from 'svelte/transition';

  /** When false, nothing is rendered. */
  export let open = false;
  export let title = '';
  export let description = 'Enter your manager or owner 6-digit PIN to confirm.';
  /** Server or client error message shown under the field */
  export let error = '';
  export let busy = false;
  /** Set to true after the action succeeds; shows a green check, then auto-closes. */
  export let success = false;
  /** Shown in the header while `success` is true. */
  export let successHeading = 'Confirmed';
  /** Optional line under the check (hidden if empty). */
  export let successMessage = '';
  /** ms to show the success state before dispatching `close` */
  export let successDismissMs = 900;
  export let confirmLabel = 'Confirm';
  export let busyConfirmLabel = 'Confirming…';
  export let cancelLabel = 'Cancel';
  /** Must sit above drawers / nested modals (e.g. orders report ~1300). */
  export let zIndex = 10000;

  const dispatch = createEventDispatcher<{ close: void; confirm: { pin: string } }>();
  const titleId = `pin-modal-title-${Math.random().toString(36).slice(2, 11)}`;
  const inputId = `pin-input-${Math.random().toString(36).slice(2, 11)}`;

  let pinValue = '';
  let successCloseTimer: ReturnType<typeof setTimeout> | null = null;

  function clearSuccessTimer() {
    if (successCloseTimer) {
      clearTimeout(successCloseTimer);
      successCloseTimer = null;
    }
  }

  /** Clear PIN whenever the modal is dismissed or we enter the success state (no stale digits on reopen). */
  $: if (!open || success) {
    pinValue = '';
  }

  $: if (!open || !success) {
    clearSuccessTimer();
  }

  $: if (open && success) {
    clearSuccessTimer();
    successCloseTimer = setTimeout(() => {
      successCloseTimer = null;
      dispatch('close');
    }, successDismissMs);
  }

  onDestroy(() => clearSuccessTimer());

  function stripDigits(v: string) {
    return v.replace(/\D/g, '').slice(0, 6);
  }

  function handleClose() {
    if (busy || success) return;
    dispatch('close');
  }

  function handleConfirm() {
    const pin = stripDigits(pinValue);
    if (pin.length !== 6 || !/^\d{6}$/.test(pin)) {
      return;
    }
    dispatch('confirm', { pin });
  }

  function onInput() {
    pinValue = stripDigits(pinValue);
  }
</script>

{#if open}
  <div
    class="pin-overlay"
    style="z-index: {zIndex}"
    transition:fade={{ duration: 150 }}
    role="dialog"
    aria-modal="true"
    aria-labelledby={titleId}
  >
    <div class="pin-modal" transition:scale={{ start: 0.92, duration: 200 }}>
      <div class="pin-modal-header">
        <h3 id={titleId} class="pin-modal-title">{success ? successHeading : title}</h3>
        <button
          type="button"
          class="close-modal"
          on:click={handleClose}
          aria-label="Close"
          disabled={busy || success}
        >
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <path d="M18 6L6 18M6 6l12 12" />
          </svg>
        </button>
      </div>

      {#if success}
        <div class="pin-success-panel" aria-live="polite">
          <div class="pin-success-mark" in:scale={{ start: 0.2, duration: 500 }}>
            <svg class="pin-success-check" viewBox="0 0 24 24" aria-hidden="true">
              <path
                class="pin-success-check-path"
                d="M20 6L9 17l-5-5"
                fill="none"
                stroke="currentColor"
                stroke-width="2.8"
                stroke-linecap="round"
                stroke-linejoin="round"
              />
            </svg>
          </div>
          {#if successMessage?.trim()}
            <p class="pin-success-caption">{successMessage}</p>
          {/if}
        </div>
      {:else}
        <div class="pin-modal-body">
          <p class="pin-modal-desc">{description}</p>
          <label class="sr-only" for={inputId}>PIN</label>
          <input
            id={inputId}
            type="password"
            inputmode="numeric"
            maxlength="6"
            class="pin-input"
            bind:value={pinValue}
            placeholder="••••••"
            disabled={busy}
            autocomplete="off"
            on:input={onInput}
            on:keydown={(e) => {
              if (e.key === 'Enter') handleConfirm();
            }}
          />
          {#if error}
            <p class="pin-error-msg">{error}</p>
          {/if}
        </div>
        <div class="pin-modal-footer">
          <button type="button" class="btn-pin-cancel" on:click={handleClose} disabled={busy}>{cancelLabel}</button>
          <button
            type="button"
            class="btn-pin-confirm"
            on:click={handleConfirm}
            disabled={busy || stripDigits(pinValue).length < 6}
          >
            {busy ? busyConfirmLabel : confirmLabel}
          </button>
        </div>
      {/if}
    </div>
  </div>
{/if}

<style>
  .sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
  }

  .pin-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.72);
    backdrop-filter: blur(4px);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--space-2xl);
  }

  .pin-modal {
    background: var(--color-surface-pure);
    width: 360px;
    max-width: 100%;
    border-radius: var(--radius-bento-xl);
    box-shadow: 0 30px 80px rgba(0, 0, 0, 0.28);
    overflow: hidden;
  }

  .pin-modal-header {
    padding: var(--space-lg);
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid var(--color-field-mist);
  }

  .pin-modal-title {
    margin: 0;
    font-size: var(--text-lg);
    font-weight: 900;
    color: var(--color-text-ink);
  }

  .close-modal {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 6px;
    border: none;
    background: transparent;
    color: var(--color-text-pebble);
    cursor: pointer;
    border-radius: var(--radius-bento-sm);
    line-height: 0;
  }

  .close-modal:hover:not(:disabled) {
    color: var(--color-text-ink);
  }

  .close-modal:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .pin-success-panel {
    padding: var(--space-xl) var(--space-lg) var(--space-2xl);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--space-md);
    min-height: 200px;
    box-sizing: border-box;
  }

  .pin-success-mark {
    width: 76px;
    height: 76px;
    border-radius: 50%;
    background: var(--color-success-fg, #10b981);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-inverse, #fff);
    box-shadow: 0 12px 28px rgba(16, 185, 129, 0.45);
    animation: pinSuccessPop 0.55s cubic-bezier(0.34, 1.45, 0.64, 1) both;
  }

  @keyframes pinSuccessPop {
    0% {
      transform: scale(0);
      opacity: 0;
    }
    55% {
      transform: scale(1.08);
      opacity: 1;
    }
    100% {
      transform: scale(1);
      opacity: 1;
    }
  }

  .pin-success-check {
    width: 40px;
    height: 40px;
    display: block;
  }

  .pin-success-check-path {
    stroke-dasharray: 32;
    stroke-dashoffset: 32;
    animation: pinCheckDraw 0.45s ease 0.2s forwards;
  }

  @keyframes pinCheckDraw {
    to {
      stroke-dashoffset: 0;
    }
  }

  .pin-success-caption {
    margin: 0;
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-success-fg, #10b981);
    letter-spacing: 0.02em;
  }

  .pin-modal-body {
    padding: var(--space-lg);
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }

  .pin-modal-desc {
    margin: 0;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.5;
  }

  .pin-input {
    width: 100%;
    box-sizing: border-box;
    text-align: center;
    font-size: 2rem;
    font-weight: 900;
    letter-spacing: 0.4em;
    padding: var(--space-md);
    border: 2px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-field-mist);
    font-family: inherit;
    color: var(--color-text-ink);
    transition: border-color 0.15s;
  }

  .pin-input:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  .pin-input:disabled {
    opacity: 0.6;
  }

  .pin-error-msg {
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-brand-persimmon);
  }

  .pin-modal-footer {
    padding: var(--space-md) var(--space-lg);
    display: flex;
    gap: var(--space-sm);
    border-top: 1px solid var(--color-field-mist);
  }

  .btn-pin-cancel {
    flex: 1;
    padding: var(--space-sm);
    border-radius: var(--radius-bento-sm);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    min-height: 44px;
  }

  .btn-pin-cancel:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .btn-pin-confirm {
    flex: 2;
    padding: var(--space-sm);
    border-radius: var(--radius-bento-sm);
    border: none;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-weight: 900;
    cursor: pointer;
    font-family: inherit;
    min-height: 44px;
  }

  .btn-pin-confirm:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  @media (max-width: 480px) {
    .pin-overlay {
      align-items: flex-end;
      padding: 0;
    }

    .pin-modal {
      width: 100%;
      border-radius: var(--radius-bento-xl) var(--radius-bento-xl) 0 0;
    }

    .pin-modal-header,
    .pin-modal-body,
    .pin-modal-footer {
      padding-left: var(--space-md);
      padding-right: var(--space-md);
    }

    .pin-success-panel {
      padding-left: var(--space-md);
      padding-right: var(--space-md);
    }
  }
</style>
