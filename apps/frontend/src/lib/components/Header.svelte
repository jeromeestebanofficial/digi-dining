<script lang="ts">
  import { Button } from 'flowbite-svelte';

  let selectedLocale = 'English';
  let selectedCurrency = 'USD';

  const locales = ['English', 'Spanish', 'French', 'German'];
  const currencies = ['USD', 'EUR', 'GBP', 'JPY'];
</script>

<header class="bg-white shadow-md">
  <div class="container mx-auto px-4 py-4 flex justify-between items-center">
    <div class="flex items-center space-x-4">
      <h1 class="text-2xl font-bold text-primary-600">DigiDining</h1>
      <nav class="hidden md:flex space-x-6">
        <a href="#home" class="text-gray-700 hover:text-primary-600 transition-colors">Home</a>
        <a href="#features" class="text-gray-700 hover:text-primary-600 transition-colors">Features</a>
        <a href="#pricing" class="text-gray-700 hover:text-primary-600 transition-colors">Pricing</a>
        <a href="#contact" class="text-gray-700 hover:text-primary-600 transition-colors">Contact</a>
      </nav>
    </div>

    <div class="flex items-center space-x-4">
      <label class="sr-only" for="hdr-locale">Language</label>
      <select
        id="hdr-locale"
        bind:value={selectedLocale}
        class="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:border-primary-600 focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600"
      >
        {#each locales as locale}
          <option value={locale}>{locale}</option>
        {/each}
      </select>

      <label class="sr-only" for="hdr-currency">Currency</label>
      <select
        id="hdr-currency"
        bind:value={selectedCurrency}
        class="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:border-primary-600 focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600"
      >
        {#each currencies as currency}
          <option value={currency}>{currency}</option>
        {/each}
      </select>

      <!-- Login Button -->
      <Button color="light" href="/login">Login</Button>

      <!-- Business Register Button -->
      <Button color="primary" href="/register">Business Register</Button>
    </div>
  </div>
</header>