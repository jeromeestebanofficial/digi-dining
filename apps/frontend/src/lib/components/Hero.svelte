<script lang="ts">
  import { Button } from 'flowbite-svelte';
  import { fade, slide } from 'svelte/transition';
</script>

<section class="bg-gradient-to-r from-primary-50 to-primary-100 py-20" in:fade={{ duration: 1000 }}>
  <div class="container mx-auto px-4 text-center">
    <h1 class="text-5xl font-bold text-gray-900 mb-6" in:slide={{ duration: 800, delay: 200 }}>
      Digitize Your Restaurant Operations
    </h1>
    <p class="text-xl text-gray-600 mb-8 max-w-2xl mx-auto" in:slide={{ duration: 800, delay: 400 }}>
      Simplify daily tasks, reduce waste, improve profitability, and create a smoother ordering experience for your customers with DigiDining.
    </p>
    <div class="flex justify-center space-x-4" in:slide={{ duration: 800, delay: 600 }}>
      <Button size="lg" color="primary" href="/register">Get Started Free</Button>
      <Button size="lg" color="light" href="#features">Learn More</Button>
    </div>
  </div>
</section>