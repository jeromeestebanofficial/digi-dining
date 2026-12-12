<script lang="ts">
  // Dropdown menu for actions, filters, or select-style inputs
  let { children, items = [] } = $props();
</script>

<!-- placeholder: Dropdown -->
<div>{@render children?.()}</div>
