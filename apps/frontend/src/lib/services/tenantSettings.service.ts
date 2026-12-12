import { api } from './api';

export const tenantSettingsService = {
  getAll: () => api.get<{ data: Record<string, string> }>('/v1/tenant-settings'),
  update: (settings: Record<string, string | null>) =>
    api.put<{ data: Record<string, string>; message: string }>('/v1/tenant-settings', { settings }),

  getBaseCurrency: () =>
    api.get<{ base_currency: string }>('/v1/tenant-settings/base-currency'),

  updateBaseCurrency: (base_currency: string) =>
    api.patch<{ message: string; base_currency: string }>('/v1/tenant-settings/base-currency', { base_currency }),
};
