import { derived, get, writable } from 'svelte/store';
import { activeBranch } from '$lib/stores/branch.store';
import { formatCurrency, resolveBranchCurrency } from '$lib/utils/format';
import { fetchFxRateViaProxy, getCachedFxRate, setCachedFxRate } from '$lib/services/fx-rate.service';
import { exchangeRateService } from '$lib/services/exchange-rate.service';

/** localStorage key for optional display currency (ISO 4217). Absent = follow active branch. */
export const DISPLAY_CURRENCY_STORAGE_KEY = 'dd_display_currency';

/**
 * When set to a 3-letter code, amounts in branch currency are converted for display.
 * `null` = show in active branch currency (no conversion, no extra FX fetch).
 */
export const displayCurrencyOverride = writable<string | null>(null);

export type FxRateState = {
  from: string;
  to: string;
  rate: number | null;
  loading: boolean;
  error: boolean;
  /** True when the rate is from a stale fallback (API was unavailable). */
  stale: boolean;
};

export const fxRateState = writable<FxRateState>({
  from: '',
  to: '',
  rate: null,
  loading: false,
  error: false,
  stale: false,
});

let refreshSeq = 0;

/** Read persisted override (browser only). Safe to call from onMount. */
export function hydrateDisplayCurrencyFromStorage(): void {
  if (typeof localStorage === 'undefined') return;
  const v = localStorage.getItem(DISPLAY_CURRENCY_STORAGE_KEY)?.trim();
  if (v && /^[A-Za-z]{3}$/.test(v)) {
    displayCurrencyOverride.set(v.toUpperCase());
  }
}

/** Persist override; pass `null` to follow branch and clear storage. */
export function setDisplayCurrencyOverride(code: string | null): void {
  if (typeof localStorage !== 'undefined') {
    if (code && /^[A-Za-z]{3}$/.test(code)) {
      localStorage.setItem(DISPLAY_CURRENCY_STORAGE_KEY, code.toUpperCase());
    } else {
      localStorage.removeItem(DISPLAY_CURRENCY_STORAGE_KEY);
    }
  }
  displayCurrencyOverride.set(code && /^[A-Za-z]{3}$/.test(code) ? code.toUpperCase() : null);
}

/**
 * Loads FX rate for (branchCurrency → display target).
 *
 * Priority:
 *   1. In-memory proxy cache (instantaneous)
 *   2. Backend cached rate (offline-safe, updated hourly by cron)
 *   3. External API proxy (real-time, may fail offline)
 *
 * Ignores stale responses when a newer refresh was started (race guard).
 */
export async function refreshFxRateForCurrentPair(): Promise<void> {
  const seq = ++refreshSeq;
  const branchCurrency = resolveBranchCurrency(get(activeBranch));
  const o = get(displayCurrencyOverride);
  const target = o && /^[A-Za-z]{3}$/.test(o) ? o.toUpperCase() : branchCurrency;

  if (seq !== refreshSeq) return;

  if (branchCurrency === target) {
    fxRateState.set({ from: branchCurrency, to: target, rate: 1, loading: false, error: false, stale: false });
    return;
  }

  // 1. In-memory proxy cache
  const cached = getCachedFxRate(branchCurrency, target);
  if (cached != null) {
    fxRateState.set({ from: branchCurrency, to: target, rate: cached, loading: false, error: false, stale: false });
    return;
  }

  // Show loading while we fetch
  fxRateState.set({ from: branchCurrency, to: target, rate: null, loading: true, error: false, stale: false });

  // 2. Backend cached rate (offline-first)
  try {
    const backendRates = await exchangeRateService.getLatestRates();
    if (seq !== refreshSeq) return;

    // Backend stores rates from tenant base → targets; try direct match
    const rateEntry = backendRates.rates[target] ?? backendRates.rates[branchCurrency];
    let rate: number | null = null;
    let isStale = false;

    if (backendRates.base === branchCurrency && backendRates.rates[target]) {
      rate = backendRates.rates[target].rate;
      isStale = backendRates.rates[target].is_stale;
    } else if (backendRates.base === target && backendRates.rates[branchCurrency]) {
      const inverse = backendRates.rates[branchCurrency].rate;
      rate = inverse > 0 ? 1 / inverse : null;
      isStale = backendRates.rates[branchCurrency].is_stale;
    }

    if (rate != null) {
      setCachedFxRate(branchCurrency, target, rate);
      fxRateState.set({ from: branchCurrency, to: target, rate, loading: false, error: false, stale: isStale });
      return;
    }
  } catch {
    // Backend unreachable — fall through to direct proxy
  }

  if (seq !== refreshSeq) return;

  // 3. Direct API proxy fallback
  const result = await fetchFxRateViaProxy(branchCurrency, target);
  if (seq !== refreshSeq) return;

  if (!result.ok) {
    fxRateState.set({ from: branchCurrency, to: target, rate: null, loading: false, error: true, stale: false });
    return;
  }

  setCachedFxRate(branchCurrency, target, result.rate);
  fxRateState.set({ from: branchCurrency, to: target, rate: result.rate, loading: false, error: false, stale: false });
}

/**
 * Subscribe in the app shell so branch / display changes refetch rates.
 * Returns an unsubscribe function.
 */
export function subscribeFxRateAutoRefresh(): () => void {
  const run = () => { void refreshFxRateForCurrentPair(); };
  const u1 = activeBranch.subscribe(run);
  const u2 = displayCurrencyOverride.subscribe(run);
  run();
  return () => { u1(); u2(); };
}

/**
 * Reactive display helper.
 * `format(amount)` converts branch-currency amounts for display only.
 * Never use for financial calculations, exports, or stored data.
 */
export const moneyDisplay = derived(
  [activeBranch, displayCurrencyOverride, fxRateState],
  ([$branch, $override, $fx]) => {
    const branchCurrency = resolveBranchCurrency($branch);
    const target =
      $override && /^[A-Za-z]{3}$/.test($override)
        ? $override.toUpperCase()
        : branchCurrency;
    const needsConversion = branchCurrency !== target;
    const pairOk = $fx.from === branchCurrency && $fx.to === target;
    const rate = !needsConversion ? 1 : pairOk && $fx.rate != null ? $fx.rate : null;

    function format(amount: number | string | null | undefined): string {
      if (amount === null || amount === undefined) return '—';
      const n = typeof amount === 'string' ? Number(amount) : amount;
      if (!Number.isFinite(n)) return '—';

      if (needsConversion) {
        if ($fx.loading && rate == null) return '…';
        if ($fx.error && rate == null) return '—';
      }

      const r = rate ?? 1;
      return formatCurrency(n * r, target);
    }

    return {
      branchCurrency,
      displayCurrency: target,
      isConverted: needsConversion,
      /** True when conversion is active and rate came from a stale fallback. */
      stale: Boolean(needsConversion && $fx.stale),
      format,
      loading: Boolean(needsConversion && $fx.loading),
      error: Boolean(needsConversion && $fx.error && rate == null),
    };
  },
);
