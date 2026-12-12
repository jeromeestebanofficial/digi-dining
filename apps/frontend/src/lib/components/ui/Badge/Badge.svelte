<script lang="ts">
  // Status badge — color maps to order status, subscription status, etc.
  let { children, variant = 'default' } = $props();
</script>

<!-- placeholder: Badge -->
<span>{@render children?.()}</span>
