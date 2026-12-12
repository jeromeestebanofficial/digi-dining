// @vitest-environment jsdom
//
// Offline PIN verifier tests — mirror `PinController::verifyForAction` rules.
//
// Covers:
//   1. Laravel-format bcrypt hash (`$2y$...`) is accepted by the client.
//   2. Non-owner/manager roles are rejected with `role_forbidden`.
//   3. Missing verify-material (device never bootstrapped) → `not_bootstrapped`.
//   4. `pin_must_change` flag blocks offline verification.
//   5. Repeated wrong PIN eventually triggers the local lockout counter.
//   6. Server-supplied lockout wins over local counter.

import 'fake-indexeddb/auto';

import bcrypt from 'bcryptjs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('$app/environment', () => ({ browser: true }));

import { db } from '$lib/offline/db';
import {
  storePinVerifyMaterial,
  storePinOfflineState,
  loadPinOfflineState,
  storeManagerPinBundle,
} from './material-cache';
import { OfflinePinError, verifyPinOffline } from './verify';
import type { AuthUser } from '$lib/types';

function makeUser(role: AuthUser['role'] = 'manager'): AuthUser {
  return {
    id: 42,
    name: 'Manager Mia',
    email: 'mia@acme.test',
    role,
    tenant_id: 'tenant-1',
    branch_id: 'branch-1',
    email_verified_at: new Date().toISOString(),
    is_active: true,
  };
}

async function makeLaravelHash(pin: string): Promise<string> {
  // Generate a bcrypt hash with `$2b$` then rewrite prefix to `$2y$` to
  // simulate exactly what Laravel's default hasher produces.
  const h = await bcrypt.hash(pin, 10);
  return `$2y$${h.slice(4)}`;
}

beforeEach(async () => {
  await db.meta.clear();
  await db.outbox.clear();
  await db.audit.clear();
});

afterEach(async () => {
  await db.meta.clear();
});

describe('verifyPinOffline', () => {
  it('accepts a correct PIN against a Laravel $2y$ bcrypt hash', async () => {
    const user = makeUser('manager');
    const hash = await makeLaravelHash('123456');
    await storePinVerifyMaterial({
      user_id: user.id,
      pin_hash: hash,
      pin_must_change: false,
      pin_locked: false,
      pin_locked_until: null,
      hash_updated_at: new Date().toISOString(),
      max_failed: 5,
      lockout_minutes: 15,
      issued_at: new Date().toISOString(),
      cached_at: Date.now(),
    });

    const res = await verifyPinOffline(user, '123456');
    expect(res.ok).toBe(true);
  });

  it('rejects an incorrect PIN and increments the failure counter', async () => {
    const user = makeUser('manager');
    const hash = await makeLaravelHash('123456');
    await storePinVerifyMaterial({
      user_id: user.id,
      pin_hash: hash,
      pin_must_change: false,
      pin_locked: false,
      pin_locked_until: null,
      hash_updated_at: new Date().toISOString(),
      max_failed: 5,
      lockout_minutes: 15,
      issued_at: new Date().toISOString(),
      cached_at: Date.now(),
    });

    const res = await verifyPinOffline(user, '000000');
    expect(res.ok).toBe(false);
    expect(res.error).toBe('incorrect');

    const state = await loadPinOfflineState(user.id);
    expect(state.failed_attempts).toBe(1);
  });

  it('locks after `max_failed` consecutive wrong attempts', async () => {
    const user = makeUser('manager');
    const hash = await makeLaravelHash('123456');
    await storePinVerifyMaterial({
      user_id: user.id,
      pin_hash: hash,
      pin_must_change: false,
      pin_locked: false,
      pin_locked_until: null,
      hash_updated_at: new Date().toISOString(),
      max_failed: 3,
      lockout_minutes: 15,
      issued_at: new Date().toISOString(),
      cached_at: Date.now(),
    });

    let last = await verifyPinOffline(user, '000000');
    last = await verifyPinOffline(user, '000000');
    last = await verifyPinOffline(user, '000000');
    expect(last.ok).toBe(false);
    expect(last.error).toBe('locked');
    expect(last.locked_until_ms).toBeGreaterThan(Date.now());
  });

  it('rejects cashier sessions without refund or void permission', async () => {
    const cashier = makeUser('cashier');
    const res = await verifyPinOffline(cashier, '123456');
    expect(res.ok).toBe(false);
    expect(res.error).toBe('role_forbidden');
  });

  it('allows cashier with payments.refund permission via manager PIN bundle', async () => {
    const cashier = { ...makeUser('cashier'), permissions: ['payments.refund'] as string[] };
    const hash = await makeLaravelHash('654321');
    await storeManagerPinBundle({
      tenant_id: cashier.tenant_id,
      users: [
        {
          user_id: 99,
          name: 'Floor Manager',
          pin_hash: hash,
          pin_must_change: false,
          pin_locked: false,
          pin_locked_until: null,
        },
      ],
      max_failed: 5,
      lockout_minutes: 15,
      issued_at: new Date().toISOString(),
      cached_at: Date.now(),
    });

    const res = await verifyPinOffline(cashier, '654321');
    expect(res.ok).toBe(true);
  });

  it('returns not_bootstrapped when no material is cached', async () => {
    const user = makeUser('manager');
    const res = await verifyPinOffline(user, '123456');
    expect(res.ok).toBe(false);
    expect(res.error).toBe('not_bootstrapped');
  });

  it('blocks when pin_must_change is set', async () => {
    const user = makeUser('manager');
    const hash = await makeLaravelHash('123456');
    await storePinVerifyMaterial({
      user_id: user.id,
      pin_hash: hash,
      pin_must_change: true,
      pin_locked: false,
      pin_locked_until: null,
      hash_updated_at: new Date().toISOString(),
      max_failed: 5,
      lockout_minutes: 15,
      issued_at: new Date().toISOString(),
      cached_at: Date.now(),
    });

    const res = await verifyPinOffline(user, '123456');
    expect(res.ok).toBe(false);
    expect(res.error).toBe('must_change');
  });

  it('honours server-side lockout over local counter', async () => {
    const user = makeUser('manager');
    const hash = await makeLaravelHash('123456');
    const lockUntil = new Date(Date.now() + 60_000).toISOString();
    await storePinVerifyMaterial({
      user_id: user.id,
      pin_hash: hash,
      pin_must_change: false,
      pin_locked: true,
      pin_locked_until: lockUntil,
      hash_updated_at: new Date().toISOString(),
      max_failed: 5,
      lockout_minutes: 15,
      issued_at: new Date().toISOString(),
      cached_at: Date.now(),
    });
    await storePinOfflineState({
      user_id: user.id,
      failed_attempts: 0,
      locked_until_ms: null,
      last_failed_at_ms: null,
    });

    const res = await verifyPinOffline(user, '123456');
    expect(res.ok).toBe(false);
    expect(res.error).toBe('locked');
    expect(res.locked_until_ms).toBeDefined();
    expect(res.locked_until_ms).toBeGreaterThan(Date.now());
  });

  it('OfflinePinError carries the human message', () => {
    const err = new OfflinePinError({
      ok: false,
      error: 'incorrect',
      message: 'Incorrect PIN.',
    });
    expect(err.message).toBe('Incorrect PIN.');
    expect(err.error).toBe('incorrect');
  });
});
