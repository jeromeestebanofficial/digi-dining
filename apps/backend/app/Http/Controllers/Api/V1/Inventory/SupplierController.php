<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\SupplierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SupplierController extends Controller
{
    public function __construct(private SupplierService $service) {}

    public function index(Request $request): JsonResponse
    {
        $suppliers = $this->service->list(
            $request->user(),
            $request->query('search'),
            (int) $request->query('per_page', 25),
        );
        return response()->json($suppliers);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->show($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'name'                 => 'required|string|max:255',
            'supplier_code'        => [
                'nullable', 'string', 'max:64',
                Rule::unique('suppliers', 'supplier_code')->where('tenant_id', $tenantId),
            ],
            'primary_category'     => 'nullable|string|in:meat,dairy,produce,dry_goods,packaging',
            'contact_name'         => 'nullable|string|max:255',
            'email'                => 'nullable|email|max:255',
            'phone'                => 'nullable|string|max:50',
            'whatsapp'             => 'nullable|string|max:50',
            'address'              => 'nullable|string',
            'delivery_days'        => 'nullable|array',
            'delivery_days.*'      => 'string|in:sun,mon,tue,wed,thu,fri,sat',
            'order_cutoff_time'    => 'nullable|date_format:H:i',
            'lead_time_days'       => 'nullable|integer|min:0|max:365',
            'min_order_value'      => 'nullable|numeric|min:0',
            'payment_terms_days'   => 'nullable|integer|min:0|max:365',
            'tax_registration'     => 'nullable|string|max:120',
            'bank_details'         => 'nullable|string',
            'default_tax_rate'     => 'nullable|numeric|min:0|max:100',
            'notes'                => 'nullable|string',
        ]);

        $supplier = $this->service->create($request->user(), $request->all());
        return response()->json(['message' => 'Supplier created.', 'data' => $supplier], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'name'                 => 'nullable|string|max:255',
            'supplier_code'        => [
                'nullable', 'string', 'max:64',
                Rule::unique('suppliers', 'supplier_code')->where('tenant_id', $tenantId)->ignore($id),
            ],
            'primary_category'     => 'nullable|string|in:meat,dairy,produce,dry_goods,packaging',
            'contact_name'         => 'nullable|string|max:255',
            'email'                => 'nullable|email|max:255',
            'phone'                => 'nullable|string|max:50',
            'whatsapp'             => 'nullable|string|max:50',
            'address'              => 'nullable|string',
            'delivery_days'        => 'nullable|array',
            'delivery_days.*'      => 'string|in:sun,mon,tue,wed,thu,fri,sat',
            'order_cutoff_time'    => 'nullable|date_format:H:i',
            'lead_time_days'       => 'nullable|integer|min:0|max:365',
            'min_order_value'      => 'nullable|numeric|min:0',
            'payment_terms_days'   => 'nullable|integer|min:0|max:365',
            'tax_registration'     => 'nullable|string|max:120',
            'bank_details'         => 'nullable|string',
            'default_tax_rate'     => 'nullable|numeric|min:0|max:100',
            'notes'                => 'nullable|string',
        ]);

        $supplier = $this->service->update($id, $request->only([
            'name', 'supplier_code', 'primary_category', 'contact_name', 'email', 'phone', 'whatsapp',
            'address', 'delivery_days', 'order_cutoff_time', 'lead_time_days', 'min_order_value',
            'payment_terms_days', 'tax_registration', 'bank_details', 'default_tax_rate', 'notes',
        ]));

        return response()->json(['message' => 'Updated.', 'data' => $supplier]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->service->delete($id);
        return response()->json(['message' => 'Supplier deleted.']);
    }
}
