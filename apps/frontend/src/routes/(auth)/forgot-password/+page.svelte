<script lang="ts">
  import { Spinner } from 'flowbite-svelte';
  import { fly, fade, scale } from 'svelte/transition';
  import { cubicOut } from 'svelte/easing';
  import { goto } from '$app/navigation';
  import { ChevronLeftOutline } from 'flowbite-svelte-icons';
  import { APP_CONFIG } from '$lib/config/app.config';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  let email = '';
  let isSubmitting = false;
  let errorMessage = '';
  let successMessage = '';

  $: isValidEmailFormat = /^\S+@\S+\.\S+$/.test(email);

  async function handleSubmit() {
    if (!isValidEmailFormat || isSubmitting) return;
    isSubmitting = true;
    errorMessage = '';
    successMessage = '';

    try {
      const res = await fetch(`${API}/v1/auth/forgot-password`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ email }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to send reset link.');
      successMessage = json.message ?? 'Reset link sent. Please check your email.';
    } catch (e: any) {
      errorMessage = e?.message ?? 'Failed to send reset link.';
    } finally {
      isSubmitting = false;
    }
  }

  function handleKeydown(e: KeyboardEvent) {
    if (e.key === 'Enter' && isValidEmailFormat) {
      void handleSubmit();
    }
  }
</script>

<svelte:head>
  <title>Forgot Password | DigiDining</title>
</svelte:head>

<svelte:window on:keydown={handleKeydown} />

<div class="fixed inset-0 bg-[#F0EEE9] app-page-shell flex flex-col overflow-x-hidden overflow-y-auto font-sans text-[#1A1A1A]">
  <div class="fixed top-8 left-8 z-[70]" in:fly={{ x: -20, duration: 500 }}>
    <button
      on:click={() => goto('/login')}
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
          <h1 class="text-5xl font-black tracking-tighter text-[#1A1A1A] leading-tight mt-2">Forgot password?</h1>
          <p class="mt-4 text-xl text-[#1A1A1A]/50 font-medium">Enter your email and we will send a reset link.</p>
        </header>

        <div class="space-y-8">
          <div class="group relative z-0 w-full">
            <input
              id="email"
              type="email"
              bind:value={email}
              autocomplete="email"
              spellcheck="false"
              class="block py-4 px-0 w-full text-2xl text-[#1A1A1A] bg-transparent border-0 border-b-2 border-[#1A1A1A]/10 appearance-none focus:outline-none focus:ring-0 focus:border-[#E34234] peer transition-colors"
              placeholder=" "
            />
            <label for="email" class="absolute text-sm text-[#1A1A1A]/40 duration-300 transform -translate-y-8 scale-75 top-4 -z-10 origin-[0] peer-placeholder-shown:scale-100 peer-placeholder-shown:translate-y-0 peer-focus:scale-75 peer-focus:-translate-y-8 peer-focus:text-[#E34234] peer-focus:font-bold uppercase tracking-[0.2em]">Email</label>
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
            disabled={!isValidEmailFormat || isSubmitting}
            class="w-full py-5 rounded-2xl text-lg font-black uppercase tracking-widest transition-all duration-500 flex items-center justify-center gap-2 {isValidEmailFormat ? 'bg-[#E34234] text-[#F0EEE9] shadow-2xl shadow-[#E34234]/30 scale-[1.02]' : 'bg-[#1A1A1A]/5 text-[#1A1A1A]/20 cursor-not-allowed'}"
          >
            {#if isSubmitting}
              <Spinner size="5" color="primary" class="text-white" /> Sending...
            {:else}
              Send Reset Link {#if isValidEmailFormat}<span in:scale>→</span>{/if}
            {/if}
          </button>
        </div>

        <footer class="pt-6 border-t border-[#1A1A1A]/10 text-center text-sm text-[#1A1A1A]/60 font-medium">
          Remember your password?
          <a href="/login" class="text-[#E34234] font-black uppercase tracking-wider ml-1 hover:underline">Back to login</a>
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
