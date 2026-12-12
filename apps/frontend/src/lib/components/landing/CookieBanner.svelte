<script lang="ts">
  import { onMount } from 'svelte';
  import { fly } from 'svelte/transition';
  import { quintOut } from 'svelte/easing';

  const CONSENT_KEY = 'dd_cookie_consent';

  let visible = false;

  onMount(() => {
    try {
      const stored = localStorage.getItem(CONSENT_KEY);
      if (!stored) visible = true;
    } catch {
      // localStorage blocked — don't show banner
    }
  });

  function accept(level: 'all' | 'essential') {
    try {
      localStorage.setItem(CONSENT_KEY, level);
      if (level === 'all') loadAnalytics();
    } catch { /* ignore */ }
    visible = false;
  }

  function loadAnalytics() {
    // Placeholder: initialise analytics scripts here when integrations are added
    // e.g. window.gtag?.('consent', 'update', { analytics_storage: 'granted' });
  }
</script>

{#if visible}
  <div
    class="cb"
    role="dialog"
    aria-label="Cookie consent"
    aria-modal="false"
    transition:fly={{ y: 24, duration: 380, easing: quintOut }}
  >
    <div class="cb__inner">
      <div class="cb__copy">
        <p class="cb__title">We use cookies</p>
        <p class="cb__body">
          We use essential cookies to keep the platform running and, with your consent, analytics cookies to understand how it is used.
          Read our <a href="/cookie-policy">Cookie Policy</a> for full details.
        </p>
      </div>
      <div class="cb__actions">
        <button type="button" class="cb__btn cb__btn--secondary" on:click={() => accept('essential')}>
          Essential only
        </button>
        <button type="button" class="cb__btn cb__btn--primary" on:click={() => accept('all')}>
          Accept all
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  .cb {
    position: fixed;
    bottom: 24px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 9000;
    width: min(calc(100vw - 32px), 720px);
    background: var(--color-text-ink);
    color: var(--color-text-inverse);
    border-radius: 16px;
    box-shadow: 0 16px 48px rgba(0, 0, 0, 0.32);
    overflow: hidden;
  }

  .cb__inner {
    display: flex;
    align-items: center;
    gap: 24px;
    padding: 18px 20px;
    flex-wrap: wrap;
  }

  .cb__copy {
    flex: 1;
    min-width: 220px;
  }

  .cb__title {
    margin: 0 0 4px;
    font-size: 14px;
    font-weight: 800;
    letter-spacing: 0.01em;
  }

  .cb__body {
    margin: 0;
    font-size: 13px;
    font-weight: 500;
    color: rgba(255, 255, 255, 0.72);
    line-height: 1.55;
  }

  .cb__body a {
    color: #fff;
    font-weight: 700;
    text-decoration: underline;
    text-underline-offset: 3px;
  }

  .cb__actions {
    display: flex;
    gap: 10px;
    flex-shrink: 0;
    flex-wrap: wrap;
  }

  .cb__btn {
    padding: 9px 18px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
    transition: opacity 0.15s, transform 0.15s;
    border: none;
  }

  .cb__btn:active { transform: scale(0.97); }

  .cb__btn--secondary {
    background: rgba(255, 255, 255, 0.12);
    color: rgba(255, 255, 255, 0.85);
  }
  .cb__btn--secondary:hover { background: rgba(255, 255, 255, 0.2); }

  .cb__btn--primary {
    background: var(--color-brand-persimmon);
    color: #fff;
  }
  .cb__btn--primary:hover { opacity: 0.9; }
</style>
