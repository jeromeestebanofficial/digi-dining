import { api } from './api';

export interface SecurityFactor {
  key: string;
  label: string;
  detail: string;
  met: boolean;
  points: number;
}

export interface SecurityStatus {
  score: number;
  level: 'Excellent' | 'Good' | 'Fair' | 'At Risk';
  factors: SecurityFactor[];
  email_verified: boolean;
  failed_attempts: number;
  is_locked: boolean;
  locked_until: string | null;
  last_failed_at: string | null;
  last_login_at: string | null;
  session_count: number;
  session_timeout_enabled: boolean;
  session_timeout_minutes: number;
  // 2FA
  totp_enabled: boolean;
  totp_enabled_at: string | null;
  // PIN
  pin_set: boolean;
  pin_must_change: boolean;
  pin_locked: boolean;
  pin_locked_until: string | null;
}

export interface SessionItem {
  id: number;
  name: string;
  is_current: boolean;
  last_used_at: string | null;
  created_at: string | null;
  expires_at: string | null;
}

export interface SecuritySettingsPayload {
  session_timeout_enabled?: boolean;
  session_timeout_minutes?: number;
}

export interface PinStatus {
  pin_set: boolean;
  pin_must_change: boolean;
  pin_locked: boolean;
  pin_locked_until: string | null;
}

/**
 * PIN verification material for offline use. Returned only to owners/managers
 * by GET /v1/auth/security/pin/verify-material. See backend PinController for
 * the threat model and client-side cache lifecycle.
 */
export interface PinVerifyMaterialResponse {
  pin_hash: string;
  pin_must_change: boolean;
  pin_locked: boolean;
  pin_locked_until: string | null;
  hash_updated_at: string | null;
  max_failed: number;
  lockout_minutes: number;
  issued_at: string;
}

export interface ManagerPinVerifyBundleRow {
  user_id: number;
  name: string;
  pin_hash: string;
  pin_must_change: boolean;
  pin_locked: boolean;
  pin_locked_until: string | null;
}

export interface ManagerPinVerifyBundleResponse {
  users: ManagerPinVerifyBundleRow[];
  max_failed: number;
  lockout_minutes: number;
  issued_at: string;
}

export interface PinRecoveryRequestRow {
  id: string;
  status: string;
  branch_id: string;
  branch_name: string | null;
  requestor_user_id: number;
  requestor_name: string | null;
  requestor_role: string | null;
  created_at: string | null;
  resolved_at: string | null;
  reviewer_user_id: number | null;
  reviewer?: string | null;
}

export const securityService = {
  getStatus: () =>
    api.get<{ data: SecurityStatus }>('/v1/auth/security'),

  updateSettings: (payload: SecuritySettingsPayload) =>
    api.patch<{ message: string; data: Pick<SecurityStatus, 'session_timeout_enabled' | 'session_timeout_minutes'> }>(
      '/v1/auth/security/settings',
      payload,
    ),

  changePassword: (payload: {
    current_password: string;
    password: string;
    password_confirmation: string;
  }) => api.post<{ message: string }>('/v1/auth/security/change-password', payload),

  getSessions: () =>
    api.get<{ data: SessionItem[] }>('/v1/auth/security/sessions'),

  revokeOtherSessions: () =>
    api.delete<{ message: string; revoked_count: number }>('/v1/auth/security/sessions/others'),

  revokeSession: (tokenId: number) =>
    api.delete<{ message: string }>(`/v1/auth/security/sessions/${tokenId}`),

  // ── PIN ──────────────────────────────────────────────────────────────
  getPinStatus: () =>
    api.get<{ data: PinStatus }>('/v1/auth/security/pin'),

  /**
   * Retrieve offline PIN verify material (bcrypt hash + flags). Fails with
   * 403 for non-owner/manager roles and 410 when PIN has never been set.
   */
  getPinVerifyMaterial: () =>
    api.get<{ data: PinVerifyMaterialResponse }>('/v1/auth/security/pin/verify-material'),

  /** Owner/manager hashes for offline walk-over PIN checks (`payments.refund` OR `orders.void`). */
  getManagerPinVerifyBundle: () =>
    api.get<{ data: ManagerPinVerifyBundleResponse }>(
      '/v1/auth/security/pin/verify-material/managers',
    ),

  changePin: (payload: { current_pin: string; new_pin: string }) =>
    api.post<{ message: string }>('/v1/auth/security/pin/change', payload),

  resetPin: (payload: { current_password: string }) =>
    api.post<{ message: string }>('/v1/auth/security/pin/reset', payload),

  pinRecoveryEmailSend: () =>
    api.post<{
      message: string;
      data: { masked_email: string; expires_in_seconds: number };
    }>('/v1/auth/security/pin/recovery/email/send', {}),

  pinRecoveryEmailVerify: (payload: { otp: string }) =>
    api.post<{
      message: string;
      data: { recovery_token: string; expires_in_seconds: number };
    }>('/v1/auth/security/pin/recovery/email/verify', payload),

  pinRecoveryEmailComplete: (payload: {
    recovery_token: string;
    new_pin: string;
    new_pin_confirmation: string;
  }) => api.post<{ message: string }>('/v1/auth/security/pin/recovery/email/complete', payload),

  pinRecoveryManagerRequest: () =>
    api.post<{
      message: string;
      data: { id: string; status: string; created_at: string };
    }>('/v1/auth/security/pin/recovery/manager/request', {}),

  pinRecoveryManagerRequests: (branchId?: string) => {
    const q = branchId ? `?branch_id=${encodeURIComponent(branchId)}` : '';
    return api.get<{ data: PinRecoveryRequestRow[] }>(
      `/v1/auth/security/pin/recovery/manager/requests${q}`,
    );
  },

  pinRecoveryManagerRequestDetail: (id: string) =>
    api.get<{ data: PinRecoveryRequestRow }>(`/v1/auth/security/pin/recovery/manager/requests/${id}`),

  approvePinRecoveryRequest: (id: string, authorizer_pin: string) =>
    api.post<{ message: string; data: PinRecoveryRequestRow }>(
      `/v1/auth/security/pin/recovery/manager/requests/${id}/approve`,
      { authorizer_pin },
    ),

  rejectPinRecoveryRequest: (id: string, authorizer_pin: string) =>
    api.post<{ message: string; data: PinRecoveryRequestRow }>(
      `/v1/auth/security/pin/recovery/manager/requests/${id}/reject`,
      { authorizer_pin },
    ),

  // ── Email verification ────────────────────────────────────────────────
  resendVerificationEmail: () =>
    api.post<{ message: string }>('/v1/auth/resend-verification', {}),

  // ── 2FA ──────────────────────────────────────────────────────────────
  setup2fa: () =>
    api.get<{ secret: string; qr_code_uri: string; message: string }>('/v1/auth/security/2fa/setup'),

  enable2fa: (payload: { totp_code: string; recovery_codes_acknowledged: boolean }) =>
    api.post<{ message: string; recovery_codes: string[] }>('/v1/auth/security/2fa/enable', payload),

  disable2fa: (payload: { totp_code: string; current_password: string }) =>
    api.post<{ message: string }>('/v1/auth/security/2fa/disable', payload),

  regenerate2faRecoveryCodes: (payload: { totp_code: string; current_password: string }) =>
    api.post<{ message: string; recovery_codes: string[] }>('/v1/auth/security/2fa/recovery-codes/regenerate', payload),

  request2faRecoveryEmail: (payload: { email: string }) =>
    api.post<{ message: string; masked_email?: string }>('/v1/auth/2fa/recovery/email/request', payload),

  complete2faRecoveryEmail: (payload: { recovery_token: string }) =>
    api.post<{ message: string }>('/v1/auth/2fa/recovery/email/complete', payload),
};
