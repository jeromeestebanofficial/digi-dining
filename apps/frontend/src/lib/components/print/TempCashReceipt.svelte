<!--
  TempCashReceipt — printed when a cash payment is recorded OFFLINE.

  Differences from the canonical OrderReceipt.svelte:
    1. The doc-type banner reads "PROVISIONAL CASH RECEIPT" so the cashier
       AND the customer can clearly tell this slip is not a tax invoice yet.
    2. The receipt number is the local TMP-YYYYMMDD-XXXX placeholder. When
       the sync engine reconciles, the staff can reprint via the normal
       OrderReceipt path to get the canonical receipt_number.
    3. A footer line tells the customer to keep the slip until they receive
       a confirmation OR an updated tax invoice.

  Usage:
    <TempCashReceipt
      orderNumber={order.order_number}
      tableLabel={order.table_label}
      tempReceiptId={tempReceiptId}
      amount={amountPaid}
      currency={currency}
      branchName={branch?.name}
    />
-->
<script lang="ts">
  import { fmtDateTime } from '$lib/print/thermalFormat';
  import { formatCurrency, DEFAULT_BRANCH_CURRENCY } from '$lib/utils/format';

  export let orderNumber: string;
  export let tempReceiptId: string;
  export let amount: number;
  export let currency: string = DEFAULT_BRANCH_CURRENCY;
  export let tableLabel: string | null = null;
  export let branchName: string = '';
  export let now: string = new Date().toISOString();
</script>

<div class="rcpt-root" aria-hidden="true">
  <div class="r-head">
    <div class="r-brand">
      <span class="r-brand-name">DigiDining</span>
    </div>
    {#if branchName}<strong class="r-biz">{branchName}</strong>{/if}
  </div>

  <div class="r-rule"></div>

  <div class="r-doc-type r-provisional">PROVISIONAL CASH RECEIPT</div>

  <div class="r-meta">
    <div class="r-row"><span>Temp Receipt #</span><span>{tempReceiptId}</span></div>
    <div class="r-row"><span>Order #</span><span>{orderNumber}</span></div>
    <div class="r-row"><span>Date</span><span>{fmtDateTime(now)}</span></div>
    {#if tableLabel}<div class="r-row"><span>Table</span><span>{tableLabel}</span></div>{/if}
  </div>

  <div class="r-rule"></div>

  <div class="r-totals">
    <div class="r-row"><span>Cash Received</span><span>{formatCurrency(amount, currency)}</span></div>
  </div>

  <div class="r-rule"></div>

  <div class="r-footer">
    <p>
      Internet was unavailable at the time of payment. This slip is a temporary
      record only — please keep it until your final receipt is issued.
    </p>
    <p>The final tax invoice will be available in the system once sync resumes.</p>
  </div>
</div>

<style>
  .rcpt-root {
    width: 80mm;
    padding: 4mm;
    font-family: 'Courier New', Consolas, monospace;
    font-size: 12px;
    color: #000;
  }
  .r-brand-name { font-weight: 700; font-size: 14px; }
  .r-biz { display: block; margin-top: 2mm; }
  .r-rule { border-top: 1px dashed #000; margin: 2mm 0; }
  .r-doc-type { font-weight: 700; text-align: center; margin: 2mm 0; }
  .r-provisional { color: #b45309; }
  .r-row { display: flex; justify-content: space-between; }
  .r-totals .r-row { font-weight: 700; }
  .r-footer { margin-top: 3mm; font-size: 11px; }
  .r-footer p { margin: 1mm 0; }
</style>
