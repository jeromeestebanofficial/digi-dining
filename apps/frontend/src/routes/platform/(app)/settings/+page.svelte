<script lang="ts">
  import { onMount } from 'svelte';
  import { platformService } from '$lib/services/platform.service';

  let openRouterApiKey = $state('');
  let settingsSaved = $state('');
  let settingsError = $state('');
  let loading = $state(true);
  let hasSavedKey = $state(false);
  let maskedKey = $state<string | null>(null);
  let selectedModel = $state('');
  let availableModels = $state<Array<{ id: string; label: string }>>([]);
  let saving = $state(false);

  onMount(async () => {
    try {
      const data = await platformService.getAiTextSettings();
      hasSavedKey = data.has_openrouter_api_key;
      maskedKey = data.masked_openrouter_api_key;
      selectedModel = data.selected_model;
      availableModels = data.available_models ?? [];
    } catch (e: unknown) {
      settingsError = (e as { message?: string })?.message ?? 'Failed to load settings.';
    } finally {
      loading = false;
    }
  });

  async function saveOpenRouterSettings() {
    saving = true;
    settingsError = '';
    settingsSaved = '';
    if (!selectedModel) {
      settingsError = 'Please select an AI model.';
      saving = false;
      return;
    }
    try {
      const payload = openRouterApiKey.trim();
      const data = await platformService.updateAiTextSettings(selectedModel, payload || undefined);
      hasSavedKey = data.has_openrouter_api_key;
      maskedKey = data.masked_openrouter_api_key;
      selectedModel = data.selected_model;
      availableModels = data.available_models ?? [];
      openRouterApiKey = '';
      settingsSaved = 'AI settings saved to database.';
      setTimeout(() => {
        settingsSaved = '';
      }, 2200);
    } catch (e: unknown) {
      settingsError = (e as { message?: string })?.message ?? 'Failed to save settings.';
    } finally {
      saving = false;
    }
  }
</script>

<svelte:head><title>Settings | DigiDining Platform</title></svelte:head>

<div class="page">
  <div class="page-header">
    <h1>Platform Settings</h1>
  </div>

  <section class="platform-settings-card">
    <div class="platform-settings-head">
      <h2>AI Text Processing Settings</h2>
      <p>Used by Feedback Description AI improve (translate to English + refine clarity and conciseness).</p>
    </div>
    {#if loading}
      <p class="platform-settings-note">Loading settings…</p>
    {:else}
      <p class="platform-settings-note">
        {#if hasSavedKey}
          Saved key: {maskedKey ?? 'configured'}
        {:else}
          No API key saved yet.
        {/if}
      </p>
    {/if}
    <div class="platform-settings-form">
      <label for="openrouter-api-key">OpenRouter API Key</label>
      <input
        id="openrouter-api-key"
        type="password"
        autocomplete="off"
        placeholder="sk-or-v1-..."
        bind:value={openRouterApiKey}
      />
      <label for="openrouter-model">Active Model</label>
      <select id="openrouter-model" bind:value={selectedModel} disabled={loading || saving}>
        {#each availableModels as model}
          <option value={model.id}>{model.label}</option>
        {/each}
      </select>
      <button type="button" onclick={() => void saveOpenRouterSettings()} disabled={saving || loading}>
        {saving ? 'Saving…' : 'Save API Key'}
      </button>
      {#if settingsSaved}
        <span class="platform-settings-ok">{settingsSaved}</span>
      {/if}
      {#if settingsError}
        <span class="platform-settings-err">{settingsError}</span>
      {/if}
    </div>
  </section>
</div>

<style>
  .page { display: flex; flex-direction: column; gap: 1.2rem; }
  .page-header { display: flex; align-items: center; gap: 1rem; }
  h1 { margin: 0; font-size: 1.45rem; font-weight: 700; }

  .platform-settings-card {
    background: #0f172a;
    border: 1px solid #1e293b;
    border-radius: 10px;
    padding: 1rem 1.1rem;
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
  }
  .platform-settings-head h2 {
    margin: 0;
    font-size: 1rem;
    color: #e2e8f0;
  }
  .platform-settings-head p {
    margin: 0.35rem 0 0;
    color: #94a3b8;
    font-size: 0.85rem;
  }
  .platform-settings-form {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    flex-wrap: wrap;
  }
  .platform-settings-form label {
    font-size: 0.82rem;
    color: #cbd5e1;
    font-weight: 600;
  }
  .platform-settings-form input {
    min-width: 280px;
    flex: 1;
    background: #020617;
    border: 1px solid #334155;
    color: #e2e8f0;
    border-radius: 8px;
    padding: 0.55rem 0.7rem;
  }
  .platform-settings-form select {
    min-width: 280px;
    flex: 1;
    background: #020617;
    border: 1px solid #334155;
    color: #e2e8f0;
    border-radius: 8px;
    padding: 0.55rem 0.7rem;
  }
  .platform-settings-form select:focus {
    outline: 2px solid rgba(34,211,238,0.35);
    outline-offset: 1px;
  }
  .platform-settings-form input:focus {
    outline: 2px solid rgba(34,211,238,0.35);
    outline-offset: 1px;
  }
  .platform-settings-form button {
    background: #22d3ee;
    color: #0f172a;
    border: none;
    border-radius: 8px;
    font-weight: 700;
    padding: 0.55rem 0.85rem;
    cursor: pointer;
  }
  .platform-settings-form button:hover {
    background: #67e8f9;
  }
  .platform-settings-ok {
    color: #34d399;
    font-size: 0.82rem;
    font-weight: 600;
  }
  .platform-settings-note {
    margin: 0;
    color: #94a3b8;
    font-size: 0.83rem;
    font-weight: 600;
  }
  .platform-settings-err {
    color: #fca5a5;
    font-size: 0.82rem;
    font-weight: 600;
  }
</style>
