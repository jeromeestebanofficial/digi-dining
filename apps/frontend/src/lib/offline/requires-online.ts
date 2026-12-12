/**
 * Controls marked with `data-requires-online` are non-interactive while
 * `effectiveOffline` is true (see requires-online-ui.ts).
 *
 * Use `linkRequiresOnline()` for navigation targets that are not offline-first.
 */

/** App routes that remain usable without a live API (Dexie / outbox backed). */
const OFFLINE_FIRST_ROUTE_ROOTS = [
  '/point-of-sale',
  '/table-orders',
  '/orders',
  '/kds',
  '/sync-activity',
] as const;

/** True when the destination needs network (should be blocked offline). */
export function linkRequiresOnline(pathOrHref: string): boolean {
  let path = pathOrHref.split('?')[0]?.split('#')[0] ?? '';
  if (/^https?:\/\//i.test(path)) {
    try {
      path = new URL(path).pathname;
    } catch {
      /* keep raw path */
    }
  }
  if (!path.startsWith('/')) path = `/${path}`;
  const ok = OFFLINE_FIRST_ROUTE_ROOTS.some(
    (root) => path === root || path.startsWith(`${root}/`),
  );
  return !ok;
}
