/** PRD §POS/KDS: Received → Preparing → Ready → Served */
export type PublicOrderStatus = 'received' | 'preparing' | 'ready' | 'served' | 'canceled';

export const ORDER_STEPS: { id: PublicOrderStatus; label: string }[] = [
  { id: 'received', label: 'Order received' },
  { id: 'preparing', label: 'Preparing' },
  { id: 'ready', label: 'Ready for pickup' },
  { id: 'served', label: 'Served' },
];

export function stepIndex(s: PublicOrderStatus): number {
  if (s === 'canceled') return -1;
  return ORDER_STEPS.findIndex((x) => x.id === s);
}
