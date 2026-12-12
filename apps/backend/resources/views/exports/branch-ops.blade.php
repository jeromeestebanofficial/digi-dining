<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #111827; padding: 32px 36px; }

  .header { display: table; width: 100%; margin-bottom: 24px; }
  .header-brand { display: table-cell; vertical-align: middle; }
  .brand-name { font-size: 18px; font-weight: bold; color: #e34234; letter-spacing: -0.5px; }
  .brand-sub  { font-size: 9px; color: #6b7280; letter-spacing: 0.06em; text-transform: uppercase; margin-top: 1px; }
  .header-meta { display: table-cell; vertical-align: middle; text-align: right; }
  .meta-title  { font-size: 13px; font-weight: bold; color: #111827; }
  .meta-period { font-size: 9px; color: #6b7280; margin-top: 3px; }
  .meta-gen    { font-size: 8px; color: #9ca3af; margin-top: 2px; }

  .divider { height: 2px; background: #e34234; margin-bottom: 20px; }

  .info-strip { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 4px; padding: 10px 14px; margin-bottom: 20px; display: table; width: 100%; }
  .info-cell  { display: table-cell; }
  .info-label { font-size: 8px; text-transform: uppercase; letter-spacing: 0.08em; color: #9ca3af; font-weight: bold; }
  .info-val   { font-size: 11px; font-weight: bold; color: #111827; margin-top: 2px; }

  .section-head { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.1em; color: #6b7280; margin-bottom: 8px; margin-top: 18px; border-bottom: 1px solid #e5e7eb; padding-bottom: 4px; }

  .kpi-grid { display: table; width: 100%; border-collapse: separate; border-spacing: 6px 0; }
  .kpi-cell { display: table-cell; background: #fff; border: 1px solid #e5e7eb; border-radius: 4px; padding: 10px 12px; vertical-align: top; }
  .kpi-cell.warn { border-left: 3px solid #e34234; }
  .kpi-cell.ok   { border-left: 3px solid #10b981; }
  .kpi-val  { font-size: 15px; font-weight: bold; color: #111827; }
  .kpi-lbl  { font-size: 8px; text-transform: uppercase; letter-spacing: 0.06em; color: #6b7280; margin-top: 2px; }
  .kpi-sub  { font-size: 8px; color: #9ca3af; margin-top: 1px; }

  table { width: 100%; border-collapse: collapse; }
  th, td { border: 1px solid #e5e7eb; padding: 5px 8px; text-align: left; vertical-align: top; }
  th { background: #f3f4f6; font-weight: bold; font-size: 8.5px; text-transform: uppercase; letter-spacing: 0.06em; color: #374151; }
  td { font-size: 9px; }
  tr:nth-child(even) td { background: #f9fafb; }
  .num { text-align: right; font-variant-numeric: tabular-nums; }
  .badge { display: inline-block; padding: 1px 7px; border-radius: 99px; font-size: 8px; font-weight: bold; text-transform: uppercase; }
  .badge-void   { background: #fef2f2; color: #e34234; }
  .badge-cancel { background: #fffbeb; color: #d97706; }

  .footer { margin-top: 28px; padding-top: 10px; border-top: 1px solid #e5e7eb; display: table; width: 100%; }
  .footer-left  { display: table-cell; font-size: 8px; color: #9ca3af; }
  .footer-right { display: table-cell; text-align: right; font-size: 8px; color: #9ca3af; }
  .confidential { font-weight: bold; color: #6b7280; }
  .empty-note { font-size: 9px; color: #6b7280; padding: 12px 0; }
</style>
</head>
<body>

  <div class="header">
    <div class="header-brand">
      <div class="brand-name">DigiDining</div>
      <div class="brand-sub">Restaurant Management Platform</div>
    </div>
    <div class="header-meta">
      <div class="meta-title">Branch Operations Report</div>
      <div class="meta-period">{{ $branchName }}</div>
      <div class="meta-gen">Generated {{ now()->format('F j, Y \a\t g:i A') }}</div>
    </div>
  </div>
  <div class="divider"></div>

  <div class="info-strip">
    <div class="info-cell">
      <div class="info-label">Branch</div>
      <div class="info-val">{{ $branchName }}</div>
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
      <div class="info-label">Generated</div>
      <div class="info-val">{{ now()->format('M j, Y') }}</div>
    </div>
  </div>

  <!-- Operations snapshot -->
  <div class="section-head">Operations Snapshot</div>
  <div class="kpi-grid">
    @php
      $occ = $data['occupancy'];
      $occClass = $occ['rate'] >= 80 ? 'warn' : 'ok';
      $sa = $data['stock_alerts'];
      $saClass = $sa['oos'] > 0 ? 'warn' : ($sa['low_stock'] > 0 ? '' : 'ok');
      $avg = $data['avg_fulfillment_seconds'];
    @endphp
    <div class="kpi-cell {{ $occClass }}">
      <div class="kpi-val">{{ $occ['active'] }} / {{ $occ['total'] }}</div>
      <div class="kpi-lbl">Table Occupancy</div>
      <div class="kpi-sub">{{ $occ['rate'] }}% occupied</div>
    </div>
    <div class="kpi-cell {{ $saClass }}">
      <div class="kpi-val">{{ $sa['oos'] }} OOS &nbsp;·&nbsp; {{ $sa['low_stock'] }} Low</div>
      <div class="kpi-lbl">Stock Alerts</div>
      <div class="kpi-sub">{{ $sa['total'] }} items need attention</div>
    </div>
    <div class="kpi-cell">
      @if($avg !== null)
        <div class="kpi-val">{{ floor($avg / 60) }}m {{ $avg % 60 }}s</div>
      @else
        <div class="kpi-val" style="color:#9ca3af">—</div>
      @endif
      <div class="kpi-lbl">Avg Fulfillment Time</div>
      <div class="kpi-sub">received → served</div>
    </div>
  </div>

  <!-- Voids & Cancels -->
  <div class="section-head" style="margin-top:14px">Voids &amp; Cancellations</div>
  @if(count($data['recent_voids']) > 0)
    @php
      $voidTotal = collect($data['recent_voids'])->where('status','voided')->sum('total_amount');
      $cancelTotal = collect($data['recent_voids'])->where('status','canceled')->sum('total_amount');
      $lostTotal = $voidTotal + $cancelTotal;
    @endphp
    <table>
      <thead>
        <tr>
          <th>Order #</th>
          <th>Status</th>
          <th class="num">Amount</th>
          <th>Date</th>
          <th>Time</th>
        </tr>
      </thead>
      <tbody>
        @foreach($data['recent_voids'] as $v)
          @php $dt = new DateTime($v['created_at']); @endphp
          <tr>
            <td>#{{ $v['order_number'] }}</td>
            <td><span class="badge badge-{{ $v['status'] === 'voided' ? 'void' : 'cancel' }}">{{ ucfirst($v['status']) }}</span></td>
            <td class="num">{{ number_format($v['total_amount'], 2) }}</td>
            <td>{{ $dt->format('M j, Y') }}</td>
            <td>{{ $dt->format('g:i A') }}</td>
          </tr>
        @endforeach
      </tbody>
      <tfoot>
        <tr>
          <td colspan="2" style="text-align:right; font-weight:bold; background:#f3f4f6;">Lost Revenue</td>
          <td class="num" style="font-weight:bold; background:#fef2f2; color:#e34234;">{{ number_format($lostTotal, 2) }}</td>
          <td colspan="2" style="background:#f3f4f6;"></td>
        </tr>
      </tfoot>
    </table>
  @else
    <p class="empty-note">&#10003; No voids or cancellations recorded in this period.</p>
  @endif

  <div class="footer">
    <div class="footer-left">
      <span class="confidential">CONFIDENTIAL</span> — Internal operations report.
    </div>
    <div class="footer-right">
      Powered by DigiDining &nbsp;·&nbsp; {{ now()->format('Y') }}
    </div>
  </div>

</body>
</html>
