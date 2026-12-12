<!--
  OrderBill — pre-payment bill for table / POS.
  NOT a tax invoice. Use <OrderReceipt> after payment is collected.

  Usage:
    import OrderBill from '$lib/components/print/OrderBill.svelte';
    <OrderBill order={sentOrder} branchName={branch?.name} />
    Then call window.print() — the component is print-only (display:none on screen).
-->
<script lang="ts">
  import { fmtDateTime } from '$lib/print/thermalFormat';
  import { formatCurrency, DEFAULT_BRANCH_CURRENCY } from '$lib/utils/format';
  import type { ApiOrder } from '$lib/types/order.types';

  export let order: ApiOrder;
  export let branchName: string = '';
  export let branchAddress: string = '';
  export let branchCity: string = '';
  export let currency: string = DEFAULT_BRANCH_CURRENCY;
  export let receiptHeader: string = '';
  export let receiptFooter: string = '';
</script>

<div class="bill-root" aria-hidden="true">
  <div class="b-head">
    <div class="b-brand">
      <svg class="b-brand-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 20 7.5v9L12 21l-8-4.5v-9z"/><path d="M12 3v18"/><path d="m4 8 8 4 8-4"/></svg>
      <span class="b-brand-name">DigiDining</span>
    </div>
    <div class="b-domain">digidining.com</div>
    {#if receiptHeader}<div class="b-message">{receiptHeader}</div>{/if}
    {#if branchName}<strong class="b-biz">{branchName}</strong>{/if}
    {#if branchAddress}<div class="b-addr">{branchAddress}</div>{/if}
    {#if branchCity}<div class="b-addr">{branchCity}</div>{/if}
  </div>

  <div class="b-rule"></div>

  <div class="b-meta">
    <div class="b-row"><span>Order #</span><span>{order.order_number}</span></div>
    <div class="b-row"><span>Date</span><span>{fmtDateTime(order.created_at)}</span></div>
    <div class="b-row"><span>Type</span><span>{order.type === 'dine_in' ? 'Dine-in' : 'Takeout'}</span></div>
    {#if order.table_label}<div class="b-row"><span>Table</span><span>{order.table_label}</span></div>{/if}
    {#if order.created_by_name}<div class="b-row"><span>Server</span><span>{order.created_by_name}</span></div>{/if}
  </div>

  <div class="b-rule"></div>

  <div class="b-items">
    {#each order.items ?? [] as item (item.id)}
      <div class="b-item">
        <span class="b-item-name">{item.quantity}× {item.name}</span>
        <span class="b-item-price">{formatCurrency(item.line_total, currency)}</span>
      </div>
      {#each item.modifiers ?? [] as mod}
        <div class="b-mod">+ {mod.name}</div>
      {/each}
      {#if item.note}<div class="b-mod">↳ {item.note}</div>{/if}
    {/each}
  </div>

  <div class="b-rule"></div>

  <div class="b-totals">
    <div class="b-row"><span>Subtotal</span><span>{formatCurrency(order.subtotal, currency)}</span></div>
    {#if parseFloat(order.discount_amount) > 0}
      <div class="b-row"><span>Discount</span><span>-{formatCurrency(order.discount_amount, currency)}</span></div>
    {/if}
    {#each (order.taxes ?? []) as tax}
      <div class="b-row b-tax"><span>{tax.name}</span><span>{formatCurrency(tax.amount, currency)}</span></div>
    {/each}
    <div class="b-row b-total"><span>TOTAL</span><span>{formatCurrency(order.total_amount, currency)}</span></div>
  </div>

  <div class="b-rule"></div>

  <div class="b-disclaimer">** This is not a Tax Invoice **</div>
  {#if receiptFooter}
    <div class="b-foot b-message">{receiptFooter}</div>
  {:else}
    <div class="b-foot">Thank you!</div>
  {/if}
  <div class="b-foot b-foot-brand">Powered by DigiDining · digidining.com</div>
</div>

<style>
  /* Hidden on screen — shown only during print */
  .bill-root { display: none; }

  @media print {
    .bill-root {
      display: block;
      font-family: 'Courier New', Courier, monospace;
      font-size: 12px;
      color: #000;
      width: var(--dd-print-width, 72mm);
      margin: 0 auto;
      padding: 4mm;
    }
  }

  .b-head { text-align: center; margin-bottom: 6px; }
  .b-brand { display: inline-flex; align-items: center; gap: 4px; font-weight: 700; font-size: 12px; }
  .b-brand-icon { width: 12px; height: 12px; fill: none; stroke: #000; stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }
  .b-brand-name { letter-spacing: 0.03em; text-transform: uppercase; }
  .b-domain { font-size: 10px; margin-top: 1px; margin-bottom: 3px; }
  .b-message { white-space: pre-line; font-size: 10px; margin: 3px 0; }
  .b-biz { display: block; font-size: 15px; margin-bottom: 2px; }
  .b-addr { font-size: 10px; }
  .b-rule { border: none; border-top: 1px dashed #000; margin: 6px 0; }
  .b-meta { margin-bottom: 4px; }
  .b-row { display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 2px; }
  .b-items { margin-bottom: 4px; }
  .b-item { display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 2px; }
  .b-item-name { flex: 1; padding-right: 4px; }
  .b-item-price { white-space: nowrap; }
  .b-mod { font-size: 10px; padding-left: 12px; color: #555; margin-bottom: 1px; }
  .b-totals { margin-bottom: 4px; }
  .b-tax { font-size: 10px; }
  .b-total { font-weight: bold; font-size: 14px; margin-top: 4px; }
  .b-disclaimer { text-align: center; font-size: 10px; font-style: italic; margin: 4px 0 2px; }
  .b-foot { text-align: center; font-size: 11px; margin-top: 4px; }
  .b-foot-brand { font-size: 10px; color: #444; }
</style>
