<!--
  ConflictResolver — user-driven conflict resolution for an outbox op
  that the server rejected with a version conflict.

  Three resolution paths:
    1. Keep mine  → resets op to pending, triggers a push.
    2. Use server → discards the local op (server version is already in cache
                    from the reconcileConflict call that wrote it there).
    3. Edit & save → opens an editable JSON form (owner only); on confirm the
                     edited body replaces the outbox op's body and retries.
-->
<script lang="ts">
  import { db, type OutboxOp } from '$lib/offline/db';
  import { triggerDrain } from '$lib/offline/sync/engine';
  import { currentUser } from '$lib/stores/auth.store';

  let { op, onClose, onResolved }: {
    op: OutboxOp;
    onClose: () => void;
    onResolved?: () => void;
  } = $props();

  let mode: 'pick' | 'edit' = $state('pick');
  let editBody = $state('');
  let editError = $state('');
  let saving = $state(false);

  const isOwner = $derived($currentUser?.role === 'owner');

  function entityLabel(entity: string): string {
    switch (entity) {
      case 'order':         return 'order';
      case 'payment':       return 'payment';
      case 'table_session': return 'table session';
      case 'kds':           return 'kitchen ticket';
      case 'inventory':     return 'inventory item';
      default:              return entity;
    }
  }

  function fmtTime(ms: number): string {
    return new Date(ms).toLocaleString(undefined, {
      month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
    });
  }

  function openEdit() {
    editBody = JSON.stringify(op.body, null, 2);
    editError = '';
    mode = 'edit';
  }

  async function keepMine() {
    if (op.id === undefined) return;
    saving = true;
    try {
      await db.outbox.update(op.id, {
        status: 'pending',
        attempts: 0,
        next_attempt_at: Date.now(),
        last_error: undefined,
      });
      triggerDrain('conflict:keep-mine');
      onResolved?.();
      onClose();
    } finally {
      saving = false;
    }
  }

  async function useServer() {
    if (op.id === undefined) return;
    saving = true;
    try {
      // Server version is already in the local cache (written by reconcileConflict).
      // Discard the local op so it doesn't retry.
      await db.outbox.delete(op.id);
      onResolved?.();
      onClose();
    } finally {
      saving = false;
    }
  }

  async function saveEdited() {
    if (op.id === undefined) return;
    editError = '';
    let parsed: unknown;
    try {
      parsed = JSON.parse(editBody);
    } catch (e) {
      editError = 'Invalid JSON — please fix the formatting before saving.';
      return;
    }
    saving = true;
    try {
      await db.outbox.update(op.id, {
        body: parsed,
        status: 'pending',
        attempts: 0,
        next_attempt_at: Date.now(),
        last_error: undefined,
      });
      triggerDrain('conflict:edited');
      onResolved?.();
      onClose();
    } finally {
      saving = false;
    }
  }
</script>

<div class="backdrop" onclick={onClose} role="presentation"></div>

<div class="modal" role="dialog" aria-label="Resolve sync conflict" aria-modal="true">
  <header class="modal-head">
    <div>
      <span class="kicker">Sync conflict</span>
      <h2 class="modal-title">How should we resolve this?</h2>
    </div>
    <button class="close-btn" type="button" onclick={onClose} aria-label="Close">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
        <path d="M18 6L6 18M6 6l12 12"/>
      </svg>
    </button>
  </header>

  <div class="modal-body">
    <div class="conflict-info">
      <div class="conflict-icon">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0zM12 9v4M12 17h.01"/>
        </svg>
      </div>
      <div>
        <p class="conflict-desc">
          Your <strong>{entityLabel(op.entity)}</strong> change from
          <strong>{fmtTime(op.created_at)}</strong> conflicted with a change
          made on another device. Choose how to proceed:
        </p>
        {#if op.last_error}
          <p class="conflict-err">{op.last_error}</p>
        {/if}
      </div>
    </div>

    {#if mode === 'pick'}
      <div class="options">
        <!-- Option A: Keep mine -->
        <button class="option-card" type="button" onclick={keepMine} disabled={saving}>
          <div class="option-icon option-icon--blue">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
            </svg>
          </div>
          <div>
            <div class="option-label">Keep my version</div>
            <div class="option-sub">Push your local change again and overwrite the server version.</div>
          </div>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 18l6-6-6-6"/>
          </svg>
        </button>

        <!-- Option B: Use server -->
        <button class="option-card" type="button" onclick={useServer} disabled={saving}>
          <div class="option-icon option-icon--green">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 11.08V12a10 10 0 11-5.93-9.14M22 4L12 14.01l-3-3"/>
            </svg>
          </div>
          <div>
            <div class="option-label">Use server version</div>
            <div class="option-sub">Discard your local change and keep what's already saved on the server.</div>
          </div>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 18l6-6-6-6"/>
          </svg>
        </button>

        <!-- Option C: Edit (owner only) -->
        {#if isOwner}
          <button class="option-card" type="button" onclick={openEdit} disabled={saving}>
            <div class="option-icon option-icon--purple">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#7c3aed" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
              </svg>
            </div>
            <div>
              <div class="option-label">Edit before saving</div>
              <div class="option-sub">Manually review and adjust the payload before pushing to the server.</div>
            </div>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 18l6-6-6-6"/>
            </svg>
          </button>
        {/if}
      </div>

    {:else}
      <!-- Edit mode -->
      <div class="edit-section">
        <label class="edit-label" for="edit-body">
          Edit payload — changes will be pushed to the server when you confirm.
        </label>
        <textarea
          id="edit-body"
          class="edit-textarea"
          class:edit-textarea--error={!!editError}
          bind:value={editBody}
          rows="12"
          spellcheck="false"
          autocomplete="off"
        ></textarea>
        {#if editError}
          <p class="edit-err">{editError}</p>
        {/if}
      </div>
    {/if}
  </div>

  <footer class="modal-foot">
    {#if mode === 'edit'}
      <button class="btn-primary" type="button" onclick={saveEdited} disabled={saving}>
        {saving ? 'Saving…' : 'Confirm & push'}
      </button>
      <button class="btn-ghost" type="button" onclick={() => (mode = 'pick')}>
        Back
      </button>
    {:else}
      <button class="btn-ghost" type="button" onclick={onClose}>Cancel</button>
    {/if}
  </footer>
</div>

<style>
  .backdrop {
    position: fixed; inset: 0;
    background: rgba(0,0,0,0.45);
    backdrop-filter: blur(2px);
    z-index: 80;
  }

  .modal {
    position: fixed;
    top: 50%; left: 50%;
    transform: translate(-50%, -50%);
    width: min(560px, 96vw);
    background: white;
    border-radius: 20px;
    box-shadow: 0 24px 64px rgba(0,0,0,0.18);
    z-index: 81;
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }

  .modal-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    padding: 20px 22px 16px;
    border-bottom: 1px solid var(--color-stroke-sand, #e5e7eb);
  }
  .kicker { font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.1em; color: #d97706; display: block; margin-bottom: 2px; }
  .modal-title { margin: 0; font-size: 17px; font-weight: 900; letter-spacing: -0.02em; color: var(--color-text-ink, #1a1a1a); }
  .close-btn { background: none; border: none; cursor: pointer; padding: 4px; color: var(--color-text-pebble, #6b7280); border-radius: 8px; display: flex; transition: background 0.13s; }
  .close-btn:hover { background: var(--color-field-mist, #f3f4f6); }

  .modal-body { padding: 18px 22px; display: flex; flex-direction: column; gap: 16px; overflow-y: auto; max-height: 65vh; }

  .conflict-info { display: flex; gap: 12px; align-items: flex-start; background: #fffbeb; border: 1px solid #fde68a; border-radius: 12px; padding: 14px; }
  .conflict-icon { flex-shrink: 0; margin-top: 2px; }
  .conflict-desc { margin: 0 0 6px; font-size: 13px; font-weight: 600; color: #92400e; line-height: 1.5; }
  .conflict-err { margin: 0; font-size: 12px; font-weight: 600; color: #d97706; }

  .options { display: flex; flex-direction: column; gap: 8px; }

  .option-card {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px 16px;
    background: white;
    border: 1.5px solid var(--color-stroke-sand, #e5e7eb);
    border-radius: 14px;
    cursor: pointer;
    text-align: left;
    transition: border-color 0.13s, background 0.13s;
    font-family: inherit;
  }
  .option-card:hover:not(:disabled) { background: #fafafa; border-color: #9ca3af; }
  .option-card:disabled { opacity: 0.55; cursor: not-allowed; }

  .option-icon {
    width: 38px; height: 38px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
  }
  .option-icon--blue   { background: #eff6ff; }
  .option-icon--green  { background: #f0fdf4; }
  .option-icon--purple { background: #f5f3ff; }

  .option-label { font-size: 13px; font-weight: 800; color: var(--color-text-ink, #1a1a1a); margin-bottom: 3px; }
  .option-sub   { font-size: 12px; font-weight: 600; color: var(--color-text-pebble, #6b7280); line-height: 1.4; }

  .edit-section { display: flex; flex-direction: column; gap: 8px; }
  .edit-label { font-size: 12px; font-weight: 700; color: var(--color-text-pebble, #6b7280); }
  .edit-textarea {
    width: 100%; box-sizing: border-box;
    font-family: ui-monospace, Menlo, Consolas, monospace;
    font-size: 12px; line-height: 1.6;
    padding: 12px; border-radius: 10px;
    border: 1.5px solid var(--color-stroke-sand, #e5e7eb);
    background: var(--color-field-mist, #f8f7f4);
    color: var(--color-text-ink, #1a1a1a);
    resize: vertical; outline: none;
    transition: border-color 0.15s;
  }
  .edit-textarea:focus { border-color: #e34234; background: white; }
  .edit-textarea--error { border-color: #dc2626; }
  .edit-err { margin: 0; font-size: 12px; font-weight: 700; color: #dc2626; }

  .modal-foot { display: flex; align-items: center; gap: 8px; padding: 14px 22px; border-top: 1px solid var(--color-stroke-sand, #e5e7eb); background: #fafafa; }

  .btn-primary { padding: 9px 20px; background: #e34234; color: white; border: none; border-radius: 10px; font-family: inherit; font-size: 12px; font-weight: 800; cursor: pointer; transition: background 0.13s; }
  .btn-primary:hover:not(:disabled) { background: #cf3a2e; }
  .btn-primary:disabled { opacity: 0.55; cursor: not-allowed; }

  .btn-ghost { padding: 9px 16px; background: none; border: none; font-family: inherit; font-size: 12px; font-weight: 700; color: var(--color-text-pebble, #6b7280); cursor: pointer; border-radius: 8px; transition: background 0.13s; }
  .btn-ghost:hover { background: var(--color-field-mist, #f3f4f6); color: var(--color-text-ink, #1a1a1a); }
</style>
