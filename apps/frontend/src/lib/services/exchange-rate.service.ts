import { api } from './api';

export interface CachedRate {
  rate: number;
  is_stale: boolean;
  rate_date: string;
  updated_at: string;
}

export interface LatestRatesResponse {
  base: string;
  rates: Record<string, CachedRate>;
}

export interface SingleRateResponse {
  from: string;
  to: string;
  rate: number;
  is_stale: boolean;
  rate_date: string;
}

export interface CurrencyBreakdown {
  currency: string;
  revenue: number;
  orders: number;
}

export interface EagleViewResponse {
  base_currency: string;
  currency_breakdown: CurrencyBreakdown[];
  combined_base: {
    currency: string;
    amount: number;
    is_stale: boolean;
  };
  period: { from: string; to: string };
}

// In-memory cache so we don't hammer the backend on every page load
let _ratesCache: { data: LatestRatesResponse; fetchedAt: number } | null = null;
const CACHE_TTL_MS = 5 * 60 * 1000; // 5 minutes

export const exchangeRateService = {
  /**
   * Get all latest cached rates from the tenant's base currency.
   * Result is cached in-memory for 5 minutes.
   */
  async getLatestRates(force = false): Promise<LatestRatesResponse> {
    const now = Date.now();
    if (!force && _ratesCache && now - _ratesCache.fetchedAt < CACHE_TTL_MS) {
      return _ratesCache.data;
    }
    const data = await api.get<LatestRatesResponse>('/v1/finance/fx/rates');
    _ratesCache = { data, fetchedAt: now };
    return data;
  },

  /**
   * Get one specific rate pair from the backend cache.
   * Falls back to most recent if exact date not stored.
   */
  getRate(from: string, to: string, date?: string): Promise<SingleRateResponse> {
    const params = new URLSearchParams({ from, to });
    if (date) params.set('date', date);
    return api.get<SingleRateResponse>(`/v1/finance/fx/rate?${params}`);
  },

  /**
   * Owner eagle-view: currency breakdown + base-normalised total.
   */
  getEagleView(from?: string, to?: string): Promise<EagleViewResponse> {
    const params = new URLSearchParams();
    if (from) params.set('from', from);
    if (to)   params.set('to', to);
    const qs = params.toString();
    return api.get<EagleViewResponse>(`/v1/finance/fx/eagle-view${qs ? '?' + qs : ''}`);
  },

  /** Invalidate the in-memory cache (call after branch switch). */
  invalidateCache(): void {
    _ratesCache = null;
  },
};
