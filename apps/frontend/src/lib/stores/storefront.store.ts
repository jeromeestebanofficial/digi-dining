import { writable } from 'svelte/store';

export interface StorefrontModifier {
  id: string;
  name: string;
  price_adjustment: string;
}

export interface StorefrontModifierGroup {
  id: string;
  name: string;
  is_required: boolean;
  min_selections: number;
  max_selections: number;
  modifiers: StorefrontModifier[];
}

export interface StorefrontVariant {
  id: string;
  name: string;
  price: string;
  /** When set, unit price is base_price + this adjustment. */
  price_adjustment?: string;
}

export interface StorefrontItem {
  id: string;
  name: string;
  description: string | null;
  base_price: string;
  image_path: string | null;
  variants: StorefrontVariant[];
  modifier_groups: StorefrontModifierGroup[];
}

export interface StorefrontCategory {
  id: string;
  name: string;
  description: string | null;
  image_path: string | null;
  items: StorefrontItem[];
}

export interface StorefrontBranch {
  id: string;
  name: string;
  subdomain: string;
  address: string;
  city: string;
  country: string;
  latitude: number | null;
  longitude: number | null;
  currency: string;
  categories: StorefrontCategory[];
}

export interface StorefrontTenant {
  name: string;
  slug: string;
  subdomain: string;
  logo_path: string | null;
  email: string;
  phone: string | null;
  country: string;
  currency: string;
}

export interface StorefrontData {
  tenant: StorefrontTenant;
  branches: StorefrontBranch[];
}

/** Non-null when the current page is on a valid tenant subdomain. */
export const storefrontData = writable<StorefrontData | null>(null);

/** The detected subdomain (set even before API validation). */
export const detectedSubdomain = writable<string | null>(null);

/** Optional detected branch subdomain from host (`{branch}.{tenant}.{apex}`). */
export const detectedBranchSubdomain = writable<string | null>(null);
