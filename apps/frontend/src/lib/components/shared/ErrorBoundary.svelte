<script lang="ts">
  // Wraps content and catches/displays errors gracefully
  let { error = null, children, onretry } = $props();
</script>

<!-- placeholder: ErrorBoundary -->
{#if error}
  <div role="alert">{error}</div>
{:else}
  {@render children?.()}
{/if}
