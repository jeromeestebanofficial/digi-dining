/**
 * Pure helpers for POS cash-tender validation. Kept outside the Svelte file
 * so we can unit-test them without rendering the page.
 *
 * Policy (product decision, logged on 2026-05-04):
 *   - Amount Tendered is REQUIRED for cash payment.
 *   - Must be >= the remaining due. Partial cash tenders are NOT allowed.
 *   - Overtender is allowed — the difference is displayed as change back.
 */

export type TenderValidation =
  | { ok: true; tender: number; change: number }
  | { ok: false; reason: 'required' | 'too_low'; message: string };

const FLOAT_EPSILON = 0.009; // one tenth of a cent, to allow safe currency rounding

export function validateTender(cashAmount: number, remainingDue: number): TenderValidation {
  const due = Math.max(0, Number(remainingDue) || 0);

  if (!Number.isFinite(cashAmount) || cashAmount <= 0) {
    return {
      ok: false,
      reason: 'required',
      message: 'Enter the amount tendered to continue.',
    };
  }

  if (cashAmount + FLOAT_EPSILON < due) {
    return {
      ok: false,
      reason: 'too_low',
      message: `Amount tendered must be at least ${due.toFixed(2)}.`,
    };
  }

  return {
    ok: true,
    tender: cashAmount,
    change: Math.max(0, Math.round((cashAmount - due) * 100) / 100),
  };
}
