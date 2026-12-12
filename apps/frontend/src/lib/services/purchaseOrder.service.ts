import { api } from './api';
import { normalizePaginated, type NormalizedPaginated } from './pagination';
import type {
  PurchaseOrder,
  POStatus,
  MenuOrderPreviewPayload,
  SmartSuggestPayload,
  SuggestedOrderItem,
} from '$lib/types';

export const purchaseOrderService = {
  getAll: async (branchId?: string, status?: POStatus, page = 1, perPage = 25): Promise<NormalizedPaginated<PurchaseOrder>> => {
    const params = new URLSearchParams();
    if (branchId) params.set('branch_id', branchId);
    if (status) params.set('status', status);
    params.set('page', String(page));
    params.set('per_page', String(perPage));
    const res = await api.get<unknown>(`/v1/purchase-orders?${params}`);
    return normalizePaginated<PurchaseOrder>(res);
  },

  getById: (id: string) =>
    api.get<{ data: PurchaseOrder }>(`/v1/purchase-orders/${id}`),

  create: (payload: {
    branch_id: string;
    supplier_id?: string;
    supplier_invoice_ref?: string;
    order_date?: string;
    expected_date?: string;
    notes?: string;
    tax_exempt?: boolean;
    lines?: {
      catalog_item_id: string;
      quantity: number;
      unit: string;
      unit_cost?: number;
      is_taxable?: boolean;
    }[];
  }) => api.post<{ message: string; data: PurchaseOrder }>('/v1/purchase-orders', payload),

  updateStatus: (id: string, status: POStatus) =>
    api.patch<{ message: string; data: PurchaseOrder }>(`/v1/purchase-orders/${id}/status`, { status }),

  /** Draft only: assign or clear supplier (e.g. before Send Email). */
  updateDraft: (id: string, payload: { supplier_id?: string | null }) =>
    api.patch<{ message: string; data: PurchaseOrder }>(`/v1/purchase-orders/${id}`, payload),

  /** Email PO to supplier (requires supplier email); marks order sent. */
  notifySupplier: (id: string) =>
    api.post<{
      message: string;
      data: PurchaseOrder;
      receipt?: { sent_to: string; sent_at: string; subject: string };
    }>(`/v1/purchase-orders/${id}/notify-supplier`, {}),

  receive: (
    id: string,
    lines?: {
      line_id: string;
      good_received_qty?: number;
      received_qty?: number;
      damaged_qty?: number;
      rejected_qty?: number;
      batch_number?: string;
      best_before_date?: string;
      notes?: string;
    }[],
  ) => api.post<{ message: string; data: PurchaseOrder }>(`/v1/purchase-orders/${id}/receive`, { lines }),

  getSuggested: (branchId: string) =>
    api.get<{ data: SuggestedOrderItem[] }>(`/v1/purchase-orders/suggested?branch_id=${branchId}`),

  createFromSuggestions: (branchId: string, supplierId?: string) =>
    api.post<{ message: string; data: PurchaseOrder }>('/v1/purchase-orders/from-suggestions', {
      branch_id: branchId,
      supplier_id: supplierId,
    }),

  getSmartSuggest: (branchId: string) =>
    api.get<{ data: SmartSuggestPayload }>(`/v1/purchase-orders/smart-suggest?branch_id=${branchId}`),

  createFromSmartSuggest: (branchId: string, supplierId: string | null) =>
    api.post<{ message: string; data: PurchaseOrder }>('/v1/purchase-orders/from-smart-suggest', {
      branch_id: branchId,
      supplier_id: supplierId,
    }),

  previewFromMenu: (
    branchId: string,
    menuRows: { menu_item_id: string; quantity: number; menu_item_variant_id?: string | null }[],
  ) =>
    api.post<{ data: MenuOrderPreviewPayload }>('/v1/purchase-orders/preview-from-menu', {
      branch_id: branchId,
      menu_rows: menuRows,
    }),

  createFromMenuOrder: (
    branchId: string,
    menuRows: { menu_item_id: string; quantity: number; menu_item_variant_id?: string | null }[],
  ) =>
    api.post<{ message: string; data: PurchaseOrder[]; warnings?: string[] }>(
      '/v1/purchase-orders/from-menu-order',
      {
        branch_id: branchId,
        menu_rows: menuRows,
      },
    ),
};
