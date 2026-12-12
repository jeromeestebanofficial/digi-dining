<script lang="ts">
  import StatusState from '$lib/components/ui/StatusState.svelte';
  import { page } from '$app/state';

  let { status } = $props<{ status?: number; error?: unknown }>();
  const effectiveStatus = $derived(status ?? page.status ?? 500);

  const code = $derived(String(effectiveStatus));
  const title = $derived(
    effectiveStatus === 403 ? 'Forbidden' :
    effectiveStatus === 404 ? 'Not Found' :
    effectiveStatus === 401 ? 'Unauthorized' :
    effectiveStatus === 429 ? 'Too Many Requests' :
    'Something went wrong'
  );
  const message = $derived(
    effectiveStatus === 403 ? 'You do not have permission to access this resource.' :
    effectiveStatus === 404 ? 'The page you are looking for does not exist.' :
    effectiveStatus === 401 ? 'Please sign in to continue.' :
    effectiveStatus === 429 ? 'Too many requests. Please try again in a moment.' :
    'An unexpected error occurred. Please try again.'
  );
</script>

<svelte:head>
  <title>{code} | DigiDining</title>
</svelte:head>

<StatusState {code} {title} {message} backLabel="Go Back" />

