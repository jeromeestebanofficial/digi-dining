<script lang="ts">
  import {
    getFallbackTimezoneOptions,
    getTimezoneOptionsCached,
    type TimezoneOption,
  } from '$lib/services/timezone-list.service';

  let {
    id = '',
    value = $bindable(''),
    class: className = '',
    disabled = false,
    required = false,
    name = undefined as string | undefined,
    fieldError = false,
    onValueChange = undefined as ((timezone: string) => void) | undefined,
  }: {
    id?: string;
    value?: string;
    class?: string;
    disabled?: boolean;
    required?: boolean;
    name?: string;
    fieldError?: boolean;
    onValueChange?: (timezone: string) => void;
  } = $props();

  let options = $state<TimezoneOption[]>(getFallbackTimezoneOptions());

  $effect(() => {
    options = getTimezoneOptionsCached();
  });

  const hasValueInList = $derived(
    value != null && value !== '' && options.some((o) => o.value === String(value)),
  );

  function onChange(e: Event) {
    const nextValue = (e.currentTarget as HTMLSelectElement).value;
    value = nextValue;
    onValueChange?.(nextValue);
  }
</script>

<select
  {id}
  {name}
  bind:value
  class={className}
  class:error={fieldError}
  {disabled}
  {required}
  onchange={onChange}
>
  {#if !required}
    <option value="">— Select —</option>
  {/if}
  {#if value && !hasValueInList}
    <option value={value}>{value} (current)</option>
  {/if}
  {#each options as o (o.value)}
    <option value={o.value}>{o.label}</option>
  {/each}
</select>
