// Menu and menu item types

export interface MenuCategory {
  id: number;
  name: string;
  sort_order: number;
}

export interface MenuItem {
  id: number;
  name: string;
  description?: string;
  price: number;
  category_id: number;
  category?: MenuCategory;
  image_url?: string;
  is_available: boolean;
  branch_id?: number;
}

export interface CreateMenuItemPayload {
  name: string;
  description?: string;
  price: number;
  category_id: number;
  image_url?: string;
  branch_id?: number;
}
