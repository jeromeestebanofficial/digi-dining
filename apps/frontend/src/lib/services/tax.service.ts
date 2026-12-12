import { api } from './api';

export interface TaxRate {
  id: string;
  tenant_id: string;
  branch_id: string;
  name: string;
  rate: string;          // e.g. "0.0900" = 9%
  type: 'inclusive' | 'exclusive';
  category: 'tax' | 'fee';
  application: 'all' | 'dine_in' | 'takeaway' | 'delivery';
  is_active: boolean;
  sort_order: number;
}

export interface TaxGroup {
  id: string;
  tenant_id: string;
  branch_id: string;
  name: string;
  description: string | null;
  is_active: boolean;
  rates: TaxRate[];
}

/** Returns true if the tax/fee rate fires for the given order type. */
export function taxAppliesTo(
  application: TaxRate['application'],
  orderType: 'dine_in' | 'takeout' | 'delivery',
): boolean {
  if (application === 'all') return true;
  if (application === 'dine_in'  && orderType === 'dine_in')  return true;
  if (application === 'takeaway' && orderType === 'takeout')  return true;
  if (application === 'delivery' && orderType === 'delivery') return true;
  return false;
}

export const taxService = {
  // ── Tax Rates ─────────────────────────────────────────────────────────────
  getAll: (branchId?: string) => {
    const q = branchId ? `?branch_id=${branchId}` : '';
    return api.get<{ data: TaxRate[] }>(`/v1/tax-rates${q}`);
  },

  getActive: (branchId?: string) => {
    const q = branchId ? `?branch_id=${branchId}` : '';
    return api.get<{ data: TaxRate[] }>(`/v1/tax-rates/active${q}`);
  },

  create: (payload: {
    branch_id: string;
    name: string;
    rate: number;
    type: 'inclusive' | 'exclusive';
    category?: 'tax' | 'fee';
    application?: 'all' | 'dine_in' | 'takeaway' | 'delivery';
    is_active?: boolean;
    sort_order?: number;
  }) => api.post<{ data: TaxRate }>('/v1/tax-rates', payload),

  update: (id: string, payload: Partial<{
    name: string;
    rate: number;
    type: 'inclusive' | 'exclusive';
    category: 'tax' | 'fee';
    application: 'all' | 'dine_in' | 'takeaway' | 'delivery';
    is_active: boolean;
    sort_order: number;
  }>) => api.patch<{ data: TaxRate }>(`/v1/tax-rates/${id}`, payload),

  delete: (id: string) => api.delete<{ message: string }>(`/v1/tax-rates/${id}`),

  // ── Tax Groups ────────────────────────────────────────────────────────────
  getGroups: (branchId?: string) => {
    const q = branchId ? `?branch_id=${branchId}` : '';
    return api.get<{ data: TaxGroup[] }>(`/v1/tax-groups${q}`);
  },

  createGroup: (payload: {
    branch_id: string;
    name: string;
    description?: string;
    is_active?: boolean;
    rate_ids?: string[];
  }) => api.post<{ data: TaxGroup }>('/v1/tax-groups', payload),

  updateGroup: (id: string, payload: Partial<{
    name: string;
    description: string | null;
    is_active: boolean;
    rate_ids: string[];
  }>) => api.put<{ data: TaxGroup }>(`/v1/tax-groups/${id}`, payload),

  deleteGroup: (id: string) => api.delete<{ message: string }>(`/v1/tax-groups/${id}`),
};
