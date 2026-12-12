import { api } from './api';
import type { UnitConversion } from '$lib/types';

export interface StandardUnit {
    id: string;
    name: string;
    symbol: string;
    group: string;
    is_custom: boolean;
}

export interface UnitsResponse {
    units: StandardUnit[];
    conversions: UnitConversion[];
}

export const unitService = {
    getAll: () => api.get<{ data: UnitsResponse }>('/v1/inventory/units'),

    createConversion: (payload: {
        from_unit: string;
        to_unit: string;
        factor: number;
        catalog_item_id?: string;
        is_global?: boolean;
    }) => api.post<{ data: UnitConversion }>('/v1/inventory/units', payload),

    show: (id: string) => api.get<{ data: UnitConversion }>(`/v1/inventory/units/${id}`),

    update: (id: string, payload: {
        from_unit?: string;
        to_unit?: string;
        factor?: number;
    }) => api.patch<{ data: UnitConversion }>(`/v1/inventory/units/${id}`, payload),

    delete: (id: string) => api.delete(`/v1/inventory/units/${id}`),
};
