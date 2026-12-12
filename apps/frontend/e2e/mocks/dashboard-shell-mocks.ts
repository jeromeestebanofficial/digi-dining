import type { Page, Route } from '@playwright/test';

/** Re-export for specs — stable IDs aligned with other e2e mocks */
export const BRANCH_ID = '10000000-0000-4000-8000-000000000001';
export const TENANT_ID = '10000000-0000-4000-8000-000000000099';

const branchPayload = {
	id: BRANCH_ID,
	tenant_id: TENANT_ID,
	subdomain: 'main',
	name: 'Main Branch',
	address: '1 Test St',
	city: 'City',
	country: 'PH',
	latitude: null,
	longitude: null,
	timezone: 'Asia/Manila',
	currency: 'PHP',
	currency_locked_at: null,
	exchange_rate_strategy: 'per_transaction',
	is_active: true,
	created_at: '2026-01-01T00:00:00.000000Z',
	updated_at: '2026-01-01T00:00:00.000000Z',
};

/** Owner on localhost — no tenant subdomain redirect when `VITE_ROOT_DOMAIN` is unset */
export const dashboardOwnerSession = {
	id: 'u-dash-e2e',
	name: 'E2E Owner',
	email: 'fixture-owner@example.com',
	tenant_id: TENANT_ID,
	tenant_name: 'E2E Restaurant',
	tenant_subdomain: null,
	branch_subdomain: null,
	branch_id: BRANCH_ID,
	role: 'owner',
	email_verified_at: '2026-01-01T00:00:00.000000Z',
	is_active: true,
	permissions: [
		'dashboard.view',
		'orders.view',
		'orders.create',
		'menu.view',
		'inventory.view',
		'staff.view',
		'branches.view',
		'branches.update',
	],
	session_timeout_enabled: false,
	session_timeout_minutes: 30,
};

function pathnameFromRoute(route: Route): string {
	try {
		return new URL(route.request().url()).pathname;
	} catch {
		return '';
	}
}

export async function installDashboardShellMocks(page: Page) {
	await page.addInitScript(() => {
		localStorage.setItem('dd_token', 'e2e-dashboard-shell-token');
	});

	const json = (data: unknown) => ({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify(data),
	});

	const emptyPaginated = { data: [], current_page: 1, last_page: 1, per_page: 25, total: 0 };

	const minimalBranchOps = {
		occupancy: { active: 0, total: 0, rate: 0 },
		stock_alerts: { total: 0, oos: 0, low_stock: 0 },
		avg_fulfillment_seconds: null,
		total_orders: 0,
		total_sales: 0,
		sales_by_category: [],
		sales_by_hour: [],
		sales_trend: [],
		recent_voids: [],
	};

	const minimalMatrix = {
		items: [],
		medians: { total_quantity_sold: 0, contribution_margin_per_unit: 0 },
		averages: { total_quantity_sold: 0, contribution_margin_per_unit: 0 },
		categories: [],
	};

	const minimalBusiness = {
		summary: {
			total_revenue: 0,
			total_tax: 0,
			total_discounts: 0,
			total_refunds: 0,
			total_orders: 0,
			total_voids: 0,
			total_cancels: 0,
		},
		today: { revenue: 0, orders: 0 },
		yesterday: { revenue: 0, orders: 0 },
		top_branches: [],
		branch_count: 1,
	};

	const minimalPayables = {
		overdue: [],
		due_soon: [],
		upcoming: [],
		counts: { overdue: 0, due_soon: 0, upcoming: 0 },
	};

	await page.route(
		(url: URL) => url.pathname.includes('/v1/'),
		async (route) => {
			const req = route.request();
			const method = req.method();
			const urlPath = pathnameFromRoute(route);

			if (urlPath.endsWith('/auth/session') && method === 'GET') {
				await route.fulfill(
					json({
						user: dashboardOwnerSession,
						data: [branchPayload],
					}),
				);
				return;
			}

			if (urlPath.match(/\/branches\/[^/]+\/settings$/) && method === 'GET') {
				await route.fulfill(json({ data: {} }));
				return;
			}

			if (urlPath.includes('/inventory-catalog') && method === 'GET') {
				await route.fulfill(json(emptyPaginated));
				return;
			}

			if (urlPath.includes('/menu/categories') && method === 'GET') {
				await route.fulfill(json({ data: [] }));
				return;
			}

			if (urlPath.includes('/menu/items') && method === 'GET') {
				await route.fulfill(json({ data: [] }));
				return;
			}

			if (urlPath.includes('/inventory/stats') && method === 'GET') {
				await route.fulfill(json({ data: { total: 0, lowStock: 0, oos: 0, expiring: 0 } }));
				return;
			}

			if (urlPath.includes('/orders/summary') && method === 'GET') {
				await route.fulfill(
					json({
						data: {
							today_orders: 0,
							today_revenue: 0,
							active_orders: 0,
							avg_order_value: 0,
						},
					}),
				);
				return;
			}

			if (urlPath.includes('/tables') && method === 'GET' && !urlPath.includes('/transfer') && !urlPath.includes('/session')) {
				await route.fulfill(json({ data: [] }));
				return;
			}

			if (urlPath.endsWith('/auth/security/pin') && method === 'GET') {
				await route.fulfill(
					json({
						data: {
							pin_set: true,
							pin_must_change: false,
							pin_locked: false,
							pin_locked_until: null,
						},
					}),
				);
				return;
			}

			if (urlPath.includes('/payables/dashboard') && method === 'GET') {
				await route.fulfill(json({ data: minimalPayables }));
				return;
			}

			if (urlPath.includes('/notifications/unread-count') && method === 'GET') {
				await route.fulfill(json({ count: 0 }));
				return;
			}

			if (urlPath.includes('/reports/business') && !urlPath.includes('export') && method === 'GET') {
				await route.fulfill(json(minimalBusiness));
				return;
			}

			if (urlPath.includes('/reports/branch-ops') && !urlPath.includes('export') && method === 'GET') {
				await route.fulfill(json(minimalBranchOps));
				return;
			}

			if (urlPath.includes('/reports/menu-engineering-matrix') && method === 'GET') {
				await route.fulfill(json(minimalMatrix));
				return;
			}

			if (urlPath.includes('/branches') && method === 'GET' && !urlPath.match(/\/branches\/[^/]+$/)) {
				await route.fulfill(json({ data: [branchPayload] }));
				return;
			}

			await route.fulfill(json({ data: null, message: 'e2e dashboard stub' }));
		},
	);
}
