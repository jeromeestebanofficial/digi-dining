import { browser } from '$app/environment';
import { APP_CONFIG } from '$lib/config/app.config';

/**
 * Same host→tenant slug rules as `routes/+layout.svelte` `extractSubdomain`, synchronous on the client.
 * Using this for guest session keys avoids a cart reset when `detectedSubdomain` hydrates after first paint.
 */
export function tenantSubdomainFromBrowserHost(): string {
  if (!browser || typeof window === 'undefined') return '';
  const root = (APP_CONFIG.rootDomain ?? '').trim();
  if (!root) return '';

  const host = window.location.host;
  const suffix = root === 'localhost' ? `.localhost` : `.${root}`;
  const hostWithoutPort = host.replace(/:\d+$/, '');

  if (!hostWithoutPort.endsWith(suffix)) return '';

  const labels = hostWithoutPort.slice(0, -suffix.length).split('.').filter(Boolean);
  if (labels.length === 0) return '';
  if (labels[0] === 'www') return '';
  if (labels.length === 1) return labels[0];

  return labels[labels.length - 1] ?? '';
}

export function branchSubdomainFromBrowserHost(): string {
  if (!browser || typeof window === 'undefined') return '';
  const root = (APP_CONFIG.rootDomain ?? '').trim();
  if (!root) return '';

  const host = window.location.host;
  const suffix = root === 'localhost' ? `.localhost` : `.${root}`;
  const hostWithoutPort = host.replace(/:\d+$/, '');

  if (!hostWithoutPort.endsWith(suffix)) return '';

  const labels = hostWithoutPort.slice(0, -suffix.length).split('.').filter(Boolean);
  if (labels.length < 2) return '';
  if (labels[0] === 'www') return '';

  return labels[0] ?? '';
}
