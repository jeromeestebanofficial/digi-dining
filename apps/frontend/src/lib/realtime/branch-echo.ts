import { browser } from '$app/environment';
import { writable } from 'svelte/store';
import { APP_CONFIG } from '$lib/config/app.config';
import { upsertCachedPayment } from '$lib/offline/repositories/payments.repo';
import { refreshOrderFromApi } from '$lib/offline/repositories/orders.repo';
import type { ApiOrder } from '$lib/types/order.types';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echoInstance: InstanceType<typeof Echo> | null = null;

/**
 * True when the Echo WebSocket connection is authenticated and active.
 * Pages can use this to suppress redundant polling when real-time is healthy.
 */
export const realtimeConnected = writable(false);

export function disconnectBranchEcho(): void {
  if (echoInstance) {
    echoInstance.disconnect();
    echoInstance = null;
  }
  realtimeConnected.set(false);
}

/**
 * Subscribe to branch-scoped events on `private-branch.{branchId}` via
 * Laravel Reverb (Pusher protocol). No-op when VITE_REVERB_APP_KEY is unset.
 *
 * Events:
 *   - `order.lifecycle` → onOrderLifecycle(order)
 *   - `payment.recorded` → onPaymentRecorded(payment) (optional)
 */
export function connectBranchEcho(
  token: string,
  branchId: string,
  onOrderLifecycle: (order: ApiOrder) => void,
  onPaymentRecorded?: (payment: Record<string, unknown>) => void,
): void {
  if (!browser) return;

  const key = import.meta.env.VITE_REVERB_APP_KEY as string | undefined;
  if (!key) return;

  disconnectBranchEcho();

  (window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

  const apiOrigin = APP_CONFIG.apiBaseUrl.replace(/\/api\/?$/, '');

  // Production values are hardcoded. In local dev only, individual fields can
  // be overridden via VITE_REVERB_PORT and VITE_REVERB_SCHEME so developers
  // can point at a local Reverb instance (e.g. port 8080, no TLS) without
  // touching the production build.
  const isDev = import.meta.env.DEV;
  const wsPort = isDev && import.meta.env.VITE_REVERB_PORT
    ? Number(import.meta.env.VITE_REVERB_PORT)
    : 443;
  const forceTLS = isDev && import.meta.env.VITE_REVERB_SCHEME
    ? import.meta.env.VITE_REVERB_SCHEME === 'https'
    : true;

  echoInstance = new Echo({
    broadcaster: 'reverb',
    key,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort,
    wssPort: wsPort,
    forceTLS,
    enabledTransports: ['ws', 'wss'],
    authEndpoint: `${apiOrigin}/api/broadcasting/auth`,
    auth: {
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
      },
    },
  });

  const echo = echoInstance;

  // Track connection state so pages can suppress polling when WS is healthy.
  const pusherConn = (echo as unknown as { connector?: { pusher?: { connection?: { bind: (evt: string, cb: () => void) => void } } } })
    .connector?.pusher?.connection;
  if (pusherConn) {
    pusherConn.bind('connected', () => realtimeConnected.set(true));
    pusherConn.bind('disconnected', () => realtimeConnected.set(false));
    pusherConn.bind('failed', () => realtimeConnected.set(false));
  }

  const channel = echo.private(`branch.${branchId}`);

  channel.listen('.order.lifecycle', (payload: unknown) => {
    const p = payload as { order: ApiOrder };
    onOrderLifecycle(p.order);
  });

  channel.listen('.payment.recorded', (payload: unknown) => {
    const p = payload as { payment: Record<string, unknown> };
    // Always patch Dexie so the offline cache stays fresh regardless of which
    // page is mounted. The optional callback handles page-level reactivity.
    if (p.payment && typeof p.payment.id === 'string' && typeof p.payment.order_id === 'string') {
      void upsertCachedPayment(p.payment as Record<string, unknown> & { id: string; order_id: string })
        .then(() => refreshOrderFromApi(String(p.payment.order_id)))
        .catch(() => undefined);
    }
    onPaymentRecorded?.(p.payment);
  });
}
