import { api } from './api';
import type { AuthUser, LoginPayload, RegisterPayload } from '$lib/types';

export interface ProfilePayload {
  name?: string;
  phone?: string | null;
  job_title?: string | null;
  bio?: string | null;
  location?: string | null;
}

export interface ProfileResponse {
  message: string;
  data: AuthUser;
}

export const authService = {
  login:         (payload: LoginPayload)    => api.post<{ token: string; user: AuthUser }>('/v1/auth/login', payload),
  register:      (payload: RegisterPayload) => api.post<{ token: string; user: AuthUser }>('/v1/auth/register', payload),
  logout:        ()                         => api.post<void>('/v1/auth/logout', {}),
  me:            ()                         => api.get<{ user: AuthUser }>('/v1/auth/me'),
  getProfile:    ()                         => api.get<{ data: AuthUser }>('/v1/auth/profile'),
  updateProfile: (payload: ProfilePayload)  => api.patch<ProfileResponse>('/v1/auth/profile', payload),
};
