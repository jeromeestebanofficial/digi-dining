// Capacitor BackgroundFetch wiring.
//
// `initBackgroundSync()` registers a background task that drains the outbox on
// Android's Doze maintenance windows (minimum 15-minute interval is the OS floor;
// the actual interval is OS-controlled). The 25-second budget is conservative —
// Android imposes a hard timeout on background tasks and we must call finish()
// before it fires or the OS deprioritises the app.
//
// On iOS (future), the same plugin fires opportunistically with no guarantees;
// the behaviour degrades gracefully to "best-effort" which is acceptable because
// the foreground drain (via network/focus events) is the primary path.

import { BackgroundFetch } from '@transistorsoft/capacitor-background-fetch';

import { drainOnce } from '$lib/offline/sync/engine';

const DRAIN_MAX_OPS = 25;
const DRAIN_BUDGET_MS = 25_000;

/**
 * Register the background fetch task with a 15-minute minimum interval.
 * Call once from the app entry point when `Capacitor.isNativePlatform()` is true.
 */
export async function initBackgroundSync(): Promise<void> {
  const status = await BackgroundFetch.configure(
    {
      minimumFetchInterval: 15, // minutes (Android/iOS OS floor)
      stopOnTerminate: false,   // keep running after app is swiped away
      startOnBoot: true,        // re-register after device reboot
      requiredNetworkType: BackgroundFetch.NETWORK_TYPE_ANY,
    },
    async (taskId: string) => {
      try {
        await drainOnce({
          maxOps: DRAIN_MAX_OPS,
          budgetMs: DRAIN_BUDGET_MS,
          reason: 'cap:background-fetch',
        });
      } finally {
        // finish() MUST be called regardless of outcome; failure to do so
        // trains the OS to consider the app "broken" and stops future wakes.
        await BackgroundFetch.finish(taskId);
      }
    },
    async (taskId: string) => {
      // Timeout handler — called when the OS is reclaiming time budget.
      // We have no remaining time to drain; finish immediately.
      await BackgroundFetch.finish(taskId);
    },
  );

  if (status !== BackgroundFetch.STATUS_AVAILABLE) {
    console.warn('[capacitor/background] BackgroundFetch not available (status=' + status + ')');
  }
}
