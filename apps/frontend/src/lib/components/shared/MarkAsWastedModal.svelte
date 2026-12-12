<script lang="ts">
  import { createEventDispatcher } from 'svelte';
  import { fade, fly } from 'svelte/transition';

  export let open = false;
  /** When false, secondary control is labeled Cancel and dispatches `close` only. */
  export let showBack = true;

  const dispatch = createEventDispatcher<{
    close: void;
    back: void;
    continue: { mark_as_wasted: boolean };
  }>();

  let selected: boolean | null = null;

  $: if (open) selected = null;

  function pick(v: boolean) {
    selected = v;
  }

  function handleContinue() {
    if (selected === null) return;
    dispatch('continue', { mark_as_wasted: selected });
  }

  function overlayClick(e: MouseEvent) {
    if (e.target === e.currentTarget) dispatch('close');
  }
</script>

{#if open}
  <!-- Backdrop uses click-to-dismiss; dialog semantics live on the inner card. -->
  <!-- svelte-ignore a11y-click-events-have-key-events -->
  <div class="mw-overlay" transition:fade={{ duration: 160 }} on:click={overlayClick}>
    <div
      class="mw-card bento-item"
      transition:fly={{ y: 16, duration: 220 }}
      role="dialog"
      aria-modal="true"
      aria-labelledby="mw-title"
      tabindex="-1"
      on:click|stopPropagation
    >
      <h2 id="mw-title">Mark as Wasted?</h2>
      <p class="mw-lead">
        Ingredients were already consumed for this order. Should inventory stay deducted as waste, or return stock to
        counts?
      </p>
      <div class="mw-grid">
        <button
          type="button"
          class="mw-choice"
          class:mw-choice--on={selected === true}
          aria-pressed={selected === true}
          on:click={() => pick(true)}
        >
          <span class="mw-choice-title">Yes — mark as wasted</span>
          <span class="mw-choice-sub">Keep consumption; ledger as waste loss.</span>
        </button>
        <button
          type="button"
          class="mw-choice"
          class:mw-choice--on={selected === false}
          aria-pressed={selected === false}
          on:click={() => pick(false)}
        >
          <span class="mw-choice-title">No — return stock</span>
          <span class="mw-choice-sub">Restore quantities like a normal cancel/void.</span>
        </button>
      </div>
      <div class="mw-footer">
        {#if showBack}
          <button type="button" class="btn-soft" on:click={() => dispatch('back')}>Back</button>
        {:else}
          <button type="button" class="btn-soft" on:click={() => dispatch('close')}>Cancel</button>
        {/if}
        <button type="button" class="btn-danger" disabled={selected === null} on:click={handleContinue}>
          Continue
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  .mw-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.65);
    backdrop-filter: blur(10px);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 9200;
    padding: 20px;
    box-sizing: border-box;
  }
  .mw-card {
    width: 100%;
    max-width: 440px;
    padding: var(--space-xl);
    box-sizing: border-box;
    border-radius: var(--radius-bento-md, 16px);
    background: var(--color-surface-pure);
    border: 2px solid var(--color-stroke-sand);
  }
  .mw-card h2 {
    font-size: 22px;
    font-weight: 900;
    margin: 0 0 10px;
    color: var(--color-text-ink);
  }
  .mw-lead {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    font-weight: 600;
    line-height: 1.5;
    margin: 0 0 var(--space-md);
  }
  .mw-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
  }
  @media (max-width: 520px) {
    .mw-grid {
      grid-template-columns: 1fr;
    }
  }
  .mw-choice {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 6px;
    text-align: left;
    padding: var(--space-md);
    border-radius: var(--radius-bento-sm);
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    cursor: pointer;
    font-family: inherit;
    transition:
      border-color 0.15s ease,
      background 0.15s ease;
    min-height: 72px;
  }
  .mw-choice:hover {
    border-color: var(--color-brand-persimmon);
  }
  .mw-choice--on {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
    box-shadow: 0 0 0 1px var(--color-brand-persimmon);
  }
  .mw-choice-title {
    font-size: var(--text-sm);
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .mw-choice-sub {
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.35;
  }
  .mw-footer {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: var(--space-md);
    flex-wrap: wrap;
  }
</style>
