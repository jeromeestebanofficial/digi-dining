/**
 * Turns Laravel 422 `message` + `errors` payloads into short, staff-friendly copy for POS/UI.
 * Raw strings like "The items.0.quantity field must not be greater than 255." are avoided.
 */

export type ParsedApiError = {
  title: string;
  lines: string[];
};

const ITEMS_LINE = /^items\.(\d+)\.(.+)$/;

function stripLaravelFieldPrefix(message: string, fieldKey: string): string {
  let m = message;
  if (fieldKey) {
    const escaped = fieldKey.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    m = m.replace(new RegExp(`^The ${escaped} field `, 'i'), '');
  }
  return m.replace(/^field /i, '').trim();
}

function formatItemLineError(lineNumber: number, field: string, message: string): string {
  const key = `items.${lineNumber - 1}.${field}`;
  const cleaned = stripLaravelFieldPrefix(message, key);

  const prefix = `Line ${lineNumber}`;

  if (field === 'quantity') {
    if (/not be greater than 255|max/i.test(message)) {
      return `${prefix}: Quantity per line can’t be more than 255. Lower the amount or split it into another line.`;
    }
    if (/at least 1|min:1|greater than 0/i.test(message)) {
      return `${prefix}: Quantity must be at least 1.`;
    }
    if (/required/i.test(message)) {
      return `${prefix}: Quantity is required.`;
    }
    return `${prefix}: ${cleaned || 'Check quantity.'}`;
  }

  if (field === 'menu_item_id') {
    return `${prefix}: This menu item is no longer valid. Refresh the menu and try again.`;
  }

  if (field === 'variant_id') {
    return `${prefix}: Choose a valid option for this item.`;
  }

  if (field.startsWith('modifier_ids')) {
    return `${prefix}: One of the add-ons isn’t valid. Re-open the item and pick options again.`;
  }

  if (field === 'note') {
    return `${prefix}: Note is too long (max 2,000 characters).`;
  }

  const label = field.replace(/_/g, ' ');
  return `${prefix} (${label}): ${cleaned || message}`;
}

function formatTopLevelKey(key: string, message: string): string {
  const cleaned = stripLaravelFieldPrefix(message, key);

  switch (key) {
    case 'items':
      if (/required|min:1/i.test(message)) return 'Add at least one item before sending.';
      return cleaned || 'Check the items in this order.';
    case 'branch_id':
      return 'Branch is missing or invalid. Select a branch and try again.';
    case 'type':
      return 'Order type must be dine-in or takeout.';
    case 'table_id':
      return 'Pick a table for dine-in, or switch to takeout.';
    case 'idempotency_key':
      return 'Session issue sending the order. Close checkout and try again.';
    case 'note':
      return 'Order note is too long (max 5,000 characters).';
    case 'discount_code':
      return cleaned || 'Discount code isn’t valid.';
    case 'manual_discount':
    case 'manual_discount.type':
    case 'manual_discount.value':
      return cleaned || 'Check the manual discount amount.';
    default:
      return cleaned || message;
  }
}

function entriesFromErrors(errors: Record<string, string[] | string | undefined>): [string, string][] {
  const out: [string, string][] = [];
  for (const [key, raw] of Object.entries(errors)) {
    const msgs = Array.isArray(raw) ? raw : raw != null ? [String(raw)] : [];
    for (const m of msgs) {
      if (m) out.push([key, m]);
    }
  }
  return out;
}

const TITLES = {
  order: 'Can’t send this order',
  payment: 'Payment didn’t go through',
  generic: 'Something went wrong',
} as const;

export function parseLaravelApiError(
  error: unknown,
  intent: keyof typeof TITLES = 'generic',
): ParsedApiError {
  const body = (error as { body?: Record<string, unknown> })?.body;
  const errors = body?.errors as Record<string, string[] | string> | undefined;
  const topMessage = typeof body?.message === 'string' ? body.message : '';

  const lines: string[] = [];

  if (errors && typeof errors === 'object' && !Array.isArray(errors)) {
    for (const [key, msg] of entriesFromErrors(errors)) {
      const m = ITEMS_LINE.exec(key);
      if (m) {
        const index = Number(m[1]);
        const field = m[2];
        if (!Number.isNaN(index)) {
          lines.push(formatItemLineError(index + 1, field, msg));
          continue;
        }
      }
      lines.push(formatTopLevelKey(key, msg));
    }
  }

  if (lines.length === 0) {
    const fallback =
      topMessage ||
      (error instanceof Error ? error.message : '') ||
      'Please try again.';
    lines.push(stripLaravelFieldPrefix(fallback, '') || fallback);
  }

  const title = TITLES[intent] ?? TITLES.generic;

  return { title, lines };
}
