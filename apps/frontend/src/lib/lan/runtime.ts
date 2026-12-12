// LAN runtime orchestrator (Phase 3).
//
// `startLanRuntime()` is the single entry point that:
//
//   1. Advertises this device on `_digidining._tcp.local.` and watches peers.
//   2. Runs the election (lowest device_id wins).
//   3. If self wins  → starts `LanCoordinator` on the chosen port.
//   4. If peer wins  → starts `LanClient` against the coordinator's WS endpoint
//      and registers it with the engine via `setLanClient()` so the transport
//      selector can use it as the cloud-failure fallback.
//   5. Periodically (whenever online + this device is coordinator) drains the
//      coordinator's outbox upstream to the cloud's `/v1/sync/push`.
//   6. Hooks coordinator deltas into the local Dexie cache so peers see other
//      peers' writes immediately, even before the cloud confirms.
//
// Lifecycle:
//   - The runtime is OFF by default. Operators must opt in via Settings.
//     This honours the plan's "LAN gated behind stable Phase 1+2" rule.
//   - `stopLanRuntime()` cleanly tears everything down (advertise, watch,
//     coordinator/client transports).
//
// Design constraints honoured:
//   - **No reach into the cloud auth model** — we reuse the existing engine's
//     bearer token for the coordinator's own outbox flush so server-side
//     idempotency + permissions remain enforced.
//   - **Identical op shape on the wire** — the LAN client only reformats
//     OutboxOp → LanOp; the coordinator → cloud flush goes through
//     `/v1/sync/push` which already accepts the same shape.

import { browser } from '$app/environment';

import { APP_CONFIG } from '$lib/config/app.config';
import { LanClient, WebSocketPeerTransport } from '$lib/lan/client';
import {
  LanCoordinator,
  NativeCoordinatorTransport,
} from '$lib/lan/coordinator';
import {
  LAN_PORT,
  advertise,
  electCoordinator,
  unadvertise,
  watchPeers,
} from '$lib/lan/discovery';
import type { LanDelta, LanOp, LanPeer } from '$lib/lan/types';
import {
  registerLanOfflineMutationPublisher,
} from '$lib/lan/offline-mutation-bridge';
import { notifyOfflineMutationFromLan, type OfflineMutationKind } from '$lib/offline/mutation-bus';
import { auditInTx } from '$lib/offline/audit';
import { db } from '$lib/offline/db';
import { upsertCachedOrder } from '$lib/offline/repositories/orders.repo';
import { upsertCachedPayment } from '$lib/offline/repositories/payments.repo';
import { upsertCachedSession } from '$lib/offline/repositories/table_sessions.repo';
import { setLanClient } from '$lib/offline/sync/transport';

interface LanRuntimeOptions {
  device_id: string;
  branch_id: string;
  tenant_id: string;
  port?: number;
}

interface LanRuntimeState {
  options: LanRuntimeOptions;
  stopWatch: (() => void) | null;
  coordinator: LanCoordinator | null;
  client: LanClient | null;
  flushTimer: ReturnType<typeof setInterval> | null;
  currentCoordinatorId: string | null;
  shuttingDown: boolean;
}

let state: LanRuntimeState | null = null;

/** Start the LAN runtime. Idempotent. Safe to call from a settings toggle. */
export async function startLanRuntime(opts: LanRuntimeOptions): Promise<void> {
  if (!browser || state) return;

  state = {
    options: { port: LAN_PORT, ...opts },
    stopWatch: null,
    coordinator: null,
    client: null,
    flushTimer: null,
    currentCoordinatorId: null,
    shuttingDown: false,
  };

  await advertise(opts.device_id, opts.branch_id, opts.tenant_id).catch((err) => {
    console.warn('[lan/runtime] advertise failed', err);
  });

  state.stopWatch = await watchPeers(opts.device_id, (peers) => {
    void onPeersUpdated(peers).catch((err) => {
      console.warn('[lan/runtime] onPeersUpdated error', err);
    });
  });

  // Even with zero peers visible, run the election once so a single-device
  // LAN (lab/dev) elects itself and starts the coordinator path.
  await onPeersUpdated([]);
}

/** Tear down the runtime. */
export async function stopLanRuntime(): Promise<void> {
  if (!state) return;
  state.shuttingDown = true;

  if (state.flushTimer) {
    clearInterval(state.flushTimer);
    state.flushTimer = null;
  }

  registerLanOfflineMutationPublisher(null);

  if (state.client) {
    await state.client.disconnect().catch(() => undefined);
    state.client = null;
    setLanClient(null);
  }

  if (state.coordinator) {
    await state.coordinator.stop().catch(() => undefined);
    state.coordinator = null;
  }

  if (state.stopWatch) {
    state.stopWatch();
    state.stopWatch = null;
  }

  await unadvertise(state.options.device_id).catch(() => undefined);

  state = null;
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Election + role transitions                                                */
/* ────────────────────────────────────────────────────────────────────────── */

async function onPeersUpdated(peers: LanPeer[]): Promise<void> {
  if (!state || state.shuttingDown) return;
  const { device_id } = state.options;

  const elected = electCoordinator(peers, device_id);
  if (elected === state.currentCoordinatorId) return;
  state.currentCoordinatorId = elected;

  // Tear down any existing role.
  if (state.client) {
    await state.client.disconnect().catch(() => undefined);
    state.client = null;
    setLanClient(null);
  }
  if (state.coordinator) {
    await state.coordinator.stop().catch(() => undefined);
    state.coordinator = null;
  }
  if (state.flushTimer) {
    clearInterval(state.flushTimer);
    state.flushTimer = null;
  }

  registerLanOfflineMutationPublisher(null);

  if (elected === device_id) {
    await becomeCoordinator();
  } else {
    const peer = peers.find((p) => p.device_id === elected);
    if (peer) await becomeClient(peer);
  }
}

async function becomeCoordinator(): Promise<void> {
  if (!state) return;
  const transport = new NativeCoordinatorTransport();
  const coord = new LanCoordinator(transport);
  await coord.start(state.options.port ?? LAN_PORT);
  state.coordinator = coord;

  await auditInTx({
    user_id: null,
    action: 'lan.coordinator.elected',
    entity: 'device',
    entity_uuid: state.options.device_id,
    detail: { port: state.options.port ?? LAN_PORT },
  });

  // Periodic upstream flush — only when online. We piggyback on the same
  // 60-s cadence as the engine's safety-net interval. The coordinator's
  // own outbox is in-memory so flushing is cheap.
  state.flushTimer = setInterval(() => {
    void flushCoordinatorUpstream().catch((err) => {
      console.debug('[lan/runtime] coordinator upstream flush failed', err);
    });
  }, 60_000);

  registerLanOfflineMutationPublisher((evt) => {
    if (!state?.coordinator) return;
    const slim = {
      kind: evt.kind,
      entity_uuid: evt.entity_uuid,
      branch_id: evt.branch_id,
      table_id: evt.table_id ?? null,
      status: evt.status ?? null,
    };
    state.coordinator.broadcastOfflineFanout(slim);
  });
}

async function becomeClient(coordinatorPeer: LanPeer): Promise<void> {
  if (!state) return;
  const transport = new WebSocketPeerTransport();
  const client = new LanClient(transport);

  client.onDelta((delta) => {
    void applyDeltaLocally(delta).catch((err) => {
      console.debug('[lan/runtime] applyDeltaLocally failed', err);
    });
  });

  try {
    await client.connect(coordinatorPeer.host, coordinatorPeer.port);
  } catch (err) {
    console.warn('[lan/runtime] failed to connect to coordinator', coordinatorPeer, err);
    return;
  }

  state.client = client;
  setLanClient(client);

  registerLanOfflineMutationPublisher((evt) => {
    if (!state?.client) return;
    const slim = {
      kind: evt.kind,
      entity_uuid: evt.entity_uuid,
      branch_id: evt.branch_id,
      table_id: evt.table_id ?? null,
      status: evt.status ?? null,
    };
    state.client.sendOfflineFanoutRequest(slim);
  });

  client.onOfflineFanout((payload) => {
    if (!payload || typeof payload !== 'object') return;
    const p = payload as Record<string, unknown>;
    const kind = p.kind;
    const entity_uuid = p.entity_uuid;
    const branch_id = p.branch_id;
    if (
      typeof kind !== 'string' ||
      typeof entity_uuid !== 'string' ||
      typeof branch_id !== 'string'
    ) {
      return;
    }
    notifyOfflineMutationFromLan({
      kind: kind as OfflineMutationKind,
      entity_uuid,
      branch_id,
      table_id: (p.table_id as string | null | undefined) ?? null,
      status: (p.status as string | null | undefined) ?? null,
    });
  });

  await auditInTx({
    user_id: null,
    action: 'lan.coordinator.connected',
    entity: 'device',
    entity_uuid: coordinatorPeer.device_id,
    detail: { host: coordinatorPeer.host, port: coordinatorPeer.port },
  });
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Coordinator → cloud flush                                                  */
/* ────────────────────────────────────────────────────────────────────────── */

async function flushCoordinatorUpstream(): Promise<void> {
  if (!state || !state.coordinator) return;
  if (typeof navigator !== 'undefined' && !navigator.onLine) return;

  const flushed = await state.coordinator.flushToCloud(async (ops) => {
    return cloudPushBatch(ops);
  });

  if (flushed > 0) {
    await auditInTx({
      user_id: null,
      action: 'lan.coordinator.upstream_flushed',
      entity: 'device',
      entity_uuid: state.options.device_id,
      detail: { count: flushed },
    });
  }
}

async function cloudPushBatch(ops: LanOp[]): Promise<Array<{ op_id: string; status: number; body: unknown }>> {
  const token = typeof window !== 'undefined' ? window.localStorage?.getItem('dd_token') : null;
  const branchId = state?.options.branch_id ?? '';

  const payload = {
    ops: ops.map((op) => ({
      op_id: op.op_id,
      method: op.method,
      path: op.path,
      body: op.body ?? null,
      expected_version: op.expected_version,
    })),
  };

  const res = await fetch(`${APP_CONFIG.apiBaseUrl}/v1/sync/push`, {
    method: 'POST',
    headers: {
      'Accept': 'application/json',
      'Content-Type': 'application/json',
      'X-Branch-ID': branchId,
      ...(token ? { 'Authorization': `Bearer ${token}` } : {}),
    },
    body: JSON.stringify(payload),
  });

  if (!res.ok) {
    // Treat as transient — the coordinator's outbox keeps the ops queued.
    return ops.map((op) => ({ op_id: op.op_id, status: res.status, body: null }));
  }

  const json = (await res.json().catch(() => null)) as { results?: Array<{ op_id: string; status: number; body: unknown }> } | null;
  return json?.results ?? [];
}

/* ────────────────────────────────────────────────────────────────────────── */
/* Delta application — peers receiving coordinator broadcasts                 */
/* ────────────────────────────────────────────────────────────────────────── */

async function applyDeltaLocally(delta: LanDelta): Promise<void> {
  if (!Array.isArray(delta.data)) return;

  await db.transaction('rw', [db.orders, db.payments, db.table_sessions, db.audit], async () => {
    for (const row of delta.data) {
      if (!row || typeof row !== 'object') continue;
      const obj = row as Record<string, unknown>;
      switch (delta.entity) {
        case 'order':
        case 'kds':
          if ('id' in obj && 'branch_id' in obj) {
            await upsertCachedOrder(obj as Record<string, unknown> & { id: string; branch_id: string });
          }
          break;
        case 'payment':
          if ('id' in obj && 'order_id' in obj) {
            await upsertCachedPayment(obj as Record<string, unknown> & { id: string; order_id: string });
          }
          break;
        case 'table_session':
          if ('id' in obj && 'branch_id' in obj) {
            await upsertCachedSession(obj as Record<string, unknown> & { id: string; branch_id: string });
          }
          break;
      }
    }

    await auditInTx({
      user_id: null,
      action: 'lan.delta.applied',
      entity: delta.entity,
      entity_uuid: String(delta.from_op_id),
      detail: { coordinator_seq: delta.coordinator_seq, count: delta.data.length },
    });
  });
}
