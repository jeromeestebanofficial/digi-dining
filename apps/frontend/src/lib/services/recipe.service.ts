import { api } from './api';
import type { Recipe, RecipeCost, IngredientCostInfo } from '$lib/types';

export const recipeService = {
  getAll: (search?: string) => {
    const q = search ? `?search=${encodeURIComponent(search)}` : '';
    return api.get<{ data: Recipe[] }>(`/v1/recipes${q}`);
  },

  getById: (id: string) =>
    api.get<{ data: Recipe }>(`/v1/recipes/${id}`),

  create: (payload: {
    catalog_item_id?: string;
    menu_item_id?: string;
    menu_item_variant_id?: string;
    yield_qty?: number;
    yield_unit?: string;
    instructions?: string;
    lines?: {
      catalog_item_id: string;
      quantity: number;
      unit: string;
      wastage_pct?: number;
      sort_order?: number;
    }[];
  }) => api.post<{ message: string; data: Recipe }>('/v1/recipes', payload),

  update: (id: string, payload: Partial<{
    yield_qty: number;
    yield_unit: string;
    instructions: string;
    lines: {
      catalog_item_id: string;
      quantity: number;
      unit: string;
      wastage_pct?: number;
      sort_order?: number;
    }[];
  }>) => api.patch<{ message: string; data: Recipe }>(`/v1/recipes/${id}`, payload),

  delete: (id: string) =>
    api.delete<{ message: string }>(`/v1/recipes/${id}`),

  getCost: (id: string) =>
    api.get<{ data: RecipeCost }>(`/v1/recipes/${id}/cost`),

  getIngredientCosts: (catalogItemIds: string[]) =>
    api.post<{ data: Record<string, IngredientCostInfo> }>(
      '/v1/recipes/ingredient-costs',
      { catalog_item_ids: catalogItemIds }
    ),
};
