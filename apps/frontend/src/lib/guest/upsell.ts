import type { StorefrontCategory, StorefrontItem } from '$lib/stores/storefront.store';
import type { GuestCartLine } from './cart-lines';

/**
 * Suggest add-ons from the same categories as the cart (PRD-aligned upsell UX).
 */
export function suggestUpsellItems(
  categories: StorefrontCategory[],
  cartLines: GuestCartLine[],
  max = 8
): StorefrontItem[] {
  const inCart = new Set(cartLines.map((l) => l.menuItemId));
  const catIds = new Set<string>();
  for (const c of categories) {
    for (const it of c.items) {
      if (inCart.has(it.id)) catIds.add(c.id);
    }
  }
  const out: StorefrontItem[] = [];
  for (const c of categories) {
    if (!catIds.has(c.id)) continue;
    for (const it of c.items) {
      if (inCart.has(it.id)) continue;
      out.push(it);
      if (out.length >= max) return out;
    }
  }
  if (out.length < max) {
    for (const c of categories) {
      for (const it of c.items) {
        if (inCart.has(it.id)) continue;
        if (out.some((x) => x.id === it.id)) continue;
        out.push(it);
        if (out.length >= max) return out;
      }
    }
  }
  return out;
}
