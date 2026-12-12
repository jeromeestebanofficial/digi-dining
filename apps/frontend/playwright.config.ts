import { defineConfig } from '@playwright/test';

export default defineConfig({
	retries: 1,

	/**
	 * Dev server keeps the same origin as app-session login redirects (tenantDevPort).
	 * CI can override with PLAYWRIGHT_WEB_COMMAND.
	 */
	webServer: {
		command: process.env.PLAYWRIGHT_WEB_COMMAND ?? 'npm run dev -- --port 5173',
		port: 5173,
		reuseExistingServer: !process.env.CI,
		timeout: 180_000,
		/** Empty root domain → SPA redirects unauthenticated users to same-origin /login (e2e expects localhost). */
		env: {
			...process.env,
			VITE_ROOT_DOMAIN: '',
		},
	},

	testDir: 'e2e',
	/** Full-stack tests (real Laravel) live in `e2e/integration/` — run `npm run test:e2e:integration`. */
	testIgnore: ['**/integration/**'],

	use: {
		baseURL: 'http://localhost:5173',
		trace: 'on-first-retry',
		/** Local: show real browser (UI mode + `npx playwright test --headed`). CI stays headless. */
		headless: !!process.env.CI,
	},

	timeout: 60_000,
	expect: {
		timeout: 15_000,
	},
});
