<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #111827; padding: 32px 36px; }

  /* Header band */
  .header { display: table; width: 100%; margin-bottom: 24px; }
  .header-brand { display: table-cell; vertical-align: middle; }
  .brand-name { font-size: 18px; font-weight: bold; color: #e34234; letter-spacing: -0.5px; }
  .brand-sub  { font-size: 9px; color: #6b7280; letter-spacing: 0.06em; text-transform: uppercase; margin-top: 1px; }
  .header-meta { display: table-cell; vertical-align: middle; text-align: right; }
  .meta-title  { font-size: 13px; font-weight: bold; color: #111827; }
  .meta-period { font-size: 9px; color: #6b7280; margin-top: 3px; }
  .meta-gen    { font-size: 8px; color: #9ca3af; margin-top: 2px; }

  .divider { height: 2px; background: #e34234; margin-bottom: 20px; }

  /* Business info strip */
  .info-strip { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 4px; padding: 10px 14px; margin-bottom: 20px; display: table; width: 100%; }
  .info-cell { display: table-cell; }
  .info-label { font-size: 8px; text-transform: uppercase; letter-spacing: 0.08em; color: #9ca3af; font-weight: bold; }
  .info-val   { font-size: 11px; font-weight: bold; color: #111827; margin-top: 2px; }

  /* Section heading */
  .section-head { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.1em; color: #6b7280; margin-bottom: 8px; margin-top: 18px; border-bottom: 1px solid #e5e7eb; padding-bottom: 4px; }
  .section-head:first-of-type { margin-top: 0; }

  /* Summary grid — 4 cells */
  .kpi-grid { display: table; width: 100%; border-collapse: separate; border-spacing: 6px 0; margin-bottom: 0; }
  .kpi-cell { display: table-cell; width: 25%; background: #fff; border: 1px solid #e5e7eb; border-radius: 4px; padding: 10px 12px; vertical-align: top; }
  .kpi-cell.accent { border-left: 3px solid #e34234; }
  .kpi-val   { font-size: 15px; font-weight: bold; color: #111827; }
  .kpi-lbl   { font-size: 8px; text-transform: uppercase; letter-spacing: 0.06em; color: #6b7280; margin-top: 2px; }
  .kpi-sub   { font-size: 8px; color: #9ca3af; margin-top: 1px; }

  /* Comparison row */
  .compare-wrap { display: table; width: 100%; border-collapse: separate; border-spacing: 6px 0; }
  .compare-cell { display: table-cell; width: 50%; background: #fff; border: 1px solid #e5e7eb; border-radius: 4px; padding: 10px 12px; vertical-align: top; }
  .cmp-head { font-size: 8px; text-transform: uppercase; letter-spacing: 0.06em; color: #9ca3af; font-weight: bold; margin-bottom: 4px; }
  .cmp-val  { font-size: 14px; font-weight: bold; color: #111827; }
  .cmp-sub  { font-size: 8px; color: #6b7280; margin-top: 2px; }

  /* Table */
  table { width: 100%; border-collapse: collapse; }
  th, td { border: 1px solid #e5e7eb; padding: 5px 8px; text-align: left; vertical-align: top; }
  th { background: #f3f4f6; font-weight: bold; font-size: 8.5px; text-transform: uppercase; letter-spacing: 0.06em; color: #374151; }
  td { font-size: 9px; }
  tr:nth-child(even) td { background: #f9fafb; }
  tfoot th, tfoot td { background: #fef2f2; font-weight: bold; border-top: 2px solid #e34234; color: #e34234; }
  .num { text-align: right; font-variant-numeric: tabular-nums; }
  .rank { text-align: center; font-weight: bold; color: #e34234; }

  /* Footer */
  .footer { margin-top: 28px; padding-top: 10px; border-top: 1px solid #e5e7eb; display: table; width: 100%; }
  .footer-left  { display: table-cell; font-size: 8px; color: #9ca3af; }
  .footer-right { display: table-cell; text-align: right; font-size: 8px; color: #9ca3af; }
  .confidential { font-weight: bold; color: #6b7280; }
</style>
</head>
<body>

  <!-- Header -->
  <div class="header">
    <div class="header-brand">
      <div class="brand-name">DigiDining</div>
      <div class="brand-sub">Restaurant Management Platform</div>
    </div>
    <div class="header-meta">
      <div class="meta-title">Business Summary Report</div>
      <div class="meta-period">{{ $tenant }}</div>
      <div class="meta-gen">Generated {{ now()->format('F j, Y \a\t g:i A') }}</div>
    </div>
  </div>
  <div class="divider"></div>

  <!-- Info strip -->
  <div class="info-strip">
    <div class="info-cell">
      <div class="info-label">Business</div>
      <div class="info-val">{{ $tenant }}</div>
    </div>
    <div class="info-cell">
      <div class="info-label">Report Period</div>
      <div class="info-val">{{ $label }}</div>
    </div>
    <div class="info-cell">
      <div class="info-label">Date Range</div>
      <div class="info-val">{{ $from }} → {{ $to }}</div>
    </div>
    <div class="info-cell">
      <div class="info-label">Locations</div>
      <div class="info-val">{{ $data['branch_count'] }} {{ $data['branch_count'] === 1 ? 'Branch' : 'Branches' }}</div>
    </div>
  </div>

  <!-- Revenue KPIs -->
  <div class="section-head">Revenue Overview</div>
  <div class="kpi-grid">
    <div class="kpi-cell accent">
      <div class="kpi-val">{{ number_format($data['summary']['total_revenue'], 2) }}</div>
      <div class="kpi-lbl">Gross Revenue</div>
    </div>
    <div class="kpi-cell">
      <div class="kpi-val">{{ number_format($data['summary']['total_revenue'] - $data['summary']['total_refunds'], 2) }}</div>
      <div class="kpi-lbl">Net Revenue</div>
      <div class="kpi-sub">after {{ number_format($data['summary']['total_refunds'], 2) }} in refunds</div>
    </div>
    <div class="kpi-cell">
      <div class="kpi-val">{{ number_format($data['summary']['total_tax'], 2) }}</div>
      <div class="kpi-lbl">Tax Collected</div>
    </div>
    <div class="kpi-cell">
      <div class="kpi-val">{{ number_format($data['summary']['total_discounts'], 2) }}</div>
      <div class="kpi-lbl">Discounts Given</div>
    </div>
  </div>

  <!-- Orders KPIs -->
  <div class="section-head" style="margin-top:14px">Orders & Operations</div>
  <div class="kpi-grid">
    <div class="kpi-cell">
      <div class="kpi-val">{{ number_format($data['summary']['total_orders']) }}</div>
      <div class="kpi-lbl">Completed Orders</div>
    </div>
    <div class="kpi-cell">
      @php $aov = $data['summary']['total_orders'] > 0 ? $data['summary']['total_revenue'] / $data['summary']['total_orders'] : 0; @endphp
      <div class="kpi-val">{{ number_format($aov, 2) }}</div>
      <div class="kpi-lbl">Avg Order Value</div>
    </div>
    <div class="kpi-cell accent">
      <div class="kpi-val">{{ $data['summary']['total_voids'] + $data['summary']['total_cancels'] }}</div>
      <div class="kpi-lbl">Voids &amp; Cancels</div>
      <div class="kpi-sub">{{ $data['summary']['total_voids'] }} voided · {{ $data['summary']['total_cancels'] }} cancelled</div>
    </div>
    <div class="kpi-cell">
      @php $voidRate = ($data['summary']['total_orders'] + $data['summary']['total_voids'] + $data['summary']['total_cancels']) > 0
          ? round(($data['summary']['total_voids'] + $data['summary']['total_cancels']) / ($data['summary']['total_orders'] + $data['summary']['total_voids'] + $data['summary']['total_cancels']) * 100, 1) : 0; @endphp
      <div class="kpi-val">{{ $voidRate }}%</div>
      <div class="kpi-lbl">Void / Cancel Rate</div>
    </div>
  </div>

  <!-- Today vs Yesterday -->
  <div class="section-head" style="margin-top:14px">Today vs Yesterday</div>
  <div class="compare-wrap">
    <div class="compare-cell">
      <div class="cmp-head">Today</div>
      <div class="cmp-val">{{ number_format($data['today']['revenue'], 2) }}</div>
      <div class="cmp-sub">{{ $data['today']['orders'] }} orders</div>
    </div>
    <div class="compare-cell">
      <div class="cmp-head">Yesterday</div>
      <div class="cmp-val">{{ number_format($data['yesterday']['revenue'], 2) }}</div>
      <div class="cmp-sub">{{ $data['yesterday']['orders'] }} orders</div>
    </div>
  </div>

  <!-- Top Branches -->
  @if(count($data['top_branches']) > 0)
  <div class="section-head" style="margin-top:14px">Top Branches by Revenue</div>
  <table>
    <thead>
      <tr>
        <th class="rank" style="width:40px">Rank</th>
        <th>Branch</th>
        <th class="num">Revenue</th>
        <th class="num">Orders</th>
        <th class="num">Avg Order Value</th>
        <th class="num">% of Total</th>
      </tr>
    </thead>
    <tbody>
      @foreach($data['top_branches'] as $i => $b)
      <tr>
        <td class="rank">{{ $i + 1 }}</td>
        <td>{{ $b['name'] }}</td>
        <td class="num">{{ number_format($b['revenue'], 2) }}</td>
        <td class="num">{{ $b['orders'] }}</td>
        <td class="num">{{ $b['orders'] > 0 ? number_format($b['revenue'] / $b['orders'], 2) : '—' }}</td>
        <td class="num">{{ $data['summary']['total_revenue'] > 0 ? number_format($b['revenue'] / $data['summary']['total_revenue'] * 100, 1) : 0 }}%</td>
      </tr>
      @endforeach
    </tbody>
    <tfoot>
      <tr>
        <td colspan="2" style="text-align:right; font-weight:bold;">Total</td>
        <td class="num">{{ number_format($data['summary']['total_revenue'], 2) }}</td>
        <td class="num">{{ $data['summary']['total_orders'] }}</td>
        <td class="num">—</td>
        <td class="num">100%</td>
      </tr>
    </tfoot>
  </table>
  @endif

  <!-- Footer -->
  <div class="footer">
    <div class="footer-left">
      <span class="confidential">CONFIDENTIAL</span> — For internal use, tax filings, and investor reporting only.
    </div>
    <div class="footer-right">
      Powered by DigiDining &nbsp;·&nbsp; {{ now()->format('Y') }}
    </div>
  </div>

</body>
</html>
