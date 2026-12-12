import { writable, derived } from 'svelte/store';
import type { CartItem } from '$lib/types';

// POS cart items
export const cartItems = writable<CartItem[]>([]);

// Derived total price
export const cartTotal = derived(cartItems, ($items) =>
  $items.reduce((sum, item) => sum + item.price * item.quantity, 0)
);

export const cartCount = derived(cartItems, ($items) =>
  $items.reduce((sum, item) => sum + item.quantity, 0)
);
