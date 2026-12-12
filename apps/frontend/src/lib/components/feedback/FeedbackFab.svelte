<script lang="ts">
  import { onMount } from 'svelte';
  import { page } from '$app/stores';
  import { installConsoleErrorCapture } from '$lib/feedback/console-errors';
  import { buildFeedbackMetadata } from '$lib/feedback/build-feedback-context';
  import { feedbackReportService } from '$lib/services/feedback-report.service';
  import type { FeedbackReportType, FeedbackSeverity } from '$lib/services/feedback-report.service';
  import FeedbackLocationFields from '$lib/components/feedback/FeedbackLocationFields.svelte';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import { findFeedbackPage, guessFeedbackPageId, resolveLocationLabels } from '$lib/config/feedback-locations.config';

  let open = $state(false);
  let reportType = $state<FeedbackReportType>('bug');
  let description = $state('');
  let locPageId = $state('');
  let locFunctionId = $state('');
  let severity = $state<FeedbackSeverity>('medium');
  let submitting = $state(false);
  let errorMsg = $state('');
  let successMsg = $state('');

  onMount(() => {
    installConsoleErrorCapture();
  });

  function close() {
    open = false;
    errorMsg = '';
    successMsg = '';
    locPageId = '';
    locFunctionId = '';
  }

  function initLocationFromRoute() {
    locPageId = guessFeedbackPageId($page.url.pathname);
    const p = findFeedbackPage(locPageId);
    locFunctionId = p?.functions[0]?.id ?? '';
  }

  async function submit() {
    const text = description.trim();
    if (!text) {
      errorMsg = 'Please describe the issue or feedback.';
      return;
    }
    const location = resolveLocationLabels(locPageId, locFunctionId);
    if (!location) {
      errorMsg = 'Select a page and a function (use the searchable lists).';
      return;
    }
    submitting = true;
    errorMsg = '';
    successMsg = '';
    try {
      const metadata = buildFeedbackMetadata($page, location);
      await feedbackReportService.submit({
        type: reportType,
        description: text,
        severity: reportType === 'bug' ? severity : null,
        metadata,
      });
      successMsg = 'Thank you — your report was sent.';
      description = '';
      initLocationFromRoute();
      setTimeout(() => {
        close();
      }, 1200);
    } catch (e: unknown) {
      const err = e as { message?: string };
      errorMsg = err?.message ?? 'Could not send report.';
    } finally {
      submitting = false;
    }
  }

  function onBackdropKeydown(e: KeyboardEvent) {
    if (e.key === 'Escape') close();
  }
</script>

<div class="fab-root">
  <button
    type="button"
    class="fab-btn"
    aria-label="Feedback and bug report"
    onclick={() => {
      open = true;
      errorMsg = '';
      successMsg = '';
      initLocationFromRoute();
    }}
  >
    <svg class="fab-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
      <path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/>
      <path d="M8 9h8M8 13h5"/>
    </svg>
  </button>
</div>

{#if open}
  <!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
  <div
    class="fb-backdrop"
    role="presentation"
    onclick={(e) => e.target === e.currentTarget && close()}
    onkeydown={onBackdropKeydown}
  >
    <div
      class="fb-modal bento-item"
      role="dialog"
      aria-modal="true"
      aria-labelledby="fb-modal-title"
      tabindex="-1"
    >
      <div class="fb-modal-head">
        <h2 id="fb-modal-title">Feedback</h2>
        <button type="button" class="fb-close" aria-label="Close" onclick={close}>
          <AppStrokeIcon name="close" size={22} strokeWidth={2.25} />
        </button>
      </div>

      <div class="fb-type-toggle" role="group" aria-label="Report type">
        <button
          type="button"
          class:active={reportType === 'bug'}
          onclick={() => (reportType = 'bug')}
        >Report a bug</button>
        <button
          type="button"
          class:active={reportType === 'feedback'}
          onclick={() => (reportType = 'feedback')}
        >General feedback</button>
      </div>

      {#if reportType === 'bug'}
        <div class="fb-severity" role="group" aria-label="Severity">
          <span class="fb-label">Severity</span>
          <div class="fb-seg">
            <button type="button" class:active={severity === 'low'} onclick={() => (severity = 'low')}>Low</button>
            <button type="button" class:active={severity === 'medium'} onclick={() => (severity = 'medium')}>Medium</button>
            <button type="button" class:active={severity === 'high'} onclick={() => (severity = 'high')}>High</button>
          </div>
        </div>
      {/if}

      <FeedbackLocationFields
        pathname={$page.url.pathname}
        bind:pageId={locPageId}
        bind:functionId={locFunctionId}
      />

      <label class="fb-label-block" for="fb-desc">Description</label>
      <textarea
        id="fb-desc"
        class="fb-textarea"
        rows="5"
        placeholder={reportType === 'bug' ? 'What went wrong? Steps to reproduce help a lot.' : 'Tell us what you think…'}
        bind:value={description}
      ></textarea>

      <p class="fb-hint">We attach your current page, role, recent console errors, and a small UI state snapshot automatically.</p>

      {#if errorMsg}
        <div class="fb-alert fb-alert-error">{errorMsg}</div>
      {/if}
      {#if successMsg}
        <div class="fb-alert fb-alert-ok">{successMsg}</div>
      {/if}

      <div class="fb-actions">
        <button type="button" class="fb-btn-secondary" onclick={close} disabled={submitting}>Cancel</button>
        <button type="button" class="fb-btn-primary" onclick={() => void submit()} disabled={submitting}>
          {submitting ? 'Sending…' : 'Submit'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  /* Flows inside `.app-floating-tools` (lower-left dock); do not position fixed — that was pinning to the wrong corner. */
  .fab-root {
    position: relative;
    flex-shrink: 0;
    z-index: 1;
  }

  /* Orange / persimmon brand pill — same palette as `--color-brand-persimmon` & primary scale in `app.css`. Layout adds dock gloss + press. */
  .fab-btn {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0;
    padding: 9px 14px;
    min-height: 44px;
    min-width: 44px;
    background: linear-gradient(165deg, var(--color-primary-500) 0%, var(--color-primary-700) 100%);
    border: 1px solid rgba(255, 255, 255, 0.28);
    border-radius: 999px;
    cursor: pointer;
    font-family: inherit;
    color: var(--color-text-inverse);
    transition: background 0.18s ease, filter 0.18s ease;
  }

  .fab-btn:hover {
    background: linear-gradient(
      165deg,
      var(--color-primary-400) 0%,
      var(--color-primary-600) 100%
    );
    filter: brightness(1.03);
  }

  .fab-icon {
    color: var(--color-text-inverse);
    flex-shrink: 0;
  }

  @media (max-width: 640px) {
    .fab-btn {
      padding: 8px 12px;
      min-height: 42px;
    }
  }

  .fb-backdrop {
    position: fixed;
    inset: 0;
    z-index: 940;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    background: rgba(26, 26, 26, 0.35);
    backdrop-filter: blur(6px);
  }

  .fb-modal {
    width: min(440px, 100%);
    max-height: min(90vh, 640px);
    overflow: auto;
    -ms-overflow-style: none;
    scrollbar-width: none;
    padding: 22px 20px 18px;
    border-radius: 22px;
    background: rgba(255, 255, 255, 0.82);
    border: 1px solid rgba(26, 26, 26, 0.1);
    box-shadow: 0 22px 48px rgba(0, 0, 0, 0.12);
    color: var(--color-text-ink, #1a1a1a);
  }
  .fb-modal::-webkit-scrollbar {
    width: 0;
    height: 0;
  }

  .fb-modal-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 16px;
  }

  .fb-modal-head h2 {
    margin: 0;
    font-size: 20px;
    font-weight: 900;
    letter-spacing: -0.03em;
  }

  .fb-close {
    border: none;
    background: transparent;
    cursor: pointer;
    color: rgba(26, 26, 26, 0.45);
    padding: 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
  }

  .fb-close:hover {
    color: rgba(26, 26, 26, 0.75);
    background: rgba(26, 26, 26, 0.06);
  }

  .fb-type-toggle {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin-bottom: 14px;
  }

  .fb-type-toggle button {
    padding: 10px 12px;
    border-radius: 14px;
    border: 1px solid rgba(26, 26, 26, 0.12);
    background: rgba(255, 255, 255, 0.6);
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    cursor: pointer;
    color: rgba(26, 26, 26, 0.55);
  }

  .fb-type-toggle button.active {
    border-color: #e34234;
    color: #1a1a1a;
    background: rgba(227, 66, 52, 0.08);
  }

  .fb-severity {
    margin-bottom: 12px;
  }

  .fb-label {
    display: block;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(26, 26, 26, 0.45);
    margin-bottom: 6px;
  }

  .fb-seg {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
  }

  .fb-seg button {
    flex: 1;
    min-width: 72px;
    padding: 8px 10px;
    border-radius: 12px;
    border: 1px solid rgba(26, 26, 26, 0.12);
    background: rgba(255, 255, 255, 0.7);
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    color: rgba(26, 26, 26, 0.55);
  }

  .fb-seg button.active {
    border-color: #e34234;
    color: #1a1a1a;
    background: rgba(227, 66, 52, 0.1);
  }

  .fb-label-block {
    display: block;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(26, 26, 26, 0.45);
    margin-bottom: 6px;
  }

  .fb-textarea {
    width: 100%;
    box-sizing: border-box;
    border-radius: 14px;
    border: 1px solid rgba(26, 26, 26, 0.12);
    padding: 12px 14px;
    font-family: inherit;
    font-size: 13px;
    line-height: 1.45;
    resize: vertical;
    min-height: 120px;
    background: rgba(255, 255, 255, 0.9);
    color: inherit;
  }

  .fb-textarea:focus {
    outline: 2px solid rgba(227, 66, 52, 0.35);
    outline-offset: 1px;
  }

  .fb-hint {
    margin: 10px 0 0;
    font-size: 11px;
    font-weight: 600;
    color: rgba(26, 26, 26, 0.45);
    line-height: 1.4;
  }

  .fb-alert {
    margin-top: 10px;
    padding: 10px 12px;
    border-radius: 12px;
    font-size: 12px;
    font-weight: 700;
  }

  .fb-alert-error {
    background: rgba(227, 66, 52, 0.12);
    color: #a0281f;
  }

  .fb-alert-ok {
    background: rgba(34, 197, 94, 0.12);
    color: #166534;
  }

  .fb-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 16px;
  }

  .fb-btn-secondary,
  .fb-btn-primary {
    padding: 12px 18px;
    border-radius: 14px;
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    cursor: pointer;
    border: 1px solid transparent;
    font-family: inherit;
  }

  .fb-btn-secondary {
    background: transparent;
    border-color: rgba(26, 26, 26, 0.15);
    color: rgba(26, 26, 26, 0.65);
  }

  .fb-btn-primary {
    background: #e34234;
    color: #f0eee9;
    box-shadow: 0 8px 24px rgba(227, 66, 52, 0.28);
  }

  .fb-btn-primary:disabled,
  .fb-btn-secondary:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
</style>
