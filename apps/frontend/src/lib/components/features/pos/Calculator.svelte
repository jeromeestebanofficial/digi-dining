<script lang="ts">
  let monthlyRevenue = 15000;
  let estimatedWaste = 0.10; // 10% average
  
  // Logic: DigiDining typically reduces waste by 30%
  $: savings = (monthlyRevenue * estimatedWaste) * 0.30;
</script>

<div class="p-6 bg-emerald-50 rounded-xl border border-emerald-200">
  <h3 class="text-xl font-bold mb-4">See your potential savings</h3>
  <label class="block mb-2" for="pos-calc-monthly-revenue">Monthly Revenue ($)</label>
  <input id="pos-calc-monthly-revenue" type="range" min="5000" max="100000" step="1000" 
         bind:value={monthlyRevenue} class="w-full accent-emerald-600" />
  
  <div class="mt-6 p-4 bg-white rounded shadow-sm">
    <p class="text-gray-600">Estimated Annual Savings:</p>
    <p class="text-3xl font-black text-emerald-700">
      ${(savings * 12).toLocaleString()}
    </p>
  </div>
</div>