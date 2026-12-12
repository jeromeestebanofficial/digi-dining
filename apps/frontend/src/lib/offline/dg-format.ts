/**
 * .dg file format — encrypted sync-data export / import.
 *
 * Encryption:
 *   Key  = PBKDF2(password="dg:<tenantId>:<branchId>", salt=random 16 B, 100 000 iter, SHA-256 → AES-GCM-256)
 *   Wire = JSON { v:1, salt:base64, iv:base64, data:base64(AES-GCM ciphertext) }
 *
 * Payload (inside the encrypted blob):
 *   { version, tenant_id, branch_id, exported_at, outbox[], audit_samples[], sync_cursors[] }
 *
 * Import rules:
 *   - Decryption failure → hard error (corrupted / wrong branch file).
 *   - tenant_id or branch_id mismatch → hard error (wrong business / branch).
 *   - Additive merge: only rows that don't already exist by natural key are inserted.
 *   - Provenance preserved: original actorId, timestamps, etc. are never rewritten.
 */

import { db, type OutboxOp, type AuditEntry, type SyncMeta } from './db';
import { OFFLINE_ELIGIBLE_PREFIXES } from './interceptor';

/* ── Base-64 helpers ─────────────────────────────────────────────────────── */

function toB64(buf: Uint8Array): string {
  return btoa(Array.from(buf, (b) => String.fromCharCode(b)).join(''));
}

function fromB64(b64: string): Uint8Array {
  return Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
}

/* ── Key derivation ──────────────────────────────────────────────────────── */

async function deriveKey(tenantId: string, branchId: string, salt: Uint8Array): Promise<CryptoKey> {
  const password = new TextEncoder().encode(`dg:${tenantId}:${branchId}`);
  const base = await crypto.subtle.importKey('raw', password, 'PBKDF2', false, ['deriveKey']);
  return crypto.subtle.deriveKey(
    { name: 'PBKDF2', salt: salt as unknown as BufferSource, iterations: 100_000, hash: 'SHA-256' },
    base,
    { name: 'AES-GCM', length: 256 },
    false,
    ['encrypt', 'decrypt'],
  );
}

/* ── Wire format ─────────────────────────────────────────────────────────── */

interface DgWire {
  v: number;
  salt: string;
  iv: string;
  data: string;
}

interface DgPayload {
  version: number;
  tenant_id: string;
  branch_id: string;
  exported_at: string;
  outbox: OutboxOp[];
  audit_samples: AuditEntry[];
  sync_cursors: SyncMeta[];
}

/* ── Export ──────────────────────────────────────────────────────────────── */

export async function exportDg(tenantId: string, branchId: string): Promise<Blob> {
  const [outbox, auditSamples, cursors] = await Promise.all([
    db.outbox.where('branch_id').equals(branchId).toArray(),
    db.audit.orderBy('at').reverse().limit(5_000).toArray(),
    db.meta.where('key').startsWith('cursor:').toArray(),
  ]);

  const payload: DgPayload = {
    version: 1,
    tenant_id: tenantId,
    branch_id: branchId,
    exported_at: new Date().toISOString(),
    outbox,
    audit_samples: auditSamples,
    sync_cursors: cursors,
  };

  const salt = crypto.getRandomValues(new Uint8Array(16));
  const iv   = crypto.getRandomValues(new Uint8Array(12));
  const key  = await deriveKey(tenantId, branchId, salt);
  const plain = new TextEncoder().encode(JSON.stringify(payload));
  const cipher = await crypto.subtle.encrypt(
    { name: 'AES-GCM', iv: iv as unknown as BufferSource },
    key,
    plain as BufferSource,
  );

  const wire: DgWire = {
    v:    1,
    salt: toB64(salt),
    iv:   toB64(iv),
    data: toB64(new Uint8Array(cipher)),
  };

  return new Blob([JSON.stringify(wire)], { type: 'application/octet-stream' });
}

export function triggerDgDownload(blob: Blob, branchId: string): void {
  const ts  = new Date().toISOString().slice(0, 10);
  const url = URL.createObjectURL(blob);
  try {
    const a   = document.createElement('a');
    a.href     = url;
    a.download = `sync-${branchId.slice(0, 8)}-${ts}.dg`;
    a.click();
  } finally {
    setTimeout(() => URL.revokeObjectURL(url), 10_000);
  }
}

/* ── Import validation ───────────────────────────────────────────────────── */

const VALID_ENTITIES = new Set(['order', 'payment', 'table_session', 'kds', 'inventory']);
const VALID_METHODS  = new Set(['POST', 'PATCH', 'PUT', 'DELETE']);
const MAX_BODY_BYTES = 100_000; // 100 KB — reject oversized payloads

function isValidImportOp(op: unknown): op is OutboxOp {
  if (!op || typeof op !== 'object') return false;
  const o = op as Record<string, unknown>;
  if (!VALID_ENTITIES.has(String(o.entity ?? ''))) return false;
  if (!VALID_METHODS.has(String(o.method ?? ''))) return false;
  if (typeof o.path !== 'string') return false;
  const path = (o.path as string).split('?')[0];
  if (!(OFFLINE_ELIGIBLE_PREFIXES as readonly string[]).some((p) => path.startsWith(p))) return false;
  if (o.status !== 'pending') return false;
  if (o.body !== null && o.body !== undefined && JSON.stringify(o.body).length > MAX_BODY_BYTES) return false;
  return true;
}

/* ── Import ──────────────────────────────────────────────────────────────── */

export interface ImportResult {
  outboxImported:  number;
  auditImported:   number;
  cursorImported:  number;
  errors:          string[];
}

export async function importDg(
  file: File,
  tenantId: string,
  branchId: string,
): Promise<ImportResult> {
  const text = await file.text();
  const wire = JSON.parse(text) as DgWire;

  if (wire.v !== 1) throw new Error(`Unsupported .dg version: ${wire.v}`);

  const salt    = fromB64(wire.salt);
  const iv      = fromB64(wire.iv);
  const cipher  = fromB64(wire.data);
  const key     = await deriveKey(tenantId, branchId, salt);

  let plain: string;
  try {
    const dec = await crypto.subtle.decrypt(
      { name: 'AES-GCM', iv: iv as unknown as BufferSource },
      key,
      cipher as unknown as BufferSource,
    );
    plain = new TextDecoder().decode(dec);
  } catch {
    throw new Error('Invalid or corrupted .dg file — decryption failed. Make sure this file belongs to the current branch.');
  }

  const payload = JSON.parse(plain) as DgPayload;

  if (payload.tenant_id !== tenantId || payload.branch_id !== branchId) {
    throw new Error(
      `This file belongs to a different branch or business (tenant: ${payload.tenant_id.slice(0, 8)}…, branch: ${payload.branch_id.slice(0, 8)}…). Import rejected.`,
    );
  }

  const result: ImportResult = { outboxImported: 0, auditImported: 0, cursorImported: 0, errors: [] };

  // Additive merge — outbox by op_id; each op is validated before insertion
  if (Array.isArray(payload.outbox) && payload.outbox.length > 0) {
    const existing = new Set((await db.outbox.toArray()).map((r) => r.op_id));
    const toAdd = payload.outbox
      .filter((op) => op.op_id && !existing.has(op.op_id))
      .map((op) => {
        const { id, ...rest } = op as OutboxOp & { id?: number };
        void id;
        return rest;
      })
      .filter((op) => {
        if (isValidImportOp(op)) return true;
        result.errors.push(`Skipped invalid outbox op: ${JSON.stringify(op).slice(0, 120)}`);
        return false;
      });
    if (toAdd.length > 0) {
      await db.outbox.bulkAdd(toAdd as OutboxOp[]);
      result.outboxImported = toAdd.length;
    }
  }

  // Additive merge — audit by (entity_uuid + action + at) composite
  if (Array.isArray(payload.audit_samples) && payload.audit_samples.length > 0) {
    const existingAudit = await db.audit.toArray();
    const existingKeys = new Set(existingAudit.map((r) => `${r.entity_uuid}|${r.action}|${r.at}`));
    const toAdd = payload.audit_samples
      .filter((r) => !existingKeys.has(`${r.entity_uuid}|${r.action}|${r.at}`))
      .map((row) => {
        const { id, ...rest } = row as AuditEntry & { id?: number };
        void id;
        return rest;
      });
    if (toAdd.length > 0) {
      await db.audit.bulkAdd(toAdd as AuditEntry[]);
      result.auditImported = toAdd.length;
    }
  }

  // Additive merge — cursors (only if newer)
  if (Array.isArray(payload.sync_cursors) && payload.sync_cursors.length > 0) {
    for (const cursor of payload.sync_cursors) {
      const existing = await db.meta.get(cursor.key);
      if (!existing || cursor.updated_at > existing.updated_at) {
        await db.meta.put(cursor);
        result.cursorImported++;
      }
    }
  }

  return result;
}
