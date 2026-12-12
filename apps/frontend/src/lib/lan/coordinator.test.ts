// LAN coordinator semantics — version conflicts, idempotency, delta broadcast.
//
// These run entirely in-process via `InMemoryCoordinatorTransport` so we
// exercise the same logic that runs natively but with deterministic timing.

import { describe, expect, it, vi } from 'vitest';

import {
  InMemoryCoordinatorTransport,
  LanCoordinator,
} from './coordinator';
import type { LanMessage, LanOp, LanOpResult } from './types';

const ENTITY_ID = '00000000-0000-4000-8000-000000000001';

function makeOp(overrides: Partial<LanOp> = {}): LanOp {
  return {
    op_id: `op-${Math.random().toString(36).slice(2, 10)}`,
    method: 'POST',
    path: `/v1/orders`,
    body: { id: ENTITY_ID, name: 'starter' },
    expected_version: null,
    branch_id: 'branch-1',
    tenant_id: 'tenant-1',
    device_id: 'device-A',
    enqueued_at: Date.now(),
    ...overrides,
  };
}

async function newCoord(): Promise<{ coord: LanCoordinator; transport: InMemoryCoordinatorTransport }> {
  const transport = new InMemoryCoordinatorTransport();
  const coord = new LanCoordinator(transport);
  await coord.start(8765);
  return { coord, transport };
}

/* ────────────────────────────────────────────────────────────────────────── */

describe('LanCoordinator: idempotency replay', () => {
  it('returns the cached result on the second submission of the same op_id', async () => {
    const { coord, transport } = await newCoord();
    const peerHandler = vi.fn();
    transport.connectPeer('device-A', peerHandler);

    const op = makeOp();
    transport.deliverFromPeer('device-A', { type: 'op', payload: op });

    // Yield to microtasks so the coordinator handles the op.
    await new Promise<void>((r) => setTimeout(r, 0));
    const firstResult = peerHandler.mock.calls.find((c) => (c[0] as LanMessage).type === 'op_result');
    expect(firstResult).toBeDefined();
    expect(((firstResult![0] as LanMessage).payload as LanOpResult).status).toBe(201);

    // Second submission with the SAME op_id but different body.
    transport.deliverFromPeer('device-A', { type: 'op', payload: { ...op, body: { id: ENTITY_ID, name: 'replaced' } } });
    await new Promise<void>((r) => setTimeout(r, 0));

    // We should now have two op_results — both with the same coordinator_seq.
    const opResults = peerHandler.mock.calls
      .map((c) => c[0] as LanMessage)
      .filter((m) => m.type === 'op_result')
      .map((m) => m.payload as LanOpResult);
    expect(opResults).toHaveLength(2);
    expect(opResults[0].coordinator_seq).toBe(opResults[1].coordinator_seq);

    await coord.stop();
  });
});

describe('LanCoordinator: version conflict (server wins)', () => {
  it('rejects a PATCH whose expected_version is stale and returns the current entity', async () => {
    const { coord, transport } = await newCoord();
    const handler = vi.fn();
    transport.connectPeer('device-A', handler);

    // 1. Create the entity at version 1.
    const createOp = makeOp({ method: 'POST' });
    transport.deliverFromPeer('device-A', { type: 'op', payload: createOp });
    await new Promise<void>((r) => setTimeout(r, 0));

    // 2. Patch with the WRONG expected_version — should 409 with current.
    const stalePatch = makeOp({
      method: 'PATCH',
      path: `/v1/orders/${ENTITY_ID}`,
      body: { id: ENTITY_ID, name: 'updated' },
      expected_version: 99,
    });
    transport.deliverFromPeer('device-A', { type: 'op', payload: stalePatch });
    await new Promise<void>((r) => setTimeout(r, 0));

    const opResults = handler.mock.calls
      .map((c) => c[0] as LanMessage)
      .filter((m) => m.type === 'op_result')
      .map((m) => m.payload as LanOpResult);

    expect(opResults[1].status).toBe(409);
    const body = opResults[1].body as Record<string, unknown>;
    expect(body.error_code).toBe('version_conflict');
    expect((body.current as Record<string, unknown>).id).toBe(ENTITY_ID);

    await coord.stop();
  });
});

describe('LanCoordinator: delta broadcast', () => {
  it('broadcasts a delta to all connected peers after an accepted op', async () => {
    const { coord, transport } = await newCoord();
    const peerA = vi.fn();
    const peerB = vi.fn();
    transport.connectPeer('device-A', peerA);
    transport.connectPeer('device-B', peerB);

    transport.deliverFromPeer('device-A', { type: 'op', payload: makeOp() });
    await new Promise<void>((r) => setTimeout(r, 0));

    const peerADeltas = peerA.mock.calls.map((c) => c[0] as LanMessage).filter((m) => m.type === 'delta');
    const peerBDeltas = peerB.mock.calls.map((c) => c[0] as LanMessage).filter((m) => m.type === 'delta');

    expect(peerADeltas).toHaveLength(1);
    expect(peerBDeltas).toHaveLength(1);

    await coord.stop();
  });
});

describe('LanCoordinator: cloud upstream flush', () => {
  it('removes accepted ops from the in-memory outbox after a successful flush', async () => {
    const { coord, transport } = await newCoord();
    const handler = vi.fn();
    transport.connectPeer('device-A', handler);

    transport.deliverFromPeer('device-A', { type: 'op', payload: makeOp({ op_id: 'op-cloud-1' }) });
    await new Promise<void>((r) => setTimeout(r, 0));

    expect(coord.pendingCloudOps).toBe(1);

    const flushed = await coord.flushToCloud(async (ops) =>
      ops.map((op) => ({ op_id: op.op_id, status: 200, body: { ok: true } })),
    );

    expect(flushed).toBe(1);
    expect(coord.pendingCloudOps).toBe(0);

    await coord.stop();
  });

  it('keeps ops in the outbox when the cloud returns 5xx', async () => {
    const { coord, transport } = await newCoord();
    const handler = vi.fn();
    transport.connectPeer('device-A', handler);

    transport.deliverFromPeer('device-A', { type: 'op', payload: makeOp({ op_id: 'op-cloud-2' }) });
    await new Promise<void>((r) => setTimeout(r, 0));

    expect(coord.pendingCloudOps).toBe(1);

    const flushed = await coord.flushToCloud(async (ops) =>
      ops.map((op) => ({ op_id: op.op_id, status: 503, body: null })),
    );

    expect(flushed).toBe(0);
    expect(coord.pendingCloudOps).toBe(1);

    await coord.stop();
  });
});
