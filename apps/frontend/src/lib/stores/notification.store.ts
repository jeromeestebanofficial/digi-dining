import { writable } from 'svelte/store';

export type NotificationType = 'success' | 'error' | 'warning' | 'info';

export interface Notification {
  id: string;
  type: NotificationType;
  message: string;
  duration?: number; // ms, 0 = persist until dismissed
}

// Queue of active toast notifications
export const notifications = writable<Notification[]>([]);

export function notify(type: NotificationType, message: string, duration = 4000) {
  const id = crypto.randomUUID();
  notifications.update((n) => [...n, { id, type, message, duration }]);
  if (duration > 0) setTimeout(() => dismiss(id), duration);
}

export function dismiss(id: string) {
  notifications.update((n) => n.filter((item) => item.id !== id));
}
