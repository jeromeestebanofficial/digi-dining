<script lang="ts">
  import { onMount } from 'svelte';
  import { page } from '$app/stores';
  import { get } from 'svelte/store';
  import { activeBranch } from '$lib/stores/branch.store';
  import { orderService } from '$lib/services/order.service';
  import { branchService } from '$lib/services/branch.service';
  import { runPrintLifecycle } from '$lib/print/printLifecycle';
  import type { ApiOrder, ApiOrderLine } from '$lib/types/order.types';

  let order: ApiOrder | null = null;
  let loadError = '';
  let loading = true;
  let paperSize: '58mm' | '80mm' | '88mm' = '80mm';

  /** When ?station=bar, only print bar prep-station lines. */
  $: stationFilter = $page.url.searchParams.get('station') ?? null;
  $: isBarTicket = stationFilter === 'bar';

  $: filteredItems = order
    ? (stationFilter
        ? (order.items ?? []).filter((i) => i.prep_station === stationFilter)
        : (order.items ?? []))
    : [];

  function tableLabel(o: ApiOrder): string {
    const t = o.table_label?.trim();
    if (t) return t;
    return o.order_number ?? o.id.slice(0, 8);
  }

  function lineMods(line: ApiOrderLine): string[] {
    return (line.modifiers ?? []).map((m) => m.name);
  }

  function statusLabel(s: string): string {
    switch (s) {
      case 'received':  return 'NEW';
      case 'preparing': return 'COOKING';
      case 'ready':     return 'READY';
      case 'served':    return 'SERVED';
      default:          return s.toUpperCase();
    }
  }

  function formatTimestamp(iso: string | null): string {
    if (!iso) return '—';
    try {
      return new Date(iso).toLocaleString('en-GB', {
        day: '2-digit', month: 'short', year: 'numeric',
        hour: '2-digit', minute: '2-digit',
      });
    } catch {
      return iso;
    }
  }

  onMount(() => {
    const id = $page.params.id;
    const branchFromQuery = $page.url.searchParams.get('branch_id')?.trim() ?? '';
    const branchFromStore = get(activeBranch)?.id ?? '';
    const branchId = branchFromQuery || branchFromStore;
    if (!id) {
      loadError = 'Missing order id.';
      loading = false;
      return;
    }
    if (branchId) {
      void branchService
        .getSettings(branchId)
        .then((res) => {
          const value = res.data?.['receipt_paper_size'];
          paperSize = value === '58mm' || value === '88mm' ? value : '80mm';
        })
        .catch(() => {
          paperSize = '80mm';
        });
    }

    void orderService
      .get(id, branchId || undefined)
      .then((res) => {
        order = res.data;
        // Auto-print if ?autoprint=1 is set
        const autoprint = $page.url.searchParams.get('autoprint');
        if (autoprint === '1' && order) {
          void runPrintLifecycle();
        }
      })
      .catch((e: unknown) => {
        loadError = e instanceof Error ? e.message : 'Could not load order';
      })
      .finally(() => {
        loading = false;
      });
  });
</script>

<svelte:head>
  <title>{isBarTicket ? 'Bar ticket' : 'Kitchen ticket'}{order ? ` ${order.order_number}` : ''} — DigiDining</title>
</svelte:head>

<main
  class="print-page"
  style={`--kds-ticket-width:${paperSize === '58mm' ? '58mm' : paperSize === '88mm' ? '88mm' : '80mm'}`}
>
  <section class="print-toolbar no-print">
    <div>
      <h1>{isBarTicket ? 'Bar ticket' : 'Kitchen ticket'}</h1>
      {#if order}
        <p>#{order.order_number}{stationFilter ? ` · ${stationFilter}` : ''}</p>
      {:else if loadError}
        <p class="err">{loadError}</p>
      {:else}
        <p>Loading…</p>
      {/if}
    </div>
    <button type="button" class="print-btn" on:click={() => void runPrintLifecycle()} disabled={!order}>Print / Save PDF</button>
  </section>

  {#if order}
    {@const hasItems = filteredItems.length > 0}
    <article class="ticket">
      <header class="ticket__head">
        <h1>{isBarTicket ? 'BAR TICKET' : 'KITCHEN TICKET'}</h1>
        <p class="ticket__ts">{formatTimestamp(order.created_at)}</p>
      </header>

      <section class="ticket__meta">
        <div><span>TABLE</span><strong>{tableLabel(order)}</strong></div>
        <div><span>TYPE</span><strong>{order.type === 'takeout' ? 'Takeout' : 'Dine-in'}</strong></div>
        <div><span>STATUS</span><strong>{statusLabel(order.status)}</strong></div>
        <div><span>TICKET</span><strong>#{order.order_number}</strong></div>
        {#if order.created_by_name}
          <div class="meta-server"><span>SERVER</span><strong>{order.created_by_name}</strong></div>
        {/if}
      </section>

      <hr />

      {#if hasItems}
        <ul class="ticket__items">
          {#each filteredItems as line, idx (`${order.id}-${line.id}-${idx}`)}
            <li>
              <div class="ticket__line">
                <span class="qty">{line.quantity}×</span>
                <span class="name">{line.name}</span>
              </div>
              {#if lineMods(line).length}
                <ul class="mods">
                  {#each lineMods(line) as mod, mi (`${order.id}-${idx}-${mi}`)}
                    <li class="mod-item">{mod}</li>
                  {/each}
                </ul>
              {/if}
              {#if line.note}
                <p class="line-note">⚑ {line.note}</p>
              {/if}
            </li>
          {/each}
        </ul>
      {:else}
        <p class="no-items">No {stationFilter ?? ''} items on this order.</p>
      {/if}

      {#if order.note}
        <hr />
        <p class="order-note">★ Order note: {order.note}</p>
      {/if}

      <hr />

      <footer class="ticket__foot">
        <p class="copy">{isBarTicket ? 'BAR COPY' : 'KITCHEN COPY'}</p>
        <p class="ticket__id">Order id: {order.id}</p>
      </footer>
    </article>
  {:else if !loading && loadError}
    <p class="err">{loadError}</p>
  {/if}
</main>

<style>
  .print-page {
    min-height: 100vh;
    background: #f5f5f5;
    padding: 18px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 14px;
    font-family: 'Courier New', Courier, monospace;
    color: #111;
  }

  .print-toolbar {
    width: min(92vw, 360px);
    border: 1px solid #d1d5db;
    background: #fff;
    border-radius: 10px;
    padding: 14px 16px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
  }
  .print-toolbar h1 { margin: 0; font-size: 1rem; font-weight: 800; }
  .print-toolbar p { margin: 4px 0 0; font-size: 0.8125rem; color: #6b7280; }

  .print-btn {
    border: none;
    background: #111827;
    color: #fff;
    padding: 10px 14px;
    border-radius: 8px;
    font-weight: 700;
    cursor: pointer;
    font-family: inherit;
    font-size: 0.8125rem;
  }
  .print-btn:disabled { opacity: 0.45; cursor: not-allowed; }

  .err { color: #b91c1c; font-weight: 700; }

  .ticket {
    width: min(92vw, 360px);
    background: #fff;
    border: 1px solid #e5e7eb;
    padding: 18px;
    border-radius: 8px;
  }

  .ticket__head h1 { margin: 0 0 2px; font-size: 1.125rem; letter-spacing: 0.06em; }
  .ticket__ts { margin: 0 0 8px; font-size: 0.75rem; color: #6b7280; }

  .ticket__meta {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin: 14px 0;
    font-size: 0.75rem;
  }
  .meta-server { grid-column: 1 / -1; }
  .ticket__meta div { display: flex; flex-direction: column; gap: 2px; }
  .ticket__meta span { color: #9ca3af; text-transform: uppercase; font-size: 0.625rem; letter-spacing: 0.06em; }
  .ticket__meta strong { font-size: 0.875rem; }

  .ticket__items { list-style: none; margin: 0; padding: 0; }
  .ticket__items > li + li { margin-top: 14px; }

  .ticket__line { display: flex; gap: 8px; font-weight: 700; font-size: 1rem; }
  .qty { flex-shrink: 0; }

  /* Bold, slightly highlighted modifiers for kitchen legibility */
  .mods { list-style: none; margin: 4px 0 0 1.25rem; padding: 0; }
  .mod-item {
    font-size: 0.8125rem;
    font-weight: 800;
    color: #b91c1c;
    margin-bottom: 2px;
  }

  .line-note {
    margin: 4px 0 0;
    font-size: 0.6875rem;
    font-style: italic;
    color: #b45309;
    font-weight: 700;
  }

  .order-note { margin: 0; font-size: 0.8125rem; font-weight: 700; }
  .no-items { margin: 0; color: #6b7280; font-size: 0.875rem; }

  .ticket__foot { margin-top: 12px; }
  .copy { text-align: center; font-weight: 800; letter-spacing: 0.12em; font-size: 0.8125rem; margin: 0 0 4px; }
  .ticket__id { font-size: 0.625rem; color: #9ca3af; margin: 0; text-align: center; }

  @media print {
    .no-print { display: none !important; }
    .print-page { background: #fff; padding: 0; }
    .ticket { border: none; width: 100%; max-width: var(--kds-ticket-width); border-radius: 0; }
    /* Ensure modifiers print in red/bold even on B&W — bold is enough */
    .mod-item { font-weight: 800; }
  }
</style>
