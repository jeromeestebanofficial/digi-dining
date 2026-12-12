// LAN peer discovery via mDNS (Capacitor Zeroconf) and election logic.
//
// ## mDNS service
//   - Service type : `_digidining._tcp.`
//   - Domain       : `local.`
//   - TXT record   : device_id, branch_id, tenant_id
//   - Port         : 8765 (configurable via LAN_PORT)
//
// ## Coordinator election
//   Deterministic: sort all visible device_ids (including self) lexicographically;
//   the lowest string wins. On heartbeat loss (>10 s), peers drop the coordinator
//   from the candidate set and re-elect.
//
//   This is intentionally simple — correctness under split-brain is guaranteed by
//   the cloud's version+idempotency semantics, not by the election protocol.
//
// ## Browser fallback
//   Zeroconf requires a native Capacitor context. In the browser PWA the
//   coordinator host can be manually configured via Settings → "LAN coordinator
//   host" (stored in @capacitor/preferences as `lan_coordinator_host`).

import { Capacitor } from '@capacitor/core';
import { Preferences } from '@capacitor/preferences';

import type { LanPeer } from './types';

export const LAN_PORT = 8765;
const MDNS_TYPE = '_digidining._tcp.';
const MDNS_DOMAIN = 'local.';

// ── Zeroconf plugin types (lazy-imported — unavailable in browser builds) ────

interface ZeroconfService {
  name: string;
  hostname: string;
  port: number;
  ipv4Addresses?: string[];
  ipv6Addresses?: string[];
  txtRecord?: Record<string, string>;
}

interface ZeroconfResult {
  action: 'added' | 'removed' | 'resolved';
  service: ZeroconfService;
}

interface ZeroconfPlugin {
  register(opts: { type: string; domain: string; name: string; port: number; props?: Record<string, string> }): Promise<void>;
  unregister(opts: { type: string; domain: string; name: string }): Promise<void>;
  watch(opts: { type: string; domain: string }): Promise<void>;
  unwatch(opts: { type: string; domain: string }): Promise<void>;
  addListener(event: 'update', handler: (result: ZeroconfResult) => void): { remove(): void };
  close(): Promise<void>;
}

// ── Module state ─────────────────────────────────────────────────────────────

const activePeers = new Map<string, LanPeer>();
let coordinatorDeviceId: string | null = null;
let zeroconfInstance: ZeroconfPlugin | null = null;

// ── Plugin access ─────────────────────────────────────────────────────────────

async function getZeroconf(): Promise<ZeroconfPlugin | null> {
  if (!Capacitor.isNativePlatform()) return null;
  if (zeroconfInstance) return zeroconfInstance;
  try {
    const mod = await import('@capacitor-community/zeroconf' as string);
    zeroconfInstance = (mod as { Zeroconf: ZeroconfPlugin }).Zeroconf;
    return zeroconfInstance;
  } catch {
    console.warn('[lan/discovery] @capacitor-community/zeroconf not available');
    return null;
  }
}

// ── Advertising ───────────────────────────────────────────────────────────────

/**
 * Broadcast this device as a DigiDining peer on the local network.
 * No-op in browser context.
 */
export async function advertise(deviceId: string, branchId: string, tenantId: string): Promise<void> {
  const zc = await getZeroconf();
  if (!zc) return;
  await zc.register({
    type: MDNS_TYPE,
    domain: MDNS_DOMAIN,
    name: mdnsName(deviceId),
    port: LAN_PORT,
    props: { device_id: deviceId, branch_id: branchId, tenant_id: tenantId },
  });
}

/**
 * Stop advertising this device.
 */
export async function unadvertise(deviceId: string): Promise<void> {
  const zc = await getZeroconf();
  if (!zc) return;
  await zc.unregister({ type: MDNS_TYPE, domain: MDNS_DOMAIN, name: mdnsName(deviceId) }).catch(() => undefined);
}

// ── Discovery ─────────────────────────────────────────────────────────────────

/**
 * Start watching for DigiDining peers on the LAN.
 * Returns a cleanup function to stop watching.
 *
 * `onPeerUpdate` fires whenever the peer set changes; the array is sorted by
 * device_id so callers get a stable order.
 *
 * In browser context, reads a manually-configured coordinator from Preferences
 * (key `lan_coordinator_host`, value `"host:port"`) and calls `onPeerUpdate`
 * once with that single peer.
 */
export async function watchPeers(
  localDeviceId: string,
  onPeerUpdate: (peers: LanPeer[]) => void,
): Promise<() => void> {
  const zc = await getZeroconf();

  if (!zc) {
    return browserFallback(onPeerUpdate);
  }

  const listener = zc.addListener('update', (result) => {
    const { action, service } = result;
    const txt = service.txtRecord ?? {};
    const peerId = txt.device_id;

    if (!peerId || peerId === localDeviceId) return; // ignore self

    const host = service.ipv4Addresses?.[0] ?? service.hostname;

    if (action === 'removed') {
      activePeers.delete(peerId);
    } else if (action === 'resolved') {
      activePeers.set(peerId, {
        device_id: peerId,
        branch_id: txt.branch_id ?? '',
        tenant_id: txt.tenant_id ?? '',
        host,
        port: service.port,
        seen_at: Date.now(),
      });
    }

    const sorted = Array.from(activePeers.values()).sort((a, b) => a.device_id.localeCompare(b.device_id));
    onPeerUpdate(sorted);
    electCoordinator(sorted, localDeviceId);
  });

  await zc.watch({ type: MDNS_TYPE, domain: MDNS_DOMAIN });

  return async () => {
    listener.remove();
    await zc.unwatch({ type: MDNS_TYPE, domain: MDNS_DOMAIN }).catch(() => undefined);
  };
}

async function browserFallback(onPeerUpdate: (peers: LanPeer[]) => void): Promise<() => void> {
  const stored = await Preferences.get({ key: 'lan_coordinator_host' });
  if (stored.value) {
    const [host, portStr] = stored.value.split(':');
    onPeerUpdate([
      {
        device_id: 'manual',
        branch_id: '',
        tenant_id: '',
        host: host ?? '',
        port: portStr ? parseInt(portStr, 10) : LAN_PORT,
        seen_at: Date.now(),
      },
    ]);
  }
  return () => undefined;
}

// ── Election ──────────────────────────────────────────────────────────────────

/**
 * Elect the coordinator deterministically.
 * Algorithm: sort all candidate device_ids lexicographically; lowest wins.
 * Returns the winning device_id and caches it in module state.
 */
export function electCoordinator(visiblePeers: LanPeer[], localDeviceId: string): string {
  const candidates = [...visiblePeers.map((p) => p.device_id), localDeviceId];
  candidates.sort();
  coordinatorDeviceId = candidates[0];
  return coordinatorDeviceId;
}

/** Currently elected coordinator device_id. null if election hasn't run yet. */
export function getCoordinatorDeviceId(): string | null {
  return coordinatorDeviceId;
}

/**
 * Returns the LanPeer record for the coordinator — null if this device IS the
 * coordinator (caller should start coordinator logic in that case).
 */
export function getCoordinatorPeer(localDeviceId: string): LanPeer | null {
  if (!coordinatorDeviceId || coordinatorDeviceId === localDeviceId) return null;
  return activePeers.get(coordinatorDeviceId) ?? null;
}

// ── Manual override (Settings panel) ─────────────────────────────────────────

/** Persist a coordinator host string (`"192.168.1.10:8765"`) for browser builds. */
export async function setManualCoordinatorHost(hostAndPort: string): Promise<void> {
  await Preferences.set({ key: 'lan_coordinator_host', value: hostAndPort });
}

export async function clearManualCoordinatorHost(): Promise<void> {
  await Preferences.remove({ key: 'lan_coordinator_host' });
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function mdnsName(deviceId: string): string {
  return `DigiDining-${deviceId.slice(0, 8)}`;
}
