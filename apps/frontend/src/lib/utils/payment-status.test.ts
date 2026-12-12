import { describe, it, expect } from 'vitest';

import {
  isOrderSettled,
  isPaymentSettled,
  paymentBadgeLabel,
} from './payment-status';

describe('isPaymentSettled', () => {
  it('treats paid as settled', () => {
    expect(isPaymentSettled('paid')).toBe(true);
  });

  it('treats paid_pending (offline cash / awaiting confirmation) as settled', () => {
    expect(isPaymentSettled('paid_pending')).toBe(true);
  });

  it('is case insensitive', () => {
    expect(isPaymentSettled('PAID')).toBe(true);
    expect(isPaymentSettled('Paid_Pending')).toBe(true);
  });

  it('rejects partial / pending / unpaid states', () => {
    expect(isPaymentSettled('unpaid')).toBe(false);
    expect(isPaymentSettled('pending')).toBe(false);
    expect(isPaymentSettled('partially_paid')).toBe(false);
    expect(isPaymentSettled('refunded')).toBe(false);
  });

  it('handles null / undefined / empty', () => {
    expect(isPaymentSettled(null)).toBe(false);
    expect(isPaymentSettled(undefined)).toBe(false);
    expect(isPaymentSettled('')).toBe(false);
  });
});

describe('isOrderSettled', () => {
  it('reads payment_status off the order object', () => {
    expect(isOrderSettled({ payment_status: 'paid' })).toBe(true);
    expect(isOrderSettled({ payment_status: 'paid_pending' })).toBe(true);
    expect(isOrderSettled({ payment_status: 'unpaid' })).toBe(false);
    expect(isOrderSettled(null)).toBe(false);
    expect(isOrderSettled(undefined)).toBe(false);
    expect(isOrderSettled({})).toBe(false);
  });
});

describe('paymentBadgeLabel', () => {
  it('returns PAID for both paid and paid_pending so offline parity holds', () => {
    expect(paymentBadgeLabel('paid')).toBe('PAID');
    expect(paymentBadgeLabel('paid_pending')).toBe('PAID');
  });

  it('returns PENDING for partial / pending states', () => {
    expect(paymentBadgeLabel('pending')).toBe('PENDING');
    expect(paymentBadgeLabel('partially_paid')).toBe('PENDING');
  });

  it('returns UNPAID by default', () => {
    expect(paymentBadgeLabel('unpaid')).toBe('UNPAID');
    expect(paymentBadgeLabel(null)).toBe('UNPAID');
    expect(paymentBadgeLabel('')).toBe('UNPAID');
  });
});
