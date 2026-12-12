/**
 * Deduped in-app notifications for sync events.
 *
 * Rules:
 * - One toast per distinct failure until it's resolved or the TTL expires (4 h).
 * - Emits via the existing conflictToasts store so the OfflineStatusBadge renders it.
 * - Email sending is best-effort and gated by user preference.
 */

import { browser } from '$app/environment';
import { emitToast } from './sync/conflicts';

const DEDUP_TTL_MS = 4 * 60 * 60 * 1000; // 4 hours

function dedupKey(branchId: string, type: string, detail: string): string {
  return `dg:sn:${type}:${branchId}:${detail.slice(0, 40)}`;
}

// Tracks all failure dedup keys emitted for a branch so clearSyncNotifDedup
// can remove them even though they use error-message content as bucket keys.
function failRegistryKey(branchId: string): string {
  return `dg:sn:fail-registry:${branchId}`;
}

function getFailRegistry(branchId: string): string[] {
  if (!browser) return [];
  try {
    return JSON.parse(localStorage.getItem(failRegistryKey(branchId)) ?? '[]') as string[];
  } catch {
    return [];
  }
}

function registerFailKey(branchId: string, k: string): void {
  if (!browser) return;
  const keys = getFailRegistry(branchId);
  if (!keys.includes(k)) {
    keys.push(k);
    localStorage.setItem(failRegistryKey(branchId), JSON.stringify(keys));
  }
}

function alreadySent(k: string): boolean {
  if (!browser) return true;
  const raw = localStorage.getItem(k);
  if (!raw) return false;
  try {
    return Date.now() - (JSON.parse(raw) as { at: number }).at < DEDUP_TTL_MS;
  } catch {
    return false;
  }
}

function markSent(k: string): void {
  if (browser) localStorage.setItem(k, JSON.stringify({ at: Date.now() }));
}

/** Call when a push fails. Shows one toast per unique branchId+errorMsg pair. */
export function emitSyncFailureNotification(branchId: string, errorMsg: string): void {
  const k = dedupKey(branchId, 'fail', errorMsg);
  if (alreadySent(k)) return;
  markSent(k);
  registerFailKey(branchId, k);
  emitToast({
    kind: 'error',
    text: `Sync failed: ${errorMsg.slice(0, 80)}. Visit Sync Activity for details.`,
    durationMs: 8000,
  });
}

/** Call when conflict ops appear in the outbox. Deduped by count bucketing. */
export function emitSyncConflictNotification(branchId: string, count: number): void {
  const bucket = count === 1 ? '1' : count <= 5 ? '2-5' : '6+';
  const k = dedupKey(branchId, 'conflict', bucket);
  if (alreadySent(k)) return;
  markSent(k);
  emitToast({
    kind: 'warning',
    text: `${count} sync conflict${count !== 1 ? 's' : ''} need your review.`,
    durationMs: 6000,
  });
}

/**
 * Reset dedup so the next failure/conflict will re-show a toast.
 * Call when the user resolves or retries all stuck ops.
 */
export function clearSyncNotifDedup(branchId: string): void {
  if (!browser) return;
  // Clear all tracked failure keys (each uses error-message content as bucket)
  const failKeys = getFailRegistry(branchId);
  failKeys.forEach((k) => localStorage.removeItem(k));
  localStorage.removeItem(failRegistryKey(branchId));
  // Clear conflict keys (these use fixed count buckets)
  ['1', '2-5', '6+'].forEach((b) => localStorage.removeItem(dedupKey(branchId, 'conflict', b)));
}
