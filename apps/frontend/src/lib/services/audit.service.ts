import { api } from '$lib/services/api';
import { normalizePaginated } from './pagination';

export interface AuditEntry {
  id: string;
  tenant_id: string | null;
  actor_type: 'user' | 'admin' | 'system';
  actor_id: string | null;
  actor_name: string | null;
  actor_email: string | null;
  actor_role: string | null;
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

export interface PaginatedAudit {
  data: AuditEntry[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export type AuditFilters = {
  event?: 'view' | 'create' | 'update' | 'delete' | '';
  actor_q?: string;
  action?: string;
  actor_id?: string;
  resource_type?: string;
  resource_id?: string;
  branch_id?: string;
  from?: string;
  to?: string;
  per_page?: number;
  page?: number;
};

export function normalizeAuditFilters(filters: AuditFilters = {}): AuditFilters {
  return {
    ...filters,
    actor_q: filters.actor_q?.trim() || undefined,
    action: filters.action?.trim() || undefined,
    actor_id: filters.actor_id?.trim() || undefined,
    resource_type: filters.resource_type?.trim() || undefined,
    resource_id: filters.resource_id?.trim() || undefined,
    branch_id: filters.branch_id?.trim() || undefined,
  };
}

function toQuery(filters: AuditFilters = {}): string {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (value === undefined || value === null || value === '') return;
    params.set(key, String(value));
  });
  const q = params.toString();
  return q ? `?${q}` : '';
}

export const auditService = {
  list: async (filters: AuditFilters = {}): Promise<PaginatedAudit> => {
    const res = await api.get<unknown>(`/v1/audit${toQuery(normalizeAuditFilters(filters))}`);
    return normalizePaginated<AuditEntry>(res);
  },

  exportCsv: async (filters: AuditFilters = {}): Promise<void> => {
    const blob = await api.getBlob(`/v1/audit/export${toQuery(normalizeAuditFilters(filters))}`);
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `audit-log-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-')}.csv`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  },
};

