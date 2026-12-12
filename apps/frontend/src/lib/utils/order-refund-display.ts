import type { ApiOrderTender } from '$lib/types/order.types';
import { clampRefundAmountToCeiling } from '$lib/offline/repositories/payments.repo';

/** Remaining refundable when API/cache omits `refundable_amount` on a tender. */
export function tenderRefundableForUi(tender: ApiOrderTender): number {
  const raw = tender.refundable_amount;
  if (raw != null && String(raw).trim() !== '') {
    const n = Number(raw);
    if (Number.isFinite(n) && n >= 0) return Math.round(n * 100) / 100;
  }
  const amount = Number(tender.amount ?? 0);
  const refunded = Number(tender.refunded_amount ?? 0);
  return Math.max(0, Math.round((amount - refunded) * 100) / 100);
}

export function parsedRefundAmountForTender(
  tender: ApiOrderTender,
  amountField: string | undefined,
): { ok: true; amount: number } | { ok: false; message: string } {
  const max = tenderRefundableForUi(tender);
  if (!(max > 0)) return { ok: false, message: 'Nothing to refund.' };
  const raw = (amountField ?? '').trim();
  const n = raw === '' ? max : Number(raw);
  if (!Number.isFinite(n) || n <= 0) return { ok: false, message: 'Enter a valid refund amount.' };
  const amount = clampRefundAmountToCeiling(n, max);
  if (!(amount > 0.001)) return { ok: false, message: 'Enter a valid refund amount.' };
  return { ok: true, amount };
}

export function refundPinButtonDisabled(tender: ApiOrderTender, ctx: {
  refundBusy: boolean;
  reason?: string;
  amountField?: string;
}): boolean {
  return (
    ctx.refundBusy ||
    !(ctx.reason ?? '').trim() ||
    !parsedRefundAmountForTender(tender, ctx.amountField).ok
  );
}

export function refundButtonAmountLabel(tender: ApiOrderTender, amountField?: string): string {
  const p = parsedRefundAmountForTender(tender, amountField);
  return String(p.ok ? p.amount : tenderRefundableForUi(tender));
}

export function refundAmountInvalidTitle(
  tender: ApiOrderTender,
  amountField?: string,
): string | undefined {
  return parsedRefundAmountForTender(tender, amountField).ok ? undefined : 'Enter a valid refund amount.';
}
