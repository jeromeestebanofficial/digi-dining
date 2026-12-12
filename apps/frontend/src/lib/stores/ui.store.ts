import { writable } from 'svelte/store';

// Global UI state
export const sidebarOpen = writable<boolean>(true);
export const theme = writable<'light' | 'dark'>('light');
export const pageLoading = writable<boolean>(false);
