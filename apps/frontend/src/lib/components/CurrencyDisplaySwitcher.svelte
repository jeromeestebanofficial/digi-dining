<script lang="ts">
  import { onMount } from 'svelte';
  import { fly, fade } from 'svelte/transition';
  import { activeBranch } from '$lib/stores/branch.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
  import CurrencySelect from '$lib/components/ui/CurrencySelect.svelte';
  import {
    hydrateDisplayCurrencyFromStorage,
    setDisplayCurrencyOverride,
    displayCurrencyOverride,
    subscribeFxRateAutoRefresh,
  } from '$lib/stores/money-display.store';

  let open = false;

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  /** Keeps the dropdown in sync with branch + persisted override. */
  $: selectValue = ($displayCurrencyOverride ?? branchCurrency) || 'USD';

  function onSelectChange(code: string) {
    if (!code || !/^[A-Za-z]{3}$/.test(code)) return;
    const u = code.toUpperCase();
    if (u === branchCurrency) {
      setDisplayCurrencyOverride(null);
    } else {
      setDisplayCurrencyOverride(u);
    }
  }

  onMount(() => {
    hydrateDisplayCurrencyFromStorage();
    const unsub = subscribeFxRateAutoRefresh();
    return unsub;
  });

  function handleClickOutside(e: MouseEvent) {
    const target = e.target as HTMLElement;
    if (!target.closest('.currency-display-switcher')) open = false;
  }
</script>

<svelte:window on:click={handleClickOutside} />

<div class="currency-display-switcher" in:fly={{ y: 8, duration: 250 }}>
  <button
    class="cds-trigger"
    type="button"
    aria-label="Display currency"
    aria-haspopup="dialog"
    aria-expanded={open}
    on:click|stopPropagation={() => (open = !open)}
  >
    <svg class="cds-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
      <circle cx="12" cy="12" r="10"/>
      <path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>
    </svg>
  </button>

  {#if open}
    <div
      class="cds-dropdown"
      in:fly={{ y: -6, duration: 180 }}
      out:fade={{ duration: 100 }}
      role="dialog"
      aria-label="Display currency"
      tabindex="-1"
      on:pointerdown|stopPropagation
      on:keydown|stopPropagation
    >
      <div class="cds-dd-title">Display currency</div>
      <p class="cds-dd-hint">Prices are stored in {branchCurrency}. Shown amounts convert for reference.</p>
      <div class="cds-dd-select">
        <CurrencySelect
          id="cds-display-currency"
          value={selectValue}
          required
          onSelectChange={onSelectChange}
          class="cds-select"
        />
      </div>
    </div>
  {/if}
</div>

<style>
  @media print {
    .currency-display-switcher {
      display: none !important;
    }
  }

  .currency-display-switcher {
    position: relative;
    z-index: 1;
  }

  .cds-trigger {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 9px 16px;
    min-height: 44px;
    background: linear-gradient(165deg, var(--color-nav-slate) 0%, var(--color-nav-slate-deep) 100%);
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 999px;
    cursor: pointer;
    font-family: inherit;
    color: var(--color-text-inverse);
    transition: background 0.18s ease, filter 0.18s ease;
  }
  .cds-trigger:hover {
    background: linear-gradient(165deg, var(--color-nav-slate-deep) 0%, #141c24 100%);
    filter: brightness(1.04);
  }

  .cds-icon {
    color: var(--color-brand-persimmon);
    flex-shrink: 0;
  }

  .cds-chev {
    color: rgba(255, 255, 255, 0.35);
    flex-shrink: 0;
    transition: transform 0.2s;
  }
  .cds-chev-open {
    transform: rotate(180deg);
  }

  .cds-dropdown {
    position: absolute;
    bottom: calc(100% + 8px);
    top: auto;
    left: 0;
    min-width: 280px;
    max-width: min(92vw, 320px);
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
    box-shadow: 0 12px 40px rgba(0, 0, 0, 0.12);
    padding: 10px 12px 12px;
    overflow: hidden;
  }

  .cds-dd-title {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    padding: 8px 2px 6px;
  }

  .cds-dd-hint {
    margin: 0 0 10px;
    font-size: 11px;
    font-weight: 600;
    line-height: 1.45;
    color: rgba(26, 26, 26, 0.55);
    padding: 0 2px;
  }

  .cds-dd-select :global(.cds-select) {
    width: 100%;
    padding: 10px 12px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    font-size: 13px;
    font-weight: 700;
    font-family: inherit;
    background: var(--color-surface-pure);
    color: var(--color-text-ink);
  }

  @media (max-width: 640px) {
    .cds-trigger {
      padding: 8px 12px;
      min-height: 42px;
    }
  }
</style>
