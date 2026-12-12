import { APP_CONFIG } from '$lib/config/app.config';

function apiOrigin(): string {
  return APP_CONFIG.apiBaseUrl.replace(/\/api\/?$/, '').replace(/\/$/, '');
}

/**
 * Turn Laravel `Storage::url()` output into an absolute URL for `<img src>` on the SPA host.
 * - Full http(s) URLs (e.g. S3) are returned as-is.
 * - Root-relative `/storage/...` is prefixed with the API origin (not the Vite dev port).
 */
export function absolutizeMenuAssetUrl(url: string): string {
  const u = url.trim();
  if (u.startsWith('http://') || u.startsWith('https://')) return u;
  if (u.startsWith('/')) return `${apiOrigin()}${u}`;
  return u;
}

/**
 * Display URL for menu category/item `image_path` from the API.
 * API should return absolute URLs; this also handles legacy relative storage paths for local `public` disk.
 */
export function resolveMenuImageUrl(path: string | null | undefined): string | null {
  if (path == null || path === '') return null;
  const p = path.trim();
  if (p.startsWith('http://') || p.startsWith('https://')) return p;
  // Root-relative from Laravel e.g. /storage/... — must use API origin, not the SPA host
  if (p.startsWith('/')) {
    return `${apiOrigin()}${p}`;
  }
  return `${apiOrigin()}/storage/${p.replace(/^\//, '')}`;
}

/**
 * Best `<img src>` for a stored path, preferring the URL returned by `POST /v1/menu/upload-image`
 * (correct for S3 and for `/storage/...` on the API host).
 */
export function resolveMenuImageSrc(
  storedPath: string | null | undefined,
  uploadResponseUrl?: string | null,
): string | null {
  if (uploadResponseUrl != null && uploadResponseUrl.trim() !== '') {
    return absolutizeMenuAssetUrl(uploadResponseUrl);
  }
  return resolveMenuImageUrl(storedPath);
}
