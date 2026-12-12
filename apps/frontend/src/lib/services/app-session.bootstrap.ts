import { goto } from '$app/navigation';
import { get } from 'svelte/store';
import { APP_CONFIG } from '$lib/config/app.config';
import { apexRootDomain } from '$lib/utils/host-access';
import { currentUser, authReady } from '$lib/stores/auth.store';
import {
	branches,
	setBranchList,
	setActiveBranch,
	clearBranchContext,
	pickActiveBranch,
	reconcileActiveBranch,
	resyncBranchListForCurrentUser,
	getStoredActiveBranchId,
} from '$lib/stores/branch.store';
import type { AuthUser, Branch } from '$lib/types';

/**
 * Send the user to the marketing-host login, preserving return path.
 * Uses full `location.replace` when a tenant root domain is configured so
 * `tenant.localhost` / production subdomains never hit `/login` in-place.
 */
export async function navigateToMainLogin(redirectPath: string): Promise<void> {
	const root = (APP_CONFIG.rootDomain ?? '').trim();
	const target = `/login?redirect=${encodeURIComponent(redirectPath)}`;
	if (typeof window === 'undefined' || !root) {
		return goto(target);
	}

	const url = new URL(window.location.href);
	if (root === 'localhost') {
		url.protocol = `${APP_CONFIG.tenantDevScheme ?? 'http'}:`;
		url.host = `localhost:${Number(APP_CONFIG.tenantDevPort ?? 5173) || 5173}`;
	} else {
		url.protocol = 'https:';
		url.host = apexRootDomain(root);
	}
	url.pathname = '/login';
	url.search = `?redirect=${encodeURIComponent(redirectPath)}`;
	window.location.replace(url.toString());
	return Promise.resolve();
}

/**
 * Hydrates user + branches for the (app) shell.
 *
 * Only calls /v1/auth/session ONCE — subsequent navigations within the SPA
 * reuse the already-resolved stores, making page transitions instant.
 */
export async function bootstrapAppSession(
	fetchImpl: typeof fetch,
	redirectPath: string,
): Promise<void> {
	const token = localStorage.getItem('dd_token');
	if (!token) {
		await navigateToMainLogin(redirectPath);
		return;
	}

	// Already hydrated from a previous navigation — skip the API call entirely.
	if (get(authReady) && get(currentUser) !== null) {
		resyncBranchListForCurrentUser();
		reconcileActiveBranch(get(branches));
		return;
	}

	authReady.set(false);
	currentUser.set(null);

	const authHeaders = {
		Accept: 'application/json',
		Authorization: `Bearer ${token}`,
	} as const;

	let sessionRes: Response;
	try {
		sessionRes = await fetchImpl(`${APP_CONFIG.apiBaseUrl}/v1/auth/session`, {
			headers: authHeaders,
		});
	} catch {
		localStorage.removeItem('dd_token');
		clearBranchContext();
		await navigateToMainLogin(redirectPath);
		return;
	}

	if (!sessionRes.ok) {
		localStorage.removeItem('dd_token');
		clearBranchContext();
		await navigateToMainLogin(redirectPath);
		return;
	}

	let data: { user?: unknown; data?: Branch[] };
	try {
		data = await sessionRes.json();
	} catch {
		localStorage.removeItem('dd_token');
		clearBranchContext();
		await navigateToMainLogin(redirectPath);
		return;
	}

	if (data.user == null || typeof data.user !== 'object') {
		localStorage.removeItem('dd_token');
		clearBranchContext();
		await navigateToMainLogin(redirectPath);
		return;
	}

	currentUser.set(data.user as AuthUser);

	try {
		const list: Branch[] = Array.isArray(data.data) ? data.data : [];
		setBranchList(list);

		const user = data.user as AuthUser;
		const userBranchId = user?.branch_id;
		const storedBranchId = getStoredActiveBranchId();
		const selected = pickActiveBranch(list, userBranchId, storedBranchId);
		setActiveBranch(selected);
	} catch {
		setBranchList([]);
		setActiveBranch(null);
	}

	authReady.set(true);
}
