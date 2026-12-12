// Formatting helpers for dates, currency, and numbers

/** ISO 4217 fallback when no branch is selected (schema: branch.currency). */
export const DEFAULT_BRANCH_CURRENCY = 'USD';

export function resolveBranchCurrency(
  branch: { currency?: string } | null | undefined,
  fallback = DEFAULT_BRANCH_CURRENCY,
): string {
  const c = branch?.currency?.trim();
  if (c && /^[A-Za-z]{3}$/.test(c)) return c.toUpperCase();
  return fallback;
}

/** Symbol for inline inputs/labels (e.g. cost field prefix). */
export function getCurrencySymbol(currency: string): string {
  const code = (currency || DEFAULT_BRANCH_CURRENCY).trim().toUpperCase() || DEFAULT_BRANCH_CURRENCY;
  try {
    const parts = new Intl.NumberFormat(undefined, { style: 'currency', currency: code }).formatToParts(1);
    return parts.find((p) => p.type === 'currency')?.value ?? code;
  } catch {
    return code;
  }
}

/**
 * Format a monetary amount for display. Pass `resolveBranchCurrency($activeBranch)` so the
 * active branch’s ISO currency (PRD branch settings) is used app-wide.
 */
export function formatCurrency(
  amount: number | string | null | undefined,
  currency: string = DEFAULT_BRANCH_CURRENCY,
): string {
  if (amount === null || amount === undefined) return '—';
  const n = typeof amount === 'string' ? Number(amount) : amount;
  if (!Number.isFinite(n)) return '—';
  const code = (currency || DEFAULT_BRANCH_CURRENCY).trim().toUpperCase() || DEFAULT_BRANCH_CURRENCY;
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency: code }).format(n);
  } catch {
    return `${code} ${n.toFixed(2)}`;
  }
}

export function formatDate(dateStr: string, locale = 'en-PH'): string {
  return new Intl.DateTimeFormat(locale, { dateStyle: 'medium' }).format(new Date(dateStr));
}

export function formatDateTime(dateStr: string, locale = 'en-PH'): string {
  return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(
    new Date(dateStr)
  );
}

export function formatNumber(value: number): string {
  return new Intl.NumberFormat(undefined).format(value);
}
