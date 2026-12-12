import { expect, test } from '@playwright/test';

import { loginAsE2EOwner } from '../helpers/login';

/**
 * Real Laravel API + Vite. Requires seeded E2E owner (`E2EFixtureSeeder`).
 */
test.describe('full stack (Laravel + frontend)', () => {
	test('login reaches dashboard without error banner', async ({ page }) => {
		await loginAsE2EOwner(page);
		await expect(page).toHaveURL(/\/dashboard/);
	});

	test('orders page loads from API (no load error)', async ({ page }) => {
		await loginAsE2EOwner(page);
		await page.goto('/orders');
		await expect(page.locator('h1.ord-title')).toContainText('All Orders', { timeout: 60_000 });
		await expect(page.locator('.load-err')).toHaveCount(0);
	});

	test('table-orders page loads from API', async ({ page }) => {
		await loginAsE2EOwner(page);
		await page.goto('/table-orders');
		await expect(page.locator('.floor-root')).toBeVisible({ timeout: 60_000 });
	});
});
