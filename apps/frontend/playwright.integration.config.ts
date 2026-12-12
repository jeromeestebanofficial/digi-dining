import path from 'path';
import { fileURLToPath } from 'url';

import { defineConfig } from '@playwright/test';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const backendDir = path.resolve(__dirname, '..', 'backend');

const isCI = !!process.env.CI;

/**
 * Full-stack E2E: Vite + Laravel `php artisan serve`, no API mocks.
 *
 * Prerequisites:
 * 1. Backend `.env` with a working DB; run migrations.
 * 2. Base seed + E2E owner:
 *    cd apps/backend && php artisan db:seed && php artisan db:seed --class=Database\\Seeders\\E2EFixtureSeeder
 * 3. Optional env (defaults shown):
 *    E2E_OWNER_EMAIL, E2E_OWNER_PASSWORD — must match E2EFixtureSeeder.
 *
 * Run from `apps/frontend`:
 *    npm run test:e2e:integration
 */
export default defineConfig({
	testDir: path.join(__dirname, 'e2e', 'integration'),
	fullyParallel: false,
	workers: 1,
	timeout: 120_000,
	forbidOnly: isCI,
	retries: isCI ? 2 : 0,
	reporter: 'list',

	use: {
		baseURL: 'http://localhost:5173',
		trace: 'on-first-retry',
		headless: isCI,
	},

	expect: {
		timeout: 30_000,
	},

	webServer: [
		{
			command:
				process.env.PLAYWRIGHT_LARAVEL_COMMAND ??
				'php artisan serve --host=127.0.0.1 --port=8000',
			cwd: backendDir,
			port: 8000,
			reuseExistingServer: !isCI,
			timeout: 120_000,
		},
		{
			command: process.env.PLAYWRIGHT_WEB_COMMAND ?? 'npm run dev -- --port 5173',
			cwd: __dirname,
			port: 5173,
			reuseExistingServer: !isCI,
			timeout: 180_000,
			env: {
				...process.env,
				VITE_API_BASE_URL: process.env.E2E_VITE_API_BASE_URL ?? 'http://127.0.0.1:8000/api',
				VITE_ROOT_DOMAIN: process.env.E2E_VITE_ROOT_DOMAIN ?? '',
				VITE_APP_URL: process.env.E2E_VITE_APP_URL ?? 'http://localhost:5173',
			},
		},
	],
});
