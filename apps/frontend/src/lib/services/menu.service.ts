import { api } from './api';
import type { Recipe } from '$lib/types';
import type { TaxRate } from '$lib/services/tax.service';

export interface MenuCategory {
  id: string;
  tenant_id: string;
  branch_id: string;
  name: string;
  description: string | null;
  image_path: string | null;
  sort_order: number;
  is_active: boolean;
  items_count?: number;
  items?: MenuItem[];
  deleted_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface MenuItem {
  id: string;
  tenant_id: string;
  branch_id: string;
  category_id: string;
  category?: MenuCategory;
  name: string;
  description: string | null;
  base_price: string;
  image_path: string | null;
  sku: string | null;
  is_active: boolean;
  is_out_of_stock: boolean;
  available_from: string | null;
  available_until: string | null;
  available_days: string[] | null;
  sort_order: number;
  tax_rate_id?: string | null;
  tax_group_id?: string | null;
  prep_station?: string | null;
  tax_rate?: TaxRate;
  recipes?: Recipe[];
  variants?: MenuItemVariant[];
  modifier_groups?: ModifierGroup[];
  deleted_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface MenuItemVariant {
  id: string;
  menu_item_id: string;
  name: string;
  /** Effective unit price (base + price_adjustment); kept in sync server-side. */
  price: string;
  /** Amount added to menu item base_price for this variant. */
  price_adjustment: string;
  sku: string | null;
  is_active: boolean;
  sort_order: number;
  recipe?: Recipe | null;
}

export interface Modifier {
  id: string;
  modifier_group_id: string;
  name: string;
  price_adjustment: string;
  is_active: boolean;
  sort_order: number;
}

export interface ModifierGroup {
  id: string;
  tenant_id: string;
  branch_id: string;
  name: string;
  is_required: boolean;
  min_selections: number;
  max_selections: number;
  sort_order: number;
  modifiers: Modifier[];
}

export interface CreateCategoryPayload {
  branch_id?: string;
  name: string;
  description?: string;
  image_path?: string | null;
  sort_order?: number;
  is_active?: boolean;
}

export type MenuRecipePayload = {
  yield_qty?: number;
  yield_unit?: string;
  instructions?: string;
  lines: {
    catalog_item_id: string;
    quantity: number;
    unit: string;
    wastage_pct?: number;
    sort_order?: number;
  }[];
};

export interface CreateItemPayload {
  branch_id?: string;
  category_id: string;
  name: string;
  description?: string;
  base_price: number;
  image_path?: string;
  sku?: string;
  is_active?: boolean;
  is_out_of_stock?: boolean;
  available_from?: string;
  available_until?: string;
  available_days?: string[];
  sort_order?: number;
  tax_rate_id?: string | null;
  tax_group_id?: string | null;
  prep_station?: string | null;
  recipe?: MenuRecipePayload;
  variants?: {
    id?: string;
    name: string;
    price_adjustment: number;
    sku?: string;
    is_active?: boolean;
    recipe?: MenuRecipePayload;
  }[];
}

export interface CreateModifierGroupPayload {
  branch_id?: string;
  name: string;
  is_required?: boolean;
  min_selections?: number;
  max_selections?: number;
  sort_order?: number;
  modifiers?: { name: string; price_adjustment: number; is_active?: boolean }[];
}

export const menuService = {
  // ── Categories ────────────────────────────────────────────────────────
  getCategories: (branchId?: string, withItems = false) => {
    const qs = new URLSearchParams();
    if (branchId) qs.set('branch_id', branchId);
    if (withItems) qs.set('with_items', '1');
    const q = qs.toString();
    return api.get<{ data: MenuCategory[] }>(`/v1/menu/categories${q ? `?${q}` : ''}`);
  },

  createCategory: (payload: CreateCategoryPayload) =>
    api.post<{ data: MenuCategory }>('/v1/menu/categories', payload),

  updateCategory: (id: string, payload: Partial<CreateCategoryPayload>) =>
    api.put<{ data: MenuCategory }>(`/v1/menu/categories/${id}`, payload),

  deleteCategory: (id: string) =>
    api.delete<{ message: string }>(`/v1/menu/categories/${id}`),

  reorderCategories: (items: { id: string; sort_order: number }[]) =>
    api.post<{ message: string }>('/v1/menu/categories/reorder', { items }),

  // ── Items ─────────────────────────────────────────────────────────────
  getItems: (params?: {
    branchId?: string;
    categoryId?: string;
    /** Eager-load variants + modifier groups in one response (POS / full menu). */
    full?: boolean;
    /** Comma-separated: variants, modifier_groups, recipes (BOM for PO / costing) */
    include?: string;
  }) => {
    const qs = new URLSearchParams();
    if (params?.branchId) qs.set('branch_id', params.branchId);
    if (params?.categoryId) qs.set('category_id', params.categoryId);
    if (params?.full) qs.set('full', '1');
    if (params?.include) qs.set('include', params.include);
    const q = qs.toString();
    return api.get<{ data: MenuItem[] }>(`/v1/menu/items${q ? `?${q}` : ''}`);
  },

  getItem: (id: string) =>
    api.get<{ data: MenuItem }>(`/v1/menu/items/${id}`),

  createItem: (payload: CreateItemPayload) =>
    api.post<{ data: MenuItem }>('/v1/menu/items', payload),

  updateItem: (id: string, payload: Partial<CreateItemPayload>) =>
    api.put<{ data: MenuItem }>(`/v1/menu/items/${id}`, payload),

  deleteItem: (id: string) =>
    api.delete<{ message: string }>(`/v1/menu/items/${id}`),

  toggleItem: (id: string, field: 'is_active' | 'is_out_of_stock') =>
    api.patch<{ data: MenuItem }>(`/v1/menu/items/${id}/toggle`, { field }),

  bulkToggle: (ids: string[], field: 'is_active' | 'is_out_of_stock', value: boolean) =>
    api.post<{ message: string }>('/v1/menu/items/bulk-toggle', { ids, field, value }),

  attachModifierGroup: (itemId: string, modifierGroupId: string, sortOrder = 0) =>
    api.post<{ data: MenuItem }>(`/v1/menu/items/${itemId}/modifier-groups`, {
      modifier_group_id: modifierGroupId,
      sort_order: sortOrder,
    }),

  detachModifierGroup: (itemId: string, groupId: string) =>
    api.delete<{ message: string }>(`/v1/menu/items/${itemId}/modifier-groups/${groupId}`),

  // ── Modifier Groups ───────────────────────────────────────────────────
  getModifierGroups: (branchId?: string) =>
    api.get<{ data: ModifierGroup[] }>(`/v1/menu/modifier-groups${branchId ? `?branch_id=${branchId}` : ''}`),

  getModifierGroup: (id: string) =>
    api.get<{ data: ModifierGroup }>(`/v1/menu/modifier-groups/${id}`),

  createModifierGroup: (payload: CreateModifierGroupPayload) =>
    api.post<{ data: ModifierGroup }>('/v1/menu/modifier-groups', payload),

  updateModifierGroup: (id: string, payload: Partial<CreateModifierGroupPayload>) =>
    api.put<{ data: ModifierGroup }>(`/v1/menu/modifier-groups/${id}`, payload),

  deleteModifierGroup: (id: string) =>
    api.delete<{ message: string }>(`/v1/menu/modifier-groups/${id}`),

  addModifier: (groupId: string, payload: { name: string; price_adjustment: number; is_active?: boolean }) =>
    api.post<{ data: Modifier }>(`/v1/menu/modifier-groups/${groupId}/modifiers`, payload),

  updateModifier: (groupId: string, modifierId: string, payload: { name?: string; price_adjustment?: number; is_active?: boolean }) =>
    api.put<{ data: Modifier }>(`/v1/menu/modifier-groups/${groupId}/modifiers/${modifierId}`, payload),

  deleteModifier: (groupId: string, modifierId: string) =>
    api.delete<{ message: string }>(`/v1/menu/modifier-groups/${groupId}/modifiers/${modifierId}`),

  // ── Media Upload ──────────────────────────────────────────────────────
  uploadImage: (file: File) => {
    const form = new FormData();
    form.append('image', file);
    // Image uploads can exceed the default API timeout on slower networks.
    return api.postForm<{ path: string; url: string }>('/v1/menu/upload-image', form, 60_000);
  },

  deleteImage: (path: string) =>
    api.delete<{ message: string }>('/v1/menu/delete-image', { data: { path } }),
};
