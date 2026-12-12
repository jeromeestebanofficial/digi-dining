import { api } from './api';
import type { ApiPayment, CashPaymentPayload, StripeIntentPayload } from '$lib/types/payment.types';

const p = '/v1/payments';

export const paymentService = {
  list: (params?: { branch_id?: string; order_id?: string; status?: string }) => {
    const qs = new URLSearchParams();
    if (params?.branch_id) qs.set('branch_id', params.branch_id);
    if (params?.order_id) qs.set('order_id', params.order_id);
    if (params?.status) qs.set('status', params.status);
    const q = qs.toString();
    return api.get<{ data: ApiPayment[] }>(`${p}${q ? `?${q}` : ''}`);
  },

  get: (id: string, branchId?: string) => {
    const qs = branchId ? `?branch_id=${encodeURIComponent(branchId)}` : '';
    return api.get<{ data: ApiPayment }>(`${p}/${id}${qs}`);
  },

  forOrder: (orderId: string, branchId?: string) => {
    const qs = branchId ? `?branch_id=${encodeURIComponent(branchId)}` : '';
    return api.get<{ data: ApiPayment | null }>(`${p}/order/${orderId}${qs}`);
  },

  recordCash: (payload: CashPaymentPayload) =>
    api.post<{ data: ApiPayment; message: string }>(`${p}/cash`, payload),

  createStripeIntent: (payload: StripeIntentPayload) =>
    api.post<{ data: ApiPayment; client_secret: string }>(`${p}/stripe-intent`, payload),

  confirm: (id: string, branchId?: string) =>
    api.post<{ data: ApiPayment }>(`${p}/${id}/confirm`, { branch_id: branchId }),

  refund: (
    paymentId: string,
    body: { branch_id: string; reason: string; amount?: number; pin: string },
  ) =>
    api.post<{ data: { id: string; amount: string; status: string; payment_id: string } }>(
      `${p}/${paymentId}/refund`,
      body,
    ),
};
