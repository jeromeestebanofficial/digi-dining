<!--
  OrderReceipt — final Tax Invoice / receipt printed after full or partial payment.

  Usage:
    import OrderReceipt from '$lib/components/print/OrderReceipt.svelte';
    <OrderReceipt order={paidOrder} branchName={branch?.name} taxId="GST Reg: 12345" />
    Then call window.print().
-->
<script lang="ts">
  import { fmtDateTime, paymentMethodLabel } from '$lib/print/thermalFormat';
  import { formatCurrency, DEFAULT_BRANCH_CURRENCY } from '$lib/utils/format';
  import type { ApiOrder } from '$lib/types/order.types';

  export let order: ApiOrder;
  export let branchName: string = '';
  export let branchAddress: string = '';
  export let branchCity: string = '';
  /** ISO 4217 — matches branch currency (PRD branch settings). */
  export let currency: string = DEFAULT_BRANCH_CURRENCY;
  /** Jurisdiction-neutral tax ID line, e.g. "GST Reg: 123-456-789" */
  export let taxId: string = '';
  /** Optional legal / trading name if different from branch name */
  export let legalName: string = '';
  /** Optional branch-level receipt header message from settings */
  export let receiptHeader: string = '';
  /** Optional branch-level receipt footer message from settings */
  export let receiptFooter: string = '';

  $: receiptNumbers = (order.payments ?? [])
    .map((p) => p.receipt_number)
    .filter(Boolean);

  $: primaryReceiptNo = receiptNumbers[0] ?? null;

  $: isTaxInvoice = (order.taxes ?? []).some((t) => t.category === 'tax' && parseFloat(t.amount) > 0);
</script>

<div class="rcpt-root" aria-hidden="true">
  <div class="r-head">
    <div class="r-brand">
      <svg class="r-brand-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 20 7.5v9L12 21l-8-4.5v-9z"/><path d="M12 3v18"/><path d="m4 8 8 4 8-4"/></svg>
      <span class="r-brand-name">DigiDining</span>
    </div>
    <div class="r-domain">digidining.com</div>
    {#if receiptHeader}<div class="r-message">{receiptHeader}</div>{/if}
    {#if legalName}<strong class="r-biz">{legalName}</strong>{/if}
    {#if branchName && branchName !== legalName}<div class="r-biz-sub">{branchName}</div>{/if}
    {#if !legalName && branchName}<strong class="r-biz">{branchName}</strong>{/if}
    {#if branchAddress}<div class="r-addr">{branchAddress}</div>{/if}
    {#if branchCity}<div class="r-addr">{branchCity}</div>{/if}
    {#if taxId}<div class="r-taxid">{taxId}</div>{/if}
  </div>

  <div class="r-rule"></div>

  <div class="r-doc-type">{isTaxInvoice ? 'TAX INVOICE' : 'RECEIPT'}</div>

  {#if primaryReceiptNo}
    <div class="r-meta">
      <div class="r-row"><span>Receipt #</span><span>{primaryReceiptNo}</span></div>
    </div>
  {/if}

  <div class="r-meta">
    <div class="r-row"><span>Order #</span><span>{order.order_number}</span></div>
    <div class="r-row"><span>Date</span><span>{fmtDateTime(order.created_at)}</span></div>
    <div class="r-row"><span>Type</span><span>{order.type === 'dine_in' ? 'Dine-in' : 'Takeout'}</span></div>
    {#if order.table_label}<div class="r-row"><span>Table</span><span>{order.table_label}</span></div>{/if}
    {#if order.created_by_name}<div class="r-row"><span>Server</span><span>{order.created_by_name}</span></div>{/if}
  </div>

  <div class="r-rule"></div>

  <div class="r-items">
    {#each order.items ?? [] as item (item.id)}
      <div class="r-item">
        <span class="r-item-name">{item.quantity}× {item.name}</span>
        <span class="r-item-price">{formatCurrency(item.line_total, currency)}</span>
      </div>
      {#each item.modifiers ?? [] as mod}
        <div class="r-mod">+ {mod.name}</div>
      {/each}
      {#if item.note}<div class="r-mod">↳ {item.note}</div>{/if}
    {/each}
  </div>

  <div class="r-rule"></div>

  <div class="r-totals">
    <div class="r-row"><span>Subtotal</span><span>{formatCurrency(order.subtotal, currency)}</span></div>
    {#if parseFloat(order.discount_amount) > 0}
      <div class="r-row"><span>Discount</span><span>-{formatCurrency(order.discount_amount, currency)}</span></div>
    {/if}
    {#each (order.taxes ?? []) as tax}
      <div class="r-row r-tax">
        <span>{tax.name}{tax.category === 'fee' ? '' : ` (${(parseFloat(tax.rate) * 100).toFixed(0)}%)`}</span>
        <span>{formatCurrency(tax.amount, currency)}</span>
      </div>
    {/each}
    <div class="r-row r-total"><span>TOTAL</span><span>{formatCurrency(order.total_amount, currency)}</span></div>
  </div>

  {#if (order.payments ?? []).length > 0}
    <div class="r-rule"></div>
    <div class="r-totals">
      {#each order.payments ?? [] as tender (tender.id)}
        <div class="r-row">
          <span>{tender.display_method ?? paymentMethodLabel(tender.method)}</span>
          <span>{formatCurrency(tender.amount, currency)}</span>
        </div>
      {/each}
    </div>
  {/if}

  <div class="r-rule"></div>
  {#if receiptFooter}
    <div class="r-foot r-message">{receiptFooter}</div>
  {:else}
    <div class="r-foot">Thank you for your visit!</div>
  {/if}
  <div class="r-foot r-foot-brand">Powered by DigiDining · digidining.com</div>
</div>

<style>
  .rcpt-root { display: none; }

  @media print {
    .rcpt-root {
      display: block;
      font-family: 'Courier New', Courier, monospace;
      font-size: 12px;
      color: #000;
      width: var(--dd-print-width, 72mm);
      margin: 0 auto;
      padding: 4mm;
    }
  }

  .r-head { text-align: center; margin-bottom: 6px; }
  .r-brand { display: inline-flex; align-items: center; gap: 4px; font-weight: 700; font-size: 12px; }
  .r-brand-icon { width: 12px; height: 12px; fill: none; stroke: #000; stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }
  .r-brand-name { letter-spacing: 0.03em; text-transform: uppercase; }
  .r-domain { font-size: 10px; margin-top: 1px; margin-bottom: 3px; }
  .r-message { white-space: pre-line; font-size: 10px; margin: 3px 0; }
  .r-biz { display: block; font-size: 15px; margin-bottom: 2px; }
  .r-biz-sub { font-size: 11px; }
  .r-addr { font-size: 10px; }
  .r-taxid { font-size: 10px; margin-top: 2px; }
  .r-rule { border: none; border-top: 1px dashed #000; margin: 6px 0; }
  .r-doc-type { text-align: center; font-size: 13px; font-weight: bold; letter-spacing: 0.08em; margin-bottom: 4px; }
  .r-meta { margin-bottom: 4px; }
  .r-row { display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 2px; }
  .r-items { margin-bottom: 4px; }
  .r-item { display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 2px; }
  .r-item-name { flex: 1; padding-right: 4px; }
  .r-item-price { white-space: nowrap; }
  .r-mod { font-size: 10px; padding-left: 12px; color: #555; margin-bottom: 1px; }
  .r-totals { margin-bottom: 4px; }
  .r-tax { font-size: 10px; }
  .r-total { font-weight: bold; font-size: 14px; margin-top: 4px; }
  .r-foot { text-align: center; font-size: 11px; margin-top: 4px; }
  .r-foot-brand { font-size: 10px; color: #444; }
</style>
