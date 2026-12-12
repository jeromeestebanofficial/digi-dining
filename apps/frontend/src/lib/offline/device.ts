// Stable device identifier persisted in Dexie `meta`. The server uses this as
// part of the (tenant, branch, device, entity) cursor key — wiping the cache
// regenerates the device_id so the next pull starts fresh from server-side
// truth instead of replaying old deltas.

import { v4 as uuid } from 'uuid';

import { db, getMeta, META_KEYS, setMeta } from './db';

let cached: string | null = null;

export async function getDeviceId(): Promise<string> {
  if (cached) return cached;
  const existing = await getMeta<string | null>(META_KEYS.DEVICE_ID, null);
  if (existing) {
    cached = existing;
    return existing;
  }
  // One-time migration: adopt any ID previously stored in localStorage by the
  // legacy ensureDeviceId() so the device keeps the same identity on the server
  // rather than appearing as a new device and losing its sync cursors.
  const migrated =
    typeof localStorage !== 'undefined' ? localStorage.getItem('dd_device_id') : null;
  const id = migrated ?? uuid();
  await setMeta(META_KEYS.DEVICE_ID, id);
  if (migrated && typeof localStorage !== 'undefined') {
    localStorage.removeItem('dd_device_id');
  }
  cached = id;
  return id;
}

/** Synchronous accessor — returns null until `getDeviceId()` has been awaited at least once. */
export function deviceIdSync(): string | null {
  return cached;
}

/**
 * Used by tests / the "Reset offline cache" admin tool. Drops everything in the
 * Dexie database and clears the in-memory cache. Use sparingly — this is a
 * destructive operation; any unsynced outbox ops will be lost.
 */
export async function resetOfflineCache(): Promise<void> {
  cached = null;
  await db.delete();
  await db.open();
}
