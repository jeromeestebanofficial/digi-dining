import { expect, test, type Page, type Route } from '@playwright/test';

const BRANCH_ID = '10000000-0000-4000-8000-000000000001';
const TENANT_ID = '10000000-0000-4000-8000-000000000099';
const TABLE_A_ID = '20000000-0000-4000-8000-000000000001';
const TABLE_B_ID = '20000000-0000-4000-8000-000000000002';
const ORDER_PREPARING = '30000000-0000-4000-8000-000000000001';
const ORDER_RECEIVED = '30000000-0000-4000-8000-000000000002';
const ORDER_SERVED = '30000000-0000-4000-8000-000000000003';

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
	id: 'u-e2e-orders-1',
	name: 'E2E Staff',
	email: 'fixture-owner@example.com',
	tenant_id: TENANT_ID,
	tenant_subdomain: 'main',
	branch_subdomain: null,
	branch_id: BRANCH_ID,
	role: 'manager',
	email_verified_at: '2026-01-01T00:00:00.000000Z',
	is_active: true,
	permissions: [
		'orders.view',
		'orders.create',
		'orders.void',
		'payments.refund',
		'branches.update',
	],
	session_timeout_enabled: false,
	session_timeout_minutes: 30,
};

type MockOrder = {
	id: string;
	branch_id: string;
	table_id: string | null;
	table_label: string | null;
	payment_status: string | null;
	order_number: string;
	type: 'dine_in' | 'takeout';
	status: string;
	source: string;
	created_by_name: string | null;
	subtotal: string;
	tax_amount: string;
	discount_amount: string;
	total_amount: string;
	note: string | null;
	kitchen_accepted_at: string | null;
	created_at: string;
	updated_at: string;
	items: {
		id: string;
		menu_item_id: string;
		name: string;
		quantity: number;
		unit_price: string;
		line_total: string;
		note: string | null;
		status: string;
		modifiers: { name: string }[];
		variants: unknown[];
	}[];
	payments?: {
		id: string;
		method: string;
		display_method: string;
		amount: string;
		status?: string;
		paid_at: string | null;
		receipt_number: string | null;
		refunded_amount?: string;
		refundable_amount?: string;
	}[];
};

function lineItem(id: string, name: string): MockOrder['items'][0] {
	return {
		id,
		menu_item_id: 'mi-1',
		name,
		quantity: 1,
		unit_price: '100.00',
		line_total: '100.00',
		note: null,
		status: 'received',
		modifiers: [],
		variants: [],
	};
}

function mkOrder(partial: Partial<MockOrder> & Pick<MockOrder, 'id' | 'order_number' | 'status'>): MockOrder {
	const now = new Date().toISOString();
	return {
		branch_id: BRANCH_ID,
		table_id: TABLE_A_ID,
		table_label: 'Table A',
		payment_status: 'unpaid',
		type: 'dine_in',
		source: 'pos',
		created_by_name: 'E2E Staff',
		subtotal: '100.00',
		tax_amount: '12.00',
		discount_amount: '0.00',
		total_amount: '112.00',
		note: null,
		items: [lineItem(`li-${partial.id}`, 'Test Burger')],
		created_at: now,
		updated_at: now,
		kitchen_accepted_at: '2026-01-01T12:00:00.000000Z',
		...partial,
	};
}

function pathnameFromRoute(route: Route): string {
	try {
		return new URL(route.request().url()).pathname;
	} catch {
		return '';
	}
}

/** Parse `/…/orders[/…]` segments after env-specific prefixes. */
function ordersRest(path: string): string[] {
	const idx = path.indexOf('/orders');
	if (idx === -1) return [];
	const rest = path.slice(idx + '/orders'.length);
	return rest.split('/').filter(Boolean);
}

async function installOrdersMocks(page: Page) {
	await page.addInitScript(() => {
		localStorage.setItem('dd_token', 'e2e-playwright-orders-token');
	});

	const json = (data: unknown) => ({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify(data),
	});

	/** Mutable store — list/detail/export/PATCH/cancel stay in sync */
	let ordersStore: MockOrder[] = [];

	function rebuildStore() {
		const fillers: MockOrder[] = [];
		for (let i = 1; i <= 13; i++) {
			fillers.push(
				mkOrder({
					id: `40000000-0000-4000-8000-${String(i).padStart(12, '0')}`,
					order_number: `P-${String(i).padStart(4, '0')}`,
					status: 'served',
					payment_status: 'paid',
					kitchen_accepted_at: '2026-01-01T12:00:00.000000Z',
					table_id: i % 2 === 0 ? TABLE_B_ID : TABLE_A_ID,
					table_label: i % 2 === 0 ? 'Table B' : 'Table A',
				}),
			);
		}
		ordersStore = [
			mkOrder({
				id: ORDER_PREPARING,
				order_number: 'E2E-1001',
				status: 'preparing',
				kitchen_accepted_at: '2026-01-01T12:00:00.000000Z',
			}),
			mkOrder({
				id: ORDER_RECEIVED,
				order_number: 'E2E-1002',
				status: 'received',
				kitchen_accepted_at: null,
			}),
			mkOrder({
				id: ORDER_SERVED,
				order_number: 'E2E-1003',
				status: 'served',
				payment_status: 'paid',
				kitchen_accepted_at: '2026-01-01T12:00:00.000000Z',
			}),
			...fillers,
		];
	}

	rebuildStore();

	function filterList(url: URL): MockOrder[] {
		const p = url.searchParams;
		const branch = p.get('branch_id');
		if (branch && branch !== BRANCH_ID) return [];
		let out = [...ordersStore];
		const st = p.get('status');
		if (st) out = out.filter((o) => o.status === st);
		const typ = p.get('type');
		if (typ === 'dine_in') out = out.filter((o) => o.type === 'dine_in');
		if (typ === 'takeout') out = out.filter((o) => o.type === 'takeout');
		const tid = p.get('table_id');
		if (tid) out = out.filter((o) => o.table_id === tid);
		return out;
	}

	await page.route(
		(url: URL) => url.pathname.includes('/v1/'),
		async (route) => {
			const req = route.request();
			const method = req.method();
			const path = pathnameFromRoute(route);
			const url = new URL(req.url());
			const bodyJson = async () => {
				try {
					const t = req.postData() ?? '{}';
					return JSON.parse(t) as Record<string, unknown>;
				} catch {
					return {};
				}
			};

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

			const parts = ordersRest(path);
			if (parts[0] === 'export' && method === 'GET') {
				const csv = 'id,order_number\n1,test\n';
				await route.fulfill({
					status: 200,
					contentType: 'text/csv',
					body: csv,
				});
				return;
			}

			if (path.includes('/payments/cash') && method === 'POST') {
				await route.fulfill(
					json({
						data: { id: 'pay-1', order_id: ORDER_PREPARING, amount: '112.00' },
						message: 'ok',
					}),
				);
				return;
			}

			if (path.match(/\/payments\/[^/]+\/refund$/) && method === 'POST') {
				await route.fulfill(json({ data: { id: 'ref-1', amount: '10.00', status: 'refunded', payment_id: 'pay-x' } }));
				return;
			}

			if (parts.length >= 2 && parts[1] === 'cancel' && method === 'POST') {
				const id = parts[0];
				const o = ordersStore.find((x) => x.id === id);
				if (o) {
					o.status = 'canceled';
					o.updated_at = new Date().toISOString();
				}
				await route.fulfill(json({ data: o ?? null }));
				return;
			}

			if (parts.length >= 2 && parts[1] === 'void' && method === 'POST') {
				const id = parts[0];
				const o = ordersStore.find((x) => x.id === id);
				if (o) {
					o.status = 'voided';
					o.updated_at = new Date().toISOString();
				}
				await route.fulfill(json({ data: o ?? null }));
				return;
			}

			if (parts.length >= 2 && parts[1] === 'status' && method === 'PATCH') {
				const id = parts[0];
				const b = await bodyJson();
				const next = String(b.status ?? '');
				const o = ordersStore.find((x) => x.id === id);
				if (o && next) {
					o.status = next;
					o.updated_at = new Date().toISOString();
				}
				await route.fulfill(json({ data: o ?? null }));
				return;
			}

			if (parts.length === 1 && /^[0-9a-f-]{36}$/i.test(parts[0]!) && method === 'GET') {
				const o = ordersStore.find((x) => x.id === parts[0]);
				await route.fulfill(json({ data: o ?? null }));
				return;
			}

			if (method === 'GET' && (path.endsWith('/orders') || /\/orders\/?$/.test(path)) && parts.length === 0) {
				await route.fulfill(json({ data: filterList(url) }));
				return;
			}

			if (path.includes('/tables') && method === 'GET' && !path.includes('/transfer') && !path.includes('/session')) {
				await route.fulfill(
					json({
						data: [
							{
								id: TABLE_A_ID,
								tenant_id: TENANT_ID,
								branch_id: BRANCH_ID,
								name: 'Table A',
								capacity: 4,
								is_active: true,
								active_session_count: 0,
								active_session: null,
								active_qr_code: null,
								deleted_at: null,
								created_at: '2026-01-01T00:00:00.000000Z',
								updated_at: '2026-01-01T00:00:00.000000Z',
							},
							{
								id: TABLE_B_ID,
								tenant_id: TENANT_ID,
								branch_id: BRANCH_ID,
								name: 'Table B',
								capacity: 4,
								is_active: true,
								active_session_count: 0,
								active_session: null,
								active_qr_code: null,
								deleted_at: null,
								created_at: '2026-01-01T00:00:00.000000Z',
								updated_at: '2026-01-01T00:00:00.000000Z',
							},
						],
					}),
				);
				return;
			}

			await route.fulfill(json({ data: null, message: 'e2e orders stub' }));
		},
	);
}

test.describe('/orders', () => {
	test('redirects unauthenticated users to login', async ({ page }) => {
		await page.addInitScript(() => {
			try {
				localStorage.clear();
				sessionStorage.clear();
			} catch {
				/* ignore */
			}
		});
		await page.goto('/orders', { waitUntil: 'commit' });
		await expect(page).toHaveURL((url) => /\/login/.test(url.pathname), { timeout: 25_000 });
	});

	test.describe('with mocked session + APIs', () => {
		test.use({
			baseURL: 'http://main.localhost:5173',
			viewport: { width: 1280, height: 800 },
		});

		test.beforeEach(async ({ page }) => {
			await installOrdersMocks(page);
		});

		test('loads header, stats, and order rows', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.locator('.ord-topbar-page-name')).toContainText('All Orders');
			await expect(page.locator('h1.ord-title')).toContainText('All Orders');
			await expect(page.getByText('TOTAL ORDERS', { exact: true })).toBeVisible();
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await expect(page.getByText('#E2E-1002', { exact: true }).first()).toBeVisible();
		});

		test('search narrows rows by order number', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.locator('.ord-title')).toContainText('All Orders', { timeout: 20_000 });
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await page.locator('.ord-search input').fill('E2E-1001');
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible();
			await expect(page.getByText('#P-0001', { exact: true })).toHaveCount(0);
		});

		test('status chip reloads list (Cooking = preparing)', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await page.getByRole('button', { name: 'Cooking', exact: true }).click();
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible();
			await expect(page.getByText('#E2E-1002', { exact: true })).toHaveCount(0);
		});

		test('channel filter triggers dine-in load', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.locator('.ord-title')).toContainText('All Orders', { timeout: 20_000 });
			await page.locator('.ord-filter-row--wrap select.ord-select').first().selectOption('dine_in');
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible({ timeout: 15_000 });
		});

		test('table filter loads for selected table', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			const selects = page.locator('.ord-filter-row--wrap select.ord-select');
			await selects.nth(1).selectOption(TABLE_B_ID);
			await expect(page.getByText('#E2E-1001', { exact: true })).toHaveCount(0);
			await expect(page.getByText('#P-0002', { exact: true }).first()).toBeVisible();
		});

		test('payment filter Paid narrows client-side', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.getByText('#E2E-1003', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await page.locator('.ord-filter-row--wrap select.ord-select').nth(2).selectOption('paid');
			await expect(page.getByText('#E2E-1003', { exact: true }).first()).toBeVisible();
			await expect(page.getByText('#E2E-1001', { exact: true })).toHaveCount(0);
		});

		test('clear filters resets UI', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await page.locator('.ord-search input').fill('only-one');
			await expect(page.getByRole('button', { name: 'Clear', exact: true })).toBeVisible();
			await page.getByRole('button', { name: 'Clear', exact: true }).click();
			await expect(page.locator('.ord-search input')).toHaveValue('');
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible();
		});

		test('opens drawer, advances preparing → ready', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.getByText('#E2E-1001', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await page.getByText('#E2E-1001', { exact: true }).first().click();
			await expect(page.locator('.ord-drawer-title')).toContainText('Order #E2E-1001');
			/** Primary action includes elapsed time in the accessible name, e.g. "Mark Ready 0m 00s" */
			await page.locator('.ord-drawer-panel .ord-ft-primary').filter({ hasText: /Mark Ready/ }).click();
			await expect(page.locator('.ord-drawer-title')).toContainText('Order #E2E-1001');
			await expect(page.getByText('READY', { exact: true }).first()).toBeVisible();
		});

		test('ready order shows served confirmation flow', async ({ page }) => {
			await page.goto('/orders');
			await page.getByRole('button', { name: 'Cooking', exact: true }).click();
			await page.getByText('#E2E-1001', { exact: true }).first().click();
			await page.locator('.ord-drawer-panel .ord-ft-primary').filter({ hasText: /Mark Ready/ }).click();
			await page.locator('.ord-drawer-panel .ord-drawer-close').click();

			await page.getByRole('button', { name: 'Ready', exact: true }).click();
			await page.getByText('#E2E-1001', { exact: true }).first().click();
			await page.locator('.ord-drawer-panel .ord-ft-primary').filter({ hasText: /Mark Served/ }).click();
			await expect(page.getByText('Mark order as served?', { exact: true })).toBeVisible();
			await page.getByRole('button', { name: 'Yes, Served', exact: true }).click();
			await expect(page.locator('.ord-drawer-panel button.ord-ft-success')).toContainText('Served');
		});

		test('Generate Report modal opens and exports CSV', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.locator('.ord-title')).toContainText('All Orders', { timeout: 20_000 });
			await page.getByRole('button', { name: 'Generate Report', exact: true }).click();
			await expect(page.getByRole('heading', { name: 'Generate Report', exact: true })).toBeVisible();
			const downloadPromise = page.waitForEvent('download');
			await page.getByRole('button', { name: 'Export', exact: true }).click();
			const download = await downloadPromise;
			expect(download.suggestedFilename()).toMatch(/\.csv$/);
		});

		test('Export CSV toolbar runs export', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.locator('.ord-title')).toContainText('All Orders', { timeout: 20_000 });
			const downloadPromise = page.waitForEvent('download');
			await page.getByRole('button', { name: 'Export CSV', exact: true }).click();
			const download = await downloadPromise;
			expect(download.suggestedFilename()).toMatch(/\.csv$/);
		});

		test('Table View link goes to table-orders', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.locator('.ord-title')).toContainText('All Orders', { timeout: 20_000 });
			await Promise.all([
				page.waitForURL(/\/table-orders/, { timeout: 15_000 }),
				page.getByRole('link', { name: /Table View/i }).click(),
			]);
		});

		test('Back to dashboard navigates away', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.locator('.ord-title')).toContainText('All Orders', { timeout: 20_000 });
			await Promise.all([
				page.waitForURL(/\/dashboard/, { timeout: 15_000 }),
				page.getByRole('button', { name: /Back to dashboard/i }).click(),
			]);
		});

		test('pagination shows second page', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.getByText('#P-0012', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await page.getByRole('button', { name: '›', exact: true }).click();
			await expect(page.getByText(/\d+–16 of 16/)).toBeVisible();
			/** Sort ties on identical timestamps can reorder filler rows; page 2 must show exactly one desktop row. */
			await expect(page.locator('.ord-table-desktop tbody tr')).toHaveCount(1);
		});

		test('cancel received order with PIN', async ({ page }) => {
			await page.goto('/orders');
			await expect(page.getByText('#E2E-1002', { exact: true }).first()).toBeVisible({ timeout: 20_000 });
			await page.getByText('#E2E-1002', { exact: true }).first().click();
			await page.locator('#cancel-r').fill('Customer left');
			await page.getByRole('button', { name: 'Cancel order', exact: true }).click();
			await expect(page.getByRole('heading', { name: 'Mark as Wasted?' })).toBeVisible();
			await page.getByRole('button', { name: /No — return stock/i }).click();
			await page.getByRole('button', { name: 'Continue', exact: true }).click();
			await expect(page.locator('.pin-modal-title').filter({ hasText: 'Cancel Order' })).toBeVisible();
			await page.locator('.pin-input').fill('123456');
			await page.locator('.btn-pin-confirm').click();
			await expect(page.getByText('Order canceled', { exact: true })).toBeVisible({ timeout: 10_000 });
		});
	});
});
