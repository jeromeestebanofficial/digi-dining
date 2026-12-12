<script lang="ts">
  // Toast notification container — reads from notification.store
  import { notifications, dismiss } from '$lib/stores/notification.store';
</script>

<!-- placeholder: Toast container -->
{#each $notifications as n (n.id)}
  <div role="alert">{n.message}</div>
{/each}
