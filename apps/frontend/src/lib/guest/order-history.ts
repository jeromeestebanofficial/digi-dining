/**
 * Device-local order list for the current guest session (localStorage).
 * Only this browser stores IDs placed from this QR session — not other phones.
 */

const PREFIX = 'dd_goh_v1:';

export type GuestOrderHistoryEntry = {
  id: string;
  orderNumber: string;
  placedAt: string;
  /** Last known kitchen lifecycle status from API/WS */
  lastStatus?: string;
  /** Pay-at-counter: true until POS records payment (then cleared). */
  awaitingCounterPayment?: boolean;
};

function storageKey(sessionKey: string): string {
  return PREFIX + sessionKey;
}

export function loadGuestOrderHistory(sessionKey: string): GuestOrderHistoryEntry[] {
  if (typeof localStorage === 'undefined') return [];
  try {
    const raw = localStorage.getItem(storageKey(sessionKey));
    if (!raw) return [];
    const parsed = JSON.parse(raw) as unknown;
    if (!Array.isArray(parsed)) return [];
    return parsed.filter(
      (row): row is GuestOrderHistoryEntry =>
        row &&
        typeof row === 'object' &&
        typeof (row as GuestOrderHistoryEntry).id === 'string' &&
        typeof (row as GuestOrderHistoryEntry).orderNumber === 'string',
    );
  } catch {
    return [];
  }
}

function saveGuestOrderHistory(sessionKey: string, rows: GuestOrderHistoryEntry[]): void {
  if (typeof localStorage === 'undefined') return;
  try {
    localStorage.setItem(storageKey(sessionKey), JSON.stringify(rows));
  } catch {
    /* quota / private mode */
  }
}

export function appendGuestOrderHistory(sessionKey: string, entry: GuestOrderHistoryEntry): void {
  const cur = loadGuestOrderHistory(sessionKey);
  if (cur.some((e) => e.id === entry.id)) {
    return;
  }
  const placedAt = entry.placedAt || new Date().toISOString();
  const next = [{ ...entry, placedAt }, ...cur].slice(0, 50);
  saveGuestOrderHistory(sessionKey, next);
}

export function updateGuestOrderHistoryStatus(
  sessionKey: string,
  orderId: string,
  status: string,
): void {
  const cur = loadGuestOrderHistory(sessionKey);
  const ix = cur.findIndex((e) => e.id === orderId);
  if (ix < 0) return;
  const copy = [...cur];
  copy[ix] = { ...copy[ix], lastStatus: status };
  saveGuestOrderHistory(sessionKey, copy);
}

export function updateGuestOrderHistoryFields(
  sessionKey: string,
  orderId: string,
  patch: Partial<Pick<GuestOrderHistoryEntry, 'lastStatus' | 'awaitingCounterPayment'>>,
): void {
  const cur = loadGuestOrderHistory(sessionKey);
  const ix = cur.findIndex((e) => e.id === orderId);
  if (ix < 0) return;
  const copy = [...cur];
  copy[ix] = { ...copy[ix], ...patch };
  saveGuestOrderHistory(sessionKey, copy);
}
