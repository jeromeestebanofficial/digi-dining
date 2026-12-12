<script lang="ts">
  import { Card } from 'flowbite-svelte';
  import { CogOutline, ChartOutline, ShoppingBagOutline, ClipboardListOutline } from 'flowbite-svelte-icons';
  import { fade, slide } from 'svelte/transition';

  const features = [
    {
      icon: CogOutline,
      title: 'Simplify Operations',
      description: 'Manage daily workflows in one place and automate repetitive tasks.'
    },
    {
      icon: ChartOutline,
      title: 'Improve Profitability',
      description: 'Get clear insights into sales and inventory with intuitive reporting.'
    },
    {
      icon: ShoppingBagOutline,
      title: 'Reduce Waste',
      description: 'Plan ingredient purchases based on demand trends and prevent shortages.'
    },
    {
      icon: ClipboardListOutline,
      title: 'Faster Ordering',
      description: 'Centralized ordering system with multiple payment methods and easy menu management.'
    }
  ];
</script>

<section class="py-20 bg-gray-50" id="features">
  <div class="container mx-auto px-4">
    <h2 class="text-4xl font-bold text-center text-gray-900 mb-12" in:fade={{ duration: 1000 }}>
      Why Choose DigiDining?
    </h2>
    <div class="grid md:grid-cols-2 lg:grid-cols-4 gap-8">
      {#each features as feature, i}
        <div in:slide={{ duration: 800, delay: i * 200 }}>
          <Card class="text-center h-full hover:shadow-lg transition-shadow">
            <div class="flex justify-center mb-4">
              <svelte:component this={feature.icon} size="xl" class="text-primary-600" />
            </div>
            <h3 class="text-xl font-semibold mb-2">{feature.title}</h3>
            <p class="text-gray-600">{feature.description}</p>
          </Card>
        </div>
      {/each}
    </div>
  </div>
</section>