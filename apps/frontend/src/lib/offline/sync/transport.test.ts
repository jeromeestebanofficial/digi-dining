import { describe, expect, it } from 'vitest';
import { isPaymentsOutboxPath, resultForHttp404 } from './transport';

describe('isPaymentsOutboxPath', () => {
  it('detects payment API paths', () => {
    expect(isPaymentsOutboxPath('/v1/payments/cash')).toBe(true);
    expect(isPaymentsOutboxPath('/api/v1/payments/order/x/confirm')).toBe(true);
    expect(isPaymentsOutboxPath('/v1/orders/abc')).toBe(false);
    expect(isPaymentsOutboxPath('/v1/kds/queue')).toBe(false);
  });
});

describe('resultForHttp404', () => {
  it('returns fatal for payment paths so the engine dead-letters without 12 retries', () => {
    const r = resultForHttp404('/v1/payments/cash', {
      message: 'No query results for model [App\\Models\\Order]',
      error_code: 'not_found',
    });
    expect(r).toEqual({
      kind: 'fatal',
      httpStatus: 404,
      errorCode: 'not_found',
      message: 'No query results for model [App\\Models\\Order]',
    });
  });

  it('uses defaults when JSON body is empty', () => {
    const r = resultForHttp404('/v1/payments/cash', null);
    expect(r).toMatchObject({ kind: 'fatal', httpStatus: 404, errorCode: 'not_found' });
  });

  it('keeps non-payment 404 transient for parent-before-child recovery', () => {
    const r = resultForHttp404('/v1/orders/00000000-0000-0000-0000-000000000001/status', {
      message: 'Not found',
    });
    expect(r).toEqual({ kind: 'transient', message: 'HTTP 404' });
  });
});
