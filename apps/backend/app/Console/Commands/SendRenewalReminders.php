<?php

namespace App\Console\Commands;

use App\Mail\RenewalReminderMail;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

class SendRenewalReminders extends Command
{
    protected $signature   = 'billing:renewal-reminders';
    protected $description = 'Send renewal reminder emails at 7 days and 3 days before subscription period ends.';

    public function handle(): int
    {
        $windows = [
            7 => [now()->addDays(6), now()->addDays(8)],
            3 => [now()->addDays(2), now()->addDays(4)],
        ];

        foreach ($windows as $days => [$from, $to]) {
            $subscriptions = Subscription::with(['tenant', 'plan'])
                ->whereIn('status', ['active', 'trialing'])
                ->whereBetween('current_period_end', [$from, $to])
                ->get();

            foreach ($subscriptions as $subscription) {
                $cacheKey = "renewal_reminder_sent:{$subscription->id}:{$days}";

                // Idempotency — skip if already sent within the last 24 hours.
                if (Cache::has($cacheKey)) {
                    continue;
                }

                $tenant = $subscription->tenant;
                if (! $tenant) {
                    continue;
                }

                // Find the tenant owner to send the reminder to.
                $owner = User::where('tenant_id', $tenant->id)
                    ->whereHas('role', fn ($q) => $q->where('slug', 'owner'))
                    ->first();

                if (! $owner) {
                    $this->warn("No owner found for tenant {$tenant->id} — skipping.");
                    continue;
                }

                Mail::to($owner->email)->queue(
                    new RenewalReminderMail($tenant, $subscription, $days)
                );

                Cache::put($cacheKey, true, now()->addHours(24));

                $this->info("Sent {$days}-day reminder to {$owner->email} for tenant {$tenant->id}.");
            }
        }

        return self::SUCCESS;
    }
}
