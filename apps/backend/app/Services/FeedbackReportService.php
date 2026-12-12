<?php

namespace App\Services;

use App\Models\SystemReport;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class FeedbackReportService
{
    /**
     * Log and optionally email when a high-severity bug is filed.
     */
    public function notifyHighSeverity(SystemReport $report): void
    {
        Log::warning('feedback.high_severity_bug', [
            'report_id' => $report->id,
            'tenant_id' => $report->tenant_id,
            'user_id' => $report->user_id,
            'type' => $report->type,
            'severity' => $report->severity,
        ]);

        $to = $this->resolveNotifyEmail($report->tenant_id);
        if ($to === null || $to === '') {
            return;
        }

        $lines = [
            'High-severity bug report',
            'Report ID: '.$report->id,
            'Tenant: '.$report->tenant_id,
            'Submitted by user: '.$report->user_id,
            '',
            substr((string) $report->description, 0, 2000),
        ];
        $body = implode("\n", $lines);

        try {
            Mail::raw($body, function ($message) use ($to, $report): void {
                $message->to($to)
                    ->subject('['.config('app.name').'] High severity bug report '.$report->id);
            });
        } catch (\Throwable $e) {
            Log::warning('feedback.high_severity_mail_failed', [
                'report_id' => $report->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function resolveNotifyEmail(string $tenantId): ?string
    {
        $support = TenantSettings::query()
            ->where('tenant_id', $tenantId)
            ->where('key', 'support_email')
            ->value('value');
        if (is_string($support) && filter_var(trim($support), FILTER_VALIDATE_EMAIL)) {
            return trim($support);
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant && is_string($tenant->email) && filter_var($tenant->email, FILTER_VALIDATE_EMAIL)) {
            return $tenant->email;
        }

        $owner = User::query()
            ->where('tenant_id', $tenantId)
            ->whereHas('role', fn ($q) => $q->where('name', 'owner'))
            ->orderBy('created_at')
            ->first();

        if ($owner && is_string($owner->email) && filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            return $owner->email;
        }

        return null;
    }
}
