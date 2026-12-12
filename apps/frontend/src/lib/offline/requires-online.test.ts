import { describe, expect, it } from 'vitest';
import { linkRequiresOnline } from './requires-online';

describe('linkRequiresOnline', () => {
  it('allows offline-first POS and ops routes', () => {
    expect(linkRequiresOnline('/point-of-sale')).toBe(false);
    expect(linkRequiresOnline('/point-of-sale/history')).toBe(false);
    expect(linkRequiresOnline('/orders')).toBe(false);
    expect(linkRequiresOnline('/orders/abc')).toBe(false);
    expect(linkRequiresOnline('/table-orders')).toBe(false);
    expect(linkRequiresOnline('/kds')).toBe(false);
    expect(linkRequiresOnline('/sync-activity')).toBe(false);
    expect(linkRequiresOnline('/sync-activity/extra')).toBe(false);
  });

  it('requires online for dashboard and settings', () => {
    expect(linkRequiresOnline('/dashboard')).toBe(true);
    expect(linkRequiresOnline('/menus')).toBe(true);
    expect(linkRequiresOnline('/inventory')).toBe(true);
    expect(linkRequiresOnline('/settings/account')).toBe(true);
  });

  it('normalizes query, hash, and missing leading slash', () => {
    expect(linkRequiresOnline('/orders?x=1')).toBe(false);
    expect(linkRequiresOnline('/orders#tab')).toBe(false);
    expect(linkRequiresOnline('orders')).toBe(false);
    expect(linkRequiresOnline('menus')).toBe(true);
  });

  it('handles absolute URLs by pathname', () => {
    expect(linkRequiresOnline('https://tenant.example.com/point-of-sale')).toBe(false);
    expect(linkRequiresOnline('https://tenant.example.com/reports')).toBe(true);
  });
});
