import { api } from './api';
import type { ApiOrder } from '$lib/types/order.types';

export const kdsService = {
  queue: (branchId: string) =>
    api.get<{ data: ApiOrder[] }>(`/v1/kds/queue?branch_id=${encodeURIComponent(branchId)}`),

  advance: (orderId: string, branchId?: string) =>
    api.post<{ data: ApiOrder }>(`/v1/kds/orders/${orderId}/advance`, {
      branch_id: branchId,
    }),
};
