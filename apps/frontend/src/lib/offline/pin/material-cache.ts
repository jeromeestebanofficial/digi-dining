/**
 * Offline PIN verification material cache.
 *
 * Stores the server-issued bcrypt `pin_hash` plus flags/counters in Dexie so
 * `cancelOrderOffline`, `voidOrderOffline`, and any future PIN-gated repo
 * methods can replay `PinController::verifyForAction()` locally while the
 * device has no network.
 *
 * Threat model (also documented on the backend endpoint):
 *   - A 6-digit PIN has ~1e6 possible values. An attacker with IndexedDB
 *     access can brute force the bcrypt hash offline. Mitigations:
 *       1. The endpoint only serves owner/manager — we never cache hashes
 *          for staff/cashier accounts that have no offline privileges anyway.
 *       2. The cache is scoped to the logged-in `user_id` and purged on
 *          logout or tenant switch (see `clearPinVerifyMaterial`).
 *       3. Lockout counters mirror the server (MAX_FAILED, LOCKOUT_MINUTES)
 *          so offline brute-force attempts are rate-limited at the UI layer.
 *       4. Server remains authoritative on replay — every outbox op carries
 *          the raw PIN and is re-verified against the authoritative hash.
 *
 * We deliberately DO NOT attempt WebCrypto "encryption at rest" of the hash
 * because the encryption key would need to live next to the ciphertext in the
 * same origin, providing only obfuscation. If tenants need stronger offline
 * guarantees, the product option is to keep PIN-gated actions online-only
 * (toggle via `OFFLINE_PIN_ENABLED`).
 */

import { db, META_KEYS } from '$lib/offline/db';

export interface PinVerifyMaterial {
  user_id: number;
  /** Laravel bcrypt hash — `$2y$<cost>$...`. Treat as opaque. */
  pin_hash: string;
  pin_must_change: boolean;
  pin_locked: boolean;
  pin_locked_until: string | null;
  hash_updated_at: string | null;
  /** Server policy — mirrored on the client so the counters match. */
  max_failed: number;
  lockout_minutes: number;
  issued_at: string;
  /** Local wall clock when this cache entry was last refreshed. */
  cached_at: number;
}

export interface PinOfflineState {
  user_id: number;
  failed_attempts: number;
  locked_until_ms: number | null;
  last_failed_at_ms: number | null;
}

export interface ManagerPinBundleRow {
  user_id: number;
  name: string;
  pin_hash: string;
  pin_must_change: boolean;
  pin_locked: boolean;
  pin_locked_until: string | null;
}

export interface ManagerPinBundle {
  tenant_id: string;
  users: ManagerPinBundleRow[];
  max_failed: number;
  lockout_minutes: number;
  issued_at: string;
  cached_at: number;
}

/**
 * Persist the verify-material blob. Keyed by the active user_id so a device
 * shared between manager accounts doesn't leak one manager's hash to another.
 */
export async function storePinVerifyMaterial(material: PinVerifyMaterial): Promise<void> {
  await db.meta.put({
    key: META_KEYS.PIN_VERIFY_MATERIAL,
    value: material,
    updated_at: Date.now(),
  });
}

export async function loadPinVerifyMaterial(userId: number): Promise<PinVerifyMaterial | null> {
  const row = await db.meta.get(META_KEYS.PIN_VERIFY_MATERIAL);
  if (!row) return null;
  const v = row.value as PinVerifyMaterial | null;
  if (!v || v.user_id !== userId) return null;
  return v;
}

export async function storeManagerPinBundle(bundle: ManagerPinBundle): Promise<void> {
  await db.meta.put({
    key: META_KEYS.PIN_MANAGER_BUNDLE,
    value: bundle,
    updated_at: Date.now(),
  });
}

export async function loadManagerPinBundle(tenantId: string): Promise<ManagerPinBundle | null> {
  const row = await db.meta.get(META_KEYS.PIN_MANAGER_BUNDLE);
  if (!row) return null;
  const v = row.value as ManagerPinBundle | null;
  if (!v || v.tenant_id !== tenantId) return null;
  return v;
}

/**
 * Drop the cached hash and lockout state. Called from:
 *   - logoutAndRedirect (so the next user does not inherit the previous hash)
 *   - after a successful PIN change (stale hash would now reject the new PIN)
 *   - when bootstrap detects a tenant/user switch
 */
export async function clearPinVerifyMaterial(): Promise<void> {
  await db.meta.delete(META_KEYS.PIN_VERIFY_MATERIAL);
  await db.meta.delete(META_KEYS.PIN_OFFLINE_STATE);
  await db.meta.delete(META_KEYS.PIN_MANAGER_BUNDLE);
}

export async function loadPinOfflineState(userId: number): Promise<PinOfflineState> {
  const row = await db.meta.get(META_KEYS.PIN_OFFLINE_STATE);
  const v = row?.value as PinOfflineState | undefined;
  if (!v || v.user_id !== userId) {
    return { user_id: userId, failed_attempts: 0, locked_until_ms: null, last_failed_at_ms: null };
  }
  return v;
}

export async function storePinOfflineState(state: PinOfflineState): Promise<void> {
  await db.meta.put({
    key: META_KEYS.PIN_OFFLINE_STATE,
    value: state,
    updated_at: Date.now(),
  });
}
