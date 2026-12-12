import type { CapacitorConfig } from '@capacitor/cli';

/**
 * Capacitor configuration for DigiDining.
 *
 * The Svelte app is built by `vite build` (adapter-static) into ./build,
 * which is what Capacitor wraps as the native WebView payload.
 *
 * Initial setup (one time, requires Android Studio + SDK):
 *   1. pnpm install
 *   2. pnpm exec cap add android
 *   3. pnpm cap:sync
 *   4. pnpm cap:open   (opens Android Studio for build/run)
 */
const config: CapacitorConfig = {
	appId: 'com.digidining.app',
	appName: 'DigiDining',
	webDir: 'build',

	server: {
		// In production we ship the built bundle inside the APK; the Capacitor
		// WebView serves it from the app's own asset host. We only set
		// allowNavigation for the API origin so cross-origin XHR from the
		// WebView is permitted.
		androidScheme: 'https',
		// Hostnames the WebView is allowed to navigate to / fetch from.
		// IMPORTANT: when shipping production builds, override the API host
		// in your environment-specific build profile, do not commit a real
		// production host here.
		allowNavigation: [
			'localhost',
			'127.0.0.1',
			'10.0.2.2', // Android emulator host loopback
			'*.digidining.com',
			'*.digidining.local'
		]
	},

	android: {
		// Capacitor 8 default; explicit for clarity. Allows http during dev
		// against the Laravel `php artisan serve` host. Production builds
		// should use https only — flip this off in your release profile.
		allowMixedContent: false,
		captureInput: true,
		webContentsDebuggingEnabled: false
	},

	plugins: {
		LocalNotifications: {
			smallIcon: 'ic_stat_icon_config_sample',
			iconColor: '#0F172A'
		}
	}
};

export default config;
