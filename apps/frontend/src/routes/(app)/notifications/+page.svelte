<script lang="ts">
  import { onMount } from 'svelte';
  import { get } from 'svelte/store';
  import { fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { currentUser } from '$lib/stores/auth.store';
  import {
    notificationService,
    type UserNotificationRow,
    type NotificationPreferenceRow,
  } from '$lib/services/notification.service';

  // ── Icon paths (stroke, 24-viewBox) ──────────────────────────────────────

  const I = {
    bell:       'M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0',
    sync:       'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15',
    stock:      'M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z',
    order:      'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4',
    staff:      'M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75M9 7a4 4 0 100 8 4 4 0 000-8z',
    billing:    'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z',
    supplier:   'M9 17a2 2 0 11-4 0 2 2 0 014 0zM21 17a2 2 0 11-4 0 2 2 0 014 0zM1 1h4l2.68 13.39a2 2 0 001.95 1.61h9.74a2 2 0 001.95-1.61L23 6H6',
    system:     'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065zM15 12a3 3 0 11-6 0 3 3 0 016 0z',
    security:   'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
    pin:        'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z',
    mailOpen:   'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
    trash:      'M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6',
    check:      'M20 6L9 17l-5-5',
    arrowRight: 'M5 12h14M12 5l7 7-7 7',
    search:     'M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z',
    close:      'M18 6L6 18M6 6l12 12',
  };

  // ── Type display config ───────────────────────────────────────────────────

  const TYPE_CFG: Record<string, { label: string; color: string; bg: string; icon: string }> = {
    'order.placed':                 { label: 'Order',        color: '#3B82F6', bg: '#EFF6FF', icon: I.order    },
    'order.ready':                  { label: 'Order',        color: '#3B82F6', bg: '#EFF6FF', icon: I.order    },
    'order.voided':                 { label: 'Order',        color: '#3B82F6', bg: '#EFF6FF', icon: I.order    },
    'staff.invited':                { label: 'Staff',        color: '#8B5CF6', bg: '#F5F3FF', icon: I.staff    },
    'staff.accepted':               { label: 'Staff',        color: '#8B5CF6', bg: '#F5F3FF', icon: I.staff    },
    'staff.role_changed':           { label: 'Staff',        color: '#8B5CF6', bg: '#F5F3FF', icon: I.staff    },
    'billing.payment_received':     { label: 'Billing',      color: '#10B981', bg: '#F0FDF4', icon: I.billing  },
    'billing.subscription_renewal': { label: 'Billing',      color: '#10B981', bg: '#F0FDF4', icon: I.billing  },
    'supplier.payable_created':     { label: 'Supplier',     color: '#D99441', bg: '#FFFBEB', icon: I.supplier },
    'supplier.payable_overdue':     { label: 'Supplier',     color: '#D99441', bg: '#FFFBEB', icon: I.supplier },
    'operational.inventory':        { label: 'Inventory',    color: '#F97316', bg: '#FFF7ED', icon: I.stock    },
    'operational.payables':         { label: 'Payables',     color: '#D99441', bg: '#FFFBEB', icon: I.supplier },
    'system.generic':               { label: 'System',       color: '#64748B', bg: '#F8FAFC', icon: I.system   },
    'security.pin_reset_request':   { label: 'Security',     color: '#64748B', bg: '#EEF2FF', icon: I.security },
    'security.pin_reset_result':    { label: 'Security',     color: '#64748B', bg: '#EEF2FF', icon: I.security },
    'sync.failure':                 { label: 'Sync',         color: '#DC2626', bg: '#FEF2F2', icon: I.sync     },
    'sync.conflict':                { label: 'Sync',         color: '#D97706', bg: '#FFFBEB', icon: I.sync     },
  };

  function typeCfg(type: string) {
    return TYPE_CFG[type] ?? { label: 'Notification', color: '#64748B', bg: '#F8FAFC', icon: I.bell };
  }

  // ── Sidebar filters ───────────────────────────────────────────────────────

  type SidebarFilter = { id: string; label: string; iconPath: string; color: string; bg: string; group?: string };
  const SIDEBAR_FILTERS: (null | SidebarFilter)[] = [
    { id: 'all',      label: 'All',              iconPath: I.bell,     color: '#E34234', bg: '#fef4f2' },
    { id: 'unread',   label: 'Unread',           iconPath: I.mailOpen, color: '#E34234', bg: '#fef4f2' },
    { id: 'pinned',   label: 'Pinned',           iconPath: I.pin,      color: '#F59E0B', bg: '#FFFBEB' },
    null,
    { id: 'order',    label: 'Order Updates',    iconPath: I.order,    color: '#3B82F6', bg: '#EFF6FF', group: 'order'    },
    { id: 'staff',    label: 'Staff Activity',   iconPath: I.staff,    color: '#8B5CF6', bg: '#F5F3FF', group: 'staff'    },
    { id: 'billing',  label: 'Billing',          iconPath: I.billing,  color: '#10B981', bg: '#F0FDF4', group: 'billing'  },
    { id: 'supplier', label: 'Supplier Updates', iconPath: I.supplier, color: '#D99441', bg: '#FFFBEB', group: 'supplier' },
    { id: 'operational', label: 'Inventory',     iconPath: I.stock,    color: '#F97316', bg: '#FFF7ED', group: 'operational' },
    { id: 'system',   label: 'System',           iconPath: I.system,   color: '#64748B', bg: '#F8FAFC', group: 'system'   },
    { id: 'security', label: 'Security',         iconPath: I.security, color: '#64748B', bg: '#EEF2FF', group: 'security' },
    { id: 'sync',     label: 'Sync',             iconPath: I.sync,     color: '#DC2626', bg: '#FEF2F2', group: 'sync'     },
  ];

  // ── Preferences config ────────────────────────────────────────────────────

  const PREF_CFG: Record<string, { section: string; label: string; desc: string }> = {
    'order.placed':                 { section: 'ORDERS',               label: 'New orders',                   desc: 'Notify when a new order is placed at your branch'               },
    'order.ready':                  { section: 'ORDERS',               label: 'Order ready',                  desc: 'Notify when kitchen marks an order as ready for serving'         },
    'order.voided':                 { section: 'ORDERS',               label: 'Order voided',                 desc: 'Notify when an order is voided by staff'                        },
    'staff.invited':                { section: 'TEAM',                 label: 'Staff invitations sent',       desc: 'Notify when a team invitation is dispatched'                    },
    'staff.accepted':               { section: 'TEAM',                 label: 'Invitation accepted',          desc: 'Notify when a team member accepts your invitation'              },
    'staff.role_changed':           { section: 'TEAM',                 label: 'Role changes',                 desc: 'Notify when your account role is updated by an owner'           },
    'billing.payment_received':     { section: 'BILLING & SUPPLIERS',  label: 'Payment received',             desc: 'Confirm when a customer payment is processed'                   },
    'billing.subscription_renewal': { section: 'BILLING & SUPPLIERS',  label: 'Subscription renewal',         desc: 'Alert 7 and 3 days before your plan renews'                     },
    'supplier.payable_created':     { section: 'BILLING & SUPPLIERS',  label: 'New supplier payable',         desc: 'Notify when a new invoice payable is recorded'                  },
    'supplier.payable_overdue':     { section: 'BILLING & SUPPLIERS',  label: 'Overdue payables',             desc: 'Alert when a supplier invoice is past its due date'             },
    'operational.inventory':        { section: 'OPERATIONS',           label: 'Inventory & stock alerts',     desc: 'Notify when items are low, out of stock, or nearing expiry'     },
    'operational.payables':         { section: 'OPERATIONS',           label: 'Operational payables',         desc: 'Alert on operational invoice status and due dates'              },
    'system.generic':               { section: 'SYSTEM',               label: 'System notifications',         desc: 'General system updates, maintenance, and sync alerts'           },
    'security.pin_reset_request':   { section: 'SECURITY',             label: 'PIN reset requests',           desc: 'Notify when a staff member requests a PIN reset'                },
    'security.pin_reset_result':    { section: 'SECURITY',             label: 'PIN reset results',            desc: 'Confirm when a PIN reset is approved or rejected'               },
    'sync.failure':                 { section: 'SYNC',                 label: 'Sync failures',                desc: 'Notify when an offline sync operation fails permanently'        },
    'sync.conflict':                { section: 'SYNC',                 label: 'Sync conflicts',               desc: 'Notify when a sync conflict requires your review'              },
  };

  const PREF_SECTION_ORDER = ['ORDERS', 'TEAM', 'BILLING & SUPPLIERS', 'OPERATIONS', 'SECURITY', 'SYNC', 'SYSTEM'];

  // ── State ─────────────────────────────────────────────────────────────────

  let canView = false;
  let tab: 'inbox' | 'preferences' = 'inbox';
  let activeFilter = 'all';
  let search = '';

  let notifications: UserNotificationRow[] = [];
  let selected: Set<string> = new Set();
  let prefs: NotificationPreferenceRow[] = [];

  let listLoading = true;
  let prefLoading = true;
  let prefSaving = false;
  let markingAll = false;
  let listError = '';
  let prefError = '';

  let currentPage = 1;
  let lastPage = 1;

  $: canView = $currentUser !== null;
  $: unreadCount = notifications.filter(n => !n.read_at).length;
  $: pinnedCount = notifications.filter(n => !!n.pinned_at).length;

  // Per-group unread counts for sidebar badges
  $: groupCounts = (() => {
    const c: Record<string, number> = {};
    notifications.forEach(n => {
      if (n.read_at) return;
      const grp = n.type.split('.')[0];
      c[grp] = (c[grp] ?? 0) + 1;
    });
    return c;
  })();

  function filterCount(f: SidebarFilter): number {
    if (f.id === 'all')    return unreadCount;
    if (f.id === 'unread') return unreadCount;
    if (f.id === 'pinned') return pinnedCount;
    return groupCounts[f.group ?? f.id] ?? 0;
  }

  $: filtered = (() => {
    let list = notifications;
    if (activeFilter === 'unread') {
      list = list.filter(n => !n.read_at);
    } else if (activeFilter === 'pinned') {
      list = list.filter(n => !!n.pinned_at);
    } else if (activeFilter !== 'all') {
      const f = SIDEBAR_FILTERS.find(x => x && x.id === activeFilter) as SidebarFilter | undefined;
      const grp = f?.group ?? activeFilter;
      list = list.filter(n => n.type.startsWith(grp + '.'));
    }
    if (search.trim()) {
      const q = search.toLowerCase();
      list = list.filter(n =>
        n.title.toLowerCase().includes(q) ||
        (n.body ?? '').toLowerCase().includes(q)
      );
    }
    // Pinned items float to top within any filter
    return [...list].sort((a, b) => {
      if (a.pinned_at && !b.pinned_at) return -1;
      if (!a.pinned_at && b.pinned_at) return 1;
      return 0;
    });
  })();

  $: grouped = (() => {
    const order: string[] = [];
    const map: Record<string, UserNotificationRow[]> = {};
    filtered.forEach(n => {
      const label = dateGroup(n.created_at);
      if (!map[label]) { map[label] = []; order.push(label); }
      map[label].push(n);
    });
    return order.map(label => ({ label, items: map[label] }));
  })();

  $: allSelected = filtered.length > 0 && selected.size === filtered.length;

  $: prefSections = (() => {
    const sMap: Record<string, { type: string; cfg: (typeof PREF_CFG)[string]; pref: NotificationPreferenceRow }[]> = {};
    prefs.forEach(p => {
      const cfg = PREF_CFG[p.type];
      if (!cfg) return;
      if (!sMap[cfg.section]) sMap[cfg.section] = [];
      sMap[cfg.section].push({ type: p.type, cfg, pref: p });
    });
    return PREF_SECTION_ORDER.flatMap(sec =>
      sMap[sec] ? [{ section: sec, items: sMap[sec] }] : []
    );
  })();

  // ── Helpers ───────────────────────────────────────────────────────────────

  function dateGroup(iso: string | null | undefined): string {
    if (!iso) return 'Earlier';
    const d = new Date(iso);
    const now = new Date();
    const diff = Math.floor(
      (Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()) -
       Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())) / 86400000
    );
    if (diff === 0) return 'Today';
    if (diff === 1) return 'Yesterday';
    return 'Earlier';
  }

  function fmtRelative(iso: string | null | undefined): string {
    if (!iso) return '';
    const sec = Math.floor((Date.now() - new Date(iso).getTime()) / 1000);
    if (sec < 45)    return 'Just now';
    const min = Math.floor(sec / 60);
    if (min < 60)    return `${min}m ago`;
    const h = Math.floor(min / 60);
    if (h < 24)      return `${h}h ago`;
    const d = Math.floor(h / 24);
    if (d < 7)       return `${d}d ago`;
    return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
  }

  function deepLinkOf(n: UserNotificationRow): string {
    const raw = n.data && typeof n.data === 'object' ? (n.data as Record<string, unknown>).deep_link : null;
    return typeof raw === 'string' && raw.startsWith('/') ? raw : '';
  }

  // ── Data ──────────────────────────────────────────────────────────────────

  async function loadList(reset: boolean) {
    listLoading = true;
    listError = '';
    const page = reset ? 1 : currentPage;
    try {
      const res = await notificationService.list({ page, perPage: 50 });
      notifications = reset ? res.data : [...notifications, ...res.data];
      currentPage = res.meta.current_page;
      lastPage    = res.meta.last_page;
    } catch (e: any) {
      listError = e?.message ?? 'Could not load notifications.';
    } finally {
      listLoading = false;
    }
  }

  async function loadPrefs() {
    prefLoading = true;
    prefError = '';
    try {
      const res = await notificationService.getPreferences();
      prefs = (res.data ?? []).map(p => ({ ...p }));
    } catch (e: any) {
      prefError = e?.message ?? 'Could not load preferences.';
    } finally {
      prefLoading = false;
    }
  }

  onMount(() => {
    if (get(currentUser) === null) { listLoading = false; prefLoading = false; return; }
    void Promise.all([loadList(true), loadPrefs()]);
  });

  // ── Actions ───────────────────────────────────────────────────────────────

  function toggleSelect(id: string) {
    const next = new Set(selected);
    next.has(id) ? next.delete(id) : next.add(id);
    selected = next;
  }

  function toggleSelectAll() {
    selected = allSelected ? new Set() : new Set(filtered.map(n => n.id));
  }

  async function markRead(n: UserNotificationRow) {
    if (n.read_at) return;
    notifications = notifications.map(x => x.id === n.id ? { ...x, read_at: new Date().toISOString() } : x);
    try { await notificationService.markRead(n.id); } catch { /* soft fail */ }
  }

  function markUnread(n: UserNotificationRow) {
    notifications = notifications.map(x => x.id === n.id ? { ...x, read_at: null } : x);
  }

  async function handlePin(n: UserNotificationRow) {
    const wasPinned = !!n.pinned_at;
    notifications = notifications.map(x =>
      x.id === n.id ? { ...x, pinned_at: wasPinned ? null : new Date().toISOString() } : x
    );
    try {
      if (wasPinned) {
        await notificationService.unpin(n.id);
      } else {
        await notificationService.pin(n.id);
      }
    } catch {
      // revert on failure
      notifications = notifications.map(x =>
        x.id === n.id ? { ...x, pinned_at: n.pinned_at } : x
      );
    }
  }

  async function deleteOne(id: string) {
    notifications = notifications.filter(n => n.id !== id);
    const next = new Set(selected); next.delete(id); selected = next;
    try { await notificationService.delete(id); } catch { /* local-only fallback */ }
  }

  async function handleMarkAllRead() {
    if (markingAll) return;
    markingAll = true;
    try {
      await notificationService.markAllRead();
      notifications = notifications.map(x => ({ ...x, read_at: x.read_at ?? new Date().toISOString() }));
    } catch (e: any) {
      listError = e?.message ?? 'Could not mark all as read.';
    } finally {
      markingAll = false;
    }
  }

  function handleBulkMarkRead() {
    const ids = new Set(selected);
    notifications = notifications.map(n =>
      ids.has(n.id) ? { ...n, read_at: n.read_at ?? new Date().toISOString() } : n
    );
    [...ids].forEach(id => notificationService.markRead(id).catch(() => {}));
    selected = new Set();
  }

  function handleBulkDelete() {
    const ids = new Set(selected);
    notifications = notifications.filter(n => !ids.has(n.id));
    [...ids].forEach(id => notificationService.delete(id).catch(() => {}));
    selected = new Set();
  }

  async function handleRowClick(n: UserNotificationRow) {
    const link = deepLinkOf(n);
    await markRead(n);
    if (link) goto(link);
  }

  async function handlePrefToggle(type: string, field: 'in_app' | 'email', value: boolean) {
    prefs = prefs.map(p => p.type === type ? { ...p, [field]: value } : p);
    prefSaving = true;
    prefError = '';
    try {
      const res = await notificationService.updatePreferences(prefs);
      prefs = (res.data ?? []).map(p => ({ ...p }));
    } catch (e: any) {
      prefError = e?.message ?? 'Could not save preferences.';
    } finally {
      prefSaving = false;
    }
  }

  async function loadMore() {
    if (listLoading || currentPage >= lastPage) return;
    currentPage += 1;
    await loadList(false);
  }
</script>

<svelte:head>
  <title>Notifications | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" on:click={() => goto('/dashboard')} aria-label="Back to dashboard">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <div class="page-canvas notif-canvas">

      <!-- Page header -->
      <div class="notif-header">
        <div class="notif-header-left">
          <span class="kicker">Account</span>
          <div class="notif-title-row">
            <h1 class="notif-h1">Notifications</h1>
            {#if unreadCount > 0}
              <span class="notif-badge">{unreadCount > 99 ? '99+' : unreadCount}</span>
            {/if}
          </div>
        </div>
        <div class="tab-group">
          <button class="tab-pill" class:tab-pill--active={tab === 'inbox'} on:click={() => (tab = 'inbox')}>Inbox</button>
          <button class="tab-pill" class:tab-pill--active={tab === 'preferences'} on:click={() => (tab = 'preferences')}>Preferences</button>
        </div>
      </div>

      {#if !canView}
        <p class="muted-box">You do not have access to notifications.</p>
      {:else}
        <div class="notif-body">

          <!-- Sidebar -->
          <aside class="notif-sidebar">
            <div class="search-wrap">
              <svg class="search-ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#B0ADA8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d={I.search} />
              </svg>
              <input class="search-input" type="text" placeholder="Search…" bind:value={search} />
            </div>

            {#each SIDEBAR_FILTERS as f}
              {#if f === null}
                <div class="sidebar-sep"></div>
              {:else}
                {@const isActive = activeFilter === f.id}
                {@const cnt = filterCount(f)}
                <button
                  class="filter-btn"
                  class:filter-btn--on={isActive}
                  on:click={() => (activeFilter = f.id)}
                >
                  <span class="filter-ico-wrap" style:background={isActive ? f.bg : '#F8F7F4'}>
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none"
                      stroke={isActive ? f.color : '#B0ADA8'}
                      stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d={f.iconPath} />
                    </svg>
                  </span>
                  <span class="filter-label">{f.label}</span>
                  {#if cnt > 0}
                    <span
                      class="filter-count"
                      style:background={isActive ? f.color : '#F0EEE9'}
                      style:color={isActive ? 'white' : '#858481'}
                    >{cnt > 99 ? '99+' : cnt}</span>
                  {/if}
                </button>
              {/if}
            {/each}

            {#if unreadCount > 0}
              <button class="mark-all-btn" disabled={markingAll} on:click={handleMarkAllRead}>
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                  <path d={I.check} />
                </svg>
                {markingAll ? 'Marking…' : 'Mark all read'}
              </button>
            {/if}
          </aside>

          <!-- Main panel -->
          <div class="notif-panel">

            {#if tab === 'inbox'}
              {#if selected.size > 0}
                <div class="bulk-bar" in:fly={{ y: -8, duration: 150 }}>
                  <button class="checkbox" class:checkbox--on={allSelected} aria-label="Select all" on:click={toggleSelectAll}>
                    {#if allSelected}
                      <svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d={I.check} /></svg>
                    {/if}
                  </button>
                  <span class="bulk-count">{selected.size} selected</span>
                  <button class="action-btn" on:click={handleBulkMarkRead}>
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d={I.mailOpen} /></svg>
                    Mark read
                  </button>
                  <button class="action-btn action-btn--danger" on:click={handleBulkDelete}>
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d={I.trash} /></svg>
                    Delete
                  </button>
                  <div style:flex="1"></div>
                  <button class="bulk-close" aria-label="Clear selection" on:click={() => (selected = new Set())}>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.4)" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d={I.close} /></svg>
                  </button>
                </div>
              {/if}

              <div class="feed-card" class:feed-card--attached={selected.size > 0}>
                <div class="feed-header">
                  <button class="checkbox" class:checkbox--on={allSelected} aria-label="Select all" on:click={toggleSelectAll}>
                    {#if allSelected}
                      <svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d={I.check} /></svg>
                    {/if}
                  </button>
                  <span class="feed-count">
                    {#if listLoading && notifications.length === 0}Loading…
                    {:else}{filtered.length} notification{filtered.length !== 1 ? 's' : ''}{/if}
                  </span>
                </div>

                {#if listError}<p class="feed-err">{listError}</p>{/if}

                {#if !listLoading && filtered.length === 0 && !listError}
                  <div class="empty-state">
                    <div class="empty-ico">
                      <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#B0ADA8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d={I.bell} /></svg>
                    </div>
                    <p class="empty-title">All clear</p>
                    <p class="empty-sub">{search ? `No notifications match "${search}"` : 'No notifications in this category.'}</p>
                  </div>
                {/if}

                {#each grouped as { label, items }}
                  <div class="date-divider">
                    <span class="date-label">{label}</span>
                    <div class="date-line"></div>
                  </div>

                  {#each items as n (n.id)}
                    {@const cfg = typeCfg(n.type)}
                    {@const unread = !n.read_at}
                    {@const pinned = !!n.pinned_at}
                    {@const sel = selected.has(n.id)}
                    {@const link = deepLinkOf(n)}
                    <div
                      class="notif-row"
                      class:notif-row--unread={unread}
                      class:notif-row--selected={sel}
                      role="button"
                      tabindex="0"
                      on:click={() => handleRowClick(n)}
                      on:keydown={e => e.key === 'Enter' && handleRowClick(n)}
                    >
                      <button class="checkbox" class:checkbox--on={sel} aria-label="Select" on:click|stopPropagation={() => toggleSelect(n.id)}>
                        {#if sel}<svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d={I.check} /></svg>{/if}
                      </button>

                      <div class="unread-dot" class:unread-dot--on={unread}></div>

                      <div class="type-badge" style:background={cfg.bg}>
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke={cfg.color} stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                          <path d={cfg.icon} />
                        </svg>
                      </div>

                      <div class="notif-content">
                        <div class="notif-meta">
                          <span class="notif-type-label" style:color={cfg.color}>{cfg.label}</span>
                          {#if pinned}
                            <svg width="11" height="11" viewBox="0 0 24 24" fill="#F59E0B" stroke="#F59E0B" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d={I.pin} /></svg>
                          {/if}
                          <span class="notif-time">{fmtRelative(n.created_at)}</span>
                        </div>
                        <div class="notif-title-text" class:notif-title-text--bold={unread}>{n.title}</div>
                        {#if n.body}<p class="notif-body-text">{n.body}</p>{/if}
                        {#if link}
                          <button class="notif-action-link" on:click|stopPropagation={() => { void markRead(n); goto(link); }}>
                            View details
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d={I.arrowRight} /></svg>
                          </button>
                        {/if}
                      </div>

                      <div class="row-actions">
                        <button
                          class="row-action-btn"
                          title={unread ? 'Mark read' : 'Mark unread'}
                          on:click|stopPropagation={() => unread ? markRead(n) : markUnread(n)}
                        >
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#858481" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d={I.mailOpen} /></svg>
                        </button>
                        <button
                          class="row-action-btn"
                          class:row-action-btn--pinned={pinned}
                          title={pinned ? 'Unpin' : 'Pin'}
                          on:click|stopPropagation={() => handlePin(n)}
                        >
                          <svg width="14" height="14" viewBox="0 0 24 24"
                            fill={pinned ? '#F59E0B' : 'none'}
                            stroke={pinned ? '#F59E0B' : '#858481'}
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d={I.pin} />
                          </svg>
                        </button>
                        <button class="row-action-btn row-action-btn--danger" title="Delete" on:click|stopPropagation={() => deleteOne(n.id)}>
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#DC2626" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d={I.trash} /></svg>
                        </button>
                      </div>
                    </div>
                  {/each}
                {/each}

                {#if currentPage < lastPage}
                  <div class="load-more-wrap">
                    <button class="load-more-btn" disabled={listLoading} on:click={loadMore}>
                      {listLoading ? 'Loading…' : 'Load more'}
                    </button>
                  </div>
                {/if}
              </div>

            {:else}
              <!-- Preferences -->
              <div class="feed-card pref-card">
                <div class="pref-card-header">
                  <span class="kicker">Notification preferences</span>
                  <p class="pref-card-sub">Choose which events notify you in-app; turn on email per row if you want a copy in your inbox. Changes apply immediately.</p>
                </div>

                {#if prefError}<p class="feed-err" style:padding="0 24px 12px">{prefError}</p>{/if}

                {#if prefLoading}
                  <p class="pref-loading">Loading preferences…</p>
                {:else if prefSections.length === 0}
                  <p class="pref-loading">No preferences available.</p>
                {:else}
                  {#each prefSections as { section, items }}
                    <div class="pref-section">
                      <div class="pref-section-head">
                        <span class="pref-section-label">{section}</span>
                        <div class="pref-section-line"></div>
                      </div>
                      <div class="pref-group">
                        {#each items as { type, cfg, pref }, i}
                          {@const tcfg = typeCfg(type)}
                          <div class="pref-row" class:pref-row--last={i === items.length - 1}>
                            <div class="pref-row-left">
                              <div class="pref-type-ico" style:background={tcfg.bg}>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke={tcfg.color} stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                  <path d={tcfg.icon} />
                                </svg>
                              </div>
                              <div>
                                <div class="pref-label">{cfg.label}</div>
                                <div class="pref-desc">{cfg.desc}</div>
                              </div>
                            </div>
                            <div class="pref-toggles">
                              <div class="toggle-group">
                                <span class="toggle-label">In-app</span>
                                <button class="toggle" class:toggle--on={pref.in_app} role="switch" aria-checked={pref.in_app} disabled={prefSaving} on:click={() => handlePrefToggle(type, 'in_app', !pref.in_app)}>
                                  <span class="toggle-knob"></span>
                                </button>
                              </div>
                              <div class="toggle-group">
                                <span class="toggle-label">Email</span>
                                <button class="toggle" class:toggle--on={pref.email} role="switch" aria-checked={pref.email} disabled={prefSaving} on:click={() => handlePrefToggle(type, 'email', !pref.email)}>
                                  <span class="toggle-knob"></span>
                                </button>
                              </div>
                            </div>
                          </div>
                        {/each}
                      </div>
                    </div>
                  {/each}
                {/if}
              </div>
            {/if}

          </div>
        </div>
      {/if}
    </div>
  </div>
</div>

<style>
  .notif-canvas { max-width: 1160px !important; }

  .notif-header {
    display: flex; align-items: flex-end; justify-content: space-between;
    flex-wrap: wrap; gap: 14px; margin-bottom: 20px; padding-top: 4px;
  }
  .notif-header-left { display: flex; flex-direction: column; gap: 2px; }
  .notif-title-row { display: flex; align-items: center; gap: 10px; }
  .notif-h1 { margin: 0; font-size: clamp(1.5rem, 1.2rem + 1.2vw, 2rem); font-weight: 900; letter-spacing: -0.03em; color: var(--color-text-ink); }
  .notif-badge { background: #E34234; color: white; border-radius: 999px; font-size: 11px; font-weight: 900; min-width: 22px; height: 22px; display: flex; align-items: center; justify-content: center; padding: 0 6px; box-shadow: 0 2px 8px rgba(227,66,52,0.4); }

  .tab-group { display: flex; gap: 4px; background: var(--color-field-mist); border-radius: 999px; padding: 4px; }
  .tab-pill { padding: 8px 18px; border: none; border-radius: 999px; font-family: inherit; font-size: 13px; font-weight: 800; cursor: pointer; transition: background 0.15s, color 0.15s, box-shadow 0.15s; background: transparent; color: var(--color-text-pebble); }
  .tab-pill:hover:not(.tab-pill--active) { background: var(--color-stroke-sand); color: var(--color-text-ink); }
  .tab-pill--active { background: var(--color-text-ink); color: white; box-shadow: 0 4px 12px rgba(26,26,26,0.15); }

  .notif-body { display: flex; gap: 20px; align-items: flex-start; }

  /* ── Sidebar ── */
  .notif-sidebar { width: 216px; flex-shrink: 0; background: white; border-radius: 20px; border: 1px solid var(--color-stroke-sand); box-shadow: var(--shadow-organic); padding: 10px; position: sticky; top: 20px; }
  .search-wrap { position: relative; margin-bottom: 8px; }
  .search-ico { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); pointer-events: none; }
  .search-input { width: 100%; background: var(--color-field-mist); border: 2px solid transparent; border-radius: 10px; padding: 8px 10px 8px 32px; font-family: inherit; font-size: 13px; font-weight: 600; color: var(--color-text-ink); outline: none; transition: border-color 0.15s, background 0.15s; }
  .search-input:focus { border-color: #E34234; background: white; }
  .search-input::placeholder { color: var(--color-text-pebble); }
  .sidebar-sep { height: 1px; background: #F0EEE9; margin: 6px 0; }
  .filter-btn { display: flex; align-items: center; gap: 8px; width: 100%; padding: 8px 10px; border: none; border-radius: 10px; background: transparent; font-family: inherit; font-size: 13px; font-weight: 700; color: var(--color-text-pebble); cursor: pointer; transition: background 0.13s, color 0.13s; text-align: left; }
  .filter-btn:hover { background: var(--color-field-mist); color: var(--color-text-ink); }
  .filter-btn--on { background: #fef4f2; color: #E34234; }
  .filter-btn--on:hover { background: #fee9e6; }
  .filter-ico-wrap { width: 22px; height: 22px; border-radius: 7px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: background 0.13s; }
  .filter-label { flex: 1; line-height: 1.3; }
  .filter-count { border-radius: 999px; font-size: 10px; font-weight: 900; min-width: 18px; height: 18px; display: flex; align-items: center; justify-content: center; padding: 0 5px; flex-shrink: 0; transition: background 0.15s, color 0.15s; }
  .mark-all-btn { margin-top: 10px; width: 100%; display: flex; align-items: center; justify-content: center; gap: 6px; padding: 8px 12px; border: 1px dashed var(--color-stroke-sand); border-radius: 10px; background: transparent; font-family: inherit; font-size: 11px; font-weight: 800; color: var(--color-text-pebble); cursor: pointer; transition: border-color 0.13s, color 0.13s; }
  .mark-all-btn:hover:not(:disabled) { border-color: #E34234; color: #E34234; }
  .mark-all-btn:disabled { opacity: 0.5; cursor: not-allowed; }

  /* ── Panel ── */
  .notif-panel { flex: 1; min-width: 0; }

  /* ── Bulk bar ── */
  .bulk-bar { display: flex; align-items: center; gap: 8px; padding: 10px 16px; background: var(--color-nav-slate); border-radius: 16px 16px 0 0; border-bottom: 1px solid rgba(255,255,255,0.08); }
  .bulk-count { font-size: 12px; font-weight: 800; color: rgba(255,255,255,0.7); margin-right: 4px; }
  .action-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 8px; border: 1px solid rgba(255,255,255,0.15); background: rgba(255,255,255,0.08); font-family: inherit; font-size: 11px; font-weight: 800; color: rgba(255,255,255,0.8); cursor: pointer; transition: background 0.13s, border-color 0.13s; text-transform: uppercase; letter-spacing: 0.02em; }
  .action-btn:hover { background: rgba(255,255,255,0.14); border-color: rgba(255,255,255,0.25); }
  .action-btn--danger:hover { background: rgba(220,38,38,0.2); border-color: rgba(220,38,38,0.4); color: #fca5a5; }
  .bulk-close { background: none; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 4px; }

  /* ── Feed card ── */
  .feed-card { background: white; border-radius: 20px; border: 1px solid var(--color-stroke-sand); box-shadow: var(--shadow-organic); overflow: hidden; }
  .feed-card--attached { border-radius: 0 0 20px 20px; }
  .feed-header { display: flex; align-items: center; gap: 12px; padding: 13px 18px; border-bottom: 1px solid var(--color-stroke-sand); }
  .feed-count { font-size: 12px; font-weight: 800; color: var(--color-text-pebble); }
  .feed-err { margin: 0; padding: 12px 18px; font-size: 13px; font-weight: 700; color: var(--color-error-fg); }

  /* ── Empty state ── */
  .empty-state { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 56px 24px; gap: 10px; }
  .empty-ico { width: 52px; height: 52px; border-radius: 16px; background: #F8F7F4; display: flex; align-items: center; justify-content: center; }
  .empty-title { margin: 0; font-size: 15px; font-weight: 800; color: var(--color-text-ink); }
  .empty-sub { margin: 0; font-size: 13px; font-weight: 600; color: var(--color-text-pebble); text-align: center; max-width: 260px; line-height: 1.5; }

  /* ── Date divider ── */
  .date-divider { display: flex; align-items: center; gap: 10px; padding: 10px 18px 6px; }
  .date-label { font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.12em; color: #B0ADA8; flex-shrink: 0; }
  .date-line { flex: 1; height: 1px; background: #EEEBE5; }

  /* ── Notification row ── */
  .notif-row { display: flex; align-items: flex-start; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--color-stroke-sand); cursor: pointer; transition: background 0.13s; position: relative; }
  .notif-row:last-child { border-bottom: none; }
  .notif-row:hover { background: #F8F7F4; }
  .notif-row--unread { background: #FDFCFB; }
  .notif-row--unread:hover { background: #F8F7F4; }
  .notif-row--selected { background: #fef4f2; }
  .notif-row--selected:hover { background: #fee9e6; }
  .row-actions { display: none; }
  .notif-row:hover .row-actions { display: flex; gap: 4px; flex-shrink: 0; align-items: flex-start; padding-top: 2px; }

  /* ── Checkbox ── */
  .checkbox { width: 16px; height: 16px; border-radius: 5px; border: 2px solid var(--color-stroke-sand); background: white; cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: border-color 0.13s, background 0.13s; padding: 0; margin-top: 2px; }
  .checkbox--on { border-color: #E34234; background: #E34234; }

  /* ── Unread dot ── */
  .unread-dot { width: 7px; height: 7px; border-radius: 50%; flex-shrink: 0; margin-top: 6px; }
  .unread-dot--on { background: #E34234; animation: pulse-dot 2s ease infinite; }
  @keyframes pulse-dot { 0%, 100% { opacity: 1; } 50% { opacity: 0.4; } }

  /* ── Type badge ── */
  .type-badge { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }

  /* ── Content ── */
  .notif-content { flex: 1; min-width: 0; }
  .notif-meta { display: flex; align-items: center; gap: 6px; margin-bottom: 3px; }
  .notif-type-label { font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.08em; }
  .notif-time { font-size: 11px; font-weight: 600; color: #B0ADA8; margin-left: auto; flex-shrink: 0; }
  .notif-title-text { font-size: 13px; font-weight: 600; color: #555350; margin-bottom: 3px; line-height: 1.35; }
  .notif-title-text--bold { font-weight: 800; color: var(--color-text-ink); }
  .notif-body-text { margin: 0; font-size: 12px; font-weight: 500; color: var(--color-text-pebble); line-height: 1.5; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
  .notif-action-link { margin-top: 7px; display: inline-flex; align-items: center; gap: 5px; background: none; border: none; padding: 0; font-family: inherit; font-size: 12px; font-weight: 800; color: #E34234; cursor: pointer; transition: opacity 0.13s; }
  .notif-action-link:hover { opacity: 0.8; }

  /* ── Row actions ── */
  .row-action-btn { width: 30px; height: 30px; border-radius: 8px; border: 1px solid var(--color-stroke-sand); background: white; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: background 0.13s, border-color 0.13s; padding: 0; }
  .row-action-btn:hover { background: var(--color-field-mist); }
  .row-action-btn--danger:hover { background: #FEF2F2; border-color: #FCA5A5; }
  .row-action-btn--pinned { background: #FFFBEB; border-color: #FDE68A; }

  /* ── Load more ── */
  .load-more-wrap { display: flex; justify-content: center; padding: 14px; }
  .load-more-btn { font-family: inherit; font-size: 12px; font-weight: 800; padding: 9px 20px; border-radius: 12px; border: 1px solid var(--color-stroke-sand); background: white; cursor: pointer; color: var(--color-text-ink); transition: border-color 0.13s; }
  .load-more-btn:hover:not(:disabled) { border-color: #E34234; }
  .load-more-btn:disabled { opacity: 0.55; cursor: not-allowed; }

  /* ── Preferences ── */
  .pref-card { overflow: visible; }
  .pref-card-header { padding: 20px 24px 14px; border-bottom: 1px solid var(--color-stroke-sand); }
  .pref-card-sub { margin: 6px 0 0; font-size: 13px; font-weight: 600; color: var(--color-text-pebble); line-height: 1.5; }
  .pref-loading { margin: 0; padding: 24px; font-size: 13px; font-weight: 600; color: var(--color-text-pebble); }
  .pref-section { margin-bottom: 8px; }
  .pref-section-head { display: flex; align-items: center; gap: 10px; padding: 10px 24px 6px; }
  .pref-section-label { font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.12em; color: #B0ADA8; flex-shrink: 0; }
  .pref-section-line { flex: 1; height: 1px; background: #EEEBE5; }
  .pref-group { background: white; margin: 0 16px; border-radius: 16px; border: 1px solid var(--color-stroke-sand); overflow: hidden; }
  .pref-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 14px 18px; border-bottom: 1px solid #F0EEE9; }
  .pref-row--last { border-bottom: none; }
  .pref-row-left { display: flex; align-items: center; gap: 12px; flex: 1; min-width: 0; }
  .pref-type-ico { width: 30px; height: 30px; border-radius: 9px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
  .pref-label { font-size: 13px; font-weight: 800; color: var(--color-text-ink); margin-bottom: 2px; }
  .pref-desc { font-size: 11px; font-weight: 600; color: var(--color-text-pebble); line-height: 1.4; }
  .pref-toggles { display: flex; align-items: center; gap: 20px; flex-shrink: 0; }
  .toggle-group { display: flex; flex-direction: column; align-items: center; gap: 4px; }
  .toggle-label { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); }
  .toggle { width: 40px; height: 22px; border-radius: 999px; border: none; background: var(--color-stroke-sand); cursor: pointer; position: relative; transition: background 0.2s; padding: 0; }
  .toggle--on { background: #E34234; }
  .toggle:disabled { opacity: 0.5; cursor: not-allowed; }
  .toggle-knob { position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; background: white; border-radius: 50%; box-shadow: 0 1px 4px rgba(0,0,0,0.2); transition: left 0.2s cubic-bezier(0.34, 1.2, 0.64, 1); }
  .toggle--on .toggle-knob { left: 21px; }

  .muted-box { padding: 16px 18px; border-radius: var(--radius-bento-md); background: var(--color-field-mist); border: 1px solid var(--color-stroke-sand); font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble); margin: 0; }

  @media (max-width: 768px) {
    .notif-body { flex-direction: column; }
    .notif-sidebar { width: 100%; position: static; }
    .pref-toggles { gap: 12px; }
  }
</style>
