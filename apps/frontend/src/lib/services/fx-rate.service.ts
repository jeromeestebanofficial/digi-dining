/**
 * Client-side FX rate fetch via same-origin /api/fx proxy + short TTL cache.
 * Amounts are in branch (base) currency; multiply by rate to get target currency.
 */

const CACHE_TTL_MS = 30 * 60 * 1000;

type CacheEntry = { rate: number; at: number };
const memoryCache = new Map<string, CacheEntry>();

function cacheKey(from: string, to: string): string {
  return `${from.toUpperCase()}|${to.toUpperCase()}`;
}

export function getCachedFxRate(from: string, to: string): number | null {
  const fromU = from.toUpperCase();
  const toU = to.toUpperCase();
  if (fromU === toU) return 1;
  const k = cacheKey(fromU, toU);
  const e = memoryCache.get(k);
  if (!e) return null;
  if (Date.now() - e.at > CACHE_TTL_MS) {
    memoryCache.delete(k);
    return null;
  }
  return e.rate;
}

export function setCachedFxRate(from: string, to: string, rate: number): void {
  const fromU = from.toUpperCase();
  const toU = to.toUpperCase();
  memoryCache.set(cacheKey(fromU, toU), { rate, at: Date.now() });
}

export type FxFetchResult =
  | { ok: true; rate: number }
  | { ok: false; error: string };

/**
 * Fetch rate from SvelteKit proxy (browser-safe, no CORS to fxapi.app).
 */
export async function fetchFxRateViaProxy(
  from: string,
  to: string,
  fetchImpl: typeof fetch = fetch,
): Promise<FxFetchResult> {
  const fromU = from.toUpperCase();
  const toU = to.toUpperCase();
  if (fromU === toU) {
    setCachedFxRate(fromU, toU, 1);
    return { ok: true, rate: 1 };
  }

  const cached = getCachedFxRate(fromU, toU);
  if (cached != null) {
    return { ok: true, rate: cached };
  }

  try {
    const res = await fetchImpl(`/api/fx/${encodeURIComponent(fromU)}/${encodeURIComponent(toU)}`, {
      headers: { Accept: 'application/json' },
    });
    const body = (await res.json().catch(() => ({}))) as { rate?: number; error?: string };
    if (!res.ok) {
      return { ok: false, error: body.error ?? `HTTP ${res.status}` };
    }
    const rate = typeof body.rate === 'number' && Number.isFinite(body.rate) ? body.rate : null;
    if (rate == null) {
      return { ok: false, error: 'Invalid rate' };
    }
    setCachedFxRate(fromU, toU, rate);
    return { ok: true, rate };
  } catch (e) {
    const msg = e instanceof Error ? e.message : 'Network error';
    return { ok: false, error: msg };
  }
}
