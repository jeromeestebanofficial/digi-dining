<script lang="ts">
  import { onMount } from 'svelte';
  import { fade } from 'svelte/transition';
  import { quintOut, cubicOut } from 'svelte/easing';
  import { page } from '$app/stores';
  import { currentUser, userPermissions } from '$lib/stores/auth.store';
  import { activeBranch, branches, switchBranch } from '$lib/stores/branch.store';
  import {
    hydrateDisplayCurrencyFromStorage,
    setDisplayCurrencyOverride,
    displayCurrencyOverride,
    subscribeFxRateAutoRefresh,
    fxRateState,
  } from '$lib/stores/money-display.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
  import { installConsoleErrorCapture } from '$lib/feedback/console-errors';
  import { buildFeedbackMetadata } from '$lib/feedback/build-feedback-context';
  import { feedbackReportService } from '$lib/services/feedback-report.service';
  import {
    findFeedbackPage,
    guessFeedbackPageId,
    resolveLocationLabels,
  } from '$lib/config/feedback-locations.config';
  import CurrencySelect from '$lib/components/ui/CurrencySelect.svelte';
  import FeedbackLocationFields from '$lib/components/feedback/FeedbackLocationFields.svelte';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { PERMISSIONS } from '$lib/config/permissions.config';
  import type { Branch } from '$lib/types';
  import type { FeedbackReportType, FeedbackSeverity } from '$lib/services/feedback-report.service';

  // ── FAB open/close ────────────────────────────────────────────────────
  let fabOpen   = $state(false);
  let panelOpen = $state<'currency' | 'branch' | 'feedback' | null>(null);

  function toggleFab() {
    if (fabOpen) {
      closeFab();
    } else {
      fabOpen   = true;
      panelOpen = null;
    }
  }

  function closeFab() {
    fabOpen   = false;
    panelOpen = null;
    feedbackReset();
  }

  function togglePanel(p: 'currency' | 'branch' | 'feedback') {
    if (panelOpen === p) {
      panelOpen = null;
      if (p === 'feedback') feedbackReset();
    } else {
      panelOpen = p;
      if (p === 'feedback') initFeedbackLocation();
    }
  }

  // ── Visibility ────────────────────────────────────────────────────────
  let showBranch   = $derived(
    ($currentUser?.role === 'owner') &&
    ($branches.length > 1) &&
    ((String($page.url.pathname) !== '/dashboard' && String($page.url.pathname) !== '/')) &&
    $userPermissions.includes(PERMISSIONS.BRANCHES_VIEW)
  );
  let showFeedback = $derived(
    APP_CONFIG.features.feedbackSystem &&
    !!$currentUser &&
    $userPermissions.includes(PERMISSIONS.FEEDBACK_SUBMIT)
  );

  // ── Currency ──────────────────────────────────────────────────────────
  let branchCurrency = $derived(resolveBranchCurrency($activeBranch));
  let currencyValue  = $derived(($displayCurrencyOverride ?? branchCurrency) || 'USD');

  function onCurrencyChange(code: string) {
    if (!code || !/^[A-Za-z]{3}$/.test(code)) return;
    const u = code.toUpperCase();
    setDisplayCurrencyOverride(u === branchCurrency ? null : u);
  }

  // ── Branch ────────────────────────────────────────────────────────────
  async function selectBranch(b: Branch) {
    if (b.id === $activeBranch?.id) { panelOpen = null; return; }
    closeFab();
    await switchBranch(b);
  }

  // ── Feedback ──────────────────────────────────────────────────────────
  let reportType     = $state<FeedbackReportType>('bug');
  let description    = $state('');
  let locPageId      = $state('');
  let locFunctionId  = $state('');
  let severity       = $state<FeedbackSeverity>('medium');
  let submitting     = $state(false);
  let aiImproving    = $state(false);
  let feedbackError  = $state('');
  let feedbackOk     = $state('');
  let feedbackAiInfo = $state('');

  function feedbackReset() {
    description   = '';
    locPageId     = '';
    locFunctionId = '';
    feedbackError = '';
    feedbackOk    = '';
    feedbackAiInfo = '';
    reportType    = 'bug';
    severity      = 'medium';
  }

  function initFeedbackLocation() {
    locPageId = guessFeedbackPageId($page.url.pathname);
    const p   = findFeedbackPage(locPageId);
    locFunctionId = p?.functions[0]?.id ?? '';
  }

  async function submitFeedback() {
    const text = description.trim();
    if (!text) { feedbackError = 'Please describe the issue or feedback.'; return; }
    const location = resolveLocationLabels(locPageId, locFunctionId);
    if (!location) { feedbackError = 'Select a page and function.'; return; }
    submitting = true;
    feedbackError = '';
    feedbackOk    = '';
    try {
      const metadata = buildFeedbackMetadata($page, location);
      await feedbackReportService.submit({
        type: reportType,
        description: text,
        severity: reportType === 'bug' ? severity : null,
        metadata,
      });
      feedbackOk = 'Thank you — your report was sent.';
      description = '';
      initFeedbackLocation();
      setTimeout(() => closeFab(), 1200);
    } catch (e: unknown) {
      feedbackError = (e as { message?: string })?.message ?? 'Could not send report.';
    } finally {
      submitting = false;
    }
  }

  async function improveDescriptionWithAi() {
    const text = description.trim();
    if (!text) {
      feedbackError = 'Please enter a description before using AI Improve.';
      return;
    }

    aiImproving = true;
    feedbackError = '';
    feedbackAiInfo = '';

    try {
      const result = await feedbackReportService.processDescription(text, {
        pathname: String($page.url.pathname),
        report_type: reportType,
        loc_page_id: locPageId || undefined,
        loc_function_id: locFunctionId || undefined,
      });
      description = result.improved_text;
      feedbackAiInfo = 'Description translated/refined successfully.';
    } catch (e: unknown) {
      feedbackError = (e as { message?: string })?.message ?? 'Could not process description.';
    } finally {
      aiImproving = false;
    }
  }

  // ── Transitions ───────────────────────────────────────────────────────
  function actionIn(_node: Element, { delay = 0 }: { delay?: number } = {}) {
    return {
      delay,
      duration: 280,
      css: (t: number) => {
        const e = quintOut(t);
        return `
          opacity: ${e};
          transform: translateY(${(1 - e) * 18}px) scale(${0.78 + e * 0.22});
        `;
      },
    };
  }

  function actionOut(_node: Element, { delay = 0 }: { delay?: number } = {}) {
    return {
      delay,
      duration: 180,
      css: (t: number) => {
        const e = cubicOut(t);
        return `
          opacity: ${e};
          transform: translateY(${(1 - e) * 10}px) scale(${0.88 + e * 0.12});
        `;
      },
    };
  }

  function panelIn(_node: Element, params = {}) {
    return {
      duration: 220,
      css: (t: number) => {
        const e = quintOut(t);
        return `
          opacity: ${e};
          transform: translateX(${(1 - e) * -12}px) scale(${0.96 + e * 0.04});
        `;
      },
    };
  }

  function panelOut(_node: Element, params = {}) {
    return {
      duration: 160,
      css: (t: number) => {
        const e = cubicOut(t);
        return `
          opacity: ${e};
          transform: translateX(${(1 - e) * -8}px) scale(${0.97 + e * 0.03});
        `;
      },
    };
  }

  // ── Lifecycle ─────────────────────────────────────────────────────────
  onMount(() => {
    hydrateDisplayCurrencyFromStorage();
    installConsoleErrorCapture();
    const unsub = subscribeFxRateAutoRefresh();
    return unsub;
  });
</script>

<!-- ── FAB root ──────────────────────────────────────────────────────── -->
<div class="fab-root" class:fab-root--open={fabOpen}>

  <!-- Backdrop (closes FAB when clicking outside) -->
  {#if fabOpen}
    <div
      class="fab-backdrop"
      role="presentation"
      in:fade={{ duration: 200 }}
      out:fade={{ duration: 160 }}
      onclick={closeFab}
    ></div>
  {/if}

  <!-- ── Action stack ──────────────────────────────────────────────── -->
  <div class="fab-stack">

    {#if fabOpen}
      <div class="fab-actions">

        <!-- Feedback ──────────────────────────── -->
        {#if showFeedback}
          <div
            class="fab-item"
            in:actionIn={{ delay: 120 }}
            out:actionOut={{ delay: 0 }}
          >
            <span class="fab-item-label" class:fab-item-label--vis={panelOpen === 'feedback'}>
              Feedback
            </span>
            <button
              type="button"
              class="fab-action-btn"
              data-requires-online
              class:fab-action-btn--active={panelOpen === 'feedback'}
              aria-label="Feedback and bug report"
              aria-pressed={panelOpen === 'feedback'}
              onclick={() => togglePanel('feedback')}
            >
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                <path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/>
                <path d="M8 9h8M8 13h5"/>
              </svg>
            </button>
          </div>
        {/if}

        <!-- Branch ────────────────────────────── -->
        {#if showBranch}
          <div
            class="fab-item"
            in:actionIn={{ delay: showFeedback ? 60 : 60 }}
            out:actionOut={{ delay: showFeedback ? 60 : 0 }}
          >
            <span class="fab-item-label" class:fab-item-label--vis={panelOpen === 'branch'}>
              {$activeBranch?.name ?? 'Branch'}
            </span>
            <button
              type="button"
              class="fab-action-btn"
              data-requires-online
              class:fab-action-btn--active={panelOpen === 'branch'}
              aria-label="Switch branch"
              aria-pressed={panelOpen === 'branch'}
              onclick={() => togglePanel('branch')}
            >
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/>
              </svg>
            </button>
          </div>
        {/if}

        <!-- Currency ───────────────────────────── -->
        <div
          class="fab-item"
          in:actionIn={{ delay: 0 }}
          out:actionOut={{ delay: (showFeedback ? 1 : 0) * 60 + (showBranch ? 60 : 0) }}
        >
          <span class="fab-item-label" class:fab-item-label--vis={panelOpen === 'currency'}>
            {currencyValue}
          </span>
          <button
            type="button"
            class="fab-action-btn"
            class:fab-action-btn--active={panelOpen === 'currency'}
            aria-label="Display currency"
            aria-pressed={panelOpen === 'currency'}
            onclick={() => togglePanel('currency')}
          >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
              <circle cx="12" cy="12" r="10"/>
              <path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>
            </svg>
          </button>
        </div>

      </div>
    {/if}

    <!-- ── Main FAB button ─────────────────────────────────────────── -->
    <button
      type="button"
      class="fab-main"
      aria-label={fabOpen ? 'Close tools' : 'Open tools'}
      aria-expanded={fabOpen}
      onclick={toggleFab}
    >
      <span class="fab-main-cross" class:fab-main-cross--open={fabOpen} aria-hidden="true">
        <span class="fab-cross-h"></span>
        <span class="fab-cross-v"></span>
      </span>
    </button>

  </div>

  <!-- ── Panels ─────────────────────────────────────────────────────── -->

  <!-- Currency panel -->
  {#if fabOpen && panelOpen === 'currency'}
    <div
      class="fab-panel fab-panel--currency"
      role="dialog"
      aria-label="Display currency"
      in:panelIn
      out:panelOut
    >
      <div class="fp-title">Display Currency</div>

      <div class="fp-display-only-notice">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
          <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        For display only — does not affect stored data or reports
      </div>

      <CurrencySelect
        id="fab-display-currency"
        value={currencyValue}
        required
        onSelectChange={onCurrencyChange}
        class="fp-select"
      />

      {#if currencyValue !== branchCurrency}
        {#if $fxRateState.stale}
          <div class="fp-rate-warn fp-rate-warn--stale">
            ⚠️ Using last known rate (may be outdated)
          </div>
        {:else if $fxRateState.loading}
          <div class="fp-rate-warn">Fetching rate…</div>
        {:else if $fxRateState.error}
          <div class="fp-rate-warn fp-rate-warn--error">Rate unavailable — showing original</div>
        {:else if $fxRateState.rate != null}
          <div class="fp-rate-info">
            Converted using latest cached rate
          </div>
        {/if}
      {:else}
        <p class="fp-hint">Stored in {branchCurrency} · no conversion</p>
      {/if}
    </div>
  {/if}

  <!-- Branch panel -->
  {#if fabOpen && panelOpen === 'branch'}
    <div
      class="fab-panel fab-panel--branch"
      role="menu"
      aria-label="Switch branch"
      in:panelIn
      out:panelOut
    >
      <div class="fp-title">Switch Location</div>
      {#each $branches as b (b.id)}
        <button
          type="button"
          class="fp-branch-item"
          data-requires-online
          class:fp-branch-item--active={b.id === $activeBranch?.id}
          role="menuitem"
          onclick={() => selectBranch(b)}
        >
          <span class="fp-branch-dot"></span>
          <span class="fp-branch-name">{b.name}</span>
          {#if b.id === $activeBranch?.id}
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true">
              <polyline points="20 6 9 17 4 12"/>
            </svg>
          {/if}
        </button>
      {/each}
    </div>
  {/if}

</div>

<!-- ── Feedback modal (full-screen, independent z-index) ───────────── -->
{#if fabOpen && panelOpen === 'feedback'}
  <!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
  <div
    class="fb-backdrop"
    role="presentation"
    in:fade={{ duration: 200 }}
    out:fade={{ duration: 160 }}
    onclick={(e) => e.target === e.currentTarget && closeFab()}
    onkeydown={(e) => e.key === 'Escape' && closeFab()}
  >
    <div
      class="fb-modal"
      role="dialog"
      aria-modal="true"
      aria-labelledby="fb-title"
      tabindex="-1"
      in:panelIn
      out:panelOut
    >
      <div class="fb-sheet-handle" aria-hidden="true"></div>
      <div class="fb-head">
        <h2 id="fb-title">Feedback</h2>
        <button type="button" class="fb-close" aria-label="Close feedback" onclick={closeFab}>
          <AppStrokeIcon name="close" size={20} strokeWidth={2.25} />
        </button>
      </div>

      <div class="fb-type-row" role="group" aria-label="Report type">
        <button
          type="button"
          class:active={reportType === 'bug'}
          data-requires-online
          onclick={() => (reportType = 'bug')}
        >Report a Bug</button>
        <button
          type="button"
          class:active={reportType === 'feedback'}
          data-requires-online
          onclick={() => (reportType = 'feedback')}
        >General Feedback</button>
      </div>

      {#if reportType === 'bug'}
        <div class="fb-severity">
          <span class="fb-label">Severity</span>
          <div class="fb-seg">
            <button type="button" class:active={severity === 'low'}    data-requires-online onclick={() => (severity = 'low')}>Low</button>
            <button type="button" class:active={severity === 'medium'} data-requires-online onclick={() => (severity = 'medium')}>Medium</button>
            <button type="button" class:active={severity === 'high'}   data-requires-online onclick={() => (severity = 'high')}>High</button>
          </div>
        </div>
      {/if}

      <FeedbackLocationFields
        pathname={$page.url.pathname}
        bind:pageId={locPageId}
        bind:functionId={locFunctionId}
      />

      <div class="fb-desc-head">
        <label class="fb-label" for="fb-desc">Description</label>
        <button
          type="button"
          class="fb-ai-btn"
          data-requires-online
          class:fb-ai-btn--busy={aiImproving}
          onclick={() => void improveDescriptionWithAi()}
          disabled={aiImproving || submitting}
        >
          {#if aiImproving}
            <span class="fb-ai-spinner" aria-hidden="true"></span>
          {/if}
          {aiImproving ? 'Improving…' : 'AI Improve'}
        </button>
      </div>
      <textarea
        id="fb-desc"
        class="fb-textarea"
        rows="4"
        placeholder={reportType === 'bug'
          ? 'What went wrong? Steps to reproduce help a lot.'
          : 'Tell us what you think…'}
        bind:value={description}
      ></textarea>
      {#if feedbackAiInfo}
        <p class="fb-ai-note">{feedbackAiInfo}</p>
      {/if}

      <p class="fb-hint">We attach your current page, role, and recent console errors automatically.</p>

      {#if feedbackError}
        <div class="fb-alert fb-alert-error">{feedbackError}</div>
      {/if}
      {#if feedbackOk}
        <div class="fb-alert fb-alert-ok">{feedbackOk}</div>
      {/if}

      <div class="fb-actions">
        <button type="button" class="fb-btn-secondary" onclick={closeFab} disabled={submitting}>Cancel</button>
        <button type="button" class="fb-btn-primary" data-requires-online onclick={() => void submitFeedback()} disabled={submitting}>
          {submitting ? 'Sending…' : 'Submit'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  @media print {
    .fab-root,
    .fb-backdrop { display: none !important; }
  }

  /* ── Root anchor ────────────────────────────────────────────────── */
  .fab-root {
    position: fixed;
    left: 24px;
    bottom: 24px;
    z-index: 900;
    /* Width = panel width, so panels can be positioned absolutely */
  }

  /* Soft full-screen backdrop dims the page content */
  .fab-backdrop {
    position: fixed;
    inset: 0;
    z-index: -1; /* behind the fab-root content */
    background: rgba(15, 23, 42, 0.18);
    backdrop-filter: blur(2px);
  }

  /* ── Stack: sub-actions sit above the main FAB ──────────────────── */
  .fab-stack {
    display: flex;
    flex-direction: column;
    align-items: center; /* keeps 46px action btns centered over 52px main FAB */
    gap: 10px;
  }

  .fab-actions {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
  }

  /* Each action item: button in flow, label floats left via absolute */
  .fab-item {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
  }

  /* Tooltip label chip — absolutely positioned to the RIGHT of the button */
  .fab-item-label {
    position: absolute;
    left: calc(100% + 10px);
    top: 50%;
    transform: translateY(-50%) translateX(-6px);
    white-space: nowrap;
    padding: 5px 12px;
    background: var(--color-nav-slate-deep, #1a2332);
    color: rgba(255,255,255,0.9);
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.04em;
    border: 1px solid rgba(255,255,255,0.1);
    box-shadow: 0 4px 14px rgba(0,0,0,0.18);
    opacity: 0;
    transition: opacity 0.2s ease, transform 0.2s ease;
    pointer-events: none;
  }
  .fab-item-label--vis,
  .fab-item:hover .fab-item-label,
  .fab-item:focus-within .fab-item-label {
    opacity: 1;
    transform: translateY(-50%) translateX(0);
  }

  /* Action sub-button */
  .fab-action-btn {
    width: 46px;
    height: 46px;
    border-radius: 50%;
    background: linear-gradient(155deg, var(--color-nav-slate, #253044) 0%, var(--color-nav-slate-deep, #1a2332) 100%);
    border: 1px solid rgba(255,255,255,0.13);
    color: rgba(255,255,255,0.75);
    cursor: pointer;
    font-family: inherit;
    display: flex;
    align-items: center;
    justify-content: center;
    position: relative;
    overflow: hidden;
    box-shadow:
      0 4px 14px rgba(15,23,42,0.22),
      inset 0 1px 0 rgba(255,255,255,0.1);
    transition:
      transform 0.22s cubic-bezier(0.34, 1.45, 0.64, 1),
      color 0.15s ease,
      background 0.18s ease,
      box-shadow 0.2s ease;
    flex-shrink: 0;
  }

  /* Glass sheen overlay */
  .fab-action-btn::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: radial-gradient(circle at 35% 25%, rgba(255,255,255,0.18) 0%, transparent 60%);
    pointer-events: none;
  }

  .fab-action-btn:hover {
    transform: scale(1.08) translateY(-1px);
    color: #fff;
    box-shadow: 0 8px 24px rgba(15,23,42,0.28), inset 0 1px 0 rgba(255,255,255,0.16);
  }

  .fab-action-btn:active {
    transform: scale(0.93);
    transition-duration: 0.08s;
  }

  .fab-action-btn--active {
    background: linear-gradient(155deg, var(--color-primary-500, #e34234) 0%, var(--color-primary-700, #b82f24) 100%);
    color: #fff;
    border-color: rgba(255,255,255,0.2);
    box-shadow: 0 6px 20px rgba(227,66,52,0.35), inset 0 1px 0 rgba(255,255,255,0.2);
  }

  .fab-action-btn:focus-visible {
    outline: 2px solid rgba(227,66,52,0.6);
    outline-offset: 3px;
  }

  /* ── Main FAB ───────────────────────────────────────────────────── */
  .fab-main {
    width: 52px;
    height: 52px;
    border-radius: 50%;
    background: linear-gradient(155deg, var(--color-primary-500, #e34234) 0%, var(--color-primary-700, #b82f24) 100%);
    border: 1px solid rgba(255,255,255,0.22);
    color: #fff;
    cursor: pointer;
    font-family: inherit;
    display: flex;
    align-items: center;
    justify-content: center;
    position: relative;
    overflow: hidden;
    box-shadow:
      0 6px 20px rgba(227,66,52,0.40),
      0 2px 8px rgba(15,23,42,0.2),
      inset 0 1px 0 rgba(255,255,255,0.25);
    transition:
      transform 0.24s cubic-bezier(0.34, 1.45, 0.64, 1),
      box-shadow 0.2s ease;
    flex-shrink: 0;
  }

  .fab-main::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: radial-gradient(circle at 35% 28%, rgba(255,255,255,0.28) 0%, transparent 58%);
    pointer-events: none;
  }

  .fab-main:hover {
    transform: scale(1.07) translateY(-2px);
    box-shadow:
      0 12px 32px rgba(227,66,52,0.48),
      0 4px 12px rgba(15,23,42,0.18),
      inset 0 1px 0 rgba(255,255,255,0.28);
  }

  .fab-main:active {
    transform: scale(0.93);
    transition-duration: 0.08s;
  }

  .fab-main:focus-visible {
    outline: 2px solid rgba(227,66,52,0.55);
    outline-offset: 3px;
  }

  /* ── Cross / Plus icon ──────────────────────────────────────────── */
  .fab-main-cross {
    position: relative;
    width: 18px;
    height: 18px;
    display: flex;
    align-items: center;
    justify-content: center;
  }

  .fab-cross-h,
  .fab-cross-v {
    position: absolute;
    background: #fff;
    border-radius: 2px;
    transition: transform 0.28s cubic-bezier(0.34, 1.25, 0.64, 1), opacity 0.2s ease;
  }

  .fab-cross-h { width: 18px; height: 2.5px; }
  .fab-cross-v { width: 2.5px; height: 18px; }

  /* When open: + rotates to × */
  .fab-main-cross--open .fab-cross-h { transform: rotate(45deg); }
  .fab-main-cross--open .fab-cross-v { transform: rotate(45deg); }

  /* ── Panels ─────────────────────────────────────────────────────── */
  .fab-panel {
    position: fixed;
    left: calc(24px + 52px + 14px); /* fab-left + btn-width + gap */
    bottom: 24px;
    min-width: 250px;
    max-width: min(88vw, 300px);
    background: var(--color-surface-pure, #fff);
    border: 1px solid var(--color-stroke-sand, #e8e3de);
    border-radius: 18px;
    box-shadow:
      0 16px 48px rgba(15,23,42,0.14),
      0 4px 16px rgba(15,23,42,0.06);
    overflow: hidden;
    z-index: 1;
  }

  /* Currency panel */
  .fab-panel--currency { padding: 14px; }

  /* Branch panel */
  .fab-panel--branch { padding: 8px; }

  /* Panel shared title */
  .fp-title {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble, rgba(26,26,26,0.5));
    padding: 4px 4px 8px;
  }

  .fp-hint {
    font-size: 11px;
    font-weight: 600;
    color: rgba(26,26,26,0.5);
    line-height: 1.45;
    margin: 6px 0 0;
    padding: 0 4px;
  }

  .fp-display-only-notice {
    display: flex;
    align-items: flex-start;
    gap: 5px;
    font-size: 10px;
    font-weight: 700;
    color: rgba(26,26,26,0.5);
    background: rgba(26,26,26,0.04);
    border-radius: 8px;
    padding: 6px 8px;
    margin-bottom: 10px;
    line-height: 1.4;
  }
  .fp-display-only-notice svg { flex-shrink: 0; margin-top: 1px; }

  .fp-rate-warn {
    font-size: 10px;
    font-weight: 700;
    color: rgba(26,26,26,0.5);
    margin-top: 6px;
    padding: 0 4px;
    line-height: 1.4;
  }
  .fp-rate-warn--stale { color: #92640a; }
  .fp-rate-warn--error { color: #a0281f; }

  .fp-rate-info {
    font-size: 10px;
    font-weight: 700;
    color: rgba(26,26,26,0.38);
    margin-top: 6px;
    padding: 0 4px;
  }

  :global(.fp-select) {
    width: 100%;
    padding: 10px 12px;
    border-radius: 12px;
    border: 1px solid var(--color-stroke-sand, #e8e3de);
    font-size: 13px;
    font-weight: 700;
    font-family: inherit;
    background: var(--color-field-mist, #f5f3f0);
    color: var(--color-text-ink, #1a1a1a);
  }

  /* Branch list items */
  .fp-branch-item {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    padding: 10px 12px;
    border: none;
    background: none;
    font-size: 13px;
    font-weight: 700;
    color: var(--color-text-ink, #1a1a1a);
    cursor: pointer;
    border-radius: 12px;
    font-family: inherit;
    transition: background 0.12s;
    text-align: left;
  }
  .fp-branch-item:hover { background: var(--color-hover-lift, rgba(26,26,26,0.04)); }
  .fp-branch-item--active {
    background: var(--color-error-bg, rgba(227,66,52,0.07));
    color: var(--color-brand-persimmon, #e34234);
  }
  .fp-branch-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--color-stroke-sand, #e8e3de);
    flex-shrink: 0;
  }
  .fp-branch-item--active .fp-branch-dot { background: var(--color-brand-persimmon, #e34234); }
  .fp-branch-name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

  /* ── Feedback modal ─────────────────────────────────────────────── */
  .fb-backdrop {
    position: fixed;
    inset: 0;
    z-index: 940;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    background: rgba(15,23,42,0.38);
    backdrop-filter: blur(6px);
  }

  .fb-modal {
    width: min(440px, 100%);
    max-height: min(90vh, 640px);
    overflow-y: auto;
    scrollbar-width: none;
    padding: 24px 22px 20px;
    border-radius: 22px;
    background: rgba(255,255,255,0.88);
    backdrop-filter: blur(16px);
    border: 1px solid rgba(26,26,26,0.1);
    box-shadow:
      0 24px 60px rgba(0,0,0,0.14),
      0 4px 20px rgba(0,0,0,0.06);
    color: var(--color-text-ink, #1a1a1a);
    display: flex;
    flex-direction: column;
    gap: 14px;
  }
  .fb-sheet-handle {
    display: none;
    width: 42px;
    height: 5px;
    border-radius: 999px;
    background: rgba(26,26,26,0.18);
    margin: -2px auto 2px;
  }
  .fb-modal::-webkit-scrollbar { display: none; }

  .fb-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
  }
  .fb-head h2 {
    margin: 0;
    font-size: 20px;
    font-weight: 900;
    letter-spacing: -0.03em;
  }

  .fb-close {
    border: none;
    background: transparent;
    cursor: pointer;
    color: rgba(26,26,26,0.4);
    padding: 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
    transition: color 0.15s, background 0.15s;
  }
  .fb-close:hover { color: rgba(26,26,26,0.75); background: rgba(26,26,26,0.06); }

  .fb-type-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
  }
  .fb-type-row button {
    padding: 10px 12px;
    border-radius: 14px;
    border: 1px solid rgba(26,26,26,0.12);
    background: rgba(255,255,255,0.6);
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    cursor: pointer;
    font-family: inherit;
    color: rgba(26,26,26,0.55);
    transition: border-color 0.15s, background 0.15s, color 0.15s;
  }
  .fb-type-row button.active {
    border-color: #e34234;
    color: #1a1a1a;
    background: rgba(227,66,52,0.08);
  }

  .fb-label {
    display: block;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(26,26,26,0.45);
    margin-bottom: 6px;
  }
  .fb-desc-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
  }

  .fb-ai-btn {
    border: 1px solid rgba(26,26,26,0.14);
    background: rgba(255,255,255,0.75);
    color: rgba(26,26,26,0.68);
    border-radius: 10px;
    padding: 7px 10px;
    font-family: inherit;
    font-size: 11px;
    font-weight: 900;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    transition: background 0.15s, color 0.15s, opacity 0.15s;
  }
  .fb-ai-btn:hover:not(:disabled) {
    background: rgba(227,66,52,0.1);
    color: #1a1a1a;
  }
  .fb-ai-btn--busy {
    background: rgba(227,66,52,0.12);
    color: #1a1a1a;
    animation: fb-ai-pulse 1.1s ease-in-out infinite;
  }
  .fb-ai-btn:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
  .fb-ai-spinner {
    width: 12px;
    height: 12px;
    border-radius: 50%;
    border: 2px solid rgba(26,26,26,0.2);
    border-top-color: rgba(26,26,26,0.75);
    animation: fb-ai-spin 0.7s linear infinite;
  }
  @keyframes fb-ai-spin {
    to { transform: rotate(360deg); }
  }
  @keyframes fb-ai-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(227,66,52,0.25); }
    50%      { box-shadow: 0 0 0 6px rgba(227,66,52,0); }
  }

  .fb-severity { display: flex; flex-direction: column; gap: 0; }
  .fb-seg {
    display: flex;
    gap: 6px;
  }
  .fb-seg button {
    flex: 1;
    padding: 8px 10px;
    border-radius: 12px;
    border: 1px solid rgba(26,26,26,0.12);
    background: rgba(255,255,255,0.7);
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    color: rgba(26,26,26,0.55);
    transition: border-color 0.15s, background 0.15s, color 0.15s;
  }
  .fb-seg button.active { border-color: #e34234; color: #1a1a1a; background: rgba(227,66,52,0.1); }

  .fb-textarea {
    width: 100%;
    box-sizing: border-box;
    border-radius: 14px;
    border: 1px solid rgba(26,26,26,0.12);
    padding: 12px 14px;
    font-family: inherit;
    font-size: 13px;
    line-height: 1.45;
    resize: vertical;
    min-height: 110px;
    background: rgba(255,255,255,0.9);
    color: inherit;
    transition: outline 0.15s;
  }
  .fb-textarea:focus { outline: 2px solid rgba(227,66,52,0.35); outline-offset: 1px; }

  .fb-hint {
    font-size: 11px;
    font-weight: 600;
    color: rgba(26,26,26,0.4);
    line-height: 1.4;
    margin: 0;
  }
  .fb-ai-note {
    font-size: 11px;
    font-weight: 700;
    color: #166534;
    margin: -6px 0 0;
  }

  .fb-alert {
    padding: 10px 12px;
    border-radius: 12px;
    font-size: 12px;
    font-weight: 700;
  }
  .fb-alert-error { background: rgba(227,66,52,0.1);  color: #a0281f; }
  .fb-alert-ok    { background: rgba(34,197,94,0.12); color: #166534; }

  .fb-actions { display: flex; justify-content: flex-end; gap: 10px; }

  .fb-btn-secondary,
  .fb-btn-primary {
    padding: 12px 20px;
    border-radius: 14px;
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    cursor: pointer;
    border: 1px solid transparent;
    font-family: inherit;
    transition: opacity 0.15s, background 0.15s;
  }
  .fb-btn-secondary {
    background: transparent;
    border-color: rgba(26,26,26,0.15);
    color: rgba(26,26,26,0.65);
  }
  .fb-btn-secondary:hover { background: rgba(26,26,26,0.04); }
  .fb-btn-primary {
    background: #e34234;
    color: #f0eee9;
    box-shadow: 0 6px 20px rgba(227,66,52,0.28);
  }
  .fb-btn-primary:hover:not(:disabled) { background: #cf3a2e; }
  .fb-btn-primary:disabled,
  .fb-btn-secondary:disabled { opacity: 0.5; cursor: not-allowed; }

  /* ── Mobile ─────────────────────────────────────────────────────── */
  @media (max-width: 1024px) {
    .fb-backdrop {
      align-items: flex-end;
      justify-content: stretch;
      padding: 0;
      background: linear-gradient(180deg, rgba(15,23,42,0.18) 0%, rgba(15,23,42,0.44) 100%);
    }
    .fb-modal {
      width: 100%;
      max-width: 100%;
      height: min(92vh, 900px);
      max-height: min(92vh, 900px);
      border-radius: 20px 20px 0 0;
      padding: 12px 16px max(16px, env(safe-area-inset-bottom));
      box-shadow:
        0 -18px 48px rgba(2,6,23,0.28),
        0 -3px 12px rgba(2,6,23,0.14);
      animation: fb-sheet-up 260ms cubic-bezier(0.2, 0.9, 0.2, 1);
      gap: 12px;
    }
    .fb-sheet-handle {
      display: block;
    }
    .fb-head {
      position: sticky;
      top: 0;
      background: linear-gradient(180deg, rgba(255,255,255,0.96) 0%, rgba(255,255,255,0.88) 100%);
      backdrop-filter: blur(14px);
      z-index: 1;
      padding: 2px 0 8px;
      margin-bottom: 0;
      border-bottom: 1px solid rgba(26,26,26,0.06);
    }
  }

  @media (max-width: 640px) {
    .fab-root { left: 16px; bottom: 16px; }
    .fab-main { width: 48px; height: 48px; }
    .fab-action-btn { width: 42px; height: 42px; }
    .fab-panel { left: calc(16px + 48px + 12px); bottom: 16px; }
    .fb-modal {
      height: 100vh;
      max-height: 100vh;
      border-radius: 14px 14px 0 0;
      padding: 10px 14px max(14px, env(safe-area-inset-bottom));
      gap: 11px;
    }
    .fb-actions {
      position: sticky;
      bottom: 0;
      background: linear-gradient(180deg, rgba(255,255,255,0.72) 0%, rgba(255,255,255,0.96) 24%);
      backdrop-filter: blur(14px);
      padding-top: 12px;
      margin-top: 2px;
      border-top: 1px solid rgba(26,26,26,0.07);
    }
    .fb-btn-secondary,
    .fb-btn-primary {
      flex: 1;
      min-width: 0;
      padding: 11px 12px;
    }
  }

  @keyframes fb-sheet-up {
    from { transform: translateY(48px) scale(0.985); opacity: 0.7; }
    to { transform: translateY(0); opacity: 1; }
  }
</style>
