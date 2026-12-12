// Capacitor native lifecycle wiring.
//
// Call `initNative()` once from the app entry point when running inside a
// Capacitor context (`Capacitor.isNativePlatform() === true`). It listens for
// two OS events and feeds them into the sync engine:
//
//   - `appStateChange.isActive = true`  → user brought the app to the foreground
//   - `networkStatusChange.connected`   → device regained network access
//
// Both events are treated as "please drain the outbox now" signals — the engine
// itself is idempotent and lock-guarded so duplicate calls are harmless.

import { App } from '@capacitor/app';
import { Network } from '@capacitor/network';

import { triggerDrain } from '$lib/offline/sync/engine';

/**
 * Register Capacitor App + Network lifecycle listeners.
 * Safe to call multiple times — each call replaces the previous listeners.
 */
export function initNative(): void {
  App.addListener('appStateChange', ({ isActive }) => {
    if (isActive) triggerDrain('cap:foreground');
  });

  Network.addListener('networkStatusChange', (status) => {
    if (status.connected) triggerDrain('cap:online');
  });
}
