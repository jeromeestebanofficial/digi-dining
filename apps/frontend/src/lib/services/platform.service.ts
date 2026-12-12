import { platformApi, setPlatformToken, clearPlatformToken } from './platform-api';
import { normalizePaginated } from './pagination';

export interface PlatformAdmin {
  id: string;
  name: string;
  email: string;
  last_login_at?: string | null;
  totp_enabled?: boolean;
  roles?: Array<{ id: number; slug: string; name: string }>;
  permissions?: string[];
}

export interface PlatformTenant {
  id: string;
  name: string;
  slug: string;
  subdomain: string;
  email: string;
  country: string;
  is_active: boolean;
  created_at: string;
  branches_count?: number;
  users_count?: number;
  subscription?: PlatformSubscription | null;
}

export interface PlatformPlan {
  id: number;
  name: string;
  slug: string;
  price_monthly: number;
  price_yearly: number;
  currency: string;
  trial_days?: number | null;
  features?: unknown;
  max_branches?: number | null;
  max_users?: number | null;
  stripe_price_id_monthly?: string | null;
  stripe_price_id_yearly?: string | null;
  is_active?: boolean;
  sort_order?: number;
  subscriptions_count?: number;
}

export interface PlatformAuditEntry {
  id: string;
  tenant_id: string | null;
  actor_type: 'admin' | 'user' | 'system';
  actor_id: string | null;
  action: string;
  resource_type: string;
  resource_id: string | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  metadata: Record<string, unknown> | null;
  ip_address: string | null;
  user_agent: string | null;
  created_at: string;
}

export interface PlatformSubscription {
  id: string;
  tenant_id: string;
  plan_id: number;
  status: string;
  current_period_start?: string | null;
  current_period_end?: string | null;
  trial_ends_at?: string | null;
  grace_period_ends_at?: string | null;
  cancel_at_period_end?: boolean;
  manually_overridden?: boolean;
  override_note?: string | null;
  plan?: PlatformPlan | null;
}

export interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface TimeseriesPoint {
  date: string;
  value: number;
}

export interface PlatformMetrics {
  tenants: {
    total: number;
    active: number;
    inactive: number;
    signups_range: number;
    signups_by_day: Array<{ date: string; count: number }>;
    growth_rate: number;
  };
  subscriptions: {
    by_status: Record<string, number>;
    by_plan: Record<string, number>;
  };
  revenue: {
    source: 'none' | 'invoices_table';
    note?: string;
    mrr?: number;
    total_rev?: number;
    avg_order_value?: number;
    timeseries?: TimeseriesPoint[];
  };
  transactions: {
    total: number;
    avg_order_value: number;
    timeseries: TimeseriesPoint[];
  };
  users: {
    total: number;
    active: number;
    new_in_range: number;
    timeseries: TimeseriesPoint[];
  };
  range: { from: string; to: string; interval: string };
}

export interface PlatformTenantUser {
  id: number;
  tenant_id: string;
  name: string;
  email: string;
  phone?: string | null;
  is_active: boolean;
  last_login_at?: string | null;
  created_at: string;
  role?: { id: number; name: string; slug?: string } | null;
  branch?: { id: number; name: string } | null;
}

export interface PlatformFeedbackReport {
  id: string;
  tenant_id: string;
  user_id: string;
  type: string;
  description: string;
  severity: string | null;
  metadata: Record<string, unknown> | null;
  status: string;
  created_at: string;
  updated_at: string;
  tenant?: { id: string; name: string; subdomain: string; slug?: string } | null;
  submitter?: unknown;
}

export interface PlatformRegistrationWhitelistEntry {
  id: string;
  email: string;
  job_title: string;
  branch_band: string;
  pain_point: string;
  status: string;
  invite_expires_at: string | null;
  invite_sent_at: string | null;
  used_at: string | null;
  reviewed_at: string | null;
  reviewed_by_platform_admin_id: string | null;
  created_at: string;
  updated_at: string;
}

export interface ImpersonationLogRecord {
  id: string;
  admin_id: string;
  tenant_id: string;
  target_user_id: number;
  reason: string | null;
  ip_address: string;
  started_at: string;
  ended_at: string | null;
  admin?: { id: string; name: string; email: string };
  tenant?: { id: string; name: string; subdomain: string };
  target_user?: { id: number; name: string; email: string; tenant_id: string };
}

export interface PlatformAiTextSettings {
  has_openrouter_api_key: boolean;
  masked_openrouter_api_key: string | null;
  selected_model: string;
  available_models: Array<{ id: string; label: string }>;
}

export const platformService = {
  // ── Auth ───────────────────────────────────────────────────────
  async login(email: string, password: string, totpCode?: string) {
    const body: Record<string, string> = { email, password };
    if (totpCode) body.totp_code = totpCode;
    const res = await platformApi.post<{
      token: string;
      expires_at: string;
      admin: PlatformAdmin;
    }>('/v1/platform/login', body);
    setPlatformToken(res.token);
    return res;
  },
  logout:    () => platformApi.post<void>('/v1/platform/logout').finally(clearPlatformToken),
  me:        () => platformApi.get<{ admin: PlatformAdmin }>('/v1/platform/me'),

  // ── Account security ───────────────────────────────────────────
  changePassword: (currentPassword: string, newPassword: string, newPasswordConfirmation: string) =>
    platformApi.post<{ message: string }>('/v1/platform/account/change-password', {
      current_password: currentPassword,
      new_password: newPassword,
      new_password_confirmation: newPasswordConfirmation,
    }),
  logoutAllDevices: () =>
    platformApi.post<{ message: string; tokens_revoked: number }>('/v1/platform/account/logout-all-devices'),

  // ── 2FA (TOTP) ─────────────────────────────────────────────────
  setup2FA: () =>
    platformApi.get<{ secret: string; qr_code_uri: string; message: string }>('/v1/platform/2fa/setup'),
  enable2FA: (totpCode: string) =>
    platformApi.post<{ message: string }>('/v1/platform/2fa/enable', { totp_code: totpCode }),
  disable2FA: (totpCode: string) =>
    platformApi.post<{ message: string }>('/v1/platform/2fa/disable', { totp_code: totpCode }),
  getAiTextSettings: () =>
    platformApi.get<PlatformAiTextSettings>('/v1/platform/settings/ai-text'),
  updateAiTextSettings: (selectedModel: string, openrouterApiKey?: string) => {
    const payload: Record<string, unknown> = {
      selected_model: selectedModel,
    };
    if (typeof openrouterApiKey === 'string' && openrouterApiKey.trim() !== '') {
      payload.openrouter_api_key = openrouterApiKey.trim();
    }

    return platformApi.put<{ message: string } & PlatformAiTextSettings>('/v1/platform/settings/ai-text', payload);
  },

  // ── Tenants ────────────────────────────────────────────────────
  listTenants: (params: { q?: string; is_active?: string; sort?: string; dir?: 'asc' | 'desc'; per_page?: number; page?: number } = {}) => {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    });
    const suffix = qs.toString() ? `?${qs}` : '';
    return platformApi.get<unknown>(`/v1/platform/tenants${suffix}`).then((res) => normalizePaginated<PlatformTenant>(res));
  },
  showTenant:       (id: string) => platformApi.get<{ tenant: PlatformTenant }>(`/v1/platform/tenants/${id}`),
  activateTenant:   (id: string) => platformApi.patch<{ tenant: PlatformTenant }>(`/v1/platform/tenants/${id}/activate`),
  deactivateTenant: (id: string) => platformApi.patch<{ tenant: PlatformTenant }>(`/v1/platform/tenants/${id}/deactivate`),

  // ── Tenant users ───────────────────────────────────────────────
  listTenantUsers: (
    tenantId: string,
    params: { q?: string; is_active?: string; per_page?: number; page?: number } = {},
  ) => {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    });
    const suffix = qs.toString() ? `?${qs}` : '';
    return platformApi.get<unknown>(
      `/v1/platform/tenants/${tenantId}/users${suffix}`,
    ).then((res) => normalizePaginated<PlatformTenantUser>(res));
  },
  blockTenantUser: (tenantId: string, userId: number, reason: string) =>
    platformApi.patch<{ user: PlatformTenantUser; tokens_revoked: number }>(
      `/v1/platform/tenants/${tenantId}/users/${userId}/block`,
      { reason },
    ),
  unblockTenantUser: (tenantId: string, userId: number, reason: string) =>
    platformApi.patch<{ user: PlatformTenantUser }>(
      `/v1/platform/tenants/${tenantId}/users/${userId}/unblock`,
      { reason },
    ),

  // ── Subscription override ──────────────────────────────────────
  showSubscription:     (tenantId: string) =>
    platformApi.get<{ tenant_id: string; subscription: PlatformSubscription | null }>(`/v1/platform/tenants/${tenantId}/subscription`),
  overrideSubscription: (tenantId: string, payload: Record<string, unknown>) =>
    platformApi.patch<{ subscription: PlatformSubscription; stripe_sync: boolean; note: string }>(`/v1/platform/tenants/${tenantId}/subscription`, payload),

  // ── Plans ──────────────────────────────────────────────────────
  listPlans: (params: { is_active?: string; per_page?: number; page?: number } = {}) => {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    });
    const suffix = qs.toString() ? `?${qs}` : '';
    return platformApi.get<unknown>(`/v1/platform/plans${suffix}`).then((res) => normalizePaginated<PlatformPlan>(res));
  },
  showPlan:   (id: number)                          => platformApi.get<{ plan: PlatformPlan }>(`/v1/platform/plans/${id}`),
  createPlan: (payload: Record<string, unknown>)    => platformApi.post<{ plan: PlatformPlan }>(`/v1/platform/plans`, payload),
  updatePlan: (id: number, payload: Record<string, unknown>) =>
    platformApi.patch<{ plan: PlatformPlan }>(`/v1/platform/plans/${id}`, payload),

  // ── Feedback reports ───────────────────────────────────────────
  listFeedbackReports: (
    params: { tenant_id?: string; per_page?: number; page?: number } = {},
  ) => {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    });
    const suffix = qs.toString() ? `?${qs}` : '';
    return platformApi.get<unknown>(`/v1/platform/feedback-reports${suffix}`).then((res) => normalizePaginated<PlatformFeedbackReport>(res));
  },
  showFeedbackReport: (id: string) =>
    platformApi.get<{ data: PlatformFeedbackReport }>(`/v1/platform/feedback-reports/${id}`),
  resolveFeedbackReport: (id: string, status: 'new' | 'resolved' = 'resolved') =>
    platformApi.patch<{ data: PlatformFeedbackReport }>(`/v1/platform/feedback-reports/${id}/resolve`, { status }),

  listRegistrationWhitelist: (
    params: { status?: 'pending' | 'approved' | 'rejected'; per_page?: number; page?: number } = {},
  ) => {
    const qs = new URLSearchParams();
    if (params.status) qs.set('status', params.status);
    if (params.per_page != null) qs.set('per_page', String(params.per_page));
    if (params.page != null) qs.set('page', String(params.page));
    const suffix = qs.toString() ? `?${qs}` : '';
    return platformApi
      .get<unknown>(`/v1/platform/whitelist${suffix}`)
      .then((res) => normalizePaginated<PlatformRegistrationWhitelistEntry>(res));
  },
  approveRegistrationWhitelist: (id: string) =>
    platformApi.post<{ message: string; data: Record<string, unknown> }>(`/v1/platform/whitelist/${id}/approve`),
  rejectRegistrationWhitelist: (id: string) =>
    platformApi.post<{ message: string; data: Record<string, unknown> }>(`/v1/platform/whitelist/${id}/reject`),

  // ── Audit ──────────────────────────────────────────────────────
  listAudit: (
    params: {
      actor_type?: string; actor_id?: string; action?: string;
      resource_type?: string; resource_id?: string; tenant_id?: string;
      from?: string; to?: string; per_page?: number; page?: number;
    } = {},
  ) => {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    });
    const suffix = qs.toString() ? `?${qs}` : '';
    return platformApi.get<unknown>(`/v1/platform/audit${suffix}`).then((res) => normalizePaginated<PlatformAuditEntry>(res));
  },

  // ── Metrics ────────────────────────────────────────────────────
  metrics: (from?: string, to?: string, interval?: 'day' | 'week') => {
    const qs = new URLSearchParams();
    if (from) qs.set('from', from);
    if (to) qs.set('to', to);
    if (interval) qs.set('interval', interval);
    return platformApi.get<PlatformMetrics>(`/v1/platform/metrics${qs.toString() ? `?${qs}` : ''}`);
  },

  // ── Impersonation ──────────────────────────────────────────────
  listImpersonations: (params: { admin_id?: string; tenant_id?: string; active?: string; per_page?: number; page?: number } = {}) => {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    });
    const suffix = qs.toString() ? `?${qs}` : '';
    return platformApi.get<unknown>(`/v1/platform/impersonations${suffix}`).then((res) => normalizePaginated<ImpersonationLogRecord>(res));
  },
  activeImpersonation:  () => platformApi.get<{ log: ImpersonationLogRecord | null }>(`/v1/platform/impersonations/active`),
  startImpersonation:   (targetUserId: number, reason: string) =>
    platformApi.post<{ log: ImpersonationLogRecord; token: string; expires_at: string; target: Record<string, unknown> }>(`/v1/platform/impersonations`, { target_user_id: targetUserId, reason }),
  endImpersonation:     (logId: string) =>
    platformApi.post<{ log: ImpersonationLogRecord }>(`/v1/platform/impersonations/${logId}/end`),
};
