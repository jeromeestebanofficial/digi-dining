/**
 * Canonical unit symbols match backend `UnitService` seeds and `KNOWN_CONVERSIONS` keys.
 * Aliases (e.g. ml → mL) fix cost/conversion when selects or APIs use inconsistent casing.
 */

export const KNOWN_CONVERSIONS: Record<string, Record<string, number>> = {
  kg: { g: 1000, mg: 1000000, lb: 2.20462, oz: 35.274 },
  g: { kg: 0.001, mg: 1000, oz: 0.035274, lb: 0.00220462 },
  mg: { g: 0.001, kg: 0.000001 },
  lb: { oz: 16, g: 453.592, kg: 0.453592 },
  oz: { g: 28.3495, lb: 0.0625, kg: 0.0283495 },
  L: { mL: 1000, gal: 0.264172, cup: 4.22675 },
  mL: { L: 0.001 },
  gal: { L: 3.78541, mL: 3785.41, cup: 16 },
  cup: { mL: 236.588, L: 0.236588, tbsp: 16, tsp: 48 },
  tbsp: { mL: 14.787, tsp: 3 },
  tsp: { mL: 4.929, tbsp: 0.333333 },
  dz: { pc: 12 },
  pc: { dz: 0.083333 },
};

/** Map UI/API variants to the same key as `KNOWN_CONVERSIONS` / backend units. */
export function canonicalUnitSymbol(symbol: string): string {
  const s = (symbol ?? '').trim();
  if (!s) return s;
  // Milliliter: accept ml, mL, Ml, ML (case-insensitive "ml")
  if (s.length === 2 && /^ml$/i.test(s)) {
    return 'mL';
  }
  // Liter as single letter only (avoid touching "lb", "oz", etc.)
  if (s.length === 1 && /^l$/i.test(s)) {
    return 'L';
  }
  return s;
}

/**
 * How many `to` units are in one `from` unit (e.g. 1 L → 1000 mL → 1000).
 * Used as: cost_per_purchase_unit / factor = cost per usage unit.
 */
export function getKnownConversionFactor(from: string, to: string): number | null {
  const f = canonicalUnitSymbol(from);
  const t = canonicalUnitSymbol(to);
  if (f === t) {
    return 1;
  }
  const direct = KNOWN_CONVERSIONS[f]?.[t];
  if (direct != null) {
    return direct;
  }
  const rev = KNOWN_CONVERSIONS[t]?.[f];
  if (rev != null && rev !== 0) {
    return 1 / rev;
  }
  return null;
}
