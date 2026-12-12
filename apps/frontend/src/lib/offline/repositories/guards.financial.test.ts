import { describe, expect, it } from 'vitest';

import type { CachedOrder } from '$lib/offline/db';

import {
  FINANCIAL_NET_EPSILON,
  netCapturedAmountFromOrderPayload,
  orderHasNetCapturedFunds,
  isOrderFinanciallyLocked,
} from './guards';

function co(payload: Record<string, unknown>): CachedOrder {
  return {
    uuid: 'o1',
    branch_id: 'b1',
    payload,
    version: 0,
    updated_at: 0,
  };
}

describe('financial order guards', () => {
  it('reads net captured from amount_paid string', () => {
    expect(netCapturedAmountFromOrderPayload({ amount_paid: '12.50' })).toBe(12.5);
    expect(orderHasNetCapturedFunds({ amount_paid: '0.0001' })).toBe(false);
  });

  it('treats tiny balances as unlocked (epsilon)', () => {
    expect(orderHasNetCapturedFunds({ amount_paid: String(FINANCIAL_NET_EPSILON / 2) })).toBe(false);
  });

  it('sums refundable_amount when payments present without amount_paid', () => {
    expect(
      orderHasNetCapturedFunds({
        payments: [
          {
            id: 'p1',
            status: 'paid',
            refundable_amount: '30.00',
            refunded_amount: '0',
            amount: '30',
          },
        ],
      }),
    ).toBe(true);
  });

  it('unlocks when payment_status is refunded even if amount_paid is stale', () => {
    const ord = co({
      payment_status: 'refunded',
      amount_paid: '10',
    });
    expect(isOrderFinanciallyLocked(ord)).toBe(false);
  });
});
