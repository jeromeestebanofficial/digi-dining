import { api } from './api';
import { normalizePaginated } from './pagination';

export interface UserNotificationRow {
  id: string;
  tenant_id?: string;
  user_id?: string;
  type: string;
  title: string;
  body: string | null;
  data: Record<string, unknown> | null;
  read_at: string | null;
  pinned_at: string | null;
  created_at: string | null;
}

export interface NotificationListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface NotificationPreferenceRow {
  type: string;
  in_app: boolean;
  email: boolean;
}

export const notificationService = {
  list: async (opts?: {
    page?: number;
    perPage?: number;
    unreadOnly?: boolean;
    pinnedOnly?: boolean;
    typeGroup?: string;
  }) => {
    const params = new URLSearchParams();
    if (opts?.page)       params.set('page', String(opts.page));
    if (opts?.perPage)    params.set('per_page', String(opts.perPage));
    if (opts?.unreadOnly) params.set('unread_only', 'true');
    if (opts?.pinnedOnly) params.set('pinned_only', 'true');
    if (opts?.typeGroup)  params.set('type_group', opts.typeGroup);
    const q = params.toString();
    const res = await api.get<unknown>(`/v1/notifications${q ? `?${q}` : ''}`);
    const normalized = normalizePaginated<UserNotificationRow>(res);
    return {
      data: normalized.data,
      meta: {
        current_page: normalized.current_page,
        last_page:    normalized.last_page,
        per_page:     normalized.per_page,
        total:        normalized.total,
      } as NotificationListMeta,
    };
  },

  unreadCount: () => api.get<{ count: number }>('/v1/notifications/unread-count'),

  markRead: (id: string) =>
    api.patch<{ message: string }>(`/v1/notifications/${id}/read`, {}),

  markAllRead: () =>
    api.post<{ message: string; updated: number }>('/v1/notifications/read-all', {}),

  pin: (id: string) =>
    api.patch<{ message: string }>(`/v1/notifications/${id}/pin`, {}),

  unpin: (id: string) =>
    api.patch<{ message: string }>(`/v1/notifications/${id}/unpin`, {}),

  delete: (id: string) =>
    api.delete<{ message: string }>(`/v1/notifications/${id}`),

  getPreferences: () =>
    api.get<{ data: NotificationPreferenceRow[] }>('/v1/notification-preferences'),

  updatePreferences: (preferences: NotificationPreferenceRow[]) =>
    api.put<{ data: NotificationPreferenceRow[] }>('/v1/notification-preferences', { preferences }),
};
