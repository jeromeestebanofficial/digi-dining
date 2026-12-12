import { expect, test } from '@playwright/test';

import { installDashboardShellMocks } from './mocks/dashboard-shell-mocks';

test.describe('/dashboard', () => {
	test.describe('with mocked session + APIs (owner)', () => {
		test.use({
			baseURL: 'http://localhost:5173',
			viewport: { width: 1280, height: 900 },
		});

		test.beforeEach(async ({ page }) => {
			await installDashboardShellMocks(page);
		});

		test('shows welcome heading and tenant for owner with dashboard.view', async ({ page }) => {
			await page.goto('/dashboard');
			await expect(page.locator('h1.welcome-heading')).toContainText('E2E', { timeout: 25_000 });
			await expect(page.locator('.welcome-sub')).toContainText('E2E Restaurant');
		});
	});
});
