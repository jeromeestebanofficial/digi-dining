<script lang="ts">
  import { createEventDispatcher } from 'svelte';
  import type { ApiOrderTender } from '$lib/types/order.types';
  import { moneyDisplay } from '$lib/stores/money-display.store';
  import { userCan, currentUser } from '$lib/stores/auth.store';
  import {
    tenderRefundableForUi,
    refundPinButtonDisabled,
    refundButtonAmountLabel,
    refundAmountInvalidTitle,
  } from '$lib/utils/order-refund-display';

  /** Payment rows on the order */
  export let payments: ApiOrderTender[];
  /** Disables refund actions while a refund is in flight */
  export let refundBusy = false;
  /** Namespace for form control ids (avoid collisions when multiple roots mount) */
  export let idNamespace = 'ord';
  /**
   * Hint when the user cannot `payments.refund` but there is still a refundable balance.
   * e.g. orders drawer links refunds to void workflow; POS history uses a shorter line.
   */
  export let noRefundPermissionHint =
    'Refund permission is required to issue refunds.';

  /** Bound from parent — keyed by tender id */
  export let refundAmounts: Record<string, string> = {};
  export let refundReasons: Record<string, string> = {};

  const dispatch = createEventDispatcher<{ refund: ApiOrderTender }>();

  function ctlId(kind: 'amt' | 'reason', tenderId: string): string {
    return `refund-${kind}-${idNamespace}-${tenderId}`;
  }

  $: canRefund = $currentUser != null && userCan('payments.refund');
</script>

{#if payments?.length}
  <div class="ord-draw-payments">
    <p class="ord-draw-section-title ord-draw-section-title--sm">Payments &amp; refunds</p>
    {#each payments as tender (tender.id)}
      <div class="payment-row">
        <div class="payment-row-top">
          <span class="payment-method">{tender.display_method}</span>
          <span class="payment-amt">{$moneyDisplay.format(tender.amount)}</span>
        </div>
        {#if tender.status}
          <span class="payment-status">{tender.status.replace('_', ' ')}</span>
        {/if}
        {#if Number(tender.refunded_amount ?? 0) > 0}
          <p class="refunded-line">
            Refunded: {$moneyDisplay.format(tender.refunded_amount)}
          </p>
        {/if}
        {#if canRefund && tenderRefundableForUi(tender) > 0}
          <div class="refund-box">
            <div class="refund-amt-row">
              <label class="refund-amt-label" for={ctlId('amt', tender.id)}>Amount</label>
              <input
                id={ctlId('amt', tender.id)}
                class="refund-amt-input"
                type="text"
                inputmode="decimal"
                placeholder={tenderRefundableForUi(tender).toFixed(2)}
                bind:value={refundAmounts[tender.id]}
              />
              <button
                type="button"
                class="btn-refund-full"
                disabled={refundBusy}
                on:click={() => {
                  refundAmounts[tender.id] = tenderRefundableForUi(tender).toFixed(2);
                  refundAmounts = refundAmounts;
                }}
              >
                Full
              </button>
            </div>
            <label class="sr-only" for={ctlId('reason', tender.id)}>Refund reason</label>
            <textarea
              id={ctlId('reason', tender.id)}
              class="refund-textarea"
              placeholder="Refund reason (required)…"
              rows="2"
              bind:value={refundReasons[tender.id]}
            ></textarea>
            <button
              type="button"
              class="btn-refund"
              disabled={refundPinButtonDisabled(tender, {
                refundBusy,
                reason: refundReasons[tender.id],
                amountField: refundAmounts[tender.id],
              })}
              title={refundAmountInvalidTitle(tender, refundAmounts[tender.id])}
              on:click={() => dispatch('refund', tender)}
            >
              {refundBusy
                ? 'Processing…'
                : `Refund ${$moneyDisplay.format(refundButtonAmountLabel(tender, refundAmounts[tender.id]))}`}
            </button>
          </div>
        {:else if !canRefund && tenderRefundableForUi(tender) > 0}
          <p class="refund-locked">{noRefundPermissionHint}</p>
        {/if}
      </div>
    {/each}
  </div>
{/if}

<style>
  .ord-draw-payments {
    margin: var(--space-md) 0;
    padding: var(--space-md);
    background: var(--color-field-mist);
    border-radius: var(--radius-bento-md);
  }

  .ord-draw-section-title {
    font-size: var(--text-xs);
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    margin: 0 0 var(--space-sm);
  }

  .ord-draw-section-title--sm {
    margin-bottom: var(--space-xs);
  }

  .sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
  }

  .payment-row {
    padding-bottom: var(--space-md);
    margin-bottom: var(--space-md);
    border-bottom: 1px dashed var(--color-stroke-sand);
  }

  .payment-row:last-child {
    border-bottom: none;
    margin-bottom: 0;
    padding-bottom: 0;
  }

  .payment-row-top {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: var(--space-sm);
  }

  .payment-method {
    font-weight: 800;
    font-size: var(--text-sm);
    color: var(--color-text-ink);
  }

  .payment-amt {
    font-weight: 900;
    font-size: var(--text-sm);
    color: var(--color-text-ink);
  }

  .payment-status {
    display: inline-block;
    margin-top: 4px;
    font-size: 10px;
    font-weight: 800;
    text-transform: capitalize;
    color: var(--color-text-pebble);
  }

  .refunded-line {
    margin: 6px 0 0;
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-pebble);
  }

  .refund-box {
    margin-top: var(--space-sm);
    display: flex;
    flex-direction: column;
    gap: var(--space-sm);
  }

  .refund-amt-row {
    display: flex;
    align-items: center;
    gap: var(--space-sm);
    flex-wrap: wrap;
  }

  .refund-amt-label {
    font-size: var(--text-xs);
    font-weight: 800;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.05em;
  }

  .refund-amt-input {
    flex: 1;
    min-width: 100px;
    box-sizing: border-box;
    border-radius: var(--radius-bento-sm);
    border: 2px solid var(--color-stroke-sand);
    padding: var(--space-sm);
    font-family: inherit;
    font-size: var(--text-sm);
  }

  .btn-refund-full {
    padding: var(--space-sm) var(--space-md);
    border-radius: var(--radius-bento-sm);
    border: 2px solid var(--color-stroke-sand);
    background: transparent;
    color: var(--color-text-ink);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    font-size: var(--text-xs);
  }

  .btn-refund-full:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .refund-textarea {
    width: 100%;
    box-sizing: border-box;
    border-radius: var(--radius-bento-sm);
    border: 2px solid var(--color-stroke-sand);
    padding: var(--space-sm);
    font-family: inherit;
    font-size: var(--text-sm);
  }

  .btn-refund {
    width: 100%;
    padding: var(--space-sm);
    border-radius: var(--radius-bento-sm);
    border: none;
    background: var(--color-brand-persimmon);
    color: var(--color-text-inverse);
    font-weight: 900;
    cursor: pointer;
    min-height: 44px;
    font-family: inherit;
    font-size: var(--text-xs);
  }

  .btn-refund:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }

  .refund-locked {
    margin: var(--space-sm) 0 0;
    font-size: var(--text-xs);
    font-weight: 700;
    color: var(--color-text-pebble);
  }
</style>
