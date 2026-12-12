<script lang="ts">
  import { goto } from '$app/navigation';

  const reportCards = [
    {
      title: 'Sales Report',
      description: 'Revenue trends, order count, and branch performance.',
      href: '/reports/sales',
      icon: 'M3 3h18v18H3V3zm2 2v14h14V5H5zm2 10l3-4 3 3 3-5 2 2',
    },
    {
      title: 'Inventory Report',
      description: 'Stock movement, low stock alerts, and item performance.',
      href: '/reports/inventory',
      icon: 'M9 17H7v-7h2v7zm4 0h-2V7h2v10zm4 0h-2v-4h2v4zm2 2H5V5h14v14zm0-16H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z',
    },
  ];
</script>

<svelte:head>
  <title>Reports | DigiDining</title>
</svelte:head>

<div class="page-viewport">
  <button type="button" class="nav-back" aria-label="Back to dashboard" on:click={() => goto('/dashboard')}>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5">
      <path d="M19 12H5M12 19l-7-7 7-7"/>
    </svg>
  </button>

  <div class="page-scroll-area">
    <div class="page-canvas">
      <span class="kicker">Reports & Analytics</span>
      <h1 class="pg-title">Reports</h1>

      <div class="report-grid">
        {#each reportCards as card}
          <button class="report-card bento-item" type="button" on:click={() => goto(card.href)}>
            <div class="report-icon">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d={card.icon}/>
              </svg>
            </div>
            <div class="report-body">
              <h2>{card.title}</h2>
              <p>{card.description}</p>
            </div>
            <svg class="report-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <path d="M9 18l6-6-6-6"/>
            </svg>
          </button>
        {/each}
      </div>
    </div>
  </div>
</div>

<style>
  .page-canvas { max-width: 1100px; }

  .pg-title {
    margin: 6px 0 28px;
    font-size: clamp(1.6rem, 1.3rem + 1.5vw, 2.4rem);
    font-weight: 900;
    letter-spacing: -0.03em;
    color: var(--color-text-ink);
  }

  .report-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 16px;
  }

  .report-card {
    display: flex;
    align-items: center;
    gap: 18px;
    padding: 26px;
    text-align: left;
    cursor: pointer;
    transition: transform 0.18s ease, border-color 0.18s ease;
    font-family: inherit;
    border: none;
  }

  .report-card:hover {
    transform: translateY(-3px);
    border-color: var(--color-brand-persimmon) !important;
    box-shadow: var(--shadow-lifted);
  }

  .report-icon {
    width: 48px;
    height: 48px;
    border-radius: 14px;
    background: var(--color-canvas-bone);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    color: var(--color-brand-persimmon);
  }

  .report-body { flex: 1; }

  .report-body h2 {
    margin: 0 0 5px;
    font-size: 1rem;
    font-weight: 800;
    color: var(--color-text-ink);
  }

  .report-body p {
    margin: 0;
    font-size: 0.88rem;
    font-weight: 600;
    color: var(--color-text-pebble);
    line-height: 1.4;
  }

  .report-chevron {
    color: var(--color-stroke-sand);
    transition: color 0.2s, transform 0.2s;
    flex-shrink: 0;
  }

  .report-card:hover .report-chevron {
    color: var(--color-brand-persimmon);
    transform: translateX(4px);
  }
</style>
