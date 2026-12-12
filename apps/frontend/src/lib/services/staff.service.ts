import { api } from './api';

export interface StaffMember {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  role: string;
  role_id: string;
  branch_id: string | null;
  branch: string | null;
  is_active: boolean;
  last_login_at: string | null;
}

export interface StaffInvitation {
  id: string;
  email: string;
  role: string;
  branch: string;
  branch_id: string;
  invited_by: string;
  status: string;
  resend_count: number;
  expires_at: string;
  created_at: string;
}

export interface StaffRole {
  id: string;
  name: string;
  display_name: string;
}

export interface RolePermissionsRole extends StaffRole {
  permissions: string[];
}

export interface PermissionItem {
  name: string;
  group: string;
  description: string;
}

export interface PermissionOverride {
  name: string;
  granted: 0 | 1;
}

export interface StaffPermissionsResponse {
  user: { id: number; name: string; role: string };
  role_permissions: string[];
  overrides: PermissionOverride[];
  all_permissions: PermissionItem[];
}

function toArray<T>(value: unknown): T[] {
  return Array.isArray(value) ? (value as T[]) : [];
}

export async function getStaffRoles(): Promise<StaffRole[]> {
  const json = await api.get<{ data?: StaffRole[]; roles?: StaffRole[] }>('/v1/staff/roles');
  const payload =
    json.data ??
    json.roles ??
    [];

  return toArray<StaffRole>(payload);
}

export async function getStaffList(branchId?: string): Promise<StaffMember[]> {
  const params = branchId ? `?branch_id=${encodeURIComponent(branchId)}` : '';
  const json = await api.get<{ data: StaffMember[] }>(`/v1/staff${params}`);
  return json.data;
}

export async function inviteStaff(data: {
  email: string;
  role_id: string;
  branch_id: string;
}): Promise<{
  message: string;
  data: {
    id: string;
    email: string;
    status: string;
    expires_at: string;
    delivery_mode?: 'queued' | 'sent';
  };
}> {
  return api.post('/v1/staff/invite', data);
}

export async function getInvitations(): Promise<StaffInvitation[]> {
  const json = await api.get<{ data: StaffInvitation[] }>('/v1/staff/invitations');
  return json.data;
}

export async function resendInvitation(invitationId: string): Promise<{ message?: string; data?: { delivery_mode?: 'queued' | 'sent' } }> {
  return api.post(`/v1/staff/invitations/${invitationId}/resend`, {});
}

export async function deactivateStaff(userId: number): Promise<void> {
  await api.patch<{ message: string }>(`/v1/staff/${userId}/deactivate`, {});
}

export async function activateStaff(
  userId: number,
  authorizer_pin: string,
): Promise<{ message: string }> {
  return api.patch<{ message: string }>(`/v1/staff/${userId}/activate`, { authorizer_pin });
}

export async function resetStaffMemberPin(
  userId: number,
  authorizer_pin: string,
): Promise<{ message: string }> {
  return api.post<{ message: string }>(`/v1/staff/${userId}/reset-pin`, { authorizer_pin });
}

export async function transferStaff(userId: number, branchId: string): Promise<void> {
  await api.patch<{ message: string }>(`/v1/staff/${userId}/transfer`, { branch_id: branchId });
}

export async function updateStaffRole(userId: number, roleId: string): Promise<void> {
  await api.patch<{ message: string }>(`/v1/staff/${userId}/role`, { role_id: roleId });
}

export async function getStaffPermissions(userId: number): Promise<StaffPermissionsResponse> {
  const json = await api.get<{ data: StaffPermissionsResponse }>(`/v1/staff/${userId}/permissions`);
  return json.data;
}

export async function updateStaffPermissions(
  userId: number,
  overrides: PermissionOverride[],
): Promise<StaffPermissionsResponse> {
  const json = await api.put<{ data: StaffPermissionsResponse }>(`/v1/staff/${userId}/permissions`, { overrides });
  return json.data;
}

export interface RolePermissionsResponse {
  roles: RolePermissionsRole[];
  all_permissions: PermissionItem[];
}

export async function getRolePermissions(): Promise<RolePermissionsResponse> {
  const json = await api.get<{ data: RolePermissionsResponse }>('/v1/staff/roles/permissions');
  return json.data;
}

export async function updateRolePermissions(roleId: string, permissions: string[]): Promise<RolePermissionsRole> {
  const json = await api.put<{ data: RolePermissionsRole }>(
    `/v1/staff/roles/${encodeURIComponent(roleId)}/permissions`,
    { permissions },
  );
  return json.data;
}
