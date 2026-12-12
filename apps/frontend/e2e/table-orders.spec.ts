import { expect, test, type Page, type Route } from '@playwright/test';

/** Stable UUIDs for mocks */
const BRANCH_ID = '10000000-0000-4000-8000-000000000001';
const TENANT_ID = '10000000-0000-4000-8000-000000000099';
const TABLE_A_ID = '20000000-0000-4000-8000-000000000001';
const TABLE_B_ID = '20000000-0000-4000-8000-000000000002';
const ORDER_ID = '30000000-0000-4000-8000-000000000001';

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
	id: 'u-e2e-001',
	name: 'E2E Staff',
	email: 'fixture-owner@example.com',
	tenant_id: TENANT_ID,
	/** Required when `VITE_ROOT_DOMAIN` is set (e.g. localhost): staff must match `{sub}.localhost`. */
	tenant_subdomain: 'main',
	branch_subdomain: null,
	branch_id: BRANCH_ID,
	role: 'manager',
	email_verified_at: '2026-01-01T00:00:00.000000Z',
	is_active: true,
	permissions: [
		'orders.view',
		'orders.create',
		'tables.session.start',
		'tables.session.end',
		'tables.timer',
		'branches.update',
	],
	session_timeout_enabled: false,
	session_timeout_minutes: 30,
};

function tableRow(id: string, name: string, sessions: number, active: boolean) {
	return {
		id,
		tenant_id: TENANT_ID,
		branch_id: BRANCH_ID,
		name,
		capacity: 4,
		is_active: active,
		active_session_count: sessions,
		active_session:
			sessions > 0
				? {
						id: 'sess-1',
						status: 'active',
						opened_at: '2026-01-01T12:00:00.000000Z',
						seat_timer_started_at: null,
						seat_timer_deadline_at: null,
					}
				: null,
		active_qr_code: null,
		deleted_at: null,
		created_at: '2026-01-01T00:00:00.000000Z',
		updated_at: '2026-01-01T00:00:00.000000Z',
	};
}

const mockOrderReady = {
	id: ORDER_ID,
	branch_id: BRANCH_ID,
	table_id: TABLE_B_ID,
	table_label: 'Table B',
	payment_status: 'unpaid',
	order_number: 'E2E-0001',
	type: 'dine_in',
	status: 'ready',
	source: 'pos',
	subtotal: '100.00',
	tax_amount: '12.00',
	discount_amount: '0.00',
	total_amount: '112.00',
	note: null,
	kitchen_accepted_at: '2026-01-01T12:00:00.000000Z',
	created_at: '2026-01-01T12:30:00.000000Z',
	updated_at: '2026-01-01T12:30:00.000000Z',
	items: [
		{
			id: 'line-1',
			menu_item_id: 'mi-1',
			name: 'Test Burger',
			quantity: 1,
			unit_price: '100.00',
			line_total: '100.00',
			note: null,
			status: 'received',
			modifiers: [],
			variants: [],
		},
	],
};

function pathnameFromRoute(route: Route): string {
	try {
		return new URL(route.request().url()).pathname;
	} catch {
		return '';
	}
}

async function installTableOrdersMocks(page: Page) {
	await page.addInitScript(() => {
		localStorage.setItem('dd_token', 'e2e-playwright-token');
	});

	const json = (data: unknown) => ({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify(data),
	});

	/**
	 * Match by pathname so we intercept regardless of host/port (8000 API, 4173 preview `/api` proxy, etc.).
	 */
	await page.route(
		(url: URL) => url.pathname.includes('/v1/'),
		async (route) => {
			const req = route.request();
			const method = req.method();
			const path = pathnameFromRoute(route);
			const url = req.url();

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

			if (path.match(/\/orders\/[^/]+\/status$/) && method === 'PATCH') {
				let nextStatus = mockOrderReady.status;
				try {
					const raw = req.postData();
					if (raw) nextStatus = (JSON.parse(raw) as { status?: string }).status ?? nextStatus;
				} catch {
					/* ignore */
				}
				await route.fulfill(json({ data: { ...mockOrderReady, status: nextStatus } }));
				return;
			}

			if (path.includes('/orders') && method === 'GET') {
				const hasTable =
					url.includes(`table_id=${TABLE_B_ID}`) || url.includes(`table_id=${encodeURIComponent(TABLE_B_ID)}`);
				const branchOk = url.includes(BRANCH_ID);
				if (!branchOk) {
					await route.fulfill(json({ data: [] }));
					return;
				}
				if (hasTable || (url.includes('type=dine_in') && url.includes('active=1'))) {
					await route.fulfill(json({ data: [mockOrderReady] }));
					return;
				}
				await route.fulfill(json({ data: [] }));
				return;
			}

			if (path.includes('/tables') && method === 'GET' && !path.includes('/transfer') && !path.includes('/session')) {
				const oneTable = url.match(/\/tables\/([0-9a-f-]{36})/i);
				if (oneTable?.[1]) {
					const id = oneTable[1];
					const row =
						id === TABLE_A_ID
							? tableRow(TABLE_A_ID, 'Table A', 0, true)
							: id === TABLE_B_ID
								? tableRow(TABLE_B_ID, 'Table B', 1, true)
								: tableRow(id, 'Table', 0, true);
					await route.fulfill(
						json({
							data: row,
							meta: {
								seat_timer_enabled: false,
								seat_timer_limit_minutes: null,
								seat_timer_auto_start_on_served: false,
							},
						}),
					);
					return;
				}

				await route.fulfill(
					json({
						data: [tableRow(TABLE_A_ID, 'Table A', 0, true), tableRow(TABLE_B_ID, 'Table B', 1, true)],
						meta: {
							seat_timer_enabled: false,
							seat_timer_limit_minutes: null,
							seat_timer_auto_start_on_served: false,
						},
					}),
				);
				return;
			}

			await route.fulfill(json({ data: null, message: 'e2e stub' }));
		},
	);
}

test.describe('/table-orders', () => {
	test('redirects unauthenticated users to login', async ({ page }) => {
		await page.addInitScript(() => {
			try {
				localStorage.clear();
				sessionStorage.clear();
			} catch {
				/* ignore */
			}
		});
		await page.goto('/table-orders', { waitUntil: 'commit' });
		await expect(page).toHaveURL((url) => /\/login/.test(url.pathname), { timeout: 25_000 });
	});

	test.describe('with mocked session + APIs', () => {
		test.use({
			baseURL: 'http://main.localhost:5173',
			/** Header hides POS link below 640px; floor layout assumes tablet+ for these flows. */
			viewport: { width: 1280, height: 720 },
		});

		test.beforeEach(async ({ page }) => {
			await installTableOrdersMocks(page);
		});

		test('shows header, stats, and table cards after load', async ({ page }) => {
			await page.goto('/table-orders');
			await expect(page.locator('.hdr-page-name')).toContainText('Table Orders');
			await expect(page.locator('.stats-bar').getByText('OCCUPIED', { exact: true })).toBeVisible();
			await expect(page.getByRole('button', { name: /Table A/i })).toBeVisible({ timeout: 20_000 });
			await expect(page.getByRole('button', { name: /Table B/i })).toBeVisible();
		});

		test('search filters table cards', async ({ page }) => {
			await page.goto('/table-orders');
			await expect(page.getByRole('button', { name: /Table A/i })).toBeVisible({ timeout: 20_000 });
			await page.locator('.fl-search input').fill('Table B');
			await expect(page.getByRole('button', { name: /Table B/i })).toBeVisible();
			await expect(page.getByRole('button', { name: /Table A/i })).not.toBeVisible();
		});

		test('filter pills narrow the grid', async ({ page }) => {
			await page.goto('/table-orders');
			await expect(page.getByRole('button', { name: /Table A/i })).toBeVisible({ timeout: 20_000 });
			await page.getByRole('button', { name: 'Occupied', exact: true }).click();
			await expect(page.getByRole('button', { name: /Table B/i })).toBeVisible();
			await expect(page.getByRole('button', { name: /Table A/i })).not.toBeVisible();
		});

		test('selecting a table opens the side panel with Orders / Manage', async ({ page }) => {
			await page.goto('/table-orders');
			await expect(page.getByRole('button', { name: /Table B/i })).toBeVisible({ timeout: 20_000 });
			await page.getByRole('button', { name: /Table B/i }).click();
			await expect(page.locator('.panel-table-name')).toContainText('Table B');
			await expect(page.getByRole('button', { name: 'Orders', exact: true })).toBeVisible();
			await expect(page.getByRole('button', { name: 'Manage', exact: true })).toBeVisible();
			await expect(page.locator('aside.order-panel').getByText('#E2E-0001')).toBeVisible();
		});

		test('Open POS link navigates to point-of-sale', async ({ page }) => {
			await page.goto('/table-orders');
			await expect(page.locator('.hdr-page-name')).toContainText('Table Orders');
			const posLink = page.getByRole('link', { name: /point of sale/i });
			await expect(posLink).toBeVisible();
			await Promise.all([
				page.waitForURL(/\/point-of-sale/, { timeout: 15_000 }),
				posLink.click(),
			]);
		});

		test('Add Table opens modal and Cancel closes it', async ({ page }) => {
			await page.goto('/table-orders');
			await expect(page.getByRole('button', { name: /Table A/i })).toBeVisible({ timeout: 20_000 });
			await page.getByRole('button', { name: /Add Table/i }).click();
			await expect(page.getByRole('heading', { name: /Add Table/i })).toBeVisible();
			await page.getByRole('button', { name: 'Cancel', exact: true }).click();
			await expect(page.getByRole('heading', { name: /Add Table/i })).not.toBeVisible();
		});

		test('back button goes to dashboard', async ({ page }) => {
			await page.goto('/table-orders');
			await expect(page.locator('.hdr-page-name')).toContainText('Table Orders');
			await Promise.all([
				page.waitForURL(/\/dashboard/, { timeout: 15_000 }),
				page.getByRole('button', { name: /Back to dashboard/i }).click(),
			]);
		});
	});
});
