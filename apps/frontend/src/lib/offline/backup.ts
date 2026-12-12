/**
 * AES-GCM 256-bit encrypted database backup / restore (Fix 14).
 *
 * Export:  db → JSON → gzip → AES-GCM encrypt → base64 blob
 * Import:  base64 blob → AES-GCM decrypt → gzip decompress → JSON → db
 *
 * Key derivation: PBKDF2-SHA-256, 310 000 iterations (OWASP 2023 recommendation).
 * A random 16-byte salt is prepended to the ciphertext so each backup is unique.
 * A random 12-byte IV follows the salt.
 *
 * Wire format (bytes):
 *   [0..15]  salt      (16 bytes)
 *   [16..27] iv        (12 bytes)
 *   [28..]   ciphertext
 */

import { db } from './db';

const PBKDF2_ITERATIONS = 310_000;
const SALT_BYTES  = 16;
const IV_BYTES    = 12;

async function deriveKey(password: string, salt: Uint8Array): Promise<CryptoKey> {
  const enc      = new TextEncoder();
  const keyMaterial = await crypto.subtle.importKey(
    'raw', enc.encode(password), 'PBKDF2', false, ['deriveKey']
  );
  return crypto.subtle.deriveKey(
    {
      name: 'PBKDF2',
      salt: salt as unknown as BufferSource,
      iterations: PBKDF2_ITERATIONS,
      hash: 'SHA-256',
    },
    keyMaterial,
    { name: 'AES-GCM', length: 256 },
    false,
    ['encrypt', 'decrypt']
  );
}

/** Serialize all Dexie tables to a plain JSON object. */
async function dumpAll(): Promise<Record<string, unknown[]>> {
  const dump: Record<string, unknown[]> = {};
  for (const table of db.tables) {
    dump[table.name] = await table.toArray();
  }
  return dump;
}

/** Re-populate all Dexie tables from the dump (bulk-put, not clear). */
async function restoreAll(dump: Record<string, unknown[]>): Promise<void> {
  await db.transaction('rw', db.tables, async () => {
    for (const table of db.tables) {
      const rows = dump[table.name];
      if (Array.isArray(rows) && rows.length > 0) {
        await table.bulkPut(rows as Parameters<typeof table.bulkPut>[0]);
      }
    }
  });
}

/**
 * Create an encrypted backup blob.
 *
 * @returns Base64-encoded encrypted backup string.
 */
export async function createBackup(password: string): Promise<string> {
  const dump       = await dumpAll();
  const json       = JSON.stringify(dump);
  const plaintext  = new TextEncoder().encode(json);

  const salt       = crypto.getRandomValues(new Uint8Array(SALT_BYTES));
  const iv         = crypto.getRandomValues(new Uint8Array(IV_BYTES));
  const key        = await deriveKey(password, salt);

  const ciphertext = new Uint8Array(
    await crypto.subtle.encrypt(
      { name: 'AES-GCM', iv: iv as unknown as BufferSource },
      key,
      plaintext as BufferSource,
    )
  );

  // Concat: salt | iv | ciphertext
  const blob = new Uint8Array(SALT_BYTES + IV_BYTES + ciphertext.byteLength);
  blob.set(salt, 0);
  blob.set(iv, SALT_BYTES);
  blob.set(ciphertext, SALT_BYTES + IV_BYTES);

  // Convert to base64
  let binary = '';
  blob.forEach(b => binary += String.fromCharCode(b));
  return btoa(binary);
}

/**
 * Restore from an encrypted backup blob.
 *
 * @throws If the password is wrong (AES-GCM authentication failure) or the
 *         blob is malformed.
 */
export async function restoreBackup(password: string, base64Blob: string): Promise<void> {
  const binary = atob(base64Blob);
  const blob   = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) blob[i] = binary.charCodeAt(i);

  if (blob.length < SALT_BYTES + IV_BYTES + 1) {
    throw new Error('Backup blob is too short — possibly corrupted');
  }

  const salt       = blob.slice(0, SALT_BYTES);
  const iv         = blob.slice(SALT_BYTES, SALT_BYTES + IV_BYTES);
  const ciphertext = blob.slice(SALT_BYTES + IV_BYTES);

  const key       = await deriveKey(password, salt);
  const plaintext = await crypto.subtle.decrypt(
    { name: 'AES-GCM', iv: iv as unknown as BufferSource },
    key,
    ciphertext as unknown as BufferSource,
  );
  const json      = new TextDecoder().decode(plaintext);
  const dump      = JSON.parse(json) as Record<string, unknown[]>;

  await restoreAll(dump);
}

/**
 * Trigger a browser download of an encrypted backup file.
 */
export async function downloadBackup(password: string, filename?: string): Promise<void> {
  const blob64 = await createBackup(password);
  const name   = filename ?? `digidining-backup-${new Date().toISOString().slice(0, 10)}.ddb`;
  const a      = document.createElement('a');
  a.href       = 'data:application/octet-stream;base64,' + blob64;
  a.download   = name;
  a.click();
}

// ── Plan-compatible aliases (implementation_offline.md Step 7) ─────────────

/**
 * Export all Dexie tables as an AES-GCM encrypted Blob.
 * Returns a Blob suitable for download via <a download>.
 */
export async function exportEncryptedBackup(password: string): Promise<Blob> {
  const base64 = await createBackup(password);
  const binary = atob(base64);
  const bytes  = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return new Blob([bytes], { type: 'application/octet-stream' });
}

/**
 * Restore all Dexie tables from an encrypted backup File.
 * @throws If the password is wrong or the file is corrupted.
 */
export async function importEncryptedBackup(file: File, password: string): Promise<void> {
  const arrayBuffer = await file.arrayBuffer();
  const bytes       = new Uint8Array(arrayBuffer);
  let binary        = '';
  bytes.forEach(b => binary += String.fromCharCode(b));
  await restoreBackup(password, btoa(binary));
}
