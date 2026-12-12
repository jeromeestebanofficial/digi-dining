<script lang="ts">
  import { onMount } from 'svelte';
  import { fly, fade } from 'svelte/transition';
  import { goto } from '$app/navigation';
  import { currentUser } from '$lib/stores/auth.store';
  import { authService } from '$lib/services/auth.service';
  import CountrySelect from '$lib/components/ui/CountrySelect.svelte';

  // ── State ───────────────────────────────────────────────────────
  let loading   = true;
  let saving    = false;
  let isEditing = false;
  let error     = '';
  let success   = '';

  // Editable fields
  let name      = '';
  let phone     = '';
  let job_title = '';
  let bio       = '';
  let city      = '';
  let country   = '';
  let location  = '';

  // Snapshot for cancel revert
  let orig = { name: '', phone: '', job_title: '', bio: '', city: '', country: '' };

  // Read-only display
  let email         = '';
  let role          = '';
  let roleDisplay   = '';
  let tenantName    = '';
  let emailVerified = false;
  let memberSince   = '';
  let isActive      = true;

  // ── Helpers ─────────────────────────────────────────────────────
  function initials(n: string): string {
    return n.split(' ').filter(Boolean).map(w => w[0]).join('').toUpperCase().slice(0, 2) || 'U';
  }

  function formatDate(iso: string | null | undefined): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
  }

  function avatarGradient(n: string): string {
    const g = [
      'linear-gradient(135deg,#E34234,#ff8c69)',
      'linear-gradient(135deg,#2E5A47,#4ea87a)',
      'linear-gradient(135deg,#2563eb,#6d93f8)',
      'linear-gradient(135deg,#d97706,#fbbf24)',
      'linear-gradient(135deg,#7c3aed,#a78bfa)',
    ];
    return g[(n.charCodeAt(0) || 0) % g.length];
  }

  function parseLocation(value: string | null | undefined): { city: string; country: string } {
    const raw = (value ?? '').trim();
    if (!raw) return { city: '', country: '' };
    const parts = raw.split(',').map((part) => part.trim()).filter(Boolean);
    const possibleCountry = (parts[parts.length - 1] ?? '').toUpperCase();
    if (parts.length >= 2 && /^[A-Z]{2}$/.test(possibleCountry)) {
      return { city: parts.slice(0, -1).join(', '), country: possibleCountry };
    }
    return { city: raw, country: '' };
  }

  function formatLocation(cityValue: string, countryValue: string): string {
    return [cityValue.trim(), countryValue.trim().toUpperCase()].filter(Boolean).join(', ');
  }

  // ── Profile strength (ring SVG) ─────────────────────────────────
  const RING_R  = 36;
  const RING_C  = +(2 * Math.PI * RING_R).toFixed(2); // ≈ 226.19

  $: strength = (() => {
    let s = 20;
    if (name.trim().split(' ').filter(Boolean).length >= 2) s += 20;
    if (phone?.trim())     s += 20;
    if (emailVerified)     s += 20;
    if (job_title?.trim()) s += 10;
    if (bio?.trim())       s += 10;
    return s;
  })();

  $: location = formatLocation(city, country);

  $: dashArray = `${+((strength / 100) * RING_C).toFixed(2)} ${RING_C}`;
  $: ringColor = strength >= 100 ? '#16a34a' : strength >= 60 ? '#E34234' : '#d97706';
  $: strengthMsg =
    strength < 50  ? 'Just getting started' :
    strength < 80  ? 'Looking good' :
    strength < 100 ? 'Almost there' :
    'Complete!';

  // ── Load ────────────────────────────────────────────────────────
  onMount(async () => {
    const stored = $currentUser;
    if (stored) {
      name        = stored.name         ?? '';
      phone       = stored.phone        ?? '';
      job_title   = stored.job_title    ?? '';
      bio         = stored.bio          ?? '';
      ({ city, country } = parseLocation(stored.location));
      email       = stored.email        ?? '';
      role        = (stored.role as unknown as string) ?? '';
      roleDisplay = stored.role_display ?? role;
      tenantName  = stored.tenant_name  ?? '';
      emailVerified = !!stored.email_verified_at;
      memberSince = formatDate(stored.created_at ?? null);
      isActive    = stored.is_active ?? true;
      orig = { name, phone, job_title, bio, city, country };
    }

    try {
      const res = await authService.getProfile();
      const u   = res.data;
      name        = u.name          ?? '';
      phone       = u.phone         ?? '';
      job_title   = u.job_title     ?? '';
      bio         = u.bio           ?? '';
      ({ city, country } = parseLocation(u.location));
      email       = u.email         ?? '';
      role        = (u.role as unknown as string) ?? '';
      roleDisplay = u.role_display  ?? role;
      tenantName  = u.tenant_name   ?? '';
      emailVerified = !!u.email_verified_at;
      memberSince = formatDate(u.created_at ?? null);
      isActive    = u.is_active ?? true;
      orig = { name, phone, job_title, bio, city, country };
    } catch (e: any) {
      error = e?.message ?? 'Failed to load profile.';
    } finally {
      loading = false;
    }
  });

  // ── Actions ─────────────────────────────────────────────────────
  function startEditing() { isEditing = true; error = ''; success = ''; }

  function cancelEditing() {
    name = orig.name; phone = orig.phone;
    job_title = orig.job_title; bio = orig.bio; city = orig.city; country = orig.country;
    isEditing = false; error = '';
  }

  async function saveProfile() {
    if (!name.trim()) { error = 'Full name is required.'; return; }
    saving = true; error = ''; success = '';
    try {
      const res = await authService.updateProfile({
        name:      name.trim(),
        phone:     phone.trim()     || null,
        job_title: job_title.trim() || null,
        bio:       bio.trim()       || null,
        location:  formatLocation(city, country) || null,
      });
      const u = res.data;
      name      = u.name      ?? name;
      phone     = u.phone     ?? '';
      job_title = u.job_title ?? '';
      bio       = u.bio       ?? '';
      ({ city, country } = parseLocation(u.location));
      orig = { name, phone, job_title, bio, city, country };
      currentUser.update(prev =>
        prev ? { ...prev, name: u.name, phone: u.phone, job_title: u.job_title, bio: u.bio, location: u.location } : prev
      );
      success   = 'Profile updated successfully.';
      isEditing = false;
    } catch (e: any) {
      error = e?.message ?? 'Failed to save profile.';
    } finally {
      saving = false;
    }
  }
</script>

<svelte:head>
  <title>Account Settings | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
  <div class="page">

  <!-- ── Skeleton ─────────────────────────────────────────────── -->
  {#if loading}
    <div class="sk-grid" in:fade>
      <div class="sk-side">
        <div class="sk-card">
          <div class="sk sk-avatar"></div>
          <div class="sk sk-h20" style="width:160px;margin:12px auto 8px"></div>
          <div class="sk sk-h14" style="width:90px;margin:0 auto 20px"></div>
          {#each [80,65,72,55] as w}
            <div class="sk sk-h12" style="width:{w}%;margin-bottom:10px"></div>
          {/each}
        </div>
        <div class="sk-card" style="display:flex;flex-direction:column;align-items:center;gap:12px;padding:24px">
          <div class="sk sk-ring"></div>
          <div class="sk sk-h14" style="width:110px"></div>
          {#each [85,70,60] as w}
            <div class="sk sk-h12" style="width:{w}%"></div>
          {/each}
        </div>
      </div>
      <div class="sk-main">
        {#each [3,2,4] as cols, si}
          <div class="sk-card">
            <div class="sk sk-h16" style="width:180px;margin-bottom:6px"></div>
            <div class="sk sk-h12" style="width:220px;margin-bottom:20px"></div>
            <div class="sk-fgrid">
              {#each Array(cols) as _, fi}
                <div class="sk sk-field" class:sk-full={si === 0 && fi === 0}></div>
              {/each}
            </div>
          </div>
        {/each}
      </div>
    </div>

  <!-- ── Loaded ─────────────────────────────────────────────────── -->
  {:else}
  <div class="grid" in:fly={{ y: 20, duration: 350 }}>

    <!-- ── Sidebar ───────────────────────────────── -->
    <aside class="sidebar">

      <!-- Profile card -->
      <div class="card avatar-card">
        <div class="avatar-wrap">
          <div class="avatar" style="background:{avatarGradient(name)}">{initials(name)}</div>
          {#if emailVerified}
            <div class="avatar-check" title="Email verified">
              <svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"><polyline points="20 6 9 17 4 12"/></svg>
            </div>
          {/if}
        </div>
        <h2 class="avatar-name">{name || '—'}</h2>
        {#if job_title}
          <p class="avatar-title">{job_title}</p>
        {/if}
        <span class="role-badge role-{role}">{roleDisplay || role || 'User'}</span>

        <div class="divider-soft"></div>

        <dl class="meta-list">
          <div class="meta-row">
            <dt>
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
              Email
            </dt>
            <dd class="meta-email">{email}</dd>
          </div>
          {#if tenantName}
          <div class="meta-row">
            <dt>
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/></svg>
              Business
            </dt>
            <dd>{tenantName}</dd>
          </div>
          {/if}
          {#if location}
          <div class="meta-row">
            <dt>
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
              Location
            </dt>
            <dd>{location}</dd>
          </div>
          {/if}
          <div class="meta-row">
            <dt>
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
              Member Since
            </dt>
            <dd>{memberSince}</dd>
          </div>
          <div class="meta-row">
            <dt>
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
              Email Status
            </dt>
            <dd>
              {#if emailVerified}
                <span class="badge-ok">Verified</span>
              {:else}
                <span class="badge-warn">Unverified</span>
              {/if}
            </dd>
          </div>
        </dl>
      </div>

      <!-- Strength card -->
      <div class="card strength-card">
        <p class="strength-eyebrow">Profile Strength</p>
        <div class="ring-wrap">
          <svg viewBox="0 0 100 100" class="ring-svg" aria-label="{strength}% profile complete">
            <!-- Track -->
            <circle cx="50" cy="50" r="{RING_R}" fill="none"
              stroke="var(--color-stroke-sand)" stroke-width="8"/>
            <!-- Fill -->
            <circle cx="50" cy="50" r="{RING_R}" fill="none"
              stroke="{ringColor}"
              stroke-width="8"
              stroke-dasharray="{dashArray}"
              stroke-linecap="round"
              transform="rotate(-90 50 50)"
              style="transition: stroke-dasharray 0.55s ease, stroke 0.4s ease;"/>
          </svg>
          <div class="ring-center">
            <span class="ring-pct">{strength}%</span>
          </div>
        </div>
        <p class="strength-label">{strengthMsg}</p>
        {#if strength < 100}
          <ul class="strength-tips">
            {#if name.trim().split(' ').filter(Boolean).length < 2}
              <li>Add first &amp; last name</li>
            {/if}
            {#if !phone?.trim()}<li>Add a phone number</li>{/if}
            {#if !emailVerified}<li>Verify your email</li>{/if}
            {#if !job_title?.trim()}<li>Add your job title</li>{/if}
            {#if !bio?.trim()}<li>Write a short bio</li>{/if}
          </ul>
        {:else}
          <p class="strength-done">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
            Your profile is complete!
          </p>
        {/if}
      </div>

    </aside>

    <!-- ── Main ──────────────────────────────────── -->
    <main class="main">

      <header class="page-header">
        <div>
          <p class="kicker">Settings</p>
          <h1>Account Profile</h1>
        </div>
        <div class="header-actions">
          {#if isEditing}
            <button class="btn-ghost" on:click={cancelEditing} disabled={saving}>Cancel</button>
            <button class="btn-save" on:click={saveProfile} disabled={saving || !name.trim()}>
              {#if saving}
                <svg class="spin" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 12a9 9 0 11-6.219-8.56"/></svg>
                Saving…
              {:else}
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                Save Changes
              {/if}
            </button>
          {:else}
            <button class="btn-edit" on:click={startEditing}>
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
              Edit Profile
            </button>
          {/if}
        </div>
      </header>

      <!-- Feedback -->
      {#if error}
        <div class="banner banner-error" in:fly={{ y: -6, duration: 200 }}>
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
          {error}
        </div>
      {/if}
      {#if success}
        <div class="banner banner-success" in:fly={{ y: -6, duration: 200 }}>
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
          {success}
        </div>
      {/if}

      <!-- ── Personal Information ─────────────────── -->
      <div class="section-card" class:section-editing={isEditing}>
        <div class="section-head">
          <div class="section-icon">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          </div>
          <div>
            <h2 class="section-title">Personal Information</h2>
            <p class="section-sub">Your name, title, and bio</p>
          </div>
        </div>
        <div class="form-grid">
          <div class="field col-full">
            <label for="f-name">Full Name <span class="f-req">*</span></label>
            <input id="f-name" type="text" bind:value={name}
              readonly={!isEditing} class:f-active={isEditing}
              placeholder={isEditing ? 'First and last name' : '—'} />
          </div>
          <div class="field col-half">
            <label for="f-title">Job Title</label>
            <input id="f-title" type="text" bind:value={job_title}
              readonly={!isEditing} class:f-active={isEditing}
              placeholder={isEditing ? 'e.g. Operations Manager' : '—'} />
          </div>
          <div class="field col-half field-cs">
            <label>Date of Birth <span class="cs-pill">Soon</span></label>
            <input type="text" value="" readonly placeholder="—" />
          </div>
          <div class="field col-full">
            <label for="f-bio">Bio <span class="f-opt">optional</span></label>
            {#if isEditing}
              <textarea id="f-bio" bind:value={bio} class="f-textarea"
                placeholder="A short description about yourself…"
                maxlength="500" rows="3"></textarea>
              <p class="char-count">{bio.length}/500</p>
            {:else}
              <div class="f-static f-multi">{bio || '—'}</div>
            {/if}
          </div>
        </div>
      </div>

      <!-- ── Contact Details ─────────────────────── -->
      <div class="section-card" class:section-editing={isEditing}>
        <div class="section-head">
          <div class="section-icon">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07A19.5 19.5 0 013.07 9.8a19.79 19.79 0 01-3.07-8.67A2 2 0 012 0h3a2 2 0 012 1.72c.127.96.361 1.903.7 2.81a2 2 0 01-.45 2.11L6.91 7.91a16 16 0 006.16 6.16l1.27-1.27a2 2 0 012.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0122 14.92z"/></svg>
          </div>
          <div>
            <h2 class="section-title">Contact Details</h2>
            <p class="section-sub">How people and your team can reach you</p>
          </div>
        </div>
        <div class="form-grid">
          <div class="field col-half">
            <label for="f-email">
              Email Address
              <span class="f-lock" title="Contact support to change your email">
                <svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                Locked
              </span>
            </label>
            <input id="f-email" type="email" value={email} readonly class="f-locked" />
          </div>
          <div class="field col-half">
            <label for="f-phone">Phone Number</label>
            <input id="f-phone" type="tel" bind:value={phone}
              readonly={!isEditing} class:f-active={isEditing}
              placeholder={isEditing ? '+1 555 000 0000' : '—'} />
          </div>
          <div class="field col-half">
            <label for="f-city">City</label>
            <input id="f-city" type="text" bind:value={city}
              readonly={!isEditing} class:f-active={isEditing}
              placeholder={isEditing ? 'City' : '—'} />
          </div>
          <div class="field col-half">
            <label for="f-country">Country</label>
            <CountrySelect
              id="f-country"
              bind:value={country}
              disabled={!isEditing}
              class={isEditing ? 'profile-select f-active' : 'profile-select'}
            />
          </div>
          <div class="field col-full field-cs">
            <label>Website / LinkedIn <span class="cs-pill">Soon</span></label>
            <input type="url" value="" readonly placeholder="—" />
          </div>
        </div>
      </div>

      <!-- ── Account Information ─────────────────── -->
      <div class="section-card section-readonly">
        <div class="section-head">
          <div class="section-icon section-icon-neutral">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
          </div>
          <div>
            <h2 class="section-title">Account Information</h2>
            <p class="section-sub">Managed by your organization — contact your admin to change</p>
          </div>
        </div>
        <div class="info-grid">
          <div class="info-item">
            <span class="info-label">Role</span>
            <span class="role-badge role-{role}">{roleDisplay || role || '—'}</span>
          </div>
          <div class="info-item">
            <span class="info-label">Business</span>
            <span class="info-value">{tenantName || '—'}</span>
          </div>
          <div class="info-item">
            <span class="info-label">Account Status</span>
            {#if isActive}
              <span class="badge-ok">Active</span>
            {:else}
              <span class="badge-warn">Inactive</span>
            {/if}
          </div>
          <div class="info-item">
            <span class="info-label">Member Since</span>
            <span class="info-value">{memberSince}</span>
          </div>
        </div>
      </div>

      <!-- ── Preferences (coming soon) ─────────────── -->
      <div class="section-card section-coming-soon">
        <div class="cs-bar">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          Coming Soon
        </div>
        <div class="section-head">
          <div class="section-icon section-icon-muted">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93l-1.41 1.41M12 2v2M4.93 4.93l1.41 1.41M2 12h2M4.93 19.07l1.41-1.41M12 20v2M19.07 19.07l-1.41-1.41M22 12h-2"/></svg>
          </div>
          <div>
            <h2 class="section-title">Preferences</h2>
            <p class="section-sub">Language, timezone, and notification settings</p>
          </div>
        </div>
        <div class="form-grid cs-fields">
          <div class="field col-half">
            <label>Display Language</label>
            <input type="text" value="English (US)" readonly />
          </div>
          <div class="field col-half">
            <label>Timezone</label>
            <input type="text" value="Auto-detect" readonly />
          </div>
          <div class="field col-half">
            <label>Email Notifications</label>
            <input type="text" value="All enabled" readonly />
          </div>
          <div class="field col-half">
            <label>In-App Notifications</label>
            <input type="text" value="All enabled" readonly />
          </div>
        </div>
      </div>

      <!-- Email verification notice -->
      {#if !emailVerified}
        <div class="notice-card" in:fade>
          <div class="notice-icon">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
          </div>
          <div class="notice-body">
            <strong>Email not verified.</strong>
            <p>Some features may be restricted until you verify your email address.</p>
          </div>
        </div>
      {/if}

    </main>
  </div>
  {/if}

  </div><!-- page -->
  </div><!-- page-scroll-area -->
</div><!-- page-viewport -->

<style>
  .page { max-width: 1160px; }

  /* ── Skeleton ───────────────────────────────────────────────── */
  .sk-grid {
    display: grid;
    grid-template-columns: 280px 1fr;
    gap: var(--space-lg);
    align-items: start;
  }
  .sk-side, .sk-main { display: flex; flex-direction: column; gap: var(--space-md); }
  .sk-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 28px;
  }
  .sk-fgrid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
  .sk { background: linear-gradient(90deg,var(--color-field-mist) 25%,var(--color-surface-pure) 50%,var(--color-field-mist) 75%); background-size: 400% 100%; animation: shimmer 1.4s ease infinite; border-radius: 8px; }
  @keyframes shimmer { 0% { background-position: 100% 0; } 100% { background-position: -100% 0; } }
  .sk-avatar { width: 80px; height: 80px; border-radius: 999px; margin: 0 auto 12px; }
  .sk-ring  { width: 90px; height: 90px; border-radius: 50%; }
  .sk-h20   { height: 20px; }
  .sk-h16   { height: 16px; }
  .sk-h14   { height: 14px; }
  .sk-h12   { height: 12px; }
  .sk-field { height: 44px; border-radius: 10px; }
  .sk-full  { grid-column: 1 / -1; }

  /* ── Layout ─────────────────────────────────────────────────── */
  .grid {
    display: grid;
    grid-template-columns: 270px 1fr;
    gap: var(--space-lg);
    align-items: start;
  }
  .sidebar { display: flex; flex-direction: column; gap: var(--space-md); }
  .main    { display: flex; flex-direction: column; gap: var(--space-md); }

  /* ── Card base ──────────────────────────────────────────────── */
  .card, .section-card, .notice-card {
    background: var(--color-surface-pure);
    border: 1px solid var(--color-stroke-sand);
    border-radius: 20px;
    padding: 28px;
  }

  /* ── Avatar card ────────────────────────────────────────────── */
  .avatar-card { text-align: center; }
  .avatar-wrap { position: relative; display: inline-block; margin-bottom: 14px; }
  .avatar {
    width: 80px;
    height: 80px;
    border-radius: 999px;
    color: #fff;
    font-size: 28px;
    font-weight: 900;
    display: flex;
    align-items: center;
    justify-content: center;
    letter-spacing: -1px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.18);
  }
  .avatar-check {
    position: absolute;
    bottom: 2px;
    right: 2px;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: #16a34a;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 2px solid var(--color-surface-pure);
    box-shadow: 0 1px 4px rgba(0,0,0,0.15);
  }
  .avatar-name {
    font-size: var(--text-lg);
    font-weight: 900;
    margin: 0 0 4px;
    letter-spacing: -0.025em;
    color: var(--color-text-ink);
  }
  .avatar-title {
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
    margin: 0 0 10px;
  }

  /* Role badges */
  .role-badge {
    display: inline-block;
    padding: 3px 12px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
  }
  .role-owner   { background: var(--color-error-bg);   color: var(--color-brand-persimmon); }
  .role-manager { background: var(--color-info-bg);    color: var(--color-info-fg); }
  .role-cashier { background: var(--color-warning-bg); color: var(--color-warning-fg); }
  .role-staff   { background: var(--color-success-bg); color: var(--color-success-fg); }

  .divider-soft {
    height: 1px;
    background: var(--color-stroke-sand);
    margin: 18px 0;
  }

  /* Meta list */
  .meta-list { text-align: left; display: flex; flex-direction: column; gap: 12px; }
  .meta-row  { display: flex; flex-direction: column; gap: 3px; }
  .meta-row dt {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--color-text-pebble);
  }
  .meta-row dd {
    font-size: 13px;
    font-weight: 700;
    color: var(--color-text-ink);
    margin: 0;
    word-break: break-all;
  }
  .meta-email { font-size: 12px !important; }

  /* Status badges */
  .badge-ok, .badge-warn {
    display: inline-block;
    padding: 2px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
  }
  .badge-ok   { background: var(--color-success-bg); color: var(--color-success-fg); }
  .badge-warn { background: var(--color-warning-bg); color: var(--color-warning-fg); }

  /* ── Strength card ──────────────────────────────────────────── */
  .strength-card { display: flex; flex-direction: column; align-items: center; text-align: center; gap: 0; }
  .strength-eyebrow {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-text-pebble);
    margin: 0 0 16px;
    align-self: flex-start;
  }
  .ring-wrap {
    position: relative;
    width: 100px;
    height: 100px;
    margin-bottom: 10px;
  }
  .ring-svg { width: 100%; height: 100%; }
  .ring-center {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .ring-pct {
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -0.04em;
    color: var(--color-text-ink);
  }
  .strength-label {
    font-size: 12px;
    font-weight: 700;
    color: var(--color-text-pebble);
    margin: 0 0 14px;
  }
  .strength-tips {
    list-style: none;
    margin: 0;
    padding: 0;
    width: 100%;
    text-align: left;
    display: flex;
    flex-direction: column;
    gap: 7px;
  }
  .strength-tips li {
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-pebble);
    padding-left: 14px;
    position: relative;
  }
  .strength-tips li::before {
    content: '·';
    position: absolute;
    left: 4px;
    color: var(--color-brand-persimmon);
    font-weight: 900;
  }
  .strength-done {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 700;
    color: #16a34a;
    margin: 0;
  }

  /* ── Page header ────────────────────────────────────────────── */
  .page-header {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: var(--space-md);
    margin-bottom: 4px;
  }
  .kicker {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: var(--color-text-pebble);
    margin-bottom: 4px;
  }
  h1 {
    font-size: var(--text-3xl);
    font-weight: 900;
    letter-spacing: -0.03em;
    margin: 0;
  }
  .header-actions { display: flex; gap: var(--space-sm); flex-shrink: 0; }

  /* Buttons */
  .btn-edit, .btn-save, .btn-ghost {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 10px 20px;
    border: none;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    min-height: 42px;
    transition: opacity 0.15s, background 0.15s, transform 0.1s;
  }
  .btn-edit {
    background: var(--color-text-ink);
    color: #fff;
  }
  .btn-edit:hover { opacity: 0.82; }
  .btn-save {
    background: var(--color-brand-persimmon);
    color: #fff;
    box-shadow: 0 4px 16px rgba(227,66,52,0.28);
  }
  .btn-save:hover:not(:disabled) { opacity: 0.9; transform: translateY(-1px); }
  .btn-save:disabled { opacity: 0.45; cursor: not-allowed; box-shadow: none; }
  .btn-ghost {
    background: var(--color-field-mist);
    color: var(--color-text-ink);
  }
  .btn-ghost:hover:not(:disabled) { background: var(--color-stroke-sand); }
  .btn-ghost:disabled { opacity: 0.5; cursor: not-allowed; }

  @keyframes spin-anim { to { transform: rotate(360deg); } }
  .spin { animation: spin-anim 0.8s linear infinite; }

  /* Banners */
  .banner {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 16px;
    border-radius: var(--radius-bento-sm);
    font-size: var(--text-sm);
    font-weight: 700;
  }
  .banner-error   { background: var(--color-error-bg);   color: var(--color-error-fg); }
  .banner-success { background: var(--color-success-bg); color: var(--color-success-fg); }

  /* ── Section cards ──────────────────────────────────────────── */
  .section-card {
    transition: border-color 0.2s, box-shadow 0.2s;
  }
  .section-card.section-editing {
    border-color: rgba(227,66,52,0.25);
    box-shadow: 0 0 0 3px rgba(227,66,52,0.06);
  }
  .section-readonly {
    background: var(--color-field-mist);
  }

  .section-head {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    margin-bottom: 22px;
  }
  .section-icon {
    width: 38px;
    height: 38px;
    flex-shrink: 0;
    border-radius: 11px;
    background: linear-gradient(135deg, rgba(227,66,52,0.12), rgba(227,66,52,0.05));
    color: var(--color-brand-persimmon);
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .section-icon-neutral {
    background: rgba(0,0,0,0.05);
    color: var(--color-text-pebble);
  }
  .section-icon-muted {
    background: rgba(0,0,0,0.04);
    color: var(--color-text-pebble);
    opacity: 0.6;
  }
  .section-title {
    font-size: 15px;
    font-weight: 800;
    margin: 0 0 2px;
    letter-spacing: -0.01em;
    color: var(--color-text-ink);
  }
  .section-sub {
    font-size: 12px;
    font-weight: 500;
    color: var(--color-text-pebble);
    margin: 0;
  }

  /* ── Form grid ──────────────────────────────────────────────── */
  .form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 18px;
  }
  .col-full  { grid-column: 1 / -1; }
  .col-half  { /* default — one column */ }

  .field { display: flex; flex-direction: column; gap: 6px; }

  label {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--color-text-pebble);
  }
  .f-req { color: var(--color-brand-persimmon); }
  .f-opt {
    font-size: 10px;
    font-weight: 600;
    text-transform: none;
    letter-spacing: 0;
    color: var(--color-text-pebble);
    opacity: 0.7;
  }
  .f-lock {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    font-size: 10px;
    font-weight: 700;
    text-transform: none;
    letter-spacing: 0;
    color: var(--color-text-pebble);
    opacity: 0.6;
  }

  /* Input base */
  input[type='text'],
  input[type='email'],
  input[type='tel'],
  input[type='url'],
  .f-textarea,
  :global(select.profile-select) {
    width: 100%;
    padding: 11px 14px;
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    font-size: 14px;
    font-weight: 700;
    color: var(--color-text-ink);
    background: var(--color-field-mist);
    font-family: inherit;
    transition: border-color 0.18s, background 0.18s, box-shadow 0.18s;
    box-sizing: border-box;
    min-height: 44px;
    outline: none;
  }

  input[readonly],
  :global(select.profile-select:disabled) {
    color: var(--color-text-pebble);
    cursor: default;
  }
  .f-active {
    background: var(--color-surface-pure) !important;
    border-color: var(--color-stroke-sand) !important;
    color: var(--color-text-ink) !important;
    cursor: text;
  }
  .f-active:focus {
    border-color: var(--color-brand-persimmon) !important;
    box-shadow: 0 0 0 3px rgba(227,66,52,0.1) !important;
  }
  :global(select.profile-select.f-active) {
    background: var(--color-surface-pure) !important;
    border-color: var(--color-stroke-sand) !important;
    color: var(--color-text-ink) !important;
    cursor: pointer;
  }
  :global(select.profile-select.f-active:focus) {
    border-color: var(--color-brand-persimmon) !important;
    box-shadow: 0 0 0 3px rgba(227,66,52,0.1) !important;
  }
  .f-locked {
    background: rgba(0,0,0,0.02) !important;
    color: var(--color-text-pebble) !important;
    cursor: not-allowed;
    border-style: dashed;
  }

  .f-textarea {
    min-height: 88px;
    resize: vertical;
    line-height: 1.55;
  }
  .char-count {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-text-pebble);
    text-align: right;
    margin: 2px 0 0;
    opacity: 0.6;
  }

  /* Static multiline display */
  .f-static {
    padding: 11px 14px;
    background: var(--color-field-mist);
    border: 1.5px solid var(--color-stroke-sand);
    border-radius: var(--radius-bento-sm);
    min-height: 44px;
    font-size: 14px;
    font-weight: 700;
    color: var(--color-text-ink);
    box-sizing: border-box;
  }
  .f-multi {
    min-height: 80px;
    white-space: pre-line;
    line-height: 1.55;
    color: var(--color-text-pebble);
  }

  /* Coming-soon fields */
  .field-cs input,
  .field-cs label { opacity: 0.4; cursor: default; }
  .cs-pill {
    display: inline-flex;
    align-items: center;
    padding: 1px 7px;
    border-radius: 999px;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 0.06em;
    background: var(--color-warning-bg);
    color: var(--color-warning-fg);
    text-transform: uppercase;
  }

  /* ── Account info grid ──────────────────────────────────────── */
  .info-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
  }
  .info-item { display: flex; flex-direction: column; gap: 6px; }
  .info-label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--color-text-pebble);
  }
  .info-value {
    font-size: 14px;
    font-weight: 700;
    color: var(--color-text-ink);
  }

  /* ── Coming soon section ────────────────────────────────────── */
  .section-coming-soon { position: relative; overflow: hidden; }
  .cs-bar {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--color-warning-fg);
    background: var(--color-warning-bg);
    padding: 5px 12px;
    border-radius: 999px;
    width: fit-content;
    margin-bottom: 18px;
  }
  .cs-fields { opacity: 0.35; pointer-events: none; }

  /* ── Notice card ────────────────────────────────────────────── */
  .notice-card {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    background: var(--color-warning-bg);
    border-color: var(--color-warning-fg);
  }
  .notice-icon { flex-shrink: 0; color: var(--color-warning-fg); margin-top: 1px; }
  .notice-body strong {
    display: block;
    font-size: var(--text-sm);
    font-weight: 800;
    color: var(--color-warning-fg);
    margin-bottom: 2px;
  }
  .notice-body p {
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-warning-fg);
    margin: 0;
    opacity: 0.85;
  }

  /* ── Responsive ─────────────────────────────────────────────── */
  @media (max-width: 900px) {
    .grid { grid-template-columns: 1fr; }
    .sk-grid { grid-template-columns: 1fr; }
    .sk-side { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-md); }
    .info-grid { grid-template-columns: 1fr 1fr; }
  }
  @media (max-width: 600px) {
    .form-grid { grid-template-columns: 1fr; }
    .col-half  { grid-column: 1 / -1; }
    .info-grid { grid-template-columns: 1fr; }
    .page-header { flex-direction: column; align-items: flex-start; }
    .sk-side { grid-template-columns: 1fr; }
    h1 { font-size: var(--text-2xl); }
  }
</style>
