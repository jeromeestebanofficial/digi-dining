/**
 * Strip common CI/env mistakes: UTF-8 BOM, wrapping quotes from JSON paste (Amplify, etc.).
 */
export function stripViteEnvWrapping(raw: string): string {
  let s = (raw ?? '').trim();
  if (!s) return '';
  if (s.charCodeAt(0) === 0xfeff) s = s.slice(1).trim();
  while (s.length >= 2 && ((s.startsWith('"') && s.endsWith('"')) || (s.startsWith("'") && s.endsWith("'")))) {
    s = s.slice(1, -1).trim();
  }
  return s.trim();
}

const DEFAULT_API_BASE = 'http://localhost:8000/api';

/**
 * `VITE_API_BASE_URL` must be an absolute URL. Literal `"` characters make `fetch()` treat
 * the string as a path relative to the current page (e.g. /register/...).
 */
export function normalizeViteApiBaseUrl(
  raw: string | undefined,
  fallback: string = DEFAULT_API_BASE,
): string {
  const s = stripViteEnvWrapping(String(raw ?? ''));
  if (!s) return fallback;
  return s.replace(/\/+$/, '');
}
