export type PaymentMethod = 'stripe' | 'cash' | 'bank_transfer';
export type PaymentStatus = 'pending' | 'paid' | 'failed' | 'refunded' | 'partially_refunded';

export interface PaymentReceipt {
  id: string;
  receipt_number: string;
  pdf_path: string | null;
  emailed_to: string | null;
}

export interface ApiPayment {
  id: string;
  order_id: string;
  method: PaymentMethod;
  status: PaymentStatus;
  amount: string;
  currency: string;
  stripe_payment_intent_id: string | null;
  idempotency_key: string;
  receipt_sent: boolean;
  paid_at: string | null;
  created_at: string | null;
  receipt: PaymentReceipt | null;
}

export interface CashPaymentPayload {
  order_id: string;
  branch_id?: string;
  idempotency_key: string;
  /** Partial tender amount. Omit to pay the full remaining balance. */
  amount?: number;
}

export interface StripeIntentPayload {
  order_id: string;
  branch_id?: string;
  idempotency_key: string;
  /** Partial tender amount. Omit to charge the full remaining balance. */
  amount?: number;
}
