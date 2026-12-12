/**
 * Thermal receipt string-formatting utilities.
 *
 * All functions are pure and side-effect-free. Use these to build
 * monospace receipt text for <pre> blocks or thermal printer drivers.
 *
 * Widths:
 *   32 chars → 58 mm roll (default)
 *   42 chars → 80 mm roll
 */

export const WIDTH_58MM = 32;
export const WIDTH_80MM = 42;
export const WIDTH_88MM = 48;

export type ReceiptPaperSize = '58mm' | '80mm' | '88mm';

export function normalizeReceiptPaperSize(value: string | null | undefined): ReceiptPaperSize {
  if (value === '58mm' || value === '88mm') return value;
  return '80mm';
}

/** A full-width horizontal rule. */
export function rule(width = WIDTH_58MM, char = '-'): string {
  return char.repeat(width);
}

/** Center text within `width`, padding with spaces on the left. */
export function center(text: string, width = WIDTH_58MM): string {
  const pad = Math.max(0, width - text.length);
  return ' '.repeat(Math.floor(pad / 2)) + text;
}

/**
 * Two-column line: left text truncated so right fits exactly at `width`.
 * e.g. padLine('Nasi Goreng x2', '12.00', 32) → 'Nasi Goreng x2        12.00'
 */
export function padLine(left: string, right: string, width = WIDTH_58MM): string {
  const rightLen = right.length;
  const available = width - rightLen;
  const truncated = left.length >= available ? left.slice(0, available - 1) + ' ' : left.padEnd(available);
  return truncated + right;
}

/**
 * Wrap `text` to `width`, splitting on spaces.
 * Returns an array of lines. `indent` prepends spaces to continuation lines.
 */
export function wrap(text: string, width = WIDTH_58MM, indent = 0): string[] {
  const lines: string[] = [];
  const words = text.split(' ');
  let current = '';
  for (const word of words) {
    if (!current) {
      current = word;
    } else if (current.length + 1 + word.length <= width) {
      current += ' ' + word;
    } else {
      lines.push(current);
      current = ' '.repeat(indent) + word;
    }
  }
  if (current) lines.push(current);
  return lines.length ? lines : [''];
}

/**
 * Format a currency value as a right-aligned string.
 * e.g. fmtPrice(12.5) → '12.50'
 */
export function fmtPrice(value: number | string): string {
  return parseFloat(String(value)).toFixed(2);
}

/**
 * Format a receipt date/time compactly.
 * e.g. '2026-04-18 14:32'
 */
export function fmtDateTime(iso: string | null | undefined): string {
  if (!iso) return '—';
  try {
    const d = new Date(iso);
    const date = d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    const time = d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
    return `${date} ${time}`;
  } catch {
    return iso;
  }
}

/**
 * Humanise a payment method code into a display label.
 * GrabPay detection is handled upstream by passing 'grabpay' explicitly.
 */
export function paymentMethodLabel(method: string): string {
  switch (method) {
    case 'cash':         return 'Cash';
    case 'bank_transfer': return 'Bank Transfer';
    case 'grabpay':      return 'GrabPay';
    case 'stripe':
    case 'card':         return 'Card';
    default:             return method.charAt(0).toUpperCase() + method.slice(1);
  }
}
