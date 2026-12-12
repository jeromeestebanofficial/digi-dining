import { APP_CONFIG } from '$lib/config/app.config';
import { stripViteEnvWrapping } from '$lib/utils/vite-env';

export type UserAccessProfile = {
  role?: string | null;
  tenant_subdomain?: string | null;
  branch_subdomain?: string | null;
};

export type HostAccessAction = 'allow' | 'deny_404';

export type HostAccessDecision = {
  action: HostAccessAction;
};

function normalizeRole(role: string | null | undefined): string {
  return (role ?? '').trim().toLowerCase();
}

function hostWithoutPort(host: string): string {
  return host.replace(/:\d+$/, '');
}

/**
 * Normalize `VITE_ROOT_DOMAIN` from env (CI often sets `https://digidining.com/`).
 * Strips wrapping quotes (Amplify JSON paste), scheme, path, port; lowercases for DNS comparison.
 */
export function normalizeViteRootDomain(raw: string): string {
  let s = stripViteEnvWrapping(raw);
  if (!s) return '';
  s = s.replace(/^https?:\/\//i, '');
  const stop = s.search(/[/?#]/);
  if (stop !== -1) s = s.slice(0, stop);
  s = s.replace(/:\d+$/, '').trim();
  // FQDN with trailing dot (rare); hostnames are case-insensitive
  s = s.replace(/\.$/, '').trim().toLowerCase();
  return s;
}

/**
 * Registrable apex for multi-tenant DNS (strip `www.` from env if present).
 * Typical production DNS: apex (`digidining.com`) + wildcard (`*.{apex}`) for tenants.
 * `www.{apex}` is optional; tenant hosts are always `{sub}.{apex}`.
 */
export function apexRootDomain(rootDomain: string): string {
  const t = normalizeViteRootDomain(rootDomain);
  if (!t) return '';
  if (t.toLowerCase() === 'localhost') return 'localhost';
  return t.replace(/^www\./i, '').toLowerCase();
}

/**
 * True when the browser is on the public marketing site (apex or optional `www`), not `{sub}.{apex}`.
 * Env may be `digidining.com`, `www.digidining.com`, or a pasted `https://digidining.com/` (normalized).
 */
export function isMarketingSiteHost(hostname: string, rootDomain: string): boolean {
  const normalizedRoot = normalizeViteRootDomain(rootDomain);
  if (!normalizedRoot) return true;

  const noPort = hostWithoutPort(hostname).toLowerCase().replace(/\.$/, '');

  if (normalizedRoot === 'localhost') {
    return noPort === 'localhost';
  }

  const apex = apexRootDomain(rootDomain);
  // Marketing site = registrable apex or optional www — not {tenant}.{apex}
  return noPort === apex || noPort === `www.${apex}`;
}

/** Auth routes (/login, /register) must not be shown on tenant subdomains. */
export function shouldBlockAuthRoutesOnHost(hostname: string, rootDomain: string): boolean {
  if (!normalizeViteRootDomain(rootDomain)) return false;
  return !isMarketingSiteHost(hostname, rootDomain);
}

function buildTenantOrigin(tenantSubdomain: string): string | null {
  const root = normalizeViteRootDomain(APP_CONFIG.rootDomain ?? '');
  if (!root || !tenantSubdomain) return null;

  if (root === 'localhost') {
    const scheme = (APP_CONFIG.tenantDevScheme ?? 'http').trim() || 'http';
    const port = Number(APP_CONFIG.tenantDevPort ?? 5173) || 5173;
    return `${scheme}://${tenantSubdomain}.localhost:${port}`;
  }

  const apex = apexRootDomain(APP_CONFIG.rootDomain ?? '');
  return `https://${tenantSubdomain}.${apex}`;
}

export function decideAppHostAccess(user: UserAccessProfile, currentUrl: URL): HostAccessDecision {
  const role = normalizeRole(user.role);
  const portalSubdomain = (user.branch_subdomain ?? user.tenant_subdomain ?? '').trim();
  const rootRaw = APP_CONFIG.rootDomain ?? '';
  if (!normalizeViteRootDomain(rootRaw)) return { action: 'allow' };

  // Owner must access the portal from the main domain only.
  // Branch switching is in-app (dropdown), not via URL subdomains.
  if (role === 'owner') {
    return isMarketingSiteHost(currentUrl.host, rootRaw)
      ? { action: 'allow' }
      : { action: 'deny_404' };
  }

  // Staff/manager must access app via tenant subdomain.
  if (!portalSubdomain) {
    return { action: 'deny_404' };
  }

  const currentHost = currentUrl.host;
  if (isMarketingSiteHost(currentHost, rootRaw)) {
    return { action: 'deny_404' };
  }

  const portalOrigin = buildTenantOrigin(portalSubdomain);
  if (!portalOrigin) return { action: 'deny_404' };

  const expectedHost = new URL(portalOrigin).host;
  if (currentUrl.host !== expectedHost) {
    // Staff on ANY host other than their own subdomain (including other tenants' subdomains)
    // must see a 404 — never silently redirect, as that would leak subdomain names.
    return { action: 'deny_404' };
  }

  return { action: 'allow' };
}

export function buildTenantRedirectOrigin(tenantSubdomain: string | null | undefined): string | null {
  return tenantSubdomain ? buildTenantOrigin(tenantSubdomain) : null;
}

export function isOwnerRole(role: string | null | undefined): boolean {
  return normalizeRole(role) === 'owner';
}
