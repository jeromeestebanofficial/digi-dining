import { api } from './api';
import type { StocktakeSession } from '$lib/types';

export type StocktakeMode = 'blind' | 'guided';

export interface DraftLinePayload {
  inventory_item_id: string;
  /** null = aggregate item-level line; provide lot id for per-lot counting */
  inventory_lot_id?: string | null;
  counted: number;
  batch_label?: string | null;
}

export const stocktakeService = {
  list: (branchId: string, status?: string) => {
    const q = new URLSearchParams({ branch_id: branchId });
    if (status) q.set('status', status);
    return api.get<{ data: StocktakeSession[] }>(`/v1/inventory/stocktake-sessions?${q}`);
  },

  pending: (branchId: string) =>
    api.get<{ data: StocktakeSession[] }>(
      `/v1/inventory/stocktake-sessions/pending?branch_id=${encodeURIComponent(branchId)}`,
    ),

  show: (id: string) => api.get<{ data: StocktakeSession }>(`/v1/inventory/stocktake-sessions/${id}`),

  create: (payload: {
    branch_id: string;
    mode?: StocktakeMode;
    location_key?: string | null;
    title?: string | null;
    group_id?: string | null;
  }) =>
    api.post<{ message: string; data: StocktakeSession }>('/v1/inventory/stocktake-sessions', payload),

  saveDraft: (id: string, lines: DraftLinePayload[]) =>
    api.patch<{ message: string; data: StocktakeSession }>(`/v1/inventory/stocktake-sessions/${id}`, {
      lines,
    }),

  submit: (id: string) =>
    api.post<{ message: string; data: StocktakeSession }>(`/v1/inventory/stocktake-sessions/${id}/submit`, {}),

  approve: (id: string) =>
    api.post<{ message: string; data: StocktakeSession }>(`/v1/inventory/stocktake-sessions/${id}/approve`, {}),

  reject: (id: string) =>
    api.post<{ message: string; data: StocktakeSession }>(`/v1/inventory/stocktake-sessions/${id}/reject`, {}),
};
