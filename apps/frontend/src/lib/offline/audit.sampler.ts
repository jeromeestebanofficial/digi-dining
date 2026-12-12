// Audit sampler — periodically uploads a batch of local audit rows to the
// cloud backend for observability (conflict rates, sync latency, cash
// reconciliation tracking).
//
// Design decisions:
//   - Sample only — we never block on this; a failure is silently ignored.
//   - Rate-limited: at most one upload every SAMPLE_INTERVAL_MS.
//   - Cursor: we track the highest `id` we've successfully sent so we never
//     re-send the same rows (stored in Dexie meta under LAST_SAMPLED_AUDIT_ID).
//   - Max batch: 100 rows per upload to keep payloads small.
//   - Only runs when online and authenticated.

import { browser } from '$app/environment';

import { APP_CONFIG } from '$lib/config/app.config';
import { db, getMeta, setMeta } from '$lib/offline/db';
import { getDeviceId } from '$lib/offline/device';

const LAST_SAMPLED_KEY = 'audit_sampler:last_id';
const BATCH_SIZE = 100;
const SAMPLE_INTERVAL_MS = 5 * 60 * 1000; // 5 minutes

let lastSampleAt = 0;
let sampling = false;

/**
 * Attempt to upload a batch of unseen audit rows to `/api/v1/sync/audit`.
 * Safe to call at any time — rate-limited internally, silent on failure.
 */
export async function sampleAuditToBackend(): Promise<void> {
  if (!browser) return;
  if (sampling) return;
  if (Date.now() - lastSampleAt < SAMPLE_INTERVAL_MS) return;
  if (!navigator.onLine) return;

  const token = window.localStorage?.getItem('dd_token');
  if (!token) return;

  sampling = true;
  try {
    await doSample(token);
    lastSampleAt = Date.now();
  } catch {
    // Telemetry failures are non-fatal — swallow.
  } finally {
    sampling = false;
  }
}

async function doSample(token: string): Promise<void> {
  const lastId = await getMeta<number>(LAST_SAMPLED_KEY, 0);
  const branchId = window.localStorage?.getItem('dd_branch_id') ?? '';
  const deviceId = await getDeviceId();

  const rows = await db.audit
    .where('id')
    .above(lastId)
    .limit(BATCH_SIZE)
    .toArray();

  if (rows.length === 0) return;

  const entries = rows.map((row) => ({
    at: row.at,
    action: row.action,
    entity: row.entity,
    entity_uuid: row.entity_uuid,
    detail: row.detail ?? null,
    user_id: row.user_id,
  }));

  const res = await fetch(`${APP_CONFIG.apiBaseUrl}/v1/sync/audit`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`,
      'X-Branch-ID': branchId,
      'X-Device-ID': deviceId,
    },
    body: JSON.stringify({ entries }),
  });

  if (res.ok) {
    const maxId = rows.reduce((m, r) => Math.max(m, r.id ?? 0), 0);
    if (maxId > lastId) {
      await setMeta(LAST_SAMPLED_KEY, maxId);
    }
  }
}

/**
 * Wire the sampler into the engine's periodic drain so it fires automatically.
 * Call once from the app entry after `startEngine()`.
 */
export function startAuditSampler(): void {
  if (!browser) return;
  // Piggyback on the engine's online / visibility triggers by running on
  // the same interval cadence. We use a longer interval to stay cheap.
  setInterval(() => void sampleAuditToBackend().catch(() => undefined), SAMPLE_INTERVAL_MS);
}
