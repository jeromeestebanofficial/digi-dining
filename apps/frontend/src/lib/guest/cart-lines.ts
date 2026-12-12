import type { StorefrontItem, StorefrontModifier, StorefrontVariant } from '$lib/stores/storefront.store';

export type GuestCartLine = {
  id: string;
  menuItemId: string;
  name: string;
  quantity: number;
  /** Snapshot for display; server recalculates totals on submit. */
  unitPrice: number;
  currency: string;
  variantId: string | null;
  variantLabel: string | null;
  imagePath: string | null;
  /** Selected modifier IDs (server validates against menu). */
  modifierIds: string[];
  /** Human-readable add-ons for cart + receipts. */
  modifierSummary: string | null;
};

export function lineSubtotal(line: GuestCartLine): number {
  return Math.round(line.unitPrice * line.quantity * 100) / 100;
}

export function makeLineId(): string {
  if (typeof crypto !== 'undefined' && crypto.randomUUID) return crypto.randomUUID();
  return `ln_${Date.now()}_${Math.random().toString(36).slice(2, 9)}`;
}

export function priceForItem(item: StorefrontItem, variant: StorefrontVariant | null): number {
  if (!variant) return Number(item.base_price);
  const base = Number(item.base_price);
  const rawAdj = variant.price_adjustment;
  if (rawAdj !== undefined && rawAdj !== null && String(rawAdj) !== '') {
    const adj = Number(rawAdj);
    if (Number.isFinite(adj)) return Math.round((base + adj) * 100) / 100;
  }
  return Number(variant.price);
}

/** Find modifier by ID across all groups on an item. */
export function findModifierOnItem(
  item: StorefrontItem,
  modifierId: string
): { groupId: string; modifier: StorefrontModifier } | null {
  for (const g of item.modifier_groups) {
    const m = g.modifiers.find((x) => x.id === modifierId);
    if (m) return { groupId: g.id, modifier: m };
  }
  return null;
}

export function sumModifierAdjustments(item: StorefrontItem, modifierIds: string[]): number {
  let sum = 0;
  for (const id of modifierIds) {
    const hit = findModifierOnItem(item, id);
    if (hit) sum += Number(hit.modifier.price_adjustment);
  }
  return Math.round(sum * 100) / 100;
}

export function formatModifierSummary(item: StorefrontItem, modifierIds: string[]): string | null {
  if (modifierIds.length === 0) return null;
  const labels: string[] = [];
  for (const id of modifierIds) {
    const hit = findModifierOnItem(item, id);
    if (hit) labels.push(hit.modifier.name);
  }
  return labels.length ? labels.join(', ') : null;
}

export function displayItemFromPrice(item: StorefrontItem): number {
  const base = Number(item.base_price);
  if (item.variants.length === 0) return base;
  const variantPrices = item.variants.map((v) => priceForItem(item, v));
  return Math.min(base, ...variantPrices);
}

export function buildCartLine(
  item: StorefrontItem,
  currency: string,
  variant: StorefrontVariant | null,
  modifierIds: string[]
): GuestCartLine {
  const base = priceForItem(item, variant);
  const modExtra = sumModifierAdjustments(item, modifierIds);
  const unit = Math.round((base + modExtra) * 100) / 100;

  return {
    id: makeLineId(),
    menuItemId: item.id,
    name: item.name,
    quantity: 1,
    unitPrice: unit,
    currency,
    variantId: variant?.id ?? null,
    variantLabel: variant?.name ?? null,
    imagePath: item.image_path,
    modifierIds: [...modifierIds],
    modifierSummary: formatModifierSummary(item, modifierIds),
  };
}

/** Stable key so two lines merge in cart only when options match. */
export function lineMergeKey(line: GuestCartLine): string {
  const mods = [...line.modifierIds].sort().join('|');
  return `${line.menuItemId}|${line.variantId ?? ''}|${mods}|${line.unitPrice.toFixed(2)}`;
}
