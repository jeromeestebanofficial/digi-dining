import { browser } from '$app/environment';
import { APP_CONFIG } from '$lib/config/app.config';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let inboxEcho: InstanceType<typeof Echo> | null = null;

export function disconnectUserInboxEcho(): void {
  if (inboxEcho) {
    inboxEcho.disconnect();
    inboxEcho = null;
  }
}

/**
 * Subscribe to unread-count updates on `private-App.Models.User.{userId}` (Laravel Reverb).
 * No-op when `VITE_REVERB_APP_KEY` is unset.
 */
export function connectUserInboxEcho(
  token: string,
  userId: number,
  onUnreadCount: (count: number) => void,
): void {
  if (!browser) return;

  const key = import.meta.env.VITE_REVERB_APP_KEY as string | undefined;
  if (!key) return;

  disconnectUserInboxEcho();

  (window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

  const apiOrigin = APP_CONFIG.apiBaseUrl.replace(/\/api\/?$/, '');

  inboxEcho = new Echo({
    broadcaster: 'reverb',
    key,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: 443,
    wssPort: 443,
    forceTLS: true,
    enabledTransports: ['ws', 'wss'],
    authEndpoint: `${apiOrigin}/api/broadcasting/auth`,
    auth: {
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
      },
    },
  });

  inboxEcho
    .private(`App.Models.User.${userId}`)
    .listen('.notifications.unread_count', (payload: { unread_count?: number }) => {
      const n = payload?.unread_count;
      onUnreadCount(typeof n === 'number' && Number.isFinite(n) ? n : 0);
    });
}
