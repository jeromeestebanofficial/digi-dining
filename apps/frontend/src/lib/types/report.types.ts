// Reporting and analytics types

export interface ReportFilters {
  from: string;
  to: string;
  branch_id?: string;
  compare_from?: string;
  compare_to?: string;
}

export interface SalesSummary {
  gross_sales: number;
  net_sales: number;
  total_tax: number;
  total_discounts: number;
  total_refunds: number;
  refund_count: number;
  order_count: number;
  aov: number;
  refund_rate: number; // percentage 0–100
}

export interface SalesReport {
  summary: SalesSummary;
  by_day: { date: string; revenue: number; orders: number }[];
  top_items: { name: string; quantity: number; revenue: number }[];
  top_categories: { name: string; quantity: number; revenue: number }[];
  by_payment_method: { method: string; amount: number; count: number }[];
  by_source: { source: string; count: number; revenue: number }[];
  tax_breakdown: { name: string; rate: number; amount: number }[];
  void_cancel: { status: string; count: number; lost_revenue: number }[];
  modifier_revenue: {
    total_revenue: number;
    top_modifiers: { name: string; quantity: number; revenue: number }[];
  };
  compare_summary?: SalesSummary;
  compare_by_day?: { date: string; revenue: number; orders: number }[];
}

export interface InventoryReport {
  low_stock_items: import('./inventory.types').InventoryItem[];
  usage_by_item: { name: string; used: number; unit: string }[];
}
