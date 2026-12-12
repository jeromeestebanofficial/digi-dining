import { api } from './api';
import type { CatalogItem, CatalogItemType, UnitConversion } from '$lib/types';
import { normalizePaginated, type NormalizedPaginated } from './pagination';

export const catalogService = {
  getAll: async (type?: CatalogItemType, search?: string, page = 1, perPage = 25): Promise<NormalizedPaginated<CatalogItem>> => {
    const params = new URLSearchParams();
    if (type) params.set('type', type);
    if (search) params.set('search', search);
    params.set('page', String(page));
    params.set('per_page', String(perPage));
    const res = await api.get<unknown>(`/v1/inventory-catalog?${params}`);
    return normalizePaginated<CatalogItem>(res);
  },

  getById: (id: string) =>
    api.get<{ data: CatalogItem }>(`/v1/inventory-catalog/${id}`),

  create: (payload: {
    name: string;
    sku?: string;
    image_path?: string;
    item_type: CatalogItemType;
    category?: string;
    description?: string;
    storage_location?: string;
    purchase_unit?: string;
    usage_unit?: string;
    cost_per_purchase_unit?: number;
    is_global?: boolean;
  }) => api.post<{ message: string; data: CatalogItem }>('/v1/inventory-catalog', payload),

  update: (id: string, payload: Partial<{
    name: string;
    sku: string;
    image_path: string;
    item_type: CatalogItemType;
    category: string;
    description: string;
    storage_location: string | null;
    purchase_unit: string;
    usage_unit: string;
    cost_per_purchase_unit: number;
  }>) => api.patch<{ message: string; data: CatalogItem }>(`/v1/inventory-catalog/${id}`, payload),

  delete: (id: string) =>
    api.delete<{ message: string }>(`/v1/inventory-catalog/${id}`),

  getCostPerUsageUnit: (id: string) =>
    api.get<{ data: { cost_per_usage_unit: number | null } }>(`/v1/inventory-catalog/${id}/cost`),

  /* ── UOM Conversions ── */

  getConversions: (catalogItemId?: string) => {
    const q = catalogItemId ? `?catalog_item_id=${catalogItemId}` : '';
    return api.get<{ data: UnitConversion[] }>(`/v1/inventory-catalog/conversions${q}`);
  },

  createConversion: (payload: {
    catalog_item_id?: string;
    from_unit: string;
    to_unit: string;
    factor: number;
    is_global?: boolean;
  }) => api.post<{ message: string; data: UnitConversion }>('/v1/inventory-catalog/conversions', payload),

  deleteConversion: (id: string) =>
    api.delete<{ message: string }>(`/v1/inventory-catalog/conversions/${id}`),

  /* ── Global Import ── */

  importGlobal: (ids: string[]) =>
    api.post<{ message: string; data: CatalogItem[] }>('/v1/inventory-catalog/import-global', { ids }),
};
