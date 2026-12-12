<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\PayableDueDate;
use App\Support\UserNotificationTypes;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierInvoiceService
{
    /**
     * Open payables for dashboard: overdue, due soon (0–3 days), upcoming (4+ days), all unpaid.
     *
     * @return array{overdue: \Illuminate\Support\Collection, due_soon: \Illuminate\Support\Collection, upcoming: \Illuminate\Support\Collection, counts: array{overdue: int, due_soon: int, upcoming: int}}
     */
    public function dashboardSummary(User $actor, ?string $branchId = null): array
    {
        $today = Carbon::today();
        $soonEnd = $today->copy()->addDays(3)->endOfDay();

        $base = SupplierInvoice::query()
            ->with('supplier')
            ->where('tenant_id', $actor->tenant_id)
            ->whereNull('paid_at');

        if ($branchId !== null && $branchId !== '') {
            $base->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id')->orWhere('branch_id', $branchId);
            });
        }

        $all = (clone $base)->orderBy('due_date')->get();

        $overdue = $all->filter(fn ($inv) => Carbon::parse($inv->due_date)->lt($today))->values();
        $dueSoon = $all->filter(function ($inv) use ($today, $soonEnd) {
            $d = Carbon::parse($inv->due_date)->startOfDay();
            return $d->gte($today) && $d->lte($soonEnd);
        })->values();
        $upcoming = $all->filter(function ($inv) use ($soonEnd) {
            return Carbon::parse($inv->due_date)->gt($soonEnd);
        })->values();

        return [
            'overdue'  => $overdue,
            'due_soon' => $dueSoon,
            'upcoming' => $upcoming,
            'counts'   => [
                'overdue'  => $overdue->count(),
                'due_soon' => $dueSoon->count(),
                'upcoming' => $upcoming->count(),
            ],
        ];
    }

    public function create(User $actor, array $data): SupplierInvoice
    {
        $supplier = Supplier::where('tenant_id', $actor->tenant_id)->findOrFail($data['supplier_id']);

        $terms = isset($data['payment_terms_days'])
            ? (int) $data['payment_terms_days']
            : (int) $supplier->payment_terms_days;

        $invoiceDate = $data['invoice_date'];
        $dueDate = PayableDueDate::fromInvoiceDate($invoiceDate, $terms);

        if (!empty($data['branch_id'])) {
            BranchAccess::assertResourceBranch($actor, (string) $data['branch_id']);
        }

        $inv = SupplierInvoice::create([
            'tenant_id'           => $actor->tenant_id,
            'branch_id'             => $data['branch_id'] ?? null,
            'supplier_id'           => $supplier->id,
            'invoice_ref'           => $data['invoice_ref'] ?? null,
            'invoice_date'          => $invoiceDate,
            'amount'                => $data['amount'],
            'payment_terms_days'    => $terms,
            'due_date'              => $dueDate,
            'notes'                 => $data['notes'] ?? null,
        ]);

        $fresh = $inv->fresh()->load('supplier');

        // Notify tenant managers/owners of the new payable.
        $ref      = $fresh->invoice_ref ? " ({$fresh->invoice_ref})" : '';
        $dueLabel = \Carbon\Carbon::parse($fresh->due_date)->toFormattedDateString();
        app(UserNotificationDeliveryService::class)->notifyTenantManagers(
            (string) $actor->tenant_id,
            $fresh->branch_id,
            UserNotificationTypes::SUPPLIER_PAYABLE_CREATED,
            "New payable — {$fresh->supplier?->name}",
            "Invoice{$ref} of {$fresh->amount} due {$dueLabel} recorded for {$fresh->supplier?->name}.",
            ['invoice_id' => $fresh->id, 'deep_link' => '/notifications'],
        );

        return $fresh;
    }

    public function markPaid(User $actor, string $id): SupplierInvoice
    {
        $inv = SupplierInvoice::where('tenant_id', $actor->tenant_id)->findOrFail($id);

        if ($inv->branch_id !== null && $inv->branch_id !== '') {
            BranchAccess::assertResourceBranch($actor, (string) $inv->branch_id);
        }

        if ($inv->paid_at !== null) {
            throw ValidationException::withMessages(['paid_at' => 'Already marked as paid.']);
        }

        $inv->update(['paid_at' => now()]);

        return $inv->fresh()->load('supplier');
    }
}
