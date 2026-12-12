import { expect, test, type Page, type Route } from '@playwright/test';

const BRANCH_ID = '10000000-0000-4000-8000-000000000001';
const TENANT_ID = '10000000-0000-4000-8000-000000000099';
const ORDER_ID = '30000000-0000-4000-8000-000000000011';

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

const sessionUser = {
	id: 'u-kds-e2e',
	name: 'E2E Kitchen',
	email: 'fixture-owner@example.com',
	tenant_id: TENANT_ID,
	tenant_subdomain: 'main',
	branch_subdomain: null,
	branch_id: BRANCH_ID,
	role: 'manager',
	email_verified_at: '2026-01-01T00:00:00.000000Z',
	is_active: true,
	permissions: ['kds.view', 'kds.advance', 'orders.view', 'branches.update'],
	session_timeout_enabled: false,
	session_timeout_minutes: 30,
};

function mkOrder(status: string) {
	const now = new Date().toISOString();
	return {
		id: ORDER_ID,
		branch_id: BRANCH_ID,
		table_id: null,
		table_label: 'Table 7',
		payment_status: 'unpaid',
		order_number: 'KDS-0101',
		type: 'dine_in',
		status,
		source: 'pos',
		subtotal: '50.00',
		tax_amount: '6.00',
		discount_amount: '0.00',
		total_amount: '56.00',
		note: null,
		kitchen_accepted_at: status === 'received' ? null : now,
		created_at: now,
		updated_at: now,
		items: [
			{
				id: 'line-kds-1',
				menu_item_id: 'mi-1',
				name: 'Ramen',
				quantity: 2,
				unit_price: '25.00',
				line_total: '50.00',
				note: null,
				status: 'received',
				modifiers: [],
				variants: [],
			},
		],
	};
}

function pathnameFromRoute(route: Route): string {
	try {
		return new URL(route.request().url()).pathname;
	} catch {
		return '';
	}
}

async function installKdsMocks(page: Page) {
	await page.addInitScript(() => {
		localStorage.setItem('dd_token', 'e2e-kds-token');
	});

	let queueOrder = mkOrder('received');

	const json = (data: unknown) => ({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify(data),
	});

	await page.route(
		(url: URL) => url.pathname.includes('/v1/'),
		async (route) => {
			const req = route.request();
			const method = req.method();
			const path = pathnameFromRoute(route);

			if (path.endsWith('/auth/session') && method === 'GET') {
				await route.fulfill(
					json({
						user: sessionUser,
						data: [branchPayload],
					}),
				);
				return;
			}

			if (path.match(/\/branches\/[^/]+\/settings$/) && method === 'GET') {
				await route.fulfill(json({ data: {} }));
				return;
			}

			if (path.includes('/kds/queue') && method === 'GET') {
				await route.fulfill(json({ data: [queueOrder] }));
				return;
			}

			if (path.includes('/kds/orders/') && path.endsWith('/advance') && method === 'POST') {
				const nextMap: Record<string, string> = {
					received: 'preparing',
					preparing: 'ready',
					ready: 'served',
				};
				const cur = queueOrder.status;
				const next = nextMap[cur] ?? cur;
				queueOrder = { ...queueOrder, status: next, updated_at: new Date().toISOString() };
				if (cur === 'received') {
					queueOrder = {
						...queueOrder,
						kitchen_accepted_at: new Date().toISOString(),
					};
				}
				await route.fulfill(json({ data: queueOrder }));
				return;
			}

			await route.fulfill(json({ data: null, message: 'e2e kds stub' }));
		},
	);
}

test.describe('/kds', () => {
	test('redirects unauthenticated users to login', async ({ page }) => {
		await page.addInitScript(() => {
			try {
				localStorage.clear();
				sessionStorage.clear();
			} catch {
				/* ignore */
			}
		});
		await page.goto('/kds', { waitUntil: 'commit' });
		await expect(page).toHaveURL((url) => /\/login/.test(url.pathname), { timeout: 25_000 });
	});

	test.describe('with mocked session + APIs', () => {
		test.use({
			baseURL: 'http://main.localhost:5173',
			viewport: { width: 1280, height: 900 },
		});

		test.beforeEach(async ({ page }) => {
			await installKdsMocks(page);
		});

		test('shows Kitchen Display header and ticket with advance action', async ({ page }) => {
			await page.goto('/kds');
			await expect(page.locator('.kds-topbar-page-name')).toContainText('Kitchen Display', { timeout: 25_000 });
			await expect(page.getByText('#KDS-0101', { exact: true }).first()).toBeVisible();
			await expect(page.locator('.kds-card .kds-cta').filter({ hasText: /Start Preparing/i })).toBeVisible();
		});

		test('advance moves ticket through preparing to ready', async ({ page }) => {
			await page.goto('/kds');
			await expect(page.locator('.kds-card .kds-cta').filter({ hasText: /Start Preparing/i })).toBeVisible({
				timeout: 25_000,
			});
			await page.locator('.kds-card .kds-cta').filter({ hasText: /Start Preparing/i }).click();
			await expect(page.locator('.kds-card .kds-cta').filter({ hasText: /Mark Ready/i })).toBeVisible();
			await page.locator('.kds-card .kds-cta').filter({ hasText: /Mark Ready/i }).click();
			await expect(page.locator('.kds-card .kds-cta').filter({ hasText: /Bump/i })).toBeVisible();
		});
	});
});
