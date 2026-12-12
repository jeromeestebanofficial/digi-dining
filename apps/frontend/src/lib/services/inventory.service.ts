import { api } from './api';
import { browser } from '$app/environment';
import { normalizePaginated, type NormalizedPaginated } from './pagination';
import {
  offlineAdjustStock,
  offlineRestock,
  offlineWaste,
} from '$lib/offline/repositories/inventory.repo';
import { isEffectiveOffline } from '$lib/offline/sync-health';
import type {
  InventoryItem,
  InventoryStats,
  InventoryFilter,
  StockMovement,
  StockAlert,
  PhysicalCountResult,
  VarianceEntry,
  QrLabelData,
  LotQrLabelData,
  InventoryLot,
  DailyInventorySnapshot,
  WasteAnalytics,
  WasteLogResult,
  InventoryAnalyticsResponse,
  WasteForecastItem,
} from '$lib/types';

export const inventoryService = {
  /* ── Core CRUD ── */

  getAll: async (branchId?: string, filter?: InventoryFilter, search?: string, page = 1, perPage = 25): Promise<NormalizedPaginated<InventoryItem>> => {
    const params = new URLSearchParams();
    if (branchId) params.set('branch_id', branchId);
    if (filter && filter !== 'all') params.set('filter', filter);
    if (search) params.set('search', search);
    params.set('page', String(page));
    params.set('per_page', String(perPage));
    const res = await api.get<unknown>(`/v1/inventory?${params}`);
    return normalizePaginated<InventoryItem>(res);
  },

  getStats: (branchId?: string) => {
    const q = branchId ? `?branch_id=${branchId}` : '';
    return api.get<{ data: InventoryStats }>(`/v1/inventory/stats${q}`);
  },

  getById: (id: string) =>
    api.get<{ data: InventoryItem }>(`/v1/inventory/${id}`),

  create: (payload: {
    menu_item_id?: string;
    catalog_item_id?: string;
    branch_id?: string;
    quantity?: number;
    unit: string;
    low_stock_threshold?: number;
    reorder_point?: number;
    yield_percentage?: number;
    portion_size?: number;
    portion_unit?: string;
    best_before_date?: string;
    prep_date?: string;
    batch_number?: string;
  }) => api.post<{ message: string; data: InventoryItem }>('/v1/inventory', payload),

  update: (id: string, payload: Partial<{
    low_stock_threshold: number;
    reorder_point: number;
    yield_percentage: number;
    portion_size: number;
    portion_unit: string | null;
    best_before_date: string | null;
    prep_date: string | null;
    batch_number: string | null;
    unit: string;
  }>) => api.patch<{ message: string; data: InventoryItem }>(`/v1/inventory/${id}`, payload),

  /* ── Stock Actions ── */

  adjust: async (id: string, delta: number, note?: string, lotId?: string | null) => {
    if (browser && isEffectiveOffline()) {
      return offlineAdjustStock({ inventoryItemId: id, delta, note, lotId }) as unknown as Promise<{ message: string; data: StockMovement }>;
    }
    return api.post<{ message: string; data: StockMovement }>(`/v1/inventory/${id}/adjust`, {
      delta,
      note,
      ...(lotId ? { lot_id: lotId } : {}),
    });
  },

  restock: async (id: string, qty: number, note?: string, lotData?: {
    lot_id?: string;
    batch_number?: string;
    received_at?: string;
    prep_date?: string;
    best_before_date?: string;
  }) => {
    if (browser && isEffectiveOffline()) {
      return offlineRestock({ inventoryItemId: id, qty, note, lotData }) as unknown as Promise<{ message: string; data: StockMovement }>;
    }
    return api.post<{ message: string; data: StockMovement }>(`/v1/inventory/${id}/restock`, { qty, note, ...lotData });
  },

  logWaste: async (id: string, qty: number, reason: string) => {
    if (browser && isEffectiveOffline()) {
      return offlineWaste({ inventoryItemId: id, qty, reason }) as unknown as Promise<{ message: string; data: StockMovement }>;
    }
    return api.post<{ message: string; data: StockMovement }>(`/v1/inventory/${id}/waste`, { qty, reason });
  },

  logWasteEntry: (payload: {
    branch_id: string;
    waste_type: 'catalog' | 'menu';
    qty: number;
    reason: string;
    inventory_item_id?: string;
    menu_item_id?: string;
    was_cooked?: boolean;
  }) => api.post<{ message: string; data: WasteLogResult }>('/v1/inventory/waste-log', payload),

  getWasteMovements: async (params: {
    branch_id: string;
    inventory_item_id?: string;
    menu_item_id?: string;
    per_page?: number;
  }): Promise<NormalizedPaginated<StockMovement>> => {
    const p = new URLSearchParams({ branch_id: params.branch_id });
    if (params.inventory_item_id) p.set('inventory_item_id', params.inventory_item_id);
    if (params.menu_item_id) p.set('menu_item_id', params.menu_item_id);
    if (params.per_page) p.set('per_page', String(params.per_page));
    const res = await api.get<unknown>(`/v1/inventory/waste-movements?${p}`);
    return normalizePaginated<StockMovement>(res);
  },

  physicalCount: (id: string, counted: number) =>
    api.post<{ data: PhysicalCountResult }>(`/v1/inventory/${id}/count`, { counted }),

  bulkCount: (counts: { id: string; counted: number }[]) =>
    api.post<{ data: PhysicalCountResult[] }>('/v1/inventory/bulk-count', { counts }),

  /* ── Movements ── */

  getMovements: async (id: string, page = 1, perPage = 20): Promise<NormalizedPaginated<StockMovement>> => {
    const res = await api.get<unknown>(`/v1/inventory/${id}/movements?page=${page}&per_page=${perPage}`);
    return normalizePaginated<StockMovement>(res);
  },

  /* ── Alerts ── */

  getAlerts: (branchId?: string) => {
    const q = branchId ? `?branch_id=${branchId}` : '';
    return api.get<{ data: StockAlert[] }>(`/v1/inventory/alerts${q}`);
  },

  resolveAlert: (alertId: string) =>
    api.post<{ message: string; data: StockAlert }>(`/v1/inventory/alerts/${alertId}/resolve`, {}),

  /* ── Reports ── */

  varianceReport: (branchId: string, date: string) =>
    api.get<{ data: VarianceEntry[] }>(`/v1/inventory/variance-report?branch_id=${branchId}&date=${date}`),

  expiryReport: (branchId: string, days = 7) =>
    api.get<{ data: InventoryItem[] }>(`/v1/inventory/expiry-report?branch_id=${branchId}&days=${days}`),

  expiringLots: (branchId: string, days = 7) =>
    api.get<{ data: InventoryLot[] }>(`/v1/inventory/expiring-lots?branch_id=${branchId}&days=${days}`),

  wasteAnalytics: (branchId: string, from?: string, to?: string) => {
    const params = new URLSearchParams({ branch_id: branchId });
    if (from) params.set('from', from);
    if (to) params.set('to', to);
    return api.get<{ data: WasteAnalytics }>(`/v1/inventory/waste-analytics?${params}`);
  },

  /* ── Snapshots ── */

  getSnapshot: (branchId: string, date: string) =>
    api.get<{ data: DailyInventorySnapshot[] }>(`/v1/inventory/snapshot?branch_id=${branchId}&date=${date}`),

  /* ── QR Labels ── */

  getQrLabel: (id: string) =>
    api.get<{ data: QrLabelData }>(`/v1/inventory/${id}/qr-label`),

  /* ── Lot CRUD ── */

  getLots: (id: string) =>
    api.get<{ data: InventoryLot[] }>(`/v1/inventory/${id}/lots`),

  createLot: (id: string, payload: {
    quantity: number;
    batch_number?: string;
    received_at?: string;
    prep_date?: string;
    best_before_date?: string;
    note?: string;
  }) => api.post<{ message: string; data: InventoryLot }>(`/v1/inventory/${id}/lots`, payload),

  updateLot: (id: string, lotId: string, payload: Partial<{
    batch_number: string | null;
    received_at: string;
    prep_date: string | null;
    best_before_date: string | null;
    is_active: boolean;
  }>) => api.patch<{ message: string; data: InventoryLot }>(`/v1/inventory/${id}/lots/${lotId}`, payload),

  getLotQrLabel: (id: string, lotId: string) =>
    api.get<{ data: LotQrLabelData }>(`/v1/inventory/${id}/lots/${lotId}/qr-label`),

  getLotMovements: async (id: string, lotId: string, page = 1, perPage = 20): Promise<NormalizedPaginated<StockMovement>> => {
    const res = await api.get<unknown>(`/v1/inventory/${id}/lots/${lotId}/movements?page=${page}&per_page=${perPage}`);
    return normalizePaginated<StockMovement>(res);
  },

  /* ── Reorder (shelf-to-sheet) ── */

  reorderItems: (items: { id: string; sort_order: number }[]) =>
    api.post<{ message: string }>('/v1/inventory/reorder', { items }),

  /* ── Analytics ── */

  getAnalytics: (params: {
    branch_id: string;
    from: string;
    to: string;
    granularity?: 'day' | 'week' | 'month';
  }) => {
    const p = new URLSearchParams({ branch_id: params.branch_id, from: params.from, to: params.to });
    if (params.granularity) p.set('granularity', params.granularity);
    return api.get<{ data: InventoryAnalyticsResponse }>(`/v1/inventory/analytics?${p}`);
  },

  getWasteForecast: (branchId: string, lookbackDays = 14) => {
    const p = new URLSearchParams({ branch_id: branchId, lookback_days: String(lookbackDays) });
    return api.get<{ data: WasteForecastItem[] }>(`/v1/inventory/waste-forecast?${p}`);
  },
};
