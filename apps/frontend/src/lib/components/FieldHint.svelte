<script lang="ts">
  import { fade } from 'svelte/transition';

  /** Explanation for new users (keep concise). */
  export let text: string;

  let open = false;
  let wrap: HTMLSpanElement;

  function onDocClick(e: MouseEvent) {
    if (!open) return;
    const t = e.target as Node;
    if (wrap && !wrap.contains(t)) open = false;
  }
</script>

<svelte:window on:click={onDocClick} />

<span class="fh" bind:this={wrap}>
  <button
    type="button"
    class="fh__btn"
    aria-label="About this field"
    aria-expanded={open}
    on:click|stopPropagation={() => (open = !open)}
  >
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
      <circle cx="12" cy="12" r="10" />
      <path d="M12 16v-4M12 8h.01" />
    </svg>
  </button>
  {#if open}
    <div class="fh__pop" role="tooltip" transition:fade={{ duration: 140 }} on:pointerdown|stopPropagation>
      {text}
    </div>
  {/if}
</span>

<style>
  .fh {
    position: relative;
    display: inline-flex;
    vertical-align: middle;
    margin-left: 6px;
  }
  .fh__btn {
    width: 28px;
    height: 28px;
    border-radius: 999px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    color: var(--color-text-pebble);
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    transition: background 0.15s, border-color 0.15s, color 0.15s;
    padding: 0;
    font: inherit;
  }
  .fh__btn:hover,
  .fh__btn[aria-expanded='true'] {
    border-color: color-mix(in srgb, var(--color-brand-persimmon) 45%, var(--color-stroke-sand));
    color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 8%, var(--color-surface-pure));
  }
  .fh__pop {
    position: absolute;
    z-index: 100;
    left: 0;
    top: calc(100% + 8px);
    width: min(300px, calc(100vw - 48px));
    padding: 12px 14px;
    border-radius: 14px;
    background: var(--color-nav-slate);
    color: var(--color-text-inverse);
    font-size: var(--text-xs);
    font-weight: 600;
    line-height: 1.45;
    box-shadow: 0 12px 36px rgba(15, 23, 42, 0.22);
    text-align: left;
  }
</style>
