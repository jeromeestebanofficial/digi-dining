<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Subscription Renewal Reminder</title>
  <style>
    body { margin: 0; padding: 0; background: #f4f6f8; font-family: Arial, sans-serif; color: #1f2937; }
    .container { max-width: 620px; margin: 28px auto; padding: 0 14px; }
    .card { background: #ffffff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
    .header { background: #111827; padding: 22px 28px; }
    .brand { color: #ffffff; font-size: 18px; font-weight: 700; letter-spacing: 0.02em; }
    .content { padding: 30px 28px; }
    .eyebrow { margin: 0 0 10px; color: #e34234; font-size: 12px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; }
    h1 { margin: 0 0 14px; font-size: 24px; line-height: 1.3; color: #111827; }
    p { margin: 0 0 14px; font-size: 14px; line-height: 1.65; color: #374151; }
    .summary { margin: 16px 0 18px; border: 1px solid #e5e7eb; border-radius: 8px; overflow: hidden; }
    .row { display: flex; justify-content: space-between; gap: 12px; padding: 10px 12px; border-bottom: 1px solid #e5e7eb; font-size: 13px; }
    .row:last-child { border-bottom: none; }
    .key { color: #6b7280; }
    .val { color: #111827; font-weight: 600; text-align: right; }
    ul { margin: 0 0 18px 18px; padding: 0; color: #374151; }
    li { margin: 0 0 8px; font-size: 14px; line-height: 1.6; }
    .btn-wrap { margin: 22px 0 10px; }
    .btn { display: inline-block; background: #e34234; color: #ffffff !important; text-decoration: none; padding: 12px 22px; border-radius: 8px; font-size: 14px; font-weight: 700; }
    .footer { padding: 18px 28px 24px; font-size: 12px; line-height: 1.6; color: #6b7280; background: #fafafa; border-top: 1px solid #e5e7eb; }
  </style>
</head>
<body>
  <div class="container">
    <div class="card">
    <div class="header">
      <div class="brand">DigiDining</div>
    </div>

    <div class="content">
      <div class="eyebrow">Billing Reminder</div>
      <h1>Your subscription renews in {{ $daysRemaining }} {{ $daysRemaining === 1 ? 'day' : 'days' }}</h1>

      <p>
        Hello {{ $tenant->name }},
      </p>
      <p>Your subscription is scheduled for automatic renewal. Please review the summary below to ensure your billing details are current.</p>

      <div class="summary">
        <div class="row">
          <span class="key">Plan</span>
          <span class="val">{{ $subscription->plan?->name ?? '—' }}</span>
        </div>
        <div class="row">
          <span class="key">Renewal Date</span>
          <span class="val">{{ $subscription->current_period_end?->format('F j, Y') ?? '—' }}</span>
        </div>
        <div class="row">
          <span class="key">Amount</span>
          <span class="val">
            @if($subscription->plan)
              {{ strtoupper($subscription->plan->currency ?? 'USD') }}
              ${{ number_format((float) $subscription->plan->price_monthly, 2) }}/mo
            @else
              —
            @endif
          </span>
        </div>
      </div>

      <ul>
        <li>If no changes are required, no action is needed.</li>
        <li>To avoid interruption, confirm your payment method is up to date.</li>
        <li>You can update, change, or cancel your plan before the renewal date.</li>
      </ul>

      <div class="btn-wrap">
        <a href="{{ config('services.tenant.frontend_url') }}/manage-subscription-plan" class="btn">Manage Subscription</a>
      </div>
    </div>

    <div class="footer">
      You are receiving this notice because you are the account owner.<br />
      &copy; {{ date('Y') }} DigiDining. All rights reserved.
    </div>
    </div>
  </div>
</body>
</html>
