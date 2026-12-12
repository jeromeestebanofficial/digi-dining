<script lang="ts">
  import { fade } from 'svelte/transition';
  import { inventoryService } from '$lib/services/inventory.service';
  import type { QrLabelData, LotQrLabelData } from '$lib/types';
  import QRCode from 'qrcode';

  /** Inventory item UUID — always required. */
  export let inventoryItemId: string;
  /** When provided, loads lot-level QR label instead of item-level. */
  export let lotId: string | undefined = undefined;

  type AnyLabelData = QrLabelData | LotQrLabelData;

  let labelData: AnyLabelData | null = null;
  let prepDate = '';
  let bestBefore = '';
  let batchNumber = '';
  let quantity = '';
  let qrDataUrl = '';
  let loadError = '';
  let loading = true;
  let lastKey = '';

  async function loadLabel() {
    const key = `${inventoryItemId}|${lotId ?? ''}`;
    if (!inventoryItemId?.trim()) {
      labelData = null;
      loading = false;
      return;
    }
    loading = true;
    loadError = '';
    try {
      if (lotId?.trim()) {
        const res = await inventoryService.getLotQrLabel(inventoryItemId, lotId);
        labelData = res.data;
        prepDate = res.data.prep_date ?? new Date().toISOString().slice(0, 10);
        bestBefore = res.data.best_before_date ?? '';
        batchNumber = res.data.batch_number ?? '';
        quantity = String(res.data.quantity ?? '');
      } else {
        const res = await inventoryService.getQrLabel(inventoryItemId);
        labelData = res.data;
        prepDate = res.data.prep_date ?? new Date().toISOString().slice(0, 10);
        bestBefore = res.data.best_before_date ?? '';
        batchNumber = res.data.batch_number ?? '';
        quantity = '';
      }
      await generateQr();
      lastKey = key;
    } catch (e: unknown) {
      labelData = null;
      loadError =
        e && typeof e === 'object' && 'message' in e
          ? String((e as Error).message)
          : 'Could not load label data.';
    } finally {
      loading = false;
    }
  }

  $: {
    const key = `${inventoryItemId?.trim() ?? ''}|${lotId?.trim() ?? ''}`;
    if (inventoryItemId?.trim() && key !== lastKey) {
      void loadLabel();
    }
    if (!inventoryItemId?.trim()) {
      lastKey = '';
      labelData = null;
      loading = false;
    }
  }

  async function generateQr() {
    if (!labelData) return;
    const isLot = 'lot_id' in labelData;
    const payload = JSON.stringify({
      id: isLot ? (labelData as LotQrLabelData).lot_id : (labelData as QrLabelData).id,
      inv: isLot ? (labelData as LotQrLabelData).inventory_item_id : undefined,
      name: labelData.name,
      sku: labelData.sku,
      prep: prepDate,
      exp: bestBefore,
      batch: batchNumber,
      qty: quantity || undefined,
    });
    qrDataUrl = await QRCode.toDataURL(payload, { width: 160, margin: 1 });
  }

  $: if (labelData) {
    prepDate;
    bestBefore;
    batchNumber;
    void generateQr();
  }

  function handlePrint() {
    window.print();
  }
</script>

<div class="lp-root">
  {#if loading}
    <div class="lp-state">Loading label…</div>
  {:else if loadError}
    <div class="lp-state lp-err">{loadError}</div>
  {:else if labelData}
    <div class="lp-form no-print" in:fade={{ duration: 200 }}>
      <h3 class="lp-h3">Label details</h3>
      <p class="lp-hint">Dates and batch are for printing only. Save permanent changes on the Settings tab.</p>
      <div class="field">
        <label for="lp-prep-{inventoryItemId}">Prep date</label>
        <input id="lp-prep-{inventoryItemId}" type="date" bind:value={prepDate} />
      </div>
      <div class="field">
        <label for="lp-exp-{inventoryItemId}">Best before</label>
        <input id="lp-exp-{inventoryItemId}" type="date" bind:value={bestBefore} />
      </div>
      <div class="field">
        <label for="lp-batch-{inventoryItemId}">Batch number</label>
        <input
          id="lp-batch-{inventoryItemId}"
          type="text"
          maxlength="100"
          bind:value={batchNumber}
          placeholder="Optional"
        />
      </div>
      {#if lotId}
        <div class="field">
          <label for="lp-qty-{inventoryItemId}">Quantity / unit</label>
          <input
            id="lp-qty-{inventoryItemId}"
            type="text"
            bind:value={quantity}
            placeholder="e.g. 5 kg"
          />
        </div>
      {/if}
      <button type="button" class="btn-primary print-btn" on:click={handlePrint}>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <polyline points="6 9 6 2 18 2 18 9"/>
          <path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/>
          <rect x="6" y="14" width="12" height="8"/>
        </svg>
        Print label
      </button>
    </div>

    {#if qrDataUrl}
      <div class="lp-preview-wrap">
        <span class="preview-label no-print">Label preview</span>
        <div class="label-preview" id="print-label-{inventoryItemId}">
          <div class="lp-header">
            <span class="lp-name">{labelData.name}</span>
            {#if labelData.sku}
              <span class="lp-sku">SKU: {labelData.sku}</span>
            {/if}
            {#if labelData.unit}
              <span class="lp-unit">Unit: {labelData.unit}</span>
            {/if}
          </div>
          <div class="lp-body">
            <div class="lp-qr">
              <img src={qrDataUrl} alt="" />
            </div>
            <div class="lp-info">
              <div class="lp-row">
                <span class="lp-lbl">Prep</span>
                <span class="lp-val">{prepDate || '—'}</span>
              </div>
              <div class="lp-row">
                <span class="lp-lbl">Exp</span>
                <span class="lp-val">{bestBefore || '—'}</span>
              </div>
              {#if batchNumber}
                <div class="lp-row">
                  <span class="lp-lbl">Batch</span>
                  <span class="lp-val">{batchNumber}</span>
                </div>
              {/if}
              {#if quantity}
                <div class="lp-row">
                  <span class="lp-lbl">Qty</span>
                  <span class="lp-val">{quantity}</span>
                </div>
              {/if}
              {#if !('lot_id' in labelData) && labelData.reorder_point != null}
                <div class="lp-row lp-row--par">
                  <span class="lp-lbl">Par</span>
                  <span class="lp-val">{labelData.reorder_point} {labelData.unit}</span>
                </div>
              {/if}
            </div>
          </div>
        </div>
      </div>
    {/if}
  {/if}
</div>

<style>
  .lp-root {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-xl);
    align-items: start;
  }
  @media (max-width: 768px) {
    .lp-root {
      grid-template-columns: 1fr;
    }
  }

  .lp-state {
    grid-column: 1 / -1;
    padding: var(--space-lg);
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .lp-err {
    color: var(--color-error-fg);
  }

  .lp-form {
    padding: var(--space-lg);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }
  .lp-h3 {
    margin: 0;
    font-size: var(--text-base);
    font-weight: 900;
    color: var(--color-text-ink);
  }
  .lp-hint {
    margin: 0;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    line-height: 1.45;
  }
  .field {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .field label {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }
  .field input {
    background: var(--color-field-mist);
    border: 2px solid transparent;
    padding: 14px 18px;
    border-radius: 16px;
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
    color: var(--color-text-ink);
    outline: none;
    transition: border-color 0.15s, background 0.15s;
    min-height: 48px;
    width: 100%;
    box-sizing: border-box;
  }
  .field input:focus {
    border-color: var(--color-brand-persimmon);
    background: var(--color-surface-pure);
  }

  .print-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 14px 24px;
    border-radius: 14px;
    border: 2px solid var(--color-brand-persimmon);
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-family: inherit;
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    transition: all 0.2s ease;
    min-height: 48px;
    align-self: flex-start;
  }
  .print-btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 8px 24px rgba(227, 66, 52, 0.35);
  }

  .lp-preview-wrap {
    position: sticky;
    top: 16px;
  }
  .preview-label {
    display: block;
    font-size: var(--text-xs);
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--color-text-pebble);
    margin-bottom: var(--space-md);
  }

  .label-preview {
    background: var(--color-surface-pure);
    border: 2px dashed var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    padding: var(--space-lg);
    max-width: 320px;
    margin: 0 auto;
    color: var(--color-text-ink);
  }
  .lp-header {
    text-align: center;
    border-bottom: 2px solid var(--color-text-ink);
    padding-bottom: var(--space-sm);
    margin-bottom: var(--space-md);
  }
  .lp-name {
    display: block;
    font-size: var(--text-lg);
    font-weight: 900;
  }
  .lp-sku,
  .lp-unit {
    display: block;
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin-top: 4px;
  }
  .lp-body {
    display: flex;
    gap: var(--space-md);
    align-items: flex-start;
  }
  .lp-qr img {
    width: 120px;
    height: 120px;
  }
  .lp-info {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .lp-row {
    display: flex;
    justify-content: space-between;
    font-size: var(--text-sm);
    gap: 8px;
  }
  .lp-lbl {
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .lp-val {
    font-weight: 900;
    text-align: right;
  }
  .lp-row--par .lp-lbl {
    color: var(--color-brand-persimmon);
    font-weight: 900;
  }
  .lp-row--par .lp-val {
    color: var(--color-brand-persimmon);
  }

  @media print {
    :global(body *) {
      visibility: hidden !important;
    }
    .label-preview,
    .label-preview * {
      visibility: visible !important;
    }
    .label-preview {
      position: fixed;
      top: 0;
      left: 0;
      border: none;
      padding: 10mm;
      width: 80mm;
      box-shadow: none;
      border-radius: 0;
    }
    .no-print {
      display: none !important;
    }
  }
</style>
