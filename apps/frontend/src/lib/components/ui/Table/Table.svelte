<script lang="ts">
  // Sortable, paginated data table wrapper
  let { children } = $props();
</script>

<!-- placeholder: Table -->
<table>{@render children?.()}</table>
