<script lang="ts">
	import { onMount } from 'svelte';
	import { BRAND_ASSETS } from '$lib/config/brand-assets';

	type Variant = 'horizontal' | 'vertical' | 'mark';

	let {
		variant = 'horizontal',
		class: className = '',
		alt = 'DigiDining',
		forceWhite = false,
	}: {
		variant?: Variant;
		class?: string;
		alt?: string;
		forceWhite?: boolean;
	} = $props();

	let imgEl: HTMLImageElement | null = null;
	let useWhiteLogo = false;
	const forcedWhite = $derived(!!forceWhite);

	const DARK_CLASS_HINTS = ['dark', 'nav-slate', 'slate', 'ink', 'blue', 'inverse'];
	const DARK_CONTAINER_HINTS = ['topbar', 'header', 'navbar', 'nav', 'toolbar'];

	function parseColorToRgba(input: string): [number, number, number, number] | null {
		const value = input.trim().toLowerCase();
		if (!value || value === 'transparent') return null;

		const rgbMatch = value.match(/^rgba?\(([^)]+)\)$/);
		if (rgbMatch) {
			const parts = rgbMatch[1].split(',').map((p) => Number.parseFloat(p.trim()));
			if (parts.length >= 3 && parts.slice(0, 3).every((n) => Number.isFinite(n))) {
				const alpha = parts.length >= 4 && Number.isFinite(parts[3]) ? parts[3] : 1;
				if (alpha <= 0.05) return null;
				return [parts[0], parts[1], parts[2], alpha];
			}
		}

		const hex = value.replace('#', '');
		if (/^[0-9a-f]{3}$/.test(hex)) {
			return [
				Number.parseInt(hex[0] + hex[0], 16),
				Number.parseInt(hex[1] + hex[1], 16),
				Number.parseInt(hex[2] + hex[2], 16),
				1,
			];
		}
		if (/^[0-9a-f]{6}$/.test(hex)) {
			return [
				Number.parseInt(hex.slice(0, 2), 16),
				Number.parseInt(hex.slice(2, 4), 16),
				Number.parseInt(hex.slice(4, 6), 16),
				1,
			];
		}

		return null;
	}

	function isDarkRgb([r, g, b]: [number, number, number]): boolean {
		// Perceived luminance (WCAG-like) threshold.
		const luminance = (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;
		return luminance < 0.52;
	}

	function detectDarkBackgroundFromDom(): boolean {
		if (!imgEl || typeof window === 'undefined') return false;

		let node: HTMLElement | null = imgEl.parentElement;
		while (node) {
			const classBlob = (node.className ?? '').toString().toLowerCase();
			if (DARK_CONTAINER_HINTS.some((hint) => classBlob.includes(hint))) return true;

			const style = window.getComputedStyle(node);
			const rgba = parseColorToRgba(style.backgroundColor);
			if (rgba) return isDarkRgb([rgba[0], rgba[1], rgba[2]]);

			// Fallback: if text color is very light, container is likely dark.
			const fg = parseColorToRgba(style.color);
			if (fg && !isDarkRgb([fg[0], fg[1], fg[2]])) return true;
			node = node.parentElement;
		}

		return false;
	}

	function detectDarkBackgroundFromClass(): boolean {
		const c = className?.toLowerCase() ?? '';
		return DARK_CLASS_HINTS.some((hint) => c.includes(hint));
	}

	function pickLogo(): string {
		const shouldUseWhite = forcedWhite || useWhiteLogo;
		if (variant === 'horizontal') {
			return shouldUseWhite ? BRAND_ASSETS.horizontalLockupWhite : BRAND_ASSETS.horizontalLockup;
		}
		if (variant === 'vertical') {
			return shouldUseWhite ? BRAND_ASSETS.verticalLockupWhite : BRAND_ASSETS.verticalLockup;
		}
		return shouldUseWhite ? BRAND_ASSETS.brandmarkWhite : BRAND_ASSETS.brandmark;
	}

	onMount(() => {
		const updateLogoTone = () => {
			useWhiteLogo = detectDarkBackgroundFromDom() || detectDarkBackgroundFromClass();
		};
		updateLogoTone();

		// Re-check across the first few frames in case parent styles land late.
		const rafId1 = requestAnimationFrame(updateLogoTone);
		const rafId2 = requestAnimationFrame(() => requestAnimationFrame(updateLogoTone));
		const timerId = window.setTimeout(updateLogoTone, 120);
		window.addEventListener('resize', updateLogoTone);
		const observer = new MutationObserver(updateLogoTone);
		observer.observe(document.documentElement, {
			attributes: true,
			attributeFilter: ['class', 'style'],
			subtree: true,
		});

		return () => {
			cancelAnimationFrame(rafId1);
			cancelAnimationFrame(rafId2);
			window.clearTimeout(timerId);
			window.removeEventListener('resize', updateLogoTone);
			observer.disconnect();
		};
	});

	const src = $derived(pickLogo());
</script>

<img bind:this={imgEl} src={src} {alt} class={className} decoding="async" loading="eager" />
