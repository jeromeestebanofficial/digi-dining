<script lang="ts">
  import { page } from '$app/stores';
  import { Spinner } from 'flowbite-svelte';
  import { fly, fade, scale } from 'svelte/transition';
  import { cubicOut } from 'svelte/easing';
  import { goto } from '$app/navigation';
  import { ChevronLeftOutline } from 'flowbite-svelte-icons';
  import { APP_CONFIG } from '$lib/config/app.config';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  let password = '';
  let passwordConfirmation = '';
  let isSubmitting = false;
  let errorMessage = '';
  let successMessage = '';

  $: token = $page.url.searchParams.get('token') ?? '';
  $: email = $page.url.searchParams.get('email') ?? '';
  $: hasValidLink = token.length > 0 && email.length > 0;
  $: isStrongPassword = password.length >= 8 && /[A-Z]/.test(password) && /[0-9]/.test(password);
  $: passwordsMatch = password === passwordConfirmation;
  $: canSubmit = hasValidLink && isStrongPassword && passwordsMatch;

  async function handleSubmit() {
    if (!canSubmit || isSubmitting) return;
    isSubmitting = true;
    errorMessage = '';
    successMessage = '';

    try {
      const res = await fetch(`${API}/v1/auth/reset-password`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          token,
          email,
          password,
          password_confirmation: passwordConfirmation,
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to reset password.');
      successMessage = json.message ?? 'Password reset successful. You can now sign in.';
    } catch (e: any) {
      errorMessage = e?.message ?? 'Failed to reset password.';
    } finally {
      isSubmitting = false;
    }
  }

  function handleKeydown(e: KeyboardEvent) {
    if (e.key === 'Enter' && canSubmit) {
      void handleSubmit();
    }
  }
</script>

<svelte:head>
  <title>Reset Password | DigiDining</title>
</svelte:head>

<svelte:window on:keydown={handleKeydown} />

<div class="fixed inset-0 bg-[#F0EEE9] app-page-shell flex flex-col overflow-x-hidden overflow-y-auto font-sans text-[#1A1A1A]">
  <div class="fixed top-8 left-8 z-[70]" in:fly={{ x: -20, duration: 500 }}>
    <button
      on:click={() => goto('/forgot-password')}
      class="group flex items-center gap-2 p-2 pr-4 rounded-full bg-white/50 backdrop-blur-md hover:bg-white transition-all duration-300 border border-[#1A1A1A]/5"
    >
      <div class="p-2 rounded-full bg-white shadow-sm group-hover:text-[#E34234] transition-colors">
        <ChevronLeftOutline class="w-5 h-5 group-hover:-translate-x-0.5 transition-transform" />
      </div>
      <span class="text-sm font-bold uppercase tracking-widest text-[#1A1A1A]/60 group-hover:text-[#1A1A1A]">
        Back
      </span>
    </button>
  </div>

  <main class="flex-grow flex items-center justify-center px-6 py-10 relative" in:fade={{ duration: 500 }}>
    <div class="absolute -top-28 -right-28 h-80 w-80 rounded-full bg-[#E34234]/10 blur-3xl"></div>
    <div class="w-full max-w-md" in:fly={{ y: 24, duration: 600, easing: cubicOut }}>
      <div class="space-y-10">
        <header class="text-center">
          <div class="flex justify-center mb-6">
            <AppBrandLogo variant="horizontal" class="h-10 w-auto max-w-[min(240px,70vw)] object-contain" alt="DigiDining" />
          </div>
          <span class="text-[#E34234] font-black uppercase tracking-[0.3em] text-xs">Password Recovery</span>
          <h1 class="text-5xl font-black tracking-tighter text-[#1A1A1A] leading-tight mt-2">Reset password.</h1>
          <p class="mt-4 text-xl text-[#1A1A1A]/50 font-medium">Create a new secure password for <span class="text-[#1A1A1A]">{email || 'your account'}</span>.</p>
        </header>

        {#if !hasValidLink}
          <div class="bg-red-50 border border-red-200 text-red-700 rounded-2xl px-6 py-4 text-sm font-bold" role="alert">
            This reset link is invalid or missing required parameters.
          </div>
        {:else}
          <div class="space-y-8">
            <div class="group relative z-0 w-full">
              <input
                id="password"
                type="password"
                bind:value={password}
                autocomplete="new-password"
                class="block py-4 px-0 w-full text-2xl text-[#1A1A1A] bg-transparent border-0 border-b-2 border-[#1A1A1A]/10 appearance-none focus:outline-none focus:ring-0 focus:border-[#E34234] peer transition-colors"
                placeholder=" "
              />
              <label for="password" class="absolute text-sm text-[#1A1A1A]/40 duration-300 transform -translate-y-8 scale-75 top-4 -z-10 origin-[0] peer-placeholder-shown:scale-100 peer-placeholder-shown:translate-y-0 peer-focus:scale-75 peer-focus:-translate-y-8 peer-focus:text-[#E34234] peer-focus:font-bold uppercase tracking-[0.2em]">New Password</label>
              {#if password && !isStrongPassword}
                <p class="text-[#1A1A1A]/40 text-xs mt-2">Min 8 chars, at least one uppercase letter and one number.</p>
              {/if}
            </div>

            <div class="group relative z-0 w-full">
              <input
                id="password_confirmation"
                type="password"
                bind:value={passwordConfirmation}
                autocomplete="new-password"
                class="block py-4 px-0 w-full text-2xl text-[#1A1A1A] bg-transparent border-0 border-b-2 {!passwordsMatch && passwordConfirmation ? 'border-[#E34234]' : 'border-[#1A1A1A]/10'} appearance-none focus:outline-none focus:ring-0 focus:border-[#E34234] peer transition-colors"
                placeholder=" "
              />
              <label for="password_confirmation" class="absolute text-sm text-[#1A1A1A]/40 duration-300 transform -translate-y-8 scale-75 top-4 -z-10 origin-[0] peer-placeholder-shown:scale-100 peer-placeholder-shown:translate-y-0 peer-focus:scale-75 peer-focus:-translate-y-8 peer-focus:text-[#E34234] peer-focus:font-bold uppercase tracking-[0.2em]">Confirm New Password</label>
              {#if passwordConfirmation && !passwordsMatch}
                <p class="text-[#E34234] text-xs mt-2 font-bold">Passwords do not match.</p>
              {/if}
            </div>

            {#if errorMessage}
              <div class="bg-red-50 border border-red-200 text-red-700 rounded-2xl px-6 py-4 text-sm font-bold" in:fly={{ y: 4, duration: 250 }} role="alert">
                {errorMessage}
              </div>
            {/if}
            {#if successMessage}
              <div class="bg-green-50 border border-green-200 text-green-700 rounded-2xl px-6 py-4 text-sm font-bold" in:fly={{ y: 4, duration: 250 }}>
                {successMessage}
              </div>
            {/if}

            <button
              on:click={handleSubmit}
              disabled={!canSubmit || isSubmitting}
              class="w-full py-5 rounded-2xl text-lg font-black uppercase tracking-widest transition-all duration-500 flex items-center justify-center gap-2 {canSubmit ? 'bg-[#E34234] text-[#F0EEE9] shadow-2xl shadow-[#E34234]/30 scale-[1.02]' : 'bg-[#1A1A1A]/5 text-[#1A1A1A]/20 cursor-not-allowed'}"
            >
              {#if isSubmitting}
                <Spinner size="5" color="primary" class="text-white" /> Resetting...
              {:else}
                Reset Password {#if canSubmit}<span in:scale>→</span>{/if}
              {/if}
            </button>
          </div>
        {/if}

        <footer class="pt-6 border-t border-[#1A1A1A]/10 text-center text-sm text-[#1A1A1A]/60 font-medium">
          <a href="/login" class="text-[#E34234] font-black uppercase tracking-wider hover:underline">Back to login</a>
        </footer>
      </div>
    </div>
  </main>
</div>

<style>
  input:focus {
    outline: none;
  }
</style>
