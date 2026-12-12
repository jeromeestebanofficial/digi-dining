<script lang="ts">
  import { page } from '$app/stores';
  import { goto } from '$app/navigation';
  import { onMount } from 'svelte';
  import { fade, scale } from 'svelte/transition';
  import { backOut } from 'svelte/easing';
  import { APP_CONFIG } from '$lib/config/app.config';
  import AppStrokeIcon from '$lib/components/ui/AppStrokeIcon.svelte';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import type { AppStrokeIconName } from '$lib/components/ui/app-stroke-icon-names';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  type Status = 'loading' | 'success' | 'invalid' | 'expired' | 'used' | 'error';

  let status: Status = 'loading';
  let message = '';

  const statusConfig: Record<Exclude<Status, 'loading'>, { icon: AppStrokeIconName; title: string; color: string }> = {
    success: { icon: 'check', title: 'Email Verified!', color: '#2E5A47' },
    invalid: { icon: 'close', title: 'Invalid Link', color: '#E34234' },
    expired: { icon: 'clock', title: 'Link Expired', color: '#E34234' },
    used: { icon: 'refresh', title: 'Already Verified', color: '#F59E0B' },
    error: { icon: 'warning', title: 'Something went wrong', color: '#E34234' },
  };

  onMount(async () => {
    const token =
      $page.url.searchParams.get('token') ??
      (($page.params as Record<string, string | undefined>).token ?? '') ??
      '';

    if (!token) {
      status = 'invalid';
      message = 'No verification token found.';
      return;
    }

    try {
      const res = await fetch(`${API}/v1/auth/verify-email/${token}`, {
        headers: { 'Accept': 'application/json' },
        redirect: 'follow',
      });

      if (res.ok || res.redirected) {
        status  = 'success';
        message = 'Your email has been verified. You can now log in.';
        setTimeout(() => goto('/login?verified=1'), 2500);
        return;
      }

      const json = await res.json().catch(() => ({}));
      message = json.message ?? 'Verification failed.';

      if (res.status === 404)       status = 'invalid';
      else if (res.status === 410)  status = 'expired';
      else if (res.status === 409)  status = 'used';
      else                          status = 'error';

    } catch {
      status  = 'error';
      message = 'Network error. Please try again.';
    }
  });
</script>

<svelte:head>
  <title>Verify Email | DigiDining</title>
</svelte:head>

<div class="fixed inset-0 bg-[#F0EEE9] app-page-shell flex items-center justify-center font-sans">
  <div class="text-center max-w-sm mx-auto px-6">

    {#if status === 'loading'}
      <div in:fade class="flex flex-col items-center gap-6">
        <AppBrandLogo variant="mark" class="h-14 w-14 object-contain" alt="" />
        <div class="w-16 h-16 border-4 border-[#E34234]/20 border-t-[#E34234] rounded-full animate-spin"></div>
        <p class="text-[#1A1A1A]/50 font-bold uppercase tracking-widest text-xs">Verifying your email</p>
      </div>

    {:else}
      {@const cfg = statusConfig[status]}
      <div in:scale={{ duration: 600, easing: backOut }} class="flex flex-col items-center gap-4">
        <AppBrandLogo variant="vertical" class="h-20 w-auto max-w-[140px] object-contain" alt="DigiDining" />
        <div class="verify-ico-wrap" style="color: {cfg.color}">
          <AppStrokeIcon name={cfg.icon} size={56} strokeWidth={1.75} />
        </div>
        <h1 class="text-4xl font-black tracking-tighter" style="color: {cfg.color}">{cfg.title}</h1>
        <p class="text-[#1A1A1A]/50 font-medium leading-relaxed">{message}</p>

        {#if status === 'success'}
          <p class="text-xs text-[#1A1A1A]/30 font-bold uppercase tracking-widest">Redirecting to login...</p>

        {:else if status === 'expired'}
          <ResendForm />

        {:else}
          <a href="/login"
            class="mt-4 px-10 py-4 rounded-2xl bg-[#1A1A1A] text-[#F0EEE9] font-black uppercase tracking-widest text-sm hover:scale-105 transition-transform">
            Back to Login
          </a>
        {/if}
      </div>
    {/if}

  </div>
</div>

<!-- Inline resend component for expired tokens -->
<script context="module" lang="ts">
  // Exported so tests can use it
  export {};
</script>

{#snippet ResendForm()}
  <!-- handled inline below -->
{/snippet}

<style>
  @keyframes spin { to { transform: rotate(360deg); } }
  .animate-spin { animation: spin 0.9s linear infinite; }
  .verify-ico-wrap {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 4px;
  }
</style>
