// Transport selection for outbox ops (Phase 3).
//
// The drainer asks `pickTransport()` once per attempt; the returned sender is a
// pure function with the same `SendResult` contract as the original cloud-only
// path. Precedence (per plan §6.3):
//
//   1. Cloud (`fetch ${apiBaseUrl}${op.path}`) when navigator.onLine.
//   2. If cloud throws / 5xx AND a LAN coordinator is present, retry over LAN.
//   3. Neither path available → 'transient', op stays in outbox.
//
// The op shape on the wire is **identical** for cloud and LAN — only the
// transport changes. This is what makes idempotency + version pay off: a peer
// can submit the same op to either side, and both will produce the same
// result (or both will dedup the same way) keyed by `op_id`.
//
// LAN client registration:
//   The LAN runtime calls `setLanClient(client)` whenever the elected
//   coordinator changes. The engine consults that handle via `getLanClient()`
//   so we never import the LAN module from the engine (avoids circular deps
//   and keeps the engine pure for browser-only builds where LAN is absent).

import type { LanClient } from '$lib/lan/client';
import type { LanOp } from '$lib/lan/types';
import type { OutboxOp } from '$lib/offline/db';

import { APP_CONFIG } from '$lib/config/app.config';

/* ────────────────────────────────────────────────────────────────────────── */
/* Result contract — same shape used by the engine                            */
/* ────────────────────────────────────────────────────────────────────────── */

export type SendResult =
  | { kind: 'success'; body: Record<string, unknown> | null }
  | { kind: 'conflict'; errorCode: string; current: Record<string, unknown> | null }
  | { kind: 'transient'; message: string; retryAfterMs?: number }
  /**
   * Terminal client-side error the user cannot fix by retrying — validation
   * failure, forbidden, wrong method, etc. The engine dead-letters the op
   * WITHOUT overwriting the optimistic local cache, so the user can inspect
   * via the audit drawer and the data on-device is preserved for reporting.
   */
  | { kind: 'fatal'; errorCode: string; httpStatus: number; message: string };

/* ────────────────────────────────────────────────────────────────────────── */
/* LAN client handle (set by lib/lan/runtime.ts)                              */
/* ────────────────────────────────────────────────────────────────────────── */

let lanClient: LanClient | null = null;

/** Register the active LAN client (or `null` to clear). */
export function setLanClient(client: LanClient | null): void {
  lanClient = client;
}

/** Read the current LAN client handle — null when no LAN is wired. */
export function getLanClient(): LanClient | null {
  return lanClient;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Cloud sender                                                               */
/* ────────────────────────────────────────────────────────────────────────── */

async function sendOverCloud(op: OutboxOp): Promise<SendResult> {
  const url = `${APP_CONFIG.apiBaseUrl}${op.path}`;
  const headers: Record<string, string> = {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': op.op_id,
    'X-Branch-ID': op.branch_id,
  };
  if (op.expected_version !== null && op.expected_version !== undefined) {
    headers['If-Match'] = String(op.expected_version);
  }
  if (typeof window !== 'undefined') {
    const token = window.localStorage?.getItem('dd_token');
    if (token) headers['Authorization'] = `Bearer ${token}`;
  }

  let res: Response;
  try {
    res = await fetch(url, {
      method: op.method,
      headers,
      body: ['POST', 'PATCH', 'PUT', 'DELETE'].includes(op.method)
        ? JSON.stringify(op.body ?? {})
        : undefined,
    });
  } catch (err) {
    return { kind: 'transient', message: err instanceof Error ? err.message : String(err) };
  }

  const json = await safeJson(res);

  if (res.status === 409) {
    // Server-wins version conflict — `current` carries the canonical entity
    // so the client can rebase. Only 409 ever returns `current`.
    const errorCode = String((json && (json as Record<string, unknown>).error_code) ?? 'version_conflict');
    const current = (json as Record<string, unknown>)?.current as Record<string, unknown> | null ?? null;
    return { kind: 'conflict', errorCode, current };
  }

  if (res.status === 404) {
    return resultForHttp404(op.path, json);
  }

  if (res.status === 429) {
    // Rate-limited by the server. Back off and retry — never dead-letter.
    // Parse Retry-After (integer seconds per RFC 7231) and cap at 30 minutes
    // so a single bad header cannot stall the outbox for an unreasonable time.
    const retryAfter = res.headers.get('Retry-After');
    const parsed = retryAfter ? parseInt(retryAfter, 10) : NaN;
    const MAX_RETRY_AFTER_MS = 30 * 60_000;
    const retryAfterMs = Number.isFinite(parsed) && parsed > 0
      ? Math.min(parsed * 1_000, MAX_RETRY_AFTER_MS)
      : 0;
    return { kind: 'transient', message: `HTTP 429 rate-limited${retryAfterMs ? ` (retry after ${retryAfterMs}ms)` : ''}`, retryAfterMs };
  }

  if (res.status === 503) {
    const retryAfter = res.headers.get('Retry-After');
    const parsed = retryAfter ? parseInt(retryAfter, 10) : NaN;
    const MAX_RETRY_AFTER_MS = 30 * 60_000;
    const retryAfterMs = Number.isFinite(parsed) && parsed > 0
      ? Math.min(parsed * 1_000, MAX_RETRY_AFTER_MS)
      : 0;
    return { kind: 'transient', message: `HTTP 503 unavailable${retryAfterMs ? ` (retry after ${retryAfterMs}ms)` : ''}`, retryAfterMs };
  }

  if (res.status === 401) {
    // Auth expired — unrecoverable by automatic retry. Dead-letter so the user
    // can reauthenticate and resubmit from the audit drawer. Preserves the
    // optimistic local cache so nothing is lost.
    const message = String((json as Record<string, unknown>)?.message ?? 'Unauthorized');
    return { kind: 'fatal', errorCode: 'unauthorized', httpStatus: 401, message };
  }

  if (res.status >= 400 && res.status < 500) {
    const errorCode = String((json as Record<string, unknown>)?.error_code ?? `http_${res.status}`);
    const message = String((json as Record<string, unknown>)?.message ?? `HTTP ${res.status}`);
    return { kind: 'fatal', errorCode, httpStatus: res.status, message };
  }

  if (res.status >= 500 || res.status === 0) {
    return { kind: 'transient', message: `HTTP ${res.status}` };
  }

  return { kind: 'success', body: (json as Record<string, unknown>) ?? null };
}

/* ────────────────────────────────────────────────────────────────────────── */
/* LAN sender                                                                 */
/* ────────────────────────────────────────────────────────────────────────── */

async function sendOverLan(op: OutboxOp): Promise<SendResult> {
  if (!lanClient || !lanClient.connected) {
    return { kind: 'transient', message: 'LAN coordinator not connected' };
  }

  const lanOp: LanOp = {
    op_id: op.op_id,
    // LAN coordinator semantics match the cloud's: PUT is rare in our API and
    // the LAN coordinator only models POST/PATCH/DELETE — coerce PUT to PATCH
    // since both are idempotent updates from the device's perspective.
    method: op.method === 'PUT' ? 'PATCH' : op.method,
    path: op.path,
    body: op.body ?? {},
    expected_version: op.expected_version ?? null,
    branch_id: op.branch_id,
    tenant_id: op.tenant_id,
    device_id: '',          // informational only on the wire — coordinator scopes by branch
    enqueued_at: op.created_at,
  };

  const result = await lanClient.sendOp(lanOp);

  if (result.kind === 'success') {
    return { kind: 'success', body: result.body };
  }
  if (result.kind === 'conflict') {
    return { kind: 'conflict', errorCode: result.errorCode, current: result.current };
  }
  // LAN coordinator doesn't emit 'fatal' today — propagate as transient; if the
  // cloud side also says transient, the engine's backoff will dead-letter it.
  return { kind: 'transient', message: result.message };
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Public entry — used by engine.sendOp                                       */
/* ────────────────────────────────────────────────────────────────────────── */

/**
 * Send an outbox op using the highest-precedence transport.
 *
 * Precedence:
 *   - online + cloud reachable → cloud
 *   - cloud transient (network throw or 5xx) AND LAN client connected → LAN
 *   - offline AND LAN client connected → LAN
 *   - otherwise → transient (op stays in outbox until next attempt)
 */
export async function sendOpViaTransport(op: OutboxOp): Promise<SendResult> {
  const online = typeof navigator === 'undefined' ? true : navigator.onLine;
  const lanReady = !!lanClient && lanClient.connected;

  // Offline path: LAN-first if available; otherwise transient.
  if (!online) {
    if (lanReady) return sendOverLan(op);
    return { kind: 'transient', message: 'offline and no LAN coordinator' };
  }

  // Online path: cloud first.
  const cloudResult = await sendOverCloud(op);

  // Only fall back to LAN for transient failures. Conflicts and successes are
  // authoritative — server (cloud) wins by design.
  if (cloudResult.kind === 'transient' && lanReady) {
    const lanResult = await sendOverLan(op);
    // If LAN also returns transient, propagate the cloud message (more useful
    // for diagnostics — "HTTP 503" beats "LAN coordinator not connected").
    if (lanResult.kind === 'transient') return cloudResult;
    return lanResult;
  }

  return cloudResult;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Helpers                                                                    */
/* ────────────────────────────────────────────────────────────────────────── */

async function safeJson(res: Response): Promise<unknown> {
  try {
    return await res.json();
  } catch {
    return null;
  }
}

/** True when the outbox path targets `/v1/payments/*` (cash, intents, etc.). */
export function isPaymentsOutboxPath(path: string): boolean {
  return path.includes('/v1/payments/');
}

/**
 * 404 handling: payment endpoints that 404 almost always mean the order (or
 * payment) does not exist on the server — retrying 12× is noisy. Non-payment
 * 404s stay transient so ops that legitimately run before a parent lands
 * (e.g. nested resources) can recover via causal ordering + backoff.
 */
export function resultForHttp404(path: string, json: unknown): SendResult {
  if (isPaymentsOutboxPath(path)) {
    const rec = json && typeof json === 'object' ? (json as Record<string, unknown>) : null;
    const message = String(rec?.message ?? 'Not found');
    const errorCode = String(rec?.error_code ?? 'not_found');
    return { kind: 'fatal', errorCode, httpStatus: 404, message };
  }
  return { kind: 'transient', message: 'HTTP 404' };
}
