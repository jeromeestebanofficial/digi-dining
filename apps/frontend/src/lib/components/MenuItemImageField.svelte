<script lang="ts">
  import { tick, onDestroy, createEventDispatcher } from 'svelte';
  import { fade } from 'svelte/transition';
  import Cropper from 'cropperjs';
  import 'cropperjs/dist/cropper.css';
  import { menuService } from '$lib/services/menu.service';
  import { resolveMenuImageSrc } from '$lib/utils/menu-image';
  import FieldHint from '$lib/components/FieldHint.svelte';

  /** Storage path returned by the API (tenant/.../menu/....jpg). */
  export let path: string | null = null;

  /** Disable upload/remove while parent form is submitting. */
  export let disabled = false;

  const dispatch = createEventDispatcher<{ error: { message: string } }>();

  let fileInput: HTMLInputElement;
  let imageEl: HTMLImageElement;
  let cropper: Cropper | null = null;
  let showModal = false;
  let blobUrl: string | null = null;

  let brightnessPct = 100;
  let contrastPct = 100;
  let saturationPct = 100;

  type AspectKey = '1' | '43' | 'free';
  let aspectKey: AspectKey = '1';

  function aspectRatioFromKey(k: AspectKey): number | null {
    if (k === '1') return 1;
    if (k === '43') return 4 / 3;
    return null;
  }

  let uploading = false;

  /** API `url` — fallback when no local blob preview (e.g. edit screen loads path from API). */
  let lastUploadUrl: string | null = null;

  /**
   * Same idea as category modal `catImagePreview`: object URL of the image bytes we uploaded.
   * Guarantees the thumbnail works even when `/storage/...` or S3 URL resolution would fail.
   */
  let previewBlobUrl: string | null = null;

  $: displayUrl = previewBlobUrl ?? resolveMenuImageSrc(path, lastUploadUrl);

  function destroyCropper() {
    cropper?.destroy();
    cropper = null;
  }

  function onCropImgLoad() {
    destroyCropper();
    if (!imageEl || !blobUrl) return;
    const ar = aspectRatioFromKey(aspectKey);
    cropper = new Cropper(imageEl, {
      aspectRatio: ar === null ? NaN : ar,
      viewMode: 1,
      dragMode: 'move',
      autoCropArea: 0.92,
      responsive: true,
      background: false,
    });
  }

  async function onPickFile(e: Event) {
    const input = e.target as HTMLInputElement;
    const f = input.files?.[0];
    input.value = '';
    if (!f?.type.startsWith('image/')) {
      dispatch('error', { message: 'Please choose an image file (JPG, PNG, or WebP).' });
      return;
    }
    if (f.size > 5 * 1024 * 1024) {
      dispatch('error', { message: 'Image must be 5MB or smaller.' });
      return;
    }
    if (blobUrl) URL.revokeObjectURL(blobUrl);
    blobUrl = URL.createObjectURL(f);
    brightnessPct = 100;
    contrastPct = 100;
    saturationPct = 100;
    showModal = true;
    await tick();
  }

  function closeModal() {
    destroyCropper();
    showModal = false;
    if (blobUrl) {
      URL.revokeObjectURL(blobUrl);
      blobUrl = null;
    }
  }

  function setAspect(key: AspectKey) {
    aspectKey = key;
    if (!cropper) return;
    const ar = aspectRatioFromKey(key);
    cropper.setAspectRatio(ar === null ? NaN : ar);
  }

  function resetEnhance() {
    brightnessPct = 100;
    contrastPct = 100;
    saturationPct = 100;
  }

  function autoEnhance() {
    brightnessPct = 105;
    contrastPct = 108;
    saturationPct = 112;
  }

  function applyCanvasFilters(source: HTMLCanvasElement): HTMLCanvasElement {
    const out = document.createElement('canvas');
    out.width = source.width;
    out.height = source.height;
    const ctx = out.getContext('2d');
    if (!ctx) return source;
    ctx.filter = `brightness(${brightnessPct}%) contrast(${contrastPct}%) saturate(${saturationPct}%)`;
    ctx.drawImage(source, 0, 0);
    return out;
  }

  async function applyAndUpload() {
    if (!cropper || uploading) return;
    uploading = true;
    try {
      const raw = cropper.getCroppedCanvas({
        maxWidth: 1600,
        maxHeight: 1600,
        imageSmoothingQuality: 'high',
      });
      const canvas = applyCanvasFilters(raw);
      const blob = await new Promise<Blob | null>((res) =>
        canvas.toBlob((b) => res(b), 'image/jpeg', 0.88)
      );
      if (!blob) {
        dispatch('error', { message: 'Could not process the image.' });
        return;
      }
      const file = new File([blob], 'menu-item.jpg', { type: 'image/jpeg' });
      const prev = path;
      const up = await menuService.uploadImage(file);
      path = up.path;
      lastUploadUrl = up.url ?? null;
      if (previewBlobUrl) {
        URL.revokeObjectURL(previewBlobUrl);
        previewBlobUrl = null;
      }
      previewBlobUrl = URL.createObjectURL(blob);
      if (prev && prev !== up.path) {
        try {
          await menuService.deleteImage(prev);
        } catch {
          /* orphan file acceptable */
        }
      }
      closeModal();
    } catch (e) {
      dispatch('error', {
        message: e instanceof Error ? e.message : 'Upload failed. Try again.',
      });
    } finally {
      uploading = false;
    }
  }

  async function removeImage() {
    if (!path || disabled) return;
    const p = path;
    try {
      await menuService.deleteImage(p);
      path = null;
      lastUploadUrl = null;
      if (previewBlobUrl) {
        URL.revokeObjectURL(previewBlobUrl);
        previewBlobUrl = null;
      }
    } catch {
      dispatch('error', { message: 'Could not remove the image.' });
    }
  }

  onDestroy(() => {
    destroyCropper();
    if (blobUrl) URL.revokeObjectURL(blobUrl);
    if (previewBlobUrl) URL.revokeObjectURL(previewBlobUrl);
  });
</script>

<div class="mif">
  <input
    bind:this={fileInput}
    type="file"
    accept="image/jpeg,image/png,image/webp"
    class="mif__file"
    on:change={onPickFile}
  />

  {#if displayUrl}
    <div class="mif__preview bento-item">
      <img src={displayUrl} alt="" class="mif__thumb" />
      <div class="mif__actions">
        <button
          type="button"
          class="btn-outline"
          disabled={disabled}
          on:click={() => fileInput.click()}
        >
          Change photo
        </button>
        <button type="button" class="btn-text" disabled={disabled} on:click={removeImage}>
          Remove
        </button>
      </div>
    </div>
  {:else}
    <button
      type="button"
      class="mif__zone bento-item"
      disabled={disabled}
      on:click={() => fileInput.click()}
    >
      <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
        <rect x="3" y="3" width="18" height="18" rx="2" />
        <circle cx="8.5" cy="8.5" r="1.5" />
        <polyline points="21 15 16 10 5 21" />
      </svg>
      <span class="mif__zone-title">Upload item photo</span>
      <span class="mif__zone-meta">JPG, PNG, or WebP · max 5MB · crop & adjust before saving</span>
    </button>
  {/if}
</div>

{#if showModal && blobUrl}
  <div class="mif-modal" transition:fade={{ duration: 160 }}>
    <div class="mif-modal__backdrop" aria-hidden="true"></div>
    <div class="mif-modal__card bento-item" role="dialog" aria-modal="true" aria-labelledby="mif-dialog-title">
      <h2 id="mif-dialog-title" class="mif-modal__title">Crop &amp; enhance</h2>
      <p class="mif-modal__sub">Drag to frame the dish. Adjustments apply when you upload.</p>

      <div class="mif-crop-wrap">
        <img bind:this={imageEl} class="mif-crop-img" src={blobUrl} alt="" on:load={onCropImgLoad} />
      </div>

      <div class="mif-aspect" role="group" aria-label="Aspect ratio">
        <span class="mif-aspect__lbl">Shape</span>
        <div class="mif-aspect__btns">
          <button
            type="button"
            class="btn-outline btn--sm"
            class:active={aspectKey === '1'}
            on:click={() => setAspect('1')}
          >
            1:1
          </button>
          <button
            type="button"
            class="btn-outline btn--sm"
            class:active={aspectKey === '43'}
            on:click={() => setAspect('43')}
          >
            4:3
          </button>
          <button
            type="button"
            class="btn-outline btn--sm"
            class:active={aspectKey === 'free'}
            on:click={() => setAspect('free')}
          >
            Free
          </button>
        </div>
      </div>

      <div class="mif-enhance">
        <div class="mif-enhance__head">
          <span class="mif-enhance__title">Enhance</span>
          <FieldHint text="Brightness, contrast, and saturation are applied to the exported JPEG before upload. Use Auto for a quick boost, or reset to original values." />
        </div>
        <div class="mif-sliders">
          <label class="mif-sl">
            <span>Brightness <span class="mif-sl__val">{brightnessPct}%</span></span>
            <input type="range" min="70" max="130" bind:value={brightnessPct} />
          </label>
          <label class="mif-sl">
            <span>Contrast <span class="mif-sl__val">{contrastPct}%</span></span>
            <input type="range" min="80" max="140" bind:value={contrastPct} />
          </label>
          <label class="mif-sl">
            <span>Saturation <span class="mif-sl__val">{saturationPct}%</span></span>
            <input type="range" min="0" max="160" bind:value={saturationPct} />
          </label>
        </div>
        <div class="mif-enhance__actions">
          <button type="button" class="btn-text" on:click={resetEnhance}>Reset</button>
          <button type="button" class="btn-soft" on:click={autoEnhance}>Auto enhance</button>
        </div>
      </div>

      <div class="mif-modal__footer">
        <button type="button" class="btn-soft" disabled={uploading} on:click={closeModal}>Cancel</button>
        <button type="button" class="btn-primary" disabled={uploading} on:click={applyAndUpload}>
          {uploading ? 'Uploading…' : 'Save photo'}
        </button>
      </div>
    </div>
  </div>
{/if}

<style>
  .mif__file {
    position: absolute;
    width: 0;
    height: 0;
    opacity: 0;
    pointer-events: none;
  }

  .mif__zone {
    width: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--space-sm);
    padding: var(--space-xl) var(--space-lg);
    border: 2px dashed var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-field-mist);
    cursor: pointer;
    font-family: inherit;
    text-align: center;
    transition: border-color 0.15s, background 0.15s;
    color: var(--color-text-pebble);
    min-height: 160px;
    justify-content: center;
  }
  .mif__zone:hover:not(:disabled) {
    border-color: color-mix(in srgb, var(--color-brand-persimmon) 45%, var(--color-stroke-sand));
    background: var(--color-surface-pure);
  }
  .mif__zone:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
  .mif__zone-title {
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-nav-slate-deep);
  }
  .mif__zone-meta {
    font-size: var(--text-xs);
    font-weight: 600;
    max-width: 32ch;
    line-height: 1.4;
  }

  .mif__preview {
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
    padding: var(--space-md);
    overflow: hidden;
  }
  .mif__thumb {
    width: 100%;
    aspect-ratio: 1;
    object-fit: cover;
    border-radius: var(--radius-bento-md);
    background: var(--color-field-mist);
  }
  .mif__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-sm);
    align-items: center;
  }

  .mif-modal {
    position: fixed;
    inset: 0;
    z-index: 4000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--space-lg);
  }
  .mif-modal__backdrop {
    position: absolute;
    inset: 0;
    border: none;
    background: rgba(15, 23, 42, 0.55);
    backdrop-filter: blur(8px);
    cursor: pointer;
  }
  .mif-modal__card {
    position: relative;
    z-index: 1;
    width: min(560px, 100%);
    max-height: min(92vh, 900px);
    overflow: auto;
    padding: var(--space-lg);
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }
  .mif-modal__title {
    margin: 0;
    font-size: var(--text-lg);
    font-weight: 900;
    color: var(--color-nav-slate-deep);
    letter-spacing: -0.02em;
  }
  .mif-modal__sub {
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.45;
  }

  .mif-crop-wrap {
    max-height: min(48vh, 360px);
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-md);
    overflow: hidden;
  }
  .mif-crop-wrap :global(.cropper-container),
  .mif-crop-wrap :global(.cropper-wrap-box),
  .mif-crop-wrap :global(.cropper-canvas) {
    max-height: min(48vh, 360px);
  }
  .mif-crop-img {
    display: block;
    max-width: 100%;
    max-height: min(48vh, 360px);
  }

  .mif-aspect {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--space-sm);
  }
  .mif-aspect__lbl {
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .mif-aspect__btns {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
  .mif-aspect__btns .active {
    border-color: var(--color-brand-persimmon);
    background: color-mix(in srgb, var(--color-brand-persimmon) 10%, var(--color-surface-pure));
    color: var(--color-nav-slate-deep);
  }

  .mif-enhance {
    padding: var(--space-md);
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-md);
    display: flex;
    flex-direction: column;
    gap: var(--space-sm);
  }
  .mif-enhance__head {
    display: flex;
    align-items: center;
    gap: 6px;
  }
  .mif-enhance__title {
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .mif-sliders {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }
  .mif-sl {
    display: flex;
    flex-direction: column;
    gap: 4px;
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-nav-slate-deep);
  }
  .mif-sl span {
    display: flex;
    justify-content: space-between;
    align-items: center;
  }
  .mif-sl__val {
    font-variant-numeric: tabular-nums;
    color: var(--color-text-pebble);
  }
  .mif-sl input[type='range'] {
    width: 100%;
    accent-color: var(--color-brand-persimmon);
  }
  .mif-enhance__actions {
    display: flex;
    gap: var(--space-sm);
    flex-wrap: wrap;
  }

  .mif-modal__footer {
    display: flex;
    justify-content: flex-end;
    gap: var(--space-sm);
    flex-wrap: wrap;
    padding-top: var(--space-xs);
  }
</style>
