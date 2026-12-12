// Central app configuration — reads from Vite environment variables.
// All VITE_* variables are injected at build time by Vite.

import { normalizeViteApiBaseUrl } from '$lib/utils/vite-env';

export const APP_CONFIG = {
  appName: import.meta.env.VITE_APP_NAME ?? 'DigiDining',
  apiBaseUrl: normalizeViteApiBaseUrl(import.meta.env.VITE_API_BASE_URL as string | undefined),
  rootDomain: import.meta.env.VITE_ROOT_DOMAIN ?? '',
  marketingUrl: import.meta.env.VITE_MARKETING_URL ?? '',
  tenantDevScheme: import.meta.env.VITE_TENANT_DEV_SCHEME ?? 'http',
  tenantDevPort: Number(import.meta.env.VITE_TENANT_DEV_PORT ?? 5173),
  appEnv: import.meta.env.VITE_APP_ENV ?? 'development',
  appVersion: import.meta.env.VITE_APP_VERSION ?? '0.1.0',
  /** Google reCAPTCHA v2 site key (public, checkbox). Pair with backend RECAPTCHA_SECRET_KEY. */
  recaptchaSiteKey: (import.meta.env.VITE_RECAPTCHA_SITE_KEY as string | undefined)?.trim() ?? '',

  reverb: {
    key: import.meta.env.VITE_REVERB_APP_KEY ?? '',
    host: import.meta.env.VITE_REVERB_HOST ?? 'localhost',
    port: Number(import.meta.env.VITE_REVERB_PORT ?? 8080),
    scheme: import.meta.env.VITE_REVERB_SCHEME ?? 'http',
  },

  // Feature flags
  features: {
    inventoryModule: import.meta.env.VITE_FEATURE_INVENTORY === 'true',
    reportsModule: import.meta.env.VITE_FEATURE_REPORTS === 'true',
    feedbackSystem: import.meta.env.VITE_ENABLE_FEEDBACK_SYSTEM === 'true',
    subscriptionBilling: import.meta.env.VITE_SUBSCRIPTION_BILLING_ENABLED === 'true',
  }
} as const;
