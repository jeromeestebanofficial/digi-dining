<script lang="ts">
  import { onMount } from 'svelte';
  import { browser } from '$app/environment';
  import {
    getCurrencyOptionsCached,
    getFallbackCurrencyOptions,
    type CurrencyOption,
  } from '$lib/services/currency-list.service';

  let {
    id = '',
    value = $bindable(''),
    class: className = '',
    disabled = false,
    required = false,
    name = undefined as string | undefined,
    fieldError = false,
    /** Called after the selected ISO code changes (staff display currency, forms, etc.). */
    onSelectChange = undefined as ((code: string) => void) | undefined,
    onValueChange = undefined as ((code: string) => void) | undefined,
  }: {
    id?: string;
    value?: string;
    class?: string;
    disabled?: boolean;
    required?: boolean;
    name?: string;
    /** Maps to `class:error` for field validation styling used on app forms. */
    fieldError?: boolean;
    onSelectChange?: (code: string) => void;
    onValueChange?: (code: string) => void;
  } = $props();

  let options = $state<CurrencyOption[]>([]);
  let loading = $state(true);

  onMount(() => {
    if (!browser) {
      loading = false;
      return;
    }
    void getCurrencyOptionsCached(fetch)
      .then((o) => {
        options = o;
      })
      .catch(() => {
        options = getFallbackCurrencyOptions();
      })
      .finally(() => {
        loading = false;
      });
  });

  const hasValueInList = $derived(
    value != null && value !== '' && options.some((o) => o.code === String(value).toUpperCase()),
  );

  function onChange(e: Event) {
    const raw = (e.currentTarget as HTMLSelectElement).value;
    const code = raw.toUpperCase();
    value = code;
    onSelectChange?.(code);
    onValueChange?.(code);
  }
</script>

{#if loading && options.length === 0}
  <select {id} {name} bind:value class={className} class:error={fieldError} disabled>
    <option value={value}>{value ? `${value} — …` : 'Loading currencies…'}</option>
  </select>
{:else}
  <select
    {id}
    {name}
    bind:value
    class={className}
    class:error={fieldError}
    {disabled}
    {required}
    aria-busy={loading}
    onchange={onChange}
  >
    {#if !required}
      <option value="">— Select —</option>
    {/if}
    {#if value && !hasValueInList}
      <option value={value}>{value} (current)</option>
    {/if}
    {#each options as o (o.code)}
      <option value={o.code}>{o.code} — {o.name}</option>
    {/each}
  </select>
{/if}
