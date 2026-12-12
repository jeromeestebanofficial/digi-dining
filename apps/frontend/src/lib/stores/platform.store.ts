import { writable } from 'svelte/store';
import type { PlatformAdmin } from '$lib/services/platform.service';

export const currentAdmin = writable<PlatformAdmin | null>(null);
export const adminReady = writable<boolean>(false);
