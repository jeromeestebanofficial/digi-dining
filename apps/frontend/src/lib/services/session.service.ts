import { browser } from '$app/environment';
import { APP_CONFIG } from '$lib/config/app.config';
import { apexRootDomain } from '$lib/utils/host-access';
import { authService } from './auth.service';
import { currentUser, authReady } from '$lib/stores/auth.store';
import { clearBranchContext } from '$lib/stores/branch.store';
import { clearPinVerifyMaterial } from '$lib/offline/pin/material-cache';

/**
 * Builds the absolute URL for the main-domain login page.
 * Always returns the primary domain regardless of which host the browser is on.
 * This ensures staff/managers on a subdomain are sent to domain.com/login, not
 * subdomain.domain.com/login (which is a 404 per the access rules).
 */
function buildMainLoginUrl(): string {
  const root = (APP_CONFIG.rootDomain ?? '').trim();
  if (!root || typeof window === 'undefined') return '/login';

  if (root === 'localhost') {
    const scheme = (APP_CONFIG.tenantDevScheme ?? 'http').trim() || 'http';
    const port = Number(APP_CONFIG.tenantDevPort ?? 5173) || 5173;
    return `${scheme}://localhost:${port}/login`;
  }

  return `https://${apexRootDomain(root)}/login`;
}

/**
 * Logs the user out:
 *  1. Calls the backend to revoke the Sanctum token (best-effort).
 *  2. Clears all local auth state (token, stores, branch context).
 *  3. Hard-navigates to the MAIN DOMAIN login — never a subdomain —
 *     regardless of which host the user was on.
 *
 * @param reason  Optional URL param surfaced as a banner on the login page.
 *                e.g. 'session_expired' | 'session_conflict' | 'account_deactivated'
 */
export async function logoutAndRedirect(reason?: string): Promise<void> {
  if (!browser) return;

  const token = localStorage.getItem('dd_token');

  try {
    if (token) {
      await authService.logout();
    }
  } catch {
    // Even if the API call fails, we still destroy the local session.
  } finally {
    // Clear all local state before navigating so no stale store reads
    // can re-trigger the app bootstrap on the next route.
    localStorage.removeItem('dd_token');
    currentUser.set(null);
    authReady.set(false);
    clearBranchContext();
    // Purge offline PIN material so the next user who logs in on this
    // device cannot inherit the previous manager's cached bcrypt hash.
    await clearPinVerifyMaterial().catch(() => undefined);

    const base = buildMainLoginUrl();
    const url  = reason ? `${base}?reason=${encodeURIComponent(reason)}` : base;

    // Use replace() so the logout page is not in the browser history.
    window.location.replace(url);
  }
}
