import { writable } from 'svelte/store';

/**
 * Minimum order value (MOV) warning state for the Purchase Order composer.
 * Updated reactively as lines or supplier change — no page refresh.
 */
export const poMovWarning = writable<{
  active: boolean;
  shortfall: number;
  min: number;
  total: number;
}>({ active: false, shortfall: 0, min: 0, total: 0 });
