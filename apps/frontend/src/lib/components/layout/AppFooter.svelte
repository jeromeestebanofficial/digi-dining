<script lang="ts">
  const year = new Date().getFullYear();
</script>

<footer class="ft">
  <div class="ft__inner">

    <!-- Brand column -->
    <div class="ft__brand">
      <a href="/" aria-label="DigiDining home" class="ft__logo-wrap">
        <img
          src="/logos/Horizontal%20Lockup.png"
          alt="DigiDining"
          class="ft__logo"
          decoding="async"
          loading="lazy"
        />
      </a>
      <p class="ft__tagline">
        The modern operating system for restaurants. Digitize operations, reduce waste, grow revenue.
      </p>
      <span class="ft__badge">Beta</span>
    </div>

    <!-- Product -->
    <div class="ft__col">
      <p class="ft__col-heading">Product</p>
      <a href="/#pos">POS</a>
      <a href="/#inventory">Inventory</a>
      <a href="/#branches">Branches</a>
      <a href="/#qr-ordering">QR Ordering</a>
      <a href="/#faq">FAQ</a>
    </div>

    <!-- Company -->
    <div class="ft__col">
      <p class="ft__col-heading">Company</p>
      <a href="/about">About Us</a>
      <a href="/help">Help Center</a>
      <a href="/contact">Contact Us</a>
    </div>

    <!-- Legal -->
    <div class="ft__col">
      <p class="ft__col-heading">Legal</p>
      <a href="/privacy-policy">Privacy Policy</a>
      <a href="/terms-of-service">Terms of Service</a>
      <a href="/cookie-policy">Cookie Policy</a>
    </div>

  </div>

  <div class="ft__bottom">
    <div class="ft__bottom-inner">
      <span class="ft__copy">&copy; {year} DigiDining. All rights reserved.</span>
      <span class="ft__made">Built with care · Singapore 🇸🇬</span>
    </div>
  </div>
</footer>

<style>
  /* Slate surface + inverse text (parent shells like .lp set ink — do not inherit as “white”). */
  footer.ft {
    background: var(--color-nav-slate-deep);
    color: var(--color-text-inverse);
    font-family: Inter, ui-sans-serif, system-ui, sans-serif;
  }

  /* ── Inner grid ── */
  .ft__inner {
    max-width: 1200px;
    margin: 0 auto;
    padding: 72px 40px 64px;
    display: grid;
    grid-template-columns: minmax(0, 1.8fr) repeat(3, minmax(0, 1fr));
    gap: 56px 48px;
    align-items: start;
  }

  /* ── Brand column ── */
  .ft__brand {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0;
  }

  .ft__logo-wrap {
    display: inline-block;
    text-decoration: none;
    margin-bottom: 22px;
  }

  .ft__logo {
    height: 32px;
    width: auto;
    max-width: 180px;
    display: block;
    object-fit: contain;
    filter: brightness(0) invert(1);
    opacity: 0.9;
  }

  .ft__tagline {
    font-size: 14px;
    font-weight: 500;
    line-height: 1.75;
    color: rgba(255, 255, 255, 0.42);
    margin: 0 0 22px;
    max-width: 260px;
  }

  .ft__badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 10px;
    border-radius: 9999px;
    background: rgba(239, 68, 68, 0.15);
    border: 1px solid rgba(239, 68, 68, 0.25);
    color: #fb7474;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
  }

  /* ── Nav columns ── */
  .ft__col {
    display: flex;
    flex-direction: column;
    padding-top: 2px;
  }

  .ft__col-heading {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: rgba(255, 255, 255, 0.32);
    margin: 0 0 18px;
  }

  .ft__col a {
    font-size: 14px;
    font-weight: 500;
    color: rgba(255, 255, 255, 0.58);
    text-decoration: none;
    padding: 5px 0;
    transition: color 0.15s;
    line-height: 1.5;
  }

  .ft__col a:hover {
    color: #fff;
  }

  /* ── Bottom bar ── */
  .ft__bottom {
    background-color: var(--color-nav-slate-deep);
    border-top: 1px solid rgba(255, 255, 255, 0.06);
  }

  .ft__bottom-inner {
    max-width: 1200px;
    margin: 0 auto;
    padding: 22px 40px;
    display: flex;
    align-items: center;
    justify-content: space-between;
  }

  .ft__copy {
    font-size: 13px;
    font-weight: 500;
    color: rgba(255, 255, 255, 0.26);
  }

  .ft__made {
    font-size: 13px;
    font-weight: 500;
    color: rgba(255, 255, 255, 0.22);
  }

  /* ── Responsive ── */
  @media (max-width: 960px) {
    .ft__inner {
      grid-template-columns: 1fr 1fr;
      padding: 56px 32px 48px;
      gap: 40px 32px;
    }
    .ft__brand {
      grid-column: 1 / -1;
    }
    .ft__tagline {
      max-width: 380px;
    }
    .ft__bottom-inner {
      padding: 20px 32px;
    }
  }

  @media (max-width: 540px) {
    .ft__inner {
      grid-template-columns: 1fr 1fr;
      padding: 48px 20px 40px;
      gap: 32px 20px;
    }
    .ft__bottom-inner {
      flex-direction: column;
      gap: 4px;
      text-align: center;
      padding: 18px 20px;
    }
    .ft__made {
      display: none;
    }
  }
</style>
