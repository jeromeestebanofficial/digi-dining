<script lang="ts">
  import {
    filterPages,
    filterFunctions,
    findFeedbackPage,
    type FeedbackFunctionOption,
    type FeedbackPageOption,
  } from '$lib/config/feedback-locations.config';

  interface Props {
    pathname: string;
    pageId: string;
    functionId: string;
  }

  let { pathname, pageId = $bindable(''), functionId = $bindable('') }: Props = $props();

  let pageQuery = $state('');
  let fnQuery = $state('');
  let pageOpen = $state(false);
  let fnOpen = $state(false);

  const filteredPages = $derived(filterPages(pageQuery));
  const filteredFns = $derived(filterFunctions(pageId || null, fnQuery));
  const selectedPageLabel = $derived.by(() => {
    const p = pageId ? findFeedbackPage(pageId) : undefined;
    return p?.label ?? '';
  });
  const selectedFnLabel = $derived.by(() => {
    const p = pageId ? findFeedbackPage(pageId) : undefined;
    const fn = p?.functions.find((f) => f.id === functionId);
    return fn?.label ?? '';
  });
  const selectedSummary = $derived.by(() => {
    const p = pageId ? findFeedbackPage(pageId) : undefined;
    const fn = p?.functions.find((f) => f.id === functionId);
    if (!p || !fn) return '';
    return `${p.label} → ${fn.label}`;
  });

  function pickPage(p: FeedbackPageOption) {
    pageId = p.id;
    functionId = p.functions[0]?.id ?? '';
    pageQuery = '';
    pageOpen = false;
    fnQuery = '';
  }

  function pickFn(fn: FeedbackFunctionOption) {
    functionId = fn.id;
    fnQuery = '';
    fnOpen = false;
  }
</script>

<div class="fb-loc">
  <span class="fb-loc-title">Where in the app?</span>
  <p class="fb-loc-hint">Choose the screen and the feature (both lists are searchable). Current route: <code>{pathname}</code></p>

  {#if selectedSummary}
    <p class="fb-selected" role="status">{selectedSummary}</p>
  {/if}

  <div class="fb-combo">
    <label class="fb-loc-block" for="fb-page-q">
      Page / area
      {#if selectedPageLabel}
        <span class="fb-pill">Selected</span>
      {/if}
    </label>
    <input
      id="fb-page-q"
      class="fb-input"
      type="search"
      placeholder={selectedPageLabel || 'Type to search pages…'}
      autocomplete="off"
      bind:value={pageQuery}
      onfocus={() => (pageOpen = true)}
      oninput={() => (pageOpen = true)}
    />
    {#if selectedPageLabel}
      <p class="fb-field-selected">Selected page: <strong>{selectedPageLabel}</strong></p>
    {/if}
    {#if pageOpen}
      <ul class="fb-list" role="listbox">
        {#each filteredPages as p (p.id)}
          <li>
            <button type="button" class="fb-list-item" class:active={pageId === p.id} onclick={() => pickPage(p)}>
              <span class="fb-list-title">{p.label}</span>
              <span class="fb-list-sub">{p.pathPrefix ? p.pathPrefix : '—'}</span>
            </button>
          </li>
        {/each}
        {#if filteredPages.length === 0}
          <li class="fb-list-empty">No matches</li>
        {/if}
      </ul>
    {/if}
  </div>

  <div class="fb-combo">
    <label class="fb-loc-block" for="fb-fn-q">
      Function on this page
      {#if selectedFnLabel}
        <span class="fb-pill">Selected</span>
      {/if}
    </label>
    <input
      id="fb-fn-q"
      class="fb-input"
      type="search"
      placeholder={selectedFnLabel || 'Type to search functions…'}
      autocomplete="off"
      bind:value={fnQuery}
      onfocus={() => (fnOpen = true)}
      oninput={() => (fnOpen = true)}
      disabled={!pageId}
    />
    {#if selectedFnLabel}
      <p class="fb-field-selected">Selected function: <strong>{selectedFnLabel}</strong></p>
    {/if}
    {#if fnOpen && pageId}
      <ul class="fb-list" role="listbox">
        {#each filteredFns as fn (fn.id)}
          <li>
            <button type="button" class="fb-list-item" class:active={functionId === fn.id} onclick={() => pickFn(fn)}>
              {fn.label}
            </button>
          </li>
        {/each}
        {#if filteredFns.length === 0}
          <li class="fb-list-empty">No matches</li>
        {/if}
      </ul>
    {/if}
  </div>

  <button type="button" class="fb-close-lists" onclick={() => { pageOpen = false; fnOpen = false; }}>Collapse lists</button>
</div>

<style>
  .fb-loc {
    margin-bottom: 14px;
    padding: 10px;
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.68);
    border: 1px solid rgba(26, 26, 26, 0.07);
  }

  .fb-loc-title {
    display: block;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(26, 26, 26, 0.45);
    margin-bottom: 4px;
  }

  .fb-loc-block {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: rgba(26, 26, 26, 0.45);
    margin-bottom: 6px;
  }
  .fb-pill {
    display: inline-flex;
    align-items: center;
    border-radius: 999px;
    padding: 2px 8px;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #1a1a1a;
    background: rgba(227, 66, 52, 0.16);
    border: 1px solid rgba(227, 66, 52, 0.28);
  }

  .fb-loc-hint {
    margin: 0 0 10px;
    font-size: 11px;
    font-weight: 600;
    color: rgba(26, 26, 26, 0.45);
    line-height: 1.35;
  }

  .fb-loc-hint code {
    font-size: 10px;
    word-break: break-all;
  }

  .fb-selected {
    margin: 0 0 10px;
    padding: 8px 10px;
    border-radius: 12px;
    background: rgba(14, 165, 233, 0.08);
    border: 1px solid rgba(14, 165, 233, 0.2);
    font-size: 12px;
    font-weight: 800;
    color: #0c4a6e;
  }
  .fb-field-selected {
    margin: 6px 2px 0;
    font-size: 11px;
    font-weight: 700;
    color: rgba(26, 26, 26, 0.62);
  }
  .fb-field-selected strong {
    color: #1a1a1a;
    font-weight: 800;
  }

  .fb-combo {
    position: relative;
    margin-bottom: 10px;
  }

  .fb-input {
    width: 100%;
    box-sizing: border-box;
    border-radius: 12px;
    border: 1px solid rgba(26, 26, 26, 0.12);
    padding: 10px 12px;
    font-size: 13px;
    font-family: inherit;
    background: var(--color-field-mist, #f5f3f0);
    color: #1a1a1a;
    transition: border-color 0.15s ease, background 0.15s ease;
  }
  .fb-input:focus {
    outline: none;
    border-color: rgba(227, 66, 52, 0.5);
    background: rgba(255, 255, 255, 0.96);
  }

  .fb-input:disabled {
    opacity: 0.55;
  }

  .fb-list {
    list-style: none;
    margin: 6px 0 0;
    padding: 4px 0;
    max-height: 160px;
    overflow: auto;
    border-radius: 12px;
    border: 1px solid rgba(26, 26, 26, 0.1);
    background: rgba(255, 255, 255, 0.96);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.08);
    z-index: 2;
  }

  .fb-list-item {
    width: 100%;
    text-align: left;
    padding: 8px 12px;
    border: none;
    background: transparent;
    cursor: pointer;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    color: #1a1a1a;
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .fb-list-item:hover,
  .fb-list-item.active {
    background: rgba(227, 66, 52, 0.12);
  }

  .fb-list-title {
    font-weight: 800;
  }

  .fb-list-sub {
    font-size: 10px;
    font-weight: 600;
    color: rgba(26, 26, 26, 0.45);
  }

  .fb-list-empty {
    padding: 10px 12px;
    font-size: 12px;
    color: rgba(26, 26, 26, 0.45);
  }

  .fb-close-lists {
    margin-top: 4px;
    padding: 0;
    border: none;
    background: none;
    font-size: 11px;
    font-weight: 800;
    color: #e34234;
    cursor: pointer;
    text-decoration: underline;
    font-family: inherit;
  }
</style>
