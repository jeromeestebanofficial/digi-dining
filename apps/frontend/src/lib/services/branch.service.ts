import { api } from './api';
import type { Branch, CreateBranchPayload, UpdateBranchPayload } from '$lib/types';

// CRUD operations for restaurant branches
export const branchService = {
  getAll:  () => api.get<{ data: Branch[] }>('/v1/branches'),
  getStaffTransferOptions: () => api.get<{ data: Branch[] }>('/v1/branches?scope=staff_transfer'),
  get:     (id: string) => api.get<{ data: Branch }>(`/v1/branches/${id}`),
  create:  (payload: CreateBranchPayload) => api.post<{ data: Branch; message: string }>('/v1/branches', payload),
  update:  (id: string, payload: UpdateBranchPayload) => api.put<{ data: Branch; message: string }>(`/v1/branches/${id}`, payload),
  delete:  (id: string, password?: string) =>
    api.delete<{ message: string }>(
      `/v1/branches/${id}`,
      password ? { data: { password } } : undefined,
    ),

  getSettings:    (id: string) => api.get<{ data: Record<string, string> }>(`/v1/branches/${id}/settings`),
  updateSettings: (id: string, settings: Record<string, string | null>) =>
    api.put<{ data: Record<string, string>; message: string }>(`/v1/branches/${id}/settings`, { settings }),
};
