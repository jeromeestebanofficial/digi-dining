<script lang="ts">
  import { goto } from '$app/navigation';
  import { browser } from '$app/environment';
  import { onMount } from 'svelte';

  export let code: string = '404';
  export let title: string = 'Page not found';
  export let message: string = 'The page you requested is unavailable.';
  export let backHref: string = '/dashboard';
  export let backLabel: string = 'Go Back';
  /** Secondary action (default: app dashboard). Use `/` + "Home" for public / tenant errors. */
  export let homeHref: string = '/dashboard';
  export let homeLabel: string = 'Dashboard';

  let browserOnline = browser ? navigator.onLine : true;

  onMount(() => {
    if (!browser) return;
    const sync = () => {
      browserOnline = navigator.onLine;
    };
    window.addEventListener('online', sync);
    window.addEventListener('offline', sync);
    return () => {
      window.removeEventListener('online', sync);
      window.removeEventListener('offline', sync);
    };
  });

  function goBack() {
    if (!browser) return;

    const nav = (
      window as Window & {
        navigation?: { canGoBack?: boolean; back?: () => Promise<void> };
      }
    ).navigation;

    if (nav && nav.canGoBack === true && typeof nav.back === 'function') {
      void nav.back().catch(() => fallbackBack());
      return;
    }

    fallbackBack();
  }

  function fallbackBack() {
    if (window.history.length > 1) {
      window.history.back();
      return;
    }
    void goto(backHref);
  }

  /** Prefer cached fallback animation when offline so this page matches 403 UX without unpkg. */
  $: showExternal404Lottie = code === '404' && browserOnline;
</script>

<svelte:head>
  {#if showExternal404Lottie}
    <script
      src="https://unpkg.com/@lottiefiles/dotlottie-wc@0.9.10/dist/dotlottie-wc.js"
      type="module"
    ></script>
  {/if}
</svelte:head>

<section class="status-wrap" role="status" aria-live="polite">
  <div class="status-bg status-bg-a" aria-hidden="true"></div>
  <div class="status-bg status-bg-b" aria-hidden="true"></div>
  <div class="status-grid" aria-hidden="true"></div>

  <div class="status-content">
    <div class="status-animation-wrap">
      <div class="status-orbit" aria-hidden="true"></div>
      <div class="status-animation">
        {#if showExternal404Lottie}
          <dotlottie-wc
            src="https://lottie.host/1112aa2a-d94a-4459-b9d1-072e00da6370/9gorB8zOBK.lottie"
            style="width: 100%; height: 100%"
            autoplay
            loop
          ></dotlottie-wc>
        {:else}
          <div class="status-fallback-anim" aria-hidden="true">
            <span class="status-pulse"></span>
            <span class="status-pulse status-pulse-delay"></span>
            <span class="status-core"></span>
          </div>
        {/if}
      </div>
    </div>

    <div class="status-code">{code}</div>
    <h1 class="status-title">{title}</h1>
    <p class="status-message">{message}</p>

    <div class="status-actions">
      <button type="button" class="btn-back" on:click={goBack}>{backLabel}</button>
      <a class="btn-home" href={homeHref}>{homeLabel}</a>
    </div>
  </div>
</section>

<style>
  .status-wrap {
    position: relative;
    overflow: hidden;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: clamp(24px, 5vh, 52px) 24px;
    background: linear-gradient(160deg, #f6f2ea 0%, #f2ece2 34%, #ece6db 100%);
  }
  .status-bg {
    position: absolute;
    border-radius: 999px;
    filter: blur(8px);
    opacity: 0.75;
    pointer-events: none;
  }
  .status-bg-a {
    width: min(48vw, 520px);
    height: min(48vw, 520px);
    left: -12vw;
    top: -14vh;
    background: radial-gradient(circle, rgba(227, 66, 52, 0.22) 0%, rgba(227, 66, 52, 0) 68%);
    animation: floatA 13s ease-in-out infinite;
  }
  .status-bg-b {
    width: min(42vw, 460px);
    height: min(42vw, 460px);
    right: -10vw;
    bottom: -12vh;
    background: radial-gradient(circle, rgba(15, 23, 42, 0.18) 0%, rgba(15, 23, 42, 0) 70%);
    animation: floatB 15s ease-in-out infinite;
  }
  .status-grid {
    position: absolute;
    inset: 0;
    pointer-events: none;
    opacity: 0.18;
    background-image:
      linear-gradient(to right, rgba(15, 23, 42, 0.09) 1px, transparent 1px),
      linear-gradient(to bottom, rgba(15, 23, 42, 0.09) 1px, transparent 1px);
    background-size: 46px 46px;
    mask-image: radial-gradient(circle at center, black 35%, transparent 100%);
  }
  .status-content {
    position: relative;
    z-index: 2;
    width: min(920px, 100%);
    text-align: center;
  }
  .status-animation-wrap {
    position: relative;
    width: min(440px, 84vw);
    margin: 0 auto 14px;
  }
  .status-orbit {
    position: absolute;
    inset: 0;
    border-radius: 999px;
    border: 1px dashed rgba(26, 26, 26, 0.22);
    border-top-color: rgba(227, 66, 52, 0.72);
    border-bottom-color: rgba(15, 23, 42, 0.52);
    animation: spin 7s linear infinite;
  }
  .status-animation {
    width: 100%;
    aspect-ratio: 1 / 1;
    border-radius: 999px;
    overflow: visible;
    background: transparent;
    box-shadow: none;
    display: grid;
    place-items: center;
  }
  .status-animation :global(canvas),
  .status-animation :global(svg) {
    width: 100% !important;
    height: 100% !important;
    display: block;
  }
  .status-fallback-anim {
    position: relative;
    width: 100%;
    height: 100%;
    display: grid;
    place-items: center;
  }
  .status-pulse {
    position: absolute;
    width: 68%;
    height: 68%;
    border-radius: 999px;
    border: 2px solid rgba(200, 55, 42, 0.24);
    animation: pulseRing 2.2s ease-out infinite;
  }
  .status-pulse-delay {
    animation-delay: 1.1s;
  }
  .status-core {
    width: 26%;
    height: 26%;
    border-radius: 999px;
    background: radial-gradient(circle, rgba(200, 55, 42, 0.9) 0%, rgba(200, 55, 42, 0.4) 68%, rgba(200, 55, 42, 0) 100%);
    box-shadow: 0 0 40px rgba(200, 55, 42, 0.32);
  }
  .status-code {
    font-size: clamp(2.2rem, 1.55rem + 2.45vw, 3.9rem);
    font-weight: 900;
    color: #c8372a;
    letter-spacing: -0.04em;
    text-shadow: 0 2px 0 rgba(255, 255, 255, 0.75);
  }
  .status-title {
    margin: 6px 0 8px;
    font-size: clamp(1.25rem, 1rem + 1vw, 2rem);
    font-weight: 900;
    color: var(--color-nav-slate-deep, #0f172a);
  }
  .status-message {
    margin: 0;
    color: rgba(26, 26, 26, 0.65);
    font-size: clamp(14px, 13px + 0.22vw, 16px);
    font-weight: 600;
    line-height: 1.55;
  }
  .status-actions {
    margin-top: 20px;
    display: flex;
    gap: 12px;
    justify-content: center;
    flex-wrap: wrap;
  }
  .btn-back,
  .btn-home {
    min-height: 46px;
    border-radius: 12px;
    border: 1px solid transparent;
    padding: 0 18px;
    font-family: inherit;
    font-weight: 900;
    font-size: 13px;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: transform 0.18s ease, box-shadow 0.18s ease, filter 0.18s ease;
  }
  .btn-back {
    color: #fff;
    background: linear-gradient(135deg, #e34234 0%, #cc3326 100%);
    box-shadow: 0 12px 26px rgba(227, 66, 52, 0.33);
  }
  .btn-home {
    color: #0f172a;
    background: rgba(255, 255, 255, 0.65);
    border-color: rgba(15, 23, 42, 0.15);
    box-shadow: 0 8px 20px rgba(15, 23, 42, 0.1);
  }
  .btn-back:hover,
  .btn-home:hover {
    transform: translateY(-1px);
    filter: brightness(1.02);
  }
  .btn-back:active,
  .btn-home:active {
    transform: translateY(0);
  }

  @keyframes spin {
    to { transform: rotate(360deg); }
  }
  @keyframes floatA {
    0%, 100% { transform: translate(0, 0); }
    50% { transform: translate(12px, 18px); }
  }
  @keyframes floatB {
    0%, 100% { transform: translate(0, 0); }
    50% { transform: translate(-16px, -12px); }
  }
  @keyframes pulseRing {
    0% { transform: scale(0.8); opacity: 0.9; }
    100% { transform: scale(1.25); opacity: 0; }
  }

  @media (max-width: 640px) {
    .status-animation-wrap {
      width: min(360px, 88vw);
      margin-bottom: 10px;
    }
    .status-actions {
      width: 100%;
      display: grid;
      grid-template-columns: 1fr;
    }
    .btn-back, .btn-home {
      width: 100%;
    }
  }
</style>

