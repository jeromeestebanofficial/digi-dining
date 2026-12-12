// Order types aligned with Laravel `/api/v1/orders` responses (PRD lifecycle).

export type ApiOrderStatus =
  | 'received'
  | 'preparing'
  | 'ready'
  | 'served'
  | 'canceled'
  | 'voided';

export type ApiOrderType = 'dine_in' | 'takeout';

export interface ApiOrderLineModifier {
  id?: string;
  name: string;
  price_adjustment: string;
}

export interface ApiOrderLineVariant {
  id?: string;
  name: string;
  price: string;
}

export interface ApiOrderLine {
  id: string;
  menu_item_id: string;
  tax_rate_id?: string | null;
  prep_station?: string | null;
  name: string;
  quantity: number;
  unit_price: string;
  line_total: string;
  note: string | null;
  status: string;
  modifiers: ApiOrderLineModifier[];
  variants: ApiOrderLineVariant[];
}

export interface ApiOrderTax {
  name: string;
  rate: string;
  amount: string;
  category?: 'tax' | 'fee';
}

export interface ApiOrderTender {
  id: string;
  method: string;
  display_method: string;
  amount: string;
  /** Payment row status: paid, partially_refunded, refunded */
  status?: string;
  paid_at: string | null;
  receipt_number: string | null;
  /** Total succeeded refunds on this payment (decimal string). */
  refunded_amount?: string;
  /** Remaining amount that can still be refunded (decimal string). */
  refundable_amount?: string;
}

export interface ApiOrder {
  id: string;
  /** Monotonic sync / optimistic concurrency stamp when present from API. */
  version?: number;
  branch_id: string;
  table_id: string | null;
  /** Restaurant table name when relation loaded (KDS, POS). */
  table_label?: string | null;
  payment_status: string | null;
  /** Staff member who created the order (null for guest/QR orders). */
  created_by_name?: string | null;
  /** Sum of all captured payments for this order. */
  amount_paid?: string;
  /** Remaining balance (total_amount - amount_paid). */
  amount_due?: string;
  /** QR guest orders held at POS until cash/card payment — not on KDS until cleared. */
  awaiting_counter_payment?: boolean;
  order_number: string;
  type: ApiOrderType;
  status: ApiOrderStatus;
  source: string;
  subtotal: string;
  tax_amount: string;
  discount_amount: string;
  total_amount: string;
  note: string | null;
  kitchen_accepted_at: string | null;
  created_at: string | null;
  updated_at: string | null;
  items: ApiOrderLine[];
  /** Per-rate tax breakdown — populated by OrderSerializer. */
  taxes?: ApiOrderTax[];
  /** Captured payments (partial or full) — populated by OrderSerializer. */
  payments?: ApiOrderTender[];
}

export interface CreatePosOrderLine {
  menu_item_id: string;
  quantity: number;
  variant_id?: string | null;
  modifier_ids?: string[];
  note?: string | null;
}

export interface CreatePosOrderPayload {
  branch_id?: string;
  type: ApiOrderType;
  table_id?: string | null;
  note?: string | null;
  idempotency_key: string;
  items: CreatePosOrderLine[];
  discount_code?: string | null;
  manual_discount?: { type: 'percentage' | 'fixed' | 'manual'; value: number } | null;
}

/** @deprecated Legacy cart type — prefer string menu_item_id */
export interface CartItem {
  menu_item_id: string;
  name: string;
  price: number;
  quantity: number;
  notes?: string;
  variant_id?: string | null;
  modifier_ids?: string[];
}
