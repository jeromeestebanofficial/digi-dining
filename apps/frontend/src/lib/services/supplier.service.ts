import { api } from './api';
import type { Supplier, SupplierPrimaryCategory, WeekdayKey } from '$lib/types';
import { normalizePaginated, type NormalizedPaginated } from './pagination';

export type SupplierPayload = {
  name: string;
  supplier_code?: string | null;
  primary_category?: SupplierPrimaryCategory | null;
  contact_name?: string;
  email?: string;
  phone?: string;
  whatsapp?: string;
  address?: string;
  delivery_days?: WeekdayKey[] | null;
  order_cutoff_time?: string | null;
  lead_time_days?: number | null;
  min_order_value?: number;
  payment_terms_days?: number;
  tax_registration?: string | null;
  bank_details?: string | null;
  default_tax_rate?: number | null;
  notes?: string;
};

export const supplierService = {
  getAll: async (search?: string, page = 1, perPage = 25): Promise<NormalizedPaginated<Supplier>> => {
    const params = new URLSearchParams();
    if (search) params.set('search', search);
    params.set('page', String(page));
    params.set('per_page', String(perPage));
    const res = await api.get<unknown>(`/v1/suppliers?${params}`);
    return normalizePaginated<Supplier>(res);
  },

  getById: (id: string) => api.get<{ data: Supplier }>(`/v1/suppliers/${id}`),

  create: (payload: SupplierPayload) =>
    api.post<{ message: string; data: Supplier }>('/v1/suppliers', payload),

  update: (id: string, payload: Partial<SupplierPayload>) =>
    api.patch<{ message: string; data: Supplier }>(`/v1/suppliers/${id}`, payload),

  delete: (id: string) => api.delete<{ message: string }>(`/v1/suppliers/${id}`),
};
