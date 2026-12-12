<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\PurchaseOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PurchaseOrderController extends Controller
{
    public function __construct(private PurchaseOrderService $service) {}

    public function index(Request $request): JsonResponse
    {
        $orders = $this->service->list(
            $request->user(),
            $request->query('branch_id'),
            $request->query('status'),
            (int) $request->query('per_page', 25),
        );
        return response()->json($orders);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user(), $id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        if ($request->has('supplier_id') && $request->input('supplier_id') === '') {
            $request->merge(['supplier_id' => null]);
        }

        $request->validate([
            'supplier_id' => [
                'sometimes',
                'nullable',
                'string',
                Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at'),
            ],
        ]);

        $po = $this->service->updateDraft($request->user(), $id, $request->only(['supplier_id']));

        return response()->json(['message' => 'Purchase order updated.', 'data' => $po]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'                 => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'supplier_id'               => 'nullable|string|exists:suppliers,id',
            'supplier_invoice_ref'      => 'nullable|string|max:120',
            'order_date'                => 'nullable|date',
            'expected_date'             => 'nullable|date',
            'notes'                     => 'nullable|string',
            'tax_exempt'                => 'sometimes|boolean',
            'lines'                     => 'nullable|array',
            'lines.*.catalog_item_id'   => 'required|string|exists:inventory_catalog,id',
            'lines.*.quantity'          => 'required|numeric|min:0.001',
            'lines.*.unit'              => 'required|string|max:30',
            'lines.*.unit_cost'         => 'nullable|numeric|min:0',
            'lines.*.is_taxable'        => 'sometimes|boolean',
        ]);

        $po = $this->service->create($request->user(), $request->all());
        return response()->json(['message' => 'Purchase order created.', 'data' => $po], 201);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'status' => 'required|in:draft,sent,submitted,partial,received,cancelled',
        ]);

        $status = $request->status === 'sent' ? 'submitted' : $request->status;
        $po = $this->service->updateStatus($request->user(), $id, $status);
        return response()->json(['message' => 'Status updated.', 'data' => $po]);
    }

    public function notifySupplier(Request $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->notifySupplierByEmail($request->user(), $id);
            $order = $result['order'];
            $num = $order->po_number ?? $order->id;
            $subject = 'Purchase order '.$num.' — '.config('app.name');

            return response()->json([
                'message' => 'Email sent to supplier and order marked as sent.',
                'data'    => $order,
                'receipt' => [
                    'sent_to' => $result['sent_to'],
                    'sent_at' => now()->toIso8601String(),
                    'subject' => $subject,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Could not send email. Check mail configuration and the supplier email address.',
            ], 500);
        }
    }

    public function receive(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'lines'                       => 'nullable|array',
            'lines.*.line_id'             => 'required|string',
            'lines.*.good_received_qty'   => 'nullable|numeric|min:0',
            'lines.*.received_qty'        => 'nullable|numeric|min:0',
            'lines.*.damaged_qty'         => 'nullable|numeric|min:0',
            'lines.*.rejected_qty'        => 'nullable|numeric|min:0',
            'lines.*.batch_number'        => 'nullable|string|max:100',
            'lines.*.best_before_date'    => 'nullable|date',
            'lines.*.notes'               => 'nullable|string|max:500',
        ]);

        $po = $this->service->receive($request->user(), $id, $request->lines ?? []);
        return response()->json(['message' => 'Purchase order received.', 'data' => $po]);
    }

    public function suggested(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
        ]);

        return response()->json([
            'data' => $this->service->suggestedOrders($request->user(), $request->branch_id),
        ]);
    }

    public function smartSuggest(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
        ]);

        return response()->json([
            'data' => $this->service->smartSuggestGrouped($request->user(), $request->query('branch_id')),
        ]);
    }

    public function createFromSuggestions(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'   => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'supplier_id' => 'nullable|string|exists:suppliers,id',
        ]);

        $po = $this->service->createFromSuggestions($request->user(), $request->branch_id, $request->supplier_id);

        return response()->json([
            'message' => 'Purchase order draft created from par-level suggestions. Send it when ready.',
            'data'    => $po,
        ], 201);
    }

    public function createFromSmartSuggest(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'   => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'supplier_id' => 'nullable|string|exists:suppliers,id',
        ]);

        $po = $this->service->createFromSmartSuggest(
            $request->user(),
            $request->branch_id,
            $request->input('supplier_id'),
        );

        return response()->json([
            'message' => 'Purchase order draft created from Smart Suggest. Send it when ready.',
            'data'    => $po,
        ], 201);
    }

    public function previewFromMenu(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'                        => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'menu_rows'                        => ['required', 'array', 'min:1'],
            'menu_rows.*.menu_item_id'         => ['required', 'string', 'exists:menu_items,id'],
            'menu_rows.*.quantity'           => ['required', 'numeric', 'min:0.0001'],
            'menu_rows.*.menu_item_variant_id' => ['nullable', 'string', 'exists:menu_item_variants,id'],
        ]);

        $data = $this->service->explodeMenuOrderToPurchaseLines(
            $request->user(),
            (string) $request->input('branch_id'),
            $request->input('menu_rows', []),
        );

        return response()->json(['data' => $data]);
    }

    public function createFromMenuOrder(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'                        => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'menu_rows'                        => ['required', 'array', 'min:1'],
            'menu_rows.*.menu_item_id'         => ['required', 'string', 'exists:menu_items,id'],
            'menu_rows.*.quantity'           => ['required', 'numeric', 'min:0.0001'],
            'menu_rows.*.menu_item_variant_id' => ['nullable', 'string', 'exists:menu_item_variants,id'],
        ]);

        $result = $this->service->createDraftPurchaseOrdersFromMenuRows(
            $request->user(),
            (string) $request->input('branch_id'),
            $request->input('menu_rows', []),
        );

        $pos = $result['purchase_orders'];
        $n = count($pos);

        return response()->json([
            'message'  => $n > 1
                ? 'Draft purchase orders created from menu (one per supplier). Send Email on each when ready.'
                : 'Draft purchase order created from menu. Send Email when ready.',
            'data'     => $pos,
            'warnings' => $result['warnings'],
        ], 201);
    }
}
