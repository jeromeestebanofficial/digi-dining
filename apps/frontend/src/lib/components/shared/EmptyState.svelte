<script lang="ts">
  // Empty state illustration + message for empty list views
  let { title = 'Nothing here yet', description, children } = $props();
</script>

<!-- placeholder: EmptyState -->
<div><p>{title}</p>{@render children?.()}</div>
