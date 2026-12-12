// Minimal API client for the Super Admin (platform) surface.
// Uses a separate token store (`dd_platform_token`) so it never collides with
// the tenant user token (`dd_token`). On 401, clears the token and redirects
// to /platform/login — NOT the tenant login page.

import { browser } from '$app/environment';
import { goto } from '$app/navigation';
import { APP_CONFIG } from '$lib/config/app.config';

export const PLATFORM_TOKEN_KEY = 'dd_platform_token';

function getToken(): string | null {
  return browser ? localStorage.getItem(PLATFORM_TOKEN_KEY) : null;
}

export function setPlatformToken(token: string): void {
  if (browser) localStorage.setItem(PLATFORM_TOKEN_KEY, token);
}

export function clearPlatformToken(): void {
  if (browser) localStorage.removeItem(PLATFORM_TOKEN_KEY);
}

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
  const url = `${APP_CONFIG.apiBaseUrl}${path}`;
  const token = getToken();

  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
    ...((init.headers as Record<string, string>) ?? {}),
  };

  const res = await fetch(url, { ...init, headers });

  if (!res.ok) {
    if (browser && res.status === 401) {
      clearPlatformToken();
      if (!window.location.pathname.startsWith('/platform/login')) {
        void goto('/platform/login');
      }
    }
    const body = (await res.json().catch(() => ({}))) as Record<string, unknown>;
    const err = new Error((body.message as string) ?? `API error ${res.status}`);
    (err as Error & { status?: number; body?: unknown }).status = res.status;
    (err as Error & { status?: number; body?: unknown }).body = body;
    throw err;
  }

  if (res.status === 204) return undefined as T;
  return (await res.json()) as T;
}

export const platformApi = {
  get:    <T>(path: string) => request<T>(path, { method: 'GET' }),
  post:   <T>(path: string, body?: unknown) =>
    request<T>(path, { method: 'POST', body: body ? JSON.stringify(body) : undefined }),
  put:    <T>(path: string, body?: unknown) =>
    request<T>(path, { method: 'PUT', body: body ? JSON.stringify(body) : undefined }),
  patch:  <T>(path: string, body?: unknown) =>
    request<T>(path, { method: 'PATCH', body: body ? JSON.stringify(body) : undefined }),
  del:    <T>(path: string) => request<T>(path, { method: 'DELETE' }),
};
