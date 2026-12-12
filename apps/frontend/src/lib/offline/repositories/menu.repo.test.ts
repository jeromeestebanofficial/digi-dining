// @vitest-environment jsdom
import 'fake-indexeddb/auto';

import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('$app/environment', () => ({ browser: true }));

import { db } from '$lib/offline/db';
import { bulkUpsertCachedMenu } from './menu.repo';

describe('bulkUpsertCachedMenu merge', () => {
  afterEach(async () => {
    await db.menu.clear();
  });

  it('preserves variants and modifier_groups when a slim row omits those keys', async () => {
    await bulkUpsertCachedMenu([
      {
        id: 'item-1',
        branch_id: 'br-1',
        name: 'Burger',
        base_price: '10.00',
        variants: [{ id: 'v1', name: 'Large', price: '12.00', price_adjustment: '2.00' }],
        modifier_groups: [{ id: 'g1', name: 'Extras', modifiers: [], is_required: false, min_selections: 0, max_selections: 3, sort_order: 0, tenant_id: 't', branch_id: 'br-1' }],
      } as Record<string, unknown> & { id: string; branch_id: string },
    ]);

    await bulkUpsertCachedMenu([
      {
        id: 'item-1',
        branch_id: 'br-1',
        name: 'Burger',
        base_price: '11.00',
        is_out_of_stock: false,
      } as Record<string, unknown> & { id: string; branch_id: string },
    ]);

    const row = await db.menu.get('item-1');
    const p = row?.payload as Record<string, unknown> | undefined;
    expect(p?.base_price).toBe('11.00');
    expect(Array.isArray(p?.variants)).toBe(true);
    expect((p?.variants as unknown[]).length).toBe(1);
    expect(Array.isArray(p?.modifier_groups)).toBe(true);
  });

  it('does not resurrect relations when the server sends an explicit empty variants array', async () => {
    await bulkUpsertCachedMenu([
      {
        id: 'item-2',
        branch_id: 'br-1',
        name: 'Fries',
        variants: [{ id: 'vx', name: 'M', price: '5.00', price_adjustment: '0' }],
      } as Record<string, unknown> & { id: string; branch_id: string },
    ]);

    await bulkUpsertCachedMenu([
      {
        id: 'item-2',
        branch_id: 'br-1',
        name: 'Fries',
        variants: [],
      } as Record<string, unknown> & { id: string; branch_id: string },
    ]);

    const row = await db.menu.get('item-2');
    const p = row?.payload as Record<string, unknown> | undefined;
    expect(p?.variants).toEqual([]);
  });
});
