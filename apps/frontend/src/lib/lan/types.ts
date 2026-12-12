// Shared types for the LAN coordinator / client subsystem (Phase 3).
//
// All message shapes on the wire use this set of types. The coordinator and
// clients exchange messages via WebSocket; the coordinator also persists
// accepted ops in its SQLite mirror (via the native Capacitor plugin).

export interface LanPeer {
  device_id: string;
  branch_id: string;
  tenant_id: string;
  host: string;
  port: number;
  seen_at: number;
}

// ── Wire messages ────────────────────────────────────────────────────────────

export type LanMessageType =
  | 'op'          // peer → coordinator: submit a mutation op
  | 'op_result'   // coordinator → peer: per-op result
  | 'delta'       // coordinator → peers: push an entity delta after an accepted op
  | 'heartbeat'   // peer ↔ coordinator: keep-alive (30s interval)
  | 'election'    // peer → peers: announce candidacy
  | 'elected'     // any → peers: announce elected coordinator
  /** Coordinator → peers: mirror `offlineMutationBus` for cross-device KDS refresh. */
  | 'offline_fanout'
  /** Peer → coordinator: rebroadcast as `offline_fanout` to all LAN clients. */
  | 'offline_fanout_request';

export interface LanMessage<T = unknown> {
  type: LanMessageType;
  payload: T;
}

// ── Op submission (peer → coordinator) ──────────────────────────────────────

export interface LanOp {
  op_id: string;                          // UUID v4, also the idempotency key
  method: 'POST' | 'PATCH' | 'DELETE';
  path: string;                           // e.g. /v1/orders/{uuid}/status
  body: unknown;
  expected_version: number | null;
  branch_id: string;
  tenant_id: string;
  device_id: string;                      // originating device
  enqueued_at: number;                    // ms epoch (client wall clock)
}

// ── Op result (coordinator → peer) ──────────────────────────────────────────

export interface LanOpResult {
  op_id: string;
  status: number;                         // HTTP-like: 200/201/409/422/500
  body: unknown;                          // mirrors the cloud API response shape
  coordinator_seq: number;                // monotonic sequence assigned by coordinator
}

// ── Delta push (coordinator → all peers) ────────────────────────────────────

export interface LanDelta {
  entity: 'order' | 'payment' | 'table_session' | 'kds';
  data: Record<string, unknown>[];        // one or more canonical entity objects
  coordinator_seq: number;
  from_op_id: string;                     // the op that caused this delta
}

// ── Election ─────────────────────────────────────────────────────────────────

export interface ElectionPayload {
  candidate_device_id: string;
  branch_id: string;
  timestamp: number;
}

export interface ElectedPayload {
  coordinator_device_id: string;
  branch_id: string;
  host: string;
  port: number;
  timestamp: number;
}

// ── Transport interface (implemented natively or in tests) ────────────────────

/**
 * Abstract transport used by the coordinator. The native implementation wraps
 * a Java WebSocket server via a Capacitor plugin. Tests use an in-memory stub.
 */
export interface CoordinatorTransport {
  /** Start listening for connections on the given port. */
  listen(port: number): Promise<void>;
  /** Stop the server and disconnect all clients. */
  close(): Promise<void>;
  /** Send a message to a specific connected client. */
  send(deviceId: string, message: LanMessage): void;
  /** Broadcast a message to all connected clients. */
  broadcast(message: LanMessage): void;
  /** Register a handler for incoming messages. */
  onMessage(handler: (deviceId: string, msg: LanMessage) => void): void;
  /** Register a handler for client connect/disconnect. */
  onConnection(handler: (deviceId: string, connected: boolean) => void): void;
}

/**
 * Abstract transport for the peer client side. Implemented as a WebSocket
 * client that connects to the elected coordinator.
 */
export interface PeerTransport {
  connect(host: string, port: number): Promise<void>;
  disconnect(): Promise<void>;
  send(message: LanMessage): void;
  onMessage(handler: (msg: LanMessage) => void): void;
  onDisconnect(handler: () => void): void;
  readonly connected: boolean;
}
