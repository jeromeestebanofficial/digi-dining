import { APP_CONFIG } from '$lib/config/app.config';
import { apexRootDomain } from '$lib/utils/host-access';
import { browser } from '$app/environment';
import { get } from 'svelte/store';
import { activeBranchId } from '$lib/stores/branch.store';
import { currentUser } from '$lib/stores/auth.store';
import {
  enqueueMutationOffline,
  isOfflineEligible,
  isOfflineGetExtra,
  lookupCachedForGet,
  mirrorResponseToCache,
} from '$lib/offline/interceptor';
import { isEffectiveOffline, syncHealth } from '$lib/offline/sync-health';

// Base API client for all service calls to the Laravel backend.
// Handles auth headers, base URL, common error handling, timeout, and retry.

/** Default per-request timeout (ms). Keeps the UI responsive on 2G/3G. */
const DEFAULT_TIMEOUT_MS = 15_000;

/** Max automatic retries for network errors and 5xx responses. */
const MAX_RETRIES = 2;

function offlineGetEligible(path: string): boolean {
  const p = path.split('?')[0];
  return isOfflineEligible(p) || isOfflineGetExtra(path);
}

function buildLoginUrl(reason?: string): string {
  const root = (APP_CONFIG.rootDomain ?? '').trim();
  const reasonParam = reason ? `&reason=${encodeURIComponent(reason)}` : '';
  const redirectTo  = encodeURIComponent(window.location.pathname + window.location.search);
  if (!root) return `/login?redirect=${redirectTo}${reasonParam}`;
  if (root === 'localhost') {
    const scheme = (APP_CONFIG.tenantDevScheme ?? 'http').trim() || 'http';
    const port   = Number(APP_CONFIG.tenantDevPort ?? 5173) || 5173;
    return `${scheme}://localhost:${port}/login?redirect=${redirectTo}${reasonParam}`;
  }
  return `https://${apexRootDomain(root)}/login?redirect=${redirectTo}${reasonParam}`;
}

/** Wraps fetch() with an AbortController timeout. */
function fetchWithTimeout(
  url: string,
  init: RequestInit,
  timeoutMs: number,
): Promise<Response> {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), timeoutMs);
  return fetch(url, { ...init, signal: ctrl.signal }).finally(() => clearTimeout(timer));
}

/** True for errors that are worth retrying (network failure, 5xx, timeout). */
function isRetryable(err: unknown, status?: number): boolean {
  if (status && status >= 400 && status < 500) return false; // 4xx → never retry
  if (err instanceof DOMException && err.name === 'AbortError') return true; // timeout
  if (err instanceof TypeError) return true; // network error
  if (status && status >= 500) return true;
  return false;
}

function shouldAttachBranch(path: string): boolean {
  if (!browser) return false;
  if (
    path.startsWith('/v1/auth') ||
    path.startsWith('/v1/public') ||
    path.startsWith('/v1/geocoding') ||
    path.startsWith('/v1/branches')
  ) {
    return false;
  }

  return [
    '/v1/dashboard',
    '/v1/orders',
    '/v1/tables',
    '/v1/kds',
    '/v1/payments',
    '/v1/inventory',
    '/v1/menu',
    '/v1/catalog',
    '/v1/discount',
    '/v1/tax',
    '/v1/staff',
    '/v1/reports',
    '/v1/audit',
    '/v1/notifications',
    '/v1/inventory-catalog',
    '/v1/suppliers',
    '/v1/purchase-orders',
    '/v1/recipes',
  ].some((prefix) => path.startsWith(prefix));
}

function withBranchQuery(path: string, branchId: string | null, method: string): string {
  if (!branchId || method !== 'GET' || !shouldAttachBranch(path)) return path;
  const [pathname, query = ''] = path.split('?');
  const qs = new URLSearchParams(query);
  if (!qs.has('branch_id')) qs.set('branch_id', branchId);
  const next = qs.toString();
  return `${pathname}${next ? `?${next}` : ''}`;
}

function withBranchBody(init: RequestInit, branchId: string | null, isFormData: boolean, path: string): RequestInit {
  if (!branchId || isFormData || !shouldAttachBranch(path)) return init;
  const method = String(init.method ?? 'GET').toUpperCase();
  if (method === 'GET' || method === 'HEAD' || !init.body || typeof init.body !== 'string') return init;

  try {
    const body = JSON.parse(init.body) as unknown;
    if (!body || typeof body !== 'object' || Array.isArray(body) || 'branch_id' in body) return init;
    return { ...init, body: JSON.stringify({ ...body, branch_id: branchId }) };
  } catch {
    return init;
  }
}

async function request<T>(
  path: string,
  init: RequestInit = {},
  isFormData = false,
  timeoutMs = DEFAULT_TIMEOUT_MS,
): Promise<T> {
  const method = String(init.method ?? 'GET').toUpperCase();
  const branchId = browser ? get(activeBranchId) : null;
  const scopedPath = withBranchQuery(path, branchId, method);
  const scopedInit = withBranchBody(init, branchId, isFormData, path);
  const isMutation = method === 'POST' || method === 'PATCH' || method === 'PUT' || method === 'DELETE';
  const offline = browser && isEffectiveOffline();

  // ── OFFLINE INTERCEPTOR ────────────────────────────────────────────────
  // Mutations on offline-eligible paths are queued in the Dexie outbox; the
  // sync engine drains them in FIFO order when connectivity returns. The
  // generic enqueue is a SAFETY NET for legacy services that haven't been
  // migrated to the explicit repositories — those repositories give the UI
  // a much richer optimistic experience.
  if (offline && isMutation && !isFormData && isOfflineEligible(path)) {
    let body: unknown = undefined;
    if (typeof scopedInit.body === 'string') {
      try { body = JSON.parse(scopedInit.body); } catch { body = scopedInit.body; }
    }
    return enqueueMutationOffline<T>({
      path: scopedPath,
      method: method as 'POST' | 'PATCH' | 'PUT' | 'DELETE',
      body,
      branch_id: branchId ?? '',
      tenant_id: get(currentUser)?.tenant_id ?? '',
    });
  }

  // Offline GET on an offline-eligible path → service from the local cache.
  // Falls through to the network call (which throws) if cache is empty.
  if (offline && method === 'GET' && offlineGetEligible(path)) {
    const cached = await lookupCachedForGet<T>(scopedPath, branchId);
    if (cached !== null) return cached;
  }

  const url = `${APP_CONFIG.apiBaseUrl}${scopedPath}`;
  const token = browser ? localStorage.getItem('dd_token') : null;
  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
    ...(branchId && shouldAttachBranch(path) ? { 'X-Branch-ID': branchId } : {}),
    ...(scopedInit.headers as Record<string, string>),
  };
  if (!isFormData) headers['Content-Type'] = 'application/json';

  let attempt = 0;
  while (true) {
    attempt++;
    let res: Response;
    try {
      res = await fetchWithTimeout(url, { ...scopedInit, headers }, timeoutMs);
    } catch (err) {
      if (attempt <= MAX_RETRIES && isRetryable(err)) {
        await new Promise((r) => setTimeout(r, 300 * attempt)); // 300 ms, 600 ms
        continue;
      }
      if (browser && method === 'GET' && offlineGetEligible(path)) {
        const cached = await lookupCachedForGet<T>(scopedPath, branchId);
        if (cached !== null) {
          syncHealth.update((h) => ({ ...h, serverReachable: false }));
          return cached;
        }
      }
      throw err;
    }

    if (!res.ok) {
      const errBody = await res.json().catch(() => ({})) as Record<string, unknown>;
      const errorCode = errBody.error_code as string | undefined;
      const message   = (errBody.message as string) ?? `API error ${res.status}: ${res.statusText}`;

      if (browser && res.status === 401) {
        localStorage.removeItem('dd_token');
        const reason =
          errorCode === 'session_conflict'    ? 'session_conflict'    :
          errorCode === 'account_deactivated' ? 'account_deactivated' :
          errorCode === 'session_expired'     ? 'session_expired'     :
          undefined;
        window.location.replace(buildLoginUrl(reason));
        throw Object.assign(new Error(message), { status: res.status, body: errBody });
      }

      if (attempt <= MAX_RETRIES && isRetryable(null, res.status)) {
        await new Promise((r) => setTimeout(r, 300 * attempt));
        continue;
      }

      if (browser && method === 'GET' && offlineGetEligible(path) && isRetryable(null, res.status)) {
        const cached = await lookupCachedForGet<T>(scopedPath, branchId);
        if (cached !== null) {
          syncHealth.update((h) => ({ ...h, serverReachable: false }));
          return cached;
        }
      }

      throw Object.assign(new Error(message), { status: res.status, body: errBody });
    }

    const json = await res.json() as T;

    // Side-effect: mirror successful response into the offline cache so the
    // next offline launch has fresh data. Best-effort: never block or fail
    // the caller because of a cache write hiccup.
    if (browser && method === 'GET' && offlineGetEligible(path)) {
      try { await mirrorResponseToCache(scopedPath, json); } catch { /* swallow */ }
    }

    return json;
  }
}

async function fetchBlob(path: string): Promise<Blob> {
  const branchId = browser ? get(activeBranchId) : null;
  const scopedPath = withBranchQuery(path, branchId, 'GET');
  const url = `${APP_CONFIG.apiBaseUrl}${scopedPath}`;
  const token = browser ? localStorage.getItem('dd_token') : null;
  const headers: Record<string, string> = {
    Accept: '*/*',
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
    ...(branchId && shouldAttachBranch(path) ? { 'X-Branch-ID': branchId } : {}),
  };

  const res = await fetchWithTimeout(url, { headers }, DEFAULT_TIMEOUT_MS);
  if (!res.ok) {
    const errBody = await res.json().catch(() => ({})) as Record<string, unknown>;
    const message = (errBody.message as string) ?? `API error ${res.status}: ${res.statusText}`;
    if (browser && res.status === 401) {
      localStorage.removeItem('dd_token');
      window.location.replace(buildLoginUrl());
    }
    throw Object.assign(new Error(message), { status: res.status, body: errBody });
  }
  return res.blob();
}

export const api = {
  get:      <T>(path: string)                        => request<T>(path),
  getBlob:  (path: string)                          => fetchBlob(path),
  post:     <T>(path: string, body: unknown)         => request<T>(path, { method: 'POST',   body: JSON.stringify(body) }),
  postForm: <T>(path: string, form: FormData, timeoutMs = DEFAULT_TIMEOUT_MS) =>
    request<T>(path, { method: 'POST', body: form }, true, timeoutMs),
  put:      <T>(path: string, body: unknown)         => request<T>(path, { method: 'PUT',    body: JSON.stringify(body) }),
  patch:    <T>(path: string, body: unknown)         => request<T>(path, { method: 'PATCH',  body: JSON.stringify(body) }),
  delete:   <T>(path: string, opts?: { data?: unknown }) =>
    request<T>(path, {
      method: 'DELETE',
      ...(opts?.data ? { body: JSON.stringify(opts.data) } : {}),
    }),
};
