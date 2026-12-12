import { writable } from 'svelte/store';
import type { UserProfile } from '$lib/types';

// Stores the full user profile (separate from auth credentials)
export const userProfile = writable<UserProfile | null>(null);
