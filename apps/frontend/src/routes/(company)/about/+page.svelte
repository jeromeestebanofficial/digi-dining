<svelte:head>
  <title>About — DigiDining</title>
  <meta name="description" content="Learn about DigiDining — a restaurant platform developed and operated by APE Computer System IT Solutions, Philippines.">
  <meta name="robots" content="index, follow">
</svelte:head>

<!-- HERO -->
<section class="ab-hero">
  <div class="ab-hero__inner">
    <span class="ab-kicker">Our Story</span>
    <h1 class="ab-hero__title">
      Built for restaurants.<br />
      <span class="ab-accent">APE Computer System IT Solutions</span>
    </h1>
    <div class="ab-hero__lead">
      <p class="ab-hero__sub">DigiDining started with a simple question:</p>
      <p class="ab-hero__question">Why is it still so hard to run a restaurant efficiently with modern tools?</p>
    </div>
  </div>
</section>

<!-- STORY (cont.) -->
<section class="ab-section ab-section--alt">
  <div class="ab-section__inner ab-story-body">
    <div class="ab-prose">
      <p>
        Most restaurant software today feels complex, expensive, or difficult to access. Setup often requires long demonstrations, technical onboarding,
        and high costs before you can even start using the system.
      </p>
      <p>We believed there had to be a better way.</p>
      <p>
        So we built DigiDining — a practical, fast, and easy-to-use platform that restaurants can access instantly, without unnecessary barriers.
      </p>
      <p>
        <strong>DigiDining</strong> is developed and operated by <strong>APE Computer System IT Solutions</strong>, a technology solutions company registered
        in the Philippines. APE focuses on building reliable, modern software for businesses that need to move fast without sacrificing quality.
      </p>
      <p>
        <strong>Our goal is simple:</strong>
        give restaurant owners tools they can set up quickly, use on any device (even a mobile phone or tablet), and customize based on their own
        operations — without needing technical expertise or large budgets.
      </p>
      <p>
        We are continuously improving DigiDining with real feedback from restaurant operators, making it more useful with every update.
      </p>
    </div>
  </div>
</section>

<!-- VALUES -->
<section class="ab-section ab-section--alt">
  <div class="ab-section__inner">
    <div class="ab-section__header">
      <span class="ab-kicker">What we believe</span>
      <h2 class="ab-h2">Values that shape every decision.</h2>
    </div>
    <div class="ab-values">
      <div class="ab-value">
        <div class="ab-value__icon">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
        </div>
        <h3>Speed over ceremony</h3>
        <p>Restaurants move fast. Our software should too. Every click we remove from a workflow is real time saved on a busy service.</p>
      </div>
      <div class="ab-value">
        <div class="ab-value__icon">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
        </div>
        <h3>Honest about beta</h3>
        <p>We're building in public. We won't pretend we're finished. Beta users get the raw, improving product — and they help shape what it becomes.</p>
      </div>
      <div class="ab-value">
        <div class="ab-value__icon">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        </div>
        <h3>Built with feedback</h3>
        <p>Every feature in DigiDining exists because a restaurant operator needed it. We listen before we build, and we keep listening after.</p>
      </div>
      <div class="ab-value">
        <div class="ab-value__icon">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        </div>
        <h3>Privacy by default</h3>
        <p>Restaurant data is sensitive business data. We handle it with care, store only what we need, and are transparent about how it's used.</p>
      </div>
    </div>
  </div>
</section>

<!-- BETA STORY -->
<section class="ab-section">
  <div class="ab-section__inner ab-beta-story">
    <div class="ab-beta-story__badge">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
      Currently in Beta
    </div>
    <h2 class="ab-h2">We're just getting started.</h2>
    <p class="ab-beta-story__body">DigiDining is live and in active development. Early users get full access to the platform at no cost, and those who contribute meaningful feedback during the beta period will be recognised with lifetime access when we launch our paid plans.</p>
    <p class="ab-beta-story__body">If you run a restaurant and want to be part of shaping the platform from the ground up, this is the right time to join.</p>
    <a href="/register" class="ab-cta-btn">
      Join the Beta
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
    </a>
  </div>
</section>

<style>
  /* ── Shared tokens ── */
  .ab-kicker {
    display: inline-block;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-brand-persimmon);
    margin-bottom: 12px;
  }
  .ab-accent { color: var(--color-brand-persimmon); }
  .ab-h2 {
    font-size: clamp(24px, 3.5vw, 36px);
    font-weight: 900;
    letter-spacing: -0.03em;
    line-height: 1.15;
    color: var(--color-text-ink);
    margin: 0 0 16px;
  }

  /* ── Hero ── */
  .ab-hero {
    padding: 100px 24px 80px;
    background: var(--color-canvas-bone);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .ab-hero__inner {
    max-width: 720px;
    margin: 0 auto;
  }
  .ab-hero__title {
    font-size: clamp(36px, 6vw, 64px);
    font-weight: 900;
    letter-spacing: -0.04em;
    line-height: 1.08;
    color: var(--color-text-ink);
    margin: 0 0 24px;
  }
  .ab-hero__lead {
    display: flex;
    flex-direction: column;
    gap: 10px;
    max-width: 640px;
  }
  .ab-hero__sub {
    font-size: clamp(16px, 2vw, 20px);
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.65;
    margin: 0;
  }
  .ab-hero__question {
    margin: 0;
    font-size: clamp(18px, 2.4vw, 24px);
    font-weight: 700;
    color: var(--color-text-ink);
    line-height: 1.45;
    letter-spacing: -0.02em;
  }

  .ab-story-body {
    max-width: 720px;
    margin: 0 auto;
  }

  /* ── Sections ── */
  .ab-section {
    padding: 88px 24px;
    background: var(--color-canvas-bone);
  }
  .ab-section--alt {
    background: var(--color-surface-pure);
    border-top: 1px solid var(--color-stroke-sand);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .ab-section__inner {
    max-width: 1040px;
    margin: 0 auto;
  }
  .ab-section__header {
    max-width: 560px;
    margin: 0 0 56px;
  }

  .ab-prose { display: flex; flex-direction: column; gap: 16px; }
  .ab-prose p {
    margin: 0;
    font-size: 16px;
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.75;
  }

  /* ── Values ── */
  .ab-values {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 24px;
  }
  .ab-value {
    background: var(--color-canvas-bone);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 16px;
    padding: 24px 20px;
  }
  .ab-value__icon {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    background: rgba(227, 66, 52, 0.08);
    color: var(--color-brand-persimmon);
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 16px;
  }
  .ab-value h3 {
    font-size: 15px;
    font-weight: 900;
    margin: 0 0 8px;
    letter-spacing: -0.01em;
  }
  .ab-value p {
    font-size: 14px;
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.65;
    margin: 0;
  }

  /* ── Beta story ── */
  .ab-beta-story {
    max-width: 640px;
    text-align: center;
    margin: 0 auto;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 16px;
  }
  .ab-beta-story__badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 14px;
    background: rgba(227, 66, 52, 0.08);
    border: 1px solid rgba(227, 66, 52, 0.2);
    border-radius: 9999px;
    font-size: 13px;
    font-weight: 800;
    color: var(--color-brand-persimmon);
    margin-bottom: 4px;
  }
  .ab-beta-story__body {
    font-size: 16px;
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.75;
    margin: 0;
    max-width: 560px;
  }
  .ab-cta-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin-top: 8px;
    padding: 14px 28px;
    background: var(--color-brand-persimmon);
    color: #fff;
    border-radius: 10px;
    font-size: 15px;
    font-weight: 800;
    text-decoration: none;
    transition: opacity 0.15s, transform 0.15s;
  }
  .ab-cta-btn:hover { opacity: 0.88; transform: translateY(-1px); }

  /* ── Responsive ── */
  @media (max-width: 860px) {
    .ab-values { grid-template-columns: 1fr 1fr; }
  }
  @media (max-width: 520px) {
    .ab-hero { padding: 64px 20px 56px; }
    .ab-section { padding: 56px 20px; }
    .ab-values { grid-template-columns: 1fr; }
  }
</style>
