<script lang="ts">
  // Base Input component — text, email, password, number, textarea variants
  let { label, error, ...rest } = $props();
</script>

<!-- placeholder: Input -->
<input {...rest} />
