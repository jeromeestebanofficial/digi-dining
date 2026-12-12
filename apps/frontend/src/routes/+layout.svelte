<script lang="ts">
	import '../app.css';
	import { onMount } from 'svelte';
	import { browser } from '$app/environment';
	import { get } from 'svelte/store';
	import { navigating, page } from '$app/stores';
	import { APP_CONFIG } from '$lib/config/app.config';
	import { apexRootDomain, normalizeViteRootDomain } from '$lib/utils/host-access';
	import { storefrontData, detectedSubdomain, detectedBranchSubdomain } from '$lib/stores/storefront.store';
	import StatusState from '$lib/components/ui/StatusState.svelte';
	let { children } = $props();

	const ogImage = $derived.by(
		() => `${get(page).url.origin}/logos/Horizontal%20Lockup.png`,
	);

	// Browser network state only — no extra API ping on every load (that competed with /auth/me + routes).
	let isOffline = $state(browser ? !navigator.onLine : false);
	let invalidTenant = $state(false);

	$effect(() => {
		if (!browser) return;
		document.documentElement.classList.toggle('app-is-offline', isOffline);
	});

	/**
	 * Extract tenant subdomain from the current host (`{tenant}.{apex}`).
	 * Returns null on the marketing apex, on `www.{apex}` (optional DNS), or when unset.
	 * DNS is typically `{apex}` + `*.{apex}` for multi-tenant; `www` is not required.
	 */
	function extractSubdomains(): { tenant: string | null; branch: string | null } {
		const apex = apexRootDomain(APP_CONFIG.rootDomain ?? '');
		if (!apex) return { tenant: null, branch: null };

		const host = window.location.host;
		const hostWithoutPort = host.replace(/:\d+$/, '');

		const suffix = apex === 'localhost' ? `.localhost` : `.${apex}`;

		if (!hostWithoutPort.endsWith(suffix)) return { tenant: null, branch: null };

		const labels = hostWithoutPort.slice(0, -suffix.length).split('.').filter(Boolean);
		if (labels.length === 0 || labels[0] === 'www') return { tenant: null, branch: null };
		if (labels.length === 1) return { tenant: labels[0], branch: null };

		return {
			tenant: labels[labels.length - 1] ?? null,
			branch: labels[0] ?? null
		};
	}

	type SkeletonKind = 'dashboard' | 'pos' | 'kds' | 'staff' | 'branch' | 'menus' | 'settings' | 'billing' | 'auth' | 'public';

	function skeletonVariant(pathname: string): SkeletonKind {
		if (pathname === '/login' || pathname === '/register' || pathname === '/forgot-password' || pathname.startsWith('/reset-password') || pathname.startsWith('/verify-email') || pathname.startsWith('/accept-invite')) return 'auth';
		if (pathname === '/' || pathname === '/order') return 'public';
		if (pathname === '/dashboard') return 'dashboard';
		if (pathname.startsWith('/point-of-sale') && !pathname.includes('history')) return 'pos';
		if (pathname === '/kds') return 'kds';
		if (pathname.startsWith('/staff')) return 'staff';
		if (pathname.startsWith('/branch')) return 'branch';
		if (pathname.startsWith('/menus')) return 'menus';
		if (pathname.startsWith('/settings')) return 'settings';
		if (pathname.startsWith('/manage-subscription') || pathname.includes('subscription')) return 'billing';
		return 'dashboard';
	}

	onMount(() => {
		const subs = extractSubdomains();
		const sub = subs.tenant;
		detectedSubdomain.set(sub);
		detectedBranchSubdomain.set(subs.branch);

		(async () => {
			const rootRaw = APP_CONFIG.rootDomain ?? '';
			if (!normalizeViteRootDomain(rootRaw)) return;

			const apex = apexRootDomain(rootRaw);
			const host = window.location.host;
			const path = window.location.pathname;
			const isPublicAuthPath =
				path === '/login' ||
				path === '/register' ||
				path === '/forgot-password' ||
				path.startsWith('/reset-password') ||
				path.startsWith('/verify-email');

			const hostWithoutPort = host.replace(/:\d+$/, '');
			const bareRoot =
				hostWithoutPort === apex || hostWithoutPort === `www.${apex}`;

			if (bareRoot) {
				// Only redirect the homepage "/" to marketing (don't break /login, /register, etc).
				if (path === '/' || path === '') {
					const marketing = (APP_CONFIG.marketingUrl ?? '').trim();
					if (marketing) {
						window.location.replace(marketing);
					}
				}
				return;
			}

			if (!sub) return;

			// Public/auth pages must never be served on tenant subdomains.
			if (isPublicAuthPath) {
				invalidTenant = true;
				return;
			}

			// On the landing page ("/"), fetch storefront data for the restaurant.
			// On app pages ("/dashboard", etc.), just validate the tenant exists.
			const api = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

			const isPublicOrderPath = path === '/order' || path === '/order/' || path.startsWith('/order/');
			if (path === '/' || path === '' || isPublicOrderPath) {
				try {
					const storefrontUrl = new URL(`${api}/v1/storefront/${encodeURIComponent(sub)}`);
					if (subs.branch) storefrontUrl.searchParams.set('branch_subdomain', subs.branch);
					const res = await fetch(storefrontUrl.toString(), {
						headers: { Accept: 'application/json' },
					});
					if (res.ok) {
						const data = await res.json();
						storefrontData.set(data);
					} else {
						invalidTenant = true;
					}
				} catch {
					// API unreachable — don't hard-block.
				}
			}
		})();

		isOffline = !navigator.onLine;
		const sync = () => {
			isOffline = !navigator.onLine;
		};
		window.addEventListener('online', sync);
		window.addEventListener('offline', sync);
		return () => {
			window.removeEventListener('online', sync);
			window.removeEventListener('offline', sync);
			document.documentElement.classList.remove('app-is-offline');
		};
	});
</script>

<svelte:head>
	<meta property="og:image" content={ogImage} />
	<meta name="twitter:card" content="summary_large_image" />
	<meta name="twitter:image" content={ogImage} />
</svelte:head>

{#if isOffline}
	<div class="offline-banner" role="status" aria-live="polite">
		<span class="offline-banner__dot" aria-hidden="true"></span>
		<span class="offline-banner__text">Offline mode — changes will sync when you reconnect.</span>
	</div>
{/if}

{#if invalidTenant}
	<StatusState
		code="404"
		title="Tenant not found"
		message="This subdomain is not registered. Please check your link or contact the business owner."
		backLabel="Go Back"
		backHref="/"
		homeHref="/"
		homeLabel="Home"
	/>
{:else}
	{#if $navigating}
		{@const targetPath = $navigating?.to?.url?.pathname ?? $page.url.pathname}
		{@const variant = skeletonVariant(targetPath)}

		{#if variant === 'dashboard'}
			<div class="sk-dashboard">
				<div class="sk-dashboard__topbar"><div class="sk sk-chip"></div><div class="sk sk-line" style="width:180px"></div></div>
				<div class="sk sk-title" style="width:280px"></div>
				<div class="sk sk-line" style="width:200px;margin-top:8px"></div>
				<div class="sk-dashboard__cards">
					{#each {length: 6} as _}<div class="sk-surface"><div class="sk sk-card"></div></div>{/each}
				</div>
			</div>
		{:else if variant === 'pos'}
			<div class="sk-pos">
				<div class="sk-pos__main">
					<div class="sk-row"><div class="sk sk-btn"></div><div class="sk sk-input" style="flex:1"></div></div>
					<div class="sk-pos__categories">{#each {length: 5} as _}<div class="sk sk-pill" style="width:120px;flex-shrink:0"></div>{/each}</div>
					<div class="sk-pos__products">{#each {length: 9} as _}<div class="sk-surface"><div class="sk sk-card" style="height:140px"></div></div>{/each}</div>
				</div>
				<div class="sk-pos__sidebar">
					<div class="sk sk-title" style="width:100px"></div>
					<div class="sk sk-input"></div>
					<div class="sk-stack">{#each {length: 3} as _}<div class="sk sk-line"></div>{/each}</div>
					<div class="sk sk-btn" style="width:100%;height:48px;margin-top:auto"></div>
				</div>
			</div>
		{:else if variant === 'kds'}
			<div class="sk-kds">
				<div class="sk-row"><div class="sk sk-btn"></div><div class="sk sk-title" style="width:180px"></div></div>
				<div class="sk-kds__lanes">{#each {length: 3} as _}<div class="sk-kds__lane"><div class="sk sk-line" style="width:80px"></div>{#each {length: 2} as __}<div class="sk-surface"><div class="sk sk-card"></div></div>{/each}</div>{/each}</div>
			</div>
		{:else if variant === 'staff'}
			<div class="sk-staff">
				<div class="sk sk-title" style="width:200px"></div>
				<div class="sk-staff__tabs">{#each {length: 3} as _}<div class="sk sk-pill" style="width:80px"></div>{/each}</div>
				<div class="sk-surface"><div class="sk-staff__table">{#each {length: 5} as _}<div class="sk sk-table-row"></div>{/each}</div></div>
			</div>
		{:else if variant === 'branch'}
			<div class="sk-branch">
				<div class="sk sk-title" style="width:200px"></div>
				<div class="sk sk-input" style="width:300px"></div>
				<div class="sk-branch__grid">{#each {length: 4} as _}<div class="sk-surface"><div class="sk sk-card" style="height:160px"></div></div>{/each}</div>
			</div>
		{:else if variant === 'menus'}
			<div class="sk-menus">
				<div class="sk-menus__sidebar">{#each {length: 6} as _}<div class="sk sk-nav-item"></div>{/each}</div>
				<div class="sk-menus__items">{#each {length: 8} as _}<div class="sk-surface"><div class="sk sk-card" style="height:130px"></div></div>{/each}</div>
			</div>
		{:else if variant === 'settings'}
			<div class="sk-settings">
				<div class="sk sk-title" style="width:200px"></div>
				<div class="sk-settings__cards">{#each {length: 3} as _}<div class="sk-surface"><div class="sk-stack"><div class="sk sk-line" style="width:60%"></div><div class="sk sk-input"></div><div class="sk sk-input"></div></div></div>{/each}</div>
			</div>
		{:else if variant === 'billing'}
			<div class="sk-billing">
				<div class="sk sk-title" style="width:240px"></div>
				<div class="sk-billing__plans">{#each {length: 3} as _}<div class="sk-surface"><div class="sk sk-card" style="height:200px"></div></div>{/each}</div>
				<div class="sk-surface" style="margin-top:16px"><div class="sk-stack">{#each {length: 3} as _}<div class="sk sk-table-row"></div>{/each}</div></div>
			</div>
		{:else if variant === 'auth'}
			<div class="sk-auth">
				<div class="sk-auth__card sk-surface">
					<div class="sk sk-title" style="width:55%"></div>
					<div class="sk sk-line" style="margin-top:10px;width:72%"></div>
					<div class="sk-stack" style="margin-top:24px"><div class="sk sk-input"></div><div class="sk sk-input"></div><div class="sk sk-btn" style="width:100%;height:48px"></div></div>
				</div>
			</div>
		{:else}
			<div class="sk-dashboard">
				<div class="sk sk-title" style="width:300px;margin:40px auto"></div>
				<div class="sk sk-line" style="width:200px;margin:0 auto"></div>
			</div>
		{/if}
	{:else}
		{@render children()}
	{/if}
{/if}

<style>
	/* In document flow above route tree — no overlay; see app.css html.app-is-offline for full-height shells */
	.offline-banner {
		flex-shrink: 0;
		display: flex;
		align-items: center;
		justify-content: center;
		gap: var(--space-sm, 8px);
		width: 100%;
		height: 36px;
		min-height: 36px;
		max-height: 36px;
		box-sizing: border-box;
		padding: 0 max(12px, env(safe-area-inset-left)) 0 max(12px, env(safe-area-inset-right));
		background: var(--color-text-ink);
		color: var(--color-canvas-bone);
		font-size: var(--text-xs);
		font-weight: 800;
		letter-spacing: 0.04em;
		text-transform: uppercase;
		border-bottom: 1px solid rgba(255, 255, 255, 0.08);
		overflow: hidden;
	}

	.offline-banner__dot {
		width: 8px;
		height: 8px;
		border-radius: 9999px;
		background: var(--color-brand-persimmon);
		flex-shrink: 0;
		animation: offline-banner-pulse 2s ease-in-out infinite;
	}

	.offline-banner__text {
		text-align: center;
		line-height: 1.2;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		max-width: min(100%, 92vw);
	}

	@keyframes offline-banner-pulse {
		0%,
		100% {
			opacity: 1;
		}
		50% {
			opacity: 0.45;
		}
	}

</style>
