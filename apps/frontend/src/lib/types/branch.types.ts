// Branch/location types

export type ExchangeRateStrategy = 'per_transaction' | 'daily_snapshot';

export interface Branch {
  id: string;
  tenant_id: string;
  subdomain?: string;
  name: string;
  address: string;
  city: string;
  country: string;
  latitude: number | null;
  longitude: number | null;
  location_notes?: string | null;
  timezone: string;
  currency: string;
  /** Null until the first order is placed; once set the currency is immutable. */
  currency_locked_at: string | null;
  exchange_rate_strategy: ExchangeRateStrategy;
  phone?: string;
  email?: string;
  is_active: boolean;
  operating_hours?: Record<string, DayHours> | null;
  created_at: string;
  updated_at: string;
}

export interface DayHours {
  is_open: boolean;
  open: string | null;
  close: string | null;
}

export interface CreateBranchPayload {
  name: string;
  address: string;
  city: string;
  country: string;
  latitude: number;
  longitude: number;
  location_notes?: string | null;
  timezone: string;
  currency: string;
  exchange_rate_strategy?: ExchangeRateStrategy;
  phone?: string;
  email?: string;
  is_active?: boolean;
  operating_hours?: Record<string, DayHours>;
}

export interface UpdateBranchPayload {
  name?: string;
  address?: string;
  city?: string;
  country?: string;
  latitude?: number;
  longitude?: number;
  location_notes?: string | null;
  timezone?: string;
  currency?: string;
  exchange_rate_strategy?: ExchangeRateStrategy;
  phone?: string | null;
  email?: string | null;
  is_active?: boolean;
  operating_hours?: Record<string, DayHours> | null;
}
