import { api } from './api';
import type { ApiOrder, CreatePosOrderPayload } from '$lib/types/order.types';

const p = '/v1/orders';

export interface OrderSummary {
  today_orders: number;
  today_revenue: number;
  active_orders: number;
  avg_order_value: number;
}

export const orderService = {
  summary: (branchId?: string) => {
    const q = branchId ? `?branch_id=${branchId}` : '';
    return api.get<{ data: OrderSummary }>(`${p}/summary${q}`);
  },

  list: (params?: {
    branch_id?: string;
    status?: string;
    table_id?: string;
    active?: string;
    from?: string;
    to?: string;
    type?: 'dine_in' | 'takeout';
    q?: string;
  }) => {
    const qs = new URLSearchParams();
    if (params?.branch_id) qs.set('branch_id', params.branch_id);
    if (params?.status) qs.set('status', params.status);
    if (params?.table_id) qs.set('table_id', params.table_id);
    if (params?.active) qs.set('active', params.active);
    if (params?.from) qs.set('from', params.from);
    if (params?.to) qs.set('to', params.to);
    if (params?.type) qs.set('type', params.type);
    if (params?.q?.trim()) qs.set('q', params.q.trim());
    const q = qs.toString();
    return api.get<{ data: ApiOrder[] }>(`${p}${q ? `?${q}` : ''}`);
  },

  /** CSV opens in Excel; PDF is a printable summary of the same rows. */
  exportBlob: (params: {
    branch_id: string;
    from: string;
    to: string;
    format: 'csv' | 'pdf';
    status?: string;
    type?: 'dine_in' | 'takeout';
    q?: string;
    table_id?: string;
  }) => {
    const qs = new URLSearchParams();
    qs.set('branch_id', params.branch_id);
    qs.set('from', params.from);
    qs.set('to', params.to);
    qs.set('format', params.format);
    if (params.status) qs.set('status', params.status);
    if (params.type) qs.set('type', params.type);
    if (params.q?.trim()) qs.set('q', params.q.trim());
    if (params.table_id) qs.set('table_id', params.table_id);
    return api.getBlob(`${p}/export?${qs.toString()}`);
  },

  get: (id: string, branchId?: string) => {
    const qs = branchId ? `?branch_id=${encodeURIComponent(branchId)}` : '';
    return api.get<{ data: ApiOrder }>(`${p}/${id}${qs}`);
  },

  /** Staff POS: find order by ticket number (e.g. 20260412-0001) within the active branch. */
  lookupByOrderNumber: (orderNumber: string, branchId: string) => {
    const qs = new URLSearchParams({
      branch_id: branchId,
      order_number: orderNumber.trim().replace(/^#/, ''),
    });
    return api.get<{ data: ApiOrder }>(`${p}/lookup?${qs.toString()}`);
  },

  create: (payload: CreatePosOrderPayload) =>
    api.post<{ data: ApiOrder }>(p, payload),

  updateStatus: (id: string, body: { status: string; branch_id?: string }) =>
    api.patch<{ data: ApiOrder }>(`${p}/${id}/status`, body),

  cancel: (
    id: string,
    body: { reason: string; branch_id?: string; pin: string; mark_as_wasted: boolean },
  ) => api.post<{ data: ApiOrder }>(`${p}/${id}/cancel`, body),

  void: (
    id: string,
    body: { reason: string; branch_id?: string; pin: string; mark_as_wasted: boolean },
  ) => api.post<{ data: ApiOrder }>(`${p}/${id}/void`, body),
};
