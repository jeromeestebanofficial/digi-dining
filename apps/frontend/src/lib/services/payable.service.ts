import { api } from './api';
import type { PayableDashboardData, SupplierInvoice } from '$lib/types';

export const payableService = {
  getDashboard: (branchId?: string) => {
    const q = branchId ? `?branch_id=${encodeURIComponent(branchId)}` : '';
    return api.get<{ data: PayableDashboardData }>(`/v1/payables/dashboard${q}`);
  },

  create: (payload: {
    supplier_id: string;
    branch_id?: string | null;
    invoice_ref?: string | null;
    invoice_date: string;
    amount: number;
    payment_terms_days?: number;
    notes?: string | null;
  }) => api.post<{ message: string; data: SupplierInvoice }>('/v1/payables', payload),

  markPaid: (id: string) =>
    api.patch<{ message: string; data: SupplierInvoice }>(`/v1/payables/${id}/mark-paid`, {}),
};
