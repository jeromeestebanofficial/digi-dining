/**
 * Request deduplicator.
 * If the same key is requested concurrently, all callers share one in-flight Promise.
 * Prevents redundant API calls when multiple components mount simultaneously.
 */
const inflight = new Map<string, Promise<unknown>>();

export async function dedup<T>(key: string, fn: () => Promise<T>): Promise<T> {
  const existing = inflight.get(key);
  if (existing) return existing as Promise<T>;
  const promise = fn().finally(() => inflight.delete(key));
  inflight.set(key, promise as Promise<unknown>);
  return promise;
}

/**
 * Simple debounce — returns a function that delays calling `fn` until
 * `wait` ms after the last call. Returns the most recent result via Promise.
 */
export function debounce<T extends (...args: unknown[]) => unknown>(
  fn: T,
  wait: number,
): (...args: Parameters<T>) => Promise<ReturnType<T>> {
  let timer: ReturnType<typeof setTimeout> | null = null;
  let resolvePending: ((v: ReturnType<T>) => void) | null = null;
  let rejectPending: ((e: unknown) => void) | null = null;

  return (...args: Parameters<T>): Promise<ReturnType<T>> => {
    if (timer) clearTimeout(timer);
    return new Promise<ReturnType<T>>((resolve, reject) => {
      resolvePending = resolve as (v: ReturnType<T>) => void;
      rejectPending = reject;
      timer = setTimeout(async () => {
        try {
          const result = await (fn(...args) as Promise<ReturnType<T>>);
          resolvePending?.(result);
        } catch (e) {
          rejectPending?.(e);
        }
      }, wait);
    });
  };
}
