import { get } from 'svelte/store';
import type { Page } from '@sveltejs/kit';
import { currentUser } from '$lib/stores/auth.store';
import { activeBranch, branches } from '$lib/stores/branch.store';
import { sidebarOpen, theme, pageLoading } from '$lib/stores/ui.store';
import { APP_CONFIG } from '$lib/config/app.config';
import { getRecentConsoleErrors } from './console-errors';
import type { FeedbackLocationSelection } from '$lib/config/feedback-locations.config';

/**
 * Curated, non-sensitive snapshot for bug reports (no tokens / passwords).
 */
export function buildFeedbackMetadata(page: Page, location?: FeedbackLocationSelection | null): Record<string, unknown> {
  const user = get(currentUser);
  const branchList = get(branches);
  const active = get(activeBranch);

  const payload: Record<string, unknown> = {
    capturedAt: new Date().toISOString(),
    appVersion: APP_CONFIG.appVersion,
    appEnv: APP_CONFIG.appEnv,
    url: typeof window !== 'undefined' ? window.location.href : page.url.href,
    route: {
      pathname: page.url.pathname,
      search: page.url.search,
    },
    user: user
      ? {
          id: String(user.id),
          role: user.role,
          role_display: user.role_display ?? null,
          tenant_id: user.tenant_id,
          branch_id: user.branch_id,
        }
      : null,
    branches: {
      count: branchList.length,
      activeBranchId: active?.id ?? null,
      activeBranchName: active?.name ?? null,
    },
    ui: {
      sidebarOpen: get(sidebarOpen),
      theme: get(theme),
      pageLoading: get(pageLoading),
    },
    consoleErrors: getRecentConsoleErrors(),
  };

  if (location) {
    payload.location = {
      page_id: location.pageId,
      page_label: location.pageLabel,
      function_id: location.functionId,
      function_label: location.functionLabel,
    };
  }

  return payload;
}
