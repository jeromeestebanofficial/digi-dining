import type { LayoutLoad } from './$types';
import { browser } from '$app/environment';
import { redirect } from '@sveltejs/kit';
import { PLATFORM_TOKEN_KEY } from '$lib/services/platform-api';

export const ssr = false;

export const load: LayoutLoad = async ({ url }) => {
  if (!browser) return {};

  const token = localStorage.getItem(PLATFORM_TOKEN_KEY);
  if (!token) {
    const redirectTo = encodeURIComponent(url.pathname + url.search);
    throw redirect(302, `/platform/login?redirect=${redirectTo}`);
  }

  return {};
};
