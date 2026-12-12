<script lang="ts">
  import { onMount } from 'svelte';
  import { browser } from '$app/environment';
  import {
    getCountryOptionsCached,
    getFallbackCountryOptions,
    type CountryOption,
  } from '$lib/services/country-list.service';

  let {
    id = '',
    value = $bindable(''),
    class: className = '',
    disabled = false,
    required = false,
    name = undefined as string | undefined,
    fieldError = false,
    /** Called after the user changes selection (e.g. apply timezone/currency defaults). */
    onValueChange = undefined as ((code: string) => void) | undefined,
  }: {
    id?: string;
    value?: string;
    class?: string;
    disabled?: boolean;
    required?: boolean;
    name?: string;
    fieldError?: boolean;
    onValueChange?: (code: string) => void;
  } = $props();

  let options = $state<CountryOption[]>([]);
  let loading = $state(true);

  onMount(() => {
    if (!browser) {
      loading = false;
      return;
    }
    void getCountryOptionsCached(fetch)
      .then((o) => {
        options = o;
      })
      .catch(() => {
        options = getFallbackCountryOptions();
      })
      .finally(() => {
        loading = false;
      });
  });

  const hasValueInList = $derived(
    value != null &&
      value !== '' &&
      options.some((o) => o.code === String(value).toUpperCase()),
  );

  function onChange(e: Event) {
    const raw = (e.currentTarget as HTMLSelectElement).value;
    const v = raw.toUpperCase();
    value = v;
    onValueChange?.(v);
  }
</script>

{#if loading && options.length === 0}
  <select {id} {name} bind:value class={className} class:error={fieldError} disabled>
    <option value={value}>{value ? `${value} — …` : 'Loading countries…'}</option>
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
