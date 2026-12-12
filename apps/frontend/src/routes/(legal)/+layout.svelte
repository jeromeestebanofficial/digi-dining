<script lang="ts">
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import AppFooter from '$lib/components/layout/AppFooter.svelte';
  let { children } = $props();
</script>

<div class="legal-shell">
  <header class="legal-nav">
    <div class="legal-nav__inner">
      <a href="/" class="legal-nav__logo" aria-label="DigiDining home">
        <AppBrandLogo variant="horizontal" class="legal-nav__logo-img" alt="DigiDining" />
        <span class="legal-beta-badge">Beta</span>
      </a>
      <a href="/" class="legal-nav__back">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
        Back to home
      </a>
    </div>
  </header>

  <main class="legal-main">
    {@render children()}
  </main>

  <AppFooter />
</div>

<style>
  :global(body) {
    background: var(--color-canvas-bone);
    color: var(--color-text-ink);
  }

  .legal-shell {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    font-family: Inter, ui-sans-serif, system-ui, sans-serif;
    background: var(--color-canvas-bone);
    color: var(--color-text-ink);
  }

  /* Nav */
  .legal-nav {
    position: sticky;
    top: 0;
    z-index: 50;
    background: rgba(240, 238, 233, 0.9);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .legal-nav__inner {
    max-width: 860px;
    margin: 0 auto;
    padding: 14px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
  }
  .legal-nav__logo {
    display: flex;
    align-items: center;
    gap: 8px;
    text-decoration: none;
    color: inherit;
  }
  .legal-nav__logo :global(.legal-nav__logo-img) {
    height: 34px;
    width: auto;
    display: block;
  }
  .legal-beta-badge {
    display: inline-flex;
    align-items: center;
    padding: 3px 8px;
    border-radius: 9999px;
    background: var(--color-brand-persimmon);
    color: #fff;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    line-height: 1;
    flex-shrink: 0;
  }
  .legal-nav__back {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 14px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-decoration: none;
    transition: color 0.15s;
  }
  .legal-nav__back:hover { color: var(--color-text-ink); }

  /* Main */
  .legal-main {
    flex: 1;
    max-width: 860px;
    width: 100%;
    margin: 0 auto;
    padding: 56px 24px 80px;
  }

  /* ─── Legal document prose (shared across all legal pages) ─── */
  :global(.legal-doc) { max-width: 100%; }
  :global(.legal-doc__header) { margin-bottom: 48px; padding-bottom: 32px; border-bottom: 1px solid var(--color-stroke-sand); }
  :global(.legal-doc__label) { font-size: 12px; font-weight: 800; letter-spacing: 0.1em; text-transform: uppercase; color: var(--color-brand-persimmon); margin: 0 0 12px; }
  :global(.legal-doc__title) { font-size: clamp(28px, 5vw, 42px); font-weight: 900; letter-spacing: -0.03em; line-height: 1.1; color: var(--color-text-ink); margin: 0 0 12px; }
  :global(.legal-doc__meta) { font-size: 14px; font-weight: 600; color: var(--color-text-pebble); margin: 0; }
  :global(.legal-doc__body) { line-height: 1.75; font-size: 15px; font-weight: 500; color: var(--color-text-ink); }
  :global(.legal-doc__body > p) { margin: 0 0 20px; }
  :global(.legal-doc__body h2) { font-size: 20px; font-weight: 900; letter-spacing: -0.02em; color: var(--color-text-ink); margin: 48px 0 14px; padding-top: 4px; border-top: 1px solid var(--color-stroke-sand); }
  :global(.legal-doc__body h3) { font-size: 16px; font-weight: 800; color: var(--color-text-ink); margin: 28px 0 10px; }
  :global(.legal-doc__body ul), :global(.legal-doc__body ol) { margin: 0 0 20px 0; padding-left: 24px; }
  :global(.legal-doc__body li) { margin-bottom: 8px; }
  :global(.legal-doc__body a) { color: var(--color-brand-persimmon); text-decoration: underline; text-underline-offset: 3px; font-weight: 700; }
  :global(.legal-doc__body a:hover) { opacity: 0.8; }
  :global(.legal-doc__body strong) { font-weight: 800; color: var(--color-text-ink); }
  :global(.legal-doc__body code) { font-family: ui-monospace, monospace; font-size: 13px; background: var(--color-field-mist); border: 1px solid var(--color-stroke-sand); border-radius: 4px; padding: 1px 5px; }
  :global(.legal-table-wrap) { overflow-x: auto; margin: 0 0 24px; border: 1px solid var(--color-stroke-sand); border-radius: 10px; }
  :global(.legal-table) { width: 100%; border-collapse: collapse; font-size: 14px; }
  :global(.legal-table thead) { background: var(--color-field-mist); }
  :global(.legal-table th) { text-align: left; padding: 10px 14px; font-weight: 800; font-size: 12px; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); white-space: nowrap; }
  :global(.legal-table td) { padding: 10px 14px; border-top: 1px solid var(--color-stroke-sand); vertical-align: top; line-height: 1.5; }
</style>
