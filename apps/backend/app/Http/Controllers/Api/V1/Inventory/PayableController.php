<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\SupplierInvoiceService;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PayableController extends Controller
{
    public function __construct(private SupplierInvoiceService $service) {}

    public function dashboard(Request $request): JsonResponse
    {
        $branchFilter = BranchAccess::resolveListBranchId($request->user(), $request->query('branch_id'));

        $summary = $this->service->dashboardSummary(
            $request->user(),
            $branchFilter
        );

        return response()->json([
            'data' => [
                'overdue'  => $summary['overdue']->map(fn ($i) => $this->serializeInvoice($i)),
                'due_soon' => $summary['due_soon']->map(fn ($i) => $this->serializeInvoice($i)),
                'upcoming' => $summary['upcoming']->map(fn ($i) => $this->serializeInvoice($i)),
                'counts'   => $summary['counts'],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'supplier_id'         => ['required', 'string', Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)],
            'branch_id'             => ['nullable', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'invoice_ref'           => 'nullable|string|max:120',
            'invoice_date'          => 'required|date',
            'amount'                => 'required|numeric|min:0.01',
            'payment_terms_days'    => 'nullable|integer|min:0|max:365',
            'notes'                 => 'nullable|string',
        ]);

        $inv = $this->service->create($request->user(), $request->all());

        return response()->json(['message' => 'Payable recorded.', 'data' => $this->serializeInvoice($inv)], 201);
    }

    public function markPaid(Request $request, string $id): JsonResponse
    {
        $inv = $this->service->markPaid($request->user(), $id);

        return response()->json(['message' => 'Marked as paid.', 'data' => $this->serializeInvoice($inv)]);
    }

    private function serializeInvoice(\App\Models\SupplierInvoice $i): array
    {
        return [
            'id'                  => $i->id,
            'supplier_id'         => $i->supplier_id,
            'supplier'            => $i->supplier ? ['id' => $i->supplier->id, 'name' => $i->supplier->name] : null,
            'branch_id'           => $i->branch_id,
            'invoice_ref'         => $i->invoice_ref,
            'invoice_date'        => $i->invoice_date?->toDateString(),
            'amount'              => (float) $i->amount,
            'payment_terms_days'  => (int) $i->payment_terms_days,
            'due_date'            => $i->due_date?->toDateString(),
            'paid_at'             => $i->paid_at?->toIso8601String(),
            'notes'               => $i->notes,
        ];
    }
}
