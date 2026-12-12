<script lang="ts">
  import { onMount, tick, afterUpdate } from 'svelte';
  import { fly, fade } from 'svelte/transition';
  import { flip } from 'svelte/animate';
  import { quintOut } from 'svelte/easing';
  import { goto } from '$app/navigation';
  import { page } from '$app/stores';
  import StorefrontPage from '$lib/components/storefront/StorefrontPage.svelte';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import MarketingPlansSection from '$lib/components/landing/MarketingPlansSection.svelte';
  import CookieBanner from '$lib/components/landing/CookieBanner.svelte';
  import AppFooter from '$lib/components/layout/AppFooter.svelte';
  import { storefrontData } from '$lib/stores/storefront.store';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { formatHeroCount, formatHeroRating } from '$lib/utils/format-marketing-stats';

  $: canonicalUrl = $page.url.href;
  $: siteOrigin = $page.url.origin;

  /** Escape `<` so JSON-LD in a script tag cannot break out of the ld+json block. */
  function jsonLdStringify(value: unknown): string {
    return JSON.stringify(value).replace(/</g, '\\u003c');
  }

  let visible = false;
  let y = 0;
  let mobileMenuOpen = false;
  const MOBILE_NAV_BREAKPOINT = 1024;

  /** Hero stats — loaded from GET /v1/public/marketing-stats */
  let heroStatRestaurants = '—';
  let heroStatOrders = '—';
  let heroStatRating = '—';

  async function loadPublicMarketingStats() {
    try {
      const r = await fetch(`${APP_CONFIG.apiBaseUrl}/v1/public/marketing-stats`, {
        headers: { Accept: 'application/json' },
      });
      if (!r.ok) return;
      const body = await r.json();
      const d = body?.data;
      if (!d) return;
      heroStatRestaurants = formatHeroCount(Number(d.restaurants_count ?? 0));
      heroStatOrders = formatHeroCount(Number(d.orders_count ?? 0));
      heroStatRating = formatHeroRating(
        d.avg_rating !== null && d.avg_rating !== undefined ? Number(d.avg_rating) : null,
        Number(d.feedback_count ?? 0),
      );
    } catch {
      /* leave em dashes */
    }
  }

  $: isScrolled = y > 60;
  $: if (typeof document !== 'undefined') {
    document.body.classList.toggle('lp-menu-open', mobileMenuOpen);
  }

  /** POS section — static menu + fake order line */
  const posCatalog: Record<string, { name: string; price: string }[]> = {
    Mains: [
      { name: 'Wagyu Burger', price: '$24.90' },
      { name: 'Grilled Salmon', price: '$28.00' },
      { name: 'Pad Thai', price: '$18.50' },
      { name: 'Margherita', price: '$16.00' },
    ],
    Sides: [
      { name: 'Truffle Fries', price: '$8.00' },
      { name: 'Caesar Salad', price: '$12.00' },
    ],
    Drinks: [
      { name: 'Matcha Latte', price: '$6.50' },
      { name: 'Cold Brew', price: '$5.00' },
    ],
  };
  let posCategory: keyof typeof posCatalog = 'Mains';
  type PosLineItem = { name: string; price: string; qty: number };
  let posLine: PosLineItem[] = [];

  function posAddItem(item: { name: string; price: string }) {
    const idx = posLine.findIndex(l => l.name === item.name);
    if (idx >= 0) {
      posLine = posLine.map((l, i) => i === idx ? { ...l, qty: l.qty + 1 } : l);
    } else {
      posLine = [...posLine, { ...item, qty: 1 }];
    }
  }
  function posDecItem(name: string) {
    posLine = posLine
      .map(l => l.name === name ? { ...l, qty: l.qty - 1 } : l)
      .filter(l => l.qty > 0);
  }

  /** Inventory demo tabs */
  type InvTab = 'catalog' | 'lots' | 'po' | 'waste' | 'count' | 'labels';
  let invTab: InvTab = 'catalog';
  const invTabs: { id: InvTab; label: string }[] = [
    { id: 'catalog',  label: 'Catalog' },
    { id: 'lots',     label: 'Lots' },
    { id: 'po',       label: 'Purchase orders' },
    { id: 'waste',    label: 'Waste' },
    { id: 'count',    label: 'Stock count' },
    { id: 'labels',   label: 'Labels' },
  ];

  /** Menu Intel tabs */
  type IntelTab = 'matrix' | 'sales' | 'inventory';
  let intelTab: IntelTab = 'matrix';

  const salesData = [
    { day: 'Mon', val: 2840 },
    { day: 'Tue', val: 3120 },
    { day: 'Wed', val: 2560 },
    { day: 'Thu', val: 3980 },
    { day: 'Fri', val: 4280 },
    { day: 'Sat', val: 5640 },
    { day: 'Sun', val: 4910 },
  ];
  const salesMax = Math.max(...salesData.map(d => d.val));
  const topItems = [
    { name: 'Wagyu Burger',   rev: 1245, orders: 50, pct: 88 },
    { name: 'Grilled Salmon', rev: 980,  orders: 35, pct: 70 },
    { name: 'Pad Thai',       rev: 740,  orders: 40, pct: 60 },
  ];
  const invReportRows = [
    { cat: 'Mains',  cost: 1820, waste: 42,  usage: 78 },
    { cat: 'Sides',  cost: 540,  waste: 18,  usage: 61 },
    { cat: 'Drinks', cost: 320,  waste: 8,   usage: 84 },
  ];

  /** Menu Engineering Matrix */
  const matrixItems = [
    { name: 'Wagyu Burger',   pop: 88, margin: 79, q: 'star' },
    { name: 'Grilled Salmon', pop: 70, margin: 67, q: 'star' },
    { name: 'Margherita',     pop: 64, margin: 58, q: 'star' },
    { name: 'Caesar Salad',   pop: 38, margin: 72, q: 'puzzle' },
    { name: 'Cold Brew',      pop: 28, margin: 82, q: 'puzzle' },
    { name: 'Pad Thai',       pop: 78, margin: 32, q: 'plowhorse' },
    { name: 'Truffle Fries',  pop: 72, margin: 28, q: 'plowhorse' },
    { name: 'House Salad',    pop: 24, margin: 30, q: 'dog' },
  ] as const;

  /** Margin analyzer */
  const marginItems = [
    { name: 'Wagyu Burger',   cost: 5.20, price: 24.90 },
    { name: 'Grilled Salmon', cost: 8.50, price: 28.00 },
    { name: 'Pad Thai',       cost: 4.20, price: 18.50 },
  ];
  let marginIdx = 0;
  $: mi = marginItems[marginIdx];
  $: miMarginPct = mi ? (((mi.price - mi.cost) / mi.price) * 100).toFixed(1) : '0.0';
  $: miCostPct   = mi ? ((mi.cost / mi.price) * 100).toFixed(1) : '0.0';

  /** Multi-branch */
  const branchDemo = [
    { id: 'main', label: 'Main St', sales: '$4,280', orders: '186', staff: '8' },
    { id: 'orchard', label: 'Orchard', sales: '$6,120', orders: '241', staff: '12' },
    { id: 'marina', label: 'Marina', sales: '$3,890', orders: '152', staff: '6' },
  ];
  let branchId = branchDemo[0].id;

  /** QR story steps 0–4 */
  let qrStep = 0;
  const qrSteps = [
    { label: 'Scan' },
    { label: 'Menu' },
    { label: 'Checkout' },
    { label: 'Status' },
    { label: 'Waiter' },
  ];

  /** POS kitchen sent flash */
  let posKitchenSent = false;
  function sendToKitchen() {
    if (posLine.length === 0) return;
    posKitchenSent = true;
    setTimeout(() => { posKitchenSent = false; posLine = []; }, 2000);
  }

  /** QR auto-advance */
  let qrAutoTimer: ReturnType<typeof setInterval> | null = null;
  function startQrAuto() {
    if (qrAutoTimer) return;
    qrAutoTimer = setInterval(() => { qrStep = (qrStep + 1) % qrSteps.length; }, 2800);
  }
  function stopQrAuto() {
    if (qrAutoTimer) { clearInterval(qrAutoTimer); qrAutoTimer = null; }
  }

  let revealObserver: IntersectionObserver | undefined;

  function attachRevealElements() {
    if (!revealObserver) return;
    document.querySelectorAll('.reveal:not([data-lp-reveal])').forEach((el) => {
      el.setAttribute('data-lp-reveal', '1');
      revealObserver!.observe(el);
    });
  }

  onMount(() => {
    visible = true;
    const onResize = () => {
      if (window.innerWidth > MOBILE_NAV_BREAKPOINT && mobileMenuOpen) {
        mobileMenuOpen = false;
      }
    };
    window.addEventListener('resize', onResize);
    revealObserver = new IntersectionObserver(
      (entries) => entries.forEach((e) => {
        if (e.isIntersecting) e.target.classList.add('in-view');
      }),
      { threshold: 0.12, rootMargin: '0px 0px -40px 0px' }
    );
    void tick().then(() => attachRevealElements());
    void loadPublicMarketingStats();
    startQrAuto();
    return () => {
      revealObserver?.disconnect();
      stopQrAuto();
      window.removeEventListener('resize', onResize);
      document.body.classList.remove('lp-menu-open');
    };
  });

  afterUpdate(() => {
    attachRevealElements();
  });

  const scrollTo = (id: string) => {
    mobileMenuOpen = false;
    const el = document.querySelector(id);
    if (el) el.scrollIntoView({ behavior: 'smooth' });
  };
</script>

<svelte:head>
  <title>DigiDining — Restaurant Operations Platform | QR Ordering, POS, KDS & Inventory</title>
  <meta name="description" content="DigiDining unifies QR table ordering, POS, kitchen display, inventory, reporting, staff access, and multi-branch controls in one restaurant operations platform.">
  <link rel="canonical" href={canonicalUrl} />

  <!-- Open Graph -->
  <meta property="og:type" content="website" />
  <meta property="og:site_name" content="DigiDining" />
  <meta property="og:title" content="DigiDining — Restaurant Operations Platform" />
  <meta property="og:description" content="One platform for QR ordering, POS, KDS, inventory, reports, staff access, and multi-branch restaurant operations." />
  <meta property="og:url" content={canonicalUrl} />

  <!-- Twitter -->
  <meta name="twitter:title" content="DigiDining — Restaurant Operations Platform" />
  <meta name="twitter:description" content="QR ordering, POS, kitchen display, inventory, reporting, and branch management in one system." />

  <!-- JSON-LD Structured Data -->
  {@html `<script type="application/ld+json">${jsonLdStringify({
    "@context": "https://schema.org",
    "@graph": [
      {
        "@type": "Organization",
        "@id": siteOrigin + "/#organization",
        "name": "DigiDining",
        "url": siteOrigin,
        "logo": {
          "@type": "ImageObject",
          "url": siteOrigin + "/logos/Brandmark.png"
        },
        "description": "DigiDining is an all-in-one restaurant operations platform offering QR ordering, point of sale, kitchen display systems, inventory management, and multi-branch analytics."
      },
      {
        "@type": "SoftwareApplication",
        "@id": siteOrigin + "/#software",
        "name": "DigiDining",
        "applicationCategory": "BusinessApplication",
        "applicationSubCategory": "Restaurant Management Software",
        "operatingSystem": "Web",
        "url": siteOrigin,
        "description": "Restaurant operations platform with QR table ordering, POS, kitchen display system, inventory management, reporting, staff access, and multi-branch management.",
        "offers": {
          "@type": "Offer",
          "price": "0",
          "priceCurrency": "USD",
          "description": "Free plan available. No credit card required."
        },
        "featureList": [
          "QR table ordering without app download",
          "Point of sale system",
          "Kitchen display system",
          "Real-time inventory tracking with recipe deduction",
          "Multi-branch management under one login",
          "Sales reports and analytics",
          "Staff and roles management",
          "Guest feedback collection",
          "Purchase order and supplier tracking",
          "Waste logging with cost impact reporting"
        ]
      },
      {
        "@type": "FAQPage",
        "mainEntity": [
          {
            "@type": "Question",
            "name": "What is DigiDining?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "DigiDining is an all-in-one restaurant management platform that combines QR table ordering, a point of sale system, kitchen display system, inventory management, and multi-branch analytics in a single cloud-based solution. Restaurants can be set up and accepting orders in under 30 minutes."
            }
          },
          {
            "@type": "Question",
            "name": "How does QR ordering work with DigiDining?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Guests scan a unique QR code placed at their table using any smartphone camera — no app download is ever required. They browse the restaurant's digital menu, add items to their cart, choose a payment method, and place the order. The order appears instantly on the kitchen display system and the POS."
            }
          },
          {
            "@type": "Question",
            "name": "Does DigiDining support multiple restaurant branches?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Yes. DigiDining is built for multi-location restaurants. Owners get a roll-up view of revenue, orders, and staff across all branches from a single login. Managers are scoped to their assigned location. You can switch between branches in one click without signing out."
            }
          },
          {
            "@type": "Question",
            "name": "How long does it take to set up DigiDining?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Most restaurants are live in under 30 minutes. You add your menu categories, items, and prices, generate QR codes for each table, and start receiving orders immediately. No IT department, no lengthy onboarding, and no integrations required to get started."
            }
          },
          {
            "@type": "Question",
            "name": "Is there a free plan for DigiDining?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Yes. DigiDining offers a free plan with no credit card required. You can start taking orders and managing your restaurant at no cost. Paid plans unlock additional branches, higher order volumes, advanced reporting, and priority support."
            }
          },
          {
            "@type": "Question",
            "name": "Does DigiDining automatically track inventory?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Yes. DigiDining deducts ingredients from your inventory automatically when the kitchen accepts an order, based on the recipe you define per menu item. It also supports lot tracking, purchase orders, supplier management, waste logging with cost reporting, and low-stock alerts — all scoped per branch."
            }
          },
          {
            "@type": "Question",
            "name": "Do restaurant guests need to download an app to use QR ordering?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "No. Guests scan the table QR code with their phone's built-in camera and the menu opens instantly in the browser. There is no app to download and no account required for the guest."
            }
          },
          {
            "@type": "Question",
            "name": "Does DigiDining support offline mode?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "DigiDining offers beta offline mode for staff POS workflows: when the connection drops, you can keep taking many actions locally; changes are queued and synced when the network returns. Because this is beta, you may still encounter errors or incomplete behavior while we improve reliability—we recommend retrying after you are back online and sharing feedback with our team."
            }
          }
        ]
      }
    ]
  })}</script>`}
</svelte:head>

<svelte:window bind:scrollY={y} />

{#if $storefrontData}
  <StorefrontPage data={$storefrontData} />
{:else}

<div class="lp">
  <div class="lp-bg" aria-hidden="true"></div>
  <header class="lp-nav" class:lp-nav--scrolled={isScrolled}>
    <div class="lp-nav__inner">
      <a href="/" class="lp-logo" aria-label="DigiDining home">
        <AppBrandLogo variant="horizontal" class="lp-logo__img" alt="DigiDining" />
        <span class="lp-beta-badge">Beta</span>
      </a>

      <nav class="lp-links" aria-label="Main navigation">
        <a href="#workflow" on:click|preventDefault={() => scrollTo('#workflow')}>Workflow</a>
        <a href="#pos" on:click|preventDefault={() => scrollTo('#pos')}>POS + KDS</a>
        <a href="#inventory" on:click|preventDefault={() => scrollTo('#inventory')}>Inventory</a>
        <a href="#menu-intel" on:click|preventDefault={() => scrollTo('#menu-intel')}>Reports</a>
        <a href="#branches" on:click|preventDefault={() => scrollTo('#branches')}>Branches</a>
        <a href="#offline" on:click|preventDefault={() => scrollTo('#offline')}>Offline</a>
        <a href="#how-it-works" on:click|preventDefault={() => scrollTo('#how-it-works')}>How it works</a>
        <a href="#faq" on:click|preventDefault={() => scrollTo('#faq')}>FAQ</a>
      </nav>

      <div class="lp-nav__cta">
        <button type="button" class="lp-btn lp-btn--ghost" on:click={() => goto('/login')}>Log In</button>
        <button type="button" class="lp-btn lp-btn--primary" on:click={() => goto('/register')}>Register now</button>
      </div>

      <button
        type="button"
        class="lp-hamburger"
        aria-label="Toggle menu"
        aria-expanded={mobileMenuOpen}
        on:click={() => (mobileMenuOpen = !mobileMenuOpen)}
      >
        <span class="lp-hamburger__line" class:lp-hamburger__line--open={mobileMenuOpen}></span>
      </button>
    </div>

    {#if mobileMenuOpen}
      <div class="lp-mobile-menu" transition:fly={{ y: -10, duration: 200 }}>
        <a href="#workflow" on:click|preventDefault={() => scrollTo('#workflow')}>Workflow</a>
        <a href="#pos" on:click|preventDefault={() => scrollTo('#pos')}>POS + KDS</a>
        <a href="#inventory" on:click|preventDefault={() => scrollTo('#inventory')}>Inventory</a>
        <a href="#menu-intel" on:click|preventDefault={() => scrollTo('#menu-intel')}>Reports</a>
        <a href="#branches" on:click|preventDefault={() => scrollTo('#branches')}>Branches</a>
        <a href="#offline" on:click|preventDefault={() => scrollTo('#offline')}>Offline</a>
        <a href="#how-it-works" on:click|preventDefault={() => scrollTo('#how-it-works')}>How it works</a>
        <a href="#faq" on:click|preventDefault={() => scrollTo('#faq')}>FAQ</a>
        <div class="lp-mobile-menu__btns">
          <button type="button" class="lp-btn lp-btn--ghost lp-btn--full" on:click={() => goto('/login')}>Log In</button>
          <button type="button" class="lp-btn lp-btn--primary lp-btn--full" on:click={() => goto('/register')}>Register now</button>
        </div>
      </div>
    {/if}
  </header>

  <!-- HERO -->
  <section class="lp-hero">
    {#if visible}
      <div class="lp-hero__content" in:fly={{ y: 40, duration: 900, easing: quintOut }}>
        <div class="lp-hero__badge">Restaurant operations platform</div>
        <h1 class="lp-hero__title">
          One system for QR orders, POS, kitchen, stock, and reports.
        </h1>
        <p class="lp-hero__sub">
          DigiDining helps restaurants run the full service flow in one workspace: guests order by QR, staff manage POS and KDS, inventory updates from recipes, and owners review branch performance.
        </p>
        <div class="lp-hero__proof" aria-label="DigiDining covers the restaurant service workflow">
          <span>Guest QR menu</span>
          <span>POS + kitchen display</span>
          <span>Recipe inventory</span>
          <span>Branch reports</span>
        </div>
        <div class="lp-hero__btns">
          <button type="button" class="lp-btn lp-btn--primary lp-btn--lg" on:click={() => goto('/register')}>
            Join the Beta
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7" /></svg>
          </button>
          <button type="button" class="lp-btn lp-btn--outline lp-btn--lg" on:click={() => scrollTo('#how-it-works')}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3" /></svg>
            See how it works
          </button>
        </div>
        <div class="lp-hero__stats">
          <div class="lp-hero__stat">
            <span class="lp-hero__stat-val">{heroStatRestaurants}</span>
            <span class="lp-hero__stat-label">Restaurants</span>
          </div>
          <div class="lp-hero__stat-divider"></div>
          <div class="lp-hero__stat">
            <span class="lp-hero__stat-val">{heroStatOrders}</span>
            <span class="lp-hero__stat-label">Orders processed</span>
          </div>
          <div class="lp-hero__stat-divider"></div>
          <div class="lp-hero__stat">
            <span class="lp-hero__stat-val">{heroStatRating}</span>
            <span class="lp-hero__stat-label">Avg. rating</span>
          </div>
        </div>
        <p class="lp-hero__trust">Built for dine-in teams, QR guests, managers, and multi-branch owners.</p>
      </div>

      <div class="lp-hero__visual" in:fly={{ y: 50, duration: 1000, delay: 200, easing: quintOut }}>
        <div class="lp-hero-stack">
          <div class="lp-hero-dashboard__top">
            <div>
              <span class="lp-pillar__live"><span class="lp-pillar__live-dot"></span> Live restaurant workspace</span>
              <h2>DigiDining Control Center</h2>
            </div>
            <span class="lp-hero-dashboard__branch">Casa Verde · Main Branch</span>
          </div>

          <div class="lp-hero-dashboard__flow" aria-label="How DigiDining connects restaurant operations">
            <span>QR order</span>
            <span>POS</span>
            <span>KDS</span>
            <span>Inventory</span>
            <span>Reports</span>
          </div>

          <div class="lp-hero-dashboard__body">
            <div class="lp-hcard lp-hcard--pos lp-hcard--front lp-pillar--rise" style="--rise-delay: 0.1s">
              <div class="lp-hcard__topbar">
                <div class="lp-hcard__dots">
                  <span class="lp-dot lp-dot--red"></span>
                  <span class="lp-dot lp-dot--yellow"></span>
                  <span class="lp-dot lp-dot--green"></span>
                </div>
                <span class="lp-hcard__topbar-title">Point of Sale · Table 04</span>
                <span class="lp-pillar__live"><span class="lp-pillar__live-dot"></span> Live</span>
              </div>
              <div class="lp-hcard__pos-cats">
                <span class="lp-hcard__cat lp-hcard__cat--on">Mains</span>
                <span class="lp-hcard__cat">Sides</span>
                <span class="lp-hcard__cat">Bar</span>
              </div>
              <div class="lp-hcard__pos-grid">
                <div class="lp-hcard__pos-item">
                  <div class="lp-hcard__pos-img lp-hcard__pos-img--1"></div>
                  <span class="lp-hcard__pos-name">Wagyu Burger</span>
                  <span class="lp-hcard__pos-price">$24.90</span>
                </div>
                <div class="lp-hcard__pos-item">
                  <div class="lp-hcard__pos-img lp-hcard__pos-img--2"></div>
                  <span class="lp-hcard__pos-name">Grilled Salmon</span>
                  <span class="lp-hcard__pos-price">$28.00</span>
                </div>
                <div class="lp-hcard__pos-item lp-hcard__pos-item--active">
                  <div class="lp-hcard__pos-img lp-hcard__pos-img--3"></div>
                  <span class="lp-hcard__pos-name">Pad Thai</span>
                  <span class="lp-hcard__pos-price">$18.50</span>
                </div>
                <div class="lp-hcard__pos-item">
                  <div class="lp-hcard__pos-img lp-hcard__pos-img--4"></div>
                  <span class="lp-hcard__pos-name">Margherita</span>
                  <span class="lp-hcard__pos-price">$16.00</span>
                </div>
              </div>
              <div class="lp-hcard__pos-ticket">
                <div class="lp-hcard__ticket-row"><span>2× Wagyu Burger</span><span>$49.80</span></div>
                <div class="lp-hcard__ticket-row"><span>1× Pad Thai</span><span>$18.50</span></div>
                <div class="lp-hcard__ticket-total"><span>Send to kitchen</span><span>$68.30</span></div>
              </div>
            </div>

            <div class="lp-hero-dashboard__side">
              <div class="lp-hcard lp-hcard--inv lp-hcard--back-left lp-pillar--rise" style="--rise-delay: 0.25s">
                <div class="lp-hcard__header">
                  <span class="lp-hcard__badge lp-hcard__badge--inv">
                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                    Inventory
                  </span>
                  <span class="lp-hcard__status lp-hcard__status--ok">Recipe linked</span>
                </div>
                <div class="lp-hcard__inv-rows">
                  <div class="lp-hcard__inv-row">
                    <span>Beef Patty</span><span class="lp-hcard__qty">48 kg</span>
                  </div>
                  <div class="lp-hcard__inv-row">
                    <span>Brioche Bun</span><span class="lp-hcard__qty">120</span>
                  </div>
                  <div class="lp-hcard__inv-row lp-hcard__inv-row--low">
                    <span>Truffle Oil</span><span class="lp-hcard__qty-low">2 left</span>
                  </div>
                </div>
              </div>

              <div class="lp-hcard lp-hcard--analytics lp-hcard--back-right lp-pillar--rise" style="--rise-delay: 0.35s">
                <div class="lp-hcard__header">
                  <span class="lp-hcard__badge lp-hcard__badge--analytics">
                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                    Branch report
                  </span>
                </div>
                <div class="lp-hcard__metric">$4,280</div>
                <div class="lp-hcard__metric-sub">Today · 186 orders</div>
                <div class="lp-hcard__sparkline" aria-hidden="true">
                  {#each [30, 55, 40, 70, 50, 85, 65, 90, 75, 100] as h, i}
                    <div class="lp-hcard__spark-bar" style="height: {h}%; animation-delay: {i * 80}ms"></div>
                  {/each}
                </div>
              </div>
            </div>
          </div>

          <p class="lp-hero__visual-caption">
            One connected screen for guest orders, counter service, kitchen prep, inventory, and branch performance.
          </p>
        </div>
      </div>
    {/if}
    <div class="lp-hero__glow"></div>
  </section>

  <!-- WORKFLOW -->
  <section id="workflow" class="lp-section lp-workflow-section">
    <div class="lp-section__header reveal">
      <span class="lp-kicker">Connected workflow</span>
      <h2 class="lp-h2">A restaurant operating loop your team can understand fast.</h2>
      <p class="lp-section__sub">
        Every module supports the same flow: guests order, staff prepare, stock updates, and owners review branch performance without stitching tools together.
      </p>
    </div>

    <div class="lp-flow-grid reveal">
      <article class="lp-flow-card">
        <div class="lp-flow-card__step">01</div>
        <h3>Guests scan and order</h3>
        <p>QR menus open in the browser, so customers can browse, customize, and send orders without downloading an app.</p>
        <div class="lp-flow-card__mini lp-flow-card__mini--qr" aria-hidden="true">
          <span></span><span></span><span></span><span></span><span></span><span></span>
        </div>
      </article>

      <article class="lp-flow-card">
        <div class="lp-flow-card__step">02</div>
        <h3>POS and KDS stay in sync</h3>
        <p>Counter staff see the ticket, kitchen screens receive it, and service teams can follow order status in one place.</p>
        <div class="lp-flow-card__mini" aria-hidden="true">
          <div class="lp-flow-ticket"><strong>T4</strong><span>2 items</span><em>Preparing</em></div>
        </div>
      </article>

      <article class="lp-flow-card">
        <div class="lp-flow-card__step">03</div>
        <h3>Inventory moves with recipes</h3>
        <p>Ingredient levels, lots, purchase orders, suppliers, and waste logs stay tied to actual restaurant activity.</p>
        <div class="lp-flow-card__mini" aria-hidden="true">
          <div class="lp-flow-stock"><span style="width: 86%"></span></div>
          <div class="lp-flow-stock lp-flow-stock--warn"><span style="width: 24%"></span></div>
        </div>
      </article>

      <article class="lp-flow-card">
        <div class="lp-flow-card__step">04</div>
        <h3>Owners compare every branch</h3>
        <p>Branch dashboards, sales reports, menu performance, staff roles, and audit history give leaders a clearer view.</p>
        <div class="lp-flow-card__mini lp-flow-card__mini--bars" aria-hidden="true">
          <span style="height: 42%"></span><span style="height: 68%"></span><span style="height: 88%"></span>
        </div>
      </article>
    </div>
  </section>

  <!-- POS -->
  <section id="pos" class="lp-section lp-section--product">
    <div class="lp-product reveal">
      <div class="lp-product__demo">
        <div class="lp-pos-demo">
          <div class="lp-pos-demo__bar">
            <div class="lp-pos-demo__bar-left">
              <div class="lp-pos-demo__dots-row">
                <span class="lp-dot lp-dot--red"></span>
                <span class="lp-dot lp-dot--yellow"></span>
                <span class="lp-dot lp-dot--green"></span>
              </div>
              <span class="lp-pos-demo__title">Point of Sale</span>
              <span class="lp-pos-demo__branch">Casa Verde · Table 04 · Dine-in</span>
            </div>
            <div class="lp-pos-demo__bar-right">
              <span class="lp-pos-demo__sync"><span class="lp-pillar__live-dot" style="display:inline-block;margin-right:5px"></span>Live</span>
              <span class="lp-pos-demo__time">2:42 PM</span>
            </div>
          </div>
          <div class="lp-pos-demo__body">
            <div class="lp-pos-demo__rail" aria-hidden="true">
              <span class="lp-pos-demo__rail-i lp-pos-demo__rail-i--on" title="POS">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
              </span>
              <span class="lp-pos-demo__rail-i" title="Orders">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg>
              </span>
              <span class="lp-pos-demo__rail-i" title="Tables">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9h18M3 15h18M9 3v18M15 3v18"/></svg>
              </span>
              <span class="lp-pos-demo__rail-i" title="Settings">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/><path d="M4.93 4.93a10 10 0 0 0 0 14.14"/></svg>
              </span>
            </div>
            <div class="lp-pos-demo__main">
              <div class="lp-pos-demo__tabs">
                {#each Object.keys(posCatalog) as cat}
                  <button
                    type="button"
                    class="lp-pos-demo__tab"
                    class:lp-pos-demo__tab--active={posCategory === cat}
                    on:click={() => (posCategory = cat)}
                  >{cat}</button>
                {/each}
              </div>
              <div class="lp-pos-demo__grid">
                {#each posCatalog[posCategory] as item}
                  {@const inOrder = posLine.find(l => l.name === item.name)}
                  <button type="button" class="lp-pos-demo__item" class:lp-pos-demo__item--inorder={!!inOrder} on:click={() => posAddItem(item)}>
                    <div class="lp-pos-demo__item-icon lp-pos-demo__item-icon--{item.name.split(' ')[0].toLowerCase()}">
                      {#if item.name === 'Wagyu Burger' || item.name === 'Margherita'}
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M3 11h18M3 11C3 7.134 7.03 4 12 4s9 3.134 9 7"/><rect x="3" y="11" width="18" height="3" rx="1"/><path d="M5 14v2a7 7 0 0 0 14 0v-2"/></svg>
                      {:else if item.name === 'Grilled Salmon'}
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M20 10c-2-4-8-8-16-2 0 0 2 2 4 2s2-2 6-2 6 4 6 4-2 2-4 2-4-2-6-2-4 2-4 2c8 6 14 2 18-4z"/><path d="M2 8s4 4 4 6-2 4-2 4"/></svg>
                      {:else if item.name === 'Pad Thai'}
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M12 2C6 2 2 6 2 10h20c0-4-4-8-10-8z"/><path d="M2 10v2a10 10 0 0 0 20 0v-2H2z"/><path d="M8 10v4M12 10v6M16 10v4"/></svg>
                      {:else if item.name === 'Truffle Fries'}
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="6" y="8" width="3" height="12" rx="1.5"/><rect x="10.5" y="5" width="3" height="15" rx="1.5"/><rect x="15" y="8" width="3" height="12" rx="1.5"/><path d="M4 20h16"/></svg>
                      {:else if item.name === 'Caesar Salad'}
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M12 2C8 2 4 5 4 9c0 3 2 5 4 6v4a2 2 0 0 0 4 0v-4c2-1 4-3 4-6 0-4-4-7-4-7z"/><path d="M8 11c1 1 6 1 8 0"/></svg>
                      {:else if item.name === 'Matcha Latte'}
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M17 8h1a4 4 0 0 1 0 8h-1"/><path d="M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4z"/><path d="M6 2v2M10 2v2M14 2v2"/></svg>
                      {:else}
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M17 8h1a4 4 0 0 1 0 8h-1"/><path d="M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4z"/><path d="M6 2v2M10 2v2M14 2v2"/></svg>
                      {/if}
                    </div>
                    <span class="lp-pos-demo__item-name">{item.name}</span>
                    <div class="lp-pos-demo__item-footer">
                      <span class="lp-pos-demo__item-price">{item.price}</span>
                      {#if inOrder}
                        <span class="lp-pos-demo__item-badge">{inOrder.qty}</span>
                      {:else}
                        <span class="lp-pos-demo__item-add">
                          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M12 5v14M5 12h14"/></svg>
                        </span>
                      {/if}
                    </div>
                  </button>
                {/each}
              </div>
              <div class="lp-pos-demo__ticket">
                <div class="lp-pos-demo__ticket-head">
                  <span>Current order</span>
                  {#if posLine.length > 0}
                    <span class="lp-pos-demo__ticket-count">{posLine.length} item{posLine.length > 1 ? 's' : ''}</span>
                  {/if}
                </div>
                {#if posKitchenSent}
                  <div class="lp-pos-demo__sent" in:fly={{ y: -8, duration: 300 }}>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    Sent to kitchen!
                  </div>
                {:else if posLine.length === 0}
                  <p class="lp-pos-demo__empty">Tap items above to build an order.</p>
                {:else}
                  <ul class="lp-pos-demo__lines">
                    {#each posLine as line (line.name)}
                      <li class="lp-pos-demo__line-row" animate:flip={{ duration: 280 }} in:fly={{ x: -12, duration: 220 }}>
                        <span class="lp-pos-demo__line-name">{line.name}</span>
                        <div class="lp-pos-demo__qty-ctrl">
                          <button type="button" class="lp-pos-demo__qty-btn" aria-label="Decrease quantity" on:click={() => posDecItem(line.name)}>
                            <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M5 12h14"/></svg>
                          </button>
                          <span class="lp-pos-demo__qty-val">{line.qty}</span>
                          <button type="button" class="lp-pos-demo__qty-btn" aria-label="Increase quantity" on:click={() => posAddItem(line)}>
                            <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M12 5v14M5 12h14"/></svg>
                          </button>
                        </div>
                        <span class="lp-pos-demo__line-price">{(() => { const n = parseFloat(line.price.replace('$','')); return isNaN(n) ? line.price : '$' + (n * line.qty).toFixed(2); })()}</span>
                      </li>
                    {/each}
                  </ul>
                  <div class="lp-pos-demo__total">
                    <span>Total</span>
                    <span>{posLine.reduce((s, l) => {
                      const n = parseFloat(l.price.replace('$',''));
                      return isNaN(n) ? s : s + n * l.qty;
                    }, 0).toFixed(2).replace(/^/, '$')}</span>
                  </div>
                {/if}
                <button type="button" class="lp-pos-demo__send" class:lp-pos-demo__send--sent={posKitchenSent} on:click={sendToKitchen}>
                  {#if posKitchenSent}
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    Done!
                  {:else}
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2L11 13M22 2L15 22l-4-9-9-4 19-7z"/></svg>
                    Send to kitchen
                  {/if}
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div class="lp-product__copy">
        <span class="lp-kicker">Point of sale</span>
        <h2 class="lp-h2">Orders move from table to counter to kitchen.</h2>
        <p class="lp-product__lead">
          The POS view keeps categories, line items, order totals, and kitchen handoff together so service staff always know what happens next.
        </p>
        <ul class="lp-product__bullets lp-product__bullets--check">
          <li>Switch categories without losing the active order</li>
          <li>Adjust quantities and modifiers before you fire</li>
          <li>One tap sends the ticket to the kitchen display system</li>
          <li>Works on tablet, desktop, and any browser</li>
        </ul>
        <button type="button" class="lp-btn lp-btn--primary lp-btn--lg" style="margin-top:24px" on:click={() => goto('/register')}>
          Join the Beta
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
        </button>
      </div>
    </div>
  </section>

  <!-- INVENTORY -->
  <section id="inventory" class="lp-section lp-section--alt lp-section--product">
    <div class="lp-product lp-product--reverse reveal">
      <div class="lp-product__demo">
        <div class="lp-inv-demo">
          <div class="lp-inv-demo__split">
            <!-- Order trigger card -->
            <div class="lp-inv-demo__pos-snippet">
              <div class="lp-inv-demo__snippet-header">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                <div class="lp-inv-demo__snippet-title">Order fired to kitchen</div>
                <span class="lp-inv-demo__snippet-badge">Live</span>
              </div>
              <p class="lp-inv-demo__snippet-line">2× Wagyu Burger</p>
              <div class="lp-inv-demo__arrow-flow" aria-hidden="true">
                <div class="lp-inv-demo__arrow-line"></div>
                <span class="lp-inv-demo__arrow-label">Recipe deducts automatically</span>
              </div>
            </div>
            <!-- Main panel -->
            <div class="lp-inv-demo__panel">
              <div class="lp-inv-demo__panel-header">
                <span class="lp-inv-demo__panel-title">Inventory · Main Kitchen</span>
              </div>
              <div class="lp-inv-demo__tabs">
                {#each invTabs as t}
                  <button
                    type="button"
                    class="lp-inv-demo__tab"
                    class:lp-inv-demo__tab--active={invTab === t.id}
                    on:click={() => (invTab = t.id)}
                  >{t.label}</button>
                {/each}
              </div>
              {#key invTab}
                <div in:fade={{ duration: 200 }}>
                  {#if invTab === 'catalog'}
                    <div class="lp-inv-demo__stock-list">
                      {#each [
                        { sku: '104', name: 'Beef patty', qty: 46, max: 60, status: 'ok', delta: '↓ −2' },
                        { sku: '221', name: 'Brioche bun', qty: 120, max: 140, status: 'ok', delta: null },
                        { sku: '882', name: 'Truffle oil', qty: 3, max: 20, status: 'low', delta: '↓ −2' },
                        { sku: '445', name: 'Romaine', qty: 18, max: 25, status: 'ok', delta: null },
                      ] as item}
                        <div class="lp-inv-demo__stock-row">
                          <div class="lp-inv-demo__stock-meta">
                            <span class="lp-inv-demo__sku">#{item.sku}</span>
                            <span class="lp-inv-demo__iname">{item.name}</span>
                          </div>
                          <div class="lp-inv-demo__stock-bar-wrap">
                            <div class="lp-inv-demo__stock-bar">
                              <div
                                class="lp-inv-demo__stock-fill"
                                class:lp-inv-demo__stock-fill--low={item.status === 'low'}
                                style="width:{Math.round(item.qty/item.max*100)}%"
                              ></div>
                            </div>
                          </div>
                          <div class="lp-inv-demo__stock-right">
                            <span class="lp-inv-demo__qty" class:lp-inv-demo__qty--low={item.status === 'low'}>{item.qty}</span>
                            {#if item.delta}<span class="lp-inv-demo__arrow">{item.delta}</span>{/if}
                          </div>
                        </div>
                      {/each}
                    </div>
                  {:else if invTab === 'lots'}
                    <div class="lp-inv-demo__placeholder-card">
                      <div class="lp-inv-demo__ph-icon lp-inv-demo__ph-icon--svg">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M20 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                      </div>
                      <div class="lp-inv-demo__ph-title">Lot B-12</div>
                      <div class="lp-inv-demo__ph-sub">Mfg 03/01 · 24 kg on hand · Expires 05/15</div>
                      <div class="lp-inv-demo__ph-badge">2 lots tracked</div>
                    </div>
                  {:else if invTab === 'po'}
                    <div class="lp-inv-demo__placeholder-card">
                      <div class="lp-inv-demo__ph-icon lp-inv-demo__ph-icon--svg">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="1" y="3" width="15" height="13" rx="2"/><path d="M16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                      </div>
                      <div class="lp-inv-demo__ph-title">PO #4401</div>
                      <div class="lp-inv-demo__ph-sub">Supplier FreshMeats · Expected Friday</div>
                      <div class="lp-inv-demo__ph-badge lp-inv-demo__ph-badge--pending">Pending</div>
                    </div>
                  {:else if invTab === 'waste'}
                    <div class="lp-inv-demo__placeholder-card">
                      <div class="lp-inv-demo__ph-icon lp-inv-demo__ph-icon--svg">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                      </div>
                      <div class="lp-inv-demo__ph-title">Waste Log</div>
                      <div class="lp-inv-demo__ph-sub">Prep trim · −0.4 kg · Today 11:32 AM</div>
                      <div class="lp-inv-demo__ph-badge lp-inv-demo__ph-badge--waste">−$2.80 cost</div>
                    </div>
                  {:else if invTab === 'count'}
                    <div class="lp-inv-demo__count-list">
                      {#each [
                        { name: 'Beef patty', system: 46, actual: 44, unit: 'kg' },
                        { name: 'Brioche bun', system: 120, actual: 118, unit: 'pcs' },
                        { name: 'Truffle oil', system: 5, actual: 3, unit: 'btl' },
                        { name: 'Romaine', system: 18, actual: 20, unit: 'pcs' },
                      ] as row}
                        <div class="lp-inv-demo__count-row" class:lp-inv-demo__count-row--diff={row.system !== row.actual}>
                          <span class="lp-inv-demo__count-name">{row.name}</span>
                          <span class="lp-inv-demo__count-sys">{row.system} {row.unit}</span>
                          <span class="lp-inv-demo__count-sep">→</span>
                          <span class="lp-inv-demo__count-actual" class:lp-inv-demo__count-actual--diff={row.system !== row.actual}>{row.actual} {row.unit}</span>
                          {#if row.system !== row.actual}
                            <span class="lp-inv-demo__count-delta">{row.actual > row.system ? '+' : ''}{row.actual - row.system}</span>
                          {:else}
                            <span class="lp-inv-demo__count-ok">
                              <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                            </span>
                          {/if}
                        </div>
                      {/each}
                      <div class="lp-inv-demo__count-footer">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
                        Last count: Today 9:00 AM
                      </div>
                    </div>
                  {:else}
                    <div class="lp-inv-demo__labels-list">
                      {#each [
                        { name: 'Beef patty', lot: 'B-12', exp: '05/15', qty: '24 kg' },
                        { name: 'Truffle oil', lot: 'T-04', exp: '08/20', qty: '6 btl' },
                      ] as lbl}
                        <div class="lp-inv-demo__label-card">
                          <div class="lp-inv-demo__label-top">
                            <span class="lp-inv-demo__label-name">{lbl.name}</span>
                            <span class="lp-inv-demo__label-qty">{lbl.qty}</span>
                          </div>
                          <div class="lp-inv-demo__label-meta">
                            <span class="lp-inv-demo__label-chip">Lot {lbl.lot}</span>
                            <span class="lp-inv-demo__label-chip">Exp {lbl.exp}</span>
                          </div>
                          <div class="lp-inv-demo__label-barcode" aria-hidden="true">
                            {#each Array.from({length: 24}) as _, i}
                              <span class="lp-inv-demo__barcode-line" style="height:{35 + (i%3)*20}%;opacity:{0.5 + (i%2)*0.4}"></span>
                            {/each}
                          </div>
                          <button type="button" class="lp-inv-demo__label-print">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                            Print label
                          </button>
                        </div>
                      {/each}
                    </div>
                  {/if}
                </div>
              {/key}
            </div>
          </div>
        </div>
      </div>
      <div class="lp-product__copy">
        <span class="lp-kicker">Inventory</span>
        <h2 class="lp-h2">Stock changes are visible before they become problems.</h2>
        <p class="lp-product__lead">
          Tie recipes to menu items, see levels by lot, receive purchase orders, and log waste — scoped per branch.
        </p>
        <ul class="lp-product__bullets lp-product__bullets--check">
          <li>Automatic deduction when the kitchen accepts an order</li>
          <li>Low-stock alerts before you run out on the floor</li>
          <li>Purchase orders and supplier tracking in one module</li>
          <li>Full waste log with cost impact reporting</li>
        </ul>
      </div>
    </div>
  </section>

  <!-- MENU INTELLIGENCE -->
  <section id="menu-intel" class="lp-section lp-section--alt lp-section--product">
    <div class="lp-product reveal">
      <div class="lp-product__demo">
        <div class="lp-intel-demo">
          <!-- Tab bar -->
          <div class="lp-intel-demo__tabs">
            <button type="button" class="lp-intel-demo__tab" class:lp-intel-demo__tab--active={intelTab === 'matrix'} on:click={() => (intelTab = 'matrix')}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
              Menu matrix
            </button>
            <button type="button" class="lp-intel-demo__tab" class:lp-intel-demo__tab--active={intelTab === 'sales'} on:click={() => (intelTab = 'sales')}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
              Sales report
            </button>
            <button type="button" class="lp-intel-demo__tab" class:lp-intel-demo__tab--active={intelTab === 'inventory'} on:click={() => (intelTab = 'inventory')}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
              Inventory report
            </button>
          </div>

          <!-- Tab body -->
          {#key intelTab}
            <div class="lp-intel-demo__body" in:fade={{ duration: 200 }}>

              {#if intelTab === 'matrix'}
                <!-- Matrix quadrant -->
                <div class="lp-matrix">
                  <div class="lp-matrix__axes">
                    <span class="lp-matrix__y-label">↑ Margin</span>
                    <span class="lp-matrix__x-label">Popularity →</span>
                  </div>
                  <div class="lp-matrix__grid">
                    <div class="lp-matrix__quad lp-matrix__quad--tl">
                      <span class="lp-matrix__quad-label">
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2M9 9h.01M15 9h.01"/></svg>
                        Puzzle
                      </span>
                    </div>
                    <div class="lp-matrix__quad lp-matrix__quad--tr">
                      <span class="lp-matrix__quad-label lp-matrix__quad-label--star">
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="currentColor" stroke="none"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                        Star
                      </span>
                    </div>
                    <div class="lp-matrix__quad lp-matrix__quad--bl">
                      <span class="lp-matrix__quad-label lp-matrix__quad-label--dog">
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M9 9h.01M15 9h.01M9 15h6"/></svg>
                        Dog
                      </span>
                    </div>
                    <div class="lp-matrix__quad lp-matrix__quad--br">
                      <span class="lp-matrix__quad-label lp-matrix__quad-label--plow">
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 12h6M12 9v6"/></svg>
                        Plowhorse
                      </span>
                    </div>
                    {#each matrixItems as it}
                      <div class="lp-matrix__dot lp-matrix__dot--{it.q}" style="left:{it.pop}%;bottom:{it.margin}%" title="{it.name}">
                        <span class="lp-matrix__dot-tip">{it.name}</span>
                      </div>
                    {/each}
                    <div class="lp-matrix__hline" aria-hidden="true"></div>
                    <div class="lp-matrix__vline" aria-hidden="true"></div>
                  </div>
                </div>
                <!-- Margin analyzer -->
                <div class="lp-margin-panel">
                  <div class="lp-margin-panel__header">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                    Margin Analyzer
                  </div>
                  <div class="lp-margin-panel__items">
                    {#each marginItems as item, i}
                      <button type="button" class="lp-margin-panel__item-btn" class:lp-margin-panel__item-btn--active={marginIdx === i} on:click={() => (marginIdx = i)}>{item.name}</button>
                    {/each}
                  </div>
                  {#if mi}
                    <div class="lp-margin-panel__bars">
                      <div class="lp-margin-panel__bar-row">
                        <span class="lp-margin-panel__bar-label">Cost</span>
                        <div class="lp-margin-panel__bar-track">
                          <div class="lp-margin-panel__bar-fill lp-margin-panel__bar-fill--cost" style="width:{miCostPct}%"></div>
                        </div>
                        <span class="lp-margin-panel__bar-val">${mi.cost.toFixed(2)}</span>
                      </div>
                      <div class="lp-margin-panel__bar-row">
                        <span class="lp-margin-panel__bar-label">Margin</span>
                        <div class="lp-margin-panel__bar-track">
                          <div class="lp-margin-panel__bar-fill lp-margin-panel__bar-fill--margin" style="width:{miMarginPct}%"></div>
                        </div>
                        <span class="lp-margin-panel__bar-val lp-margin-panel__bar-val--accent">{miMarginPct}%</span>
                      </div>
                    </div>
                    <div class="lp-margin-panel__kpis">
                      <div class="lp-margin-panel__kpi">
                        <span class="lp-margin-panel__kpi-label">Selling price</span>
                        <span class="lp-margin-panel__kpi-val">${mi.price.toFixed(2)}</span>
                      </div>
                      <div class="lp-margin-panel__kpi">
                        <span class="lp-margin-panel__kpi-label">Cost / yield</span>
                        <span class="lp-margin-panel__kpi-val">${mi.cost.toFixed(2)}</span>
                      </div>
                      <div class="lp-margin-panel__kpi">
                        <span class="lp-margin-panel__kpi-label">Gross margin</span>
                        <span class="lp-margin-panel__kpi-val lp-margin-panel__kpi-val--accent">{miMarginPct}%</span>
                      </div>
                    </div>
                  {/if}
                </div>

              {:else if intelTab === 'sales'}
                <div class="lp-report-body">
                  <!-- Summary KPIs -->
                  <div class="lp-report-kpis">
                    <div class="lp-report-kpi">
                      <span class="lp-report-kpi__label">Revenue (week)</span>
                      <span class="lp-report-kpi__val">$27,330</span>
                      <span class="lp-report-kpi__trend">↑ 14% vs last week</span>
                    </div>
                    <div class="lp-report-kpi">
                      <span class="lp-report-kpi__label">Orders</span>
                      <span class="lp-report-kpi__val">1,041</span>
                      <span class="lp-report-kpi__trend">↑ 9%</span>
                    </div>
                    <div class="lp-report-kpi">
                      <span class="lp-report-kpi__label">Avg order</span>
                      <span class="lp-report-kpi__val">$26.25</span>
                      <span class="lp-report-kpi__trend">↑ 4%</span>
                    </div>
                  </div>
                  <!-- Daily bar chart -->
                  <div class="lp-report-chart">
                    <div class="lp-report-chart__label">Daily revenue</div>
                    <div class="lp-report-chart__bars">
                      {#each salesData as d, i}
                        <div class="lp-report-chart__col">
                          <span class="lp-report-chart__val">${(d.val/1000).toFixed(1)}k</span>
                          <div class="lp-report-chart__bar" style="height:{Math.round(d.val/salesMax*100)}%;animation-delay:{i*55}ms"></div>
                          <span class="lp-report-chart__day">{d.day}</span>
                        </div>
                      {/each}
                    </div>
                  </div>
                  <!-- Top items -->
                  <div class="lp-report-top">
                    <div class="lp-report-top__head">
                      <span>Top items</span>
                      <span>Revenue</span>
                    </div>
                    {#each topItems as it, i}
                      <div class="lp-report-top__row">
                        <span class="lp-report-top__rank">{i+1}</span>
                        <div class="lp-report-top__info">
                          <span class="lp-report-top__name">{it.name}</span>
                          <div class="lp-report-top__bar-track">
                            <div class="lp-report-top__bar" style="width:{it.pct}%"></div>
                          </div>
                        </div>
                        <span class="lp-report-top__rev">${it.rev}</span>
                      </div>
                    {/each}
                  </div>
                </div>

              {:else}
                <div class="lp-report-body">
                  <!-- Inventory report KPIs -->
                  <div class="lp-report-kpis">
                    <div class="lp-report-kpi">
                      <span class="lp-report-kpi__label">Total COGS</span>
                      <span class="lp-report-kpi__val">$2,680</span>
                      <span class="lp-report-kpi__trend lp-report-kpi__trend--warn">↑ 6% vs target</span>
                    </div>
                    <div class="lp-report-kpi">
                      <span class="lp-report-kpi__label">Waste cost</span>
                      <span class="lp-report-kpi__val">$68</span>
                      <span class="lp-report-kpi__trend lp-report-kpi__trend--warn">↑ $12 this week</span>
                    </div>
                    <div class="lp-report-kpi">
                      <span class="lp-report-kpi__label">Low-stock items</span>
                      <span class="lp-report-kpi__val">3</span>
                      <span class="lp-report-kpi__trend lp-report-kpi__trend--warn">Needs restock</span>
                    </div>
                  </div>
                  <!-- Category cost breakdown -->
                  <div class="lp-report-chart">
                    <div class="lp-report-chart__label">Cost by category (week)</div>
                    <div class="lp-report-chart__bars">
                      {#each invReportRows as r, i}
                        <div class="lp-report-chart__col">
                          <span class="lp-report-chart__val">${(r.cost/1000).toFixed(1)}k</span>
                          <div class="lp-report-chart__bar lp-report-chart__bar--inv" style="height:{Math.round(r.cost/1820*100)}%;animation-delay:{i*80}ms"></div>
                          <span class="lp-report-chart__day">{r.cat}</span>
                        </div>
                      {/each}
                    </div>
                  </div>
                  <!-- Category rows -->
                  <div class="lp-report-top">
                    <div class="lp-report-top__head">
                      <span>Category</span>
                      <span>Waste · Usage%</span>
                    </div>
                    {#each invReportRows as r}
                      <div class="lp-report-top__row">
                        <span class="lp-report-top__rank">
                          <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                        </span>
                        <div class="lp-report-top__info">
                          <span class="lp-report-top__name">{r.cat}</span>
                          <div class="lp-report-top__bar-track">
                            <div class="lp-report-top__bar lp-report-top__bar--inv" style="width:{r.usage}%"></div>
                          </div>
                        </div>
                        <span class="lp-report-top__rev lp-report-top__rev--sub">
                          <span class="lp-report-top__waste">−${r.waste}</span>
                          <span>{r.usage}%</span>
                        </span>
                      </div>
                    {/each}
                  </div>
                </div>
              {/if}

            </div>
          {/key}
        </div>
      </div>

      <div class="lp-product__copy">
        <span class="lp-kicker">Menu intelligence</span>
        <h2 class="lp-h2">Reports explain what is selling and what it costs.</h2>
        <p class="lp-product__lead">
          Know exactly which items make money, which are popular, and which ones are dragging down your margins — all in one view.
        </p>
        <ul class="lp-product__bullets lp-product__bullets--check">
          <li>Menu engineering matrix: Stars, Plowhorses, Puzzles, Dogs</li>
          <li>Margin analyzer with per-item cost and yield breakdown</li>
          <li>Sales reports by category, item, and date range</li>
          <li>Inventory cost reports tied to recipe usage</li>
        </ul>
        <button type="button" class="lp-btn lp-btn--primary lp-btn--lg" style="margin-top:24px" on:click={() => goto('/register')}>
          Join the Beta
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
        </button>
      </div>
    </div>
  </section>

  <!-- MULTI-BRANCH -->
  <section id="branches" class="lp-section lp-section--product">
    <div class="lp-product lp-product--reverse reveal">
      <div class="lp-product__copy">
        <span class="lp-kicker">Multi-branch</span>
        <h2 class="lp-h2">One login for every branch and role.</h2>
        <p class="lp-product__lead">
          Owners get a live eagle-eye view of the whole business — total revenue, orders, and staff across all branches — without juggling tabs or spreadsheets.
        </p>
        <ul class="lp-product__bullets lp-product__bullets--check">
          <li>Roll-up dashboard: see everything at once, drill into any branch</li>
          <li>Per-branch menus, hours, and tax settings</li>
          <li>Staff and roles scoped to where they actually work</li>
          <li>Switch branches in one click — no re-login</li>
        </ul>
      </div>
      <div class="lp-product__demo">
        <div class="lp-branch-demo">
          <!-- Eagle-eye rollup banner -->
          <div class="lp-branch-eagle">
            <div class="lp-branch-eagle__label">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
              Eagle-eye view · All branches
            </div>
            <div class="lp-branch-eagle__kpis">
              <div class="lp-branch-eagle__kpi">
                <span class="lp-branch-eagle__kpi-val">$14,290</span>
                <span class="lp-branch-eagle__kpi-label">Total revenue</span>
                <span class="lp-branch-eagle__kpi-trend">↑ 11%</span>
              </div>
              <div class="lp-branch-eagle__sep"></div>
              <div class="lp-branch-eagle__kpi">
                <span class="lp-branch-eagle__kpi-val">579</span>
                <span class="lp-branch-eagle__kpi-label">Total orders</span>
                <span class="lp-branch-eagle__kpi-trend">↑ 9%</span>
              </div>
              <div class="lp-branch-eagle__sep"></div>
              <div class="lp-branch-eagle__kpi">
                <span class="lp-branch-eagle__kpi-val">26</span>
                <span class="lp-branch-eagle__kpi-label">Staff on shift</span>
                <span class="lp-branch-eagle__kpi-trend">3 branches</span>
              </div>
            </div>
          </div>

          <!-- Branch divider -->
          <div class="lp-branch-demo__divider">
            <span>Per-branch breakdown</span>
          </div>

          <div class="lp-branch-demo__header">
            <div class="lp-branch-demo__live-badge">
              <span class="lp-pillar__live-dot"></span> Live
            </div>
          </div>
          <!-- Branch selector tabs -->
          <div class="lp-branch-demo__pills">
            {#each branchDemo as b}
              <button
                type="button"
                class="lp-branch-demo__pill"
                class:lp-branch-demo__pill--active={branchId === b.id}
                on:click={() => (branchId = b.id)}
              >
                <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                {b.label}
              </button>
            {/each}
          </div>
          <!-- KPI cards -->
          {#each branchDemo as b}
            {#if branchId === b.id}
              <div class="lp-branch-demo__kpis" transition:fly={{ y: 8, duration: 220 }}>
                <div class="lp-branch-demo__kpi">
                  <div class="lp-branch-demo__kpi-icon lp-branch-demo__kpi-icon--sales">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                  </div>
                  <span class="lp-branch-demo__kpi-label">Sales today</span>
                  <span class="lp-branch-demo__kpi-val">{b.sales}</span>
                  <span class="lp-branch-demo__kpi-trend">↑ 12%</span>
                </div>
                <div class="lp-branch-demo__kpi">
                  <div class="lp-branch-demo__kpi-icon lp-branch-demo__kpi-icon--orders">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg>
                  </div>
                  <span class="lp-branch-demo__kpi-label">Orders</span>
                  <span class="lp-branch-demo__kpi-val">{b.orders}</span>
                  <span class="lp-branch-demo__kpi-trend">↑ 8%</span>
                </div>
                <div class="lp-branch-demo__kpi">
                  <div class="lp-branch-demo__kpi-icon lp-branch-demo__kpi-icon--staff">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                  </div>
                  <span class="lp-branch-demo__kpi-label">Staff on shift</span>
                  <span class="lp-branch-demo__kpi-val">{b.staff}</span>
                  <div class="lp-branch-demo__staff-dots">
                    {#each Array(parseInt(b.staff)) as _, i}
                      <span class="lp-branch-demo__staff-dot" style="animation-delay:{i*120}ms"></span>
                    {/each}
                  </div>
                </div>
              </div>
            {/if}
          {/each}
          <!-- Mini bar chart -->
          <div class="lp-branch-demo__chart">
            <div class="lp-branch-demo__chart-label">Weekly revenue — all branches</div>
            <div class="lp-branch-demo__chart-bars">
              {#each [45, 62, 38, 75, 58, 90, 82] as h, i}
                <div class="lp-branch-demo__chart-col">
                  <div class="lp-branch-demo__chart-bar" style="height:{h}%;animation-delay:{i*60}ms"></div>
                  <span class="lp-branch-demo__chart-day">{['M','T','W','T','F','S','S'][i]}</span>
                </div>
              {/each}
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- OFFLINE MODE -->
  <section id="offline" class="lp-section lp-section--alt lp-section--product">
    <div class="lp-product reveal">
      <div class="lp-product__demo">
        <div class="lp-offline-demo" aria-hidden="true">
          <div class="lp-offline-demo__bar">
            <div class="lp-offline-demo__bar-left">
              <span class="lp-offline-demo__wifi" title="Disconnected">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
              </span>
              <span class="lp-offline-demo__title">Branch POS</span>
            </div>
            <div class="lp-offline-demo__bar-right">
              <span class="lp-offline-demo__beta">Beta</span>
              <span class="lp-offline-demo__pill">Offline</span>
            </div>
          </div>
          <div class="lp-offline-demo__body">
            <p class="lp-offline-demo__line">Working locally — changes will sync when you reconnect.</p>
            <div class="lp-offline-demo__stats">
              <div class="lp-offline-demo__stat">
                <span class="lp-offline-demo__stat-val">3</span>
                <span class="lp-offline-demo__stat-label">Queued</span>
              </div>
              <div class="lp-offline-demo__stat">
                <span class="lp-offline-demo__stat-val">Live</span>
                <span class="lp-offline-demo__stat-label">Last menu</span>
              </div>
            </div>
            <ul class="lp-offline-demo__queue" aria-label="Example queued actions">
              <li><span class="lp-offline-demo__dot"></span> New order · Table 4</li>
              <li><span class="lp-offline-demo__dot"></span> Payment · $42.80</li>
              <li><span class="lp-offline-demo__dot"></span> Stock adjustment</li>
            </ul>
            <div class="lp-offline-demo__foot">
              <span class="lp-offline-demo__sync">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
                Auto sync when online
              </span>
            </div>
          </div>
        </div>
      </div>
      <div class="lp-product__copy">
        <span class="lp-kicker">Offline mode</span>
        <h2 class="lp-h2">Keep the shift moving when the internet drops.</h2>
        <p class="lp-product__lead">
          DigiDining queues staff-side work on the device when the connection fades—so a shaky Wi‑Fi day does not have to mean re-entering orders from scratch.
        </p>
        <ul class="lp-product__bullets lp-product__bullets--check">
          <li>Continue many POS workflows with cached menu and branch context</li>
          <li>Local outbox holds orders and changes until the network returns</li>
          <li>Automatic sync and conflict handling when you are back online</li>
          <li>Designed for tablets and installs that support offline (including packaged apps)</li>
        </ul>
        <p class="lp-offline-beta-note">
          Offline mode is in <strong>beta</strong>: you may still hit errors or edge cases while we harden the experience. If something fails, try again once you are online or refresh after reconnecting, and tell us what happened so we can improve it.
        </p>
        <button type="button" class="lp-btn lp-btn--primary lp-btn--lg" style="margin-top:20px" on:click={() => goto('/register')}>
          Join the Beta
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
        </button>
      </div>
    </div>
  </section>

  <!-- QR ORDERING -->
  <section id="qr-ordering" class="lp-section lp-section--alt lp-section--product">
    <div class="lp-qr-story reveal">
      <div class="lp-qr-story__demo">
        <!-- Step labels -->
        <div class="lp-qr-story__steps" role="tablist" aria-label="Guest journey steps">
          {#each qrSteps as s, i}
            <button
              type="button"
              class="lp-qr-story__step"
              class:lp-qr-story__step--active={qrStep === i}
              aria-pressed={qrStep === i}
              on:click={() => { qrStep = i; stopQrAuto(); startQrAuto(); }}
            >
              <span class="lp-qr-story__step-num">{i + 1}</span>
              <span class="lp-qr-story__step-label">{s.label}</span>
            </button>
          {/each}
        </div>
        <div class="lp-qr-story__phone">
          <div class="mockup-phone__notch lp-qr-story__notch"></div>
          <div class="lp-qr-story__screen">
            {#key qrStep}
              <div class="lp-qr-sc-wrap" in:fade={{ duration: 220, delay: 40 }} out:fade={{ duration: 140 }}>
                {#if qrStep === 0}
                  <div class="lp-qr-sc lp-qr-sc--scan">
                    <div class="lp-qr-sc__cam">
                      <div class="lp-qr-sc__cam-corner lp-qr-sc__cam-corner--tl"></div>
                      <div class="lp-qr-sc__cam-corner lp-qr-sc__cam-corner--tr"></div>
                      <div class="lp-qr-sc__cam-corner lp-qr-sc__cam-corner--bl"></div>
                      <div class="lp-qr-sc__cam-corner lp-qr-sc__cam-corner--br"></div>
                      <div class="lp-qr-sc__scan-beam"></div>
                    </div>
                    <p class="lp-qr-sc__title">Point at table QR</p>
                    <p class="lp-qr-sc__sub">Opens menu instantly — no app.</p>
                  </div>
                {:else if qrStep === 1}
                  <div class="lp-qr-sc">
                    <div class="lp-qr-sc__hero-img"></div>
                    <p class="lp-qr-sc__menu-title">Casa Verde</p>
                    <p class="lp-qr-sc__table">Table 7 · Session active</p>
                    <div class="lp-qr-sc__menu-item">
                      <div class="lp-qr-sc__menu-thumb lp-qr-sc__menu-thumb--1"></div>
                      <div class="lp-qr-sc__menu-info"><span>Wagyu Burger</span><span class="lp-qr-sc__price">$24.90</span></div>
                    </div>
                    <div class="lp-qr-sc__menu-item">
                      <div class="lp-qr-sc__menu-thumb lp-qr-sc__menu-thumb--2"></div>
                      <div class="lp-qr-sc__menu-info"><span>Matcha Latte</span><span class="lp-qr-sc__price">$6.50</span></div>
                    </div>
                    <div class="lp-qr-sc__cart">
                      <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
                      Cart · 2 items · $31.40
                    </div>
                  </div>
                {:else if qrStep === 2}
                  <div class="lp-qr-sc">
                    <p class="lp-qr-sc__checkout-title">Checkout</p>
                    <div class="lp-qr-sc__pay-methods">
                      <div class="lp-qr-sc__pay-method lp-qr-sc__pay-method--on">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2"/><path d="M1 10h22"/></svg>
                        Card
                      </div>
                      <div class="lp-qr-sc__pay-method">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><path d="M12 18h.01"/></svg>
                        GCash
                      </div>
                      <div class="lp-qr-sc__pay-method">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                        Cash
                      </div>
                    </div>
                    <div class="lp-qr-sc__total-row"><span>Total</span><span>$31.40</span></div>
                    <button type="button" class="lp-qr-sc__paybtn">
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 2L11 13M22 2L15 22l-4-9-9-4 19-7z"/></svg>
                      Place order
                    </button>
                  </div>
                {:else if qrStep === 3}
                  <div class="lp-qr-sc">
                    <div class="lp-qr-sc__status-icon lp-qr-sc__status-icon--svg">
                      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2a7 7 0 0 1 7 7c0 5.25-7 13-7 13S5 14.25 5 9a7 7 0 0 1 7-7z"/><circle cx="12" cy="9" r="2.5"/><path d="M8 21h8"/><path d="M2 21h20"/></svg>
                    </div>
                    <p class="lp-qr-sc__status-title">Order #1042</p>
                    <p class="lp-qr-sc__status-sub">Kitchen is preparing your meal</p>
                    <ul class="lp-qr-sc__timeline">
                      <li class="lp-qr-sc__done">
                        <span class="lp-qr-sc__tl-dot lp-qr-sc__tl-dot--done"></span>
                        Received
                      </li>
                      <li class="lp-qr-sc__done">
                        <span class="lp-qr-sc__tl-dot lp-qr-sc__tl-dot--done"></span>
                        Preparing
                      </li>
                      <li>
                        <span class="lp-qr-sc__tl-dot lp-qr-sc__tl-dot--active"></span>
                        <span class="lp-qr-sc__pulse">Ready soon…</span>
                      </li>
                    </ul>
                  </div>
                {:else}
                  <div class="lp-qr-sc lp-qr-sc--waiter">
                    <div class="lp-qr-sc__waiter-icon lp-qr-sc__waiter-icon--svg">
                      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/><path d="M12 2v1"/></svg>
                    </div>
                    <p class="lp-qr-sc__waiter-title">Need assistance?</p>
                    <button type="button" class="lp-qr-sc__waiter-btn">Call waiter</button>
                    <p class="lp-qr-sc__waiter-sub">Notifies floor staff at this table.</p>
                  </div>
                {/if}
              </div>
            {/key}
          </div>
        </div>
        <!-- Progress bar -->
        <div class="lp-qr-story__progress">
          <div class="lp-qr-story__progress-fill" style="width:{((qrStep+1)/qrSteps.length)*100}%"></div>
        </div>
      </div>
      <div class="lp-qr-story__copy">
        <span class="lp-kicker">QR ordering</span>
        <h2 class="lp-h2">Guests order from their phone, staff see it instantly.</h2>
        <p class="lp-product__lead">
          A signed table session helps keep orders tied to the right table while guests browse, place orders, call staff, and follow status in real time.
        </p>
        <ul class="lp-product__bullets lp-product__bullets--check">
          <li>Mobile-first menu that loads fast on real networks</li>
          <li>Live status on the confirmation screen — no refresh</li>
          <li>Optional call-for-service without waving anyone down</li>
          <li>One-tap feedback form after the meal</li>
        </ul>
        <button type="button" class="lp-btn lp-btn--primary lp-btn--lg" on:click={() => goto('/register')}>
          Join the Beta
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
        </button>
      </div>
    </div>
  </section>

  <!-- FEATURES BENTO (moved here, after QR ordering) -->
  <section class="lp-section lp-bento-section">
    <div class="lp-section__header reveal">
      <span class="lp-kicker">Everything included</span>
      <h2 class="lp-h2">The supporting tools behind a smoother service.</h2>
      <p class="lp-section__sub">KDS, staff roles, reports, feedback, public storefront pages, and audit trails work around the same branch and menu data.</p>
    </div>
    <div class="lp-bento">
      <div class="lp-bento-card lp-bento-card--wide reveal">
        <div class="lp-bento-card__icon lp-bento-card__icon--kds">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
        </div>
        <h3>Kitchen Display System</h3>
        <p>Orders show up the instant they're placed. Color-coded priority. Ticket timers. No printer paper.</p>
        <div class="lp-bento-card__kds-demo" aria-hidden="true">
          <div class="lp-bento-kds-ticket lp-bento-kds-ticket--1">
            <span class="lp-bento-kds-table">T4</span>
            <span>Wagyu Burger</span>
            <span>Pad Thai</span>
            <div class="lp-bento-kds-timer">4:12</div>
          </div>
          <div class="lp-bento-kds-ticket lp-bento-kds-ticket--2">
            <span class="lp-bento-kds-table">T7</span>
            <span>Salmon</span>
            <div class="lp-bento-kds-timer lp-bento-kds-timer--urgent">8:45</div>
          </div>
          <div class="lp-bento-kds-ticket lp-bento-kds-ticket--3">
            <span class="lp-bento-kds-table">T2</span>
            <span>Margherita</span>
            <span>Truffle Fries</span>
            <div class="lp-bento-kds-timer">1:30</div>
          </div>
        </div>
      </div>
      <div class="lp-bento-card reveal" style="--delay:80ms">
        <div class="lp-bento-card__icon lp-bento-card__icon--staff">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        </div>
        <h3>Staff & Roles</h3>
        <p>Assign granular permissions per branch. Cashier, manager, or owner — each sees what they need.</p>
      </div>
      <div class="lp-bento-card reveal" style="--delay:120ms">
        <div class="lp-bento-card__icon lp-bento-card__icon--reports">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
        </div>
        <h3>Sales Reports</h3>
        <p>Daily, weekly, and monthly breakdowns by branch, item, or category. Export to CSV anytime.</p>
      </div>
      <div class="lp-bento-card lp-bento-card--wide reveal" style="--delay:160ms">
        <div class="lp-bento-card__icon lp-bento-card__icon--feedback">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        </div>
        <h3>Guest Feedback</h3>
        <p>Automatic post-meal feedback request via QR session. Read and respond from your dashboard.</p>
        <div class="lp-bento-card__stars" aria-hidden="true">
          {#each [1,2,3,4,5] as s}
            <svg width="20" height="20" viewBox="0 0 24 24" fill="#e34234" stroke="none"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
          {/each}
          <span class="lp-bento-card__rating">Guest feedback summary</span>
        </div>
      </div>
      <!-- Subdomain card -->
      <div class="lp-bento-card reveal" style="--delay:200ms">
        <div class="lp-bento-card__icon lp-bento-card__icon--subdomain">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
        </div>
        <h3>Your own subdomain</h3>
        <p>Every restaurant gets a unique address like <strong>casa-verde.digidining.com</strong> — shareable, bookmarkable, and yours from day one.</p>
        <div class="lp-bento-card__url-chip">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
          <span>yourrestaurant.digidining.com</span>
        </div>
      </div>
      <!-- Own landing page card — coming soon -->
      <div class="lp-bento-card lp-bento-card--coming-soon reveal" style="--delay:240ms">
        <div class="lp-bento-card__coming-badge">Coming soon</div>
        <div class="lp-bento-card__icon lp-bento-card__icon--landing">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/></svg>
        </div>
        <h3>Your own landing page</h3>
        <p>A public storefront page for your restaurant — menu preview, location, hours, and a link for guests to start ordering.</p>
      </div>
    </div>
  </section>

  <!-- HOW IT WORKS -->
  <section id="how-it-works" class="lp-section lp-section--hiw lp-section--alt">
    <div class="lp-section__header reveal">
      <span class="lp-kicker">Getting started</span>
      <h2 class="lp-h2">Up and running in <span class="lp-h2--accent">three steps.</span></h2>
      <p class="lp-section__sub">No IT department needed. No month-long onboarding. Just set up and go.</p>
    </div>

    <div class="lp-steps-grid">
      <div class="lp-step-card reveal" style="--delay:0ms">
        <div class="lp-step-card__num">01</div>
        <div class="lp-step-card__icon">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
        </div>
        <h3>Set up your menu</h3>
        <p>Add categories, items, modifiers, and prices. Upload photos. Set availability. Takes minutes, not hours.</p>
        <div class="lp-step-card__tag">~5 minutes</div>
      </div>
      <div class="lp-step-card__arrow reveal" style="--delay:80ms" aria-hidden="true">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
      </div>
      <div class="lp-step-card reveal" style="--delay:160ms">
        <div class="lp-step-card__num">02</div>
        <div class="lp-step-card__icon">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 7h3v3H7zM14 7h3v3h-3zM7 14h3v3H7zM14 14h3v3h-3z"/></svg>
        </div>
        <h3>Print QR codes</h3>
        <p>Generate unique QR codes for each table. Guests scan with their camera — no app download ever needed.</p>
        <div class="lp-step-card__tag">Instant print</div>
      </div>
      <div class="lp-step-card__arrow reveal" style="--delay:240ms" aria-hidden="true">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
      </div>
      <div class="lp-step-card reveal" style="--delay:320ms">
        <div class="lp-step-card__num">03</div>
        <div class="lp-step-card__icon">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
        </div>
        <h3>Orders flow, you track</h3>
        <p>Orders appear on POS and KDS in real-time. Track revenue on your dashboard. Get paid seamlessly.</p>
        <div class="lp-step-card__tag">Real-time</div>
      </div>
    </div>
  </section>

  <!-- FAQ -->
  <section id="faq" class="lp-section lp-section--faq" aria-labelledby="faq-heading">
    <div class="lp-section__header reveal">
      <span class="lp-kicker">FAQ</span>
      <h2 class="lp-h2" id="faq-heading">Frequently asked <span class="lp-h2--accent">questions.</span></h2>
      <p class="lp-section__sub">Everything you need to know before you sign up.</p>
    </div>
    <div class="lp-faq reveal">
      <details class="lp-faq__item">
        <summary class="lp-faq__q">What is DigiDining?</summary>
        <p class="lp-faq__a">DigiDining is an all-in-one restaurant management platform that combines QR table ordering, a point of sale system, kitchen display system, inventory management, and multi-branch analytics under one login. Most restaurants are live and accepting orders in under 30 minutes.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">How does QR ordering work for guests?</summary>
        <p class="lp-faq__a">Guests scan a unique QR code at their table using any smartphone camera — no app download required. The digital menu opens instantly in the browser. They browse, add items, choose a payment method, and place the order. The ticket appears on the kitchen display and POS in real time.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">Do guests need to download an app?</summary>
        <p class="lp-faq__a">No. The ordering experience runs entirely in the browser. Guests scan the QR code with their phone's built-in camera and the menu loads immediately — no account, no install, no friction.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">Can DigiDining handle multiple restaurant branches?</summary>
        <p class="lp-faq__a">Yes. DigiDining is built for multi-location restaurants. Owners get a consolidated view of revenue, orders, and staff across all branches from a single account. Managers are scoped to their assigned location. Switch between branches in one click — no re-login needed.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">Does DigiDining track inventory automatically?</summary>
        <p class="lp-faq__a">Yes. Ingredients are deducted from inventory automatically when the kitchen accepts an order, based on the recipe you define per menu item. It also supports lot tracking, purchase orders, supplier management, waste logging with cost reporting, and low-stock alerts — all scoped per branch.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">How long does it take to get set up?</summary>
        <p class="lp-faq__a">Most restaurants are fully set up in under 30 minutes. Add your menu, configure your tables, print QR codes, and start accepting orders. No IT department or lengthy onboarding process required.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">Is DigiDining free to use right now?</summary>
        <p class="lp-faq__a">Yes, DigiDining is currently free to use during our beta phase.</p>
        <p class="lp-faq__a">After the beta period, the platform will move to a subscription-based model. However, users who actively participate and provide valuable feedback during beta will be granted lifetime access as a token of appreciation for helping us improve and refine the system.</p>
        <p class="lp-faq__a">We truly value early users who contribute to making DigiDining better.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">What devices does DigiDining work on?</summary>
        <p class="lp-faq__a">DigiDining runs entirely in the browser — it works on any tablet, desktop, or laptop with a modern web browser. The POS is optimized for touch screens. The kitchen display is designed for wall-mounted monitors. Guest ordering works on any smartphone.</p>
      </details>
      <details class="lp-faq__item">
        <summary class="lp-faq__q">Does DigiDining work offline?</summary>
        <p class="lp-faq__a">DigiDining includes <strong>beta</strong> offline support for staff POS workflows. When your connection drops, many actions can be captured on the device and held in a local queue; they sync automatically when you are back online, with safeguards for conflicts where possible.</p>
        <p class="lp-faq__a">Because offline mode is still maturing, you may occasionally see errors or unexpected behavior. We are actively improving it—if something goes wrong, try again after you reconnect or refresh, and send us feedback with what you were doing so we can fix it faster.</p>
      </details>
    </div>
  </section>

  <!-- Pricing section hidden during beta -->

  <div class="lp-divider" aria-hidden="true"></div>

  <!-- MOBILE APP -->
  <section id="app" class="lp-section lp-section--alt lp-section--product">
    <div class="lp-product lp-app reveal">
      <div class="lp-product__copy lp-app__copy">
        <span class="lp-kicker">Mobile app</span>
        <h2 class="lp-h2">Manage your restaurant <span class="lp-h2--accent">on the go.</span></h2>
        <p class="lp-product__lead">
          The DigiDining mobile app is on its way. Monitor live orders, check inventory levels, and track branch performance — right from your pocket.
        </p>
        <ul class="lp-product__bullets lp-product__bullets--check">
          <li>Live order and sales dashboard</li>
          <li>Push notifications for new orders and low stock</li>
          <li>Staff management from anywhere</li>
          <li>Available for iOS and Android</li>
        </ul>
        <div class="lp-app__stores">
          <div class="lp-app__store-btn" aria-label="Download on the App Store — Coming Soon">
            <div class="lp-app__store-icon">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M18.71 19.5c-.83 1.24-1.71 2.45-3.05 2.47-1.34.03-1.77-.79-3.29-.79-1.53 0-2 .77-3.27.82-1.31.05-2.3-1.32-3.14-2.53C4.25 17 2.94 12.45 4.7 9.39c.87-1.52 2.43-2.48 4.12-2.51 1.28-.02 2.5.87 3.29.87.78 0 2.26-1.07 3.8-.91.65.03 2.47.26 3.64 1.98-.09.06-2.17 1.28-2.15 3.81.03 3.02 2.65 4.03 2.68 4.04-.03.07-.42 1.44-1.38 2.83M13 3.5c.73-.83 1.94-1.46 2.94-1.5.13 1.17-.34 2.35-1.04 3.19-.69.85-1.83 1.51-2.95 1.42-.15-1.15.41-2.35 1.05-3.11z"/></svg>
            </div>
            <div class="lp-app__store-text">
              <span class="lp-app__store-sub">Download on the</span>
              <span class="lp-app__store-name">App Store</span>
            </div>
            <span class="lp-app__soon-badge">Coming soon</span>
          </div>

          <div class="lp-app__store-btn" aria-label="Get it on Google Play — Coming Soon">
            <div class="lp-app__store-icon">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M3.18 23.76c.3.17.65.19.98.07l12.46-7.2-2.78-2.78-10.66 9.91zM.64 1.12C.24 1.56 0 2.24 0 3.11v17.78c0 .87.24 1.55.64 1.99l.1.1 9.96-9.96v-.24L.74 1.02l-.1.1zM20.49 10.56l-2.78-1.6-3.11 3.11 3.11 3.11 2.81-1.62c.8-.46.8-1.52-.03-1.99v-.01zM3.18.24L15.64 7.43l-2.78 2.78L2.2.31c.32-.12.66-.1.98-.07z"/></svg>
            </div>
            <div class="lp-app__store-text">
              <span class="lp-app__store-sub">Get it on</span>
              <span class="lp-app__store-name">Google Play</span>
            </div>
            <span class="lp-app__soon-badge">Coming soon</span>
          </div>
        </div>
        <p class="lp-app__notify">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          We'll notify beta users the moment the app launches.
        </p>
      </div>

      <div class="lp-app__visual" aria-hidden="true">
        <div class="lp-app__phone">
          <div class="lp-app__phone-notch"></div>
          <div class="lp-app__phone-screen">
            <div class="lp-app__screen-header">
              <span class="lp-app__screen-greeting">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/></svg>
                Good morning
              </span>
              <span class="lp-app__screen-date">DigiDining</span>
            </div>
            <div class="lp-app__screen-kpis">
              <div class="lp-app__screen-kpi">
                <span class="lp-app__screen-kpi-val">$4,280</span>
                <span class="lp-app__screen-kpi-label">Today's sales</span>
                <span class="lp-app__screen-kpi-trend">↑ 12%</span>
              </div>
              <div class="lp-app__screen-kpi">
                <span class="lp-app__screen-kpi-val">186</span>
                <span class="lp-app__screen-kpi-label">Orders</span>
                <span class="lp-app__screen-kpi-trend">↑ 8%</span>
              </div>
            </div>
            <div class="lp-app__screen-notif">
              <span class="lp-app__screen-notif-dot"></span>
              <div>
                <div class="lp-app__screen-notif-title">New order · Table 7</div>
                <div class="lp-app__screen-notif-sub">2× Wagyu Burger · $49.80</div>
              </div>
            </div>
            <div class="lp-app__screen-notif lp-app__screen-notif--warn">
              <span class="lp-app__screen-notif-dot lp-app__screen-notif-dot--warn"></span>
              <div>
                <div class="lp-app__screen-notif-title">Low stock alert</div>
                <div class="lp-app__screen-notif-sub">Truffle Oil · 2 units left</div>
              </div>
            </div>
            <div class="lp-app__screen-sparkline">
              {#each [30, 50, 40, 70, 55, 80, 65, 90, 75, 100] as h, i}
                <div class="lp-app__spark-bar" style="height:{h}%;animation-delay:{i*80}ms"></div>
              {/each}
            </div>
            <div class="lp-app__screen-soon">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
              App launching soon
            </div>
          </div>
        </div>
        <div class="lp-app__phone-glow"></div>
      </div>
    </div>
  </section>

  <div class="lp-divider" aria-hidden="true"></div>

  <!-- FINAL CTA -->
  <section class="lp-final-cta reveal">
    <div class="lp-final-cta__orb lp-final-cta__orb--1" aria-hidden="true"></div>
    <div class="lp-final-cta__orb lp-final-cta__orb--2" aria-hidden="true"></div>
    <div class="lp-final-cta__inner">
      <h2 class="lp-final-cta__title">Ready to run your restaurant from one system?</h2>
      <p class="lp-final-cta__sub">
        Join the DigiDining beta and set up QR ordering, POS, KDS, inventory, reports, and branch controls in one workspace.
      </p>
      <div class="lp-final-cta__btns">
        <button type="button" class="lp-btn lp-btn--white lp-btn--lg" on:click={() => goto('/register')}>
          Join the Beta
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7" /></svg>
        </button>
        <button type="button" class="lp-btn lp-btn--cta-ghost lp-btn--lg" on:click={() => scrollTo('#how-it-works')}>
          See how it works
        </button>
      </div>
      <div class="lp-final-cta__features">
        <span><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg> Early access</span>
        <span><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg> Free during beta</span>
        <span><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg> No commitment</span>
        <span><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg> Setup in minutes</span>
      </div>
    </div>
  </section>

  <!-- FOOTER: wrapper keeps full-width slate under the fold (matches final CTA strip). -->
  <div class="lp-footer">
    <AppFooter />
  </div>

  <CookieBanner />
</div>

{/if}

<style>
  :global(body.lp-menu-open) {
    overflow: hidden;
    touch-action: none;
  }

  .lp {
    --lp-content-max-width: 1200px;
    position: relative;
    background: var(--color-canvas-bone);
    color: var(--color-text-ink);
    font-family: Inter, ui-sans-serif, system-ui, -apple-system, sans-serif;
    overflow-x: hidden;
  }

  .lp-bg {
    position: fixed;
    inset: 0;
    z-index: 0;
    pointer-events: none;
    background:
      radial-gradient(ellipse 78% 52% at 96% -12%, rgba(227, 66, 52, 0.16), transparent 58%),
      radial-gradient(ellipse 60% 44% at 8% 102%, rgba(46, 90, 71, 0.1), transparent 54%),
      radial-gradient(ellipse 56% 42% at 52% -8%, rgba(227, 66, 52, 0.07), transparent 62%),
      linear-gradient(180deg, #f7f4ee 0%, #eeeadf 55%, #e8e3d8 100%);
    opacity: 1;
  }
  .lp-bg::before {
    content: '';
    position: absolute;
    inset: 0;
    background-image:
      linear-gradient(rgba(26,26,26,0.03) 1px, transparent 1px),
      linear-gradient(90deg, rgba(26,26,26,0.03) 1px, transparent 1px);
    background-size: 40px 40px;
    mask-image: radial-gradient(ellipse 80% 60% at 70% 30%, black 0%, transparent 70%);
  }

  .lp > :not(.lp-bg) {
    position: relative;
    z-index: 1;
  }

  /* Site footer: opaque slate so it never inherits .lp canvas / reads as a white block */
  .lp-footer {
    position: relative;
    z-index: 2;
    background: var(--color-nav-slate-deep);
  }

  .lp-footer :global(footer.ft) {
    background: var(--color-nav-slate-deep);
    color: var(--color-text-inverse);
  }

  :global(.reveal) {
    opacity: 0;
    transform: translateY(28px);
    transition:
      opacity 0.75s cubic-bezier(0.22, 1, 0.36, 1),
      transform 0.75s cubic-bezier(0.22, 1, 0.36, 1);
    transition-delay: var(--delay, 0ms);
  }
  :global(.reveal.in-view) {
    opacity: 1;
    transform: translateY(0);
  }

  .lp-nav {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    z-index: 100;
    background: transparent;
    transition:
      background 0.3s,
      box-shadow 0.3s,
      backdrop-filter 0.3s;
  }
  .lp-nav--scrolled {
    background: rgba(246, 243, 236, 0.82);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    box-shadow:
      0 1px 0 rgba(26, 26, 26, 0.06),
      0 8px 30px rgba(15, 23, 42, 0.08);
  }
  .lp-nav__inner {
    max-width: var(--lp-content-max-width);
    margin: 0 auto;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-top: max(16px, env(safe-area-inset-top, 0px));
    padding-right: max(24px, env(safe-area-inset-right, 0px));
    padding-bottom: 16px;
    padding-left: max(24px, env(safe-area-inset-left, 0px));
    gap: 12px;
  }

  .lp-logo {
    display: flex;
    align-items: center;
    text-decoration: none;
    color: inherit;
    min-width: 0;
    flex-shrink: 1;
  }
  .lp-logo :global(.lp-logo__img) {
    height: 40px;
    width: auto;
    max-width: min(220px, 48vw);
    display: block;
    object-fit: contain;
  }
  .lp-beta-badge {
    display: inline-flex;
    align-items: center;
    padding: 3px 8px;
    margin-left: 8px;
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

  .lp-links {
    display: flex;
    flex-wrap: wrap;
    gap: 12px 18px;
    justify-content: center;
    max-width: 520px;
  }
  .lp-links a {
    position: relative;
    font-size: 13px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-decoration: none;
    transition: color 0.2s ease;
    padding: 4px 0;
  }
  .lp-links a::after {
    content: '';
    position: absolute;
    left: 0;
    bottom: 0;
    width: 100%;
    height: 2px;
    background: var(--color-brand-persimmon);
    transform: scaleX(0);
    transform-origin: left;
    transition: transform 0.25s cubic-bezier(0.22, 1, 0.36, 1);
    border-radius: 2px;
  }
  .lp-links a:hover {
    color: var(--color-text-ink);
  }
  .lp-links a:hover::after {
    transform: scaleX(1);
  }

  .lp-nav__cta {
    display: flex;
    gap: 10px;
    flex-shrink: 0;
  }
  .lp-hamburger {
    display: none;
  }

  .lp-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 11px 22px;
    border-radius: 12px;
    border: none;
    font-family: inherit;
    font-size: 14px;
    font-weight: 800;
    cursor: pointer;
    transition: all 0.2s;
    min-height: 44px;
    text-decoration: none;
    white-space: nowrap;
  }
  .lp-btn--primary {
    background: linear-gradient(135deg, #ea4d3f 0%, #d43b2e 52%, #c83528 100%);
    color: var(--color-text-inverse);
    box-shadow:
      0 8px 20px rgba(227, 66, 52, 0.26),
      0 2px 0 rgba(255, 255, 255, 0.24) inset;
  }
  .lp-btn--primary:hover {
    transform: translateY(-1px);
    box-shadow:
      0 14px 30px rgba(227, 66, 52, 0.34),
      0 2px 0 rgba(255, 255, 255, 0.28) inset;
  }
  .lp-btn--outline {
    background: transparent;
    color: var(--color-text-ink);
    border: 2px solid var(--color-stroke-sand);
  }
  .lp-btn--outline:hover {
    border-color: var(--color-text-ink);
  }
  .lp-btn--ghost {
    background: transparent;
    color: var(--color-text-ink);
  }
  .lp-btn--ghost:hover {
    background: var(--color-hover-lift);
  }
  .lp-btn--white {
    background: var(--color-surface-pure);
    color: var(--color-brand-persimmon);
    box-shadow: 0 4px 16px rgba(0, 0, 0, 0.1);
  }
  .lp-btn--white:hover {
    transform: translateY(-1px);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.15);
  }
  .lp-btn--lg {
    padding: 14px 28px;
    font-size: 15px;
    border-radius: 14px;
  }
  .lp-btn--full {
    width: 100%;
  }

  /* HERO */
  .lp-hero {
    position: relative;
    min-height: 100vh;
    padding: 130px max(24px, env(safe-area-inset-right, 0px)) 100px max(24px, env(safe-area-inset-left, 0px));
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 76px;
    max-width: var(--lp-content-max-width);
    margin: 0 auto;
    flex-wrap: wrap;
  }
  .lp-hero__content {
    flex: 1;
    min-width: 300px;
    max-width: 520px;
  }
  .lp-hero__badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 14px 6px 8px;
    border-radius: 99px;
    background: rgba(255, 255, 255, 0.65);
    color: var(--color-brand-persimmon);
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    margin-bottom: 20px;
    border: 1px solid rgba(227, 66, 52, 0.2);
    box-shadow:
      0 8px 18px rgba(227, 66, 52, 0.14),
      0 1px 0 rgba(255, 255, 255, 0.8) inset;
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    animation: lp-badge-pulse 3s ease-in-out infinite;
  }
  .lp-hero__badge::before {
    content: '';
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--color-brand-persimmon);
    animation: lp-live-pulse 2s ease-in-out infinite;
  }
  @keyframes lp-badge-pulse {
    0%, 100% { box-shadow: 0 2px 8px rgba(227, 66, 52, 0.12); }
    50% { box-shadow: 0 4px 16px rgba(227, 66, 52, 0.22); }
  }
  .lp-hero__title {
    font-size: clamp(40px, 5.4vw, 64px);
    font-weight: 900;
    line-height: 1.08;
    letter-spacing: -0.03em;
    margin: 0 0 20px;
  }
  .lp-hero__sub {
    font-size: 17px;
    line-height: 1.65;
    color: var(--color-text-pebble);
    font-weight: 500;
    margin: 0 0 28px;
    max-width: 480px;
  }
  .lp-hero__proof {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: -8px 0 24px;
  }
  .lp-hero__proof span {
    display: inline-flex;
    align-items: center;
    padding: 7px 11px;
    border-radius: 999px;
    border: 1px solid rgba(26, 26, 26, 0.08);
    background: rgba(255, 255, 255, 0.62);
    color: var(--color-text-ink);
    font-size: 12px;
    font-weight: 800;
    box-shadow: 0 8px 18px rgba(15, 23, 42, 0.06);
  }
  .lp-hero__btns {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
  }
  .lp-hero__stats {
    display: flex;
    align-items: center;
    gap: 20px;
    margin-top: 28px;
    margin-bottom: 4px;
    padding: 14px 16px;
    border-radius: 16px;
    border: 1px solid rgba(26, 26, 26, 0.08);
    background: rgba(255, 255, 255, 0.58);
    box-shadow: 0 10px 24px rgba(15, 23, 42, 0.07);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
  }
  .lp-hero__stat {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .lp-hero__stat-val {
    font-size: 20px;
    font-weight: 900;
    letter-spacing: -0.03em;
    color: var(--color-text-ink);
  }
  .lp-hero__stat-label {
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .lp-hero__stat-divider {
    width: 1px;
    height: 32px;
    background: var(--color-stroke-sand);
  }
  .lp-hero__trust {
    margin-top: 16px;
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 600;
    opacity: 0.8;
  }
  .lp-hero__visual {
    flex: 1;
    min-width: 320px;
    max-width: 580px;
    position: relative;
  }
  .lp-hero__visual-caption {
    margin: 18px 0 0;
    padding: 12px 14px;
    border: 1px solid rgba(46, 90, 71, 0.16);
    border-radius: 14px;
    background: rgba(46, 90, 71, 0.08);
    color: var(--color-text-ink);
    font-size: 13px;
    font-weight: 800;
    line-height: 1.5;
  }
  .lp-hero__glow {
    position: absolute;
    top: 10%;
    right: -15%;
    width: 560px;
    height: 560px;
    background:
      radial-gradient(circle at 40% 40%, rgba(227, 66, 52, 0.12) 0%, transparent 55%),
      radial-gradient(circle, rgba(227, 66, 52, 0.06) 0%, transparent 70%);
    pointer-events: none;
    z-index: 0;
    animation: lp-glow-breathe 8s ease-in-out infinite;
  }

  @keyframes lp-glow-breathe {
    0%,
    100% {
      opacity: 1;
      transform: scale(1);
    }
    50% {
      opacity: 0.85;
      transform: scale(1.03);
    }
  }

  /* Hero dashboard preview */
  .lp-hero-stack {
    position: relative;
    width: 100%;
    padding: 18px;
    border: 1px solid rgba(26, 26, 26, 0.08);
    border-radius: 28px;
    background:
      linear-gradient(180deg, rgba(255, 255, 255, 0.86), rgba(255, 255, 255, 0.7)),
      var(--color-surface-pure);
    box-shadow:
      0 26px 70px rgba(15, 23, 42, 0.14),
      0 1px 0 rgba(255, 255, 255, 0.9) inset;
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
  }
  .lp-hero-dashboard__top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    padding: 4px 4px 16px;
  }
  .lp-hero-dashboard__top h2 {
    margin: 6px 0 0;
    font-size: 24px;
    line-height: 1.1;
    letter-spacing: -0.03em;
  }
  .lp-hero-dashboard__branch {
    padding: 7px 10px;
    border-radius: 999px;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    font-size: 11px;
    font-weight: 900;
    white-space: nowrap;
  }
  .lp-hero-dashboard__flow {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 8px;
    margin-bottom: 14px;
  }
  .lp-hero-dashboard__flow span {
    position: relative;
    display: grid;
    place-items: center;
    min-height: 38px;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    font-size: 11px;
    font-weight: 900;
    text-align: center;
  }
  .lp-hero-dashboard__flow span:not(:last-child)::after {
    content: '';
    position: absolute;
    right: -7px;
    width: 6px;
    height: 2px;
    border-radius: 999px;
    background: var(--color-stroke-sand);
  }
  .lp-hero-dashboard__body {
    display: grid;
    grid-template-columns: minmax(0, 1.25fr) minmax(180px, 0.75fr);
    gap: 14px;
    align-items: stretch;
  }
  .lp-hero-dashboard__side {
    display: grid;
    gap: 14px;
  }

  /* Shared hero card base */
  .lp-hcard {
    position: relative;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    box-shadow:
      0 10px 24px -8px rgba(26, 26, 26, 0.12),
      0 36px 66px -20px rgba(15, 23, 42, 0.18);
    transition: transform 0.4s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.4s ease;
    overflow: hidden;
  }

  /* Foreground: POS card */
  .lp-hcard--front {
    width: 100%;
    z-index: 10;
    box-shadow:
      0 8px 16px -4px rgba(26, 26, 26, 0.1),
      0 32px 64px -16px rgba(26, 26, 26, 0.2);
  }
  .lp-hcard--front:hover {
    transform: translateY(-3px);
    box-shadow:
      0 12px 24px -4px rgba(26, 26, 26, 0.12),
      0 40px 80px -16px rgba(26, 26, 26, 0.25);
  }

  /* Background left: Inventory */
  .lp-hcard--back-left {
    width: 100%;
    z-index: 5;
  }
  .lp-hcard--back-left:hover {
    transform: translateY(-3px);
    z-index: 8;
  }

  /* Background right: Analytics */
  .lp-hcard--back-right {
    width: 100%;
    z-index: 5;
  }
  .lp-hcard--back-right:hover {
    transform: translateY(-3px);
    z-index: 8;
  }

  /* POS card internals */
  .lp-hcard__topbar {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 12px;
    background: var(--color-field-mist);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-hcard__dots {
    display: flex;
    gap: 4px;
  }
  .lp-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
  }
  .lp-dot--red { background: #ff5f57; }
  .lp-dot--yellow { background: #ffbd2e; }
  .lp-dot--green { background: #28c840; }
  .lp-hcard__topbar-title {
    flex: 1;
    font-size: 9px;
    font-weight: 800;
    color: var(--color-text-pebble);
  }
  .lp-hcard__pos-cats {
    display: flex;
    gap: 4px;
    padding: 8px 10px;
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-hcard__cat {
    padding: 3px 8px;
    border-radius: 6px;
    font-size: 8px;
    font-weight: 800;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .lp-hcard__cat--on {
    background: var(--color-brand-persimmon);
    color: #fff;
  }
  .lp-hcard__pos-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
    padding: 10px;
  }
  .lp-hcard__pos-item {
    background: var(--color-field-mist);
    border-radius: 10px;
    padding: 8px;
    border: 1px solid rgba(222, 219, 211, 0.6);
    transition: all 0.2s ease;
    cursor: default;
  }
  .lp-hcard__pos-item--active {
    border-color: var(--color-brand-persimmon);
    background: rgba(227, 66, 52, 0.04);
  }
  .lp-hcard__pos-img {
    width: 100%;
    height: 36px;
    border-radius: 6px;
    margin-bottom: 5px;
    background-size: cover;
    background-position: center;
  }
  .lp-hcard__pos-img--1 { background: linear-gradient(135deg, #8B4513 0%, #D2691E 100%); }
  .lp-hcard__pos-img--2 { background: linear-gradient(135deg, #1a6b8a 0%, #2196b3 100%); }
  .lp-hcard__pos-img--3 { background: linear-gradient(135deg, #c9780c 0%, #e9930d 100%); }
  .lp-hcard__pos-img--4 { background: linear-gradient(135deg, #a83229 0%, #e34234 100%); }
  .lp-hcard__pos-name {
    display: block;
    font-size: 7.5px;
    font-weight: 800;
    color: var(--color-text-ink);
    margin-bottom: 2px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .lp-hcard__pos-price {
    display: block;
    font-size: 9px;
    font-weight: 900;
    color: var(--color-brand-persimmon);
  }
  .lp-hcard__pos-ticket {
    margin: 0 10px 10px;
    background: var(--color-field-mist);
    border-radius: 10px;
    padding: 8px 10px;
    border: 1px solid var(--color-stroke-sand);
  }
  .lp-hcard__ticket-row {
    display: flex;
    justify-content: space-between;
    font-size: 8px;
    font-weight: 600;
    padding: 2px 0;
    color: var(--color-text-pebble);
  }
  .lp-hcard__ticket-total {
    display: flex;
    justify-content: space-between;
    font-size: 9px;
    font-weight: 900;
    color: var(--color-text-ink);
    padding-top: 5px;
    margin-top: 4px;
    border-top: 1px solid var(--color-stroke-sand);
  }

  /* Inventory card */
  .lp-hcard--inv {
    background: linear-gradient(160deg, var(--color-surface-pure) 0%, #f0faf5 100%);
  }
  .lp-hcard__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 12px;
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-hcard__badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 8px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    padding: 3px 8px;
    border-radius: 6px;
  }
  .lp-hcard__badge--inv {
    background: rgba(46, 90, 71, 0.12);
    color: var(--color-status-jade);
  }
  .lp-hcard__badge--analytics {
    background: rgba(227, 66, 52, 0.1);
    color: var(--color-brand-persimmon);
  }
  .lp-hcard__status {
    font-size: 8px;
    font-weight: 800;
    padding: 3px 7px;
    border-radius: 6px;
  }
  .lp-hcard__status--ok {
    background: rgba(46, 90, 71, 0.12);
    color: var(--color-status-jade);
  }
  .lp-hcard__inv-rows {
    padding: 8px 12px;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .lp-hcard__inv-row {
    display: flex;
    justify-content: space-between;
    font-size: 9px;
    font-weight: 600;
    padding-bottom: 5px;
    border-bottom: 1px solid rgba(0, 0, 0, 0.05);
  }
  .lp-hcard__inv-row--low {
    border-bottom: none;
    color: #b05900;
  }
  .lp-hcard__qty { color: var(--color-text-ink); font-weight: 800; }
  .lp-hcard__qty-low { color: #c0641a; font-weight: 900; }

  /* Analytics card */
  .lp-hcard--analytics {
    background: linear-gradient(160deg, var(--color-surface-pure) 0%, #fff5f5 100%);
  }
  .lp-hcard__metric {
    font-size: 24px;
    font-weight: 900;
    letter-spacing: -0.04em;
    color: var(--color-text-ink);
    padding: 8px 12px 0;
  }
  .lp-hcard__metric-sub {
    font-size: 9px;
    font-weight: 800;
    color: var(--color-status-jade);
    padding: 0 12px 8px;
  }
  .lp-hcard__sparkline {
    display: flex;
    align-items: flex-end;
    gap: 3px;
    padding: 0 12px 12px;
    height: 44px;
  }
  .lp-hcard__spark-bar {
    flex: 1;
    background: linear-gradient(180deg, var(--color-brand-persimmon) 0%, rgba(227, 66, 52, 0.4) 100%);
    border-radius: 3px 3px 0 0;
    animation: lp-spark-grow 0.8s cubic-bezier(0.22, 1, 0.36, 1) backwards;
  }
  @keyframes lp-spark-grow {
    from { transform: scaleY(0); transform-origin: bottom; }
    to { transform: scaleY(1); transform-origin: bottom; }
  }

  .lp-pillar--rise {
    animation: lp-pillar-rise 0.85s cubic-bezier(0.22, 1, 0.36, 1) backwards;
    animation-delay: var(--rise-delay, 0s);
  }

  @keyframes lp-pillar-rise {
    from {
      opacity: 0;
      transform: translateY(32px) rotateX(8deg);
    }
    to {
      opacity: 1;
      transform: translateY(0) rotateX(0);
    }
  }

  .lp-pillar {
    display: flex;
    flex-direction: column;
    gap: 8px;
    min-width: 0;
    transition: transform 0.35s cubic-bezier(0.22, 1, 0.36, 1);
  }
  .lp-pillar:hover {
    transform: translateY(-4px);
  }

  .lp-pillar__label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: var(--color-text-pebble);
  }
  .lp-pillar__card {
    background: var(--color-surface-pure);
    border-radius: 16px;
    border: 1px solid var(--color-stroke-sand);
    box-shadow:
      0 4px 6px -1px rgba(26, 26, 26, 0.06),
      0 20px 40px -12px rgba(26, 26, 26, 0.1);
    overflow: hidden;
    flex: 1;
    display: flex;
    flex-direction: column;
  }
  .lp-pillar__card--inv {
    background: linear-gradient(165deg, var(--color-surface-pure) 0%, var(--color-field-mist) 100%);
  }
  .lp-pillar__topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 10px;
    background: var(--color-field-mist);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-pillar__topbar-right {
    display: flex;
    align-items: center;
    gap: 8px;
  }
  .lp-pillar__live {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 8px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-status-jade);
  }
  .lp-pillar__live-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--color-status-jade);
    animation: lp-live-pulse 2s ease-in-out infinite;
  }
  @keyframes lp-live-pulse {
    0%,
    100% {
      opacity: 1;
      box-shadow: 0 0 0 0 rgba(46, 90, 71, 0.4);
    }
    50% {
      opacity: 0.85;
      box-shadow: 0 0 0 4px rgba(46, 90, 71, 0);
    }
  }
  .lp-pillar__top-title {
    font-size: 8px;
    font-weight: 800;
    color: var(--color-text-pebble);
  }
  .lp-pillar__inv-icon {
    font-size: 10px;
    color: var(--color-brand-persimmon);
    margin-right: 4px;
  }
  .lp-pillar__meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 6px 10px;
    font-size: 9px;
    font-weight: 700;
    color: var(--color-text-pebble);
    border-bottom: 1px solid var(--color-stroke-sand);
    background: rgba(255, 255, 255, 0.5);
  }
  .lp-pillar__chip {
    padding: 2px 8px;
    border-radius: 6px;
    background: var(--color-field-mist);
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .mockup-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--color-stroke-sand);
  }
  .lp-pillar__body {
    padding: 8px;
    flex: 1;
  }
  .lp-pillar__cats {
    display: flex;
    gap: 4px;
    margin-bottom: 6px;
  }
  .lp-pillar__cat {
    padding: 3px 8px;
    border-radius: 6px;
    font-size: 8px;
    font-weight: 800;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
  }
  .lp-pillar__cat--on {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
  }
  .lp-pillar__mini-grid {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 5px;
  }
  .lp-pillar__cell {
    padding: 8px 4px;
    background: var(--color-field-mist);
    border-radius: 8px;
    font-size: 7px;
    font-weight: 800;
    text-align: center;
    line-height: 1.35;
    border: 1px solid rgba(222, 219, 211, 0.8);
    transition:
      transform 0.2s ease,
      box-shadow 0.2s ease;
  }
  .lp-pillar__cell:hover {
    transform: scale(1.02);
    box-shadow: 0 4px 12px rgba(26, 26, 26, 0.08);
  }

  /* Workflow */
  .lp-workflow-section {
    padding-top: 40px;
  }
  .lp-flow-grid {
    max-width: var(--lp-content-max-width);
    margin: 36px auto 0;
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    padding: 0 max(24px, env(safe-area-inset-right, 0px)) 0 max(24px, env(safe-area-inset-left, 0px));
  }
  .lp-flow-card {
    position: relative;
    min-height: 260px;
    padding: 24px;
    display: flex;
    flex-direction: column;
    border-radius: 24px;
    border: 1px solid rgba(26, 26, 26, 0.08);
    background:
      linear-gradient(180deg, rgba(255, 255, 255, 0.9), rgba(255, 255, 255, 0.68)),
      var(--color-surface-pure);
    box-shadow:
      0 18px 48px rgba(15, 23, 42, 0.08),
      0 1px 0 rgba(255, 255, 255, 0.9) inset;
    overflow: hidden;
  }
  .lp-flow-card::after {
    content: '';
    position: absolute;
    inset: auto -32px -46px auto;
    width: 120px;
    height: 120px;
    border-radius: 999px;
    background: rgba(227, 66, 52, 0.08);
  }
  .lp-flow-card__step {
    position: relative;
    z-index: 1;
    width: 42px;
    height: 42px;
    display: grid;
    place-items: center;
    border-radius: 14px;
    background: rgba(227, 66, 52, 0.1);
    color: var(--color-brand-persimmon);
    font-size: 12px;
    font-weight: 900;
    letter-spacing: 0.08em;
    margin-bottom: 18px;
  }
  .lp-flow-card h3 {
    position: relative;
    z-index: 1;
    margin: 0 0 10px;
    font-size: 20px;
    line-height: 1.2;
    letter-spacing: -0.02em;
  }
  .lp-flow-card p {
    position: relative;
    z-index: 1;
    margin: 0;
    color: var(--color-text-ink);
    font-size: 14px;
    line-height: 1.6;
    font-weight: 600;
  }
  .lp-flow-card__mini {
    position: relative;
    z-index: 1;
    margin-top: auto;
    padding-top: 22px;
    min-height: 48px;
    display: flex;
    align-items: flex-end;
    gap: 8px;
  }
  .lp-flow-card__mini--qr {
    display: grid;
    grid-template-columns: repeat(6, 1fr);
    gap: 5px;
    align-items: stretch;
  }
  .lp-flow-card__mini--qr span {
    min-height: 18px;
    border-radius: 5px;
    background: var(--color-text-ink);
    opacity: 0.12;
  }
  .lp-flow-card__mini--qr span:nth-child(1),
  .lp-flow-card__mini--qr span:nth-child(4),
  .lp-flow-card__mini--qr span:nth-child(6) {
    opacity: 0.28;
  }
  .lp-flow-ticket {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 12px;
    border-radius: 14px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    color: var(--color-text-ink);
    font-size: 12px;
    font-weight: 800;
  }
  .lp-flow-ticket em {
    padding: 4px 8px;
    border-radius: 999px;
    background: rgba(46, 90, 71, 0.12);
    color: var(--color-status-jade);
    font-style: normal;
  }
  .lp-flow-stock {
    flex: 1;
    height: 12px;
    overflow: hidden;
    border-radius: 999px;
    background: var(--color-field-mist);
  }
  .lp-flow-stock span {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--color-status-jade);
  }
  .lp-flow-stock--warn span {
    background: var(--color-brand-persimmon);
  }
  .lp-flow-card__mini--bars {
    height: 70px;
    justify-content: center;
  }
  .lp-flow-card__mini--bars span {
    width: 24%;
    border-radius: 10px 10px 4px 4px;
    background: linear-gradient(180deg, var(--color-brand-persimmon), rgba(227, 66, 52, 0.38));
  }
  .lp-pillar__cell-price {
    display: block;
    margin-top: 4px;
    font-size: 8px;
    font-weight: 900;
    color: var(--color-brand-persimmon);
  }
  .lp-pillar__inv-head {
    display: flex;
    justify-content: space-between;
    padding: 4px 10px 2px;
    font-size: 7px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
  }
  .lp-pillar__sku {
    display: inline-block;
    min-width: 22px;
    margin-right: 4px;
    font-size: 7px;
    font-weight: 900;
    color: var(--color-text-pebble);
    opacity: 0.85;
  }
  .lp-pillar__inv-rows {
    padding: 4px 10px 10px;
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 9px;
    font-weight: 600;
  }
  .lp-pillar__inv-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 6px;
    border-bottom: 1px solid rgba(0, 0, 0, 0.06);
    padding-bottom: 5px;
  }
  .lp-pillar__qty {
    font-variant-numeric: tabular-nums;
    color: var(--color-text-ink);
  }
  .lp-pillar__inv-row--deduct {
    color: var(--color-status-jade);
    border-bottom: none;
  }
  .lp-pillar__delta {
    font-weight: 900;
    color: var(--color-status-jade);
  }

  /* Product sections */
  .lp-section {
    padding: 110px max(24px, env(safe-area-inset-right, 0px)) 110px max(24px, env(safe-area-inset-left, 0px));
    max-width: var(--lp-content-max-width);
    margin: 0 auto;
  }
  .lp-section--alt {
    background:
      radial-gradient(ellipse 60% 45% at 50% 0%, rgba(227, 66, 52, 0.06), transparent 70%),
      linear-gradient(180deg, #fcfbf8 0%, #f7f5f0 55%, #fbfaf7 100%);
    max-width: none;
  }
  .lp-section--alt > :global(*) {
    max-width: var(--lp-content-max-width);
    margin-left: auto;
    margin-right: auto;
  }
  .lp-section--flush {
    padding-left: 0;
    padding-right: 0;
    padding-top: 80px;
  }
  .lp-section__header {
    text-align: center;
    margin-bottom: 56px;
  }
  .lp-kicker {
    display: inline-block;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-brand-persimmon);
    margin-bottom: 12px;
  }
  .lp-h2 {
    font-size: clamp(28px, 4vw, 44px);
    font-weight: 900;
    line-height: 1.12;
    letter-spacing: -0.03em;
    margin: 0 0 16px;
  }
  .lp-h2--accent {
    color: var(--color-brand-persimmon);
  }

  .lp-product {
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 0.85fr);
    gap: 48px;
    align-items: start;
  }
  .lp-product--reverse {
    grid-template-columns: minmax(0, 0.85fr) minmax(0, 1.15fr);
  }
  .lp-product--reverse .lp-product__demo {
    order: 2;
  }
  .lp-product--reverse .lp-product__copy {
    order: 1;
  }
  .lp-product__demo {
    position: relative;
    transition:
      transform 0.45s cubic-bezier(0.22, 1, 0.36, 1),
      box-shadow 0.45s ease;
    border-radius: var(--radius-bento-lg);
    box-shadow:
      0 12px 30px rgba(15, 23, 42, 0.08),
      0 1px 0 rgba(255, 255, 255, 0.75) inset;
  }
  .lp-product__demo:hover {
    transform: translateY(-2px);
  }
  .lp-product__copy {
    padding-top: 8px;
  }
  .lp-product__lead {
    font-size: 16px;
    color: var(--color-text-pebble);
    line-height: 1.65;
    font-weight: 500;
    margin: 0 0 20px;
  }
  .lp-product__bullets {
    margin: 0;
    padding-left: 1.2em;
    font-size: 15px;
    font-weight: 600;
    color: var(--color-text-ink);
    line-height: 1.7;
  }

  /* POS demo */
  .lp-pos-demo {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    overflow: hidden;
    box-shadow:
      0 4px 6px -1px rgba(26, 26, 26, 0.05),
      0 25px 50px -12px rgba(26, 26, 26, 0.12);
  }
  .lp-pos-demo__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 14px 16px;
    background: linear-gradient(180deg, var(--color-field-mist) 0%, #e2dfda 100%);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-pos-demo__bar-left {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .lp-pos-demo__title {
    font-size: 15px;
    font-weight: 900;
    letter-spacing: -0.02em;
  }
  .lp-pos-demo__branch {
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .lp-pos-demo__bar-right {
    display: flex;
    align-items: center;
    gap: 10px;
  }
  .lp-pos-demo__sync {
    font-size: 11px;
    font-weight: 800;
    color: var(--color-status-jade);
    padding: 4px 10px;
    border-radius: 99px;
    background: color-mix(in srgb, var(--color-status-jade) 12%, transparent);
  }
  .lp-pos-demo__badge {
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.08em;
    padding: 4px 0;
  }
  .lp-pos-demo__body {
    display: flex;
    min-height: 280px;
  }
  .lp-pos-demo__rail {
    width: 44px;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    padding: 14px 0;
    background: var(--color-nav-slate);
    border-right: 1px solid rgba(255, 255, 255, 0.06);
  }
  .lp-pos-demo__rail-i {
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 10px;
    font-size: 14px;
    color: rgba(255, 255, 255, 0.35);
    transition:
      background 0.2s,
      color 0.2s;
  }
  .lp-pos-demo__rail-i--on {
    background: rgba(227, 66, 52, 0.25);
    color: #fff;
  }
  .lp-pos-demo__main {
    flex: 1;
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 14px;
    min-width: 0;
  }
  .lp-pos-demo__tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }
  .lp-pos-demo__tab {
    padding: 8px 14px;
    border-radius: 10px;
    border: 2px solid var(--color-stroke-sand);
    background: transparent;
    font-family: inherit;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    color: var(--color-text-pebble);
  }
  .lp-pos-demo__tab--active {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 12%, transparent);
    color: var(--color-text-ink);
  }
  .lp-pos-demo__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
    gap: 10px;
  }
  .lp-pos-demo__item {
    text-align: left;
    padding: 12px;
    border-radius: 12px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    cursor: pointer;
    font-family: inherit;
    transition:
      border-color 0.15s,
      transform 0.15s;
  }
  .lp-pos-demo__item:hover {
    border-color: var(--color-brand-persimmon);
    transform: translateY(-1px);
  }
  .lp-pos-demo__item-name {
    display: block;
    font-size: 13px;
    font-weight: 800;
    margin-bottom: 4px;
  }
  .lp-pos-demo__item-price {
    font-size: 12px;
    font-weight: 700;
    color: var(--color-brand-persimmon);
  }
  .lp-pos-demo__ticket {
    border-top: 1px solid var(--color-stroke-sand);
    padding-top: 14px;
  }
  .lp-pos-demo__ticket-head {
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    margin-bottom: 8px;
  }
  .lp-pos-demo__empty {
    font-size: 14px;
    color: var(--color-text-pebble);
    margin: 0 0 12px;
  }
  .lp-pos-demo__lines {
    margin: 0 0 12px;
    padding-left: 1.2em;
    font-size: 14px;
    font-weight: 600;
  }
  .lp-pos-demo__send {
    width: 100%;
    padding: 12px;
    border-radius: 12px;
    border: none;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-family: inherit;
    font-size: 14px;
    font-weight: 800;
    cursor: pointer;
  }

  /* Inventory demo */
  .lp-inv-demo__split {
    display: flex;
    flex-direction: column;
    gap: 14px;
  }
  .lp-inv-demo__pos-snippet {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    padding: 14px 16px;
    box-shadow: var(--shadow-lifted);
  }
  .lp-inv-demo__snippet-title {
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-status-jade);
    margin-bottom: 6px;
  }
  .lp-inv-demo__snippet-line {
    font-size: 15px;
    font-weight: 800;
    margin: 0 0 4px;
  }
  .lp-inv-demo__snippet-sub {
    font-size: 13px;
    color: var(--color-text-pebble);
    margin: 0;
  }
  .lp-inv-demo__panel {
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    padding: 12px;
  }
  .lp-inv-demo__tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 12px;
  }
  .lp-inv-demo__tab {
    padding: 6px 10px;
    border-radius: 8px;
    border: none;
    background: var(--color-surface-pure);
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    color: var(--color-text-pebble);
  }
  .lp-inv-demo__tab--active {
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
  }
  .lp-inv-demo__ok {
    color: var(--color-status-jade);
    font-weight: 800;
  }
  .lp-inv-demo__deduct-row {
    background: color-mix(in srgb, var(--color-brand-persimmon) 8%, transparent);
  }
  .lp-inv-demo__was {
    text-decoration: line-through;
    color: var(--color-text-pebble);
    margin-right: 4px;
  }
  .lp-inv-demo__arrow {
    font-weight: 900;
    color: var(--color-brand-persimmon);
  }
  .lp-inv-demo__placeholder {
    font-size: 14px;
    color: var(--color-text-pebble);
    margin: 8px 4px;
    line-height: 1.5;
  }

  /* Branch demo */
  .lp-branch-demo {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    padding: 20px;
    box-shadow: var(--shadow-lifted);
  }
  .lp-branch-demo__header {
    margin-bottom: 14px;
  }
  .lp-branch-demo__eyebrow {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble);
  }
  .lp-branch-demo__title {
    margin: 4px 0 0;
    font-size: 18px;
    font-weight: 900;
  }
  .lp-branch-demo__pills {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 16px;
  }
  .lp-branch-demo__pill {
    padding: 8px 16px;
    border-radius: 99px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    font-family: inherit;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
  }
  .lp-branch-demo__pill--active {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 14%, transparent);
  }
  .lp-branch-demo__kpis {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 10px;
    margin-bottom: 12px;
  }
  .lp-branch-demo__kpi {
    background: var(--color-field-mist);
    border-radius: 12px;
    padding: 12px;
    border: 1px solid var(--color-stroke-sand);
    transition:
      transform 0.25s ease,
      box-shadow 0.25s ease;
  }
  .lp-branch-demo__kpi:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(26, 26, 26, 0.08);
  }
  .lp-branch-demo__kpi-label {
    display: block;
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
    margin-bottom: 4px;
  }
  .lp-branch-demo__kpi-val {
    font-size: 18px;
    font-weight: 900;
    font-variant-numeric: tabular-nums;
  }
  .lp-branch-demo__note {
    font-size: 13px;
    color: var(--color-text-pebble);
    margin: 0;
    line-height: 1.5;
  }

  /* QR story */
  .lp-qr-story {
    max-width: var(--lp-content-max-width);
    margin: 0 auto;
    padding: 0 24px 100px;
    display: grid;
    grid-template-columns: minmax(0, 1.05fr) minmax(0, 0.95fr);
    gap: 40px;
    align-items: start;
  }
  .lp-qr-story__demo {
    order: 2;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 16px;
  }
  .lp-qr-story__dots {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    justify-content: center;
  }
  .lp-qr-story__dot {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-family: inherit;
    font-weight: 900;
    font-size: 13px;
    cursor: pointer;
    transition:
      transform 0.2s cubic-bezier(0.22, 1, 0.36, 1),
      border-color 0.2s,
      background 0.2s,
      color 0.2s;
  }
  .lp-qr-story__dot:hover {
    transform: scale(1.06);
    border-color: color-mix(in srgb, var(--color-brand-persimmon) 45%, var(--color-stroke-sand));
  }
  .lp-qr-story__dot--active {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 15%, transparent);
    color: var(--color-brand-persimmon);
    transform: scale(1.05);
  }
  .lp-qr-story__phone {
    width: 100%;
    max-width: 280px;
    background: linear-gradient(160deg, #2d2d2d 0%, #0c0c0c 100%);
    border-radius: 28px;
    padding: 11px;
    box-shadow:
      0 24px 64px rgba(0, 0, 0, 0.22),
      inset 0 1px 0 rgba(255, 255, 255, 0.08);
  }
  .lp-qr-story__notch {
    margin: 4px auto 10px;
  }
  .lp-qr-story__screen {
    position: relative;
    background: linear-gradient(180deg, #fafaf8 0%, var(--color-surface-pure) 100%);
    border-radius: 20px;
    height: 320px;
    overflow: hidden;
    border: 1px solid var(--color-stroke-sand);
  }
  .lp-qr-sc-wrap {
    position: absolute;
    inset: 0;
    padding: 16px;
    box-sizing: border-box;
    overflow: hidden;
  }
  .lp-qr-sc {
    font-size: 14px;
  }
  .lp-qr-sc--scan {
    text-align: center;
    padding: 24px 8px;
  }
  .lp-qr-sc__cam {
    position: relative;
    width: 128px;
    height: 128px;
    margin: 0 auto 16px;
    border-radius: 18px;
    border: 2px solid var(--color-stroke-sand);
    background: linear-gradient(145deg, var(--color-field-mist), #ddd9d2);
    box-shadow: inset 0 2px 8px rgba(26, 26, 26, 0.06);
  }
  .lp-qr-sc__cam-corner {
    position: absolute;
    width: 18px;
    height: 18px;
    border-color: var(--color-brand-persimmon);
    border-style: solid;
    opacity: 0.85;
  }
  .lp-qr-sc__cam-corner--tl {
    top: 10px;
    left: 10px;
    border-width: 3px 0 0 3px;
    border-radius: 4px 0 0 0;
    animation: lp-corner 2s ease-in-out infinite;
  }
  .lp-qr-sc__cam-corner--tr {
    top: 10px;
    right: 10px;
    border-width: 3px 3px 0 0;
    border-radius: 0 4px 0 0;
    animation: lp-corner 2s ease-in-out infinite 0.15s;
  }
  .lp-qr-sc__cam-corner--bl {
    bottom: 10px;
    left: 10px;
    border-width: 0 0 3px 3px;
    border-radius: 0 0 0 4px;
    animation: lp-corner 2s ease-in-out infinite 0.3s;
  }
  .lp-qr-sc__cam-corner--br {
    bottom: 10px;
    right: 10px;
    border-width: 0 3px 3px 0;
    border-radius: 0 0 4px 0;
    animation: lp-corner 2s ease-in-out infinite 0.45s;
  }
  @keyframes lp-corner {
    0%,
    100% {
      opacity: 0.5;
    }
    50% {
      opacity: 1;
    }
  }
  .lp-qr-sc__hero-img {
    height: 72px;
    margin: -4px -4px 12px;
    border-radius: 12px;
    background: linear-gradient(120deg, var(--color-field-mist) 0%, rgba(227, 66, 52, 0.15) 45%, var(--color-status-jade) 120%);
  }
  .lp-qr-sc__title {
    font-weight: 900;
    margin: 0 0 6px;
  }
  .lp-qr-sc__sub {
    font-size: 13px;
    color: var(--color-text-pebble);
    margin: 0;
  }
  .lp-qr-sc__menu-title {
    font-weight: 900;
    text-align: center;
    margin: 0 0 4px;
  }
  .lp-qr-sc__table {
    text-align: center;
    font-size: 12px;
    color: var(--color-text-pebble);
    margin: 0 0 12px;
  }
  .lp-qr-sc__row {
    display: flex;
    justify-content: space-between;
    padding: 10px 0;
    border-bottom: 1px solid var(--color-stroke-sand);
    font-weight: 600;
  }
  .lp-qr-sc__cart {
    margin-top: 12px;
    padding: 10px;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    border-radius: 10px;
    font-size: 12px;
    font-weight: 800;
    text-align: center;
  }
  .lp-qr-sc__checkout-title {
    font-weight: 900;
    margin: 0 0 8px;
  }
  .lp-qr-sc__payline {
    font-size: 13px;
    color: var(--color-text-pebble);
    margin: 0 0 12px;
  }
  .lp-qr-sc__total-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 10px 0 14px;
    margin-bottom: 4px;
    border-top: 1px solid var(--color-stroke-sand);
    font-weight: 900;
    font-size: 15px;
  }
  .lp-qr-sc__paybtn {
    width: 100%;
    padding: 12px;
    border: none;
    border-radius: 12px;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-family: inherit;
    font-weight: 800;
    cursor: pointer;
    box-shadow: 0 4px 14px rgba(227, 66, 52, 0.35);
    transition:
      transform 0.15s ease,
      box-shadow 0.15s ease;
  }
  .lp-qr-sc__paybtn:hover {
    transform: translateY(-1px);
    box-shadow: 0 6px 20px rgba(227, 66, 52, 0.4);
  }
  .lp-qr-sc__status-title {
    font-weight: 900;
    margin: 0 0 4px;
  }
  .lp-qr-sc__status-sub {
    font-size: 12px;
    color: var(--color-text-pebble);
    margin: 0 0 14px;
    font-weight: 600;
  }
  .lp-qr-sc__timeline {
    list-style: none;
    padding: 0;
    margin: 0;
  }
  .lp-qr-sc__timeline li {
    padding: 10px 0 10px 24px;
    border-left: 3px solid var(--color-stroke-sand);
    position: relative;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .lp-qr-sc__done {
    border-left-color: var(--color-status-jade) !important;
    color: var(--color-text-ink) !important;
  }
  .lp-qr-sc__pulse {
    display: inline-block;
    animation: lp-soft-pulse 1.8s ease-in-out infinite;
  }
  @keyframes lp-soft-pulse {
    0%,
    100% {
      opacity: 1;
    }
    50% {
      opacity: 0.55;
    }
  }
  .lp-qr-sc--waiter {
    text-align: center;
    padding: 32px 8px;
  }
  .lp-qr-sc__waiter-title {
    font-weight: 900;
    margin: 0 0 12px;
  }
  .lp-qr-sc__waiter-btn {
    padding: 12px 24px;
    border-radius: 12px;
    border: none;
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    font-family: inherit;
    font-weight: 800;
    cursor: pointer;
    margin-bottom: 8px;
  }
  .lp-qr-sc__waiter-sub {
    font-size: 12px;
    color: var(--color-text-pebble);
    margin: 0;
  }
  .lp-qr-story__copy .lp-btn {
    margin-top: 8px;
  }

  /* Steps */
  .lp-steps {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 0;
    max-width: 600px;
    margin: 0 auto;
  }
  .lp-step {
    display: flex;
    align-items: flex-start;
    gap: 20px;
    padding: 24px 0;
    width: 100%;
  }
  /* Final CTA */
  .lp-final-cta {
    background: linear-gradient(135deg, var(--color-nav-slate) 0%, var(--color-nav-slate-deep) 100%);
    padding: 96px max(24px, env(safe-area-inset-right, 0px)) 96px max(24px, env(safe-area-inset-left, 0px));
    border-top: 1px solid rgba(255, 255, 255, 0.06);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  }
  .lp-final-cta__inner {
    max-width: 640px;
    margin: 0 auto;
    text-align: center;
    padding: 8px 0 0;
  }
  .lp-final-cta__title {
    font-size: clamp(26px, 4vw, 42px);
    font-weight: 900;
    color: var(--color-text-inverse);
    margin: 0 0 16px;
    line-height: 1.15;
    letter-spacing: -0.02em;
  }
  .lp-final-cta__sub {
    font-size: 17px;
    color: rgba(255, 255, 255, 0.58);
    font-weight: 500;
    line-height: 1.65;
    margin: 0 0 36px;
  }
  .lp-final-cta__btns {
    display: flex;
    justify-content: center;
    gap: 12px;
    flex-wrap: wrap;
  }
  .lp-final-cta__trust {
    margin-top: 24px;
    font-size: 13px;
    color: rgba(255, 255, 255, 0.38);
    font-weight: 600;
  }


  .lp-mobile-menu {
    background: var(--color-surface-pure);
    border-top: 1px solid var(--color-stroke-sand);
    padding: 16px 24px;
    display: flex;
    flex-direction: column;
    gap: 0;
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08);
  }
  .lp-mobile-menu a {
    display: block;
    padding: 16px 0;
    font-size: 16px;
    font-weight: 700;
    color: var(--color-text-ink);
    text-decoration: none;
    border-bottom: 1px solid var(--color-stroke-sand);
    min-height: 48px;
    display: flex;
    align-items: center;
  }
  .lp-mobile-menu__btns {
    display: flex;
    flex-direction: column;
    gap: 10px;
    margin-top: 16px;
  }

  .lp-hamburger__line,
  .lp-hamburger__line::before,
  .lp-hamburger__line::after {
    display: block;
    width: 20px;
    height: 2px;
    background: var(--color-text-ink);
    border-radius: 2px;
    transition: all 0.25s;
  }
  .lp-hamburger__line {
    position: relative;
  }
  .lp-hamburger__line::before {
    content: '';
    position: absolute;
    top: -6px;
  }
  .lp-hamburger__line::after {
    content: '';
    position: absolute;
    top: 6px;
  }
  .lp-hamburger__line--open {
    background: transparent;
  }
  .lp-hamburger__line--open::before {
    top: 0;
    transform: rotate(45deg);
  }
  .lp-hamburger__line--open::after {
    top: 0;
    transform: rotate(-45deg);
  }

  /* ── POS improvements ── */
  .lp-pos-demo__dots-row {
    display: flex;
    gap: 4px;
    margin-bottom: 4px;
  }
  .lp-pos-demo__time {
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .lp-pos-demo__item {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
  .lp-pos-demo__item-img {
    width: 100%;
    height: 48px;
    border-radius: 8px;
    margin-bottom: 2px;
  }
  .lp-pos-demo__item-img--wagyu { background: linear-gradient(135deg, #7c3003, #d4540a); }
  .lp-pos-demo__item-img--grilled { background: linear-gradient(135deg, #1a5c80, #1e90c0); }
  .lp-pos-demo__item-img--pad { background: linear-gradient(135deg, #b05900, #e87800); }
  .lp-pos-demo__item-img--margherita { background: linear-gradient(135deg, #9e1c16, #e34234); }
  .lp-pos-demo__item-img--truffle { background: linear-gradient(135deg, #4a3800, #8a6a00); }
  .lp-pos-demo__item-img--caesar { background: linear-gradient(135deg, #1a5c1a, #2d9e2d); }
  .lp-pos-demo__item-img--matcha { background: linear-gradient(135deg, #2e5c1a, #4d9e2d); }
  .lp-pos-demo__item-img--cold { background: linear-gradient(135deg, #1c2a40, #2c4a70); }
  .lp-pos-demo__item-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
  }
  .lp-pos-demo__item-add {
    width: 20px;
    height: 20px;
    border-radius: 6px;
    background: var(--color-brand-persimmon);
    color: #fff;
    font-size: 14px;
    font-weight: 900;
    display: flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
  }
  .lp-pos-demo__ticket-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
  }
  .lp-pos-demo__ticket-count {
    font-size: 11px;
    padding: 2px 8px;
    border-radius: 99px;
    background: color-mix(in srgb, var(--color-brand-persimmon) 12%, transparent);
    color: var(--color-brand-persimmon);
    font-weight: 800;
  }
  .lp-pos-demo__lines li {
    display: flex;
    justify-content: space-between;
  }
  .lp-pos-demo__total {
    display: flex;
    justify-content: space-between;
    font-weight: 900;
    font-size: 14px;
    padding: 8px 0 0;
    border-top: 1px solid var(--color-stroke-sand);
    margin-top: 6px;
  }
  .lp-pos-demo__sent {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 0;
    color: var(--color-status-jade);
    font-weight: 800;
    font-size: 14px;
  }
  .lp-pos-demo__send--sent {
    background: var(--color-status-jade) !important;
  }
  .lp-product__bullets--check {
    list-style: none;
    padding-left: 0;
  }
  .lp-product__bullets--check li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 6px 0;
    border-bottom: 1px solid rgba(0,0,0,0.05);
  }
  .lp-product__bullets--check li::before {
    content: '';
    flex-shrink: 0;
    margin-top: 3px;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: color-mix(in srgb, var(--color-brand-persimmon) 12%, transparent);
    border: 1.5px solid var(--color-brand-persimmon);
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='10' viewBox='0 0 24 24' fill='none' stroke='%23e34234' stroke-width='3'%3E%3Cpolyline points='20 6 9 17 4 12'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: center;
    background-size: 10px;
  }

  /* ── Inventory improvements ── */
  .lp-inv-demo__snippet-header {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 8px;
    color: var(--color-status-jade);
  }
  .lp-inv-demo__snippet-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 8px;
    border-radius: 99px;
    background: color-mix(in srgb, var(--color-status-jade) 12%, transparent);
    color: var(--color-status-jade);
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    margin-left: auto;
  }
  .lp-inv-demo__arrow-flow {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 10px;
  }
  .lp-inv-demo__arrow-line {
    flex: 1;
    height: 2px;
    background: linear-gradient(90deg, var(--color-status-jade), transparent);
    position: relative;
  }
  .lp-inv-demo__arrow-line::after {
    content: '▶';
    position: absolute;
    right: -6px;
    top: -7px;
    font-size: 8px;
    color: var(--color-status-jade);
  }
  .lp-inv-demo__arrow-label {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-text-pebble);
    white-space: nowrap;
  }
  .lp-inv-demo__panel-header {
    padding: 10px 12px;
    border-bottom: 1px solid var(--color-stroke-sand);
    margin-bottom: 10px;
  }
  .lp-inv-demo__panel-title {
    font-size: 12px;
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .lp-inv-demo__stock-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 2px 0;
  }
  .lp-inv-demo__stock-row {
    display: grid;
    grid-template-columns: 1fr auto auto;
    align-items: center;
    gap: 10px;
  }
  .lp-inv-demo__stock-meta {
    display: flex;
    flex-direction: column;
    gap: 1px;
  }
  .lp-inv-demo__sku {
    font-size: 9px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .lp-inv-demo__iname {
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-ink);
  }
  .lp-inv-demo__stock-bar-wrap {
    width: 80px;
  }
  .lp-inv-demo__stock-bar {
    height: 6px;
    border-radius: 99px;
    background: var(--color-stroke-sand);
    overflow: hidden;
  }
  .lp-inv-demo__stock-fill {
    height: 100%;
    background: var(--color-status-jade);
    border-radius: 99px;
    transition: width 1s ease;
  }
  .lp-inv-demo__stock-fill--low {
    background: #e87800;
  }
  .lp-inv-demo__stock-right {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 1px;
  }
  .lp-inv-demo__qty {
    font-size: 12px;
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .lp-inv-demo__qty--low {
    color: #e87800;
  }
  .lp-inv-demo__placeholder-card {
    text-align: center;
    padding: 20px 16px;
  }
  .lp-inv-demo__ph-icon {
    font-size: 28px;
    margin-bottom: 8px;
  }
  .lp-inv-demo__ph-title {
    font-size: 14px;
    font-weight: 900;
    margin-bottom: 4px;
  }
  .lp-inv-demo__ph-sub {
    font-size: 12px;
    color: var(--color-text-pebble);
    margin-bottom: 10px;
  }
  .lp-inv-demo__ph-badge {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 99px;
    font-size: 10px;
    font-weight: 800;
    background: color-mix(in srgb, var(--color-status-jade) 14%, transparent);
    color: var(--color-status-jade);
  }
  .lp-inv-demo__ph-badge--pending {
    background: color-mix(in srgb, #e87800 14%, transparent);
    color: #e87800;
  }
  .lp-inv-demo__ph-badge--waste {
    background: color-mix(in srgb, var(--color-brand-persimmon) 12%, transparent);
    color: var(--color-brand-persimmon);
  }

  /* ── Branch improvements ── */
  .lp-branch-demo__header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
  }
  .lp-branch-demo__live-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-status-jade);
    padding: 4px 10px;
    border-radius: 99px;
    background: color-mix(in srgb, var(--color-status-jade) 10%, transparent);
    border: 1px solid color-mix(in srgb, var(--color-status-jade) 20%, transparent);
  }
  .lp-branch-demo__pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
  }
  .lp-branch-demo__kpi {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
  .lp-branch-demo__kpi-icon {
    width: 28px;
    height: 28px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 2px;
  }
  .lp-branch-demo__kpi-icon--sales { background: color-mix(in srgb, var(--color-brand-persimmon) 10%, transparent); color: var(--color-brand-persimmon); }
  .lp-branch-demo__kpi-icon--orders { background: rgba(30,100,200,0.1); color: #1e64c8; }
  .lp-branch-demo__kpi-icon--staff { background: color-mix(in srgb, var(--color-status-jade) 10%, transparent); color: var(--color-status-jade); }
  .lp-branch-demo__kpi-trend {
    font-size: 10px;
    font-weight: 800;
    color: var(--color-status-jade);
  }
  .lp-branch-demo__staff-dots {
    display: flex;
    gap: 3px;
    flex-wrap: wrap;
    margin-top: 2px;
  }
  .lp-branch-demo__staff-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--color-status-jade);
    animation: lp-staff-pop 0.4s cubic-bezier(0.22, 1, 0.36, 1) backwards;
  }
  @keyframes lp-staff-pop {
    from { transform: scale(0); opacity: 0; }
    to { transform: scale(1); opacity: 1; }
  }
  .lp-branch-demo__chart {
    margin-top: 14px;
    padding-top: 14px;
    border-top: 1px solid var(--color-stroke-sand);
  }
  .lp-branch-demo__chart-label {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    margin-bottom: 8px;
  }
  .lp-branch-demo__chart-bars {
    display: flex;
    align-items: flex-end;
    gap: 5px;
    height: 52px;
  }
  .lp-branch-demo__chart-col {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    height: 100%;
    justify-content: flex-end;
  }
  .lp-branch-demo__chart-bar {
    width: 100%;
    background: linear-gradient(180deg, var(--color-brand-persimmon) 0%, rgba(227,66,52,0.4) 100%);
    border-radius: 4px 4px 0 0;
    animation: lp-spark-grow 0.7s cubic-bezier(0.22, 1, 0.36, 1) backwards;
  }
  .lp-branch-demo__chart-day {
    font-size: 8px;
    font-weight: 800;
    color: var(--color-text-pebble);
  }

  /* ── Offline demo (marketing) ── */
  .lp-offline-demo {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    overflow: hidden;
    box-shadow:
      0 4px 6px -1px rgba(26, 26, 26, 0.05),
      0 25px 50px -12px rgba(26, 26, 26, 0.12);
  }
  .lp-offline-demo__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 14px 16px;
    background: linear-gradient(180deg, var(--color-field-mist) 0%, #e2dfda 100%);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-offline-demo__bar-left {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }
  .lp-offline-demo__wifi {
    display: flex;
    color: var(--color-brand-persimmon);
    flex-shrink: 0;
  }
  .lp-offline-demo__title {
    font-size: 13px;
    font-weight: 900;
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
  }
  .lp-offline-demo__bar-right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
  }
  .lp-offline-demo__beta {
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--color-text-pebble);
  }
  .lp-offline-demo__pill {
    display: inline-flex;
    align-items: center;
    padding: 5px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    background: color-mix(in srgb, var(--color-brand-persimmon) 12%, var(--color-surface-pure));
    color: var(--color-brand-persimmon);
    border: 1px solid color-mix(in srgb, var(--color-brand-persimmon) 35%, var(--color-stroke-sand));
  }
  .lp-offline-demo__body {
    padding: 18px 16px 16px;
  }
  .lp-offline-demo__line {
    margin: 0 0 14px;
    font-size: 14px;
    font-weight: 600;
    color: var(--color-text-ink);
    line-height: 1.5;
  }
  .lp-offline-demo__stats {
    display: flex;
    gap: 12px;
    margin-bottom: 16px;
  }
  .lp-offline-demo__stat {
    flex: 1;
    padding: 12px;
    border-radius: 14px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
  }
  .lp-offline-demo__stat-val {
    display: block;
    font-size: 18px;
    font-weight: 900;
    letter-spacing: -0.03em;
    color: var(--color-text-ink);
    margin-bottom: 2px;
  }
  .lp-offline-demo__stat-label {
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .lp-offline-demo__queue {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
  }
  .lp-offline-demo__queue li {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 13px;
    font-weight: 700;
    color: var(--color-text-ink);
    padding: 10px 12px;
    border-radius: 12px;
    border: 1px solid rgba(26, 26, 26, 0.08);
    background: rgba(255, 255, 255, 0.72);
  }
  .lp-offline-demo__dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--color-brand-persimmon);
    flex-shrink: 0;
    opacity: 0.85;
  }
  .lp-offline-demo__foot {
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px solid var(--color-stroke-sand);
  }
  .lp-offline-demo__sync {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 700;
    color: var(--color-status-jade);
  }
  .lp-offline-beta-note {
    margin: 18px 0 0;
    font-size: 14px;
    line-height: 1.65;
    font-weight: 500;
    color: var(--color-text-pebble);
  }

  /* ── Eagle-eye rollup banner ── */
  .lp-branch-eagle {
    display: flex;
    flex-direction: column;
    gap: 10px;
    background: linear-gradient(135deg, color-mix(in srgb, var(--color-brand-persimmon) 8%, var(--color-surface-pure)), color-mix(in srgb, var(--color-brand-persimmon) 3%, var(--color-surface-pure)));
    border: 1.5px solid color-mix(in srgb, var(--color-brand-persimmon) 22%, var(--color-stroke-sand));
    border-radius: 14px;
    padding: 12px 14px;
    margin-bottom: 12px;
  }
  .lp-branch-eagle__label {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--color-brand-persimmon);
  }
  .lp-branch-eagle__kpis {
    display: flex;
    align-items: center;
    gap: 0;
  }
  .lp-branch-eagle__kpi {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .lp-branch-eagle__kpi-val {
    font-size: 18px;
    font-weight: 900;
    color: var(--color-text-ink);
    letter-spacing: -0.02em;
  }
  .lp-branch-eagle__kpi-label {
    font-size: 10px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .lp-branch-eagle__kpi-trend {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-status-jade);
  }
  .lp-branch-eagle__sep {
    width: 1px;
    height: 32px;
    background: color-mix(in srgb, var(--color-brand-persimmon) 20%, var(--color-stroke-sand));
    margin: 0 14px;
    flex-shrink: 0;
  }
  .lp-branch-demo__divider {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 4px 0 10px;
  }
  .lp-branch-demo__divider::before,
  .lp-branch-demo__divider::after {
    content: '';
    flex: 1;
    height: 1px;
    background: var(--color-stroke-sand);
  }
  .lp-branch-demo__divider span {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-text-pebble);
    letter-spacing: 0.04em;
    text-transform: uppercase;
    white-space: nowrap;
  }

  /* ── QR Story improvements ── */
  .lp-qr-story__steps {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    justify-content: center;
    width: 100%;
    max-width: 280px;
  }
  .lp-qr-story__step {
    display: flex;
    align-items: center;
    gap: 5px;
    padding: 6px 10px;
    border-radius: 10px;
    border: 1.5px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-family: inherit;
    cursor: pointer;
    transition: all 0.2s cubic-bezier(0.22, 1, 0.36, 1);
  }
  .lp-qr-story__step:hover {
    border-color: color-mix(in srgb, var(--color-brand-persimmon) 45%, var(--color-stroke-sand));
    transform: translateY(-1px);
  }
  .lp-qr-story__step--active {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 8%, transparent);
  }
  .lp-qr-story__step-num {
    width: 18px;
    height: 18px;
    border-radius: 50%;
    background: var(--color-stroke-sand);
    color: var(--color-text-pebble);
    font-size: 9px;
    font-weight: 900;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .lp-qr-story__step--active .lp-qr-story__step-num {
    background: var(--color-brand-persimmon);
    color: #fff;
  }
  .lp-qr-story__step-label {
    font-size: 11px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .lp-qr-story__step--active .lp-qr-story__step-label {
    color: var(--color-brand-persimmon);
  }
  .lp-qr-story__progress {
    width: 100%;
    max-width: 280px;
    height: 3px;
    background: var(--color-stroke-sand);
    border-radius: 99px;
    overflow: hidden;
  }
  .lp-qr-story__progress-fill {
    height: 100%;
    background: var(--color-brand-persimmon);
    border-radius: 99px;
    transition: width 0.4s cubic-bezier(0.22, 1, 0.36, 1);
  }
  .lp-qr-sc__scan-beam {
    position: absolute;
    left: 0;
    right: 0;
    height: 2px;
    background: rgba(227,66,52,0.6);
    top: 20%;
    animation: lp-scan-sweep 2.2s ease-in-out infinite;
  }
  @keyframes lp-scan-sweep {
    0% { top: 15%; }
    50% { top: 80%; }
    100% { top: 15%; }
  }
  .lp-qr-sc__menu-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 0;
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-qr-sc__menu-thumb {
    width: 32px;
    height: 32px;
    border-radius: 8px;
    flex-shrink: 0;
  }
  .lp-qr-sc__menu-thumb--1 { background: linear-gradient(135deg, #7c3003, #d4540a); }
  .lp-qr-sc__menu-thumb--2 { background: linear-gradient(135deg, #2e5c1a, #4d9e2d); }
  .lp-qr-sc__menu-info {
    display: flex;
    justify-content: space-between;
    flex: 1;
    font-size: 12px;
    font-weight: 600;
  }
  .lp-qr-sc__price { font-weight: 800; color: var(--color-brand-persimmon); }
  .lp-qr-sc__pay-methods {
    display: flex;
    gap: 6px;
    margin-bottom: 12px;
  }
  .lp-qr-sc__pay-method {
    flex: 1;
    padding: 6px 4px;
    border-radius: 8px;
    border: 1.5px solid var(--color-stroke-sand);
    font-size: 10px;
    font-weight: 700;
    text-align: center;
    color: var(--color-text-pebble);
  }
  .lp-qr-sc__pay-method--on {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 8%, transparent);
    color: var(--color-brand-persimmon);
  }
  .lp-qr-sc__status-icon {
    font-size: 28px;
    text-align: center;
    margin-bottom: 4px;
  }
  .lp-qr-sc__timeline li {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 0;
    border-left: none;
  }
  .lp-qr-sc__tl-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    flex-shrink: 0;
    border: 2px solid var(--color-stroke-sand);
  }
  .lp-qr-sc__tl-dot--done {
    background: var(--color-status-jade);
    border-color: var(--color-status-jade);
  }
  .lp-qr-sc__tl-dot--active {
    border-color: var(--color-brand-persimmon);
    animation: lp-tl-pulse 1.5s ease-in-out infinite;
  }
  @keyframes lp-tl-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(227,66,52,0.4); }
    50% { box-shadow: 0 0 0 4px rgba(227,66,52,0); }
  }
  .lp-qr-sc__waiter-icon {
    font-size: 32px;
    text-align: center;
    margin-bottom: 8px;
  }

  /* ── How It Works ── */
  .lp-section--hiw {
    background: var(--color-canvas-bone);
  }
  .lp-section__sub {
    font-size: 16px;
    color: var(--color-text-pebble);
    font-weight: 500;
    max-width: 480px;
    margin: 0 auto;
    line-height: 1.65;
  }
  .lp-steps-grid {
    display: flex;
    align-items: center;
    gap: 0;
    /* max-width: 1200px; */
    margin: 0 auto;
  }
  .lp-step-card {
    flex: 1;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 28px 24px;
    position: relative;
    box-shadow: 0 4px 16px rgba(26,26,26,0.06);
    transition: transform 0.3s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.3s;
    transition-delay: var(--delay, 0ms);
  }
  .lp-step-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 12px 32px rgba(26,26,26,0.1);
  }
  .lp-step-card__num {
    font-size: 11px;
    font-weight: 900;
    letter-spacing: 0.06em;
    color: var(--color-brand-persimmon);
    opacity: 0.6;
    margin-bottom: 12px;
  }
  .lp-step-card__icon {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    background: color-mix(in srgb, var(--color-brand-persimmon) 10%, transparent);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-brand-persimmon);
    margin-bottom: 14px;
  }
  .lp-step-card h3 {
    font-size: 17px;
    font-weight: 800;
    margin: 0 0 8px;
    letter-spacing: -0.01em;
  }
  .lp-step-card p {
    font-size: 14px;
    color: var(--color-text-pebble);
    line-height: 1.65;
    margin: 0 0 14px;
    font-weight: 500;
  }
  .lp-step-card__tag {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 99px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    background: color-mix(in srgb, var(--color-brand-persimmon) 10%, transparent);
    color: var(--color-brand-persimmon);
  }
  .lp-step-card__arrow {
    padding: 0 8px;
    color: var(--color-stroke-sand);
    flex-shrink: 0;
  }

  /* ── Bento grid ── */
  .lp-bento-section {
    padding-bottom: 80px;
  }
  .lp-bento {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 16px;
    max-width: var(--lp-content-max-width);
    margin: 0 auto;
  }
  .lp-bento-card {
    background:
      linear-gradient(160deg, rgba(255, 255, 255, 0.95) 0%, rgba(250, 248, 243, 0.96) 100%);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 24px;
    box-shadow:
      0 10px 24px rgba(15, 23, 42, 0.08),
      0 1px 0 rgba(255, 255, 255, 0.75) inset;
    transition: transform 0.3s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.3s;
    transition-delay: var(--delay, 0ms);
  }
  .lp-bento-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 18px 36px rgba(15, 23, 42, 0.13);
  }
  .lp-bento-card--wide {
    grid-column: span 2;
  }
  .lp-bento-card__icon {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 14px;
  }
  .lp-bento-card__icon--kds { background: rgba(227,66,52,0.1); color: var(--color-brand-persimmon); }
  .lp-bento-card__icon--staff { background: rgba(46,90,71,0.1); color: var(--color-status-jade); }
  .lp-bento-card__icon--reports { background: rgba(30,100,200,0.1); color: #1e64c8; }
  .lp-bento-card__icon--payments { background: rgba(140,70,200,0.1); color: #8c46c8; }
  .lp-bento-card__icon--feedback { background: rgba(227,120,0,0.1); color: #e37800; }
  .lp-bento-card__icon--subdomain { background: rgba(30,100,200,0.1); color: #1e64c8; }
  .lp-bento-card__icon--landing { background: rgba(46,90,71,0.1); color: var(--color-status-jade); }
  /* Coming-soon card */
  .lp-bento-card--coming-soon {
    position: relative;
    opacity: 0.72;
    background: var(--color-surface-sand);
    border-style: dashed;
  }
  .lp-bento-card--coming-soon:hover {
    opacity: 0.88;
    transform: translateY(-2px);
  }
  .lp-bento-card__coming-badge {
    position: absolute;
    top: 14px;
    right: 14px;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 12%, transparent);
    border: 1px solid color-mix(in srgb, var(--color-brand-persimmon) 30%, transparent);
    padding: 3px 8px;
    border-radius: 20px;
  }
  /* Subdomain URL chip */
  .lp-bento-card__url-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 11px;
    font-weight: 700;
    color: #1e64c8;
    background: rgba(30,100,200,0.08);
    border: 1px solid rgba(30,100,200,0.18);
    padding: 5px 10px;
    border-radius: 20px;
    margin-top: 4px;
    letter-spacing: -0.01em;
  }
  .lp-bento-card h3 {
    font-size: 16px;
    font-weight: 800;
    margin: 0 0 8px;
    letter-spacing: -0.01em;
  }
  .lp-bento-card p {
    font-size: 14px;
    color: var(--color-text-pebble);
    line-height: 1.6;
    margin: 0 0 14px;
    font-weight: 500;
  }
  /* KDS mini demo */
  .lp-bento-card__kds-demo {
    display: flex;
    gap: 8px;
    margin-top: 12px;
  }
  .lp-bento-kds-ticket {
    flex: 1;
    border-radius: 10px;
    padding: 10px;
    font-size: 10px;
    font-weight: 700;
    display: flex;
    flex-direction: column;
    gap: 3px;
    border: 1px solid var(--color-stroke-sand);
  }
  .lp-bento-kds-ticket--1 { background: rgba(227,66,52,0.06); border-color: rgba(227,66,52,0.2); }
  .lp-bento-kds-ticket--2 { background: rgba(232,120,0,0.08); border-color: rgba(232,120,0,0.25); }
  .lp-bento-kds-ticket--3 { background: rgba(46,90,71,0.06); border-color: rgba(46,90,71,0.2); }
  .lp-bento-kds-table {
    font-size: 11px;
    font-weight: 900;
    color: var(--color-text-ink);
    margin-bottom: 3px;
  }
  .lp-bento-kds-timer {
    font-size: 11px;
    font-weight: 900;
    color: var(--color-status-jade);
    margin-top: auto;
    padding-top: 6px;
  }
  .lp-bento-kds-timer--urgent {
    color: #e87800;
    animation: lp-soft-pulse 1.5s ease-in-out infinite;
  }
  /* Stars */
  .lp-bento-card__stars {
    display: flex;
    align-items: center;
    gap: 4px;
    margin-top: 12px;
  }
  .lp-bento-card__rating {
    font-size: 12px;
    font-weight: 800;
    color: var(--color-text-pebble);
    margin-left: 4px;
  }

  /* ── Final CTA improvements ── */
  .lp-final-cta {
    position: relative;
    overflow: hidden;
    background:
      radial-gradient(circle at 20% 10%, rgba(227, 66, 52, 0.24), transparent 36%),
      radial-gradient(circle at 84% 88%, rgba(46, 90, 71, 0.18), transparent 40%),
      linear-gradient(135deg, #1d2736 0%, #111827 52%, #0c121c 100%);
  }
  .lp-final-cta__orb {
    position: absolute;
    border-radius: 50%;
    pointer-events: none;
  }
  .lp-final-cta__orb--1 {
    width: 400px;
    height: 400px;
    background: radial-gradient(circle, rgba(227,66,52,0.18) 0%, transparent 70%);
    top: -100px;
    right: -100px;
    animation: lp-glow-breathe 6s ease-in-out infinite;
  }
  .lp-final-cta__orb--2 {
    width: 300px;
    height: 300px;
    background: radial-gradient(circle, rgba(46,90,71,0.15) 0%, transparent 70%);
    bottom: -80px;
    left: -80px;
    animation: lp-glow-breathe 8s ease-in-out infinite 2s;
  }
  .lp-final-cta__avatars {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0;
    margin-bottom: 20px;
  }
  .lp-final-cta__avatar {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    border: 2px solid rgba(255,255,255,0.15);
    background: rgba(255,255,255,0.08);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    margin-left: -8px;
    animation: lp-pillar-rise 0.5s cubic-bezier(0.22,1,0.36,1) backwards;
  }
  .lp-final-cta__avatar:first-child { margin-left: 0; }
  .lp-final-cta__avatar-label {
    margin-left: 14px;
    font-size: 13px;
    font-weight: 700;
    color: rgba(255,255,255,0.55);
  }
  .lp-btn--cta-ghost {
    background: rgba(255,255,255,0.08);
    color: rgba(255,255,255,0.8);
    border: 1px solid rgba(255,255,255,0.15);
  }
  .lp-btn--cta-ghost:hover {
    background: rgba(255,255,255,0.14);
    color: #fff;
  }
  .lp-final-cta__features {
    display: flex;
    gap: 20px;
    justify-content: center;
    flex-wrap: wrap;
    margin-top: 24px;
    font-size: 12px;
    font-weight: 700;
    color: rgba(255,255,255,0.38);
  }

  @media (max-width: 1024px) {
    .lp-hero {
      min-height: auto;
      gap: 40px;
      padding-top: max(118px, calc(env(safe-area-inset-top, 0px) + 86px));
      padding-bottom: 84px;
    }
    .lp-hero__content,
    .lp-hero__visual {
      min-width: 0;
    }
    .lp-product__demo,
    .lp-product__copy {
      min-width: 0;
    }
    .lp-flow-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .lp-product,
    .lp-product--reverse {
      grid-template-columns: 1fr;
    }
    .lp-product--reverse .lp-product__demo {
      order: 1;
    }
    .lp-product--reverse .lp-product__copy {
      order: 2;
    }
    .lp-qr-story {
      grid-template-columns: 1fr;
      padding-bottom: 60px;
    }
    .lp-qr-story__demo {
      order: 1;
    }
    .lp-qr-story__copy {
      order: 2;
    }
    .lp-steps-grid {
      flex-direction: column;
      gap: 16px;
      align-items: stretch;
    }
    .lp-step-card__arrow {
      transform: rotate(90deg);
      align-self: center;
    }
    .lp-bento {
      grid-template-columns: 1fr 1fr;
    }
    .lp-bento-card--wide {
      grid-column: span 2;
    }

    .lp-links {
      display: none;
    }
    .lp-nav__cta {
      display: none;
    }
    .lp-hamburger {
      display: flex;
      align-items: center;
      justify-content: center;
      width: 44px;
      height: 44px;
      background: none;
      border: none;
      cursor: pointer;
    }
    .lp-mobile-menu {
      max-height: min(85dvh, calc(100dvh - 52px - env(safe-area-inset-top, 0px) - env(safe-area-inset-bottom, 0px)));
      overflow-y: auto;
      overscroll-behavior: contain;
      -webkit-overflow-scrolling: touch;
      padding-bottom: max(16px, env(safe-area-inset-bottom, 0px));
    }

    .lp-section {
      padding-top: 88px;
      padding-bottom: 88px;
    }
    .lp-section__header {
      margin-bottom: 48px;
    }
    .lp-section--faq {
      padding-top: 72px;
      padding-bottom: 72px;
    }
    .lp-final-cta {
      padding-top: 80px;
      padding-bottom: 80px;
    }
    .lp-workflow-section {
      padding-top: 28px;
    }
  }

  @media (max-width: 900px) {
    .lp-hero {
      flex-direction: column;
      text-align: center;
      padding-top: max(120px, calc(env(safe-area-inset-top, 0px) + 88px));
      min-height: auto;
    }
    .lp-hero__btns {
      width: 100%;
      flex-direction: column;
      align-items: stretch;
    }
    .lp-hero__btns .lp-btn {
      width: 100%;
    }
    .lp-hero__content {
      max-width: 100%;
    }
    .lp-hero__btns {
      justify-content: center;
    }
    .lp-hero__visual {
      max-width: 420px;
    }
    .lp-hero__sub {
      margin-left: auto;
      margin-right: auto;
    }
    .lp-hero__proof {
      justify-content: center;
    }
    .lp-hero-stack {
      max-width: 520px;
      margin: 0 auto;
    }
    .lp-hero-dashboard__body {
      grid-template-columns: 1fr;
    }
    .lp-hero__stats {
      justify-content: center;
      flex-wrap: wrap;
      row-gap: 10px;
    }
    .lp-hero__stat-divider {
      display: none;
    }
    .lp-flow-grid {
      padding: 0;
    }
    .lp-pos-demo__body {
      flex-direction: column;
      min-height: 0;
    }
    .lp-pos-demo__rail {
      width: 100%;
      flex-direction: row;
      justify-content: flex-start;
      border-right: none;
      border-bottom: 1px solid rgba(255, 255, 255, 0.06);
      overflow-x: auto;
      padding: 10px 12px;
    }
    .lp-inv-demo {
      width: 100%;
      min-width: 0;
    }
    .lp-inv-demo__split {
      gap: 12px;
    }
    .lp-inv-demo__panel {
      padding: 10px;
      min-width: 0;
    }
    .lp-inv-demo__tabs {
      flex-wrap: nowrap;
      overflow-x: auto;
      -webkit-overflow-scrolling: touch;
      padding-bottom: 4px;
      margin-bottom: 10px;
    }
    .lp-inv-demo__tab {
      flex: 0 0 auto;
      white-space: nowrap;
    }
    .lp-inv-demo__stock-row {
      display: grid;
      grid-template-columns: minmax(0, 1fr) auto;
      grid-template-areas:
        'meta qty'
        'bar bar';
      gap: 6px 10px;
      align-items: center;
      padding: 8px 0;
    }
    .lp-inv-demo__stock-meta {
      grid-area: meta;
      min-width: 0;
    }
    .lp-inv-demo__iname {
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    .lp-inv-demo__stock-right {
      grid-area: qty;
    }
    .lp-inv-demo__stock-bar-wrap {
      grid-area: bar;
      min-width: 0;
    }
    .lp-inv-demo__count-row {
      grid-template-columns: minmax(0, 1fr) auto;
      grid-template-areas:
        'name delta'
        'vals vals';
      row-gap: 6px;
      align-items: start;
    }
    .lp-inv-demo__count-name { grid-area: name; }
    .lp-inv-demo__count-delta,
    .lp-inv-demo__count-ok { grid-area: delta; justify-self: end; }
    .lp-inv-demo__count-sys,
    .lp-inv-demo__count-sep,
    .lp-inv-demo__count-actual {
      grid-area: vals;
    }
    .lp-inv-demo__count-sep {
      margin: 0 6px;
    }
    .lp-inv-demo__labels-list {
      grid-template-columns: 1fr;
      gap: 8px;
    }
  }

  @media (max-width: 600px) {
    .lp-hero__title {
      font-size: 30px;
    }
    .lp-hero__sub {
      font-size: 15px;
    }
    .lp-hero__proof {
      gap: 6px;
    }
    .lp-hero__proof span {
      font-size: 11px;
      padding: 6px 9px;
    }
    .lp-hero__visual-caption {
      margin-top: 12px;
      padding: 10px 12px;
      font-size: 12px;
    }
    .lp-hero-stack {
      padding: 14px;
    }
    .lp-hero-dashboard__top {
      flex-direction: column;
      gap: 10px;
    }
    .lp-hero-dashboard__flow {
      grid-template-columns: 1fr;
    }
    .lp-hero-dashboard__flow span:not(:last-child)::after {
      display: none;
    }
    .lp-hero__stats { gap: 14px; }
    .lp-hero__stat-val { font-size: 17px; }
    .lp-section {
      padding: 60px max(16px, env(safe-area-inset-right, 0px)) 60px max(16px, env(safe-area-inset-left, 0px));
    }
    .lp-flow-grid {
      grid-template-columns: 1fr;
      gap: 12px;
    }
    .lp-flow-card {
      min-height: 0;
      padding: 20px;
    }
    .lp-flow-card__mini {
      padding-top: 18px;
    }
    .lp-branch-demo__kpis {
      grid-template-columns: 1fr;
    }
    .lp-bento {
      grid-template-columns: 1fr;
    }
    .lp-bento-card--wide {
      grid-column: span 1;
    }
    .lp-bento-card__kds-demo {
      overflow-x: auto;
    }
    .lp-final-cta__features {
      gap: 12px;
    }
    .lp-final-cta__avatars {
      flex-wrap: wrap;
    }
    .lp-inv-demo__pos-snippet {
      padding: 12px;
    }
    .lp-inv-demo__snippet-header {
      flex-wrap: wrap;
      gap: 6px;
    }
    .lp-inv-demo__snippet-badge {
      margin-left: 0;
    }
    .lp-inv-demo__snippet-line {
      font-size: 14px;
    }
    .lp-inv-demo__arrow-flow {
      flex-direction: column;
      align-items: flex-start;
      gap: 6px;
    }
    .lp-inv-demo__arrow-line {
      width: 100%;
      max-width: 180px;
    }
    .lp-inv-demo__panel-title {
      font-size: 12px;
      line-height: 1.35;
    }
    .lp-inv-demo__tab {
      font-size: 10px;
      padding: 6px 8px;
    }
    .lp-inv-demo__count-row {
      padding: 8px 0;
    }
    .lp-inv-demo__count-sys,
    .lp-inv-demo__count-actual,
    .lp-inv-demo__count-sep {
      font-size: 12px;
    }
    .lp-inv-demo__ph-sub {
      font-size: 12px;
      line-height: 1.45;
    }
    .lp-inv-demo__label-card {
      padding: 10px;
    }
    .lp-inv-demo__label-top {
      flex-direction: column;
      align-items: flex-start;
      gap: 4px;
    }
    .lp-inv-demo__label-meta {
      flex-wrap: wrap;
      row-gap: 4px;
    }
    .lp-inv-demo__label-print {
      width: 100%;
      justify-content: center;
    }
  }

  @media (max-width: 768px) {
    .lp-nav__inner {
      padding-top: max(12px, env(safe-area-inset-top, 0px));
      padding-right: max(16px, env(safe-area-inset-right, 0px));
      padding-bottom: 12px;
      padding-left: max(16px, env(safe-area-inset-left, 0px));
    }
    .lp-logo :global(.lp-logo__img) {
      height: 34px;
      max-width: min(190px, 56vw);
    }
    .lp-beta-badge {
      margin-left: 6px;
      padding: 3px 6px;
      font-size: 10px;
    }
    .lp-mobile-menu {
      padding-top: 12px;
      padding-bottom: 12px;
      padding-left: max(16px, env(safe-area-inset-left, 0px));
      padding-right: max(16px, env(safe-area-inset-right, 0px));
    }
    .lp-mobile-menu a {
      padding: 14px 0;
      min-height: 44px;
    }
    .lp-section {
      padding: 56px max(14px, env(safe-area-inset-right, 0px)) 56px max(14px, env(safe-area-inset-left, 0px));
    }
    .lp-pos-demo__tabs,
    .lp-inv-demo__tabs {
      flex-wrap: nowrap;
      overflow-x: auto;
      padding-bottom: 4px;
    }
    .lp-pos-demo__tab,
    .lp-inv-demo__tab {
      flex: 0 0 auto;
    }
    .lp-product__copy .lp-btn--lg,
    .lp-final-cta__btns .lp-btn {
      width: 100%;
    }
    .lp-bento {
      grid-template-columns: 1fr;
    }
    .lp-bento-card--wide {
      grid-column: span 1;
    }
  }

  @media (max-width: 480px) {
    .lp-hero {
      padding-top: max(106px, calc(env(safe-area-inset-top, 0px) + 76px));
      padding-bottom: 64px;
      gap: 28px;
    }
    .lp-hero__title {
      font-size: clamp(28px, 10vw, 38px);
    }
    .lp-hero__badge {
      font-size: 10px;
      padding: 6px 10px;
    }
    .lp-hero__sub {
      line-height: 1.55;
    }
  }

  @media (prefers-reduced-motion: reduce) {
    :global(.reveal) {
      opacity: 1;
      transform: none;
      transition: none;
    }
    .lp-pillar--rise {
      animation: none;
    }
    .lp-bg,
    .lp-hero__glow,
    .lp-pillar__live-dot,
    .lp-qr-sc__cam-corner,
    .lp-qr-sc__pulse {
      animation: none !important;
    }
  }

  /* ─── Section divider ──────────────────────────── */
  .lp-divider {
    max-width: 1160px;
    margin: 0 auto;
    height: 1px;
    background: var(--color-stroke-sand);
    opacity: 0.7;
  }

  /* ─── FAQ ─────────────────────────────────────── */
  @media (min-width: 1025px) {
    .lp-section--faq {
      padding-top: 100px;
      padding-bottom: 100px;
    }
  }

  .lp-faq {
    max-width: 760px;
    margin: 0 auto;
    display: flex;
    flex-direction: column;
    gap: 0;
  }

  .lp-faq__item {
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-faq__item:first-child {
    border-top: 1px solid var(--color-stroke-sand);
  }

  .lp-faq__q {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 20px 4px;
    font-size: var(--text-base);
    font-weight: 800;
    color: var(--color-text-ink);
    cursor: pointer;
    list-style: none;
    user-select: none;
    transition: color 0.15s;
  }
  .lp-faq__q::-webkit-details-marker { display: none; }
  .lp-faq__q::after {
    content: '';
    flex-shrink: 0;
    width: 20px;
    height: 20px;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='20' height='20' viewBox='0 0 24 24' fill='none' stroke='%231a1a1a' stroke-width='2.5'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: center;
    transition: transform 0.25s cubic-bezier(0.22, 1, 0.36, 1);
  }
  details[open] .lp-faq__q::after {
    transform: rotate(180deg);
  }
  .lp-faq__q:hover {
    color: var(--color-brand-persimmon);
  }

  .lp-faq__a {
    margin: 0;
    padding: 0 4px 20px;
    font-size: var(--text-sm);
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: var(--leading-relaxed);
    max-width: 680px;
  }

  /* ─── MOBILE APP SECTION ───────────────────────── */
  /* Section shell reuses .lp-section + .lp-section--alt — no extra rules needed */

  .lp-app {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 72px;
    align-items: center;
  }

  /* Store buttons */
  .lp-app__stores {
    display: flex;
    gap: 14px;
    flex-wrap: wrap;
    margin: 28px 0 20px;
  }

  .lp-app__store-btn {
    position: relative;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 18px;
    background: var(--color-text-ink);
    color: var(--color-text-inverse);
    border-radius: 14px;
    cursor: default;
    opacity: 0.72;
    min-width: 168px;
    user-select: none;
  }

  .lp-app__store-icon {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    color: #fff;
  }

  .lp-app__store-text {
    display: flex;
    flex-direction: column;
    gap: 1px;
  }

  .lp-app__store-sub {
    font-size: 10px;
    font-weight: 600;
    color: rgba(255,255,255,0.65);
    letter-spacing: 0.03em;
    line-height: 1;
  }

  .lp-app__store-name {
    font-size: 16px;
    font-weight: 800;
    color: #fff;
    line-height: 1.2;
    letter-spacing: -0.01em;
  }

  .lp-app__soon-badge {
    position: absolute;
    top: -9px;
    right: -4px;
    background: var(--color-brand-persimmon);
    color: #fff;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    padding: 3px 8px;
    border-radius: 9999px;
    line-height: 1;
    white-space: nowrap;
  }

  .lp-app__notify {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 13px;
    font-weight: 700;
    color: var(--color-text-pebble);
    margin: 0;
  }

  /* Phone mockup */
  .lp-app__visual {
    display: flex;
    justify-content: center;
    align-items: center;
    position: relative;
  }

  .lp-app__phone-glow {
    position: absolute;
    inset: -40px;
    background: radial-gradient(ellipse 60% 50% at 50% 50%, rgba(227,66,52,0.13), transparent 70%);
    pointer-events: none;
    z-index: 0;
  }

  .lp-app__phone {
    position: relative;
    z-index: 1;
    width: 240px;
    background: var(--color-text-ink);
    border-radius: 36px;
    padding: 14px 12px 20px;
    box-shadow:
      0 32px 80px rgba(0,0,0,0.28),
      0 0 0 1px rgba(255,255,255,0.06);
  }

  .lp-app__phone-notch {
    width: 72px;
    height: 20px;
    background: #000;
    border-radius: 12px;
    margin: 0 auto 10px;
  }

  .lp-app__phone-screen {
    background: #0f1117;
    border-radius: 22px;
    padding: 16px 14px 14px;
    display: flex;
    flex-direction: column;
    gap: 12px;
    min-height: 360px;
  }

  .lp-app__screen-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
  }

  .lp-app__screen-greeting {
    font-size: 13px;
    font-weight: 800;
    color: #fff;
  }

  .lp-app__screen-date {
    font-size: 10px;
    font-weight: 700;
    color: rgba(255,255,255,0.4);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  .lp-app__screen-kpis {
    display: flex;
    gap: 8px;
  }

  .lp-app__screen-kpi {
    flex: 1;
    background: rgba(255,255,255,0.06);
    border-radius: 12px;
    padding: 10px 10px 8px;
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .lp-app__screen-kpi-val {
    font-size: 16px;
    font-weight: 900;
    color: #fff;
    letter-spacing: -0.03em;
    line-height: 1;
  }

  .lp-app__screen-kpi-label {
    font-size: 10px;
    font-weight: 600;
    color: rgba(255,255,255,0.45);
    line-height: 1;
  }

  .lp-app__screen-kpi-trend {
    font-size: 11px;
    font-weight: 800;
    color: #4ade80;
    margin-top: 4px;
  }

  .lp-app__screen-notif {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    background: rgba(255,255,255,0.07);
    border-radius: 12px;
    padding: 10px 12px;
  }

  .lp-app__screen-notif--warn {
    background: rgba(217,148,65,0.15);
  }

  .lp-app__screen-notif-dot {
    flex-shrink: 0;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--color-brand-persimmon);
    margin-top: 4px;
    animation: pulse-dot 2s infinite;
  }

  .lp-app__screen-notif-dot--warn {
    background: var(--color-status-terracotta);
  }

  .lp-app__screen-notif-title {
    font-size: 11px;
    font-weight: 800;
    color: #fff;
    line-height: 1.3;
  }

  .lp-app__screen-notif-sub {
    font-size: 10px;
    font-weight: 600;
    color: rgba(255,255,255,0.5);
    line-height: 1.3;
    margin-top: 2px;
  }

  .lp-app__screen-sparkline {
    display: flex;
    align-items: flex-end;
    gap: 3px;
    height: 36px;
    padding: 0 4px;
  }

  .lp-app__spark-bar {
    flex: 1;
    background: rgba(227,66,52,0.5);
    border-radius: 3px 3px 0 0;
    animation: bar-grow 0.6s ease both;
  }

  .lp-app__screen-soon {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    font-size: 11px;
    font-weight: 800;
    color: rgba(255,255,255,0.35);
    letter-spacing: 0.04em;
    padding-top: 4px;
  }

  @keyframes pulse-dot {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.4; }
  }

  @keyframes bar-grow {
    from { transform: scaleY(0); transform-origin: bottom; }
    to { transform: scaleY(1); }
  }

  @media (max-width: 860px) {
    .lp-app {
      grid-template-columns: 1fr;
      gap: 48px;
    }
    .lp-app__visual {
      order: -1;
      padding-bottom: 8px;
    }
    .lp-app__phone {
      width: 210px;
    }
    .lp-divider {
      margin: 0 24px;
    }
  }

  /* ── POS improvements ── */
  .lp-pos-demo__item-icon {
    width: 100%;
    height: 48px;
    border-radius: 8px;
    margin-bottom: 6px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: rgba(255,255,255,0.9);
  }
  .lp-pos-demo__item-icon--wagyu,
  .lp-pos-demo__item-icon--margherita { background: linear-gradient(135deg, #7c3003, #d4540a); }
  .lp-pos-demo__item-icon--grilled { background: linear-gradient(135deg, #1a5c80, #1e90c0); }
  .lp-pos-demo__item-icon--pad { background: linear-gradient(135deg, #b05900, #e87800); }
  .lp-pos-demo__item-icon--truffle { background: linear-gradient(135deg, #4a3800, #8a6a00); }
  .lp-pos-demo__item-icon--caesar { background: linear-gradient(135deg, #1a5c1a, #2d9e2d); }
  .lp-pos-demo__item-icon--matcha { background: linear-gradient(135deg, #2e5c1a, #4d9e2d); }
  .lp-pos-demo__item-icon--cold { background: linear-gradient(135deg, #1c2a40, #2c4a70); }
  .lp-pos-demo__item--inorder {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 6%, var(--color-field-mist));
  }
  .lp-pos-demo__item-badge {
    width: 20px;
    height: 20px;
    border-radius: 6px;
    background: var(--color-brand-persimmon);
    color: #fff;
    font-size: 11px;
    font-weight: 900;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  /* Qty control row */
  .lp-pos-demo__lines {
    list-style: none;
    padding: 0;
    margin: 0 0 10px;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .lp-pos-demo__line-row {
    display: grid;
    grid-template-columns: 1fr auto auto;
    align-items: center;
    gap: 8px;
    padding: 4px 0;
    border-bottom: 1px solid rgba(0,0,0,0.05);
  }
  .lp-pos-demo__line-name {
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .lp-pos-demo__line-price {
    font-size: 13px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    text-align: right;
    min-width: 48px;
  }
  .lp-pos-demo__qty-ctrl {
    display: flex;
    align-items: center;
    gap: 4px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 8px;
    padding: 2px 4px;
  }
  .lp-pos-demo__qty-btn {
    width: 20px;
    height: 20px;
    border: none;
    background: none;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 5px;
    color: var(--color-text-pebble);
    transition: background 0.15s, color 0.15s;
    font-family: inherit;
    padding: 0;
  }
  .lp-pos-demo__qty-btn:hover {
    background: var(--color-brand-persimmon);
    color: #fff;
  }
  .lp-pos-demo__qty-val {
    font-size: 12px;
    font-weight: 900;
    min-width: 14px;
    text-align: center;
  }

  /* ── Inventory placeholder icon ── */
  .lp-inv-demo__ph-icon--svg {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    background: color-mix(in srgb, var(--color-brand-persimmon) 10%, transparent);
    color: var(--color-brand-persimmon);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 8px;
    font-size: unset;
  }

  /* ── Inventory count tab ── */
  .lp-inv-demo__count-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .lp-inv-demo__count-row {
    display: grid;
    grid-template-columns: 1fr auto auto auto auto;
    align-items: center;
    gap: 6px;
    padding: 6px 4px;
    border-radius: 8px;
    font-size: 11px;
  }
  .lp-inv-demo__count-row--diff {
    background: color-mix(in srgb, #e87800 8%, transparent);
  }
  .lp-inv-demo__count-name {
    font-weight: 700;
    color: var(--color-text-ink);
    font-size: 11px;
  }
  .lp-inv-demo__count-sys {
    font-weight: 600;
    color: var(--color-text-pebble);
    font-size: 10px;
  }
  .lp-inv-demo__count-sep {
    color: var(--color-text-pebble);
    font-size: 10px;
  }
  .lp-inv-demo__count-actual {
    font-weight: 800;
    color: var(--color-text-ink);
    font-size: 11px;
  }
  .lp-inv-demo__count-actual--diff { color: #e87800; }
  .lp-inv-demo__count-delta {
    font-size: 10px;
    font-weight: 900;
    color: #e87800;
    background: color-mix(in srgb, #e87800 12%, transparent);
    padding: 1px 5px;
    border-radius: 5px;
  }
  .lp-inv-demo__count-ok {
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: color-mix(in srgb, var(--color-status-jade) 14%, transparent);
    color: var(--color-status-jade);
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .lp-inv-demo__count-footer {
    margin-top: 8px;
    font-size: 10px;
    font-weight: 700;
    color: var(--color-text-pebble);
    display: flex;
    align-items: center;
    gap: 5px;
    padding-top: 8px;
    border-top: 1px solid var(--color-stroke-sand);
  }

  /* ── Inventory labels tab ── */
  .lp-inv-demo__labels-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }
  .lp-inv-demo__label-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    padding: 10px 12px;
  }
  .lp-inv-demo__label-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 6px;
  }
  .lp-inv-demo__label-name {
    font-size: 12px;
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .lp-inv-demo__label-qty {
    font-size: 11px;
    font-weight: 800;
    color: var(--color-brand-persimmon);
  }
  .lp-inv-demo__label-meta {
    display: flex;
    gap: 5px;
    margin-bottom: 8px;
  }
  .lp-inv-demo__label-chip {
    font-size: 9px;
    font-weight: 800;
    padding: 2px 6px;
    border-radius: 5px;
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    border: 1px solid var(--color-stroke-sand);
  }
  .lp-inv-demo__label-barcode {
    display: flex;
    align-items: flex-end;
    gap: 1.5px;
    height: 22px;
    margin-bottom: 8px;
    padding: 0 2px;
  }
  .lp-inv-demo__barcode-line {
    flex: 1;
    background: var(--color-text-ink);
    border-radius: 1px;
    min-width: 1.5px;
  }
  .lp-inv-demo__label-print {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    border-radius: 6px;
    padding: 4px 8px;
    cursor: pointer;
    font-family: inherit;
    transition: border-color 0.15s, color 0.15s;
  }
  .lp-inv-demo__label-print:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }

  /* ── Menu Intel section ── */
  .lp-intel-demo {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-lg);
    overflow: hidden;
    box-shadow:
      0 4px 6px -1px rgba(26,26,26,0.05),
      0 25px 50px -12px rgba(26,26,26,0.12);
    display: flex;
    flex-direction: column;
    gap: 0;
  }
  .lp-intel-demo__tabs {
    display: flex;
    gap: 0;
    border-bottom: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    padding: 0 16px;
    overflow-x: auto;
  }
  .lp-intel-demo__tab {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 12px 14px;
    font-size: 12px;
    font-weight: 700;
    color: var(--color-text-pebble);
    border: none;
    background: none;
    border-bottom: 2px solid transparent;
    margin-bottom: -1px;
    cursor: pointer;
    font-family: inherit;
    white-space: nowrap;
    transition: color 0.15s;
  }
  .lp-intel-demo__tab--active {
    color: var(--color-brand-persimmon);
    border-bottom-color: var(--color-brand-persimmon);
    background: transparent;
  }

  /* Matrix */
  .lp-matrix {
    padding: 16px 20px 0;
    position: relative;
  }
  .lp-matrix__axes {
    display: flex;
    justify-content: space-between;
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    margin-bottom: 4px;
    padding: 0 4px;
  }
  .lp-matrix__grid {
    position: relative;
    width: 100%;
    height: 220px;
    background:
      linear-gradient(rgba(0,0,0,0.04) 1px, transparent 1px),
      linear-gradient(90deg, rgba(0,0,0,0.04) 1px, transparent 1px);
    background-size: 25% 25%;
    border-radius: 12px;
    border: 1px solid var(--color-stroke-sand);
    overflow: hidden;
  }
  .lp-matrix__hline {
    position: absolute;
    left: 0; right: 0;
    top: 50%;
    height: 1.5px;
    background: var(--color-stroke-sand);
  }
  .lp-matrix__vline {
    position: absolute;
    top: 0; bottom: 0;
    left: 50%;
    width: 1.5px;
    background: var(--color-stroke-sand);
  }
  /* Quadrant backgrounds */
  .lp-matrix__quad {
    position: absolute;
    width: 50%; height: 50%;
    display: flex;
    align-items: flex-start;
    justify-content: flex-end;
    padding: 6px 8px;
    pointer-events: none;
  }
  .lp-matrix__quad--tl { top: 0; left: 0; background: rgba(30,100,200,0.04); }
  .lp-matrix__quad--tr { top: 0; right: 0; background: rgba(46,90,71,0.05); }
  .lp-matrix__quad--bl { bottom: 0; left: 0; background: rgba(180,0,0,0.04); }
  .lp-matrix__quad--br { bottom: 0; right: 0; background: rgba(200,130,0,0.04); }
  .lp-matrix__quad-label {
    display: flex;
    align-items: center;
    gap: 4px;
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    opacity: 0.65;
  }
  .lp-matrix__quad-label--star { color: #b07c00; opacity: 0.9; }
  .lp-matrix__quad-label--dog { color: #b02020; opacity: 0.9; }
  .lp-matrix__quad-label--plow { color: #e87800; opacity: 0.9; }
  /* Dots */
  .lp-matrix__dot {
    position: absolute;
    width: 10px; height: 10px;
    border-radius: 50%;
    transform: translate(-50%, 50%);
    cursor: default;
    transition: transform 0.2s ease;
  }
  .lp-matrix__dot:hover { transform: translate(-50%, 50%) scale(1.6); z-index: 5; }
  .lp-matrix__dot--star { background: var(--color-status-jade); box-shadow: 0 0 0 2px rgba(46,90,71,0.25); }
  .lp-matrix__dot--puzzle { background: #1e64c8; box-shadow: 0 0 0 2px rgba(30,100,200,0.25); }
  .lp-matrix__dot--plowhorse { background: #e87800; box-shadow: 0 0 0 2px rgba(232,120,0,0.25); }
  .lp-matrix__dot--dog { background: #b02020; box-shadow: 0 0 0 2px rgba(176,32,32,0.2); }
  .lp-matrix__dot-tip {
    position: absolute;
    bottom: 14px;
    left: 50%;
    transform: translateX(-50%);
    white-space: nowrap;
    font-size: 9px;
    font-weight: 800;
    background: var(--color-text-ink);
    color: #fff;
    padding: 2px 6px;
    border-radius: 5px;
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.15s;
    z-index: 10;
  }
  .lp-matrix__dot:hover .lp-matrix__dot-tip { opacity: 1; }

  /* Margin panel */
  .lp-margin-panel {
    margin: 12px 16px 16px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 12px 14px;
  }
  .lp-margin-panel__header {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    margin-bottom: 10px;
  }
  .lp-margin-panel__items {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 12px;
  }
  .lp-margin-panel__item-btn {
    padding: 4px 10px;
    border-radius: 8px;
    border: 1.5px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    color: var(--color-text-pebble);
    transition: border-color 0.15s, background 0.15s, color 0.15s;
  }
  .lp-margin-panel__item-btn--active {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 10%, transparent);
    color: var(--color-text-ink);
  }
  .lp-margin-panel__bars {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-bottom: 12px;
  }
  .lp-margin-panel__bar-row {
    display: grid;
    grid-template-columns: 44px 1fr 48px;
    align-items: center;
    gap: 8px;
  }
  .lp-margin-panel__bar-label {
    font-size: 10px;
    font-weight: 800;
    color: var(--color-text-pebble);
    text-align: right;
  }
  .lp-margin-panel__bar-track {
    height: 7px;
    background: var(--color-stroke-sand);
    border-radius: 99px;
    overflow: hidden;
  }
  .lp-margin-panel__bar-fill {
    height: 100%;
    border-radius: 99px;
    transition: width 0.5s cubic-bezier(0.22,1,0.36,1);
  }
  .lp-margin-panel__bar-fill--cost { background: #e87800; }
  .lp-margin-panel__bar-fill--margin { background: var(--color-status-jade); }
  .lp-margin-panel__bar-val {
    font-size: 11px;
    font-weight: 900;
    color: var(--color-text-ink);
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  .lp-margin-panel__bar-val--accent { color: var(--color-status-jade); }
  .lp-margin-panel__kpis {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
  }
  .lp-margin-panel__kpi {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 8px;
    background: var(--color-surface-pure);
    border-radius: 8px;
    border: 1px solid var(--color-stroke-sand);
  }
  .lp-margin-panel__kpi-label {
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .lp-margin-panel__kpi-val {
    font-size: 14px;
    font-weight: 900;
    color: var(--color-text-ink);
    font-variant-numeric: tabular-nums;
  }
  .lp-margin-panel__kpi-val--accent { color: var(--color-status-jade); }

  /* QR story icon overrides (SVG) */
  .lp-qr-sc__status-icon--svg {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 52px;
    height: 52px;
    border-radius: 14px;
    background: color-mix(in srgb, var(--color-brand-persimmon) 12%, transparent);
    color: var(--color-brand-persimmon);
    margin: 0 auto 8px;
    font-size: unset;
  }
  .lp-qr-sc__waiter-icon--svg {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 52px;
    height: 52px;
    border-radius: 14px;
    background: color-mix(in srgb, var(--color-status-jade) 12%, transparent);
    color: var(--color-status-jade);
    margin: 0 auto 8px;
    font-size: unset;
  }
  .lp-qr-sc__pay-method {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
  }

  /* App greeting SVG icon */
  .lp-app__screen-greeting {
    display: flex;
    align-items: center;
    gap: 5px;
  }

  /* Final CTA checkmarks */
  .lp-final-cta__features span {
    display: flex;
    align-items: center;
    gap: 5px;
  }
  .lp-final-cta__features svg {
    flex-shrink: 0;
    color: var(--color-status-jade);
    opacity: 0.8;
  }

  @media (max-width: 860px) {
    .lp-matrix__grid { height: 180px; }
    .lp-margin-panel__kpis { grid-template-columns: repeat(3, 1fr); }
  }

  /* ── Intel demo body wrapper ── */
  .lp-intel-demo__body {
    flex: 1;
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }

  /* ── Sales / Inventory report shared layout ── */
  .lp-report-body {
    display: flex;
    flex-direction: column;
    gap: 14px;
    padding: 16px;
  }
  .lp-report-kpis {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
  }
  .lp-report-kpi {
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    padding: 10px 12px;
    display: flex;
    flex-direction: column;
    gap: 3px;
  }
  .lp-report-kpi__label {
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--color-text-pebble);
  }
  .lp-report-kpi__val {
    font-size: 17px;
    font-weight: 900;
    letter-spacing: -0.03em;
    color: var(--color-text-ink);
    font-variant-numeric: tabular-nums;
    line-height: 1.15;
  }
  .lp-report-kpi__trend {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-status-jade);
  }
  .lp-report-kpi__trend--warn {
    color: #e87800;
  }

  /* Bar chart */
  .lp-report-chart {
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    padding: 10px 12px 8px;
  }
  .lp-report-chart__label {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    margin-bottom: 8px;
  }
  .lp-report-chart__bars {
    display: flex;
    align-items: flex-end;
    gap: 5px;
    height: 72px;
  }
  .lp-report-chart__col {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    gap: 3px;
    height: 100%;
  }
  .lp-report-chart__val {
    font-size: 8px;
    font-weight: 800;
    color: var(--color-text-pebble);
    line-height: 1;
  }
  .lp-report-chart__bar {
    width: 100%;
    background: linear-gradient(180deg, var(--color-brand-persimmon) 0%, rgba(227,66,52,0.4) 100%);
    border-radius: 4px 4px 0 0;
    animation: lp-spark-grow 0.65s cubic-bezier(0.22,1,0.36,1) backwards;
  }
  .lp-report-chart__bar--inv {
    background: linear-gradient(180deg, #1e64c8 0%, rgba(30,100,200,0.35) 100%);
  }
  .lp-report-chart__day {
    font-size: 8px;
    font-weight: 800;
    color: var(--color-text-pebble);
  }

  /* Top items table */
  .lp-report-top {
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    overflow: hidden;
  }
  .lp-report-top__head {
    display: flex;
    justify-content: space-between;
    padding: 7px 12px;
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--color-text-pebble);
    background: rgba(0,0,0,0.04);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-report-top__row {
    display: grid;
    grid-template-columns: 24px 1fr auto;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .lp-report-top__row:last-child { border-bottom: none; }
  .lp-report-top__rank {
    font-size: 11px;
    font-weight: 900;
    color: var(--color-brand-persimmon);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-pebble);
  }
  .lp-report-top__info {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
  }
  .lp-report-top__name {
    font-size: 11px;
    font-weight: 800;
    color: var(--color-text-ink);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .lp-report-top__bar-track {
    height: 4px;
    background: var(--color-stroke-sand);
    border-radius: 99px;
    overflow: hidden;
  }
  .lp-report-top__bar {
    height: 100%;
    background: var(--color-brand-persimmon);
    border-radius: 99px;
    transition: width 0.5s cubic-bezier(0.22,1,0.36,1);
  }
  .lp-report-top__bar--inv {
    background: #1e64c8;
  }
  .lp-report-top__rev {
    font-size: 12px;
    font-weight: 900;
    color: var(--color-text-ink);
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  .lp-report-top__rev--sub {
    display: flex;
    flex-direction: column;
    gap: 1px;
    align-items: flex-end;
  }
  .lp-report-top__waste {
    font-size: 10px;
    color: #e87800;
    font-weight: 800;
  }
</style>
