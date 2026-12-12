<svelte:head>
  <title>Help Center — DigiDining</title>
  <meta name="description" content="DigiDining Help Center — guides and answers for getting the most out of your restaurant platform.">
  <meta name="robots" content="index, follow">
</svelte:head>

<script lang="ts">
  let search = '';

  const categories = [
    {
      icon: `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>`,
      title: 'Getting Started',
      color: 'persimmon',
      articles: [
        'Creating your DigiDining account',
        'Setting up your first restaurant',
        'Adding your menu and categories',
        'Inviting your first staff member',
        'Understanding the dashboard',
      ],
    },
    {
      icon: `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>`,
      title: 'Point of Sale',
      color: 'jade',
      articles: [
        'Processing a dine-in order',
        'Using the table view',
        'Applying discounts and modifiers',
        'Splitting a bill',
        'Sending orders to the kitchen display',
      ],
    },
    {
      icon: `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>`,
      title: 'Inventory',
      color: 'terracotta',
      articles: [
        'Setting up your inventory catalog',
        'Linking recipes to menu items',
        'Creating a purchase order',
        'Logging waste',
        'Understanding low-stock alerts',
      ],
    },
    {
      icon: `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 7h3v3H7zM14 7h3v3h-3zM7 14h3v3H7zM14 14h3v3h-3z"/></svg>`,
      title: 'QR Ordering',
      color: 'persimmon',
      articles: [
        'Generating QR codes for tables',
        'Printing and placing QR codes',
        'How the guest ordering flow works',
        'Customising your digital menu',
        'Managing live table sessions',
      ],
    },
    {
      icon: `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>`,
      title: 'Branches',
      color: 'jade',
      articles: [
        'Adding a new branch',
        'Switching between branches',
        'Setting per-branch menus and hours',
        'Viewing roll-up reports',
        'Managing staff across locations',
      ],
    },
    {
      icon: `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>`,
      title: 'Account & Security',
      color: 'terracotta',
      articles: [
        'Changing your email or password',
        'Managing two-factor authentication',
        'Understanding staff roles and permissions',
        'Exporting your data',
        'Closing your account',
      ],
    },
  ];
</script>

<!-- HERO -->
<section class="hc-hero">
  <div class="hc-hero__inner">
    <span class="hc-kicker">Help Center</span>
    <h1 class="hc-hero__title">How can we help?</h1>
    <p class="hc-hero__sub">Guides, walkthroughs, and answers for every part of DigiDining.</p>
    <div class="hc-search">
      <svg class="hc-search__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
      <input
        type="search"
        class="hc-search__input"
        placeholder="Search for a topic…"
        bind:value={search}
        aria-label="Search help articles"
      />
    </div>
  </div>
</section>

<!-- BETA NOTICE -->
<div class="hc-notice">
  <div class="hc-notice__inner">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
    <span>DigiDining is currently in beta. Documentation is actively being written. For questions not answered here, please <a href="/contact">contact us directly</a>.</span>
  </div>
</div>

<!-- CATEGORIES -->
<section class="hc-cats">
  <div class="hc-cats__inner">
    {#each categories as cat}
      <div class="hc-cat hc-cat--{cat.color}">
        <div class="hc-cat__header">
          <div class="hc-cat__icon">{@html cat.icon}</div>
          <h2 class="hc-cat__title">{cat.title}</h2>
        </div>
        <ul class="hc-cat__articles">
          {#each cat.articles as article}
            <li>
              <a href="/contact" class="hc-cat__link">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                {article}
              </a>
            </li>
          {/each}
        </ul>
        <div class="hc-cat__footer">
          <span class="hc-cat__count">{cat.articles.length} articles</span>
          <span class="hc-cat__badge">Coming soon</span>
        </div>
      </div>
    {/each}
  </div>
</section>

<!-- CONTACT CTA -->
<section class="hc-contact-cta">
  <div class="hc-contact-cta__inner">
    <div class="hc-contact-cta__icon">
      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
    </div>
    <div>
      <h2 class="hc-contact-cta__title">Still have a question?</h2>
      <p class="hc-contact-cta__sub">Our team is happy to help. Send us a message and we'll get back to you promptly.</p>
    </div>
    <a href="/contact" class="hc-contact-cta__btn">
      Contact us
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
    </a>
  </div>
</section>

<style>
  .hc-kicker {
    display: inline-block;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-brand-persimmon);
    margin-bottom: 12px;
  }

  /* Hero */
  .hc-hero {
    padding: 80px 24px 64px;
    background: var(--color-canvas-bone);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .hc-hero__inner {
    max-width: 640px;
    margin: 0 auto;
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
  }
  .hc-hero__title {
    font-size: clamp(32px, 5vw, 52px);
    font-weight: 900;
    letter-spacing: -0.04em;
    line-height: 1.1;
    margin: 0 0 16px;
  }
  .hc-hero__sub {
    font-size: 17px;
    font-weight: 500;
    color: var(--color-text-pebble);
    margin: 0 0 32px;
    line-height: 1.6;
  }

  /* Search */
  .hc-search {
    position: relative;
    width: 100%;
    max-width: 480px;
  }
  .hc-search__icon {
    position: absolute;
    left: 16px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--color-text-pebble);
    pointer-events: none;
  }
  .hc-search__input {
    width: 100%;
    padding: 14px 18px 14px 46px;
    font-size: 15px;
    font-weight: 500;
    font-family: inherit;
    color: var(--color-text-ink);
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    outline: none;
    box-shadow: 0 2px 8px rgba(0,0,0,0.06);
    transition: border-color 0.15s, box-shadow 0.15s;
    box-sizing: border-box;
  }
  .hc-search__input:focus {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 3px rgba(227,66,52,0.12);
  }
  .hc-search__input::placeholder { color: var(--color-text-pebble); }

  /* Notice */
  .hc-notice {
    background: rgba(227, 66, 52, 0.05);
    border-bottom: 1px solid rgba(227, 66, 52, 0.12);
  }
  .hc-notice__inner {
    max-width: 1080px;
    margin: 0 auto;
    padding: 14px 24px;
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 14px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .hc-notice__inner svg { flex-shrink: 0; color: var(--color-brand-persimmon); }
  .hc-notice__inner a {
    color: var(--color-brand-persimmon);
    font-weight: 700;
    text-decoration: underline;
    text-underline-offset: 2px;
  }

  /* Categories */
  .hc-cats {
    padding: 72px 24px;
    background: var(--color-canvas-bone);
  }
  .hc-cats__inner {
    max-width: 1080px;
    margin: 0 auto;
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
  }
  .hc-cat {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 18px;
    padding: 24px;
    display: flex;
    flex-direction: column;
    gap: 16px;
    transition: box-shadow 0.2s, transform 0.2s;
  }
  .hc-cat:hover {
    box-shadow: 0 8px 24px rgba(0,0,0,0.08);
    transform: translateY(-2px);
  }
  .hc-cat__header { display: flex; align-items: center; gap: 12px; }
  .hc-cat__icon {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .hc-cat--persimmon .hc-cat__icon { background: rgba(227,66,52,0.08); color: var(--color-brand-persimmon); }
  .hc-cat--jade .hc-cat__icon { background: rgba(46,90,71,0.08); color: var(--color-status-jade); }
  .hc-cat--terracotta .hc-cat__icon { background: rgba(217,148,65,0.08); color: var(--color-status-terracotta); }
  .hc-cat__title {
    font-size: 16px;
    font-weight: 900;
    letter-spacing: -0.02em;
    margin: 0;
  }
  .hc-cat__articles {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
    flex: 1;
  }
  .hc-cat__link {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 0;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-pebble);
    text-decoration: none;
    border-bottom: 1px solid var(--color-stroke-sand);
    transition: color 0.15s;
  }
  .hc-cat__articles li:last-child .hc-cat__link { border-bottom: none; }
  .hc-cat__link:hover { color: var(--color-text-ink); }
  .hc-cat__link svg { flex-shrink: 0; opacity: 0.4; }
  .hc-cat__footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-top: 4px;
  }
  .hc-cat__count {
    font-size: 12px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .hc-cat__badge {
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: var(--color-brand-persimmon);
    background: rgba(227,66,52,0.08);
    padding: 3px 8px;
    border-radius: 9999px;
  }

  /* Contact CTA */
  .hc-contact-cta {
    background: var(--color-surface-pure);
    border-top: 1px solid var(--color-stroke-sand);
    padding: 64px 24px;
  }
  .hc-contact-cta__inner {
    max-width: 860px;
    margin: 0 auto;
    display: flex;
    align-items: center;
    gap: 24px;
    flex-wrap: wrap;
  }
  .hc-contact-cta__icon {
    width: 64px;
    height: 64px;
    border-radius: 18px;
    background: rgba(227,66,52,0.08);
    color: var(--color-brand-persimmon);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .hc-contact-cta__inner > div { flex: 1; min-width: 200px; }
  .hc-contact-cta__title {
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.02em;
    margin: 0 0 6px;
  }
  .hc-contact-cta__sub {
    font-size: 15px;
    font-weight: 500;
    color: var(--color-text-pebble);
    margin: 0;
    line-height: 1.5;
  }
  .hc-contact-cta__btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 13px 24px;
    background: var(--color-brand-persimmon);
    color: #fff;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 800;
    text-decoration: none;
    white-space: nowrap;
    transition: opacity 0.15s;
    flex-shrink: 0;
  }
  .hc-contact-cta__btn:hover { opacity: 0.88; }

  @media (max-width: 860px) {
    .hc-cats__inner { grid-template-columns: 1fr 1fr; }
  }
  @media (max-width: 540px) {
    .hc-cats__inner { grid-template-columns: 1fr; }
    .hc-contact-cta__inner { flex-direction: column; align-items: flex-start; }
  }
</style>
