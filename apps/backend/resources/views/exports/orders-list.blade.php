<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111827; }
        h1 { font-size: 16px; margin: 0 0 4px 0; }
        .meta { font-size: 10px; color: #4b5563; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #d1d5db; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; font-weight: bold; }
        tr:nth-child(even) td { background: #f9fafb; }
        tfoot th, tfoot td { background: #e5e7eb; font-weight: bold; border-top: 2px solid #9ca3af; }
        .num { text-align: right; white-space: nowrap; }
        .items { max-width: 220px; word-wrap: break-word; }
    </style>
</head>
<body>
    <h1>Orders</h1>
    <div class="meta">{{ $branchName }} · {{ $from }} → {{ $to }}@if(!empty($filterNote)) · {{ $filterNote }}@endif</div>
    <table>
        <thead>
            <tr>
                <th>Order #</th>
                <th>Placed</th>
                <th>Type</th>
                <th>Status</th>
                <th>Source</th>
                <th class="items">Items</th>
                <th class="num">Total</th>
                <th>Payment</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td>{{ $row['order_number'] }}</td>
                    <td>{{ $row['placed_at'] }}</td>
                    <td>{{ str_replace('_', ' ', $row['type']) }}</td>
                    <td>{{ $row['status'] }}</td>
                    <td>{{ $row['source'] }}</td>
                    <td class="items">{{ $row['items_summary'] }}</td>
                    <td class="num">{{ $row['total'] }}</td>
                    <td>{{ $row['payment_status'] }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <th colspan="6" style="text-align: right;">Total</th>
                <th class="num">{{ number_format($grandTotal, 2, '.', '') }}</th>
                <th></th>
            </tr>
        </tfoot>
    </table>
</body>
</html>
