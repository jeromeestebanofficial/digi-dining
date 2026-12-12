import tailwindcss from '@tailwindcss/vite';
import { svelteTesting } from '@testing-library/svelte/vite';
import { sveltekit } from '@sveltejs/kit/vite';
import { defineConfig } from 'vite';
import { VitePWA } from 'vite-plugin-pwa';
import { kitPwaIntegration } from './vite-pwa-sveltekit-integration';

// Offline shell: Workbox precache (`injectManifest` → `src/sw.ts`) + kit integration so the
// SPA fallback (`adapter-static` `fallback: 'index.html'`) is listed in `__WB_MANIFEST`.
// API traffic is not cached here — Dexie + the page interceptor own offline data.
const pwaPlugin = VitePWA({
	registerType: 'autoUpdate',
	injectRegister: 'auto',
	strategies: 'injectManifest',
	srcDir: 'src',
	filename: 'sw.ts',
	includeAssets: ['logos/Brandmark.png'],
	integration: kitPwaIntegration({
		adapterFallback: 'index.html',
		spa: true,
	}),
	manifest: {
		name: 'DigiDining',
		short_name: 'DigiDining',
		description: 'DigiDining Restaurant OS',
		theme_color: '#E34234',
		background_color: '#F0EEE9',
		display: 'standalone',
		start_url: '/',
		scope: '/',
		icons: [
			{
				src: '/logos/Brandmark.png',
				sizes: '192x192',
				type: 'image/png',
			},
			{
				src: '/logos/Brandmark.png',
				sizes: '512x512',
				type: 'image/png',
				purpose: 'any maskable',
			},
		],
	},
	injectManifest: {
		globPatterns: ['**/*.{js,css,html,ico,png,svg,woff2}'],
	},
	devOptions: {
		enabled: false,
		type: 'module',
	},
});

export default defineConfig(({ mode }) => ({
	plugins: [
		sveltekit(),
		// PWA only for production builds — keeps `vite dev` lighter (no SW / precache pipeline).
		...(mode === 'production' ? pwaPlugin : []),
		tailwindcss(),
	],
	server: {
		warmup: {
			clientFiles: ['./src/app.css', './src/routes/+layout.svelte'],
		},
	},
	optimizeDeps: {
		include: ['flowbite-svelte', 'flowbite-svelte-icons'],
	},
	test: {
		workspace: [
			{
				extends: './vite.config.ts',
				plugins: [svelteTesting()],

				test: {
					name: 'client',
					environment: 'jsdom',
					clearMocks: true,
					include: ['src/**/*.svelte.{test,spec}.{js,ts}'],
					exclude: ['src/lib/server/**'],
					setupFiles: ['./vitest-setup-client.ts'],
				},
			},
			{
				extends: './vite.config.ts',

				test: {
					name: 'server',
					environment: 'node',
					include: ['src/**/*.{test,spec}.{js,ts}'],
					exclude: ['src/**/*.svelte.{test,spec}.{js,ts}'],
				},
			},
		],
	},
}));
