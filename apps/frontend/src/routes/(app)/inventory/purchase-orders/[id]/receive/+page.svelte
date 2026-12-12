<script lang="ts">
  import { fade, fly } from 'svelte/transition';
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import { onMount } from 'svelte';
  import { purchaseOrderService } from '$lib/services/purchaseOrder.service';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { PurchaseOrder, PurchaseOrderLine } from '$lib/types';

  $: poId = $page.params.id ?? '';

  let po: PurchaseOrder | null = null;
  let loadError = '';
  let saving = false;

  type Row = {
    line: PurchaseOrderLine;
    good: number;
    damaged: number;
    rejected: number;
    batch_number: string;
    best_before_date: string;
  };

  let rows: Row[] = [];

  onMount(() => void load());

  async function load() {
    loadError = '';
    try {
      const res = await purchaseOrderService.getById(poId);
      po = res.data;
      const canReceive = po.status === 'submitted' || po.status === 'sent';
      if (!canReceive) {
        loadError =
          'This PO is not awaiting receipt. Send the purchase order first; only then can you record a delivery here.';
        return;
      }
      rows = (po.lines ?? []).map((line) => ({
        line,
        good: Number(line.quantity),
        damaged: 0,
        rejected: 0,
        batch_number: '',
        best_before_date: '',
      }));
    } catch (e: any) {
      loadError = e?.body?.message ?? e.message ?? 'Could not load purchase order.';
    }
  }

  function markAllReceived() {
    rows = rows.map((r) => ({
      ...r,
      good: Number(r.line.quantity),
      damaged: 0,
      rejected: 0,
    }));
  }

  function bumpGood(i: number, delta: number) {
    const r = rows[i];
    const max = Number(r.line.quantity);
    let next = Math.max(0, Math.min(max, r.good + delta));
    r.good = next;
    rows = [...rows];
  }

  function setField(i: number, field: 'good' | 'damaged' | 'rejected', v: number) {
    const r = rows[i];
    const max = Number(r.line.quantity);
    let n = Math.max(0, Math.min(max, v));
    r[field] = n;
    rows = [...rows];
  }

  $: payablePreview = rows.reduce((s, r) => s + r.good * Number(r.line.unit_cost), 0);

  async function submitReceive() {
    if (!po) return;
    saving = true;
    try {
      await purchaseOrderService.receive(
        po.id,
        rows.map((r) => ({
          line_id: r.line.id,
          good_received_qty: r.good,
          damaged_qty: r.damaged,
          rejected_qty: r.rejected,
          batch_number: r.batch_number || undefined,
          best_before_date: r.best_before_date || undefined,
        })),
      );
      await goto('/inventory/purchase-orders');
    } catch (e: any) {
      alert(e?.body?.message ?? e.message ?? 'Receive failed.');
    } finally {
      saving = false;
    }
  }
</script>

<svelte:head>
  <title>Receive PO | DigiDining</title>
</svelte:head>

<div class="recv-page">
  <header class="recv-head">
    <button type="button" class="recv-back" on:click={() => goto('/inventory/purchase-orders')} aria-label="Back">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
        <path d="M19 12H5M12 19l-7-7 7-7"/>
      </svg>
    </button>
    <div class="recv-head-text">
      <span class="recv-kicker">Receiving</span>
      <h1 class="recv-title">{po?.po_number ?? 'PO'}</h1>
      {#if po?.supplier?.name}
        <p class="recv-sub">{po.supplier.name}</p>
      {/if}
    </div>
    {#if rows.length > 0}
      <button type="button" class="recv-shortcut" on:click={markAllReceived}>Mark all received</button>
    {/if}
  </header>

  {#if loadError}
    <div class="recv-banner error" in:fade>{loadError}</div>
  {:else if !po}
    <div class="recv-loading">Loading…</div>
  {:else}
    <p class="recv-hint" in:fly={{ y: 8, duration: 300 }}>
      Enter quantities actually accepted. Only <strong>good</strong> stock increases inventory. Damaged and rejected are logged for supplier follow-up.
    </p>

    {#if (po.lines?.length ?? 0) === 0}
      <div class="recv-banner error" in:fade>
        This purchase order has no line items, so there is nothing to receive. Open the PO from the list and add catalog lines, or use Smart reorder after linking catalog items to inventory.
      </div>
    {:else}
    <ul class="recv-list">
      {#each rows as r, i (r.line.id)}
        <li class="recv-card bento-item" in:fly={{ y: 10, duration: 280, delay: i * 40 }}>
          <div class="recv-line-name">{r.line.catalog_item?.name ?? 'Item'}</div>
          <div class="recv-ordered">Ordered: <strong>{r.line.quantity}</strong> {r.line.unit}</div>

          <div class="recv-good-block">
            <span class="recv-label">Good (into stock)</span>
            <div class="recv-stepper">
              <button type="button" class="recv-step" aria-label="Decrease good qty" on:click={() => bumpGood(i, -1)}>−</button>
              <input
                class="recv-good-input"
                type="number"
                min="0"
                max={r.line.quantity}
                step="0.01"
                value={r.good}
                on:input={(e) => setField(i, 'good', parseFloat(e.currentTarget.value) || 0)}
              />
              <button type="button" class="recv-step" aria-label="Increase good qty" on:click={() => bumpGood(i, 1)}>+</button>
            </div>
          </div>

          <div class="recv-split">
            <div class="recv-field">
              <label for="dmg-{i}">Damaged</label>
              <input id="dmg-{i}" type="number" min="0" max={r.line.quantity} step="0.01" bind:value={r.damaged} />
            </div>
            <div class="recv-field">
              <label for="rej-{i}">Rejected</label>
              <input id="rej-{i}" type="number" min="0" max={r.line.quantity} step="0.01" bind:value={r.rejected} />
            </div>
          </div>

          <div class="recv-meta-grid">
            <div class="recv-field">
              <label for="bat-{i}">Batch #</label>
              <input id="bat-{i}" type="text" bind:value={r.batch_number} placeholder="Optional" />
            </div>
            <div class="recv-field">
              <label for="bbf-{i}">Best before</label>
              <input id="bbf-{i}" type="date" bind:value={r.best_before_date} />
            </div>
          </div>
        </li>
      {/each}
    </ul>

    <footer class="recv-footer">
      <div class="recv-payable">
        <span class="recv-payable-label">Payable (est.)</span>
        <span class="recv-payable-val">{$moneyDisplay.format(payablePreview)}</span>
      </div>
      <button type="button" class="recv-submit" disabled={saving} on:click={submitReceive}>
        {saving ? 'Posting…' : 'Complete receiving'}
      </button>
    </footer>
    {/if}
  {/if}
</div>

<style>
  .recv-page {
    min-height: 100vh;
    background: var(--color-canvas-bone);
    padding: var(--space-md) var(--space-md) calc(100px + env(safe-area-inset-bottom));
    max-width: 560px;
    margin: 0 auto;
    box-sizing: border-box;
  }
  .recv-head {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: var(--space-lg);
    padding-top: var(--space-sm);
  }
  .recv-back {
    width: 48px;
    height: 48px;
    border-radius: 14px;
    border: 1px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    flex-shrink: 0;
    color: var(--color-text-ink);
  }
  .recv-head-text { flex: 1; min-width: 0; }
  .recv-kicker {
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--color-text-pebble);
  }
  .recv-title {
    margin: 4px 0 0;
    font-size: clamp(22px, 5vw, 28px);
    font-weight: 900;
    color: var(--color-nav-slate-deep);
    letter-spacing: -0.02em;
  }
  .recv-sub {
    margin: 4px 0 0;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .recv-shortcut {
    font-family: inherit;
    font-size: var(--text-xs);
    font-weight: 800;
    padding: 12px 14px;
    border-radius: 12px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure);
    cursor: pointer;
    white-space: nowrap;
    align-self: center;
  }
  .recv-shortcut:hover {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }
  .recv-banner.error {
    padding: 14px 16px;
    border-radius: 14px;
    background: var(--color-error-bg);
    color: var(--color-error-fg);
    font-weight: 700;
    font-size: var(--text-sm);
    margin-bottom: var(--space-md);
  }
  .recv-loading {
    text-align: center;
    padding: 48px;
    font-weight: 700;
    color: var(--color-text-pebble);
  }
  .recv-hint {
    font-size: var(--text-sm);
    color: var(--color-text-pebble);
    line-height: 1.5;
    margin: 0 0 var(--space-lg);
    font-weight: 600;
  }
  .recv-hint strong { color: var(--color-text-ink); }

  .recv-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: var(--space-md);
  }
  .recv-card {
    padding: var(--space-lg);
    border: 1px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-md);
    background: var(--color-surface-pure);
  }
  .recv-line-name {
    font-size: var(--text-base);
    font-weight: 900;
    color: var(--color-text-ink);
    margin-bottom: 6px;
  }
  .recv-ordered {
    font-size: var(--text-xs);
    color: var(--color-text-pebble);
    font-weight: 600;
    margin-bottom: var(--space-md);
  }
  .recv-good-block {
    margin-bottom: var(--space-md);
  }
  .recv-label {
    display: block;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--color-text-pebble);
    margin-bottom: 8px;
  }
  .recv-stepper {
    display: flex;
    align-items: center;
    gap: 0;
    max-width: 280px;
  }
  .recv-step {
    width: 52px;
    height: 52px;
    font-size: 24px;
    font-weight: 900;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    border-radius: 14px;
    cursor: pointer;
    font-family: inherit;
    line-height: 1;
    color: var(--color-nav-slate-deep);
  }
  .recv-step:active {
    transform: scale(0.96);
  }
  .recv-good-input {
    flex: 1;
    text-align: center;
    font-size: 22px;
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    padding: 12px 8px;
    margin: 0 8px;
    border: 2px solid var(--color-stroke-sand);
    border-radius: 14px;
    background: var(--color-surface-pure);
    min-height: 52px;
    box-sizing: border-box;
  }
  .recv-split {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin-bottom: var(--space-md);
  }
  .recv-meta-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
  }
  .recv-field label {
    display: block;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    margin-bottom: 6px;
  }
  .recv-field input {
    width: 100%;
    box-sizing: border-box;
    min-height: 48px;
    padding: 12px 14px;
    border-radius: 12px;
    border: 2px solid var(--color-stroke-sand);
    background: var(--color-field-mist);
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 700;
  }

  .recv-footer {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    padding: var(--space-md) var(--space-md) calc(var(--space-md) + env(safe-area-inset-bottom));
    background: linear-gradient(180deg, transparent, var(--color-canvas-bone) 28%);
    display: flex;
    flex-direction: column;
    gap: 10px;
    max-width: 560px;
    margin: 0 auto;
    box-sizing: border-box;
  }
  .recv-payable {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px 16px;
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 14px;
  }
  .recv-payable-label {
    font-size: var(--text-xs);
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
  }
  .recv-payable-val {
    font-size: var(--text-xl);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    color: var(--color-nav-slate-deep);
  }
  .recv-submit {
    width: 100%;
    min-height: 54px;
    border-radius: 16px;
    border: none;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-family: inherit;
    font-size: var(--text-base);
    font-weight: 900;
    cursor: pointer;
    box-shadow: 0 12px 32px rgba(227, 66, 52, 0.35);
  }
  .recv-submit:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
</style>
