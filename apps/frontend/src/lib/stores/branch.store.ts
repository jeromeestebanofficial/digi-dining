import { derived, get, writable } from 'svelte/store';
import { currentUser } from '$lib/stores/auth.store';
import { cartItems } from '$lib/stores/cart.store';
import type { AuthUser, Branch } from '$lib/types';
import { swrInvalidateWhere } from '$lib/utils/swr-cache';

// The currently active branch (used across POS, orders, inventory)
export const activeBranch = writable<Branch | null>(null);
export const activeBranchId = derived(activeBranch, ($branch) => $branch?.id ?? null);

// Incremented only by user-initiated/app-context branch switches.
export const branchContextVersion = writable(0);
export const isSwitchingBranch = writable(false);

// Full list of branches the user has access to
export const branches = writable<Branch[]>([]);

const BRANCH_STORAGE_KEY = 'dd_active_branch_id';
const POS_CART_STORAGE_PREFIX = 'dd_pos_cart_';

/**
 * Defense in depth: only branches in the user's tenant; non-owners only their assignment.
 * Stale client state (e.g. before refresh) cannot show another tenant's branches in the UI.
 */
export function filterBranchesForViewer(list: Branch[], user: AuthUser | null): Branch[] {
	if (!user?.tenant_id) return [];
	const tid = String(user.tenant_id);
	const inTenant = list.filter((b) => String(b.tenant_id ?? '') === tid);
	if (user.role === 'owner') return inTenant;
	if (user.branch_id) {
		const bid = String(user.branch_id);
		return inTenant.filter((b) => String(b.id) === bid);
	}
	return [];
}

export function setBranchList(list: Branch[]) {
	const user = get(currentUser);
	branches.set(filterBranchesForViewer(list, user));
}

/** Re-filter the in-memory list when auth was already warm (bootstrap short-circuit). */
export function resyncBranchListForCurrentUser(): void {
	const user = get(currentUser);
	const raw = get(branches);
	const next = filterBranchesForViewer(raw, user);
	const unchanged =
		raw.length === next.length && next.every((b, i) => b.id === raw[i]?.id);
	if (!unchanged) {
		branches.set(next);
	}
}

export function setActiveBranch(branch: Branch | null) {
  activeBranch.set(branch);
  if (typeof localStorage !== 'undefined') {
    if (branch?.id) localStorage.setItem(BRANCH_STORAGE_KEY, branch.id);
    else localStorage.removeItem(BRANCH_STORAGE_KEY);
  }
}

function invalidateBranchScopedCache(previousBranchId: string | null, nextBranchId: string | null) {
  const ids = [previousBranchId, nextBranchId].filter(Boolean) as string[];
  const prefixes = [
    'dash_overview_',
    'dash_bento_',
    'pos_menu_',
    'pos_tables_',
    'pos_tax_',
    'tables_',
    'inventory_',
    'orders_',
    'kds_',
    'onboarding_',
  ];

  swrInvalidateWhere((key) =>
    prefixes.some((prefix) => key.startsWith(prefix)) ||
    ids.some((id) => key.includes(id)),
  );
}

function clearBranchScopedLocalState(previousBranchId: string | null) {
  cartItems.set([]);
  if (typeof localStorage === 'undefined') return;
  try {
    if (previousBranchId) localStorage.removeItem(`${POS_CART_STORAGE_PREFIX}${previousBranchId}`);
  } catch {
    // Local storage cleanup is best-effort; in-memory reset above is authoritative.
  }
}

/**
 * Single branch-switching entry point for all UI controls.
 * It updates the selected branch, clears branch-scoped cache/state, and bumps a version
 * so page loaders can reject late responses from the previous branch.
 */
export async function switchBranch(branch: Branch | null): Promise<void> {
  const previous = get(activeBranch);
  if (previous?.id === branch?.id) return;

  isSwitchingBranch.set(true);
  try {
    invalidateBranchScopedCache(previous?.id ?? null, branch?.id ?? null);
    clearBranchScopedLocalState(previous?.id ?? null);
    setActiveBranch(branch);
    branchContextVersion.update((version) => version + 1);
  } finally {
    isSwitchingBranch.set(false);
  }
}

export function getStoredActiveBranchId(): string | null {
  if (typeof localStorage === 'undefined') return null;
  return localStorage.getItem(BRANCH_STORAGE_KEY);
}

export function clearBranchContext() {
  branches.set([]);
  void switchBranch(null);
}

/**
 * Pick the active branch from the accessible list: assigned branch → stored choice → first item.
 * Mirrors backend `branchesForUser` (manager/staff see one branch; owner may see many).
 */
export function pickActiveBranch(
  list: Branch[],
  userBranchId: string | null | undefined,
  storedBranchId: string | null,
): Branch | null {
  if (list.length === 0) return null;
  const norm = (x: unknown) => (x === null || x === undefined ? '' : String(x));
  let selected: Branch | null = null;
  const ub = norm(userBranchId);
  if (ub) {
    selected = list.find((b) => norm(b.id) === ub) ?? null;
  }
  if (!selected) {
    const sb = norm(storedBranchId);
    if (sb) {
      selected = list.find((b) => norm(b.id) === sb) ?? null;
    }
  }
  if (!selected) {
    selected = list[0];
  }
  return selected;
}

/**
 * Reconcile `activeBranch` with the current branch list and user (e.g. after login hydration
 * or when bootstrap short-circuits because auth stores are already warm).
 */
export function reconcileActiveBranch(list: Branch[]): void {
  const user = get(currentUser);
  const userBranchId = user?.branch_id;
  const storedId = getStoredActiveBranchId();
  const current = get(activeBranch);

  if (list.length === 0) {
    if (current !== null) setActiveBranch(null);
    return;
  }

  const picked = pickActiveBranch(list, userBranchId, storedId);
  if (!picked) return;
  if (current?.id !== picked.id) {
    setActiveBranch(picked);
  }
}
