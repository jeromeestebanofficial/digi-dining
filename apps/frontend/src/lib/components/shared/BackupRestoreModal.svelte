<script lang="ts">
  import { exportEncryptedBackup, importEncryptedBackup } from '$lib/offline/backup';

  let { open = $bindable(false) } = $props();

  type Mode = 'idle' | 'export' | 'import';
  let mode = $state<Mode>('idle');
  let password = $state('');
  let confirmPassword = $state('');
  let selectedFile = $state<File | null>(null);
  let busy = $state(false);
  let message = $state<{ type: 'success' | 'error'; text: string } | null>(null);

  function close() {
    open = false;
    reset();
  }

  function reset() {
    mode = 'idle';
    password = '';
    confirmPassword = '';
    selectedFile = null;
    message = null;
    busy = false;
  }

  function onFileChange(e: Event) {
    const input = e.target as HTMLInputElement;
    selectedFile = input.files?.[0] ?? null;
  }

  async function handleExport() {
    if (!password) { message = { type: 'error', text: 'Enter a backup password.' }; return; }
    busy = true; message = null;
    try {
      const blob = await exportEncryptedBackup(password);
      const url  = URL.createObjectURL(blob);
      const a    = document.createElement('a');
      a.href     = url;
      a.download = `digidining-backup-${new Date().toISOString().slice(0, 10)}.ddb`;
      a.click();
      URL.revokeObjectURL(url);
      message = { type: 'success', text: 'Backup downloaded successfully.' };
    } catch {
      message = { type: 'error', text: 'Export failed. Please try again.' };
    } finally {
      busy = false;
    }
  }

  async function handleImport() {
    if (!selectedFile) { message = { type: 'error', text: 'Select a backup file.' }; return; }
    if (!password)     { message = { type: 'error', text: 'Enter the backup password.' }; return; }
    busy = true; message = null;
    try {
      await importEncryptedBackup(selectedFile, password);
      message = { type: 'success', text: 'Backup restored. Reload the app to see your data.' };
    } catch {
      message = { type: 'error', text: 'Import failed. Wrong password or corrupted file.' };
    } finally {
      busy = false;
    }
  }
</script>

{#if open}
  <!-- svelte-ignore a11y_click_events_have_key_events -->
  <!-- svelte-ignore a11y_no_static_element_interactions -->
  <div class="backdrop" onclick={close}>
    <div class="modal" onclick={(e) => e.stopPropagation()} role="dialog" aria-modal="true" aria-labelledby="bkp-title">
      <button class="close-btn" onclick={close} aria-label="Close">×</button>
      <h2 id="bkp-title" class="title">Backup &amp; Restore</h2>
      <p class="subtitle">Export or import an encrypted offline backup of all local data.</p>

      {#if mode === 'idle'}
        <div class="btn-group">
          <button class="action-btn" onclick={() => { mode = 'export'; message = null; }}>Export backup</button>
          <button class="action-btn action-btn-outline" onclick={() => { mode = 'import'; message = null; }}>Restore backup</button>
        </div>

      {:else if mode === 'export'}
        <form onsubmit={(e) => { e.preventDefault(); void handleExport(); }}>
          <label class="field-label" for="bkp-pw-export">Backup password</label>
          <input
            id="bkp-pw-export"
            class="field-input"
            type="password"
            bind:value={password}
            placeholder="Choose a strong password"
            autocomplete="new-password"
            disabled={busy}
          />
          <p class="hint">You will need this password to restore the backup.</p>
          <div class="btn-row">
            <button type="button" class="action-btn action-btn-outline" onclick={() => { mode = 'idle'; message = null; }} disabled={busy}>Back</button>
            <button type="submit" class="action-btn" disabled={busy || !password}>
              {busy ? 'Exporting…' : 'Download backup'}
            </button>
          </div>
        </form>

      {:else}
        <form onsubmit={(e) => { e.preventDefault(); void handleImport(); }}>
          <label class="field-label" for="bkp-file">Backup file (.ddb)</label>
          <input
            id="bkp-file"
            class="field-input"
            type="file"
            accept=".ddb,application/octet-stream"
            onchange={onFileChange}
            disabled={busy}
          />
          <label class="field-label" for="bkp-pw-import">Backup password</label>
          <input
            id="bkp-pw-import"
            class="field-input"
            type="password"
            bind:value={password}
            placeholder="Password used when exporting"
            autocomplete="current-password"
            disabled={busy}
          />
          <p class="hint warn">This will merge all restored records into the current database.</p>
          <div class="btn-row">
            <button type="button" class="action-btn action-btn-outline" onclick={() => { mode = 'idle'; message = null; }} disabled={busy}>Back</button>
            <button type="submit" class="action-btn action-btn-danger" disabled={busy || !selectedFile || !password}>
              {busy ? 'Restoring…' : 'Restore backup'}
            </button>
          </div>
        </form>
      {/if}

      {#if message}
        <p class="msg msg-{message.type}">{message.text}</p>
      {/if}
    </div>
  </div>
{/if}

<style>
  .backdrop {
    position: fixed; inset: 0;
    background: rgba(0,0,0,0.45);
    z-index: 200;
    display: flex; align-items: center; justify-content: center;
    padding: 16px;
  }
  .modal {
    background: #fff;
    border-radius: 16px;
    padding: 28px 24px 24px;
    max-width: 420px;
    width: 100%;
    position: relative;
    box-shadow: 0 20px 60px rgba(0,0,0,0.2);
  }
  .close-btn {
    position: absolute; top: 12px; right: 16px;
    background: none; border: none; cursor: pointer;
    font-size: 22px; color: #9ca3af; line-height: 1;
  }
  .close-btn:hover { color: #374151; }
  .title { margin: 0 0 4px; font-size: 18px; font-weight: 700; color: #111827; }
  .subtitle { margin: 0 0 20px; font-size: 13px; color: #6b7280; }
  .btn-group { display: flex; gap: 10px; flex-direction: column; }
  .action-btn {
    width: 100%;
    padding: 11px 16px;
    border-radius: 10px;
    font-size: 14px; font-weight: 600;
    cursor: pointer; font-family: inherit;
    border: none;
    background: #1d4ed8; color: #fff;
    transition: background 0.15s;
  }
  .action-btn:hover:not(:disabled) { background: #1e40af; }
  .action-btn:disabled { opacity: 0.5; cursor: not-allowed; }
  .action-btn-outline { background: transparent; border: 1.5px solid #d1d5db; color: #374151; }
  .action-btn-outline:hover:not(:disabled) { background: #f3f4f6; }
  .action-btn-danger { background: #dc2626; }
  .action-btn-danger:hover:not(:disabled) { background: #b91c1c; }
  .field-label { display: block; font-size: 12px; font-weight: 600; color: #374151; margin: 14px 0 4px; }
  .field-input {
    width: 100%; padding: 9px 12px;
    border: 1.5px solid #d1d5db; border-radius: 8px;
    font-size: 14px; font-family: inherit; box-sizing: border-box;
  }
  .field-input:focus { outline: none; border-color: #1d4ed8; }
  .hint { font-size: 12px; color: #9ca3af; margin: 4px 0 0; }
  .warn { color: #b45309; }
  .btn-row { display: flex; gap: 10px; margin-top: 18px; }
  .btn-row .action-btn { flex: 1; }
  .msg { margin: 14px 0 0; padding: 10px 12px; border-radius: 8px; font-size: 13px; font-weight: 600; }
  .msg-success { background: #dcfce7; color: #15803d; }
  .msg-error   { background: #fee2e2; color: #b91c1c; }
</style>
