<script lang="ts">
  // Base Button component — wraps all button variants (primary, secondary, danger, ghost)
  let { children, variant = 'primary', size = 'md', disabled = false, loading = false, ...rest } = $props();
</script>

<!-- placeholder: Button -->
<button {disabled} {...rest}>{@render children?.()}</button>
