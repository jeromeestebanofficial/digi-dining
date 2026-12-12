import { describe, expect, it } from 'vitest';

import { validateTender } from './validate-tender';

describe('validateTender', () => {
  it('rejects empty / zero input as required', () => {
    const r = validateTender(0, 12.5);
    expect(r.ok).toBe(false);
    if (!r.ok) expect(r.reason).toBe('required');
  });

  it('rejects negative or non-finite values as required', () => {
    expect(validateTender(-1, 12.5).ok).toBe(false);
    expect(validateTender(Number.NaN, 12.5).ok).toBe(false);
    // Non-finite input is also treated as "required" (bad input), not
    // accepted — prevents a stray Infinity from skipping the min-due check.
    expect(validateTender(Number.POSITIVE_INFINITY, 12.5).ok).toBe(false);
  });

  it('rejects partial tender below remaining due', () => {
    const r = validateTender(10, 12.5);
    expect(r.ok).toBe(false);
    if (!r.ok) {
      expect(r.reason).toBe('too_low');
      expect(r.message).toMatch(/12\.50/);
    }
  });

  it('accepts exact tender with zero change', () => {
    const r = validateTender(12.5, 12.5);
    expect(r.ok).toBe(true);
    if (r.ok) {
      expect(r.tender).toBeCloseTo(12.5);
      expect(r.change).toBe(0);
    }
  });

  it('accepts overtender and returns change to two decimals', () => {
    const r = validateTender(20, 12.5);
    expect(r.ok).toBe(true);
    if (r.ok) {
      expect(r.tender).toBeCloseTo(20);
      expect(r.change).toBeCloseTo(7.5);
    }
  });

  it('tolerates sub-cent floating-point slack at the boundary', () => {
    // 12.499... should still count as covering 12.50 after FLOAT_EPSILON
    const r = validateTender(12.4995, 12.5);
    expect(r.ok).toBe(true);
  });

  it('treats negative remaining due as zero (no payment required)', () => {
    const r = validateTender(0.01, -5);
    expect(r.ok).toBe(true);
    if (r.ok) expect(r.change).toBeCloseTo(0.01);
  });
});
