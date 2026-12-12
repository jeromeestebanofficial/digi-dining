<script lang="ts">
  import { Map, Marker, TileLayer } from 'sveaflet';
  import type {
    LatLngExpression,
    LeafletEvent,
    LeafletMouseEvent,
    Map as LeafletMap,
    Marker as LeafletMarker,
  } from 'leaflet';
  import { geocodingService } from '$lib/services/geocoding.service';

  const DEFAULT_CENTER = [1.35, 103.82] as const;
  const REVERSE_GEOCODE_DELAY_MS = 550;

  let {
    id = 'branch-location-picker',
    latitude = $bindable<number | null>(null),
    longitude = $bindable<number | null>(null),
    address = $bindable(''),
    city = $bindable(''),
    country = $bindable(''),
    locationNotes = $bindable(''),
    fieldError = '',
    reverseGeocode = true,
    disabled = false,
  }: {
    id?: string;
    latitude?: number | null;
    longitude?: number | null;
    address?: string;
    city?: string;
    country?: string;
    locationNotes?: string;
    fieldError?: string;
    reverseGeocode?: boolean;
    disabled?: boolean;
  } = $props();

  let mapInstance = $state<LeafletMap>();
  let markerInstance = $state<LeafletMarker>();
  let geocodeStatus = $state<'idle' | 'loading' | 'success' | 'error'>('idle');
  let reverseTimer: ReturnType<typeof setTimeout> | null = null;
  let reverseSeq = 0;

  const hasPin = $derived(
    typeof latitude === 'number' &&
      Number.isFinite(latitude) &&
      typeof longitude === 'number' &&
      Number.isFinite(longitude),
  );
  const mapLat = $derived(hasPin ? Number(latitude) : DEFAULT_CENTER[0]);
  const mapLng = $derived(hasPin ? Number(longitude) : DEFAULT_CENTER[1]);
  const markerLatLng = $derived([mapLat, mapLng] as LatLngExpression);

  function setPin(lat: number, lng: number, shouldReverseGeocode = true): void {
    if (disabled) return;
    latitude = Number(lat.toFixed(7));
    longitude = Number(lng.toFixed(7));

    if (shouldReverseGeocode) {
      scheduleReverseGeocode(latitude, longitude);
    }
  }

  function scheduleReverseGeocode(lat: number, lng: number): void {
    if (!reverseGeocode) return;
    if (reverseTimer) clearTimeout(reverseTimer);
    reverseTimer = setTimeout(() => {
      void reverseLookup(lat, lng);
    }, REVERSE_GEOCODE_DELAY_MS);
  }

  async function reverseLookup(lat: number, lng: number): Promise<void> {
    const seq = ++reverseSeq;
    geocodeStatus = 'loading';
    try {
      const res = await geocodingService.reverse(lat, lng);
      if (seq !== reverseSeq) return;
      const data = res.data;
      if (data.address) address = data.address;
      if (data.city) city = data.city;
      if (data.country) country = data.country;
      geocodeStatus = 'success';
    } catch {
      if (seq !== reverseSeq) return;
      geocodeStatus = 'error';
    }
  }

  function onMapClick(event: LeafletMouseEvent): void {
    setPin(event.latlng.lat, event.latlng.lng);
  }

  function onMarkerDragEnd(event: LeafletEvent): void {
    const marker = event.target as LeafletMarker;
    const next = marker.getLatLng();
    setPin(next.lat, next.lng);
  }

  $effect(() => {
    if (!mapInstance || disabled) return;
    mapInstance.on('click', onMapClick);
    return () => {
      mapInstance?.off('click', onMapClick);
    };
  });

  $effect(() => {
    if (!markerInstance || disabled) return;
    markerInstance.on('dragend', onMarkerDragEnd);
    return () => {
      markerInstance?.off('dragend', onMarkerDragEnd);
    };
  });

  $effect(() => {
    if (!mapInstance) return;
    mapInstance.invalidateSize();
    if (hasPin) {
      mapInstance.setView([mapLat, mapLng], Math.max(mapInstance.getZoom(), 15));
    }
  });
</script>

<section class="branch-location-picker" aria-labelledby={`${id}-title`}>
  <div class="blp-head">
    <div>
      <h3 id={`${id}-title`}>Branch location</h3>
      <p>
        Pin your branch location on the map. This will be used so customers and staff can easily
        view and navigate to your branch location.
      </p>
    </div>
    {#if hasPin}
      <span class="blp-pill">Pinned</span>
    {:else}
      <span class="blp-pill blp-pill--warn">Pin required</span>
    {/if}
  </div>

  <div class="blp-map-wrap" class:blp-map-wrap--error={!!fieldError}>
    <Map
      options={{
        center: [mapLat, mapLng],
        zoom: hasPin ? 15 : 13,
        scrollWheelZoom: false,
      }}
      bind:instance={mapInstance}
    >
      <TileLayer
        url={'https://tile.openstreetmap.org/{z}/{x}/{y}.png'}
        options={{
          attribution:
            '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
        }}
      />
      {#if hasPin}
        <Marker
          latLng={markerLatLng}
          options={{
            draggable: !disabled,
          }}
          bind:instance={markerInstance}
        />
      {/if}
    </Map>
  </div>

  <div class="blp-meta">
    <div class="blp-coord">
      <span>Latitude</span>
      <strong>{hasPin ? latitude?.toFixed(7) : 'Not set'}</strong>
    </div>
    <div class="blp-coord">
      <span>Longitude</span>
      <strong>{hasPin ? longitude?.toFixed(7) : 'Not set'}</strong>
    </div>
    <div class="blp-status" aria-live="polite">
      {#if geocodeStatus === 'loading'}
        Resolving address...
      {:else if geocodeStatus === 'success'}
        Address updated from map pin.
      {:else if geocodeStatus === 'error'}
        Address lookup failed. You can edit the detected address manually.
      {:else}
        Click the map or drag the marker to adjust.
      {/if}
    </div>
  </div>

  {#if fieldError}
    <p class="blp-error">{fieldError}</p>
  {/if}

  <div class="blp-fields">
    <label for={`${id}-address`}>
      Detected address
      <textarea
        id={`${id}-address`}
        bind:value={address}
        rows="3"
        placeholder="Pin a location to detect the address, or type it here"
        {disabled}
      ></textarea>
    </label>
    <label for={`${id}-notes`}>
      Notes / Additional details
      <textarea
        id={`${id}-notes`}
        bind:value={locationNotes}
        rows="3"
        maxlength="500"
        placeholder="Floor, unit number, landmark, parking details..."
        {disabled}
      ></textarea>
    </label>
  </div>
</section>

<style>
  .branch-location-picker {
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }

  .blp-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--space-md);
  }

  .blp-head h3 {
    margin: 0 0 6px;
    color: var(--color-text-ink);
    font-size: var(--text-lg);
    font-weight: 900;
  }

  .blp-head p {
    margin: 0;
    color: var(--color-text-pebble);
    font-size: var(--text-sm);
    font-weight: 600;
    line-height: 1.5;
  }

  .blp-pill {
    flex-shrink: 0;
    border-radius: 999px;
    padding: 6px 10px;
    background: rgba(22, 163, 74, 0.1);
    color: #15803d;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  .blp-pill--warn {
    background: rgba(227, 66, 52, 0.1);
    color: var(--color-brand-persimmon);
  }

  .blp-map-wrap {
    min-height: 340px;
    overflow: hidden;
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-field-mist);
  }

  .blp-map-wrap--error {
    border-color: var(--color-error-fg);
  }

  .blp-map-wrap :global(.leaflet-container) {
    width: 100%;
    height: 340px;
    min-height: 340px;
    font-family: inherit;
  }

  .blp-meta {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--space-sm);
    align-items: stretch;
  }

  .blp-coord,
  .blp-status {
    border-radius: var(--radius-bento-sm);
    background: var(--color-field-mist);
    padding: 10px 12px;
  }

  .blp-coord span {
    display: block;
    color: var(--color-text-pebble);
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  .blp-coord strong {
    color: var(--color-text-ink);
    font-size: var(--text-sm);
    font-weight: 900;
  }

  .blp-status {
    grid-column: 1 / -1;
    color: var(--color-text-pebble);
    font-size: var(--text-sm);
    font-weight: 700;
  }

  .blp-error {
    margin: 0;
    color: var(--color-error-fg);
    font-size: var(--text-sm);
    font-weight: 800;
  }

  .blp-fields {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-md);
  }

  .blp-fields label {
    display: flex;
    flex-direction: column;
    gap: 8px;
    color: var(--color-text-pebble);
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  .blp-fields textarea {
    width: 100%;
    box-sizing: border-box;
    border: 1.5px solid transparent;
    border-radius: var(--radius-bento-sm);
    background: var(--color-field-mist);
    color: var(--color-text-ink);
    font: inherit;
    font-size: var(--text-sm);
    font-weight: 700;
    line-height: 1.45;
    min-height: 86px;
    padding: 12px 14px;
    resize: vertical;
    text-transform: none;
    letter-spacing: 0;
  }

  .blp-fields textarea:focus {
    outline: none;
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  @media (max-width: 760px) {
    .blp-head,
    .blp-fields {
      grid-template-columns: 1fr;
    }

    .blp-head {
      flex-direction: column;
    }

    .blp-meta {
      grid-template-columns: 1fr;
    }

    .blp-map-wrap,
    .blp-map-wrap :global(.leaflet-container) {
      min-height: 300px;
      height: 300px;
    }
  }
</style>
