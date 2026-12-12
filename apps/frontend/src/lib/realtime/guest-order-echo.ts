import { browser } from '$app/environment';
import { APP_CONFIG } from '$lib/config/app.config';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

export type GuestOrderStatusPayload = {
  id: string;
  status: string;
  order_number: string;
  total_amount?: string;
  table_label?: string | null;
  kitchen_accepted_at?: string | null;
  updated_at?: string | null;
  awaiting_counter_payment?: boolean;
  payment_status?: string | null;
};

let guestEcho: InstanceType<typeof Echo> | null = null;

export function isGuestEchoAvailable(): boolean {
  return !!(import.meta.env.VITE_REVERB_APP_KEY as string | undefined);
}

export function disconnectGuestOrderEcho(): void {
  if (guestEcho) {
    guestEcho.disconnect();
    guestEcho = null;
  }
}

/**
 * Subscribe to `guest.order.status` on `private-guest-order.{orderId}` (Reverb / Pusher protocol).
 * No-op when VITE_REVERB_APP_KEY is unset.
 */
export function connectGuestOrderEcho(
  subdomain: string,
  orderId: string,
  qrToken: string,
  tableId: string,
  onStatus: (payload: { order: GuestOrderStatusPayload }) => void,
): void {
  if (!browser) return;

  const key = import.meta.env.VITE_REVERB_APP_KEY as string | undefined;
  if (!key) return;

  disconnectGuestOrderEcho();

  (window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

  const apiOrigin = APP_CONFIG.apiBaseUrl.replace(/\/api\/?$/, '');

  const echo = new Echo({
    broadcaster: 'reverb',
    key,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: 443,
    wssPort: 443,
    forceTLS: true,
    enabledTransports: ['ws', 'wss'],
    authEndpoint: `${apiOrigin}/api/v1/storefront/${encodeURIComponent(subdomain)}/broadcasting/auth`,
    auth: {
      headers: {
        Accept: 'application/json',
      },
      params: {
        qr_token: qrToken,
        table_id: tableId,
      },
    },
  });

  guestEcho = echo;

  echo
    .private(`guest-order.${orderId}`)
    .listen('.guest.order.status', (payload: { order: GuestOrderStatusPayload }) => {
      onStatus(payload);
    });
}
