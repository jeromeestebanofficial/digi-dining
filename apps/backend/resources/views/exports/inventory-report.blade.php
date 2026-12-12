<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; padding: 28px 32px; }
  .header { margin-bottom: 14px; }
  .title { font-size: 18px; font-weight: 800; color: #e34234; }
  .meta { color: #6b7280; margin-top: 4px; font-size: 9px; }
  .section { margin-top: 14px; }
  .section-title { font-size: 10px; font-weight: 700; color: #374151; margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.06em; }
  table { width: 100%; border-collapse: collapse; }
  th, td { border: 1px solid #e5e7eb; padding: 5px 7px; text-align: left; }
  th { background: #f3f4f6; font-size: 8px; text-transform: uppercase; letter-spacing: 0.05em; color: #4b5563; }
  .num { text-align: right; }
</style>
</head>
<body>
  <div class="header">
    <div class="title">Inventory Report</div>
    <div class="meta">Branch: {{ $branchName }} | Period: {{ $from }} to {{ $to }} | Generated: {{ now()->format('M j, Y g:i A') }}</div>
  </div>

  <div class="section">
    <div class="section-title">Opening vs Closing Stock</div>
    <table>
      <thead><tr><th>Item</th><th class="num">Opening</th><th class="num">Closing</th><th class="num">Drop / Usage</th><th>Unit</th></tr></thead>
      <tbody>
      @foreach($openingClosing as $row)
        <tr>
          <td>{{ $row['name'] }}</td>
          <td class="num">{{ number_format((float) $row['opening'], 3, '.', '') }}</td>
          <td class="num">{{ number_format((float) $row['closing'], 3, '.', '') }}</td>
          <td class="num">{{ number_format((float) $row['drop'], 3, '.', '') }}</td>
          <td>{{ $row['unit'] }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>

  <div class="section">
    <div class="section-title">Current Stock Levels</div>
    <table>
      <thead><tr><th>Item</th><th class="num">Quantity On Hand</th><th>Unit</th></tr></thead>
      <tbody>
      @foreach($currentStock as $row)
        <tr>
          <td>{{ $row['name'] }}</td>
          <td class="num">{{ number_format((float) $row['quantity'], 3, '.', '') }}</td>
          <td>{{ $row['unit'] }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>

  <div class="section">
    <div class="section-title">Low Stock & Out of Stock</div>
    <table>
      <thead><tr><th>Item</th><th class="num">Current Qty</th><th class="num">Threshold</th><th>Unit</th><th>Status</th></tr></thead>
      <tbody>
      @foreach($lowStockItems as $item)
        @php
          $name = $item->catalogItem?->name ?? $item->menuItem?->name ?? 'Item';
          $status = $item->quantity <= 0 ? 'Out of Stock' : 'Low Stock';
        @endphp
        <tr>
          <td>{{ $name }}</td>
          <td class="num">{{ number_format((float) $item->quantity, 3, '.', '') }}</td>
          <td class="num">{{ $item->low_stock_threshold !== null ? number_format((float) $item->low_stock_threshold, 3, '.', '') : '—' }}</td>
          <td>{{ $item->unit }}</td>
          <td>{{ $status }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>

  <div class="section">
    <div class="section-title">Stock Usage</div>
    <table>
      <thead><tr><th>Item</th><th class="num">Used</th><th>Unit</th></tr></thead>
      <tbody>
      @foreach($usageByItem as $row)
        <tr>
          <td>{{ $row['name'] }}</td>
          <td class="num">{{ number_format((float) $row['used'], 3, '.', '') }}</td>
          <td>{{ $row['unit'] }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>
</body>
</html>
