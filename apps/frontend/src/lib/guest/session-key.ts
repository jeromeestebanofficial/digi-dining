/**
 * Stable key for cart persistence, cross-tab sync, and feedback rate-limiting.
 * Table label comes from QR URL query (?table=) per PRD customer ordering.
 */
export function buildGuestSessionKey(parts: {
  subdomain: string;
  branchId: string;
  table: string | null;
  sessionToken: string | null;
}): string {
  const t = (parts.table ?? '').trim() || 'walk-in';
  const tok = (parts.sessionToken ?? '').trim();
  return `${parts.subdomain}|${parts.branchId}|${t}|${tok}`;
}

export function parseGuestTableParams(searchParams: URLSearchParams): {
  table: string | null;
  sessionToken: string | null;
} {
  return {
    table: searchParams.get('table'),
    sessionToken: searchParams.get('token') ?? searchParams.get('session'),
  };
}
