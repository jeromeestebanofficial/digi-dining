import { describe, it, expect } from 'vitest';

import { applyOccupancyIntentToTable } from './table-occupancy-intent';
import type { RestaurantTable } from '$lib/types/table.types';

function table(partial: Partial<RestaurantTable> & Pick<RestaurantTable, 'id'>): RestaurantTable {
  return {
    tenant_id: 'tn',
    branch_id: 'br',
    name: 'T',
    capacity: 4,
    is_active: true,
    active_qr_code: null,
    deleted_at: null,
    created_at: '2020-01-01T00:00:00Z',
    updated_at: '2020-01-01T00:00:00Z',
    active_session_count: 0,
    active_session: null,
    ...partial,
  };
}

describe('applyOccupancyIntentToTable', () => {
  it('forces occupied when intent is occupied and server says available', () => {
    const t = table({ id: '1', active_session_count: 0, active_session: null });
    const out = applyOccupancyIntentToTable(t, { desired: 'occupied', at: Date.now() });
    expect(out.active_session_count).toBeGreaterThanOrEqual(1);
    expect(out.active_session).not.toBeNull();
  });

  it('forces available when intent is available and server says occupied (grace window)', () => {
    const t = table({
      id: '1',
      active_session_count: 1,
      active_session: {
        id: 's1',
        status: 'active',
        opened_at: '2020-01-01T00:00:00Z',
        seat_timer_started_at: null,
        seat_timer_deadline_at: null,
      },
    });
    const out = applyOccupancyIntentToTable(t, { desired: 'available', at: Date.now() });
    expect(out.active_session_count).toBe(0);
    expect(out.active_session).toBeNull();
  });

  it('does not force available when intent is older than post-end grace (trust server occupied)', () => {
    const t = table({
      id: '1',
      active_session_count: 1,
      active_session: {
        id: 's1',
        status: 'active',
        opened_at: '2020-01-01T00:00:00Z',
        seat_timer_started_at: null,
        seat_timer_deadline_at: null,
      },
    });
    const out = applyOccupancyIntentToTable(t, {
      desired: 'available',
      at: Date.now() - 60_000,
    });
    expect(out.active_session_count).toBe(1);
    expect(out.active_session?.id).toBe('s1');
  });

  it('leaves table unchanged when server already matches intent', () => {
    const t = table({ id: '1', active_session_count: 1, active_session: null });
    const out = applyOccupancyIntentToTable(t, { desired: 'occupied', at: Date.now() });
    expect(out.active_session_count).toBe(1);
  });
});
