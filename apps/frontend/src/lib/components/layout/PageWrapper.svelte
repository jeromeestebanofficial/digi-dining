<script lang="ts">
  // Page content wrapper — provides consistent padding, max-width, and page title
  let { children, title } = $props();
</script>

<!-- placeholder: Page content wrapper -->
<main>{@render children?.()}</main>
