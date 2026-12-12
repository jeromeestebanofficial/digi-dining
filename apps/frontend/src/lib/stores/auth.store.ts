import { writable, derived, get } from 'svelte/store';
import { ALL_UI_PERMISSION_NAMES } from '$lib/config/permissions.config';
import type { AuthUser } from '$lib/types';

// Stores the currently authenticated user. null = unauthenticated.
export const currentUser = writable<AuthUser | null>(null);

// Whether the auth state has been resolved (prevents flash of wrong UI)
export const authReady = writable<boolean>(false);

/**
 * Derived store: the user's resolved permissions array.
 * Mirrors what the backend granted (including user-level overrides).
 * Tenant owners always include every known UI permission for guards that use `.includes`.
 */
export const userPermissions = derived(currentUser, ($user) => {
  if (!$user) return [];
  if ($user.role === 'owner') {
    return [...new Set([...ALL_UI_PERMISSION_NAMES, ...($user.permissions ?? [])])];
  }
  return $user.permissions ?? [];
});

/**
 * Tenant registering user — full feature access in the SPA (matches backend `owner => *`).
 */
export function isTenantOwner(user: AuthUser | null | undefined): boolean {
  return user?.role === 'owner';
}

/**
 * Check if the current user has a specific permission.
 * Use in components: `if (userCan('orders.create')) { ... }`
 */
export function userCan(permission: string): boolean {
  const user = get(currentUser);
  if (!user) return false;
  if (isTenantOwner(user)) return true;
  return user.permissions?.includes(permission) ?? false;
}

/**
 * Check if the current user has any of the given permissions.
 */
export function userCanAny(permissions: string[]): boolean {
  const user = get(currentUser);
  if (!user) return false;
  if (isTenantOwner(user)) return true;
  const perms = user.permissions ?? [];
  return permissions.some((p) => perms.includes(p));
}
