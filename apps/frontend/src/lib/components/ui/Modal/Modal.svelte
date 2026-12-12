<script lang="ts">
  // Accessible modal dialog with backdrop
  let { open = false, title, children, onclose } = $props();
</script>

<!-- placeholder: Modal -->
{#if open}<div role="dialog">{@render children?.()}</div>{/if}
