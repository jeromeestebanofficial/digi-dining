/**
 * Stale-While-Revalidate (SWR) cache.
 * L1: in-memory Map — sub-ms reads, lost on page reload.
 * L2: localStorage   — persists across reloads, enables cache-first loading.
 *
 * Usage (simple):
 *   const data = await swrFetch('menu_branchXYZ', fetchFn, { ttl: 5*60*1000, onUpdate: d => (items = d) });
 */

export interface SwrEntry<T> {
  data: T;
  cachedAt: number;
  ttl: number;
}

export interface SwrOptions<T> {
  /** How long data is considered fresh (ms). Default: 5 min. */
  ttl?: number;
  /** Max age before we block on network instead of serving stale (ms). Default: 30 min. */
  staleTtl?: number;
  /** Called when a background revalidation finishes with new data. */
  onUpdate?: (data: T) => void;
  /** Persist to localStorage. Default: true. */
  persist?: boolean;
}

const L1 = new Map<string, SwrEntry<unknown>>();
const LS_PREFIX = 'dd_swr_';

function lsKey(k: string) { return LS_PREFIX + k; }

function readL2<T>(key: string): SwrEntry<T> | null {
  if (typeof localStorage === 'undefined') return null;
  try {
    const raw = localStorage.getItem(lsKey(key));
    return raw ? (JSON.parse(raw) as SwrEntry<T>) : null;
  } catch { return null; }
}

function writeL2<T>(key: string, entry: SwrEntry<T>): void {
  if (typeof localStorage === 'undefined') return;
  try { localStorage.setItem(lsKey(key), JSON.stringify(entry)); } catch { /* quota */ }
}

function removeL2(key: string): void {
  if (typeof localStorage === 'undefined') return;
  try { localStorage.removeItem(lsKey(key)); } catch { /* ignore */ }
}

/** Read from cache (L1 then L2). Returns null if absent. Does not check TTL. */
export function swrGet<T>(key: string): T | null {
  const l1 = L1.get(key) as SwrEntry<T> | undefined;
  if (l1) return l1.data;
  const l2 = readL2<T>(key);
  if (l2) { L1.set(key, l2 as SwrEntry<unknown>); return l2.data; }
  return null;
}

/** Write to cache (L1 + optionally L2). */
export function swrSet<T>(key: string, data: T, ttl = 5 * 60_000, persist = true): void {
  const entry: SwrEntry<T> = { data, cachedAt: Date.now(), ttl };
  L1.set(key, entry as SwrEntry<unknown>);
  if (persist) writeL2(key, entry);
}

/** Returns true when the entry is absent or older than `ttl`. */
export function swrIsStale(key: string, ttl?: number): boolean {
  const l1 = L1.get(key);
  const entry = l1 ?? readL2<unknown>(key);
  if (!entry) return true;
  return (Date.now() - entry.cachedAt) > (ttl ?? entry.ttl);
}

/** Remove a single key from L1 + L2. */
export function swrInvalidate(key: string): void {
  L1.delete(key);
  removeL2(key);
}

/** Remove all keys that start with `prefix` from L1 + L2. */
export function swrInvalidatePrefix(prefix: string): void {
  for (const k of [...L1.keys()]) if (k.startsWith(prefix)) L1.delete(k);
  if (typeof localStorage === 'undefined') return;
  const toRemove: string[] = [];
  for (let i = 0; i < localStorage.length; i++) {
    const k = localStorage.key(i) ?? '';
    if (k.startsWith(LS_PREFIX + prefix)) toRemove.push(k);
  }
  toRemove.forEach((k) => localStorage.removeItem(k));
}

/** Remove cache entries matching an arbitrary predicate. */
export function swrInvalidateWhere(predicate: (key: string) => boolean): void {
  for (const k of [...L1.keys()]) {
    if (predicate(k)) L1.delete(k);
  }
  if (typeof localStorage === 'undefined') return;
  const toRemove: string[] = [];
  for (let i = 0; i < localStorage.length; i++) {
    const raw = localStorage.key(i) ?? '';
    if (!raw.startsWith(LS_PREFIX)) continue;
    const key = raw.slice(LS_PREFIX.length);
    if (predicate(key)) toRemove.push(raw);
  }
  toRemove.forEach((k) => localStorage.removeItem(k));
}

/**
 * Core SWR fetch.
 *
 * - Fresh cache   → return immediately (zero network).
 * - Stale cache   → return cached data instantly + refresh in background → call onUpdate.
 * - No / too-old  → block on network, then cache.
 */
export async function swrFetch<T>(
  key: string,
  fetcher: () => Promise<T>,
  opts: SwrOptions<T> = {},
): Promise<{ data: T; fromCache: boolean }> {
  const { ttl = 5 * 60_000, staleTtl = 30 * 60_000, onUpdate, persist = true } = opts;

  const l2 = readL2<T>(key);
  if (l2 && !L1.has(key)) L1.set(key, l2 as SwrEntry<unknown>);
  const entry = (L1.get(key) as SwrEntry<T> | undefined) ?? l2;

  if (entry) {
    const age = Date.now() - entry.cachedAt;

    if (age < ttl) {
      return { data: entry.data, fromCache: true };
    }

    if (age < staleTtl) {
      // Background revalidation — caller gets stale data immediately
      void (async () => {
        try {
          const fresh = await fetcher();
          swrSet(key, fresh, ttl, persist);
          onUpdate?.(fresh);
        } catch { /* keep showing stale — better than nothing */ }
      })();
      return { data: entry.data, fromCache: true };
    }
  }

  // Cache absent or expired beyond staleTtl — must block
  const data = await fetcher();
  swrSet(key, data, ttl, persist);
  return { data, fromCache: false };
}
