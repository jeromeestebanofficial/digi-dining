// LAN peer client.
//
// Connects to the elected coordinator via WebSocket and provides a `sendOp`
// interface that mirrors the cloud sync engine's contract:
//
//   - Returns a `SendResult` that the engine can consume without knowing whether
//     it's talking to the cloud or a LAN coordinator.
//   - On coordinator disconnect, `connected` drops to `false`; the engine falls
//     back to the outbox (existing behavior).
//
// The client is intentionally stateless with respect to the outbox — it does not
// dequeue or confirm ops itself; that remains the engine's responsibility.

import type { LanDelta, LanMessage, LanOp, LanOpResult, PeerTransport } from './types';

// ── WebSocket implementation of PeerTransport ─────────────────────────────────

export class WebSocketPeerTransport implements PeerTransport {
  private ws: WebSocket | null = null;
  private msgHandler: ((msg: LanMessage) => void) | null = null;
  private disconnectHandler: (() => void) | null = null;

  get connected(): boolean {
    return this.ws?.readyState === WebSocket.OPEN;
  }

  async connect(host: string, port: number): Promise<void> {
    return new Promise((resolve, reject) => {
      const url = `ws://${host}:${port}`;
      const ws = new WebSocket(url);
      this.ws = ws;

      ws.onopen = () => resolve();
      ws.onerror = () => reject(new Error(`[lan/client] WebSocket error connecting to ${url}`));
      ws.onclose = () => {
        this.ws = null;
        this.disconnectHandler?.();
      };
      ws.onmessage = (event) => {
        try {
          const msg = JSON.parse(event.data as string) as LanMessage;
          this.msgHandler?.(msg);
        } catch {
          console.warn('[lan/client] Unparseable WS message');
        }
      };
    });
  }

  async disconnect(): Promise<void> {
    this.ws?.close();
    this.ws = null;
  }

  send(message: LanMessage): void {
    if (this.ws?.readyState === WebSocket.OPEN) {
      this.ws.send(JSON.stringify(message));
    }
  }

  onMessage(handler: (msg: LanMessage) => void): void {
    this.msgHandler = handler;
  }

  onDisconnect(handler: () => void): void {
    this.disconnectHandler = handler;
  }
}

// ── LAN client ────────────────────────────────────────────────────────────────

export type LanSendResult =
  | { kind: 'success'; body: Record<string, unknown> | null }
  | { kind: 'conflict'; errorCode: string; current: Record<string, unknown> | null }
  | { kind: 'transient'; message: string };

/**
 * High-level LAN client. Wraps a `PeerTransport` and exposes a `sendOp`
 * method with the same result contract as the cloud engine's `sendOp`.
 *
 * On receiving deltas from the coordinator, `onDelta` is called so the engine
 * can update the local Dexie cache without waiting for the next pull.
 */
export class LanClient {
  private transport: PeerTransport;
  private pending = new Map<string, (result: LanSendResult) => void>();
  private deltaHandler: ((delta: LanDelta) => void) | null = null;
  private offlineFanoutHandler: ((payload: unknown) => void) | null = null;
  private heartbeatTimer: ReturnType<typeof setInterval> | null = null;

  constructor(transport: PeerTransport) {
    this.transport = transport;

    transport.onMessage((msg) => {
      if (msg.type === 'op_result') {
        this.handleOpResult(msg.payload as LanOpResult);
      } else if (msg.type === 'delta') {
        this.deltaHandler?.(msg.payload as LanDelta);
      } else if (msg.type === 'offline_fanout') {
        this.offlineFanoutHandler?.(msg.payload);
      }
    });

    transport.onDisconnect(() => {
      this.stopHeartbeat();
      // Reject all pending ops so the engine can fall back to the outbox.
      for (const [opId, resolve] of this.pending) {
        resolve({ kind: 'transient', message: 'LAN coordinator disconnected' });
        this.pending.delete(opId);
      }
    });
  }

  get connected(): boolean {
    return this.transport.connected;
  }

  async connect(host: string, port: number): Promise<void> {
    await this.transport.connect(host, port);
    this.startHeartbeat();
  }

  async disconnect(): Promise<void> {
    this.stopHeartbeat();
    await this.transport.disconnect();
  }

  /** Register a handler for entity deltas pushed by the coordinator. */
  onDelta(handler: (delta: LanDelta) => void): void {
    this.deltaHandler = handler;
  }

  /** Register a handler for `offline_fanout` pushed by the coordinator. */
  onOfflineFanout(handler: (payload: unknown) => void): void {
    this.offlineFanoutHandler = handler;
  }

  /** Ask the coordinator to mirror an offline mutation to all LAN peers. */
  sendOfflineFanoutRequest(payload: unknown): void {
    if (this.transport.connected) {
      this.transport.send({ type: 'offline_fanout_request', payload });
    }
  }

  /**
   * Submit an op to the coordinator. Resolves when the coordinator ACKs or
   * times out (5 seconds — fall back to cloud or outbox).
   */
  sendOp(op: LanOp, timeoutMs = 5_000): Promise<LanSendResult> {
    return new Promise((resolve) => {
      if (!this.transport.connected) {
        resolve({ kind: 'transient', message: 'LAN coordinator not connected' });
        return;
      }

      const timer = setTimeout(() => {
        this.pending.delete(op.op_id);
        resolve({ kind: 'transient', message: 'LAN coordinator op timeout' });
      }, timeoutMs);

      this.pending.set(op.op_id, (result) => {
        clearTimeout(timer);
        this.pending.delete(op.op_id);
        resolve(result);
      });

      this.transport.send({ type: 'op', payload: op });
    });
  }

  private handleOpResult(result: LanOpResult): void {
    const resolve = this.pending.get(result.op_id);
    if (!resolve) return;

    if (result.status >= 200 && result.status < 300) {
      resolve({ kind: 'success', body: result.body as Record<string, unknown> | null });
    } else if (result.status === 409) {
      const body = result.body as Record<string, unknown>;
      resolve({
        kind: 'conflict',
        errorCode: String(body?.error_code ?? 'version_conflict'),
        current: body?.current as Record<string, unknown> | null ?? null,
      });
    } else {
      resolve({
        kind: 'transient',
        message: `LAN coordinator returned ${result.status}`,
      });
    }
  }

  private startHeartbeat(): void {
    this.heartbeatTimer = setInterval(() => {
      if (this.transport.connected) {
        this.transport.send({ type: 'heartbeat', payload: { ts: Date.now() } });
      }
    }, 30_000);
  }

  private stopHeartbeat(): void {
    if (this.heartbeatTimer) {
      clearInterval(this.heartbeatTimer);
      this.heartbeatTimer = null;
    }
  }
}
