<script lang="ts">
  import { onMount, onDestroy, tick } from 'svelte';
  import { fade, fly } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { inventoryService } from '$lib/services/inventory.service';
  import { stocktakeService, type DraftLinePayload } from '$lib/services/stocktake.service';
  import { tenantSettingsService } from '$lib/services/tenantSettings.service';
  import { activeBranch } from '$lib/stores/branch.store';
  import { currentUser, userCan } from '$lib/stores/auth.store';
  import { resolveBranchCurrency } from '$lib/utils/format';
import { moneyDisplay } from '$lib/stores/money-display.store';
  import type { InventoryItem, StocktakeSession, StocktakeLine } from '$lib/types';

  /* ── Auth & branch ── */
  let branchId: string | undefined;
  let userRole: string | undefined;
  const unsub = activeBranch.subscribe((b) => { branchId = b?.id; });
  const unsubUser = currentUser.subscribe((u) => { userRole = u?.role; });

  /** Tenant stocktake defaults (blind/guided): owner + manager only. */
  $: canManageStocktakeSettings = userRole === 'owner' || userRole === 'manager';
  $: canCount = userCan('inventory.adjust');
  $: canApprove = userCan('inventory.manage');

  $: branchCurrency = resolveBranchCurrency($activeBranch);

  /* ── Tab state ── */
  type Tab = 'count' | 'queue' | 'settings';
  let activeTab: Tab = 'count';

  /* ══════════════════════════════════════════════
     SETTINGS TAB
  ══════════════════════════════════════════════ */
  let defaultMode: 'blind' | 'guided' = 'guided';
  let settingsSaving = false;
  let settingsLoaded = false;

  async function loadSettings() {
    try {
      const res = await tenantSettingsService.getAll();
      const val = res.data?.stocktake_default_mode;
      if (val === 'blind' || val === 'guided') {
        defaultMode = val;
      }
    } catch { /* silently ignore */ }
    settingsLoaded = true;
  }

  async function saveDefaultMode(mode: 'blind' | 'guided') {
    defaultMode = mode;
    settingsSaving = true;
    try {
      await tenantSettingsService.update({ stocktake_default_mode: mode });
    } catch (e: any) {
      alert(e.message ?? 'Failed to save setting.');
    } finally {
      settingsSaving = false;
    }
  }

  /* ══════════════════════════════════════════════
     COUNTING TAB
  ══════════════════════════════════════════════ */

  // Step: 'setup' → 'counting' → 'submitted'
  type CountStep = 'setup' | 'counting' | 'submitted';
  let countStep: CountStep = 'setup';

  // Setup form
  let allItems: InventoryItem[] = [];
  let allLocations: string[] = [];
  let selectedLocation = '';
  let customLocation = '';
  let groupIdInput = '';
  let loadingItems = true;

  // Active session
  let session: StocktakeSession | null = null;
  let sessionItems: InventoryItem[] = []; // items for the selected location
  let counts: Record<string, number> = {}; // key: `${itemId}|${lotId||''}` → counted qty
  let savingDraft = false;
  let submitting = false;
  let saveTimer: ReturnType<typeof setTimeout> | null = null;

  // QR scan modal
  let showQrModal = false;
  let qrScanning = false;
  let qrError = '';
  let qrHighlight = ''; // item/lot key that was just scanned
  let qrReader: { stop: () => Promise<void>; clear?: () => void } | null = null;

  // Submitted session (for display after submit)
  let submittedSession: StocktakeSession | null = null;

  /* ══════════════════════════════════════════════
     APPROVAL QUEUE TAB
  ══════════════════════════════════════════════ */
  type QueueSubTab = 'pending' | 'history';
  let queueSubTab: QueueSubTab = 'pending';
  let pendingSessions: StocktakeSession[] = [];
  let queueLoading = false;
  let approving: Record<string, boolean> = {};
  let rejecting: Record<string, boolean> = {};
  let historySessions: StocktakeSession[] = [];
  let historyLoading = false;

  /* ══════════════════════════════════════════════
     MOUNT
  ══════════════════════════════════════════════ */
  onMount(async () => {
    await loadItems();
    if (canApprove) loadQueue();
    resumeLocalDraft();
  });

  $: if (canManageStocktakeSettings && !settingsLoaded && userRole) {
    void loadSettings();
  }

  onDestroy(() => { unsub(); unsubUser(); });

  async function loadItems() {
    loadingItems = true;
    try {
      const res = await inventoryService.getAll(branchId, 'all', undefined, 1, 500);
      allItems = res.data ?? [];
      const locationSet = new Set<string>();
      for (const item of allItems) {
        const loc = item.catalog_item?.storage_location;
        if (loc) locationSet.add(loc);
      }
      allLocations = [...locationSet].sort();
    } catch (e: any) {
      console.error(e);
    } finally {
      loadingItems = false;
    }
  }

  function resumeLocalDraft() {
    try {
      const raw = localStorage.getItem('stocktake_draft');
      if (!raw) return;
      const draft = JSON.parse(raw) as { branchId: string; sessionId: string; location: string; counts: Record<string, number> };
      if (draft.branchId !== branchId || !draft.sessionId) return;
      // Resume silently — show a "resume" banner
      pendingResumeDraft = draft;
    } catch { /* ignore */ }
  }

  let pendingResumeDraft: { branchId: string; sessionId: string; location: string; counts: Record<string, number> } | null = null;

  async function acceptResumeDraft() {
    if (!pendingResumeDraft) return;
    const draft = pendingResumeDraft;
    pendingResumeDraft = null;
    try {
      const res = await stocktakeService.show(draft.sessionId);
      session = res.data;
      if (session.status !== 'draft') { clearLocalDraft(); return; }
      selectedLocation = draft.location;
      counts = draft.counts ?? {};
      filterItemsByLocation();
      countStep = 'counting';
    } catch { clearLocalDraft(); }
  }

  function discardResumeDraft() {
    pendingResumeDraft = null;
    clearLocalDraft();
  }

  function clearLocalDraft() {
    localStorage.removeItem('stocktake_draft');
  }

  function persistLocalDraft() {
    if (!session || !branchId) return;
    localStorage.setItem('stocktake_draft', JSON.stringify({
      branchId,
      sessionId: session.id,
      location: selectedLocation,
      counts,
    }));
  }

  /* ── Location selection ── */
  function filterItemsByLocation() {
    const loc = selectedLocation === '__other__' ? customLocation.trim() : selectedLocation;
    if (!loc) {
      sessionItems = allItems;
      return;
    }
    sessionItems = allItems.filter((item) => {
      const itemLoc = item.catalog_item?.storage_location ?? '';
      return itemLoc.toLowerCase() === loc.toLowerCase();
    });
  }

  $: if (selectedLocation) filterItemsByLocation();

  /* ── Start a new session ── */
  async function startCounting() {
    if (!branchId) { alert('Select a branch first.'); return; }
    const loc = selectedLocation === '__other__'
      ? customLocation.trim()
      : selectedLocation;
    if (!loc) { alert('Please select a storage location.'); return; }

    filterItemsByLocation();
    if (sessionItems.length === 0) {
      alert('No items found for this location. Check item catalog_item storage_location assignments.');
      return;
    }

    try {
      const res = await stocktakeService.create({
        branch_id: branchId,
        location_key: loc,
        title: `Stocktake – ${loc}`,
        group_id: groupIdInput.trim() || null,
      });
      session = res.data;
      counts = {};
      // Pre-populate with 0 so user can see all items
      for (const item of sessionItems) {
        const key = `${item.id}|`;
        counts[key] = 0;
      }
      countStep = 'counting';
      persistLocalDraft();
    } catch (e: any) {
      alert(e.message ?? 'Failed to start session.');
    }
  }

  /* ── Count key helpers ── */
  function itemKey(itemId: string, lotId?: string | null) {
    return `${itemId}|${lotId ?? ''}`;
  }

  function parseKey(key: string): { itemId: string; lotId: string | null } {
    const [itemId, lotPart] = key.split('|');
    return { itemId, lotId: lotPart || null };
  }

  /* ── Auto-save draft (debounced) ── */
  function scheduleAutoSave() {
    if (saveTimer) clearTimeout(saveTimer);
    saveTimer = setTimeout(() => { void saveDraft(); }, 800);
    persistLocalDraft();
  }

  async function saveDraft() {
    if (!session || savingDraft) return;
    savingDraft = true;
    try {
      const lines = buildDraftLines();
      if (lines.length === 0) { savingDraft = false; return; }
      await stocktakeService.saveDraft(session.id, lines);
    } catch { /* silently fail auto-save */ }
    savingDraft = false;
  }

  function buildDraftLines(): DraftLinePayload[] {
    return Object.entries(counts)
      .filter(([, v]) => v > 0)
      .map(([key, counted]) => {
        const { itemId, lotId } = parseKey(key);
        return { inventory_item_id: itemId, inventory_lot_id: lotId, counted };
      });
  }

  /* ── Stepper ── */
  function increment(key: string) {
    counts[key] = (counts[key] ?? 0) + 1;
    counts = counts;
    scheduleAutoSave();
  }

  function decrement(key: string) {
    counts[key] = Math.max(0, (counts[key] ?? 0) - 1);
    counts = counts;
    scheduleAutoSave();
  }

  function onInputChange(key: string, val: string) {
    const n = parseFloat(val);
    counts[key] = isNaN(n) || n < 0 ? 0 : n;
    scheduleAutoSave();
  }

  function rowId(key: string) {
    return 'row-' + key.replace(/[^a-zA-Z0-9]/g, '_');
  }

  /* ── QR Scan ── */
  async function openQrModal() {
    qrError = '';
    showQrModal = true;
    qrScanning = false;
    await tick();
    startQrCamera();
  }

  async function startQrCamera() {
    qrScanning = true;
    try {
      const { Html5Qrcode } = await import('html5-qrcode');
      const reader = new Html5Qrcode('stocktake-qr-reader');
      qrReader = reader;
      await reader.start(
        { facingMode: 'environment' },
        { fps: 8, qrbox: { width: 240, height: 240 } },
        (decoded: string) => {
          void stopQrCamera();
          handleQrResult(decoded);
        },
        () => {},
      );
    } catch {
      qrScanning = false;
      qrError = 'Camera unavailable. Allow camera access and try again.';
    }
  }

  async function stopQrCamera() {
    if (qrReader) {
      try { await qrReader.stop(); qrReader.clear?.(); } catch { /* ignore */ }
      qrReader = null;
    }
    qrScanning = false;
  }

  function closeQrModal() {
    void stopQrCamera();
    showQrModal = false;
  }

  function handleQrResult(raw: string) {
    try {
      const payload = JSON.parse(raw) as { id?: string; inv?: string; lot?: string; batch?: string };
      const lotId = payload.lot ?? null;
      const itemId = payload.inv ?? payload.id ?? null;
      if (!itemId) { qrError = 'QR code does not contain a valid inventory item.'; showQrModal = true; return; }

      // Find the item in sessionItems
      const item = sessionItems.find((i) => i.id === itemId || i.catalog_item_id === itemId);
      if (!item) { qrError = 'Scanned item is not in this location\'s count list.'; showQrModal = true; return; }

      const key = itemKey(item.id, lotId);
      if (!(key in counts)) counts[key] = 0;
      counts = counts;

      // Highlight and scroll to row
      qrHighlight = key;
      setTimeout(() => { qrHighlight = ''; }, 2500);
      tick().then(() => {
        const el = document.getElementById(rowId(key));
        el?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      });

      showQrModal = false;
    } catch {
      qrError = 'Could not read QR code. Try again.';
      showQrModal = true;
    }
  }

  /* ── Submit ── */
  async function finishCounting() {
    if (!session) return;
    const lines = buildDraftLines();
    if (lines.length === 0) { alert('Count at least one item before finishing.'); return; }

    submitting = true;
    try {
      // Save final draft first
      await stocktakeService.saveDraft(session.id, lines);
      const res = await stocktakeService.submit(session.id);
      submittedSession = res.data;
      clearLocalDraft();
      countStep = 'submitted';
      // Refresh queue
      if (canApprove) loadQueue();
    } catch (e: any) {
      alert(e.message ?? 'Submission failed.');
    } finally {
      submitting = false;
    }
  }

  function resetCount() {
    session = null;
    submittedSession = null;
    counts = {};
    selectedLocation = '';
    customLocation = '';
    groupIdInput = '';
    countStep = 'setup';
    clearLocalDraft();
  }

  $: countedKeys = Object.entries(counts).filter(([, v]) => v > 0).length;
  $: totalKeys = Object.keys(counts).length;

  /* ══════════════════════════════════════════════
     APPROVAL QUEUE
  ══════════════════════════════════════════════ */
  async function loadQueue() {
    if (!branchId) return;
    queueLoading = true;
    try {
      const res = await stocktakeService.pending(branchId);
      pendingSessions = res.data ?? [];
    } catch (e: any) {
      console.error(e);
    } finally {
      queueLoading = false;
    }
  }

  async function loadHistory() {
    if (!branchId) return;
    historyLoading = true;
    try {
      const res = await stocktakeService.list(branchId, 'approved');
      historySessions = res.data ?? [];
    } catch (e: any) {
      console.error(e);
    } finally {
      historyLoading = false;
    }
  }

  function groupBy(sessions: StocktakeSession[]) {
    const grouped = new Map<string, StocktakeSession[]>();
    for (const s of sessions) {
      const key = s.group_id ?? s.id;
      if (!grouped.has(key)) grouped.set(key, []);
      grouped.get(key)!.push(s);
    }
    return [...grouped.entries()];
  }

  $: groupedSessions = groupBy(pendingSessions);
  $: groupedHistory = groupBy(historySessions);

  async function approveSession(id: string) {
    approving = { ...approving, [id]: true };
    try {
      await stocktakeService.approve(id);
      pendingSessions = pendingSessions.filter((s) => s.id !== id);
      await loadHistory();
      queueSubTab = 'history';
    } catch (e: any) {
      alert(e.message ?? 'Approval failed.');
    } finally {
      approving = { ...approving, [id]: false };
    }
  }

  async function rejectSession(id: string) {
    if (!confirm('Reject this stocktake session? This cannot be undone.')) return;
    rejecting = { ...rejecting, [id]: true };
    try {
      await stocktakeService.reject(id);
      pendingSessions = pendingSessions.filter((s) => s.id !== id);
    } catch (e: any) {
      alert(e.message ?? 'Rejection failed.');
    } finally {
      rejecting = { ...rejecting, [id]: false };
    }
  }

  function getHighVarianceCount(session: StocktakeSession): number {
    return session.lines?.filter((l) => l.high_variance).length ?? 0;
  }

  /** Matches backend InventoryItem::display_name; tolerates missing nested relations. */
  function itemDisplayName(item: InventoryItem | null | undefined): string {
    if (!item) return '—';
    const d = item.display_name?.trim();
    if (d) return d;
    const n = item.catalog_item?.name?.trim() || item.menu_item?.name?.trim();
    return n || '—';
  }

  /** Laravel decimals often serialize as strings in JSON. */
  function numQty(v: string | number | null | undefined): number {
    if (v === null || v === undefined || v === '') return NaN;
    const n = typeof v === 'number' ? v : Number(v);
    return Number.isFinite(n) ? n : NaN;
  }

  function fmtQty(v: string | number | null | undefined, empty = '—'): string {
    const n = numQty(v);
    return Number.isNaN(n) ? empty : n.toFixed(2);
  }

  /* ── tab / sub-tab switch ── */
  function switchTab(t: Tab) {
    activeTab = t;
    if (t === 'queue' && canApprove) {
      loadQueue();
      if (queueSubTab === 'history') loadHistory();
    }
    if (t === 'settings' && canManageStocktakeSettings && !settingsLoaded) loadSettings();
  }

  function switchQueueSubTab(t: QueueSubTab) {
    queueSubTab = t;
    if (t === 'history' && historySessions.length === 0) loadHistory();
  }
</script>

<svelte:head>
  <title>Stock Count | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button class="nav-back" aria-label="Back to inventory" on:click={() => goto('/inventory')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <!-- Hero -->
    <section class="hero bento-item" in:fly={{ y: 20, duration: 500 }}>
      <div class="hero-left">
        <span class="kicker">Inventory</span>
        <h1 class="hero-title">Stock Count</h1>
        <p class="hero-sub">Count items by storage location. Counts go to an approval queue — stock is only updated after manager review.</p>
      </div>
      {#if countStep === 'counting'}
        <div class="hero-stats">
          <div class="stat-block">
            <span class="stat-num">{sessionItems.length}</span>
            <span class="stat-lbl">Items</span>
          </div>
          <div class="stat-sep"></div>
          <div class="stat-block">
            <span class="stat-num">{countedKeys}</span>
            <span class="stat-lbl">Counted</span>
          </div>
          {#if session?.mode === 'guided'}
          <div class="stat-sep"></div>
          <div class="stat-block">
            <span class="stat-num">{totalKeys > 0 ? Math.round(countedKeys / totalKeys * 100) : 0}%</span>
            <span class="stat-lbl">Progress</span>
          </div>
          {/if}
        </div>
      {/if}
    </section>

    <!-- Resume banner -->
    {#if pendingResumeDraft}
      <div class="resume-banner bento-item" in:fly={{ y: -8, duration: 300 }}>
        <div class="resume-text">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
          <span>You have an unfinished count for <strong>{pendingResumeDraft.location}</strong>. Resume?</span>
        </div>
        <div class="resume-actions">
          <button class="btn-sm btn-primary" on:click={acceptResumeDraft}>Resume</button>
          <button class="btn-sm btn-outline" on:click={discardResumeDraft}>Discard</button>
        </div>
      </div>
    {/if}

    <!-- Tab nav -->
    <div class="tab-nav" in:fade={{ duration: 200 }}>
      {#if canCount}
        <button class="tab-btn" class:active={activeTab === 'count'} on:click={() => switchTab('count')}>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>
          Counting
        </button>
      {/if}
      {#if canApprove}
        <button class="tab-btn" class:active={activeTab === 'queue'} on:click={() => switchTab('queue')}>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M16 4h2a2 2 0 012 2v14a2 2 0 01-2 2H6a2 2 0 01-2-2V6a2 2 0 012-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/></svg>
          Approval Queue
          {#if pendingSessions.length > 0}
            <span class="badge">{pendingSessions.length}</span>
          {/if}
        </button>
      {/if}
      {#if canManageStocktakeSettings}
        <button class="tab-btn" class:active={activeTab === 'settings'} on:click={() => switchTab('settings')}>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93a10 10 0 010 14.14M4.93 4.93a10 10 0 000 14.14"/></svg>
          Settings
        </button>
      {/if}
    </div>

    <!-- ══ COUNTING TAB ══ -->
    {#if activeTab === 'count'}

      {#if countStep === 'setup'}
        <div class="setup-card bento-item" in:fly={{ y: 15, duration: 350 }}>
          <h2 class="section-title">Start a Count</h2>

          <div class="form-field">
            <label class="field-label" for="location-select">Storage Location</label>
            <select id="location-select" class="form-select" bind:value={selectedLocation}>
              <option value="">— Select location —</option>
              {#each allLocations as loc}
                <option value={loc}>{loc}</option>
              {/each}
              <option value="__other__">Other (type below)</option>
            </select>
            {#if selectedLocation === '__other__'}
              <input
                type="text"
                class="form-input mt-sm"
                placeholder="Enter location name"
                bind:value={customLocation}
              />
            {/if}
          </div>

          <div class="form-field">
            <label class="field-label" for="group-input">Group Run ID <span class="optional">(optional)</span></label>
            <input
              id="group-input"
              type="text"
              class="form-input"
              placeholder="Paste a group ID to link with other staff counts"
              bind:value={groupIdInput}
            />
          </div>

          {#if selectedLocation && sessionItems.length > 0}
            <p class="items-preview">
              <strong>{sessionItems.length}</strong> items found in this location.
            </p>
          {:else if selectedLocation && !loadingItems && sessionItems.length === 0}
            <p class="items-preview warn">No items found for this location.</p>
          {/if}

          <button
            class="btn-primary btn--xl mt-lg"
            on:click={startCounting}
            disabled={loadingItems || (!selectedLocation) || (selectedLocation === '__other__' && !customLocation.trim())}
          >
            Start Counting
          </button>
        </div>

      {:else if countStep === 'counting' && session}
        <!-- Counting workspace -->
        <div class="count-toolbar" in:fade={{ duration: 200 }}>
          <div class="toolbar-left">
            <span class="location-badge">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
              {session.location_key ?? 'All items'}
            </span>
            {#if session.mode === 'blind'}
              <span class="mode-badge blind">Blind</span>
            {:else}
              <span class="mode-badge guided">Guided</span>
            {/if}
            {#if savingDraft}
              <span class="save-indicator">Saving…</span>
            {:else}
              <span class="save-indicator saved">Saved</span>
            {/if}
          </div>
          <button class="btn-scan" on:click={openQrModal}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h.01M18 14h3M14 18v3M18 18h3v3M18 18v3"/></svg>
            Scan QR
          </button>
        </div>

        <div class="items-list" in:fade={{ duration: 200 }}>
          {#each sessionItems as item (item.id)}
            {@const key = itemKey(item.id, null)}
            {@const isHighlighted = qrHighlight === key}
            {@const isCatalog = !!item.catalog_item_id}
            {@const systemQty = Number(item.quantity)}
            {@const counted = counts[key] ?? 0}
            {@const variance = counted - systemQty}

            <div
              id={rowId(key)}
              class="item-row bento-item"
              class:highlighted={isHighlighted}
              in:fly={{ y: 10, duration: 250 }}
            >
              <div class="item-row-header">
                <div class="item-info">
                  <div class="item-name-row">
                    <span class="item-name">
                      {itemDisplayName(item)}
                    </span>
                    <span class="item-badge" class:catalog={isCatalog} class:menuprep={!isCatalog}>
                      {isCatalog ? 'Catalog' : 'Menu Prep'}
                    </span>
                  </div>
                  {#if item.batch_number}
                    <span class="item-meta">Batch: {item.batch_number}</span>
                  {/if}
                  {#if item.catalog_item?.storage_location}
                    <span class="item-meta">
                      <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
                      {item.catalog_item.storage_location}
                    </span>
                  {/if}
                </div>

                {#if session.mode === 'guided'}
                  <div class="system-info">
                    <span class="sys-label">System</span>
                    <span class="sys-qty">{systemQty.toFixed(2)} {item.unit}</span>
                    {#if counts[key] !== undefined}
                      <span class="variance-chip" class:pos={variance > 0} class:neg={variance < 0} class:zero={variance === 0}>
                        {variance > 0 ? '+' : ''}{variance.toFixed(2)}
                      </span>
                    {/if}
                  </div>
                {/if}
              </div>

              <div class="stepper-row">
                <button class="stepper-btn minus" on:click={() => decrement(key)} aria-label="Decrease">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="5" y1="12" x2="19" y2="12"/></svg>
                </button>
                <input
                  type="number"
                  inputmode="decimal"
                  step="0.001"
                  min="0"
                  class="count-input"
                  value={counts[key] ?? 0}
                  on:change={(e) => onInputChange(key, e.currentTarget.value)}
                  aria-label="Counted quantity"
                />
                <button class="stepper-btn plus" on:click={() => increment(key)} aria-label="Increase">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                </button>
                <span class="unit-label">{item.unit}</span>
              </div>

              <!-- Lots (if item has lots) -->
              {#if item.lots && item.lots.length > 0}
                <div class="lots-section">
                  <span class="lots-title">Count by lot:</span>
                  {#each item.lots.filter(l => l.is_active) as lot}
                    {@const lKey = itemKey(item.id, lot.id)}
                    {@const lotHighlighted = qrHighlight === lKey}
                    <div
                      id={rowId(lKey)}
                      class="lot-row"
                      class:highlighted={lotHighlighted}
                    >
                      <div class="lot-info">
                        <span class="lot-batch">{lot.batch_number ?? 'No batch'}</span>
                        {#if lot.best_before_date}
                          <span class="lot-expiry">BBD: {lot.best_before_date}</span>
                        {/if}
                        {#if session.mode === 'guided'}
                          <span class="lot-sys-qty">{Number(lot.quantity).toFixed(2)} {item.unit}</span>
                        {/if}
                      </div>
                      <div class="stepper-row compact">
                        <button class="stepper-btn minus sm" on:click={() => decrement(lKey)} aria-label="Decrease lot">
                          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        </button>
                        <input
                          type="number"
                          inputmode="decimal"
                          step="0.001"
                          min="0"
                          class="count-input sm"
                          value={counts[lKey] ?? 0}
                          on:change={(e) => onInputChange(lKey, e.currentTarget.value)}
                          aria-label="Lot counted"
                        />
                        <button class="stepper-btn plus sm" on:click={() => increment(lKey)} aria-label="Increase lot">
                          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        </button>
                      </div>
                    </div>
                  {/each}
                </div>
              {/if}
            </div>
          {/each}
        </div>

        <div class="finish-bar">
          <div class="finish-info">
            <span class="finish-counted">{countedKeys} item{countedKeys !== 1 ? 's' : ''} counted</span>
            <span class="finish-hint">Submitting sends this to the approval queue — stock is NOT changed yet.</span>
          </div>
          <button
            class="btn-primary btn--xl"
            on:click={finishCounting}
            disabled={submitting || countedKeys === 0}
          >
            {submitting ? 'Submitting…' : 'Finish & Submit'}
          </button>
        </div>

      {:else if countStep === 'submitted'}
        <div class="done-card bento-item" in:fly={{ y: 15, duration: 400 }}>
          <div class="done-icon">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="var(--color-success-fg)" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 11-5.93-9.14"/><path d="M22 4L12 14.01l-3-3"/></svg>
          </div>
          <h2>Count Submitted</h2>
          <p class="done-desc">Your count is in the approval queue. A manager will review and approve it before stock levels are updated.</p>
          {#if submittedSession?.financial_impact_total != null}
            <div class="done-impact">
              <span class="impact-label">Financial Impact</span>
              <span class="impact-val">{$moneyDisplay.format(submittedSession.financial_impact_total)}</span>
            </div>
          {/if}
          <div class="done-actions">
            <button class="btn-outline" on:click={resetCount}>Start New Count</button>
            <button class="btn-primary" on:click={() => { switchTab('queue'); }}>View Queue</button>
          </div>
        </div>
      {/if}

    <!-- ══ APPROVAL QUEUE TAB ══ -->
    {:else if activeTab === 'queue'}
      <div class="queue-section" in:fade={{ duration: 200 }}>

        <!-- Sub-tab row -->
        <div class="sub-tab-nav">
          <button class="sub-tab-btn" class:active={queueSubTab === 'pending'} on:click={() => switchQueueSubTab('pending')}>
            Pending
            {#if pendingSessions.length > 0}
              <span class="badge">{pendingSessions.length}</span>
            {/if}
          </button>
          <button class="sub-tab-btn" class:active={queueSubTab === 'history'} on:click={() => switchQueueSubTab('history')}>
            History
            {#if historySessions.length > 0}
              <span class="badge badge-muted">{historySessions.length}</span>
            {/if}
          </button>
        </div>

        <!-- ── PENDING sub-tab ── -->
        {#if queueSubTab === 'pending'}
          {#if queueLoading}
            <div class="sk-root">
              <div class="sk sk-card" style="height:120px;"></div>
              <div class="sk sk-card" style="height:120px;margin-top:12px;"></div>
            </div>
          {:else if groupedSessions.length === 0}
            <div class="queue-empty bento-item">
              <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5"><path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
              <h3>All clear</h3>
              <p>No stocktakes pending approval.</p>
            </div>
          {:else}
            {#each groupedSessions as [groupKey, sessions]}
              <div class="group-block bento-item" in:fly={{ y: 10, duration: 300 }}>
                {#if sessions[0]?.group_id}
                  <div class="group-header">
                    <span class="group-label">Run group: <code>{sessions[0].group_id.slice(0, 8)}…</code></span>
                    <span class="group-count">{sessions.length} session{sessions.length !== 1 ? 's' : ''}</span>
                  </div>
                {/if}
                {#each sessions as s}
                  <div class="session-block" class:has-group={!!s.group_id}>
                    <div class="session-top">
                      <div class="session-meta">
                        <span class="session-location">
                          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
                          {s.location_key ?? 'All'}
                        </span>
                        <span class="session-date">{new Date(s.submitted_at ?? s.updated_at).toLocaleString()}</span>
                        {#if getHighVarianceCount(s) > 0}
                          <span class="variance-flag">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                            {getHighVarianceCount(s)} high-variance item{getHighVarianceCount(s) !== 1 ? 's' : ''}
                          </span>
                        {/if}
                      </div>
                      <div class="session-impact">
                        <span class="impact-label">Financial Impact</span>
                        <span class="impact-val neg">{$moneyDisplay.format(s.financial_impact_total)}</span>
                      </div>
                    </div>

                    {#if s.lines && s.lines.filter(l => l.high_variance).length > 0}
                      <div class="hv-lines">
                        <table class="hv-table table-recipes">
                          <thead>
                            <tr><th>Item</th><th>Expected</th><th>Counted</th><th>Variance</th><th>Value Δ</th></tr>
                          </thead>
                          <tbody>
                            {#each s.lines.filter(l => l.high_variance) as line}
                              <tr class="hv-row">
                                <td>{itemDisplayName(line.inventory_item)}{line.batch_label ? ` · ${line.batch_label}` : ''}</td>
                                <td>{fmtQty(line.system_qty_snapshot)}</td>
                                <td>{fmtQty(line.counted)}</td>
                                <td class="neg">{fmtQty(numQty(line.counted) - numQty(line.system_qty_snapshot))}</td>
                                <td class="neg">{$moneyDisplay.format(line.value_variance)}</td>
                              </tr>
                            {/each}
                          </tbody>
                        </table>
                      </div>
                    {/if}

                    <div class="session-actions">
                      <button
                        class="btn-outline btn-sm"
                        on:click={() => rejectSession(s.id)}
                        disabled={rejecting[s.id] || approving[s.id]}
                      >
                        {rejecting[s.id] ? 'Rejecting…' : 'Reject'}
                      </button>
                      <button
                        class="btn-primary btn-sm"
                        on:click={() => approveSession(s.id)}
                        disabled={approving[s.id] || rejecting[s.id]}
                      >
                        {approving[s.id] ? 'Approving…' : 'Approve & Apply Stock'}
                      </button>
                    </div>
                  </div>
                {/each}
              </div>
            {/each}
          {/if}

        <!-- ── HISTORY sub-tab ── -->
        {:else if queueSubTab === 'history'}
          {#if historyLoading}
            <div class="sk-root">
              <div class="sk sk-card" style="height:120px;"></div>
              <div class="sk sk-card" style="height:120px;margin-top:12px;"></div>
            </div>
          {:else if groupedHistory.length === 0}
            <div class="queue-empty bento-item">
              <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-pebble)" stroke-width="1.5"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
              <h3>No history yet</h3>
              <p>Approved stocktakes will appear here.</p>
            </div>
          {:else}
            {#each groupedHistory as [groupKey, sessions]}
              <div class="group-block bento-item" in:fly={{ y: 10, duration: 300 }}>
                {#if sessions[0]?.group_id}
                  <div class="group-header">
                    <span class="group-label">Run group: <code>{sessions[0].group_id.slice(0, 8)}…</code></span>
                    <span class="group-count">{sessions.length} session{sessions.length !== 1 ? 's' : ''}</span>
                  </div>
                {/if}
                {#each sessions as report}
                  <div class="report-block-inner" in:fly={{ y: 6, duration: 250 }}>
                    <div class="report-header">
                      <div class="report-title">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--color-success-fg)" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 11-5.93-9.14"/><path d="M22 4L12 14.01l-3-3"/></svg>
                        <span>
                          <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
                          {report.location_key ?? 'All items'}
                        </span>
                        <span class="session-date">{new Date(report.approved_at ?? report.updated_at).toLocaleString()}</span>
                      </div>
                      <span class="report-impact">Impact: {$moneyDisplay.format(report.financial_impact_total)}</span>
                    </div>
                    {#if report.lines && report.lines.length > 0}
                      <div class="report-table-wrap">
                        <table class="report-table table-recipes">
                          <thead>
                            <tr><th>Item</th><th>Batch</th><th>Expected</th><th>Actual</th><th>Variance</th><th>Value Δ</th></tr>
                          </thead>
                          <tbody>
                            {#each report.lines as line}
                              <tr class:hv={line.high_variance}>
                                <td>{itemDisplayName(line.inventory_item)}</td>
                                <td>{line.batch_label ?? line.lot?.batch_number ?? '—'}</td>
                                <td>{fmtQty(line.system_qty_snapshot)}</td>
                                <td>{fmtQty(line.counted)}</td>
                                <td class:neg={(numQty(line.counted) - numQty(line.system_qty_snapshot)) < 0} class:pos={(numQty(line.counted) - numQty(line.system_qty_snapshot)) > 0}>
                                  {fmtQty(numQty(line.counted) - numQty(line.system_qty_snapshot))}
                                </td>
                                <td class:neg={line.value_variance != null && line.value_variance < 0}>{$moneyDisplay.format(line.value_variance)}</td>
                              </tr>
                            {/each}
                          </tbody>
                        </table>
                      </div>
                    {/if}
                  </div>
                {/each}
              </div>
            {/each}
          {/if}
        {/if}

      </div>

    <!-- ══ SETTINGS TAB (owner / manager) ══ -->
    {:else if activeTab === 'settings' && canManageStocktakeSettings}
      <div class="settings-card bento-item" in:fly={{ y: 15, duration: 350 }}>
        <h2 class="section-title">Count Settings</h2>
        <div class="form-field">
          <span class="field-label">Default Count Mode</span>
          <p class="field-hint">Sets the default for new counting sessions across all staff.</p>
          <div class="mode-toggle">
            <button
              class="mode-btn"
              class:active={defaultMode === 'guided'}
              disabled={settingsSaving}
              on:click={() => saveDefaultMode('guided')}
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
              Guided
            </button>
            <button
              class="mode-btn"
              class:active={defaultMode === 'blind'}
              disabled={settingsSaving}
              on:click={() => saveDefaultMode('blind')}
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
              Blind
            </button>
          </div>
          {#if settingsSaving}
            <span class="save-indicator">Saving…</span>
          {/if}
        </div>

        <div class="setting-desc bento-item info">
          <strong>Guided mode</strong>: Staff can see the system quantity and live variance as they count. Use this when you want staff to self-verify.
          <br/><br/>
          <strong>Blind mode</strong>: System quantities and variances are hidden during counting. Reduces anchoring bias — counts are more honest. Recommended for accuracy audits.
        </div>
      </div>
    {/if}

  </div>
</div>

<!-- QR Scan Modal -->
{#if showQrModal}
  <!-- svelte-ignore a11y-click-events-have-key-events a11y-no-static-element-interactions -->
  <div class="modal-backdrop" role="dialog" aria-modal="true" aria-label="QR Scanner">
    <div class="modal-box" in:fly={{ y: 20, duration: 300 }}>
      <div class="modal-header">
        <h3>Scan Item QR Code</h3>
        <button class="modal-close" on:click={closeQrModal} aria-label="Close scanner">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>

      {#if qrError}
        <div class="qr-error">{qrError}</div>
        <button class="btn-outline mt-sm" on:click={() => { qrError = ''; startQrCamera(); }}>Try Again</button>
      {:else if qrScanning}
        <p class="qr-hint">Point your camera at the inventory QR label</p>
      {/if}

      <div id="stocktake-qr-reader" class="qr-viewport" class:hidden={!!qrError}></div>

      <button class="btn-outline mt-md" on:click={closeQrModal}>Cancel</button>
    </div>
  </div>
{/if}

<style>
  /* ══ HERO ══ */
  .hero {
    display: flex; justify-content: space-between; align-items: center;
    flex-wrap: wrap; gap: var(--space-xl);
    background: linear-gradient(135deg, var(--color-nav-slate) 0%, #1e293b 100%);
    color: var(--color-text-inverse); border: none;
    padding: var(--space-xl) var(--space-2xl); border-radius: 24px;
    box-shadow: 0 8px 32px rgba(15, 23, 42, 0.18); margin-bottom: var(--space-md);
  }
  .hero .kicker { color: rgba(255,255,255,0.5); }
  .hero-title { font-size: clamp(24px, 2.5vw, 34px); font-weight: 900; margin: var(--space-xs) 0; letter-spacing: -1px; }
  .hero-sub { margin: 0; font-size: var(--text-sm); opacity: 0.55; font-weight: 600; max-width: 440px; line-height: 1.6; }
  .hero-stats { display: flex; align-items: center; gap: 24px; }
  .stat-block { text-align: center; }
  .stat-num { display: block; font-size: 26px; font-weight: 900; line-height: 1.2; }
  .stat-lbl { font-size: var(--text-xs); font-weight: 700; text-transform: uppercase; letter-spacing: 1px; opacity: 0.5; }
  .stat-sep { width: 1px; height: 32px; background: rgba(255,255,255,0.12); }

  /* ══ RESUME BANNER ══ */
  .resume-banner {
    display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap;
    gap: var(--space-md); padding: var(--space-md) var(--space-lg);
    background: var(--color-info-bg); border: 1.5px solid var(--color-info-fg);
    border-radius: 14px; margin-bottom: var(--space-md);
  }
  .resume-text { display: flex; align-items: center; gap: var(--space-sm); font-size: var(--text-sm); font-weight: 600; color: var(--color-info-fg); }
  .resume-actions { display: flex; gap: var(--space-sm); }

  /* ══ TAB NAV ══ */
  .tab-nav {
    display: flex; gap: var(--space-xs); margin-bottom: var(--space-lg);
    background: var(--color-field-mist); padding: 4px; border-radius: 14px;
  }
  .tab-btn {
    flex: 1; display: flex; align-items: center; justify-content: center; gap: 6px;
    padding: 10px 16px; border-radius: 11px; border: none;
    background: transparent; color: var(--color-text-pebble);
    font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    cursor: pointer; transition: all 0.15s; position: relative;
  }
  .tab-btn.active { background: var(--color-surface-pure); color: var(--color-text-ink); box-shadow: 0 1px 6px rgba(0,0,0,0.08); }
  .badge {
    min-width: 18px; height: 18px; padding: 0 5px;
    background: var(--color-brand-persimmon); color: white;
    border-radius: 999px; font-size: 10px; font-weight: 900;
    display: inline-flex; align-items: center; justify-content: center;
  }

  /* ══ SETUP CARD ══ */
  .setup-card { padding: var(--space-xl); max-width: 560px; margin: 0 auto; }
  .section-title { font-size: var(--text-xl); font-weight: 900; margin: 0 0 var(--space-lg); color: var(--color-text-ink); letter-spacing: -0.02em; }
  .form-field { margin-bottom: var(--space-lg); }
  .field-label { display: block; font-size: var(--text-xs); font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); margin-bottom: var(--space-xs); }
  .optional { font-weight: 600; text-transform: none; opacity: 0.7; }
  .field-hint { font-size: var(--text-xs); color: var(--color-text-pebble); font-weight: 600; margin: var(--space-xs) 0 0; }
  .form-select, .form-input {
    width: 100%; padding: 12px 14px; border: 2px solid var(--color-stroke-sand);
    border-radius: 12px; background: var(--color-surface-pure); color: var(--color-text-ink);
    font-family: inherit; font-size: var(--text-sm); font-weight: 600;
    outline: none; transition: border-color 0.15s;
  }
  .form-select:focus, .form-input:focus { border-color: var(--color-brand-persimmon); }
  .mt-sm { margin-top: var(--space-sm); }
  .mt-md { margin-top: var(--space-md); }
  .mt-lg { margin-top: var(--space-lg); }
  .items-preview { font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble); margin: var(--space-xs) 0 0; }
  .items-preview.warn { color: var(--color-error-fg); }

  /* ══ MODE TOGGLE ══ */
  .mode-toggle { display: flex; gap: 0; border: 2px solid var(--color-stroke-sand); border-radius: 12px; overflow: hidden; }
  .mode-btn {
    flex: 1; display: flex; align-items: center; justify-content: center; gap: 6px;
    padding: 10px 16px; border: none; background: transparent;
    color: var(--color-text-pebble); font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    cursor: pointer; transition: all 0.15s;
  }
  .mode-btn.active { background: var(--color-brand-persimmon); color: white; }
  .mode-btn:disabled { opacity: 0.5; pointer-events: none; }

  /* ══ TOOLBAR ══ */
  .count-toolbar {
    display: flex; align-items: center; justify-content: space-between;
    padding: var(--space-sm) var(--space-md); margin-bottom: var(--space-md);
    background: var(--color-field-mist); border-radius: 12px;
  }
  .toolbar-left { display: flex; align-items: center; gap: var(--space-sm); flex-wrap: wrap; }
  .location-badge {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 5px 10px; border-radius: 999px;
    background: var(--color-surface-pure); border: 1.5px solid var(--color-stroke-sand);
    font-size: var(--text-xs); font-weight: 800; color: var(--color-text-ink);
  }
  .mode-badge {
    padding: 4px 10px; border-radius: 999px; font-size: var(--text-xs); font-weight: 800;
    text-transform: uppercase; letter-spacing: 0.04em;
  }
  .mode-badge.blind { background: var(--color-info-bg); color: var(--color-info-fg); }
  .mode-badge.guided { background: var(--color-success-bg); color: var(--color-success-fg); }
  .save-indicator { font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); }
  .save-indicator.saved { color: var(--color-success-fg); }
  .btn-scan {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 8px 16px; border-radius: 10px; border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure); color: var(--color-text-ink);
    font-family: inherit; font-size: var(--text-sm); font-weight: 800;
    cursor: pointer; transition: all 0.15s;
  }
  .btn-scan:hover { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); }

  /* ══ ITEMS LIST ══ */
  .items-list { display: flex; flex-direction: column; gap: var(--space-sm); margin-bottom: 120px; }
  .item-row { padding: var(--space-md) var(--space-lg); transition: background 0.3s; }
  .item-row.highlighted { background: var(--color-info-bg) !important; border-color: var(--color-info-fg) !important; }
  .item-row-header { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--space-md); margin-bottom: var(--space-md); }
  .item-info { flex: 1; }
  .item-name-row { display: flex; align-items: center; gap: var(--space-sm); flex-wrap: wrap; margin-bottom: 4px; }
  .item-name { font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); }
  .item-badge {
    padding: 2px 8px; border-radius: 999px; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em;
  }
  .item-badge.catalog { background: var(--color-info-bg); color: var(--color-info-fg); }
  .item-badge.menuprep { background: rgba(168,85,247,0.1); color: #7c3aed; }
  .item-meta { display: flex; align-items: center; gap: 4px; font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); }
  .system-info { text-align: right; flex-shrink: 0; }
  .sys-label { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); margin-bottom: 2px; }
  .sys-qty { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .variance-chip {
    display: inline-block; margin-top: 4px; padding: 2px 8px; border-radius: 999px;
    font-size: var(--text-xs); font-weight: 800;
  }
  .variance-chip.pos { background: var(--color-success-bg); color: var(--color-success-fg); }
  .variance-chip.neg { background: var(--color-error-bg); color: var(--color-error-fg); }
  .variance-chip.zero { background: var(--color-field-mist); color: var(--color-text-pebble); }

  /* ══ STEPPER ══ */
  .stepper-row { display: flex; align-items: center; gap: var(--space-sm); }
  .stepper-row.compact { margin-top: var(--space-xs); }
  .stepper-btn {
    width: 52px; height: 52px; border-radius: 14px; border: 2px solid var(--color-stroke-sand);
    background: var(--color-surface-pure); color: var(--color-text-ink);
    cursor: pointer; display: flex; align-items: center; justify-content: center;
    transition: all 0.15s; flex-shrink: 0;
  }
  .stepper-btn.sm { width: 40px; height: 40px; border-radius: 10px; }
  .stepper-btn.minus:hover { border-color: var(--color-error-fg); color: var(--color-error-fg); background: var(--color-error-bg); }
  .stepper-btn.plus:hover { border-color: var(--color-success-fg); color: var(--color-success-fg); background: var(--color-success-bg); }
  .stepper-btn:active { transform: scale(0.93); }
  .count-input {
    width: 110px; text-align: center; font-size: 1.8rem; font-weight: 900;
    padding: 10px 6px; border: 2px solid var(--color-stroke-sand); border-radius: 14px;
    background: var(--color-surface-pure); color: var(--color-text-ink);
    outline: none; transition: border-color 0.15s; font-family: inherit;
    -moz-appearance: textfield; appearance: textfield;
  }
  .count-input.sm { width: 88px; font-size: 1.2rem; padding: 8px 4px; border-radius: 10px; }
  .count-input::-webkit-inner-spin-button, .count-input::-webkit-outer-spin-button { -webkit-appearance: none; }
  .count-input:focus { border-color: var(--color-brand-persimmon); box-shadow: 0 0 0 3px var(--color-focus-ring); }
  .unit-label { font-size: var(--text-xs); font-weight: 800; color: var(--color-text-pebble); text-transform: uppercase; }

  /* ══ LOTS ══ */
  .lots-section { margin-top: var(--space-md); padding-top: var(--space-md); border-top: 1px solid var(--color-stroke-sand); }
  .lots-title { font-size: var(--text-xs); font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-text-pebble); display: block; margin-bottom: var(--space-sm); }
  .lot-row {
    display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap;
    gap: var(--space-sm); padding: var(--space-sm) var(--space-md);
    background: var(--color-field-mist); border-radius: 10px; margin-bottom: var(--space-xs);
    transition: background 0.3s;
  }
  .lot-row.highlighted { background: var(--color-info-bg); }
  .lot-info { display: flex; align-items: center; gap: var(--space-sm); flex-wrap: wrap; }
  .lot-batch { font-size: var(--text-sm); font-weight: 800; color: var(--color-text-ink); }
  .lot-expiry { font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); }
  .lot-sys-qty { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }

  /* ══ FINISH BAR ══ */
  .finish-bar {
    position: fixed; bottom: 0; left: 0; right: 0; z-index: 50;
    display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap;
    gap: var(--space-md); padding: var(--space-md) var(--space-xl);
    background: var(--color-surface-pure);
    border-top: 1px solid var(--color-stroke-sand);
    box-shadow: 0 -4px 24px rgba(0,0,0,0.08);
  }
  .finish-info { display: flex; flex-direction: column; gap: 2px; }
  .finish-counted { font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); }
  .finish-hint { font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); }

  /* ══ DONE CARD ══ */
  .done-card { padding: var(--space-2xl); text-align: center; max-width: 480px; margin: 0 auto; }
  .done-icon { margin-bottom: var(--space-md); }
  .done-card h2 { font-size: var(--text-xl); font-weight: 900; margin: 0 0 var(--space-sm); color: var(--color-text-ink); }
  .done-desc { font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble); margin: 0 0 var(--space-lg); }
  .done-impact { display: flex; align-items: center; justify-content: center; gap: var(--space-md); margin-bottom: var(--space-lg); padding: var(--space-md) var(--space-xl); background: var(--color-error-bg); border-radius: 12px; }
  .impact-label { font-size: var(--text-xs); font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--color-error-fg); }
  .impact-val { font-size: var(--text-lg); font-weight: 900; color: var(--color-error-fg); }
  .impact-val.neg { color: var(--color-error-fg); }
  .done-actions { display: flex; gap: var(--space-md); justify-content: center; }

  /* ══ QUEUE ══ */
  .queue-section { display: flex; flex-direction: column; gap: var(--space-md); }
  .sub-tab-nav {
    display: flex; gap: var(--space-xs);
    background: var(--color-field-mist); padding: 3px; border-radius: 10px;
    align-self: flex-start;
  }
  .sub-tab-btn {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 7px 16px; border-radius: 8px; border: none;
    background: transparent; color: var(--color-text-pebble);
    font-family: inherit; font-size: var(--text-sm); font-weight: 700;
    cursor: pointer; transition: all 0.15s;
  }
  .sub-tab-btn.active { background: var(--color-surface-pure); color: var(--color-text-ink); box-shadow: 0 1px 4px rgba(0,0,0,0.07); }
  .badge-muted { background: var(--color-field-mist); color: var(--color-text-pebble); border: 1.5px solid var(--color-stroke-sand); }
  .queue-empty { text-align: center; padding: 48px var(--space-2xl); }
  .queue-empty h3 { font-size: 22px; font-weight: 900; margin: var(--space-md) 0 var(--space-sm); }
  .queue-empty p { font-size: var(--text-sm); color: var(--color-text-pebble); font-weight: 600; margin: 0; }
  .group-block { padding: var(--space-lg); display: flex; flex-direction: column; gap: var(--space-md); }
  .group-header { display: flex; align-items: center; justify-content: space-between; padding-bottom: var(--space-sm); border-bottom: 1px solid var(--color-stroke-sand); }
  .group-label { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }
  .group-label code { background: var(--color-field-mist); padding: 2px 6px; border-radius: 4px; font-family: monospace; font-size: 11px; }
  .group-count { font-size: var(--text-xs); font-weight: 700; color: var(--color-text-pebble); }
  .session-block { background: var(--color-field-mist); border-radius: 12px; padding: var(--space-md); }
  .session-block.has-group { border-left: 3px solid var(--color-brand-persimmon); }
  .session-top { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--space-md); margin-bottom: var(--space-sm); }
  .session-meta { display: flex; flex-direction: column; gap: 4px; }
  .session-location { font-size: var(--text-sm); font-weight: 900; color: var(--color-text-ink); display: flex; align-items: center; gap: 4px; }
  .session-date { font-size: var(--text-xs); font-weight: 600; color: var(--color-text-pebble); }
  .variance-flag { display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; border-radius: 999px; background: var(--color-error-bg); color: var(--color-error-fg); font-size: var(--text-xs); font-weight: 800; }
  .session-impact { text-align: right; }
  .session-actions { display: flex; gap: var(--space-sm); justify-content: flex-end; margin-top: var(--space-md); }

  /* ══ HIGH VARIANCE TABLE ══ */
  .hv-lines { margin: var(--space-sm) 0; overflow-x: auto; }
  .hv-table, .report-table { width: 100%; border-collapse: collapse; font-size: var(--text-xs); }
  .hv-table th, .report-table th { text-align: left; padding: 6px 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-pebble); border-bottom: 1.5px solid var(--color-stroke-sand); white-space: nowrap; }
  .hv-table td, .report-table td { padding: 6px 10px; color: var(--color-text-ink); font-weight: 600; border-bottom: 1px solid var(--color-stroke-sand); }
  .hv-row td { background: var(--color-error-bg); }
  .report-table tr.hv td { background: rgba(239,68,68,0.06); }
  .neg { color: var(--color-error-fg) !important; }
  .pos { color: var(--color-success-fg) !important; }

  /* ══ REPORT BLOCK ══ */
  .report-block-inner { padding: var(--space-sm) 0; border-top: 1px solid var(--color-stroke-sand); }
  .report-block-inner:first-child { border-top: none; padding-top: 0; }
  .report-header { display: flex; align-items: center; justify-content: space-between; gap: var(--space-md); margin-bottom: var(--space-md); }
  .report-title { display: flex; align-items: center; gap: var(--space-sm); font-size: var(--text-base); font-weight: 900; color: var(--color-text-ink); }
  .report-impact { font-size: var(--text-sm); font-weight: 800; color: var(--color-error-fg); }
  .report-table-wrap { overflow-x: auto; }

  /* ══ SETTINGS ══ */
  .settings-card { padding: var(--space-xl); max-width: 520px; margin: 0 auto; }
  .setting-desc { padding: var(--space-md) var(--space-lg); font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble); line-height: 1.6; background: var(--color-info-bg); border: none; }
  .setting-desc.info { border-left: 3px solid var(--color-info-fg); }
  .setting-desc strong { color: var(--color-text-ink); font-weight: 900; }

  /* ══ QR MODAL ══ */
  .modal-backdrop {
    position: fixed; inset: 0; z-index: 200; display: flex; align-items: center; justify-content: center;
    background: rgba(0,0,0,0.6); backdrop-filter: blur(4px);
  }
  .modal-box {
    background: var(--color-surface-pure); border-radius: 20px;
    padding: var(--space-xl); width: min(400px, 92vw);
    box-shadow: 0 24px 64px rgba(0,0,0,0.3); display: flex; flex-direction: column; align-items: center;
  }
  .modal-header { display: flex; align-items: center; justify-content: space-between; width: 100%; margin-bottom: var(--space-md); }
  .modal-header h3 { font-size: var(--text-lg); font-weight: 900; margin: 0; }
  .modal-close {
    width: 36px; height: 36px; border-radius: 10px; border: 2px solid var(--color-stroke-sand);
    background: transparent; cursor: pointer; display: flex; align-items: center; justify-content: center;
    transition: all 0.15s;
  }
  .modal-close:hover { border-color: var(--color-error-fg); color: var(--color-error-fg); }
  .qr-viewport { width: 280px; height: 280px; border-radius: 12px; overflow: hidden; background: var(--color-field-mist); }
  .qr-viewport.hidden { display: none; }
  .qr-hint { font-size: var(--text-sm); font-weight: 600; color: var(--color-text-pebble); margin: 0 0 var(--space-md); text-align: center; }
  .qr-error { padding: var(--space-sm) var(--space-md); background: var(--color-error-bg); color: var(--color-error-fg); border-radius: 10px; font-size: var(--text-sm); font-weight: 700; text-align: center; width: 100%; }

  /* ══ BUTTONS ══ */
  .btn-primary, .btn-outline {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px 24px; border-radius: 14px; border: 2px solid transparent;
    font-family: inherit; font-size: var(--text-sm); font-weight: 800;
    cursor: pointer; transition: all 0.2s ease; min-height: 44px; white-space: nowrap;
  }
  .btn-primary { background: var(--color-brand-persimmon); color: white; border-color: var(--color-brand-persimmon); }
  .btn-primary:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 8px 24px rgba(227,66,52,0.35); }
  .btn-primary:disabled { opacity: 0.45; pointer-events: none; }
  .btn-outline { background: transparent; border-color: var(--color-stroke-sand); color: var(--color-text-ink); }
  .btn-outline:hover:not(:disabled) { border-color: var(--color-brand-persimmon); color: var(--color-brand-persimmon); }
  .btn-outline:disabled { opacity: 0.45; pointer-events: none; }
  .btn--xl { padding: 14px 32px; font-size: var(--text-base); }
  .btn-sm { padding: 8px 16px; font-size: var(--text-xs); min-height: 36px; border-radius: 10px; }

  /* ══ SKELETON ══ */
  .sk-root { display: flex; flex-direction: column; gap: var(--space-sm); }
  .sk { background: var(--color-field-mist); border-radius: var(--radius-bento-sm); animation: sk-shimmer 1.8s ease-in-out infinite; }
  .sk-card { border-radius: var(--radius-bento-md); }
  @keyframes sk-shimmer { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

  /* ══ RESPONSIVE ══ */
  @media (max-width: 768px) {
    .hero { padding: var(--space-lg); flex-direction: column; align-items: flex-start; }
    .hero-stats { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; width: 100%; }
    .stat-sep { display: none; }
    .tab-btn { font-size: 11px; padding: 9px 10px; }
    .item-row-header { flex-direction: column; }
    .system-info { text-align: left; }
    .finish-bar { flex-direction: column; align-items: stretch; }
    .finish-bar .btn-primary { width: 100%; }
  }
  @media (max-width: 480px) {
    .setup-card { padding: var(--space-lg); }
    .count-input { width: 90px; font-size: 1.5rem; }
    .stepper-btn { width: 44px; height: 44px; border-radius: 12px; }
  }
</style>
