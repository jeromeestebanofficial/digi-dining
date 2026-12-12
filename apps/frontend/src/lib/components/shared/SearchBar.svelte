<script lang="ts">
  // Debounced search bar with clear button
  let { value = $bindable(''), placeholder = 'Search…' } = $props();
</script>

<!-- placeholder: SearchBar -->
<input type="search" bind:value {placeholder} />
