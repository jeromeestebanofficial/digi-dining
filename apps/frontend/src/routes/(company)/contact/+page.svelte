<svelte:head>
  <title>Contact Us — DigiDining</title>
  <meta name="description" content="Get in touch with the DigiDining team. We're happy to help with questions about the platform, beta access, or partnerships.">
  <meta name="robots" content="index, follow">
</svelte:head>

<script lang="ts">
  import { onMount, tick } from 'svelte';
  import { browser } from '$app/environment';
  import { APP_CONFIG } from '$lib/config/app.config';

  let name = '';
  let email = '';
  let subject = 'General question';
  let message = '';
  let submitted = false;
  let submitting = false;
  let formError = '';
  let captchaToken = '';

  let recaptchaHost: HTMLDivElement | undefined;
  let widgetId: number | undefined;

  $: siteKey = APP_CONFIG.recaptchaSiteKey;
  $: captchaRequired = siteKey.length > 0;
  $: canSubmit =
    captchaRequired &&
    Boolean(name?.trim() && email?.trim() && message?.trim()) &&
    captchaToken.length > 0;

  const RECAPTCHA_ONLOAD_CB = '__ddContactRecaptchaLoaded';

  function loadV2Script(): Promise<void> {
    if (!browser) return Promise.resolve();
    if (window.grecaptcha?.render) return Promise.resolve();

    return new Promise((resolve, reject) => {
      const existing = document.querySelector<HTMLScriptElement>('script[data-recaptcha-v2]');
      if (existing) {
        if (window.grecaptcha?.render) {
          resolve();

          return;
        }
        let frames = 0;
        const maxFrames = 600;
        const wait = () => {
          if (window.grecaptcha?.render) {
            resolve();

            return;
          }
          frames += 1;
          if (frames >= maxFrames) {
            reject(new Error('reCAPTCHA API did not become ready'));

            return;
          }
          requestAnimationFrame(wait);
        };
        requestAnimationFrame(wait);

        return;
      }

      type GrecaptchaLoader = typeof globalThis & Record<string, unknown>;
      const w = globalThis as GrecaptchaLoader;

      w[RECAPTCHA_ONLOAD_CB] = () => {
        try {
          delete w[RECAPTCHA_ONLOAD_CB];
        } catch {
          w[RECAPTCHA_ONLOAD_CB] = undefined;
        }
        if (window.grecaptcha?.render) {
          resolve();
        } else {
          reject(new Error('reCAPTCHA loaded but API missing'));
        }
      };

      const s = document.createElement('script');
      s.src = `https://www.google.com/recaptcha/api.js?onload=${RECAPTCHA_ONLOAD_CB}&render=explicit`;
      s.async = true;
      s.defer = true;
      s.dataset.recaptchaV2 = '1';
      s.onerror = () => {
        try {
          delete w[RECAPTCHA_ONLOAD_CB];
        } catch {
          w[RECAPTCHA_ONLOAD_CB] = undefined;
        }
        reject(new Error('reCAPTCHA failed to load'));
      };
      document.head.appendChild(s);
    });
  }

  async function mountRecaptchaWidget(key: string): Promise<void> {
    await loadV2Script();
    if (!recaptchaHost) {
      throw new Error('reCAPTCHA container not ready');
    }
    if (!window.grecaptcha?.render) {
      throw new Error('reCAPTCHA API not available');
    }

    captchaToken = '';
    recaptchaHost.replaceChildren();

    widgetId = window.grecaptcha.render(recaptchaHost, {
      sitekey: key,
      callback: (token: string) => {
        captchaToken = token;
      },
      'expired-callback': () => {
        captchaToken = '';
      },
      'error-callback': () => {
        captchaToken = '';
      },
    });
  }

  function resetRecaptcha(): void {
    if (widgetId !== undefined && window.grecaptcha?.reset) {
      try {
        window.grecaptcha.reset(widgetId);
      } catch {
        /* ignore */
      }
    }
    captchaToken = '';
  }

  const subjects = [
    'General question',
    'Bug report',
    'Feature request',
    'Beta access',
    'Partnership enquiry',
    'Data / privacy request',
    'Other',
  ];

  function parseErrorMessage(data: unknown): string {
    if (!data || typeof data !== 'object') return 'Something went wrong. Please try again.';
    const d = data as Record<string, unknown>;
    if (typeof d.message === 'string') return d.message;
    const err = d.errors;
    if (err && typeof err === 'object') {
      for (const v of Object.values(err)) {
        if (Array.isArray(v) && v.length > 0 && typeof v[0] === 'string') return v[0];
      }
    }

    return 'Something went wrong. Please try again.';
  }

  async function ensureRecaptchaHostBound(): Promise<void> {
    await tick();
    await tick();
    await new Promise<void>((r) => requestAnimationFrame(() => r()));
  }

  onMount(() => {
    void (async () => {
      const k = APP_CONFIG.recaptchaSiteKey;
      if (!k) return;
      await ensureRecaptchaHostBound();
      try {
        await mountRecaptchaWidget(k);
      } catch {
        formError =
          'Could not load reCAPTCHA. Use a v2 checkbox site key for localhost in Google admin, restart `vite` after setting VITE_RECAPTCHA_SITE_KEY, or try an incognito window (extensions sometimes block Google scripts).';
      }
    })();
  });

  async function handleSubmit() {
    if (!canSubmit) return;
    let token = captchaToken;
    if (!token && widgetId !== undefined && window.grecaptcha?.getResponse) {
      token = window.grecaptcha.getResponse(widgetId);
    }
    if (!token) {
      formError = 'Please complete the reCAPTCHA verification.';

      return;
    }

    formError = '';
    submitting = true;
    try {
      const res = await fetch(`${APP_CONFIG.apiBaseUrl}/v1/public/contact`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          name: name.trim(),
          email: email.trim(),
          subject,
          message: message.trim(),
          captcha_token: token,
        }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        formError = parseErrorMessage(data);
        resetRecaptcha();

        return;
      }
      submitted = true;
    } catch {
      formError = 'Network error. Check your connection and try again.';
      resetRecaptcha();
    } finally {
      submitting = false;
    }
  }

  async function openAnother() {
    submitted = false;
    name = '';
    email = '';
    message = '';
    subject = 'General question';
    formError = '';
    await ensureRecaptchaHostBound();
    const k = APP_CONFIG.recaptchaSiteKey;
    if (k) {
      try {
        await mountRecaptchaWidget(k);
      } catch {
        formError =
          'Could not load reCAPTCHA. Refresh the page or check your site key and browser extensions.';
      }
    }
  }
</script>

<!-- HERO -->
<section class="ct-hero">
  <div class="ct-hero__inner">
    <span class="ct-kicker">Contact us</span>
    <h1 class="ct-hero__title">We'd love to hear from you.</h1>
    <p class="ct-hero__sub">Questions, feedback, or just want to say hello — our team is here and we reply to every message.</p>
  </div>
</section>

<!-- MAIN -->
<section class="ct-main">
  <div class="ct-main__inner">

    <!-- Form -->
    <div class="ct-form-wrap">
      {#if submitted}
        <div class="ct-success">
          <div class="ct-success__icon">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
          </div>
          <h2 class="ct-success__title">Message sent!</h2>
          <p class="ct-success__body">Thanks for reaching out. We typically respond within 1–2 business days. If your request is urgent, email us directly at <a href="mailto:hello@digidining.com">hello@digidining.com</a>.</p>
          <button type="button" class="ct-btn ct-btn--secondary" on:click={openAnother}>
            Send another message
          </button>
        </div>
      {:else}
        <form class="ct-form" on:submit|preventDefault={handleSubmit} novalidate>
            <h2 class="ct-form__title">Send us a message</h2>
            <p class="ct-form__sub">We'll get back to you within 1–2 business days.</p>

            {#if !captchaRequired}
              <div class="ct-banner ct-banner--warn" role="status">
                <p class="ct-banner__p">
                  The contact form is not fully configured (missing reCAPTCHA v2 site key). Please email
                  <a href="mailto:hello@digidining.com">hello@digidining.com</a>
                  directly, or ask your administrator to set <code class="ct-code">VITE_RECAPTCHA_SITE_KEY</code> and
                  <code class="ct-code">RECAPTCHA_SECRET_KEY</code>.
                </p>
              </div>
            {/if}

            {#if formError}
              <div class="ct-banner ct-banner--error" role="alert">
                <p class="ct-banner__p">{formError}</p>
              </div>
            {/if}

            <div class="ct-form__row">
            <div class="ct-field">
              <label class="ct-label" for="ct-name">Full name</label>
              <input
                id="ct-name"
                type="text"
                class="ct-input"
                placeholder="Your name"
                bind:value={name}
                required
                autocomplete="name"
              />
            </div>
            <div class="ct-field">
              <label class="ct-label" for="ct-email">Email address</label>
              <input
                id="ct-email"
                type="email"
                class="ct-input"
                placeholder="you@example.com"
                bind:value={email}
                required
                autocomplete="email"
              />
            </div>
          </div>

          <div class="ct-field">
            <label class="ct-label" for="ct-subject">Subject</label>
            <div class="ct-select-wrap">
              <select id="ct-subject" class="ct-select" bind:value={subject}>
                {#each subjects as s}
                  <option value={s}>{s}</option>
                {/each}
              </select>
              <svg class="ct-select-arrow" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M6 9l6 6 6-6"/></svg>
            </div>
          </div>

          <div class="ct-field">
            <label class="ct-label" for="ct-message">Message</label>
            <textarea
              id="ct-message"
              class="ct-textarea"
              placeholder="Tell us how we can help…"
              rows="6"
              bind:value={message}
              required
            ></textarea>
          </div>

          {#if captchaRequired}
            <div class="ct-field ct-field--recaptcha">
              <span class="ct-label">Verification</span>
              <div class="ct-recaptcha-host" bind:this={recaptchaHost}></div>
            </div>
            <p class="ct-recaptcha-legal">
              This site is protected by reCAPTCHA and the Google
              <a href="https://policies.google.com/privacy" rel="noopener noreferrer" target="_blank">Privacy Policy</a>
              and
              <a href="https://policies.google.com/terms" rel="noopener noreferrer" target="_blank">Terms of Service</a>
              apply.
            </p>
          {/if}

          <button
            type="submit"
            class="ct-btn ct-btn--primary"
            disabled={submitting || !canSubmit}
          >
            {#if submitting}
              <svg class="ct-spinner" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg>
              Sending…
            {:else}
              Send message
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 2L11 13M22 2L15 22l-4-9-9-4 19-7z"/></svg>
            {/if}
          </button>
        </form>
      {/if}
    </div>

    <!-- Sidebar -->
    <aside class="ct-sidebar">
      <div class="ct-info-card">
        <div class="ct-info-card__icon">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
        </div>
        <div>
          <h3 class="ct-info-card__title">Email us directly</h3>
          <p class="ct-info-card__body">For general enquiries and support.</p>
          <a href="mailto:hello@digidining.com" class="ct-info-card__link">hello@digidining.com</a>
        </div>
      </div>

      <div class="ct-info-card">
        <div class="ct-info-card__icon ct-info-card__icon--jade">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        </div>
        <div>
          <h3 class="ct-info-card__title">Privacy & data requests</h3>
          <p class="ct-info-card__body">Access, correction, and deletion requests under PDPA.</p>
          <a href="mailto:privacy@digidining.com" class="ct-info-card__link">privacy@digidining.com</a>
        </div>
      </div>

      <div class="ct-info-card">
        <div class="ct-info-card__icon ct-info-card__icon--terracotta">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
        </div>
        <div>
          <h3 class="ct-info-card__title">Response time</h3>
          <p class="ct-info-card__body">We aim to respond to all messages within <strong>1–2 business days</strong>. For urgent issues during beta, please mark your subject accordingly.</p>
        </div>
      </div>

      <div class="ct-help-link">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>
        Looking for guides? Visit our <a href="/help">Help Center</a>.
      </div>
    </aside>

  </div>
</section>

<style>
  .ct-kicker {
    display: inline-block;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-brand-persimmon);
    margin-bottom: 12px;
  }

  /* Hero */
  .ct-hero {
    padding: 80px 24px 56px;
    background: var(--color-canvas-bone);
    border-bottom: 1px solid var(--color-stroke-sand);
  }
  .ct-hero__inner { max-width: 600px; margin: 0 auto; }
  .ct-hero__title {
    font-size: clamp(32px, 5vw, 52px);
    font-weight: 900;
    letter-spacing: -0.04em;
    line-height: 1.1;
    margin: 0 0 16px;
  }
  .ct-hero__sub {
    font-size: 17px;
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.65;
    margin: 0;
  }

  /* Main layout */
  .ct-main {
    padding: 64px 24px 88px;
    background: var(--color-canvas-bone);
  }
  .ct-main__inner {
    max-width: 1040px;
    margin: 0 auto;
    display: grid;
    grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr);
    gap: 48px;
    align-items: start;
  }

  /* Form wrapper */
  .ct-form-wrap {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 36px 32px;
  }
  .ct-form__title {
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.02em;
    margin: 0 0 4px;
  }
  .ct-form__sub {
    font-size: 14px;
    font-weight: 600;
    color: var(--color-text-pebble);
    margin: 0 0 28px;
  }
  .ct-banner {
    border-radius: 12px;
    padding: 14px 16px;
    margin-bottom: 4px;
  }
  .ct-banner__p {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.55;
    color: var(--color-text-ink);
  }
  .ct-banner__p a {
    color: var(--color-brand-persimmon);
    font-weight: 800;
    text-decoration: underline;
    text-underline-offset: 2px;
  }
  .ct-banner--warn {
    background: rgba(217, 148, 65, 0.12);
    border: 1px solid color-mix(in srgb, var(--color-status-terracotta) 35%, var(--color-stroke-sand));
  }
  .ct-banner--warn .ct-banner__p {
    color: var(--color-text-ink);
  }
  .ct-banner--error {
    background: rgba(227, 66, 52, 0.08);
    border: 1px solid color-mix(in srgb, var(--color-brand-persimmon) 28%, var(--color-stroke-sand));
  }
  .ct-banner--error .ct-banner__p {
    color: var(--color-text-ink);
  }
  .ct-code {
    font-size: 12px;
    font-weight: 700;
    padding: 2px 6px;
    border-radius: 6px;
    background: var(--color-field-mist);
    border: 1px solid var(--color-stroke-sand);
  }
  .ct-recaptcha-legal {
    margin: 0;
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.55;
  }
  .ct-field--recaptcha {
    gap: 8px;
  }
  .ct-recaptcha-host {
    min-height: 78px;
  }
  .ct-recaptcha-legal a {
    color: var(--color-brand-persimmon);
    font-weight: 700;
    text-decoration: underline;
    text-underline-offset: 2px;
  }
  .ct-form {
    display: flex;
    flex-direction: column;
    gap: 18px;
  }
  .ct-form__row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
  }
  .ct-field {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .ct-label {
    font-size: 13px;
    font-weight: 800;
    color: var(--color-text-ink);
    letter-spacing: 0.01em;
  }
  .ct-input, .ct-textarea, .ct-select {
    width: 100%;
    padding: 11px 14px;
    font-size: 14px;
    font-weight: 500;
    font-family: inherit;
    color: var(--color-text-ink);
    background: var(--color-canvas-bone);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 10px;
    outline: none;
    transition: border-color 0.15s, box-shadow 0.15s;
    box-sizing: border-box;
    appearance: none;
    -webkit-appearance: none;
  }
  .ct-input:focus, .ct-textarea:focus, .ct-select:focus {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 3px rgba(227,66,52,0.1);
  }
  .ct-input::placeholder, .ct-textarea::placeholder { color: var(--color-text-pebble); opacity: 0.7; }
  .ct-textarea { resize: vertical; min-height: 140px; line-height: 1.6; }
  .ct-select-wrap {
    position: relative;
  }
  .ct-select { padding-right: 36px; cursor: pointer; }
  .ct-select-arrow {
    position: absolute;
    right: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--color-text-pebble);
    pointer-events: none;
  }

  /* Buttons */
  .ct-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 13px 24px;
    border-radius: 10px;
    font-size: 15px;
    font-weight: 800;
    font-family: inherit;
    cursor: pointer;
    border: none;
    transition: opacity 0.15s, transform 0.15s;
    text-decoration: none;
  }
  .ct-btn:active { transform: scale(0.98); }
  .ct-btn--primary {
    background: var(--color-brand-persimmon);
    color: #fff;
    width: 100%;
  }
  .ct-btn--primary:disabled {
    opacity: 0.45;
    cursor: not-allowed;
    transform: none;
  }
  .ct-btn--primary:not(:disabled):hover { opacity: 0.88; }
  .ct-btn--secondary {
    background: var(--color-field-mist);
    color: var(--color-text-ink);
  }
  .ct-btn--secondary:hover { background: var(--color-stroke-sand); }

  /* Spinner */
  .ct-spinner {
    animation: spin 0.8s linear infinite;
  }
  @keyframes spin { to { transform: rotate(360deg); } }

  /* Success state */
  .ct-success {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    gap: 16px;
    padding: 24px 0;
  }
  .ct-success__icon {
    width: 60px;
    height: 60px;
    border-radius: 50%;
    background: rgba(46, 90, 71, 0.1);
    color: var(--color-status-jade);
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .ct-success__title {
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.02em;
    margin: 0;
  }
  .ct-success__body {
    font-size: 15px;
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.65;
    max-width: 380px;
    margin: 0;
  }
  .ct-success__body a {
    color: var(--color-brand-persimmon);
    font-weight: 700;
    text-decoration: underline;
    text-underline-offset: 2px;
  }

  /* Sidebar */
  .ct-sidebar {
    display: flex;
    flex-direction: column;
    gap: 16px;
  }
  .ct-info-card {
    display: flex;
    gap: 16px;
    align-items: flex-start;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 16px;
    padding: 20px 18px;
  }
  .ct-info-card__icon {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: rgba(227,66,52,0.08);
    color: var(--color-brand-persimmon);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .ct-info-card__icon--jade { background: rgba(46,90,71,0.08); color: var(--color-status-jade); }
  .ct-info-card__icon--terracotta { background: rgba(217,148,65,0.08); color: var(--color-status-terracotta); }
  .ct-info-card__title {
    font-size: 14px;
    font-weight: 900;
    margin: 0 0 4px;
    letter-spacing: -0.01em;
  }
  .ct-info-card__body {
    font-size: 13px;
    font-weight: 500;
    color: var(--color-text-pebble);
    line-height: 1.55;
    margin: 0 0 6px;
  }
  .ct-info-card__body strong { font-weight: 800; color: var(--color-text-ink); }
  .ct-info-card__link {
    font-size: 13px;
    font-weight: 800;
    color: var(--color-brand-persimmon);
    text-decoration: underline;
    text-underline-offset: 2px;
  }

  .ct-help-link {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-pebble);
    padding: 14px 16px;
    background: var(--color-field-mist);
    border-radius: 12px;
  }
  .ct-help-link svg { flex-shrink: 0; color: var(--color-text-pebble); }
  .ct-help-link a {
    color: var(--color-brand-persimmon);
    font-weight: 700;
    text-decoration: underline;
    text-underline-offset: 2px;
  }

  @media (max-width: 860px) {
    .ct-main__inner {
      grid-template-columns: 1fr;
    }
    .ct-form__row {
      grid-template-columns: 1fr;
    }
  }
  @media (max-width: 520px) {
    .ct-form-wrap { padding: 24px 18px; }
    .ct-hero { padding: 56px 20px 40px; }
    .ct-main { padding: 40px 20px 64px; }
  }
</style>
