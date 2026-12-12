<script lang="ts">
  /**
   * Kitchen Display — UI aligned with KDS.html prototype.
   * Backend today: GET /v1/kds/queue, POST /v1/kds/orders/{id}/advance (see apps/backend KdsController).
   * Possible extensions: bump-all-ready batch, per-station routing, SLA webhooks — not exposed yet.
   */
  import { onDestroy, onMount } from 'svelte';
  import { browser } from '$app/environment';
  import { goto } from '$app/navigation';
  import { get } from 'svelte/store';
  import { activeBranch } from '$lib/stores/branch.store';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import SyncActivityPill from '$lib/components/shared/SyncActivityPill.svelte';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import { kdsService } from '$lib/services/kds.service';
  import { advanceOrderOffline } from '$lib/offline/repositories/orders.repo';
  import { offlineMutationBus } from '$lib/offline/mutation-bus';
  import { currentUser } from '$lib/stores/auth.store';
  import { connectBranchEcho, disconnectBranchEcho } from '$lib/realtime/branch-echo';
  import { announceKdsOrderReady, playKdsBumpSound, playKdsNewOrderChime } from '$lib/utils/kds-sounds';
  import { effectiveOffline } from '$lib/offline/sync-health';
  import { getOutboxDraining, shouldIgnoreStaleLifecycle } from '$lib/offline/sync/drain-ui';
  import type { ApiOrder, ApiOrderLine, ApiOrderStatus } from '$lib/types/order.types';

  const KDS_STATUSES: ApiOrderStatus[] = ['received', 'preparing', 'ready'];
  type KdsTab = 'active' | 'done';
  type KdsFilter = 'all' | 'received' | 'preparing' | 'ready' | 'delayed';
  type KdsGridZoom = 'sm' | 'md' | 'lg' | 'xl';

  const ZOOM_LEVELS: KdsGridZoom[] = ['sm', 'md', 'lg', 'xl'];

  let orders: ApiOrder[] = [];
  /** Recently bumped (served) — client-side history for the Done tab */
  let doneOrders: ApiOrder[] = [];
  let loadError = '';
  let loading = true;
  let initialLoadDone = false;
  let activeTab: KdsTab = 'active';
  let activeFilter: KdsFilter = 'all';
  let tableSearch = '';
  let tick = 0;
  let newAlert: { id: string; label: string } | null = null;
  let flashIds = new Set<string>();
  let advancing = new Set<string>();
  let pollTimer: number | null = null;
  let branchUnsub: (() => void) | null = null;
  let lastSubscribedBranchId: string | null = null;
  let echoBranchId: string | null = null;
  /** CSS “kitchen fullscreen” (dark grid); matches KDS.html body.kds-fullscreen — not the browser Fullscreen API. */
  let kdsFullscreen = false;
  let gridZoom: KdsGridZoom = 'md';
  let liveClock = '';
  /** Avoid double chime when our advance + Echo both deliver `served`. */
  let suppressEchoBumpId: string | null = null;
  let suppressEchoBumpUntil = 0;
  let queueLoadSeq = 0;

  function tableLabel(o: ApiOrder): string {
    const t = o.table_label?.trim();
    if (t) return t;
    return o.order_number ?? o.id.slice(0, 8);
  }

  /** Status pill — colors aligned with KDS.html STATUS_CFG */
  function statusUi(order: ApiOrder): { label: string; color: string; dot: string; bg: string } {
    const status = order.status;
    if (status === 'received')
      return { label: 'NEW', color: '#2563eb', dot: '#3b82f6', bg: '#eff6ff' };
    if (status === 'preparing')
      return { label: 'COOKING', color: '#ca8a04', dot: '#f59e0b', bg: '#fffbeb' };
    if (status === 'ready')
      return { label: 'READY', color: '#16a34a', dot: '#22c55e', bg: '#dcfce7' };
    return { label: status.toUpperCase(), color: '#858481', dot: '#dedbd3', bg: '#e8e5df' };
  }

  /** New tickets waiting too long (prototype: &gt; 5 min in “received”). */
  function isDelayedOrder(o: ApiOrder, _tick: number): boolean {
    void _tick;
    return o.status === 'received' && ageMinutes(o, tick) > 5;
  }

  /** Cooking overdue (prototype: &gt; 15 min in “preparing”). */
  function isUrgentOrder(o: ApiOrder, _tick: number): boolean {
    void _tick;
    if (o.status !== 'preparing') return false;
    const iso = o.kitchen_accepted_at ?? o.created_at;
    if (!iso) return false;
    return (Date.now() - new Date(iso).getTime()) / 60000 > 15;
  }

  function lineMods(line: ApiOrderLine): string[] {
    return (line.modifiers ?? []).map((m) => m.name);
  }

  function elapsedKey(o: ApiOrder, _tick: number): string {
    void _tick;
    const iso = o.kitchen_accepted_at ?? o.created_at;
    if (!iso) return '—';
    const sec = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 1000));
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${m}:${s.toString().padStart(2, '0')}`;
  }

  function ageMinutes(o: ApiOrder, _tick: number): number {
    void _tick;
    const iso = o.created_at;
    if (!iso) return 0;
    return (Date.now() - new Date(iso).getTime()) / 60000;
  }

  function ctaFor(status: ApiOrderStatus): string {
    if (status === 'received') return 'Start Preparing';
    if (status === 'preparing') return 'Mark Ready';
    if (status === 'ready') return 'Bump — Done';
    return 'Next';
  }

  function mergeLifecycle(order: ApiOrder, branchId: string) {
    if (order.branch_id !== branchId) return;

    const prev =
      orders.find((x) => x.id === order.id) ?? doneOrders.find((x) => x.id === order.id);
    if (shouldIgnoreStaleLifecycle(prev, order)) return;

    const draining = getOutboxDraining();

    if (order.status === 'served') {
      const had = orders.some((x) => x.id === order.id);
      orders = orders.filter((x) => x.id !== order.id);
      doneOrders = [order, ...doneOrders.filter((x) => x.id !== order.id)].slice(0, 50);
      if (
        !draining &&
        had &&
        !(order.id === suppressEchoBumpId && Date.now() < suppressEchoBumpUntil)
      ) {
        playKdsBumpSound();
        announceKdsOrderReady(order.order_number ?? tableLabel(order));
      }
      return;
    }

    if (order.status === 'canceled' || order.status === 'voided') {
      orders = orders.filter((x) => x.id !== order.id);
      if (newAlert?.id === order.id) newAlert = null;
      flashIds.delete(order.id);
      flashIds = flashIds;
      return;
    }

    if (!KDS_STATUSES.includes(order.status)) return;

    const idx = orders.findIndex((x) => x.id === order.id);
    const isBrandNew = idx < 0 && initialLoadDone;

    if (idx >= 0) {
      const next = [...orders];
      next[idx] = order;
      orders = next;
    } else {
      orders = [...orders, order].sort((a, b) => {
        const ta = new Date(a.created_at ?? 0).getTime();
        const tb = new Date(b.created_at ?? 0).getTime();
        return ta - tb;
      });
    }

    if (isBrandNew && !draining) {
      playKdsNewOrderChime();
      newAlert = { id: order.id, label: tableLabel(order) };
      flashIds.add(order.id);
      flashIds = flashIds;
      window.setTimeout(() => {
        flashIds.delete(order.id);
        flashIds = flashIds;
      }, 8000);
      window.setTimeout(() => {
        if (newAlert?.id === order.id) newAlert = null;
      }, 12000);
    }
  }

  function resetKdsBranchState() {
    orders = [];
    doneOrders = [];
    loadError = '';
    initialLoadDone = false;
    activeTab = 'active';
    activeFilter = 'all';
    tableSearch = '';
    newAlert = null;
    flashIds = new Set<string>();
    advancing = new Set<string>();
    suppressEchoBumpId = null;
    suppressEchoBumpUntil = 0;
  }

  async function loadQueue(branchId: string, seq = queueLoadSeq) {
    const silent =
      getOutboxDraining() && (initialLoadDone || orders.length > 0 || doneOrders.length > 0);
    if (!silent) {
      loading = true;
    }
    loadError = '';
    try {
      const res = await kdsService.queue(branchId);
      if (seq !== queueLoadSeq) return;
      const list = Array.isArray(res.data) ? res.data : [];
      const byId = new Map<string, ApiOrder>();
      for (const o of list) {
        const ex = byId.get(o.id);
        if (!ex) {
          byId.set(o.id, o);
          continue;
        }
        const vn = Number(o.version ?? 0);
        const vo = Number(ex.version ?? 0);
        byId.set(o.id, vn >= vo ? o : ex);
      }
      orders = [...byId.values()]
        .filter((o) => KDS_STATUSES.includes(o.status))
        .sort((a, b) => {
          const ta = new Date(a.created_at ?? 0).getTime();
          const tb = new Date(b.created_at ?? 0).getTime();
          return ta - tb;
        });
      initialLoadDone = true;
    } catch (e: unknown) {
      if (seq === queueLoadSeq) {
        loadError = e instanceof Error ? e.message : 'Failed to load kitchen queue';
        initialLoadDone = true;
      }
    } finally {
      if (seq === queueLoadSeq) loading = false;
    }
  }

  function connectEcho(branchId: string) {
    if (!browser) return;
    const token = localStorage.getItem('dd_token');
    const hasReverb = !!(import.meta.env.VITE_REVERB_APP_KEY as string | undefined);
    if (!token || !hasReverb) return;
    if (echoBranchId === branchId) return;
    disconnectBranchEcho();
    echoBranchId = branchId;
    connectBranchEcho(token, branchId, (order) => mergeLifecycle(order, branchId));
  }

  async function onAdvance(o: ApiOrder, branchId: string) {
    if (advancing.has(o.id)) return;
    advancing.add(o.id);
    advancing = advancing;
    try {
      const offline = get(effectiveOffline);
      let next: ApiOrder;
      if (offline) {
        // Offline path: enqueue via the orders repository which optimistically
        // advances the local cache. The sync engine will replay the call and
        // reconcile the canonical entity (or surface a server-wins conflict).
        const user = get(currentUser);
        await advanceOrderOffline({
          order_uuid: o.id,
          branch_id: branchId,
          tenant_id: String(user?.tenant_id ?? ''),
          user_id: String(user?.id ?? ''),
        });
        const optimisticStatus: ApiOrderStatus =
          o.status === 'received'  ? 'preparing'
        : o.status === 'preparing' ? 'ready'
        : o.status === 'ready'     ? 'served'
        : o.status;
        next = { ...o, status: optimisticStatus };
      } else {
        const res = await kdsService.advance(o.id, branchId);
        next = res.data;
      }
      if (next.status === 'served') {
        playKdsBumpSound();
        announceKdsOrderReady(next.order_number ?? tableLabel(next));
        suppressEchoBumpId = next.id;
        suppressEchoBumpUntil = Date.now() + 2800;
        orders = orders.filter((x) => x.id !== next.id);
        doneOrders = [next, ...doneOrders.filter((x) => x.id !== next.id)].slice(0, 50);
        newAlert = newAlert?.id === o.id ? null : newAlert;
      } else {
        mergeLifecycle(next, branchId);
      }
    } catch (e: unknown) {
      loadError = e instanceof Error ? e.message : 'Could not advance order';
    } finally {
      advancing.delete(o.id);
      advancing = advancing;
    }
  }

  function dismissAlert() {
    newAlert = null;
  }

  function printTicket(orderId: string) {
    if (!browser) return;
    if (!branchId) {
      loadError = 'Select a branch first before printing.';
      return;
    }
    const printUrl = `/kds/print/${orderId}?branch_id=${encodeURIComponent(branchId)}&autoprint=1`;
    const likelyTouchDevice =
      navigator.maxTouchPoints > 0 || window.matchMedia('(max-width: 1024px)').matches;

    // Mobile/tablet print dialogs are unreliable from hidden iframes.
    if (likelyTouchDevice) {
      window.open(printUrl, '_blank', 'noopener,noreferrer');
      return;
    }

    const frame = document.createElement('iframe');
    frame.style.position = 'fixed';
    frame.style.width = '0';
    frame.style.height = '0';
    frame.style.border = '0';
    frame.style.opacity = '0';
    frame.setAttribute('aria-hidden', 'true');
    frame.src = printUrl;
    document.body.appendChild(frame);

    frame.onload = () => {
      window.setTimeout(() => frame.remove(), 12000);
    };
  }

  function zoomInGrid() {
    const i = ZOOM_LEVELS.indexOf(gridZoom);
    if (i < ZOOM_LEVELS.length - 1) gridZoom = ZOOM_LEVELS[i + 1];
  }

  function zoomOutGrid() {
    const i = ZOOM_LEVELS.indexOf(gridZoom);
    if (i > 0) gridZoom = ZOOM_LEVELS[i - 1];
  }

  function setGridZoom(z: KdsGridZoom) {
    gridZoom = z;
  }

  function toggleKdsFullscreen() {
    if (!browser) return;
    kdsFullscreen = !kdsFullscreen;
    document.documentElement.classList.toggle('kds-fullscreen', kdsFullscreen);
  }

  function onDocKeydown(e: KeyboardEvent) {
    if (e.key === 'Escape' && kdsFullscreen) {
      kdsFullscreen = false;
      document.documentElement.classList.remove('kds-fullscreen');
    }
    if ((e.key === '+' || e.key === '=') && e.ctrlKey) {
      e.preventDefault();
      zoomInGrid();
    }
    if (e.key === '-' && e.ctrlKey) {
      e.preventDefault();
      zoomOutGrid();
    }
  }

  $: branch = $activeBranch;
  $: branchId = branch?.id ?? '';

  $: ordersInTab =
    activeTab === 'active'
      ? orders
      : doneOrders;

  $: countReceived = orders.filter((o) => o.status === 'received').length;
  $: countPreparing = orders.filter((o) => o.status === 'preparing').length;
  $: countReady = orders.filter((o) => o.status === 'ready').length;
  $: countDelayed = orders.filter((o) => isDelayedOrder(o, tick) || isUrgentOrder(o, tick)).length;

  $: statusFiltered =
    activeTab !== 'active'
      ? ordersInTab
      : activeFilter === 'all'
        ? orders
        : activeFilter === 'delayed'
          ? orders.filter((o) => isDelayedOrder(o, tick) || isUrgentOrder(o, tick))
          : orders.filter((o) => o.status === activeFilter);

  $: visibleOrders = (() => {
    const q = tableSearch.trim().toLowerCase();
    const matchesSearch = (o: ApiOrder) => {
      if (!q) return true;
      return (
        tableLabel(o).toLowerCase().includes(q) ||
        String(o.order_number ?? '').toLowerCase().includes(q)
      );
    };

    const base = statusFiltered.filter(matchesSearch);
    return base;
  })();

  $: branchSubtitle = branch?.name ?? 'Kitchen';
  $: dateSubtitle = new Date().toLocaleDateString(undefined, {
    weekday: 'short',
    month: 'short',
    day: 'numeric',
  });

  $: zoomIdx = ZOOM_LEVELS.indexOf(gridZoom);

  onMount(() => {
    const clockTick = () => {
      liveClock = new Date().toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
      });
    };
    clockTick();
    const clockIv = window.setInterval(clockTick, 30_000);

    document.addEventListener('keydown', onDocKeydown);

    // Pause elapsed-time counter while the tab is hidden to save CPU
    const tickIv = window.setInterval(() => {
      if (!document.hidden) {
        tick++;
      }
    }, 1000);

    branchUnsub = activeBranch.subscribe((b) => {
      if (!b?.id) return;
      if (b.id === lastSubscribedBranchId) return;
      queueLoadSeq += 1;
      resetKdsBranchState();
      disconnectBranchEcho();
      echoBranchId = null;
      lastSubscribedBranchId = b.id;
      void loadQueue(b.id, queueLoadSeq);
      connectEcho(b.id);
    });

    const hasReverb = !!(import.meta.env.VITE_REVERB_APP_KEY as string | undefined);
    pollTimer = window.setInterval(
      () => {
        // Skip poll entirely when tab is hidden; visibilitychange handler catches up on return
        if (document.hidden) return;
        const id = get(activeBranch)?.id;
        if (id) void loadQueue(id, queueLoadSeq);
      },
      hasReverb ? 60000 : 12000,
    );

    // Immediately reload queue when the user returns to this tab
    const onVisibilityChange = () => {
      if (!document.hidden) {
        const id = get(activeBranch)?.id;
        if (id) void loadQueue(id, queueLoadSeq);
      }
    };
    document.addEventListener('visibilitychange', onVisibilityChange);

    // Refresh the KDS queue whenever another page (POS, table-orders,
    // /orders) commits an offline mutation that affects an order's status
    // or the table session. Online behaviour is driven by Reverb; the bus
    // fills the same role while the app is disconnected.
    const mutationUnsub = offlineMutationBus.subscribe((evt) => {
      if (!evt) return;
      const id = get(activeBranch)?.id;
      if (!id || evt.branch_id !== id) return;
      if (getOutboxDraining() && evt.origin === 'broadcast') return;
      if (
        evt.kind === 'order.create' ||
        evt.kind === 'order.transition' ||
        evt.kind === 'order.advance' ||
        evt.kind === 'order.cancel' ||
        evt.kind === 'order.void' ||
        evt.kind === 'payment.cash'
      ) {
        void loadQueue(id, queueLoadSeq);
      }
    });

    return () => {
      window.clearInterval(tickIv);
      window.clearInterval(clockIv);
      if (pollTimer) window.clearInterval(pollTimer);
      branchUnsub?.();
      disconnectBranchEcho();
      echoBranchId = null;
      document.removeEventListener('keydown', onDocKeydown);
      document.removeEventListener('visibilitychange', onVisibilityChange);
      mutationUnsub();
    };
  });

  onDestroy(() => {
    if (browser) document.documentElement.classList.remove('kds-fullscreen');
  });
</script>

<svelte:head>
  <title>KDS — DigiDining</title>
</svelte:head>

{#if kdsFullscreen}
  <div class="kds-fs-hint" aria-live="polite">
    <span class="kds-fs-hint__muted">Fullscreen mode</span>
    Press <kbd class="kds-fs-hint__kbd">Esc</kbd> to exit
  </div>
{/if}

<div class="kds-shell">
  <div class="kds-chrome">
  {#if newAlert}
    <div class="kds-alert-banner" role="status">
      <span class="kds-alert-banner__pulse" aria-hidden="true"></span>
      <span class="kds-alert-banner__ic"><AppStrokeIcon name="clipboard-list" size={16} strokeWidth={2} /></span>
      <span class="kds-alert-banner__text">New order — <strong>{newAlert.label}</strong></span>
      <span class="kds-alert-banner__grow" aria-hidden="true"></span>
      <button type="button" class="kds-alert-banner__dismiss" on:click={dismissAlert}>Dismiss</button>
    </div>
  {/if}
  <header class="kds-topbar">
    <button type="button" class="kds-topbar-back" on:click={() => goto('/dashboard')} aria-label="Back to dashboard">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
        <path d="M19 12H5M12 19l-7-7 7-7"/>
      </svg>
    </button>
    <div class="kds-topbar-sep kds-topbar-sep--hide-sm" aria-hidden="true"></div>
    <AppBrandLogo variant="horizontal" forceWhite class="kds-topbar-logo kds-topbar-logo--wide" alt="DigiDining" />
    <AppBrandLogo variant="mark" forceWhite class="kds-topbar-logo kds-topbar-logo--mark" alt="DigiDining" />
    <div class="kds-topbar-sep kds-topbar-sep--hide-sm" aria-hidden="true"></div>
    <div class="kds-topbar-title-cluster">
      <div class="kds-topbar-icon-wrap">
        <span class="kds-topbar-icon-inner"><AppStrokeIcon name="clipboard-list" size={14} strokeWidth={2} /></span>
      </div>
      <div class="kds-topbar-title-text">
        <span class="kds-topbar-page-name">Kitchen Display</span>
        <span class="kds-topbar-tagline">Live order queue</span>
      </div>
    </div>

    <div class="kds-topbar-stats kds-hide-sm">
      {#if countReceived > 0}
        <div class="kds-stat-pill">
          <span class="kds-stat-dot" style="background:#3b82f6"></span>
          <div>
            <div class="kds-stat-val" style="color:#93c5fd">{countReceived}</div>
            <div class="kds-stat-lbl">NEW</div>
          </div>
        </div>
      {/if}
      {#if countPreparing > 0}
        <div class="kds-stat-pill">
          <span class="kds-stat-dot" style="background:#f59e0b"></span>
          <div>
            <div class="kds-stat-val" style="color:#fcd34d">{countPreparing}</div>
            <div class="kds-stat-lbl">COOKING</div>
          </div>
        </div>
      {/if}
      {#if countReady > 0}
        <div class="kds-stat-pill">
          <span class="kds-stat-dot" style="background:#22c55e"></span>
          <div>
            <div class="kds-stat-val" style="color:#86efac">{countReady}</div>
            <div class="kds-stat-lbl">READY</div>
          </div>
        </div>
      {/if}
      {#if countDelayed > 0}
        <div class="kds-stat-pill kds-stat-pill--alert">
          <span class="kds-stat-dot" style="background:#ef4444"></span>
          <div>
            <div class="kds-stat-val" style="color:#fca5a5">{countDelayed}</div>
            <div class="kds-stat-lbl">DELAYED</div>
          </div>
        </div>
      {/if}
    </div>

    <div class="kds-topbar-spacer kds-topbar-spacer--hide-sm" aria-hidden="true"></div>

    <div class="kds-topbar-actions">
      <SyncActivityPill className="kds-sync-pill" title="View sync activity" />
      <span class="kds-topbar-clock kds-topbar-clock--actions">{liveClock}</span>
      <div class="kds-topbar-sep kds-topbar-sep--hide-sm kds-topbar-sep--in-actions" aria-hidden="true"></div>

      <div class="kds-tab-seg" role="tablist" aria-label="Queue tabs">
      <button
        type="button"
        role="tab"
        class:is-active={activeTab === 'active'}
        aria-selected={activeTab === 'active'}
        on:click={() => {
          activeTab = 'active';
          activeFilter = 'all';
        }}
      >
        ACTIVE {orders.length}
      </button>
      <button
        type="button"
        role="tab"
        class:is-active={activeTab === 'done'}
        aria-selected={activeTab === 'done'}
        on:click={() => {
          activeTab = 'done';
          activeFilter = 'all';
        }}
      >
        DONE {doneOrders.length}
      </button>
      </div>
    </div>
  </header>

  <div class="kds-subheader">
    <div class="kds-subheader-row">
      <div class="kds-subheader-text">
        <span class="kds-kicker">Kitchen</span>
        <h1 class="kds-page-title">{activeTab === 'active' ? 'Active Orders' : 'Served Orders'}</h1>
        <p class="kds-page-sub">{branchSubtitle} · {dateSubtitle}</p>
      </div>
      <label class="kds-search-wrap">
        <span class="kds-search-icon" aria-hidden="true">
          <AppStrokeIcon name="search" size={14} strokeWidth={2} />
        </span>
        <input
          type="search"
          bind:value={tableSearch}
          placeholder="Search table or ticket…"
          aria-label="Search by table or ticket number"
          autocomplete="off"
        />
        {#if tableSearch.trim()}
          <button type="button" class="kds-search-clear" on:click={() => (tableSearch = '')} aria-label="Clear search">×</button>
        {/if}
      </label>
    </div>

    {#if activeTab === 'active'}
      <div class="kds-chip-row" role="toolbar" aria-label="Filters">
        {#each [
          ['all', `All (${orders.length})`],
          ['received', `New (${countReceived})`],
          ['preparing', `Cooking (${countPreparing})`],
          ['ready', `Ready (${countReady})`],
          ['delayed', `Delayed (${countDelayed})`],
        ] as [fid, flabel]}
          <button
            type="button"
            class="kds-chip"
            class:is-active={activeFilter === fid}
            on:click={() => (activeFilter = fid as KdsFilter)}
          >
            {flabel}
          </button>
        {/each}
      </div>
    {/if}
  </div>
  </div>

  {#if loadError}
    <p class="kds-error" role="alert">{loadError}</p>
  {/if}

  {#if !branchId}
    <p class="kds-hint kds-hint--pad">Select a branch from the header to load the kitchen queue.</p>
  {:else if loading && orders.length === 0}
    <p class="kds-hint kds-hint--pad">Loading queue…</p>
  {/if}

  <main class="kds-main">
    <div class="kds-grid kds-grid--{gridZoom}" class:kds-grid--dark={kdsFullscreen}>
      {#if visibleOrders.length === 0 && !loading}
        {#if activeTab === 'active' && activeFilter === 'all' && !tableSearch.trim() && orders.length === 0}
          <section class="kds-empty" aria-live="polite">
            <div class="kds-empty__icon" aria-hidden="true">
              <AppStrokeIcon name="clipboard-list" size={28} strokeWidth={2} />
            </div>
            <div class="kds-empty__title">No kitchen tickets yet</div>
            <div class="kds-empty__desc">New orders will appear here automatically.</div>
            <button type="button" class="kds-empty__cta" on:click={() => goto('/point-of-sale')}>Open POS</button>
          </section>
        {:else}
          <section class="kds-empty kds-empty--compact" aria-live="polite">
            <div class="kds-empty__title">{activeTab === 'active' ? 'No active orders' : 'No served orders yet'}</div>
            <div class="kds-empty__desc">
              {activeTab === 'active'
                ? 'Try another filter or wait for new tickets.'
                : 'Completed orders will show up here.'}
            </div>
            {#if activeFilter !== 'all' && activeTab === 'active'}
              <button type="button" class="kds-empty__link" on:click={() => (activeFilter = 'all')}>Clear filter</button>
            {/if}
          </section>
        {/if}
      {:else}
        {#each visibleOrders as o (o.id)}
          {#if activeTab === 'active'}
            {@const ui = statusUi(o)}
            {@const warn = isDelayedOrder(o, tick) || isUrgentOrder(o, tick)}
            {@const borderTop = warn ? '#ef4444' : ui.color}
            <article
              class="kds-card"
              class:kds-card--flash={flashIds.has(o.id)}
              class:kds-card--dark={kdsFullscreen}
              style={`--kds-accent-top:${borderTop}`}
            >
              {#if warn}
                <div class="kds-warn-strip" class:kds-warn-strip--dark={kdsFullscreen}>
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2"
                    ><path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg
                  >
                  <span>{isDelayedOrder(o, tick) ? 'Waiting too long' : 'Overdue cooking'}</span>
                </div>
              {/if}

              <div class="kds-card-head">
                <div class="kds-card-head-left">
                  <div class="kds-card-table-row">
                    <span class="kds-card-table">{tableLabel(o)}</span>
                    <span class="kds-type-pill">{o.type === 'takeout' ? 'TAKEOUT' : 'DINE-IN'}</span>
                  </div>
                  <span class="kds-card-num">#{o.order_number}</span>
                </div>
                <div class="kds-card-head-right">
                  <span class="kds-card-elapsed" class:kds-card-elapsed--warn={warn}>{elapsedKey(o, tick)}</span>
                  <span class="kds-status-pill" style="background:{ui.bg};color:{ui.color}">
                    <span class="kds-status-dot" style="background:{ui.dot}"></span>
                    {ui.label}
                  </span>
                </div>
              </div>

              <div class="kds-card-rule" class:kds-card-rule--dark={kdsFullscreen}></div>

              <ul class="kds-card-lines">
                {#each o.items ?? [] as line, li (`${o.id}-${line.id}-${li}`)}
                  <li>
                    <div class="kds-line-row">
                      <span class="kds-line-qty" style="color:{ui.color}">{line.quantity}×</span>
                      <span class="kds-line-name">{line.name}</span>
                    </div>
                    {#if lineMods(line).length}
                      {#each lineMods(line) as m}
                        <div class="kds-line-mod">↳ {m}</div>
                      {/each}
                    {/if}
                    {#if line.note}
                      <p class="kds-line-note">{line.note}</p>
                    {/if}
                  </li>
                {/each}
              </ul>

              {#if o.note}
                <div class="kds-order-note-banner" class:kds-order-note-banner--dark={kdsFullscreen}>
                  <AppStrokeIcon name="receipt" size={12} strokeWidth={2} />
                  <span>{o.note}</span>
                </div>
              {/if}

              <div class="kds-card-rule kds-card-rule--pad" class:kds-card-rule--dark={kdsFullscreen}></div>

              <div class="kds-card-actions">
                <button
                  type="button"
                  class="kds-cta"
                  class:kds-cta--recv={o.status === 'received'}
                  class:kds-cta--prep={o.status === 'preparing'}
                  class:kds-cta--ready={o.status === 'ready'}
                  disabled={advancing.has(o.id) || !branchId}
                  on:click={() => branchId && onAdvance(o, branchId)}
                >
                    <span>{advancing.has(o.id) ? 'Updating…' : ctaFor(o.status)}</span>
                    <span class="kds-cta-meta">
                      <span>{elapsedKey(o, tick)}</span>
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                        ><path d="M9 5l7 7-7 7"/></svg
                      >
                    </span>
                </button>
                <button type="button" class="kds-print-btn" aria-label="Print ticket" on:click={() => printTicket(o.id)}>
                  <AppStrokeIcon name="printer" size={20} strokeWidth={2} />
                </button>
              </div>
            </article>
          {:else}
            <article class="kds-done-card" class:kds-done-card--dark={kdsFullscreen}>
              <div class="kds-done-top">
                <div>
                  <div class="kds-done-row">
                    <span class="kds-card-table">{tableLabel(o)}</span>
                    <span class="kds-served-pill">
                      <span class="kds-served-dot"></span>
                      SERVED
                    </span>
                  </div>
                  <span class="kds-card-num">#{o.order_number}</span>
                </div>
                <div class="kds-done-timebox">
                  <div class="kds-done-time">{elapsedKey(o, tick)}</div>
                  <div class="kds-done-time-lbl">total</div>
                </div>
              </div>
              <div class="kds-card-rule" class:kds-card-rule--dark={kdsFullscreen}></div>
              <div class="kds-done-lines">
                {#each o.items ?? [] as line, li (`${o.id}-d-${line.id}-${li}`)}
                  <div class="kds-done-line">
                    <span class="kds-done-qty">{line.quantity}×</span>
                    <span>{line.name}</span>
                  </div>
                {/each}
              </div>
            </article>
          {/if}
        {/each}
      {/if}
    </div>
  </main>

  <footer class="kds-footer-bar">
    <div class="kds-footer-brand">
      <div class="kds-footer-brand-name">DigiDining KDS</div>
      <div class="kds-footer-brand-sub">{branchSubtitle}</div>
    </div>
    {#if activeTab === 'active'}
      <div class="kds-footer-chips" role="toolbar" aria-label="Quick filters">
        {#each [
          ['all', 'ALL', orders.length],
          ['received', 'NEW', countReceived],
          ['preparing', 'COOKING', countPreparing],
          ['ready', 'READY', countReady],
          ['delayed', 'DELAYED', countDelayed],
        ] as [fid, short, cnt]}
          <button
            type="button"
            class="kds-footer-chip"
            class:is-active={activeFilter === fid}
            on:click={() => (activeFilter = fid as KdsFilter)}
          >
            {short} <span class="kds-footer-chip-n">{cnt}</span>
          </button>
        {/each}
      </div>
      {#if countReady > 0}
        <div class="kds-ready-badge">{countReady} READY TO SERVE</div>
      {/if}
    {/if}
  </footer>
</div>

<div class="kds-view-toolbar" role="toolbar" aria-label="View">
  <div class="kds-vtb-group">
    <button
      type="button"
      class="kds-vtb-btn"
      class:is-active={kdsFullscreen}
      on:click={toggleKdsFullscreen}
      title={kdsFullscreen ? 'Exit fullscreen (Esc)' : 'Fullscreen — cards only'}
      aria-pressed={kdsFullscreen}
    >
      {#if kdsFullscreen}
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
          ><path d="M8 3v3a2 2 0 01-2 2H3m18 0h-3a2 2 0 01-2-2V3m0 18v-3a2 2 0 012-2h3M3 16h3a2 2 0 012 2v3"/></svg
        >
      {:else}
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
          ><path d="M8 3H5a2 2 0 00-2 2v3m18 0V5a2 2 0 00-2-2h-3m0 18h3a2 2 0 002-2v-3M3 16v3a2 2 0 002 2h3"/></svg
        >
      {/if}
    </button>
    <span class="kds-vtb-lbl">{kdsFullscreen ? 'EXIT' : 'FULL'}</span>
  </div>

  <div class="kds-vtb-divider"></div>

  <div class="kds-vtb-group">
    <button
      type="button"
      class="kds-vtb-btn"
      disabled={zoomIdx >= ZOOM_LEVELS.length - 1}
      on:click={zoomInGrid}
      title="Zoom in (Ctrl++)"
      aria-label="Zoom in"
    >
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <circle cx="11" cy="11" r="8" />
        <path d="M21 21l-4.35-4.35M11 8v6M8 11h6" />
      </svg>
    </button>
    <span class="kds-vtb-lbl">IN</span>
  </div>

  <div class="kds-vtb-dots" aria-hidden="true">
    {#each ZOOM_LEVELS as z}
      <button
        type="button"
        class="kds-vtb-dot"
        class:is-current={gridZoom === z}
        on:click={() => setGridZoom(z)}
        title="Zoom {z.toUpperCase()}"
      ></button>
    {/each}
  </div>

  <div class="kds-vtb-group">
    <button
      type="button"
      class="kds-vtb-btn"
      disabled={zoomIdx <= 0}
      on:click={zoomOutGrid}
      title="Zoom out (Ctrl+-)"
      aria-label="Zoom out"
    >
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <circle cx="11" cy="11" r="8" />
        <path d="M21 21l-4.35-4.35M8 11h6" />
      </svg>
    </button>
    <span class="kds-vtb-lbl">OUT</span>
  </div>
</div>

<style>
  @keyframes kds-card-in {
    from {
      opacity: 0;
      transform: translateY(12px) scale(0.98);
    }
    to {
      opacity: 1;
      transform: translateY(0) scale(1);
    }
  }
  @keyframes kds-card-flash {
    0%,
    100% {
      transform: scale(1);
      outline-color: rgba(34, 197, 94, 0.3);
    }
    40% {
      transform: scale(1.01);
      outline-color: rgba(34, 197, 94, 0.7);
    }
  }
  @keyframes kds-live-pulse {
    0%,
    100% {
      box-shadow: 0 0 0 0 rgba(5, 150, 105, 0.5);
    }
    50% {
      box-shadow: 0 0 0 6px rgba(5, 150, 105, 0);
    }
  }
  @keyframes kds-alert-in {
    from {
      transform: translateY(-100%);
      opacity: 0;
    }
    to {
      transform: translateY(0);
      opacity: 1;
    }
  }

  :global(html.kds-fullscreen) {
    background: #0f172a;
  }
  :global(html.kds-fullscreen .kds-chrome),
  :global(html.kds-fullscreen .kds-footer-bar) {
    display: none !important;
  }
  :global(html.kds-fullscreen .kds-shell) {
    background: #0f172a;
    min-height: 100vh;
  }
  :global(html.kds-fullscreen .kds-main) {
    padding: 16px;
    padding-bottom: max(24px, calc(72px + env(safe-area-inset-bottom, 0px)));
    flex: 1;
  }
  :global(html.kds-fullscreen .kds-view-toolbar) {
    bottom: 20px;
  }

  .kds-shell {
    min-height: 100dvh;
    display: flex;
    flex-direction: column;
    background: var(--color-canvas-bone);
    color: var(--color-text-ink);
  }

  /* Sticky slate + bone header — scrolls as one unit (fixes wrapped topbar vs subheader overlap). */
  .kds-chrome {
    position: sticky;
    top: 0;
    z-index: 100;
    flex-shrink: 0;
    box-shadow: 0 2px 12px rgba(15, 23, 42, 0.06);
  }

  /* ── New order banner ── */
  .kds-alert-banner {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 13px 20px;
    background: #0f172a;
    border-bottom: 2px solid rgba(5, 150, 105, 0.4);
    color: #fff;
    font-weight: 700;
    font-size: 14px;
    box-shadow: 0 4px 24px rgba(0, 0, 0, 0.35);
    animation: kds-alert-in 0.3s cubic-bezier(0.16, 1, 0.3, 1);
  }
  .kds-alert-banner__pulse {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #4ade80;
    animation: kds-live-pulse 1.2s infinite;
    flex-shrink: 0;
  }
  .kds-alert-banner__ic {
    display: flex;
    color: #4ade80;
    flex-shrink: 0;
  }
  .kds-alert-banner__text {
    flex: 1;
  }
  .kds-alert-banner__grow {
    flex: 1;
  }
  .kds-alert-banner__dismiss {
    border: 1px solid rgba(255, 255, 255, 0.2);
    background: transparent;
    color: #fff;
    padding: 5px 14px;
    border-radius: 8px;
    font-weight: 800;
    cursor: pointer;
    font-size: 11px;
    font-family: inherit;
  }

  .kds-fs-hint {
    position: fixed;
    top: max(16px, env(safe-area-inset-top));
    left: 50%;
    transform: translateX(-50%);
    z-index: 650;
    background: rgba(15, 23, 42, 0.85);
    border: 1px solid rgba(255, 255, 255, 0.1);
    backdrop-filter: blur(12px);
    border-radius: 999px;
    padding: 6px 16px;
    color: rgba(255, 255, 255, 0.85);
    font-size: 11px;
    font-weight: 700;
    pointer-events: none;
    white-space: nowrap;
  }
  .kds-fs-hint__muted {
    color: rgba(255, 255, 255, 0.35);
    margin-right: 4px;
  }
  .kds-fs-hint__kbd {
    background: rgba(255, 255, 255, 0.1);
    border-radius: 4px;
    padding: 1px 5px;
    font-family: inherit;
    font-size: 10px;
  }

  /* ── Slate topbar (responsive parity with /orders .ord-topbar) ── */
  .kds-topbar {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 10px;
    row-gap: 8px;
    min-height: 56px;
    padding: max(0px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left));
    box-sizing: border-box;
    background: var(--color-nav-slate);
    color: #fff;
    z-index: 100;
  }

  .kds-topbar-back {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: 10px;
    border: 1px solid rgba(255, 255, 255, 0.1);
    background: rgba(255, 255, 255, 0.08);
    color: #fff;
    cursor: pointer;
    transition: background 0.15s ease;
    touch-action: manipulation;
  }
  .kds-topbar-back:hover {
    background: rgba(255, 255, 255, 0.14);
  }

  .kds-topbar-sep {
    flex-shrink: 0;
    width: 1px;
    height: 18px;
    background: rgba(255, 255, 255, 0.12);
    align-self: center;
  }

  .kds-topbar-sep--in-actions {
    height: 22px;
  }

  .kds-topbar :global(.kds-topbar-logo) {
    flex-shrink: 0;
    display: block;
  }

  .kds-topbar :global(.kds-topbar-logo--wide) {
    height: 22px;
    width: auto;
  }

  .kds-topbar :global(.kds-topbar-logo--mark) {
    height: 28px;
    width: auto;
    display: none;
  }

  .kds-topbar-title-cluster {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1 1 auto;
    min-width: 0;
  }

  .kds-topbar-title-text {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 1px;
    min-width: 0;
  }

  .kds-topbar-icon-wrap {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border-radius: 8px;
    background: rgba(34, 197, 94, 0.18);
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .kds-topbar-icon-inner {
    color: #4ade80;
    display: flex;
  }

  .kds-topbar-page-name {
    font-size: 13px;
    font-weight: 900;
    color: #fff;
    letter-spacing: -0.01em;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 52vw;
  }

  .kds-topbar-tagline {
    font-size: 11px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.35);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 70vw;
  }

  .kds-topbar-stats {
    display: flex;
    gap: 6px;
    margin-left: 8px;
    flex-shrink: 0;
    flex-wrap: nowrap;
  }

  .kds-stat-pill {
    display: flex;
    align-items: center;
    gap: 8px;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 12px;
    padding: 6px 12px;
  }
  .kds-stat-pill--alert {
    border-color: rgba(239, 68, 68, 0.4);
    background: rgba(239, 68, 68, 0.1);
  }
  .kds-stat-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    flex-shrink: 0;
  }
  .kds-stat-val {
    font-size: 16px;
    font-weight: 900;
    line-height: 1;
  }
  .kds-stat-lbl {
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: rgba(255, 255, 255, 0.45);
    margin-top: 2px;
  }

  .kds-topbar-spacer {
    flex: 1;
    min-width: 8px;
  }

  .kds-topbar-spacer--hide-sm {
    display: block;
  }

  .kds-topbar-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    margin-left: auto;
    flex-wrap: nowrap;
  }

  .kds-topbar-actions :global(.kds-sync-pill) {
    flex-shrink: 0;
  }

  .kds-topbar-clock {
    font-size: 12px;
    font-weight: 600;
    color: rgba(255, 255, 255, 0.45);
    flex-shrink: 0;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .kds-tab-seg {
    display: flex;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 12px;
    padding: 3px;
    gap: 2px;
    flex-shrink: 0;
  }
  .kds-tab-seg button {
    padding: 5px 14px;
    border-radius: 9px;
    border: none;
    font-family: inherit;
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    background: transparent;
    color: rgba(255, 255, 255, 0.5);
    transition: all 0.13s;
    white-space: nowrap;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    flex-shrink: 0;
    touch-action: manipulation;
  }
  .kds-tab-seg button.is-active {
    background: rgba(255, 255, 255, 0.15);
    color: #fff;
  }

  @media (max-width: 1024px) {
    .kds-topbar {
      padding-left: max(12px, env(safe-area-inset-left));
      padding-right: max(12px, env(safe-area-inset-right));
      gap: 6px 8px;
    }

    .kds-topbar :global(.kds-topbar-logo--wide) {
      height: 20px;
    }

    .kds-topbar-page-name {
      font-size: 12px;
      max-width: 38vw;
    }

    .kds-topbar-tagline {
      font-size: 10px;
    }

    .kds-topbar-actions {
      gap: 6px;
    }

    .kds-topbar-actions :global(.kds-sync-pill) {
      padding: 3px 8px;
      min-height: 26px;
    }
  }

  /* Narrow tablet: mark logo, hide decorative chrome & stats */
  @media (max-width: 900px) and (min-width: 641px) {
    .kds-topbar-sep--hide-sm {
      display: none;
    }

    .kds-topbar-spacer--hide-sm {
      display: none;
    }

    .kds-topbar :global(.kds-topbar-logo--wide) {
      display: none;
    }

    .kds-topbar :global(.kds-topbar-logo--mark) {
      display: block;
      height: 26px;
    }

    .kds-topbar-stats {
      display: none !important;
    }

    .kds-topbar-title-cluster {
      flex: 1 1 min(0, 200px);
    }

    .kds-topbar-tagline {
      display: none;
    }

    .kds-topbar-page-name {
      max-width: none;
    }

    .kds-topbar-icon-wrap {
      width: 26px;
      height: 26px;
    }

    .kds-topbar-icon-wrap :global(svg) {
      width: 13px;
      height: 13px;
    }
  }

  /* Mobile: compact bar — clock + tabs; hide sync pill & logos */
  @media (max-width: 640px) {
    .kds-topbar {
      flex-flow: nowrap;
      align-items: center;
      gap: 10px;
      row-gap: 0;
      padding: max(8px, env(safe-area-inset-top)) max(12px, env(safe-area-inset-right)) 10px max(12px, env(safe-area-inset-left));
      min-height: 52px;
    }

    .kds-topbar :global(.kds-topbar-logo--wide),
    .kds-topbar :global(.kds-topbar-logo--mark) {
      display: none !important;
    }

    .kds-topbar-sep,
    .kds-topbar-sep--hide-sm,
    .kds-topbar-sep--in-actions {
      display: none !important;
    }

    .kds-topbar-spacer,
    .kds-topbar-spacer--hide-sm {
      display: none !important;
    }

    .kds-topbar-icon-wrap {
      display: flex !important;
      width: 30px;
      height: 30px;
      border-radius: 9px;
      flex-shrink: 0;
    }

    .kds-topbar-icon-wrap :global(svg) {
      width: 14px;
      height: 14px;
    }

    .kds-topbar-actions :global(.kds-sync-pill) {
      display: none !important;
    }

    .kds-topbar-title-cluster {
      flex: 1 1 auto;
      min-width: 0;
      align-items: center;
      gap: 8px;
    }

    .kds-topbar-title-text {
      gap: 2px;
    }

    .kds-topbar-page-name {
      font-size: 17px;
      font-weight: 900;
      letter-spacing: -0.02em;
      line-height: 1.2;
      max-width: 100%;
    }

    .kds-topbar-tagline {
      display: -webkit-box !important;
      font-size: 12px;
      font-weight: 600;
      color: rgba(255, 255, 255, 0.42);
      line-height: 1.25;
      max-width: 100%;
      white-space: normal;
      -webkit-line-clamp: 2;
      line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden;
    }

    .kds-topbar-actions {
      flex-shrink: 0;
      margin-left: auto;
      flex-basis: auto;
      padding-top: 0;
      gap: 6px;
      min-width: 0;
    }

    .kds-topbar-clock--actions {
      display: block !important;
      font-size: 13px;
      font-weight: 600;
      color: rgba(255, 255, 255, 0.5);
      padding-top: 2px;
    }

    .kds-tab-seg {
      padding: 2px;
      gap: 1px;
      min-width: 0;
      flex: 1 1 auto;
      max-width: min(200px, 42vw);
    }

    .kds-tab-seg button {
      padding: 5px 8px;
      font-size: 10px;
      letter-spacing: 0.03em;
    }

    .kds-topbar-back {
      width: 40px;
      height: 40px;
      border-radius: 12px;
    }
  }

  /* ── Subheader (bone strip) ── */
  .kds-subheader {
    background: #f0eee9;
    padding: 14px max(20px, env(safe-area-inset-right)) 0 max(20px, env(safe-area-inset-left));
    border-bottom: 1px solid rgba(222, 219, 211, 0.85);
    flex-shrink: 0;
  }

  .kds-subheader-text {
    min-width: 0;
    /* flex: 1 1 220px; */
  }

  .kds-subheader-row {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 14px;
  }

  .kds-kicker {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.2em;
    color: var(--color-brand-persimmon);
    margin-bottom: 4px;
    display: block;
  }

  .kds-page-title {
    margin: 0;
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.03em;
    line-height: 1;
    color: var(--color-text-ink);
  }

  .kds-page-sub {
    margin: 4px 0 0;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .kds-search-wrap {
    display: flex;
    align-items: center;
    gap: 8px;
    background: #fff;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    padding: 0 12px;
    height: 38px;
    width: min(100%, 280px);
    flex-shrink: 1;
    min-width: 0;
    transition:
      border-color 0.15s,
      box-shadow 0.15s;
    box-sizing: border-box;
    box-shadow: 0 1px 2px rgba(26, 26, 26, 0.04);
  }
  .kds-search-wrap:focus-within {
    border-color: var(--color-brand-persimmon);
    box-shadow: 0 0 0 3px rgba(227, 66, 52, 0.1);
  }
  .kds-search-wrap input {
    flex: 1;
    border: none;
    outline: none;
    background: transparent;
    font-family: inherit;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-text-ink);
    min-width: 0;
  }
  .kds-search-icon {
    color: var(--color-text-pebble);
    display: flex;
  }
  .kds-search-clear {
    background: none;
    border: none;
    cursor: pointer;
    color: var(--color-text-pebble);
    font-size: 18px;
    line-height: 1;
    padding: 0;
  }

  .kds-chip-row {
    display: flex;
    gap: 6px;
    flex-wrap: nowrap;
    padding-bottom: 12px;
    overflow-x: auto;
    scrollbar-width: thin;
    -webkit-overflow-scrolling: touch;
    margin: 0 -4px;
    padding-left: 4px;
    padding-right: 4px;
  }
  .kds-chip-row::-webkit-scrollbar {
    height: 3px;
  }
  .kds-chip-row::-webkit-scrollbar-thumb {
    background: rgba(26, 26, 26, 0.12);
    border-radius: 4px;
  }

  .kds-chip {
    padding: 5px 12px;
    border-radius: 10px;
    border: 1px solid var(--color-stroke-sand);
    background: #e8e5df;
    color: var(--color-text-pebble);
    font-family: inherit;
    font-size: 10px;
    font-weight: 900;
    cursor: pointer;
    transition: all 0.13s;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    white-space: nowrap;
    flex-shrink: 0;
    touch-action: manipulation;
  }
  .kds-chip.is-active {
    background: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
    color: #fff;
  }
  .kds-chip:hover:not(.is-active) {
    border-color: var(--color-brand-persimmon);
    color: var(--color-brand-persimmon);
  }

  .kds-error {
    margin: 8px 20px 0;
    padding: 10px 12px;
    border-radius: 10px;
    background: var(--color-error-bg);
    color: var(--color-error-fg);
    font-weight: 600;
    font-size: 0.875rem;
  }

  .kds-hint {
    margin: 8px 20px 0;
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .kds-hint--pad {
    padding-bottom: 8px;
  }

  /* ── Main grid ── */
  .kds-main {
    flex: 1;
    padding: 16px max(20px, env(safe-area-inset-right))
      max(28px, calc(96px + env(safe-area-inset-bottom, 0px))) max(20px, env(safe-area-inset-left));
    min-height: 0;
  }

  .kds-grid {
    display: grid;
    align-content: start;
    animation: kds-card-in 0.25s ease;
  }

  .kds-grid--sm {
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 10px;
  }
  .kds-grid--md {
    grid-template-columns: repeat(auto-fill, minmax(290px, 1fr));
    gap: 14px;
  }
  .kds-grid--lg {
    grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
    gap: 18px;
  }
  .kds-grid--xl {
    grid-template-columns: repeat(auto-fill, minmax(440px, 1fr));
    gap: 20px;
  }

  /* ── Cards ── */
  .kds-card {
    --kds-accent-top: var(--color-brand-persimmon);
    container-type: inline-size;
    container-name: kds-card;
    background: #fff;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    border-top: 3px solid var(--kds-accent-top);
    display: flex;
    flex-direction: column;
    min-height: 280px;
    box-shadow: 0 4px 16px rgba(26, 26, 26, 0.06);
    overflow: hidden;
    position: relative;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
    animation: kds-card-in 0.25s ease;
  }
  .kds-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 12px 32px rgba(26, 26, 26, 0.1);
  }
  .kds-card--flash {
    animation: kds-card-flash 0.9s ease-in-out 3, kds-card-in 0.25s ease;
    outline: 2px solid rgba(34, 197, 94, 0.5);
  }

  .kds-card--dark {
    background: #1e293b;
    border-color: #334155;
    color: #e2e8f0;
    box-shadow: 0 8px 28px rgba(0, 0, 0, 0.28);
  }
  .kds-card--dark:hover {
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.35);
  }

  :global(html.kds-fullscreen) .kds-done-card {
    background: #1e293b;
    border-color: #334155;
    color: #e2e8f0;
    opacity: 0.92;
  }
  :global(html.kds-fullscreen) .kds-done-card:hover {
    opacity: 1;
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.3);
  }

  .kds-warn-strip {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 5px 16px;
    background: #fef2f2;
    border-bottom: 1px solid #fecaca;
    font-size: 10px;
    font-weight: 900;
    color: #ef4444;
    text-transform: uppercase;
    letter-spacing: 0.08em;
  }
  .kds-warn-strip--dark {
    background: rgba(239, 68, 68, 0.15);
    border-bottom-color: rgba(239, 68, 68, 0.3);
  }

  .kds-card-head {
    padding: 14px 16px 10px;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
  }

  .kds-card-table-row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }

  .kds-card-table {
    font-size: 16px;
    font-weight: 900;
    letter-spacing: -0.01em;
    color: var(--color-text-ink);
  }
  .kds-card--dark .kds-card-table {
    color: #e2e8f0;
  }

  .kds-type-pill {
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--color-text-pebble);
    background: #e8e5df;
    padding: 2px 7px;
    border-radius: 6px;
  }
  .kds-card--dark .kds-type-pill {
    background: #334155;
    color: #94a3b8;
  }

  .kds-card-num {
    display: block;
    margin-top: 4px;
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .kds-card--dark .kds-card-num {
    color: #94a3b8;
  }

  .kds-card-head-right {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 6px;
  }

  .kds-card-elapsed {
    font-size: 18px;
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.02em;
    color: var(--color-text-ink);
  }
  .kds-card-elapsed--warn {
    color: #ef4444 !important;
  }
  .kds-card--dark .kds-card-elapsed {
    color: #e2e8f0;
  }

  .kds-status-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    white-space: nowrap;
  }
  .kds-status-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    flex-shrink: 0;
  }

  .kds-card-rule {
    height: 1px;
    background: var(--color-stroke-sand);
    margin: 0 16px;
  }
  .kds-card-rule--dark {
    background: #334155;
  }
  .kds-card-rule--pad {
    margin: 0 16px 12px;
  }

  .kds-card-lines {
    list-style: none;
    margin: 0;
    padding: 12px 16px;
    display: flex;
    flex-direction: column;
    gap: 10px;
    flex: 1;
  }

  .kds-line-row {
    display: flex;
    gap: 10px;
    align-items: baseline;
  }
  .kds-line-qty {
    font-size: 13px;
    font-weight: 900;
    min-width: 22px;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  .kds-line-name {
    font-size: 14px;
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .kds-card--dark .kds-line-name {
    color: #e2e8f0;
  }

  .kds-line-mod {
    margin-left: 32px;
    font-size: 11px;
    color: var(--color-text-pebble);
    font-weight: 600;
  }
  .kds-card--dark .kds-line-mod {
    color: #94a3b8;
  }

  .kds-line-note {
    margin: 4px 0 0;
    font-size: 11px;
    font-style: italic;
    color: var(--color-status-terracotta);
  }

  .kds-order-note-banner {
    margin: 0 16px 12px;
    background: #fff7ed;
    border: 1px solid #fed7aa;
    border-radius: 10px;
    padding: 7px 10px;
    display: flex;
    gap: 7px;
    align-items: flex-start;
    font-size: 11px;
    font-weight: 700;
    color: #92400e;
    line-height: 1.4;
  }
  .kds-order-note-banner :global(svg) {
    flex-shrink: 0;
    color: #f97316;
    margin-top: 2px;
  }
  .kds-order-note-banner--dark {
    background: rgba(249, 115, 22, 0.12);
    border-color: rgba(249, 115, 22, 0.3);
    color: #fdba74;
  }

  .kds-card-actions {
    padding: 0 clamp(10px, 3.5cqi, 16px) clamp(12px, 3.5cqi, 16px);
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: stretch;
    min-width: 0;
  }

  .kds-cta {
    flex: 1 1 min(100%, 12rem);
    min-width: 0;
    border: none;
    border-radius: 12px;
    padding: clamp(10px, 2.8cqi, 12px) clamp(12px, 3cqi, 16px);
    font-size: clamp(11px, 2.75cqi, 12px);
    font-weight: 900;
    cursor: pointer;
    font-family: inherit;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: clamp(6px, 1.5cqi, 8px);
    transition: all 0.15s;
    color: #fff;
    touch-action: manipulation;
  }

  .kds-cta > span:first-of-type {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    text-align: left;
  }
  .kds-cta:hover:not(:disabled) {
    transform: translateY(-1px);
    filter: brightness(1.08);
  }
  .kds-cta:active:not(:disabled) {
    transform: scale(0.98);
  }
  .kds-cta:disabled {
    opacity: 0.6;
    cursor: wait;
    transform: none;
  }
  .kds-cta--recv {
    background: var(--color-brand-persimmon);
    box-shadow: 0 4px 14px rgba(227, 66, 52, 0.4);
  }
  .kds-cta--prep {
    background: #ca8a04;
    box-shadow: 0 4px 14px rgba(202, 138, 4, 0.35);
  }
  .kds-cta--ready {
    background: #16a34a;
    box-shadow: 0 4px 14px rgba(22, 163, 74, 0.35);
  }

  .kds-cta-meta {
    display: flex;
    align-items: center;
    gap: 6px;
    opacity: 0.85;
    font-size: clamp(10px, 2.5cqi, 11px);
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    flex-shrink: 0;
  }

  .kds-print-btn {
    box-sizing: border-box;
    width: clamp(44px, 12cqi, 48px);
    min-height: clamp(44px, 12cqi, 48px);
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 12px;
    background: #fff;
    color: var(--color-text-pebble);
    cursor: pointer;
    touch-action: manipulation;
    transition:
      border-color 0.14s,
      color 0.14s;
  }

  /* Narrow cards (grid zoom “sm”, mobile columns): stack primary + print */
  @container kds-card (max-width: 300px) {
    .kds-card-actions {
      flex-direction: column;
      flex-wrap: nowrap;
      align-items: stretch;
      gap: 8px;
    }

    .kds-cta {
      flex: 1 1 auto;
      width: 100%;
      min-height: 44px;
    }

    .kds-print-btn {
      width: 100%;
      height: 44px;
      min-height: 44px;
    }
  }
  .kds-print-btn:hover {
    color: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
  }
  .kds-card--dark .kds-print-btn {
    background: #1e293b;
    border-color: #334155;
    color: #94a3b8;
  }

  /* Done card */
  .kds-done-card {
    background: #fff;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    border-top: 3px solid #16a34a;
    min-height: auto;
    opacity: 0.78;
    box-shadow: 0 4px 16px rgba(26, 26, 26, 0.06);
    animation: kds-card-in 0.25s ease;
    transition:
      opacity 0.2s ease,
      transform 0.2s ease,
      box-shadow 0.2s ease;
  }
  .kds-done-card:hover {
    opacity: 1;
    transform: translateY(-2px);
    box-shadow: 0 10px 28px rgba(26, 26, 26, 0.1);
  }
  .kds-done-card--dark {
    background: #1e293b;
    border-color: #334155;
    color: #e2e8f0;
  }

  .kds-done-top {
    padding: 14px 16px 12px;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
  }

  .kds-done-row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 4px;
  }

  .kds-served-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #dcfce7;
    color: #16a34a;
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }
  .kds-served-dot {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: #22c55e;
  }
  .kds-done-card--dark .kds-served-pill {
    background: rgba(22, 163, 74, 0.2);
    color: #86efac;
  }

  .kds-done-timebox {
    background: #e8e5df;
    border-radius: 8px;
    padding: 5px 10px;
    text-align: center;
  }
  .kds-done-card--dark .kds-done-timebox {
    background: #334155;
  }
  .kds-done-time {
    font-size: 11px;
    font-weight: 900;
    color: var(--color-text-pebble);
  }
  .kds-done-time-lbl {
    font-size: 9px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  .kds-done-lines {
    padding: 10px 16px 14px;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .kds-done-line {
    display: flex;
    gap: 8px;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }
  .kds-done-card--dark .kds-done-line {
    color: #94a3b8;
  }
  .kds-done-qty {
    font-weight: 900;
    color: #16a34a;
    min-width: 20px;
    text-align: right;
  }

  /* Empty */
  .kds-empty {
    grid-column: 1 / -1;
    background: #fff;
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 48px 24px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 10px;
    color: var(--color-text-pebble);
    text-align: center;
    min-height: 280px;
  }
  .kds-grid--dark .kds-empty {
    background: #1e293b;
    border-color: #334155;
    color: #94a3b8;
  }
  .kds-empty__icon {
    color: var(--color-text-pebble);
    margin-bottom: 4px;
  }
  .kds-empty__title {
    font-size: 14px;
    font-weight: 800;
    color: var(--color-text-ink);
  }
  .kds-grid--dark .kds-empty__title {
    color: #e2e8f0;
  }
  .kds-empty__desc {
    font-size: 12px;
    font-weight: 600;
    max-width: 320px;
    line-height: 1.45;
  }
  .kds-empty__cta {
    margin-top: 8px;
    padding: 10px 18px;
    border: none;
    border-radius: 12px;
    background: var(--color-brand-persimmon);
    color: #fff;
    font-weight: 900;
    font-size: 13px;
    cursor: pointer;
    font-family: inherit;
  }
  .kds-empty__link {
    margin-top: 4px;
    background: none;
    border: none;
    color: var(--color-brand-persimmon);
    font-weight: 800;
    font-size: 12px;
    cursor: pointer;
    text-decoration: underline;
    font-family: inherit;
  }
  .kds-empty--compact {
    min-height: 200px;
    padding: 32px 20px;
  }

  /* Footer */
  .kds-footer-bar {
    position: sticky;
    bottom: 0;
    z-index: 45;
    background: #f0eee9;
    padding: 10px max(20px, env(safe-area-inset-right)) max(14px, calc(10px + env(safe-area-inset-bottom, 0px)))
      max(20px, env(safe-area-inset-left));
    border-top: 1px solid var(--color-stroke-sand);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    flex-shrink: 0;
    box-shadow: 0 -4px 20px rgba(26, 26, 26, 0.05);
  }

  .kds-footer-brand-name {
    font-size: 12px;
    font-weight: 900;
    letter-spacing: -0.01em;
    color: var(--color-text-ink);
  }
  .kds-footer-brand-sub {
    font-size: 11px;
    font-weight: 600;
    color: var(--color-text-pebble);
  }

  .kds-footer-chips {
    display: flex;
    gap: 5px;
    flex-wrap: wrap;
    flex: 1;
    justify-content: center;
  }

  .kds-footer-chip {
    padding: 4px 10px;
    border-radius: 999px;
    border: 1px solid var(--color-stroke-sand);
    background: #e8e5df;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    cursor: pointer;
    font-family: inherit;
    color: var(--color-text-pebble);
    transition: all 0.13s;
  }
  .kds-footer-chip-n {
    opacity: 0.75;
  }
  .kds-footer-chip.is-active {
    background: var(--color-brand-persimmon);
    border-color: var(--color-brand-persimmon);
    color: #fff;
  }

  .kds-ready-badge {
    font-size: 10px;
    font-weight: 900;
    color: #16a34a;
    background: #dcfce7;
    border: 1px solid #bbf7d0;
    border-radius: 8px;
    padding: 5px 10px;
    letter-spacing: 0.04em;
    white-space: nowrap;
  }

  /* Floating toolbar */
  .kds-view-toolbar {
    position: fixed;
    bottom: max(72px, calc(64px + env(safe-area-inset-bottom, 0px)));
    right: max(20px, env(safe-area-inset-right));
    z-index: 480;
    display: flex;
    flex-direction: column;
    gap: 6px;
    align-items: center;
    animation: kds-toolbar-in 0.22s ease;
  }

  @keyframes kds-toolbar-in {
    from {
      opacity: 0;
      transform: translateY(8px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }

  .kds-vtb-group {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 2px;
  }

  .kds-vtb-btn {
    width: 40px;
    height: 40px;
    border-radius: 12px;
    background: var(--color-nav-slate);
    border: 1px solid rgba(255, 255, 255, 0.1);
    color: #fff;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 16px rgba(0, 0, 0, 0.2);
    transition: all 0.15s;
    font-family: inherit;
    padding: 0;
  }
  .kds-vtb-btn:hover:not(:disabled) {
    background: #334155;
    transform: translateY(-1px);
    box-shadow: 0 6px 20px rgba(0, 0, 0, 0.25);
  }
  .kds-vtb-btn:active:not(:disabled) {
    transform: scale(0.95);
  }
  .kds-vtb-btn:disabled {
    opacity: 0.35;
    cursor: not-allowed;
  }
  .kds-vtb-btn.is-active {
    background: var(--color-brand-persimmon);
    border-color: rgba(227, 66, 52, 0.4);
  }

  .kds-vtb-lbl {
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: rgba(255, 255, 255, 0.5);
    text-align: center;
    margin-top: 1px;
  }

  .kds-vtb-divider {
    height: 1px;
    width: 28px;
    background: rgba(255, 255, 255, 0.08);
    margin: 2px 6px;
  }

  .kds-vtb-dots {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 3px;
    padding: 2px 0;
  }

  .kds-vtb-dot {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    border: none;
    padding: 0;
    background: rgba(255, 255, 255, 0.2);
    cursor: pointer;
    transition: all 0.15s;
  }
  .kds-vtb-dot.is-current {
    width: 8px;
    height: 8px;
    background: var(--color-brand-persimmon);
  }

  @media (max-width: 680px) {
    .kds-hide-sm {
      display: none !important;
    }
  }

  @media (max-width: 480px) {
    .kds-hide-xs {
      display: none !important;
    }
    .kds-subheader {
      padding: 12px 12px 0;
    }
    .kds-main {
      padding: 12px 12px max(24px, calc(96px + env(safe-area-inset-bottom, 0px)));
    }
    .kds-footer-bar {
      padding: 8px 12px max(12px, calc(8px + env(safe-area-inset-bottom, 0px)));
    }
    .kds-view-toolbar {
      right: max(12px, env(safe-area-inset-right));
      bottom: max(56px, calc(52px + env(safe-area-inset-bottom, 0px)));
    }
  }

  @media (max-width: 640px) {
    .kds-subheader-row {
      flex-direction: column;
      align-items: stretch;
    }
    .kds-search-wrap {
      width: 100%;
      max-width: none;
    }

    .kds-grid--sm,
    .kds-grid--md,
    .kds-grid--lg,
    .kds-grid--xl {
      grid-template-columns: 1fr;
    }
  }

  @media (min-width: 641px) and (max-width: 960px) {
    .kds-grid--md,
    .kds-grid--lg,
    .kds-grid--xl {
      grid-template-columns: repeat(2, 1fr);
    }
  }
</style>

