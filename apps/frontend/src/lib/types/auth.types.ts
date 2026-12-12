// Authentication-related types

export interface AuthUser {
  id: number;
  name: string;
  job_title?: string | null;
  bio?: string | null;
  location?: string | null;
  email: string;
  phone?: string | null;
  role: UserRole;
  role_display?: string | null;
  tenant_id: string;
  tenant_name?: string | null;
  tenant_subdomain?: string | null;
  branch_subdomain?: string | null;
  branch_id: string | null;
  email_verified_at: string | null;
  is_active: boolean;
  created_at?: string | null;
  permissions?: string[];
  // Session inactivity timeout settings (from user_security_state)
  session_timeout_enabled?: boolean;
  session_timeout_minutes?: number;
}

export type UserRole = 'owner' | 'manager' | 'cashier' | 'staff';

export interface LoginPayload {
  email: string;
  password: string;
}

/** POST /v1/auth/register — aligns with `RegisterRequest` + payment / OTP tokens. */
export interface RegisterPayload {
  full_name: string;
  email: string;
  password: string;
  password_confirmation: string;
  verified_token: string;
  payment_token: string;
  agree_terms: boolean;
  business_name: string;
  branch_name: string;
  address: string;
  city: string;
  country: string;
  latitude: number;
  longitude: number;
  location_notes?: string | null;
  subdomain: string;
  plan_id: number;
  billing_cycle: 'monthly' | 'yearly';
  timezone: string;
  currency: string;
  phone?: string | null;
  branch_phone?: string | null;
  branch_email?: string | null;
}
