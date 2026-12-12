/**
 * Applies @vite-pwa/sveltekit-style globDirectory + manifestTransforms without wrapping VitePWA.
 * That wrapper removes `vite-plugin-pwa:build`, which must stay so `injectManifest` compiles `src/sw.ts`.
 * Derived from @vite-pwa/sveltekit v1.1.0 (MIT).
 */
import { createHash } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { resolve } from 'node:path';
import type { ResolvedConfig } from 'vite';

export interface KitPwaIntegrationOpts {
	base?: string;
	adapterFallback?: string;
	spa?: true | { fallbackMapping?: string; fallbackRevision?: () => Promise<string> };
	trailingSlash?: 'never' | 'always' | 'ignore';
	includeVersionFile?: boolean;
	appDir?: string;
	outDir?: string;
	assets?: string;
}

export function kitPwaIntegration(kit: KitPwaIntegrationOpts) {
	return {
		closeBundleOrder: 'pre' as const,
		configureOptions(viteConfig: ResolvedConfig, options: any) {
			configureSvelteKitOptions(kit, viteConfig, options);
		},
	};
}

function configureSvelteKitOptions(
	kit: KitPwaIntegrationOpts,
	viteOptions: ResolvedConfig,
	options: any,
) {
	const {
		base = viteOptions.base ?? '/',
		adapterFallback,
		outDir = `${viteOptions.root}/.svelte-kit`,
		assets = 'static',
	} = kit;
	if (typeof options.includeManifestIcons === 'undefined') options.includeManifestIcons = false;
	let config: Record<string, unknown>;
	if (options.strategies === 'injectManifest') {
		if (!options.srcDir) options.srcDir = 'src';
		options.injectManifest = options.injectManifest ?? {};
		config = options.injectManifest;
	} else {
		options.workbox = options.workbox ?? {};
		if (!('navigateFallback' in options.workbox))
			options.workbox.navigateFallback = adapterFallback ?? base;
		config = options.workbox;
	}
	if (!config.globDirectory) config.globDirectory = `${outDir}/output`;
	let buildAssetsDir = kit.appDir ?? '_app/';
	if (buildAssetsDir[0] === '/') buildAssetsDir = buildAssetsDir.slice(1);
	if (buildAssetsDir[buildAssetsDir.length - 1] !== '/') buildAssetsDir += '/';
	if (!config.modifyURLPrefix) {
		const globCfg = config as { globPatterns: string[] };
		globCfg.globPatterns = buildGlobPatterns((config as { globPatterns?: string[] }).globPatterns);
		if (kit.includeVersionFile) globCfg.globPatterns.push(`client/${buildAssetsDir}version.json`);
	}
	config.globIgnores = buildGlobIgnores(config.globIgnores as string[] | undefined);
	if (!('dontCacheBustURLsMatching' in config))
		config.dontCacheBustURLsMatching = new RegExp(`${buildAssetsDir}immutable/`);
	if (!config.manifestTransforms) {
		config.manifestTransforms = [
			createManifestTransform(
				base,
				config.globDirectory as string,
				options.strategies === 'injectManifest'
					? undefined
					: options.manifestFilename ?? 'manifest.webmanifest',
				kit,
			),
		];
	}
	if (options.pwaAssets) {
		options.pwaAssets.integration = {
			baseUrl: base,
			publicDir: resolve(viteOptions.root, assets),
			outDir: resolve(outDir, 'output/client'),
		};
	}
}

function createManifestTransform(
	base: string,
	outDir: string,
	webManifestName: string | undefined,
	options: KitPwaIntegrationOpts,
) {
	return async (entries: { url: string; revision?: string | null }[]) => {
		const defaultAdapterFallback = 'prerendered/fallback.html';
		const suffix = options?.trailingSlash === 'always' ? '/' : '';
		let adapterFallback = options?.adapterFallback;
		let excludeFallback = false;
		if (!adapterFallback) {
			adapterFallback = defaultAdapterFallback;
			excludeFallback = true;
		}
		const manifest = entries
			.filter(({ url }) => !(excludeFallback && url === defaultAdapterFallback))
			.map((e) => {
				let url = e.url;
				if (url.startsWith('client/')) url = url.slice(7);
				else if (url.startsWith('prerendered/dependencies/')) url = url.slice(25);
				else if (url.startsWith('prerendered/pages/')) url = url.slice(18);
				else if (url === defaultAdapterFallback) url = adapterFallback!;
				if (url.endsWith('.html')) {
					if (url.startsWith('/')) url = url.slice(1);
					if (url === 'index.html') {
						url = base;
					} else {
						const idx = url.lastIndexOf('/');
						if (idx > -1) {
							if (url.endsWith('/index.html')) url = `${url.slice(0, idx)}${suffix}`;
							else url = `${url.substring(0, url.lastIndexOf('.'))}${suffix}`;
						} else {
							url = `${url.substring(0, url.lastIndexOf('.'))}${suffix}`;
						}
					}
				}
				e.url = url;
				return e;
			});
		if (options?.spa && options?.adapterFallback) {
			const name =
				typeof options.spa === 'object' && options.spa.fallbackMapping
					? options.spa.fallbackMapping
					: options.adapterFallback;
			if (typeof options.spa === 'object' && typeof options.spa.fallbackRevision === 'function') {
				manifest.push({
					url: name,
					revision: await options.spa.fallbackRevision(),
				});
			} else {
				manifest.push(await buildManifestEntry(name, resolve(outDir, 'client/_app/version.json')));
			}
		}
		if (!webManifestName) return { manifest };
		return { manifest: manifest.filter((e) => e.url !== webManifestName) };
	};
}

function buildGlobPatterns(globPatterns: string[] | undefined) {
	if (globPatterns) {
		if (!globPatterns.some((g) => g.startsWith('prerendered/')))
			globPatterns.push('prerendered/**/*.{html,json}');
		if (!globPatterns.some((g) => g.startsWith('client/')))
			globPatterns.push('client/**/*.{js,css,ico,png,svg,webp,webmanifest}');
		if (!globPatterns.some((g) => g.includes('webmanifest')))
			globPatterns.push('client/*.webmanifest');
		return globPatterns;
	}
	return ['client/**/*.{js,css,ico,png,svg,webp,webmanifest}', 'prerendered/**/*.{html,json}'];
}

function buildGlobIgnores(globIgnores: string[] | undefined) {
	if (globIgnores) {
		if (!globIgnores.some((g) => g.startsWith('server/'))) globIgnores.push('server/**');
		return globIgnores;
	}
	return ['server/**'];
}

function buildManifestEntry(url: string, path: string): Promise<{ url: string; size: number; revision: string }> {
	return new Promise((resolve2, reject) => {
		const cHash = createHash('MD5');
		const stream = createReadStream(path);
		stream.on('error', (err: unknown) => {
			reject(err);
		});
		stream.on('data', (chunk: string | Buffer) => {
			cHash.update(chunk);
		});
		stream.on('end', () => {
			resolve2({
				url,
				size: 0,
				revision: `${cHash.digest('hex')}`,
			});
		});
	});
}
