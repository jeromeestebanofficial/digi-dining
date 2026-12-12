<script lang="ts">
  import { onMount } from 'svelte';
  import { get } from 'svelte/store';
  import { page } from '$app/stores';
  import { authReady, currentUser, userCan } from '$lib/stores/auth.store';
  import { branches, activeBranchId, reconcileActiveBranch, resyncBranchListForCurrentUser } from '$lib/stores/branch.store';
  import { bootstrapAppSession, navigateToMainLogin } from '$lib/services/app-session.bootstrap';
  import { logoutAndRedirect } from '$lib/services/session.service';
  import { decideAppHostAccess } from '$lib/utils/host-access';
  import AppFab from '$lib/components/AppFab.svelte';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import StatusState from '$lib/components/ui/StatusState.svelte';
  import { APP_CONFIG } from '$lib/config/app.config';
  import { requiredPermissionForPath } from '$lib/config/route-permissions.config';
  import { getDeviceId } from '$lib/offline/device';
  import { startEngine } from '$lib/offline/sync/engine';
  import { initializeOffline, bootstrapProgress, pullFromServer, pushToServer, periodicOrphanCleanup } from '$lib/offline/sync-lifecycle';
  import { refreshSyncHealth, setOnlineStatus, checkServerHealth } from '$lib/offline/sync-health';
  import { startAuditSampler } from '$lib/offline/audit.sampler';
  import { refreshPinVerifyMaterial, refreshManagerPinBundle } from '$lib/offline/pin/verify';
  import { securityService } from '$lib/services/security.service';
  import { installRequiresOnlineUi } from '$lib/offline/requires-online-ui';

  let { children } = $props();

  let healthTimer: ReturnType<typeof setInterval> | null = null;

  onMount(() => {
    // Belt-and-suspenders: `+layout.ts` should redirect before mount when `dd_token`
    // is missing, but some client-only hydration paths can skip that. Never boot the
    // offline engine or session without a token.
    if (!localStorage.getItem('dd_token')) {
      const u0 = get(page).url;
      void navigateToMainLogin(u0.pathname + u0.search);
      return;
    }

    const u = get(page).url;
    const redirectPath = u.pathname + u.search;
    void bootstrapAppSession(fetch, redirectPath);

    // Offline-first stack: device ID, FIFO drainer, SW sync messages.
    void getDeviceId();
    startEngine();
    startAuditSampler();
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data?.type === 'digidining:drain') {
          import('$lib/offline/sync/engine').then((mod) => mod.triggerDrain('sw:' + (event.data.reason ?? 'message'))).catch(() => undefined);
        }
      });
    }

    // Capacitor (Android) native lifecycle + background fetch — only when running
    // inside a native shell. We lazy-import so the web/PWA build never pulls the
    // native plugin runtime, and Capacitor.isNativePlatform() returns false in
    // the browser so the calls collapse to no-ops there.
    void (async () => {
      try {
        const { Capacitor } = await import('@capacitor/core');
        if (!Capacitor.isNativePlatform()) return;
        const [{ initNative }, { initBackgroundSync }] = await Promise.all([
          import('$lib/capacitor/platform'),
          import('$lib/capacitor/background'),
        ]);
        initNative();
        await initBackgroundSync();
      } catch (err) {
        // Non-native environment or plugin unavailable — silent. Foreground
        // drainer remains the authoritative path so this is best-effort only.
        console.debug('[capacitor] native init skipped:', err);
      }
    })();

    // Online / offline events — update health store and trigger push/pull.
    const handleOnline = () => {
      setOnlineStatus(true);
      void checkServerHealth().then(() => {
        const branchId = get(activeBranchId);
        if (branchId) void pushToServer(branchId).catch(() => undefined);
      });
      void refreshSyncHealth();
    };
    const handleOffline = () => {
      setOnlineStatus(false);
      void refreshSyncHealth();
    };
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);

    // Visibility change — pull on tab focus so data is fresh when user returns.
    const handleVisibility = () => {
      if (document.visibilityState === 'visible') {
        void checkServerHealth().then(() => {
          const branchId = get(activeBranchId);
          if (branchId && typeof navigator !== 'undefined' && navigator.onLine) {
            void pullFromServer(branchId).catch(() => undefined);
          }
        });
        void refreshSyncHealth();
      }
    };
    document.addEventListener('visibilitychange', handleVisibility);

    // 5-minute health refresh ticker + server health check.
    healthTimer = setInterval(() => {
      void refreshSyncHealth();
      void checkServerHealth();
    }, 5 * 60 * 1000);
    void refreshSyncHealth();
    void checkServerHealth();

    const disposeRequiresOnlineUi = installRequiresOnlineUi();

    return () => {
      disposeRequiresOnlineUi();
      window.removeEventListener('online', handleOnline);
      window.removeEventListener('offline', handleOffline);
      document.removeEventListener('visibilitychange', handleVisibility);
      if (healthTimer !== null) clearInterval(healthTimer);
    };
  });

  // Trigger full bootstrap when active branch changes (first login or branch switch).
  // After init, run the 24-hour orphan cleanup (no-op if run recently).
  $effect(() => {
    const branchId = $activeBranchId;
    if (!branchId || !$authReady || !$currentUser) return;
    void initializeOffline(branchId)
      .then(() => periodicOrphanCleanup())
      .catch(() => undefined);
  });

  /**
   * Manager PIN bundle — enables offline PIN approval on cashier sessions when
   * the operator has refund or void permission.
   */
  $effect(() => {
    const user = $currentUser;
    if (!user || !$authReady) return;
    void refreshManagerPinBundle(user, () => securityService.getManagerPinVerifyBundle());
  });

  /**
   * Keep offline PIN verify material fresh. Runs when the authenticated user
   * changes (login / tenant switch), so cancel/void/refund flows can verify
   * the PIN locally while offline. Endpoint only responds for owner/manager;
   * other roles silently get `null` and offline PIN gating returns
   * `not_bootstrapped` as intended.
   */
  $effect(() => {
    const user = $currentUser;
    if (!user || !$authReady) return;
    if (user.role !== 'owner' && user.role !== 'manager') return;
    void refreshPinVerifyMaterial(user, () => securityService.getPinVerifyMaterial());
  });

  let accessDenied = $state(false);
  let permissionDenied = $state(false);

  function enforceTenantSubdomain() {
    const user = get(currentUser);
    if (!user) return;
    const decision = decideAppHostAccess(user, new URL(window.location.href));
    accessDenied = decision.action === 'deny_404';
  }

  function enforceRoutePermission() {
    const user = get(currentUser);
    if (!user) {
      permissionDenied = false;
      return;
    }
    const pathname = normalizePathname(get(page).url.pathname);
    if (pathname === '/audit' || pathname.startsWith('/audit/')) {
      permissionDenied = user.role !== 'owner';
      return;
    }
    const required = requiredPermissionForPath(pathname);
    if (!required) {
      permissionDenied = false;
      return;
    }
    permissionDenied = !userCan(required);
  }

  // ── Session inactivity timeout ────────────────────────────────────────
  // The timer is started / restarted on every user interaction.
  // When idle time exceeds the user's configured timeout, we log them out.
  //
  // ┌─────────────────────────────────────────────────────────────────┐
  // │  TESTING: to test with 10 seconds, change the line below to:   │
  // │    const INACTIVITY_TIMEOUT_MS = 10_000;                       │
  // │  Revert to `null` to use the real setting from the user profile.│
  // └─────────────────────────────────────────────────────────────────┘
  const INACTIVITY_TIMEOUT_OVERRIDE_MS: number | null = null; // ← edit this for testing

  const ACTIVITY_EVENTS = ['mousemove', 'mousedown', 'keydown', 'touchstart', 'scroll', 'click'] as const;

  let inactivityTimer: ReturnType<typeof setTimeout> | null = null;

  function clearInactivityTimer() {
    if (inactivityTimer !== null) {
      clearTimeout(inactivityTimer);
      inactivityTimer = null;
    }
  }

  function scheduleInactivityTimeout() {
    clearInactivityTimer();

    const user = get(currentUser);
    if (!user?.session_timeout_enabled) return;

    // Use the override constant (for testing) or the real user setting.
    const ms = INACTIVITY_TIMEOUT_OVERRIDE_MS
      ?? Math.max(5, user.session_timeout_minutes ?? 30) * 60 * 1000;

    inactivityTimer = setTimeout(() => {
      void logoutAndRedirect('session_expired');
    }, ms);
  }

  function onUserActivity() {
    // Only reschedule if the user has timeout enabled — avoids unnecessary work.
    const user = get(currentUser);
    if (user?.session_timeout_enabled || INACTIVITY_TIMEOUT_OVERRIDE_MS !== null) {
      scheduleInactivityTimeout();
    }
  }

  function startActivityTracking() {
    ACTIVITY_EVENTS.forEach((evt) =>
      window.addEventListener(evt, onUserActivity, { passive: true }),
    );
    scheduleInactivityTimeout(); // start the clock immediately
  }

  function stopActivityTracking() {
    clearInactivityTimer();
    ACTIVITY_EVENTS.forEach((evt) =>
      window.removeEventListener(evt, onUserActivity),
    );
  }

  // React to auth state: start tracking when logged in with timeout enabled,
  // stop when logged out or setting is turned off.
  $effect(() => {
    if (!$authReady) return;

    if (typeof window === 'undefined') return;

    // Enforce subdomain access on auth-ready.
    enforceTenantSubdomain();
    enforceRoutePermission();

    const user = $currentUser;
    if (user?.session_timeout_enabled || INACTIVITY_TIMEOUT_OVERRIDE_MS !== null) {
      startActivityTracking();
    } else {
      stopActivityTracking();
    }

    // Cleanup when the effect re-runs or component unmounts.
    return () => stopActivityTracking();
  });

  $effect(() => {
    if (!$authReady || !$currentUser) return;
    $page.url.pathname;
    enforceRoutePermission();
  });

  // Drop cross-tenant / wrong-role branch rows from the client store, then align active branch.
  $effect(() => {
    if (!$authReady || !$currentUser) return;
    $branches;
    resyncBranchListForCurrentUser();
    reconcileActiveBranch(get(branches));
  });

  const isOwnerRole = (role: string | undefined) => role === 'owner';

  /** Matches backend beta: when subscription billing is off, plan limits and branch-setup UX barriers are relaxed. */
  const isBetaBillingOff = !APP_CONFIG.features.subscriptionBilling;

  function normalizePathname(pathname: string): string {
    if (pathname.length > 1 && pathname.endsWith('/')) {
      return pathname.slice(0, -1);
    }
    return pathname;
  }

  /** Owner (and in beta: any role) may open branch setup when the tenant has no branches yet. */
  function allowBranchSetupRoutes(pathname: string): boolean {
    const p = normalizePathname(pathname);
    return p === '/branch' || p.startsWith('/branch/');
  }
</script>

{#if $authReady && !accessDenied && $branches.length === 0 && !isOwnerRole($currentUser?.role) && !(isBetaBillingOff && allowBranchSetupRoutes($page.url.pathname))}
  <div class="branch-gate" role="status" aria-live="polite">
    <div class="branch-gate-inner">
      <div class="branch-gate-code">!</div>
      <h1 class="branch-gate-title">No branch access</h1>
      <p class="branch-gate-sub">
        Your account is not linked to a branch. Contact your business owner or manager.
      </p>
    </div>
  </div>
{:else if $authReady && !accessDenied && $branches.length === 0 && isOwnerRole($currentUser?.role) && !allowBranchSetupRoutes($page.url.pathname)}
  <div class="branch-gate" role="status" aria-live="polite">
    <div class="branch-gate-inner">
      <div class="branch-gate-code">+</div>
      <h1 class="branch-gate-title">Create your first branch</h1>
      <p class="branch-gate-sub">
        Add a branch location to start using menus, orders, and the POS for this business.
      </p>
      <a href="/branch/create" class="branch-gate-cta" data-requires-online>Create branch</a>
    </div>
  </div>
{:else if $authReady && !accessDenied && !permissionDenied}
  <AppFab />
  {#if $bootstrapProgress !== null && $bootstrapProgress.pct < 100}
    <div class="bootstrap-overlay" role="status" aria-live="polite">
      <div class="bootstrap-bar" style="width: {$bootstrapProgress.pct}%"></div>
      <span class="bootstrap-label">Syncing offline data… {$bootstrapProgress.pct}%</span>
    </div>
  {/if}
  {@render children()}
{:else if $authReady && accessDenied}
  <StatusState
    code="404"
    title="Tenant Access Required"
    message="This account must access the portal through its assigned tenant subdomain."
    backLabel="Go Back"
  />
{:else if $authReady && permissionDenied}
  <StatusState
    code="403"
    title="Forbidden"
    message="You do not have permission to access this page."
    backLabel="Go Back"
  />
{:else}
  <div class="app-boot">
    <div class="app-boot-inner">
      <div id="sk-root" class="sk-root">
        <div class="app-boot-mark-wrap">
          <AppBrandLogo variant="mark" class="app-boot-mark" alt="" />
        </div>
        <div class="sk sk-title app-boot-title"></div>
        <div class="sk sk-line app-boot-sub"></div>
      </div>
    </div>
  </div>
{/if}

<style>
  .app-boot {
    position: fixed;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--color-canvas-bone, #f0eee9);
    color: var(--color-text-ink, #1a1a1a);
    z-index: 50;
  }

  .app-boot-inner {
    text-align: center;
    max-width: 280px;
    padding: 2rem;
  }

  .app-boot-mark-wrap {
    margin: 0 auto 1rem;
    display: flex;
    justify-content: center;
    align-items: center;
  }
  :global(.app-boot-mark) {
    width: 56px;
    height: 56px;
    object-fit: contain;
    display: block;
  }

  .app-boot-title {
    width: 150px;
    margin: 0 auto 1rem;
  }

  .app-boot-sub {
    width: 220px;
    margin: 0 auto;
  }

  .branch-gate {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 32px;
    background: var(--color-canvas-bone, #f0eee9);
    color: var(--color-text-ink, #1a1a1a);
  }

  .branch-gate-inner {
    max-width: 520px;
    text-align: center;
    background: rgba(255, 255, 255, 0.7);
    border: 1px solid rgba(26, 26, 26, 0.08);
    border-radius: 22px;
    padding: 28px 22px;
    box-shadow: 0 18px 38px rgba(0, 0, 0, 0.08);
  }

  .branch-gate-code {
    font-weight: 900;
    font-size: 56px;
    letter-spacing: -0.06em;
    color: #e34234;
    margin-bottom: 8px;
  }

  .branch-gate-title {
    margin: 0 0 8px;
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.02em;
  }

  .branch-gate-sub {
    margin: 0 0 20px;
    font-size: 13px;
    font-weight: 700;
    color: rgba(26, 26, 26, 0.55);
    line-height: 1.5;
  }

  .branch-gate-cta {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 14px 24px;
    border-radius: 16px;
    font-size: 13px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    background: #e34234;
    color: #f0eee9;
    text-decoration: none;
    font-family: inherit;
    box-shadow: 0 8px 30px rgba(227, 66, 52, 0.3);
  }

  .branch-gate-cta:hover {
    background: #cf3a2e;
  }

  .bootstrap-overlay {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    z-index: 100;
    height: 3px;
    background: rgba(0, 0, 0, 0.06);
    overflow: hidden;
  }
  .bootstrap-bar {
    height: 100%;
    background: #1d4ed8;
    transition: width 0.3s ease;
  }
  .bootstrap-label {
    position: absolute;
    top: 4px;
    right: 12px;
    font-size: 11px;
    font-weight: 600;
    color: #6b7280;
    white-space: nowrap;
    pointer-events: none;
  }
</style>
