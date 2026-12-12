<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Purchase Order</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:Arial,sans-serif;color:#1f2937;">
    <div style="max-width:680px;margin:28px auto;padding:0 14px;">
        <div style="background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
            <div style="background:#111827;padding:22px 28px;">
                <div style="color:#ffffff;font-size:18px;font-weight:700;letter-spacing:0.02em;">{{ config('app.name') }}</div>
            </div>

            <div style="padding:30px 28px;">
                <p style="margin:0 0 10px;color:#e34234;font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;">Purchase Order</p>
                <h1 style="margin:0 0 14px;font-size:24px;line-height:1.3;color:#111827;">Purchase Order {{ $purchaseOrder->po_number ?? substr($purchaseOrder->id, 0, 8) }}</h1>

                <p style="margin:0 0 14px;font-size:14px;line-height:1.65;color:#374151;">
                    Please review the purchase order details below from <strong>{{ config('app.name') }}</strong>
                    @if($purchaseOrder->branch?->name)
                        ({{ $purchaseOrder->branch->name }})
                    @endif.
                </p>

                <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:14px 0 18px;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;">
                    <tr>
                        <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#6b7280;width:35%;">PO Number</td>
                        <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#111827;font-weight:600;">{{ $purchaseOrder->po_number ?? substr($purchaseOrder->id, 0, 8) }}</td>
                    </tr>
                    @if($purchaseOrder->order_date)
                    <tr>
                        <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#6b7280;">Order Date</td>
                        <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#111827;font-weight:600;">{{ $purchaseOrder->order_date }}</td>
                    </tr>
                    @endif
                    @if($purchaseOrder->expected_date)
                    <tr>
                        <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#6b7280;">Expected Date</td>
                        <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#111827;font-weight:600;">{{ $purchaseOrder->expected_date }}</td>
                    </tr>
                    @endif
                    @if($purchaseOrder->notes)
                    <tr>
                        <td style="padding:10px 12px;font-size:13px;color:#6b7280;vertical-align:top;">Notes</td>
                        <td style="padding:10px 12px;font-size:13px;color:#111827;font-weight:600;">{{ $purchaseOrder->notes }}</td>
                    </tr>
                    @endif
                </table>

                <table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;font-size:13px;">
                    <thead>
                        <tr style="background:#f9fafb;">
                            <th align="left" style="padding:10px 12px;border-bottom:1px solid #e5e7eb;color:#374151;">Item</th>
                            <th align="right" style="padding:10px 12px;border-bottom:1px solid #e5e7eb;color:#374151;">Quantity</th>
                            <th align="left" style="padding:10px 12px;border-bottom:1px solid #e5e7eb;color:#374151;">Unit</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($purchaseOrder->lines as $line)
                            <tr>
                                <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;color:#111827;">{{ $line->catalogItem?->name ?? 'Item' }}</td>
                                <td align="right" style="padding:10px 12px;border-bottom:1px solid #e5e7eb;color:#111827;">{{ rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.') }}</td>
                                <td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;color:#111827;">{{ $line->unit }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div style="padding:18px 28px 24px;font-size:12px;line-height:1.6;color:#6b7280;background:#fafafa;border-top:1px solid #e5e7eb;">
                Please confirm receipt of this purchase order and expected fulfillment timing.<br />
                Thank you.
            </div>
        </div>
    </div>
</body>
</html>
