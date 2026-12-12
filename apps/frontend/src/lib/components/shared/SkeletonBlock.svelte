<script lang="ts">
  export let height = '16px';
  export let width = '100%';
  export let radius = '12px';
  export let className = '';
</script>

<div
  class={`dd-skeleton-block ${className}`.trim()}
  style={`height:${height};width:${width};border-radius:${radius};`}
  aria-hidden="true"
></div>

<style>
  .dd-skeleton-block {
    background: linear-gradient(90deg, #e8e4dc 25%, #f2eee7 37%, #e8e4dc 63%);
    background-size: 400% 100%;
    animation: dd-sk-shimmer 1.1s ease infinite;
  }

  @keyframes dd-sk-shimmer {
    0% {
      background-position: 100% 0;
    }
    100% {
      background-position: -100% 0;
    }
  }
</style>

