/// <reference lib="webworker" />
//
// Custom service worker for the offline-first PWA. Built by vite-plugin-pwa
// `injectManifest` — `self.__WB_MANIFEST` is replaced at build time with the precache list.
// `vite-pwa-sveltekit-integration.ts` applies SvelteKit-style
// glob/manifest rules so `index.html` (adapter-static SPA fallback) is included.
//
// Responsibilities:
//   1. Precache the app shell (built JS/CSS/HTML) — cache-first via Workbox precaching.
//   2. SPA navigation fallback for deep links / offline refresh (precached shell).
//   3. Optional cache-first for uncached images/fonts (bundled assets come from precache).
//   4. No SW caching for /api — API offline semantics live in Dexie + the page interceptor.
//   5. Background Sync wake-up — posts to clients so the in-page sync engine drains the outbox.
//
// Note: Outbox draining runs in-page (Dexie), not inside the SW.

import { precacheAndRoute, createHandlerBoundToURL } from 'workbox-precaching';
import { registerRoute, NavigationRoute } from 'workbox-routing';
import { CacheFirst, NetworkOnly } from 'workbox-strategies';
import { ExpirationPlugin } from 'workbox-expiration';
import { CacheableResponsePlugin } from 'workbox-cacheable-response';

declare const self: ServiceWorkerGlobalScope & { __WB_MANIFEST: Array<{ url: string; revision: string | null }> };

/** Must match `svelte.config.js` adapter-static `fallback` and `kitPwaIntegration({ adapterFallback: ... })` in `vite.config.ts`. */
const SPA_SHELL_PATH = 'index.html';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

precacheAndRoute(self.__WB_MANIFEST ?? []);

const navigationHandler = createHandlerBoundToURL(SPA_SHELL_PATH);
registerRoute(
  new NavigationRoute(navigationHandler, {
    denylist: [
      /^\/_app\//,
      /^\/api\//,
      /\.(?:js|mjs|css|woff2?|png|jpe?g|gif|svg|ico|webp|wasm|json|webmanifest)$/i,
    ],
  }),
);

registerRoute(
  ({ url }) =>
    url.origin === self.location.origin &&
    url.pathname.startsWith('/api/'),
  new NetworkOnly(),
);

registerRoute(
  ({ request }) => ['image', 'font'].includes(request.destination),
  new CacheFirst({
    cacheName: 'digidining-static',
    plugins: [
      new ExpirationPlugin({ maxEntries: 200, maxAgeSeconds: 30 * 24 * 60 * 60 }),
      new CacheableResponsePlugin({ statuses: [0, 200] }),
    ],
  }),
);

const SYNC_TAG = 'digidining-outbox-drain';
const PERIODIC_TAG = 'digidining-outbox-periodic';

type SyncEventLike = Event & { tag?: string; waitUntil(p: Promise<unknown>): void };

(self.addEventListener as (type: string, listener: (event: SyncEventLike) => void) => void)('sync', (event) => {
  if (event.tag === SYNC_TAG) {
    event.waitUntil(notifyClientsToDrain('sync'));
  }
});

(self.addEventListener as (type: string, listener: (event: SyncEventLike) => void) => void)(
  'periodicsync',
  (event) => {
    if (event.tag === PERIODIC_TAG) {
      event.waitUntil(notifyClientsToDrain('periodicsync'));
    }
  },
);

async function notifyClientsToDrain(reason: string): Promise<void> {
  const clients = await self.clients.matchAll({ includeUncontrolled: true, type: 'window' });
  for (const client of clients) {
    client.postMessage({ type: 'digidining:drain', reason });
  }
}

self.addEventListener('message', async (event) => {
  if (!event.data || typeof event.data !== 'object') return;
  if (event.data.type === 'digidining:register-periodic-sync') {
    try {
      const reg = (await self.registration) as ServiceWorkerRegistration & {
        periodicSync?: { register: (tag: string, opts: { minInterval: number }) => Promise<void> };
      };
      if (reg.periodicSync && typeof reg.periodicSync.register === 'function') {
        await reg.periodicSync.register(PERIODIC_TAG, { minInterval: 15 * 60 * 1000 });
      }
    } catch (err) {
      console.warn('[sw] periodicSync register failed', err);
    }
  }
});
