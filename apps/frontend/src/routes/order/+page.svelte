<script lang="ts">
  import { onMount, tick } from 'svelte';
  import { get } from 'svelte/store';
  import { page } from '$app/stores';
  import { fade, fly } from 'svelte/transition';
  import { APP_CONFIG } from '$lib/config/app.config';
  import {
    storefrontData,
    detectedSubdomain,
    detectedBranchSubdomain,
    type StorefrontData
  } from '$lib/stores/storefront.store';
  import { parseGuestTableParams } from '$lib/guest/session-key';
  import GuestOrderExperience from '$lib/components/guest/GuestOrderExperience.svelte';

  let loaded = false;
  let loadError = false;
  let data: StorefrontData | null = null;

  $: tableParams = parseGuestTableParams($page.url.searchParams);
  $: tableLabel = tableParams.table;
  $: guestSubdomain = $detectedSubdomain;
  $: guestBranchSubdomain = $detectedBranchSubdomain;

  onMount(() => {
    void (async () => {
      await tick();
      const sub = get(detectedSubdomain);
      const root = (APP_CONFIG.rootDomain ?? '').trim();
      if (!root || !sub) {
        loaded = true;
        loadError = !sub;
        data = get(storefrontData);
        return;
      }

      if (get(storefrontData)) {
        data = get(storefrontData);
        loaded = true;
        return;
      }

      try {
        const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');
        const url = new URL(`${api}/v1/storefront/${encodeURIComponent(sub)}`);
        if (guestBranchSubdomain) url.searchParams.set('branch_subdomain', guestBranchSubdomain);
        const res = await fetch(url.toString(), {
          headers: { Accept: 'application/json' },
        });
        if (res.ok) {
          data = await res.json();
        } else {
          loadError = true;
        }
      } catch {
        loadError = true;
      } finally {
        loaded = true;
      }
    })();
  });

  $: if ($storefrontData && !data) {
    data = $storefrontData;
  }
</script>

<svelte:head>
  <title>Order | DigiDining</title>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
  <meta name="theme-color" content="#E34234" />
</svelte:head>

{#if !loaded}
  <div class="go-load" in:fade={{ duration: 200 }}>
    <div class="go-load-head">
      <div class="go-load-logo sk-shimmer"></div>
      <div class="go-load-hist sk-shimmer"></div>
    </div>
    <div class="go-load-line sk-shimmer"></div>
    <div class="go-load-cats" aria-hidden="true">
      {#each { length: 5 } as _, i (i)}
        <div class="go-load-cat sk-shimmer"></div>
      {/each}
    </div>
    <div class="go-load-grid">
      {#each { length: 8 } as _, i (i)}
        <div class="go-load-card">
          <div class="go-load-img sk-shimmer"></div>
          <div class="go-load-text sk-shimmer"></div>
          <div class="go-load-text go-load-text--short sk-shimmer"></div>
        </div>
      {/each}
    </div>
  </div>
{:else if loadError || !data}
  <div class="go-miss" in:fly={{ y: 12, duration: 300 }}>
    <h1>Menu unavailable</h1>
    <p>Open this page from your restaurant&rsquo;s table QR link on the correct subdomain.</p>
  </div>
{:else}
  <GuestOrderExperience
    storefront={data}
    tableLabel={tableLabel}
    sessionToken={tableParams.sessionToken}
    apiSubdomain={guestSubdomain}
  />
{/if}

<style>
  .go-load {
    min-height: 100vh;
    padding: 24px 18px 120px;
    background: #faf9f7;
  }
  .go-load-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 16px;
    max-width: 960px;
    margin-left: auto;
    margin-right: auto;
  }
  .go-load-logo {
    height: 48px;
    flex: 1;
    max-width: 220px;
    border-radius: 12px;
  }
  .go-load-hist {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    flex-shrink: 0;
  }
  .go-load-line {
    height: 14px;
    width: 38%;
    max-width: 280px;
    border-radius: 8px;
    margin: 0 auto 18px;
  }
  .go-load-cats {
    display: flex;
    gap: 10px;
    overflow: hidden;
    max-width: 960px;
    margin: 0 auto 18px;
    padding: 0 2px;
  }
  .go-load-cat {
    flex: 0 0 auto;
    width: 148px;
    height: 96px;
    border-radius: 14px;
  }
  .go-load-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 12px;
    max-width: 960px;
    margin: 0 auto;
  }
  .go-load-card {
    background: #fff;
    border-radius: 16px;
    padding: 10px;
    border: 1px solid rgba(0, 0, 0, 0.06);
    box-shadow: 0 2px 12px rgba(15, 23, 42, 0.05);
  }
  .go-load-img {
    aspect-ratio: 4/3;
    border-radius: 12px;
  }
  .go-load-text {
    height: 11px;
    border-radius: 6px;
    margin-top: 10px;
  }
  .go-load-text--short {
    width: 52%;
    margin-top: 8px;
  }
  .sk-shimmer {
    background: linear-gradient(
      105deg,
      #ebe8e4 0%,
      #ebe8e4 38%,
      #f5f3f0 50%,
      #ebe8e4 62%,
      #ebe8e4 100%
    );
    background-size: 220% 100%;
    animation: shimmer 1.25s ease-in-out infinite;
  }
  @keyframes shimmer {
    0% {
      background-position: 120% 0;
    }
    100% {
      background-position: -120% 0;
    }
  }
  @media (prefers-reduced-motion: reduce) {
    .sk-shimmer {
      animation: none;
      opacity: 0.88;
    }
  }
  .go-miss {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 32px;
    text-align: center;
    background: #faf9f7;
    color: #1a1a1a;
  }
  .go-miss h1 {
    margin: 0 0 12px;
    font-size: 1.35rem;
    font-weight: 900;
  }
  .go-miss p {
    margin: 0;
    max-width: 420px;
    color: #6b7280;
    font-weight: 600;
    line-height: 1.5;
  }
</style>
