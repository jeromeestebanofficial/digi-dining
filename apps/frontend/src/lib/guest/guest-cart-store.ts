import { writable, derived } from 'svelte/store';
import type { GuestCartLine } from './cart-lines';
import { lineMergeKey, lineSubtotal } from './cart-lines';
import { idbSet } from './guest-idb';

const LS_PREFIX = 'digidining_guest_cart_v1:';

function lsKey(sessionKey: string): string {
  return `${LS_PREFIX}${sessionKey}`;
}

function normalizeLine(x: Partial<GuestCartLine>): GuestCartLine {
  const q = Number(x.quantity);
  const quantity = Number.isFinite(q) && q >= 1 ? Math.min(255, Math.floor(q)) : 1;
  return {
    ...x,
    id: String(x.id ?? ''),
    menuItemId: String(x.menuItemId ?? ''),
    name: String(x.name ?? ''),
    quantity,
    unitPrice: Number(x.unitPrice) || 0,
    currency: String(x.currency ?? 'USD'),
    variantId: x.variantId ?? null,
    variantLabel: x.variantLabel ?? null,
    imagePath: x.imagePath ?? null,
    modifierIds: Array.isArray(x.modifierIds) ? x.modifierIds : [],
    modifierSummary: x.modifierSummary ?? null,
  } as GuestCartLine;
}

function readLocal(sessionKey: string): GuestCartLine[] {
  try {
    const raw = localStorage.getItem(lsKey(sessionKey));
    if (!raw) return [];
    const parsed = JSON.parse(raw) as Partial<GuestCartLine>[];
    if (!Array.isArray(parsed)) return [];
    return parsed.map((x) => normalizeLine(x)).filter((x) => x.id && x.menuItemId);
  } catch {
    return [];
  }
}

function broadcastChannel(sessionKey: string): BroadcastChannel | null {
  if (typeof BroadcastChannel === 'undefined') return null;
  try {
    return new BroadcastChannel(`guest-cart-${sessionKey}`);
  } catch {
    return null;
  }
}

export function createGuestCart(sessionKey: string) {
  const lines = writable<GuestCartLine[]>(readLocal(sessionKey));
  const total = derived(lines, ($l) =>
    Math.round($l.reduce((s, x) => s + lineSubtotal(x), 0) * 100) / 100
  );
  const count = derived(lines, ($l) => $l.reduce((s, x) => s + x.quantity, 0));

  let bc: BroadcastChannel | null = null;

  async function persist($lines: GuestCartLine[]) {
    const payload = JSON.stringify($lines);
    try {
      localStorage.setItem(lsKey(sessionKey), payload);
    } catch {
      /* quota / private mode */
    }
    try {
      await idbSet(lsKey(sessionKey), $lines);
    } catch {
      /* idb unavailable */
    }
    bc?.postMessage({ type: 'cart', lines: $lines });
  }

  function init() {
    // Do not merge IndexedDB over localStorage after load — async idbGet could complete
    // after the user removed lines and resurrect stale rows (looks like “remove doesn’t work”).
    bc = broadcastChannel(sessionKey);
    bc?.addEventListener('message', (ev: MessageEvent) => {
      const d = ev.data;
      if (d?.type === 'cart' && Array.isArray(d.lines)) {
        lines.set(d.lines as GuestCartLine[]);
      }
    });
  }

  function destroy() {
    try {
      bc?.close();
    } catch {
      /* ignore */
    }
    bc = null;
  }

  lines.subscribe(($l) => {
    void persist($l);
  });

  return {
    lines,
    total,
    count,
    init,
    destroy,
    add(line: GuestCartLine) {
      lines.update(($l) => {
        const same = $l.find((x) => lineMergeKey(x) === lineMergeKey(line));
        if (same) {
          return $l.map((x) =>
            x.id === same.id ? { ...x, quantity: x.quantity + line.quantity } : x
          );
        }
        return [...$l, line];
      });
    },
    updateQty(lineId: string, qty: number) {
      const q = Math.floor(Number(qty));
      if (!Number.isFinite(q) || q <= 0) {
        lines.update(($l) => $l.filter((x) => x.id !== lineId));
        return;
      }
      const clamped = Math.min(255, Math.max(1, q));
      lines.update(($l) => $l.map((x) => (x.id === lineId ? { ...x, quantity: clamped } : x)));
    },
    remove(lineId: string) {
      lines.update(($l) => $l.filter((x) => x.id !== lineId));
    },
    clear() {
      lines.set([]);
    },
  };
}

export type GuestCartApi = ReturnType<typeof createGuestCart>;
