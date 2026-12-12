import type { Page } from '@playwright/test';

import { E2E_OWNER_EMAIL, E2E_OWNER_PASSWORD } from './e2e-credentials';

/** UI login as seeded E2E owner (no tenant subdomain redirect — owner stays on localhost when VITE_ROOT_DOMAIN is empty). */
export async function loginAsE2EOwner(page: Page): Promise<void> {
	await page.goto('/login');
	await page.locator('#email').fill(E2E_OWNER_EMAIL);
	await page.locator('#password').fill(E2E_OWNER_PASSWORD);
	await page.getByRole('button', { name: /Sign In/i }).click();
	await page.waitForURL(/\/dashboard/, { timeout: 60_000 });
}
