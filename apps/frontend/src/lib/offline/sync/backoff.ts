// Exponential backoff with jitter. Used by the sync engine to schedule the
// next attempt for a failing op without thundering-herd retries across devices.

const BASE_MS = 1_000;
const CAP_MS = 60_000; // 1 minute — keeps time-critical ops surfaced faster
const JITTER_MS = 500;

/**
 * Returns the absolute wall-clock ms when the op should next be attempted.
 *   attempt 1 →  ~1s
 *   attempt 2 →  ~2s
 *   attempt 3 →  ~4s
 *   attempt 4 →  ~8s
 *   attempt 5 → ~16s
 *   attempt 6 → ~32s
 *   attempt 7 → ~60s (cap-by-2^n)
 *   attempt 8 → capped at 60s
 */
export function nextAttemptAt(attempts: number, now: number = Date.now()): number {
  const exp = Math.min(BASE_MS * 2 ** Math.max(0, attempts - 1), CAP_MS);
  const jitter = Math.floor(Math.random() * JITTER_MS);
  return now + exp + jitter;
}

/** After this many attempts, mark op as `failed` and surface in the UI. */
export const MAX_ATTEMPTS = 8;
