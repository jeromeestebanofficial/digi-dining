<script lang="ts">
  // Settings sub-layout — includes settings sidebar/tabs navigation
  // Wraps: account, security, subscription pages
  let { children } = $props();
</script>

<!-- Settings layout with side navigation -->
{@render children()}
