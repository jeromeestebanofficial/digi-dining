import { describe, expect, it } from 'vitest';
import { canonicalUnitSymbol, getKnownConversionFactor } from './unit-conversion';

describe('canonicalUnitSymbol', () => {
  it('normalizes milliliter aliases to mL', () => {
    expect(canonicalUnitSymbol('ml')).toBe('mL');
    expect(canonicalUnitSymbol('mL')).toBe('mL');
    expect(canonicalUnitSymbol('ML')).toBe('mL');
    expect(canonicalUnitSymbol('Ml')).toBe('mL');
  });

  it('normalizes liter single-letter to L', () => {
    expect(canonicalUnitSymbol('l')).toBe('L');
    expect(canonicalUnitSymbol('L')).toBe('L');
  });

  it('leaves other symbols unchanged', () => {
    expect(canonicalUnitSymbol('kg')).toBe('kg');
    expect(canonicalUnitSymbol('pc')).toBe('pc');
  });
});

describe('getKnownConversionFactor', () => {
  it('L → mL: 1000 mL per 1 L (cooking oil case)', () => {
    expect(getKnownConversionFactor('L', 'mL')).toBe(1000);
    expect(getKnownConversionFactor('L', 'ml')).toBe(1000);
  });

  it('cost per mL = cost per L / factor → 5 / 1000 = 0.005', () => {
    const costPerL = 5;
    const f = getKnownConversionFactor('L', 'mL')!;
    expect(costPerL / f).toBeCloseTo(0.005, 6);
  });

  it('uses inverse when only reverse edge exists in table', () => {
    // Table has mL→L = 0.001; inverse gives 1000 L→mL equivalent
    expect(getKnownConversionFactor('L', 'mL')).toBe(1000);
  });

  it('mL → L: 0.001 L per mL', () => {
    expect(getKnownConversionFactor('mL', 'L')).toBe(0.001);
  });
});
