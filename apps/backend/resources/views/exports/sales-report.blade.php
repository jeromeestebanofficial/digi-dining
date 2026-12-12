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
  .kpis { width: 100%; border-collapse: separate; border-spacing: 6px 0; }
  .kpis td { border: 1px solid #e5e7eb; border-radius: 4px; padding: 8px; vertical-align: top; width: 25%; }
  .kpi-lbl { font-size: 8px; color: #6b7280; text-transform: uppercase; letter-spacing: 0.05em; }
  .kpi-val { font-size: 14px; font-weight: 700; margin-top: 2px; }
  table { width: 100%; border-collapse: collapse; }
  th, td { border: 1px solid #e5e7eb; padding: 5px 7px; text-align: left; }
  th { background: #f3f4f6; font-size: 8px; text-transform: uppercase; letter-spacing: 0.05em; color: #4b5563; }
  .num { text-align: right; }
</style>
</head>
<body>
  <div class="header">
    <div class="title">Sales Report</div>
    <div class="meta">Branch: {{ $branchName }} | Period: {{ $from }} to {{ $to }} | Generated: {{ now()->format('M j, Y g:i A') }}</div>
  </div>

  <div class="section">
    <div class="section-title">Summary</div>
    <table class="kpis">
      <tr>
        <td><div class="kpi-lbl">Gross Sales</div><div class="kpi-val">{{ number_format($data['summary']['gross_sales'], 2) }}</div></td>
        <td><div class="kpi-lbl">Net Sales</div><div class="kpi-val">{{ number_format($data['summary']['net_sales'], 2) }}</div></td>
        <td><div class="kpi-lbl">Orders</div><div class="kpi-val">{{ $data['summary']['order_count'] }}</div></td>
        <td><div class="kpi-lbl">Avg Order</div><div class="kpi-val">{{ number_format($data['summary']['aov'], 2) }}</div></td>
      </tr>
    </table>
  </div>

  <div class="section">
    <div class="section-title">Daily Revenue</div>
    <table>
      <thead><tr><th>Date</th><th class="num">Orders</th><th class="num">Revenue</th></tr></thead>
      <tbody>
      @foreach($data['by_day'] as $row)
        <tr>
          <td>{{ $row['date'] }}</td>
          <td class="num">{{ $row['orders'] }}</td>
          <td class="num">{{ number_format($row['revenue'], 2) }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>

  <div class="section">
    <div class="section-title">Top Items</div>
    <table>
      <thead><tr><th>Item</th><th class="num">Quantity</th><th class="num">Revenue</th></tr></thead>
      <tbody>
      @foreach($data['top_items'] as $row)
        <tr>
          <td>{{ $row['name'] }}</td>
          <td class="num">{{ $row['quantity'] }}</td>
          <td class="num">{{ number_format($row['revenue'], 2) }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>
</body>
</html>
