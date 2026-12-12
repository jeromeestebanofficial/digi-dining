<script lang="ts">
  import { onMount } from 'svelte';
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import { platformService, type PlatformFeedbackReport } from '$lib/services/platform.service';

  let report = $state<PlatformFeedbackReport | null>(null);
  let loading = $state(true);
  let error = $state('');
  let saving = $state(false);

  async function load() {
    const id = $page.params.id ?? '';
    if (!id) {
      error = 'Missing report id.';
      loading = false;
      return;
    }
    loading = true;
    error = '';
    try {
      const res = await platformService.showFeedbackReport(id);
      report = res.data ?? null;
    } catch (e) {
      error = (e as Error).message;
      report = null;
    } finally {
      loading = false;
    }
  }

  function metaJson(): string {
    if (!report?.metadata) return '—';
    try {
      return JSON.stringify(report.metadata, null, 2);
    } catch {
      return String(report.metadata);
    }
  }

  async function updateStatus(status: 'new' | 'resolved') {
    if (!report || saving) return;
    saving = true;
    error = '';
    try {
      const res = await platformService.resolveFeedbackReport(report.id, status);
      report = res.data ?? report;
    } catch (e) {
      error = (e as Error).message;
    } finally {
      saving = false;
    }
  }

  onMount(() => void load());
</script>

<svelte:head><title>Feedback report | DigiDining Platform</title></svelte:head>

<div class="toolbar">
  <button type="button" onclick={() => goto('/platform/feedback-reports')}>← Back to list</button>
  {#if report}
    {#if report.status === 'resolved'}
      <button type="button" class="primary" disabled={saving} onclick={() => void updateStatus('new')}>
        {saving ? 'Updating…' : 'Mark as new'}
      </button>
    {:else}
      <button type="button" class="primary" disabled={saving} onclick={() => void updateStatus('resolved')}>
        {saving ? 'Updating…' : 'Mark as resolved'}
      </button>
    {/if}
  {/if}
</div>

{#if loading}
  <p class="muted">Loading…</p>
{:else if error}
  <p class="error">{error}</p>
{:else if report}
  <h1>Report detail</h1>

  <dl class="kv">
    <dt>Tenant</dt>
    <dd>{report.tenant?.name ?? report.tenant_id}</dd>
    <dt>Subdomain</dt>
    <dd class="mono">{report.tenant?.subdomain ?? '—'}</dd>
    <dt>Status</dt>
    <dd><span class="pill soft">{report.status}</span></dd>
    <dt>Type</dt>
    <dd><span class="pill">{report.type}</span></dd>
    <dt>Severity</dt>
    <dd>{report.severity ?? '—'}</dd>
    <dt>Submitted</dt>
    <dd>{new Date(report.created_at).toLocaleString()}</dd>
    <dt>Report ID</dt>
    <dd class="mono">{report.id}</dd>
  </dl>

  <h2>Description</h2>
  <p class="desc">{report.description}</p>

  <h2>Captured data</h2>
  <pre>{metaJson()}</pre>
{/if}

<style>
  .toolbar {
    margin-bottom: 1rem;
    display: flex;
    gap: 0.5rem;
    align-items: center;
  }
  h1 {
    margin: 0 0 1rem;
    font-size: 1.5rem;
  }
  h2 {
    margin: 1.2rem 0 0.4rem;
    font-size: 0.8rem;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: #94a3b8;
  }
  .kv {
    display: grid;
    grid-template-columns: 140px 1fr;
    gap: 0.5rem 1rem;
    margin: 0 0 1rem;
    font-size: 0.9rem;
    color: #e4e7ec;
  }
  .kv dt {
    margin: 0;
    color: #94a3b8;
    font-weight: 600;
  }
  .kv dd {
    margin: 0;
  }
  .mono {
    font-family: ui-monospace, Menlo, monospace;
    font-size: 0.82rem;
    word-break: break-all;
  }
  .desc {
    margin: 0;
    white-space: pre-wrap;
    line-height: 1.5;
    color: #e4e7ec;
  }
  pre {
    background: #0b1220;
    border: 1px solid #1e293b;
    border-radius: 6px;
    padding: 0.8rem;
    font-size: 0.78rem;
    color: #e4e7ec;
    max-height: 420px;
    overflow: auto;
    margin: 0;
  }
  .muted {
    color: #94a3b8;
  }
  .error {
    color: #fecaca;
  }
  .pill {
    font-size: 0.7rem;
    padding: 2px 8px;
    border-radius: 99px;
    text-transform: uppercase;
    background: #334155;
    color: #e4e7ec;
  }
  .pill.soft {
    text-transform: none;
    background: #1e293b;
  }
  button {
    background: #1e293b;
    color: #e4e7ec;
    border: 1px solid #334155;
    padding: 0.45rem 0.9rem;
    border-radius: 6px;
    cursor: pointer;
    font-size: 0.85rem;
  }
  button:hover {
    filter: brightness(1.1);
  }
  button.primary {
    background: #22d3ee;
    color: #0b1220;
    border-color: #22d3ee;
    font-weight: 600;
  }
  button:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }
</style>
