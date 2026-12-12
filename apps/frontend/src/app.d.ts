// See https://svelte.dev/docs/kit/types#app.d.ts
// for information about these interfaces
declare global {
	namespace App {
		// interface Error {}
		// interface Locals {}
		// interface PageData {}
		// interface PageState {}
		// interface Platform {}
	}

	/** Google reCAPTCHA v2 (explicit render) — loaded from `api.js` on marketing/contact pages. */
	interface Window {
		grecaptcha?: {
			render: (
				container: HTMLElement,
				opts: {
					sitekey: string;
					callback?: (token: string) => void;
					'expired-callback'?: () => void;
					'error-callback'?: () => void;
				},
			) => number;
			getResponse: (id?: number) => string;
			reset: (id?: number) => void;
		};
	}
}

export {};
