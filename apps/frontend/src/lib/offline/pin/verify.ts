/**
 * Client-side mirror of `App\Http\Controllers\Api\V1\Auth\PinController::verifyForAction`.
 *
 * Called from repository methods (cancelOrderOffline, voidOrderOffline, …)
 * BEFORE any local mutation / outbox enqueue, so an incorrect offline PIN
 * never produces a dirty row or a queued op.
 *
 * The server remains the authoritative verifier — every outbox op still
 * carries the raw PIN and the backend re-runs `verifyForAction` on replay.
 * Local verification is a UX gate that:
 *   - matches online behaviour (wrong PIN is rejected immediately, same
 *     message as the server) and
 *   - prevents the dead-letter queue from filling up with provably-bad
 *     ops after reconnect.
 *
 * Manager bundle (`verify-material/managers`) lets staff with refund/void
 * permission verify any synced owner/manager PIN offline without swapping logins.
 *
 * See `material-cache.ts` and the backend verify-material endpoints for the
 * full threat model.
 */

import bcrypt from 'bcryptjs';

import type { AuthUser } from '$lib/types';

import {
  type ManagerPinBundle,
  type PinOfflineState,
  type PinVerifyMaterial,
  loadManagerPinBundle,
  loadPinOfflineState,
  loadPinVerifyMaterial,
  storeManagerPinBundle,
  storePinOfflineState,
  storePinVerifyMaterial,
} from './material-cache';

export const DEFAULT_PIN = '999999';
const ALLOWED_ROLES = ['owner', 'manager'] as const;

export type PinVerifyError =
  | 'role_forbidden'
  | 'not_bootstrapped'
  | 'locked'
  | 'must_change'
  | 'incorrect_default'
  | 'incorrect';

export interface PinVerifyResult {
  ok: boolean;
  error?: PinVerifyError;
  /** Human-readable message mirroring the server's copy. */
  message?: string;
  /** Populated when `error === 'locked'`. */
  locked_until_ms?: number;
}

interface CandidateMaterial {
  pin_hash: string;
  pin_must_change: boolean;
  pin_locked: boolean;
  pin_locked_until: string | null;
}

function laravelBcryptToStandard(hash: string): string {
  if (hash.startsWith('$2y$')) return `$2b$${hash.slice(4)}`;
  return hash;
}

function isLocked(state: PinOfflineState, now: number = Date.now()): boolean {
  return state.locked_until_ms !== null && state.locked_until_ms > now;
}

function hasPrivilegedRole(user: AuthUser | null): boolean {
  if (!user) return false;
  return (ALLOWED_ROLES as readonly string[]).includes(user.role);
}

/** Sessions that may open PIN-gated refund / void flows (includes cashier with permission). */
export function userMayUseOfflinePinGate(user: AuthUser | null): boolean {
  if (!user) return false;
  if (hasPrivilegedRole(user)) return true;
  const p = user.permissions ?? [];
  return p.includes('payments.refund') || p.includes('orders.void');
}

/**
 * Core offline verifier. Returns a result object rather than throwing so the
 * caller can decide whether to surface a modal error (typical UX) or abort
 * silently (programmatic paths).
 */
export async function verifyPinOffline(
  user: AuthUser | null,
  pin: string,
): Promise<PinVerifyResult> {
  if (!userMayUseOfflinePinGate(user)) {
    return {
      ok: false,
      error: 'role_forbidden',
      message: 'Your role is not authorised to perform this action.',
    };
  }

  const uid = user!.id;
  const state = await loadPinOfflineState(uid);
  const now = Date.now();

  if (isLocked(state, now)) {
    return {
      ok: false,
      error: 'locked',
      message: 'PIN is temporarily locked due to too many failed attempts. Try again later.',
      locked_until_ms: state.locked_until_ms!,
    };
  }

  const bundle = await loadManagerPinBundle(String(user!.tenant_id));
  const primary = hasPrivilegedRole(user) ? await loadPinVerifyMaterial(uid) : null;

  const maxFailed = bundle?.max_failed ?? primary?.max_failed ?? 5;
  const lockoutMinutes = bundle?.lockout_minutes ?? primary?.lockout_minutes ?? 15;

  const candidates: CandidateMaterial[] = [];
  if (bundle?.users?.length) {
    for (const row of bundle.users) {
      candidates.push({
        pin_hash: row.pin_hash,
        pin_must_change: row.pin_must_change,
        pin_locked: row.pin_locked,
        pin_locked_until: row.pin_locked_until,
      });
    }
  }
  if (primary && !candidates.some((c) => c.pin_hash === primary.pin_hash)) {
    candidates.push({
      pin_hash: primary.pin_hash,
      pin_must_change: primary.pin_must_change,
      pin_locked: primary.pin_locked,
      pin_locked_until: primary.pin_locked_until,
    });
  }

  const eligible = candidates.filter((c) => {
    if (c.pin_must_change) return false;
    if (c.pin_locked && c.pin_locked_until) {
      const serverLockMs = Date.parse(c.pin_locked_until);
      if (Number.isFinite(serverLockMs) && serverLockMs > now) return false;
    }
    return true;
  });

  if (eligible.length === 0) {
    const serverLocked = candidates.find((c) => {
      if (!c.pin_locked || !c.pin_locked_until) return false;
      const serverLockMs = Date.parse(c.pin_locked_until);
      return Number.isFinite(serverLockMs) && serverLockMs > now;
    });
    if (serverLocked?.pin_locked_until) {
      const serverLockMs = Date.parse(serverLocked.pin_locked_until);
      return {
        ok: false,
        error: 'locked',
        message:
          'PIN is temporarily locked due to too many failed attempts. Try again later.',
        locked_until_ms: serverLockMs,
      };
    }

    if (primary?.pin_must_change) {
      return {
        ok: false,
        error: 'must_change',
        message:
          'You must change your default PIN in Security Settings before performing this action.',
      };
    }

    return {
      ok: false,
      error: 'not_bootstrapped',
      message:
        'Offline PIN verification is not yet available on this device. Please connect to the internet and try again.',
    };
  }

  for (const c of eligible) {
    let matches = false;
    try {
      matches = await bcrypt.compare(pin, laravelBcryptToStandard(c.pin_hash));
    } catch {
      matches = false;
    }
    if (matches) {
      if (state.failed_attempts > 0 || state.locked_until_ms !== null) {
        await storePinOfflineState({
          user_id: uid,
          failed_attempts: 0,
          locked_until_ms: null,
          last_failed_at_ms: state.last_failed_at_ms,
        });
      }
      return { ok: true };
    }
  }

  const attempts = state.failed_attempts + 1;
  const next: PinOfflineState = {
    user_id: uid,
    failed_attempts: attempts,
    last_failed_at_ms: now,
    locked_until_ms:
      attempts >= maxFailed ? now + lockoutMinutes * 60 * 1000 : state.locked_until_ms,
  };
  await storePinOfflineState(next);
  if (attempts >= maxFailed) {
    return {
      ok: false,
      error: 'locked',
      message:
        'PIN is temporarily locked due to too many failed attempts. Try again later.',
      locked_until_ms: next.locked_until_ms!,
    };
  }
  return {
    ok: false,
    error: 'incorrect',
    message: 'Incorrect PIN.',
  };
}

/**
 * Fetch and cache PIN verify material from the server. Call when online:
 *   - after login (layout bootstrap)
 *   - after a successful PIN change (hash has rotated)
 *
 * Returns the stored material or `null` if the server refused (403/410), in
 * which case offline gated actions will correctly fail with `not_bootstrapped`
 * for owner/manager-only paths.
 */
export async function refreshPinVerifyMaterial(
  user: AuthUser | null,
  fetchMaterial: () => Promise<{
    data: {
      pin_hash: string;
      pin_must_change: boolean;
      pin_locked: boolean;
      pin_locked_until: string | null;
      hash_updated_at: string | null;
      max_failed: number;
      lockout_minutes: number;
      issued_at: string;
    };
  }>,
): Promise<PinVerifyMaterial | null> {
  if (!hasPrivilegedRole(user)) return null;
  try {
    const res = await fetchMaterial();
    const d = res.data;
    const next: PinVerifyMaterial = {
      user_id: user!.id,
      pin_hash: d.pin_hash,
      pin_must_change: d.pin_must_change,
      pin_locked: d.pin_locked,
      pin_locked_until: d.pin_locked_until,
      hash_updated_at: d.hash_updated_at,
      max_failed: d.max_failed,
      lockout_minutes: d.lockout_minutes,
      issued_at: d.issued_at,
      cached_at: Date.now(),
    };
    await storePinVerifyMaterial(next);
    return next;
  } catch {
    return null;
  }
}

export async function refreshManagerPinBundle(
  user: AuthUser | null,
  fetchBundle: () => Promise<{
    data: {
      users: ManagerPinBundle['users'];
      max_failed: number;
      lockout_minutes: number;
      issued_at: string;
    };
  }>,
): Promise<ManagerPinBundle | null> {
  if (!userMayUseOfflinePinGate(user)) return null;
  try {
    const res = await fetchBundle();
    const d = res.data;
    const next: ManagerPinBundle = {
      tenant_id: String(user!.tenant_id),
      users: d.users ?? [],
      max_failed: d.max_failed,
      lockout_minutes: d.lockout_minutes,
      issued_at: d.issued_at,
      cached_at: Date.now(),
    };
    await storeManagerPinBundle(next);
    return next;
  } catch {
    return null;
  }
}

/**
 * Error class thrown by repository methods when offline PIN verification
 * fails. Pages catch this to surface the same modal/toast they show for
 * server 403 responses.
 */
export class OfflinePinError extends Error {
  readonly error: PinVerifyError;
  readonly locked_until_ms?: number;
  constructor(result: PinVerifyResult) {
    super(result.message ?? 'PIN verification failed.');
    this.name = 'OfflinePinError';
    this.error = result.error ?? 'incorrect';
    this.locked_until_ms = result.locked_until_ms;
  }
}
