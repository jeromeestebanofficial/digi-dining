// LAN coordinator — runs on the elected device.
//
// Responsibilities:
//   1. Accept mutation ops from connected peers via WebSocket.
//   2. Apply idempotency dedup and optimistic-concurrency version checks against
//      its in-memory mirror (same semantics as the cloud API).
//   3. Broadcast entity deltas to all connected peers after each accepted op.
//   4. Drain its own outbox to the cloud API when internet is restored.
//
// Architecture:
//   - The coordinator maintains a simple in-memory entity store keyed by UUID.
//     A full SQLite mirror via @capacitor-community/sqlite can be wired in later
//     by replacing `EntityStore` with a SQLite-backed implementation.
//   - An abstract `CoordinatorTransport` hides the WebSocket server details
//     (native Capacitor plugin vs. in-process for tests).
//
// Invariants (identical to cloud):
//   - Every accepted op must carry an `op_id` that is unique per (tenant, branch, op_id).
//     Replay returns the cached result.
//   - Every write op that specifies `expected_version` is rejected if the stored
//     version differs (409 + current entity).
//   - The coordinator assigns a monotonic `coordinator_seq` to every accepted op
//     so peers can replay deltas in order after a reconnect.

import type {
  CoordinatorTransport,
  LanDelta,
  LanMessage,
  LanOp,
  LanOpResult,
} from './types';

// ── In-memory entity store ────────────────────────────────────────────────────

interface EntityRow {
  uuid: string;
  version: number;
  data: Record<string, unknown>;
  updated_at: number;
}

class EntityStore {
  private rows = new Map<string, EntityRow>();

  get(uuid: string): EntityRow | undefined {
    return this.rows.get(uuid);
  }

  put(uuid: string, data: Record<string, unknown>, version: number): EntityRow {
    const row: EntityRow = { uuid, version, data: { ...data, version }, updated_at: Date.now() };
    this.rows.set(uuid, row);
    return row;
  }

  allSince(since: number): EntityRow[] {
    return Array.from(this.rows.values()).filter((r) => r.updated_at >= since);
  }
}

// ── Idempotency cache (48h TTL, same semantics as cloud) ─────────────────────

interface IdempotencyEntry {
  result: LanOpResult;
  expires_at: number;
}

class IdempotencyCache {
  private cache = new Map<string, IdempotencyEntry>();

  get(opId: string): LanOpResult | undefined {
    const entry = this.cache.get(opId);
    if (!entry) return undefined;
    if (Date.now() > entry.expires_at) {
      this.cache.delete(opId);
      return undefined;
    }
    return entry.result;
  }

  set(opId: string, result: LanOpResult): void {
    this.cache.set(opId, {
      result,
      expires_at: Date.now() + 48 * 60 * 60 * 1000,
    });
  }

  prune(): void {
    const now = Date.now();
    for (const [key, entry] of this.cache) {
      if (now > entry.expires_at) this.cache.delete(key);
    }
  }
}

// ── Coordinator outbox (queued for cloud sync) ────────────────────────────────

interface CoordinatorOutboxEntry {
  op: LanOp;
  coordinator_seq: number;
  queued_at: number;
}

// ── Main coordinator class ────────────────────────────────────────────────────

export class LanCoordinator {
  private transport: CoordinatorTransport;
  private store = new EntityStore();
  private idem = new IdempotencyCache();
  private outbox: CoordinatorOutboxEntry[] = [];
  private seq = 0;
  private connectedPeers = new Set<string>();
  private pruneTimer: ReturnType<typeof setInterval> | null = null;

  constructor(transport: CoordinatorTransport) {
    this.transport = transport;
  }

  async start(port: number): Promise<void> {
    this.transport.onConnection((deviceId, connected) => {
      if (connected) {
        this.connectedPeers.add(deviceId);
      } else {
        this.connectedPeers.delete(deviceId);
      }
    });

    this.transport.onMessage((deviceId, msg) => {
      void this.handleMessage(deviceId, msg).catch((err) => {
        console.error('[lan/coordinator] handleMessage error', err);
      });
    });

    await this.transport.listen(port);

    // Prune idempotency cache every 10 minutes.
    this.pruneTimer = setInterval(() => this.idem.prune(), 10 * 60 * 1000);
  }

  async stop(): Promise<void> {
    if (this.pruneTimer) {
      clearInterval(this.pruneTimer);
      this.pruneTimer = null;
    }
    await this.transport.close();
  }

  /** Broadcast a lightweight offline mutation hint to every connected LAN peer (e.g. KDS). */
  broadcastOfflineFanout(payload: unknown): void {
    this.transport.broadcast({ type: 'offline_fanout', payload });
  }

  // ── Outbox flushing to cloud ─────────────────────────────────────────────

  /**
   * Flush pending outbox ops to the cloud (called when internet is restored).
   * Returns the number of ops successfully submitted.
   */
  async flushToCloud(
    pushFn: (ops: LanOp[]) => Promise<Array<{ op_id: string; status: number; body: unknown }>>,
  ): Promise<number> {
    if (this.outbox.length === 0) return 0;

    const batch = [...this.outbox];
    const results = await pushFn(batch.map((e) => e.op));

    let flushed = 0;
    for (const result of results) {
      if (result.status >= 200 && result.status < 300) {
        this.outbox = this.outbox.filter((e) => e.op.op_id !== result.op_id);
        flushed++;
      }
      // 409 idempotency replay — the op was already accepted; remove it.
      if (result.status === 409) {
        this.outbox = this.outbox.filter((e) => e.op.op_id !== result.op_id);
        flushed++;
      }
    }

    return flushed;
  }

  /** How many ops are waiting to be flushed to the cloud. */
  get pendingCloudOps(): number {
    return this.outbox.length;
  }

  // ── Message handler ──────────────────────────────────────────────────────

  private async handleMessage(fromDeviceId: string, msg: LanMessage): Promise<void> {
    if (msg.type === 'offline_fanout_request') {
      this.transport.broadcast({ type: 'offline_fanout', payload: msg.payload });
      return;
    }
    if (msg.type === 'op') {
      await this.handleOp(fromDeviceId, msg.payload as LanOp);
    } else if (msg.type === 'heartbeat') {
      this.transport.send(fromDeviceId, { type: 'heartbeat', payload: { ts: Date.now() } });
    }
  }

  private async handleOp(fromDeviceId: string, op: LanOp): Promise<void> {
    // Idempotency dedup.
    const cached = this.idem.get(op.op_id);
    if (cached) {
      this.transport.send(fromDeviceId, { type: 'op_result', payload: cached });
      return;
    }

    const result = this.applyOp(op);
    this.idem.set(op.op_id, result);

    // Send result back to originator.
    this.transport.send(fromDeviceId, { type: 'op_result', payload: result });

    // On success, broadcast the delta to all peers and queue for cloud.
    if (result.status >= 200 && result.status < 300) {
      const entity = result.body as Record<string, unknown>;
      const delta: LanDelta = {
        entity: inferEntity(op.path),
        data: [entity],
        coordinator_seq: result.coordinator_seq,
        from_op_id: op.op_id,
      };
      this.transport.broadcast({ type: 'delta', payload: delta });

      // Queue op for cloud sync.
      this.outbox.push({ op, coordinator_seq: result.coordinator_seq, queued_at: Date.now() });
    }
  }

  // ── Version-checked writes ───────────────────────────────────────────────

  private applyOp(op: LanOp): LanOpResult {
    const coordinatorSeq = ++this.seq;
    const entityId = extractUuid(op.path, op.body);

    if (!entityId) {
      return {
        op_id: op.op_id,
        status: 422,
        body: { error_code: 'missing_entity_uuid', message: 'Cannot identify entity UUID from op.' },
        coordinator_seq: coordinatorSeq,
      };
    }

    if (op.method === 'POST') {
      const existing = this.store.get(entityId);
      if (existing) {
        // Idempotent re-create — return the existing row.
        return { op_id: op.op_id, status: 200, body: existing.data, coordinator_seq: coordinatorSeq };
      }
      const body = (op.body ?? {}) as Record<string, unknown>;
      const row = this.store.put(entityId, { ...body, id: entityId }, 1);
      return { op_id: op.op_id, status: 201, body: row.data, coordinator_seq: coordinatorSeq };
    }

    if (op.method === 'PATCH' || op.method === 'DELETE') {
      const existing = this.store.get(entityId);
      if (!existing) {
        return {
          op_id: op.op_id,
          status: 404,
          body: { error_code: 'entity_not_found', message: `Entity ${entityId} not found.` },
          coordinator_seq: coordinatorSeq,
        };
      }

      // Optimistic concurrency check.
      if (op.expected_version !== null && op.expected_version !== undefined) {
        if (existing.version !== op.expected_version) {
          return {
            op_id: op.op_id,
            status: 409,
            body: {
              error_code: 'version_conflict',
              current: existing.data,
            },
            coordinator_seq: coordinatorSeq,
          };
        }
      }

      if (op.method === 'DELETE') {
        this.store.put(entityId, { ...existing.data, deleted: true }, existing.version + 1);
        return { op_id: op.op_id, status: 200, body: { deleted: true }, coordinator_seq: coordinatorSeq };
      }

      const body = (op.body ?? {}) as Record<string, unknown>;
      const row = this.store.put(entityId, { ...existing.data, ...body }, existing.version + 1);
      return { op_id: op.op_id, status: 200, body: row.data, coordinator_seq: coordinatorSeq };
    }

    return {
      op_id: op.op_id,
      status: 405,
      body: { error_code: 'method_not_allowed' },
      coordinator_seq: coordinatorSeq,
    };
  }
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function inferEntity(path: string): LanDelta['entity'] {
  if (path.includes('/payments')) return 'payment';
  if (path.includes('/table')) return 'table_session';
  if (path.includes('/kds')) return 'kds';
  return 'order';
}

function extractUuid(path: string, body: unknown): string | null {
  const pathMatch = path.match(/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i);
  if (pathMatch) return pathMatch[1];
  if (body && typeof body === 'object') {
    const b = body as Record<string, unknown>;
    const id = b['id'] ?? b['uuid'] ?? b['order_uuid'] ?? null;
    if (typeof id === 'string') return id;
  }
  return null;
}

// ── WebSocket transport implementation ────────────────────────────────────────

/**
 * Browser-side WebSocket transport for the coordinator.
 * Wraps a native Capacitor plugin that starts a WebSocket server.
 *
 * The native plugin interface is:
 *   - `NativeWsServer.start({ port })` → void
 *   - `NativeWsServer.stop()` → void
 *   - `NativeWsServer.send({ clientId, data })` → void
 *   - listeners: `onClientConnect`, `onClientMessage`, `onClientDisconnect`
 *
 * This is a stub until the native plugin is available; tests use InMemoryTransport.
 */
export class NativeCoordinatorTransport implements CoordinatorTransport {
  private msgHandler: ((deviceId: string, msg: LanMessage) => void) | null = null;
  private connHandler: ((deviceId: string, connected: boolean) => void) | null = null;
  private plugin: unknown = null;

  async listen(port: number): Promise<void> {
    try {
      const mod = await import('@capacitor-community/http-server' as string);
      this.plugin = (mod as { WsServer: unknown }).WsServer;
      // Native plugin setup would go here.
      void port;
    } catch {
      console.warn('[lan/coordinator] Native WS server plugin not available — coordinator cannot accept peers.');
    }
  }

  async close(): Promise<void> { /* native teardown */ }

  send(deviceId: string, message: LanMessage): void {
    void deviceId;
    void message;
    // Native send via plugin.
  }

  broadcast(message: LanMessage): void {
    void message;
    // Native broadcast via plugin.
  }

  onMessage(handler: (deviceId: string, msg: LanMessage) => void): void {
    this.msgHandler = handler;
  }

  onConnection(handler: (deviceId: string, connected: boolean) => void): void {
    this.connHandler = handler;
  }
}

/**
 * In-memory transport for unit tests and single-device integration runs.
 * Pairs a coordinator with one or more `InMemoryPeerTransport` instances.
 */
export class InMemoryCoordinatorTransport implements CoordinatorTransport {
  private msgHandler: ((deviceId: string, msg: LanMessage) => void) | null = null;
  private connHandler: ((deviceId: string, connected: boolean) => void) | null = null;
  readonly peers = new Map<string, { onMessage: (msg: LanMessage) => void }>();

  async listen(_port: number): Promise<void> {}
  async close(): Promise<void> {}

  connectPeer(deviceId: string, onMessage: (msg: LanMessage) => void): void {
    this.peers.set(deviceId, { onMessage });
    this.connHandler?.(deviceId, true);
  }

  disconnectPeer(deviceId: string): void {
    this.peers.delete(deviceId);
    this.connHandler?.(deviceId, false);
  }

  /** Called by a peer to submit a message to the coordinator. */
  deliverFromPeer(deviceId: string, msg: LanMessage): void {
    this.msgHandler?.(deviceId, msg);
  }

  send(deviceId: string, message: LanMessage): void {
    this.peers.get(deviceId)?.onMessage(message);
  }

  broadcast(message: LanMessage): void {
    for (const peer of this.peers.values()) peer.onMessage(message);
  }

  onMessage(handler: (deviceId: string, msg: LanMessage) => void): void {
    this.msgHandler = handler;
  }

  onConnection(handler: (deviceId: string, connected: boolean) => void): void {
    this.connHandler = handler;
  }
}
