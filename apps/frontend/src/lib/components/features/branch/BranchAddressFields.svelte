<script lang="ts">
  import CountrySelect from '$lib/components/ui/CountrySelect.svelte';
  import BranchLocationPicker from '$lib/components/features/branch/BranchLocationPicker.svelte';
  import { getCityOptions, getStateOptions, type GeodataOption } from '$lib/services/geodata-list.service';
  import { getCountryOptionsCached } from '$lib/services/country-list.service';

  let {
    idPrefix = 'branch-address',
    country = $bindable(''),
    state: province = $bindable(''),
    city = $bindable(''),
    address = $bindable(''),
    latitude = $bindable<number | null>(null),
    longitude = $bindable<number | null>(null),
    locationNotes = $bindable(''),
    countryError = '',
    stateError = '',
    cityError = '',
    locationError = '',
  }: {
    idPrefix?: string;
    country?: string;
    state?: string;
    city?: string;
    address?: string;
    latitude?: number | null;
    longitude?: number | null;
    locationNotes?: string;
    countryError?: string;
    stateError?: string;
    cityError?: string;
    locationError?: string;
  } = $props();

  let stateOptions = $state([] as GeodataOption[]);
  let cityOptions = $state([] as GeodataOption[]);
  let geodataError = $state('');
  let isLoadingStates = $state(false);
  let isLoadingCities = $state(false);
  let isGeocoding = $state(false);
  let geoTimer: ReturnType<typeof setTimeout> | null = null;
  let lastGeoKey = '';
  let stateLoadSeq = 0;
  let cityLoadSeq = 0;
  let lastHydratedCountry = '';

  const hasCountry = $derived(country.trim().length === 2);
  const hasState = $derived(province.trim().length > 0);

  async function loadStates(countryCode = country) {
    const normalizedCountry = countryCode.trim().toUpperCase();
    if (!normalizedCountry) {
      stateOptions = [];
      cityOptions = [];
      province = '';
      city = '';
      return;
    }
    country = normalizedCountry;
    const seq = ++stateLoadSeq;
    isLoadingStates = true;
    geodataError = '';
    try {
      const nextStates = await getStateOptions(normalizedCountry, fetch);
      if (seq !== stateLoadSeq) return;
      stateOptions = nextStates;
      // Keep persisted edit values visible even when provider labels differ.
      if (province && !stateOptions.some((opt) => opt.value === province)) {
        stateOptions = [{ value: province, label: province }, ...stateOptions];
      }
      await loadCities(normalizedCountry, province);
    } catch {
      if (seq !== stateLoadSeq) return;
      stateOptions = [];
      cityOptions = [];
      geodataError = 'Unable to load states/cities right now.';
    } finally {
      if (seq === stateLoadSeq) isLoadingStates = false;
    }
  }

  async function loadCities(countryCode = country, stateName = province) {
    const normalizedCountry = countryCode.trim().toUpperCase();
    const normalizedState = stateName.trim();
    if (!normalizedCountry || !normalizedState) {
      cityOptions = [];
      return;
    }
    const seq = ++cityLoadSeq;
    isLoadingCities = true;
    geodataError = '';
    try {
      const nextCities = await getCityOptions(normalizedCountry, normalizedState, fetch);
      if (seq !== cityLoadSeq) return;
      cityOptions = nextCities;
      if (city && !cityOptions.some((opt) => opt.value === city)) {
        cityOptions = [{ value: city, label: city }, ...cityOptions];
      }
    } catch {
      if (seq !== cityLoadSeq) return;
      cityOptions = [];
      geodataError = 'Unable to load city options right now.';
    } finally {
      if (seq === cityLoadSeq) isLoadingCities = false;
    }
  }

  async function geocodeSelection() {
    if (!country) return;
    const countries = await getCountryOptionsCached(fetch);
    const countryName = countries.find((c) => c.code === country)?.name ?? country;
    const query = [city, province, countryName].filter((v) => v && v.trim()).join(', ');
    const key = `${country}|${province}|${city}`.toLowerCase();
    if (!query || key === lastGeoKey) return;

    isGeocoding = true;
    try {
      const res = await fetch(
        `https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=${encodeURIComponent(query)}`,
        { headers: { Accept: 'application/json' } },
      );
      if (!res.ok) return;
      const rows = (await res.json()) as Array<{ lat?: string; lon?: string; display_name?: string }>;
      const hit = rows[0];
      if (!hit?.lat || !hit?.lon) return;
      latitude = Number(Number.parseFloat(hit.lat).toFixed(7));
      longitude = Number(Number.parseFloat(hit.lon).toFixed(7));
      if (!address.trim() && hit.display_name) address = hit.display_name;
      lastGeoKey = key;
    } finally {
      isGeocoding = false;
    }
  }

  function queueGeocode() {
    if (geoTimer) clearTimeout(geoTimer);
    geoTimer = setTimeout(() => {
      void geocodeSelection();
    }, 350);
  }

  $effect(() => {
    if (country) queueGeocode();
  });

  $effect(() => {
    const normalizedCountry = country.trim().toUpperCase();
    if (!normalizedCountry) {
      lastHydratedCountry = '';
      return;
    }
    if (normalizedCountry !== lastHydratedCountry) {
      lastHydratedCountry = normalizedCountry;
      void loadStates(normalizedCountry);
    }
  });
</script>

<div class="branch-address-fields">
  <div class="field">
    <label for={`${idPrefix}-country`}>Country (ISO2)</label>
    <CountrySelect
      id={`${idPrefix}-country`}
      bind:value={country}
      fieldError={!!countryError}
      required={false}
      onValueChange={(code) => {
        country = code;
        province = '';
        city = '';
        lastGeoKey = '';
        void loadStates(code);
      }}
    />
    {#if countryError}<span class="err-msg">{countryError}</span>{/if}
  </div>

  <div class="field" class:field-loading={isLoadingStates}>
    <label for={`${idPrefix}-state`}>State / Province</label>
    {#if stateOptions.length > 0}
      <select
        id={`${idPrefix}-state`}
        bind:value={province}
        disabled={isLoadingStates || !hasCountry}
        onchange={(event) => {
          const nextState = (event.currentTarget as HTMLSelectElement).value;
          province = nextState;
          city = '';
          lastGeoKey = '';
          void loadCities(country, nextState);
        }}
      >
        <option value="">Select state / province</option>
        {#each stateOptions as option}
          <option value={option.value}>{option.label}</option>
        {/each}
      </select>
    {:else}
      <input
        id={`${idPrefix}-state`}
        type="text"
        bind:value={province}
        placeholder={hasCountry ? 'Type state / province' : 'Select country first'}
        disabled={!hasCountry || isLoadingStates}
        onblur={() => {
          void loadCities(country, province);
        }}
      />
    {/if}
    {#if stateError}<span class="err-msg">{stateError}</span>{/if}
  </div>

  <div class="field" class:field-loading={isLoadingCities || isGeocoding}>
    <label for={`${idPrefix}-city`}>City</label>
    {#if cityOptions.length > 0}
      <select
        id={`${idPrefix}-city`}
        bind:value={city}
        disabled={!hasState || isLoadingCities}
        class:error={!!cityError}
        onchange={() => {
          void geocodeSelection();
        }}
      >
        <option value="">Select city</option>
        {#each cityOptions as option}
          <option value={option.value}>{option.label}</option>
        {/each}
      </select>
    {:else}
      <input
        id={`${idPrefix}-city`}
        type="text"
        bind:value={city}
        placeholder={hasState ? 'Type city' : 'Select state first'}
        class:error={!!cityError}
        disabled={!hasState || isLoadingCities}
        onblur={() => {
          void geocodeSelection();
        }}
      />
    {/if}
    {#if cityError}<span class="err-msg">{cityError}</span>{/if}
    {#if geodataError}<span class="err-msg">{geodataError}</span>{/if}
    {#if isGeocoding}<span class="hint">Updating map from selection...</span>{/if}
  </div>

  <BranchLocationPicker
    id={`${idPrefix}-location`}
    bind:latitude
    bind:longitude
    bind:address
    bind:city
    bind:country
    bind:locationNotes
    fieldError={locationError}
  />
</div>

<style>
  .branch-address-fields {
    display: flex;
    flex-direction: column;
    gap: var(--space-lg);
  }

  .field-loading {
    position: relative;
  }

  .field-loading::after {
    content: '';
    position: absolute;
    right: 14px;
    top: 38px;
    width: 14px;
    height: 14px;
    border: 2px solid rgba(26, 26, 26, 0.2);
    border-top-color: var(--color-brand-persimmon);
    border-radius: 50%;
    animation: spin 0.8s linear infinite;
  }

  .hint {
    margin-top: 4px;
    font-size: 12px;
    color: var(--color-text-pebble);
    font-weight: 700;
  }

  @keyframes spin {
    to {
      transform: rotate(360deg);
    }
  }
</style>
