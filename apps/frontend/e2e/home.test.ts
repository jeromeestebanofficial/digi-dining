import { expect, test } from '@playwright/test';

/** Marketing landing (`src/routes/+page.svelte`) — no auth. */
test('marketing home shows hero title', async ({ page }) => {
	await page.goto('/');
	await expect(page.locator('h1.lp-hero__title')).toContainText('One system for QR orders', {
		timeout: 20_000,
	});
});