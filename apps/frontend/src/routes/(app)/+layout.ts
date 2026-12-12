import type { LayoutLoad } from './$types';
import { redirect } from '@sveltejs/kit';

// Token gate only — session hydration runs in +layout.svelte onMount so the shell can paint
// immediately while /v1/auth/session completes (avoids a blank screen on slow API/DB).
export const ssr = false;

export const load: LayoutLoad = async ({ url }) => {
  // With `ssr = false`, this runs in the browser. Avoid `throw redirect(...)` here:
  // it can surface as a 500 error page on the client while the URL stays on the
  // protected route. Auth gating is enforced in `+layout.svelte` via
  // `redirectToLoginIfNeeded` + `bootstrapAppSession`.
  if (typeof window === 'undefined' || typeof localStorage === 'undefined') {
    return {};
  }

  const handoffToken = url.searchParams.get('handoff_token');
  if (handoffToken) {
    localStorage.setItem('dd_token', handoffToken);

    const params = new URLSearchParams(url.searchParams);
    params.delete('handoff_token');
    const cleaned = `${url.pathname}${params.toString() ? `?${params.toString()}` : ''}`;
    throw redirect(302, cleaned);
  }

  return {};
};
