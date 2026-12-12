<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { APP_CONFIG } from '$lib/config/app.config';

  onMount(() => {
    if (!APP_CONFIG.features.subscriptionBilling) {
      goto('/settings/account', { replaceState: true });
    } else {
      goto('/manage-subscription-plan', { replaceState: true });
    }
  });
</script>

<div class="page-viewport">
  <div class="page-scroll-area">
    <div class="page-canvas" style="text-align: center; padding: 60px 20px;">
      <p style="font-weight: 700; color: var(--color-text-pebble);">Redirecting to Subscription Management...</p>
    </div>
  </div>
</div>
