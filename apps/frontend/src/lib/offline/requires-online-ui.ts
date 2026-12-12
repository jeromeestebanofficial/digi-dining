import { get } from 'svelte/store';
import { browser } from '$app/environment';
import { effectiveOffline } from '$lib/offline/sync-health';

export const REQUIRES_ONLINE_ATTR = 'data-requires-online';

function elementFromTarget(target: EventTarget | null): Element | null {
  if (!target) return null;
  if (target instanceof Element) return target;
  if (target instanceof Text && target.parentElement) return target.parentElement;
  return null;
}

function closestMarked(target: EventTarget | null): Element | null {
  const el = elementFromTarget(target);
  return el?.closest(`[${REQUIRES_ONLINE_ATTR}]`) ?? null;
}

/**
 * Toggles `html.app-effective-offline` and blocks clicks / activation keys on
 * `[data-requires-online]` while the app is effectively offline.
 */
export function installRequiresOnlineUi(): () => void {
  if (!browser) return () => {};

  const unsub = effectiveOffline.subscribe((offline) => {
    document.documentElement.classList.toggle('app-effective-offline', offline);
  });

  const onClickBlock = (e: MouseEvent) => {
    if (!get(effectiveOffline)) return;
    const hit = closestMarked(e.target);
    if (!hit) return;
    e.preventDefault();
    e.stopPropagation();
    e.stopImmediatePropagation();
  };

  const onKeyDown = (e: KeyboardEvent) => {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    if (!get(effectiveOffline)) return;
    const hit = closestMarked(e.target);
    if (!hit) return;
    e.preventDefault();
    e.stopPropagation();
    e.stopImmediatePropagation();
  };

  document.addEventListener('click', onClickBlock, true);
  document.addEventListener('keydown', onKeyDown, true);

  return () => {
    unsub();
    document.removeEventListener('click', onClickBlock, true);
    document.removeEventListener('keydown', onKeyDown, true);
    document.documentElement.classList.remove('app-effective-offline');
  };
}
