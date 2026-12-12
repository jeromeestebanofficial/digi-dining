<?php

namespace App\Services;

use App\Models\BranchSettings;
use App\Models\QrCode;
use App\Models\RestaurantTable;
use App\Models\TableSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

class TableSessionService
{
    /**
     * Ensures an active {@see TableSession} exists for the table (POS dine-in, manual occupy-on-floor, etc.).
     * Reuses an existing active session or creates one with an active QR (creating QR if missing).
     *
     * @return string Session id
     */
    public function ensureActiveSession(string $tenantId, string $branchId, string $tableId, User $user): string
    {
        $table = RestaurantTable::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('id', $tableId)
            ->where('is_active', true)
            ->first();

        if ($table === null) {
            throw new InvalidArgumentException('Table not found or inactive for this branch.');
        }

        $existing = TableSession::query()
            ->where('table_id', $tableId)
            ->where('status', 'active')
            ->latest('opened_at')
            ->first();

        if ($existing !== null) {
            return $existing->id;
        }

        $qr = QrCode::query()
            ->where('table_id', $table->id)
            ->where('is_active', 1)
            ->latest('created_at')
            ->first();

        if ($qr === null) {
            $qr = QrCode::create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $table->tenant_id,
                'branch_id' => $table->branch_id,
                'table_id' => $table->id,
                'token' => Str::random(64),
                'is_active' => 1,
                'generated_by' => $user->id,
                'expires_at' => $this->defaultQrExpiryForBranch($table->branch_id),
            ]);
        }

        $session = TableSession::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'table_id' => $tableId,
            'qr_code_id' => $qr->id,
            'token' => Str::random(64),
            'status' => 'active',
            'opened_at' => now(),
            'expires_at' => now()->addYear(),
        ]);

        return $session->id;
    }

    private function defaultQrExpiryForBranch(string $branchId): Carbon
    {
        $days = BranchSettings::where('branch_id', $branchId)
            ->where('key', 'qr_code_expiry_days')
            ->value('value');

        if ($days && is_numeric($days) && (int) $days > 0) {
            return now()->addDays((int) $days);
        }

        return now()->addYears(10);
    }
}
