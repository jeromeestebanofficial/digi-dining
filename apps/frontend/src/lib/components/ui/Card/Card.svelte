<script lang="ts">
  // Generic card container with optional header and footer
  let { children, title } = $props();
</script>

<!-- placeholder: Card -->
<div class="card">{@render children?.()}</div>
