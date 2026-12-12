import { api } from './api';

export interface DiscountCode {
  id: string;
  tenant_id: string;
  branch_id: string | null;
  code: string;
  type: 'percentage' | 'fixed';
  value: string;
  min_order_amount: string | null;
  max_uses: number | null;
  uses_count: number;
  is_active: boolean;
  valid_from: string | null;
  valid_until: string | null;
  created_at: string;
}

export interface DiscountValidation {
  valid: boolean;
  message?: string;
  data?: {
    id: string;
    code: string;
    type: 'percentage' | 'fixed';
    value: string;
    deduction: number;
  };
}

export const discountService = {
  getAll: () => api.get<{ data: DiscountCode[] }>('/v1/discount-codes'),

  create: (payload: {
    code: string;
    type: 'percentage' | 'fixed';
    value: number;
    branch_id?: string;
    min_order_amount?: number;
    max_uses?: number;
    is_active?: boolean;
    valid_from?: string;
    valid_until?: string;
  }) => api.post<{ data: DiscountCode }>('/v1/discount-codes', payload),

  update: (id: string, payload: Partial<{
    code: string;
    type: 'percentage' | 'fixed';
    value: number;
    branch_id: string | null;
    min_order_amount: number | null;
    max_uses: number | null;
    is_active: boolean;
    valid_from: string | null;
    valid_until: string | null;
  }>) => api.patch<{ data: DiscountCode }>(`/v1/discount-codes/${id}`, payload),

  delete: (id: string) => api.delete<{ message: string }>(`/v1/discount-codes/${id}`),

  validate: (code: string, branchId: string, subtotal: number) =>
    api.post<DiscountValidation>('/v1/discount-codes/validate', { code, branch_id: branchId, subtotal }),
};
