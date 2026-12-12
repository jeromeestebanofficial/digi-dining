import { api } from './api';

const p = '/v1/reports';

export interface BusinessData {
  summary: {
    total_revenue: number;
    total_tax: number;
    total_discounts: number;
    total_refunds: number;
    total_orders: number;
    total_voids: number;
    total_cancels: number;
  };
  today: { revenue: number; orders: number };
  yesterday: { revenue: number; orders: number };
  top_branches: { id: string; name: string; revenue: number; orders: number }[];
  branch_count: number;
}

export interface BranchOpsData {
  occupancy: { active: number; total: number; rate: number };
  stock_alerts: { total: number; oos: number; low_stock: number };
  avg_fulfillment_seconds: number | null;
  total_orders: number;
  total_sales: number;
  sales_by_category: { name: string; sales: number }[];
  sales_by_hour: { hour: number; orders: number; sales: number }[];
  sales_trend: { date: string; orders: number; sales: number; aov: number }[];
  recent_voids: {
    id: string;
    order_number: string;
    status: string;
    total_amount: number;
    created_at: string;
  }[];
}

export interface BranchTopItemRow {
  menu_item_id: string;
  name: string;
  quantity: number;
  revenue: number;
  margin_pct: number | null;
  cogs_estimate: number | null;
  matrix: { kind: string; label: string };
}

export interface BranchTopItemsData {
  items: BranchTopItemRow[];
  medians: { quantity: number; margin_pct: number };
}

export interface MenuEngineeringMatrixItem {
  menu_item_id: string;
  name: string;
  category_id: string | null;
  category_name: string | null;
  total_quantity_sold: number;
  total_revenue: number;
  contribution_margin_per_unit: number | null;
  cogs_estimate: number | null;
  matrix: { kind: string; label: string };
}

export interface MenuEngineeringMatrixData {
  items: MenuEngineeringMatrixItem[];
  medians: { total_quantity_sold: number; contribution_margin_per_unit: number };
  averages: { total_quantity_sold: number; contribution_margin_per_unit: number };
  categories: { id: string; name: string }[];
}

// ── Multi-currency eagle view ──────────────────────────────────────────────

export interface CurrencyBreakdownRow {
  currency: string;
  revenue: number;
  orders: number;
}

/** Owner eagle-view response — never use combined_base for exports or audit. */
export interface EagleViewData {
  base_currency: string;
  currency_breakdown: CurrencyBreakdownRow[];
  combined_base: {
    currency: string;
    /** Combined revenue normalised to base currency using stored historical rates. */
    amount: number;
    /** True when one or more orders used a stale fallback rate. */
    is_stale: boolean;
  };
  period: { from: string; to: string };
}

export const dashboardService = {
  getBusiness: (params?: { from?: string; to?: string }) => {
    const qs = new URLSearchParams();
    if (params?.from) qs.set('from', params.from);
    if (params?.to) qs.set('to', params.to);
    const q = qs.toString();
    return api.get<BusinessData>(`${p}/business${q ? `?${q}` : ''}`);
  },

  getBranchOps: (branchId: string, params?: { from?: string; to?: string }) => {
    const qs = new URLSearchParams({ branch_id: branchId });
    if (params?.from) qs.set('from', params.from);
    if (params?.to) qs.set('to', params.to);
    return api.get<BranchOpsData>(`${p}/branch-ops?${qs.toString()}`);
  },

  getBranchTopItems: (branchId: string, params?: { from?: string; to?: string }) => {
    const qs = new URLSearchParams({ branch_id: branchId });
    if (params?.from) qs.set('from', params.from);
    if (params?.to) qs.set('to', params.to);
    return api.get<BranchTopItemsData>(`${p}/branch-top-items?${qs.toString()}`);
  },

  getMenuEngineeringMatrix: (branchId: string, params?: { from?: string; to?: string }) => {
    const qs = new URLSearchParams({ branch_id: branchId });
    if (params?.from) qs.set('from', params.from);
    if (params?.to) qs.set('to', params.to);
    return api.get<MenuEngineeringMatrixData>(`${p}/menu-engineering-matrix?${qs.toString()}`);
  },

  exportBusiness: (params: { from: string; to: string; label: string; format: 'csv' | 'pdf' }) => {
    const qs = new URLSearchParams({ from: params.from, to: params.to, label: params.label, format: params.format });
    return api.getBlob(`${p}/business/export?${qs.toString()}`);
  },

  exportBranchOps: (branchId: string, params: { from: string; to: string; label: string; format: 'csv' | 'pdf' }) => {
    const qs = new URLSearchParams({ branch_id: branchId, from: params.from, to: params.to, label: params.label, format: params.format });
    return api.getBlob(`${p}/branch-ops/export?${qs.toString()}`);
  },

  /**
   * Owner eagle-view: per-currency breakdown + base-normalised total.
   * Uses stored exchange rates — accurate and offline-safe.
   * MUST NOT be used for exports or audit reports (use currency_breakdown instead).
   */
  getEagleView: (params?: { from?: string; to?: string }) => {
    const qs = new URLSearchParams();
    if (params?.from) qs.set('from', params.from);
    if (params?.to)   qs.set('to', params.to);
    const q = qs.toString();
    return api.get<EagleViewData>(`/v1/finance/fx/eagle-view${q ? `?${q}` : ''}`);
  },
};
