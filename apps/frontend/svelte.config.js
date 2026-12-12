import adapter from '@sveltejs/adapter-static';
import { vitePreprocess } from '@sveltejs/vite-plugin-svelte';

/** @type {import('@sveltejs/kit').Config} */
const config = {
	// Consult https://svelte.dev/docs/kit/integrations
	// for more information about preprocessors
	preprocess: vitePreprocess(),

	kit: {
		adapter: adapter({
			pages: 'build', 
			assets: 'build',
			fallback: 'index.html'
		}),
		prerender: {
			// This tells SvelteKit: "If you can't find a link to a page, 
			// don't crash the build. Just skip it."
			handleHttpError: 'warn', 
			handleMissingId: 'warn'
		}
	}
};

export default config;
