<script lang="ts">
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import AppFooter from '$lib/components/layout/AppFooter.svelte';
  let { children } = $props();
</script>

<div class="co-shell">
  <header class="co-nav">
    <div class="co-nav__inner">
      <a href="/" class="co-nav__logo" aria-label="DigiDining home">
        <AppBrandLogo variant="horizontal" class="co-nav__logo-img" alt="DigiDining" />
        <span class="co-beta-badge">Beta</span>
      </a>
      <nav class="co-nav__links" aria-label="Site navigation">
        <a href="/about">About</a>
        <a href="/help">Help Center</a>
        <a href="/contact">Contact</a>
      </nav>
      <div class="co-nav__cta">
        <a href="/login" class="co-nav__btn co-nav__btn--ghost">Log in</a>
        <a href="/register" class="co-nav__btn co-nav__btn--primary">Join the Beta</a>
      </div>
    </div>
  </header>

  <main class="co-main">
    {@render children()}
  </main>

  <AppFooter />
</div>

<style>
  :global(body) {
    background: var(--color-canvas-bone);
    color: var(--color-text-ink);
  }

  .co-shell {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    font-family: Inter, ui-sans-serif, system-ui, sans-serif;
    background: var(--color-canvas-bone);
    color: var(--color-text-ink);
  }

  /* ── Nav ── */
  .co-nav {
    position: sticky;
    top: 0;
    z-index: 50;
    background: rgba(240, 238, 233, 0.9);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .co-nav__inner {
    max-width: 1160px;
    margin: 0 auto;
    padding: 14px 24px;
    display: flex;
    align-items: center;
    gap: 24px;
  }
  .co-nav__logo {
    display: flex;
    align-items: center;
    gap: 8px;
    text-decoration: none;
    color: inherit;
    flex-shrink: 0;
  }
  .co-nav__logo :global(.co-nav__logo-img) {
    height: 34px;
    width: auto;
    display: block;
  }
  .co-beta-badge {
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
  .co-nav__links {
    display: flex;
    align-items: center;
    gap: 28px;
    flex: 1;
  }
  .co-nav__links a {
    font-size: 14px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-decoration: none;
    transition: color 0.15s;
  }
  .co-nav__links a:hover { color: var(--color-text-ink); }
  .co-nav__cta {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-shrink: 0;
  }
  .co-nav__btn {
    padding: 8px 16px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 800;
    text-decoration: none;
    transition: opacity 0.15s, background 0.15s;
    white-space: nowrap;
  }
  .co-nav__btn--ghost {
    color: var(--color-text-ink);
    background: transparent;
    border: 1px solid var(--color-stroke-sand);
  }
  .co-nav__btn--ghost:hover { background: var(--color-field-mist); }
  .co-nav__btn--primary {
    background: var(--color-brand-persimmon);
    color: #fff;
  }
  .co-nav__btn--primary:hover { opacity: 0.88; }

  /* ── Main ── */
  .co-main { flex: 1; }

  @media (max-width: 860px) {
    .co-nav__links { display: none; }
  }
  @media (max-width: 520px) {
    .co-nav__btn--ghost { display: none; }
  }
</style>
