import { api } from './api';
import type { SalesReport, InventoryReport, ReportFilters } from '$lib/types';

export const reportService = {
  getSalesReport: (filters: ReportFilters) => {
    const params = new URLSearchParams();
    params.set('branch_id', filters.branch_id ?? '');
    params.set('from', filters.from);
    params.set('to', filters.to);
    if (filters.compare_from) params.set('compare_from', filters.compare_from);
    if (filters.compare_to) params.set('compare_to', filters.compare_to);
    return api.get<SalesReport>(`/v1/reports/sales?${params}`);
  },

  exportSalesReport: (filters: ReportFilters, format: 'csv' | 'pdf') => {
    const params = new URLSearchParams();
    params.set('branch_id', filters.branch_id ?? '');
    params.set('from', filters.from);
    params.set('to', filters.to);
    if (filters.compare_from) params.set('compare_from', filters.compare_from);
    if (filters.compare_to) params.set('compare_to', filters.compare_to);
    params.set('format', format);
    return api.getBlob(`/v1/reports/sales/export?${params}`);
  },

  getInventoryReport: (filters: ReportFilters) => {
    const params = new URLSearchParams();
    params.set('branch_id', filters.branch_id ?? '');
    if (filters.from) params.set('from', filters.from);
    if (filters.to) params.set('to', filters.to);
    return api.get<InventoryReport>(`/v1/reports/inventory?${params}`);
  },

  exportInventoryReport: (filters: ReportFilters, format: 'csv' | 'pdf') => {
    const params = new URLSearchParams();
    params.set('branch_id', filters.branch_id ?? '');
    if (filters.from) params.set('from', filters.from);
    if (filters.to) params.set('to', filters.to);
    params.set('format', format);
    return api.getBlob(`/v1/reports/inventory/export?${params}`);
  },
};
