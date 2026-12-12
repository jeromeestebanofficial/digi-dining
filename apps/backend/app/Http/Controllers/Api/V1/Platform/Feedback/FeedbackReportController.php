<?php

namespace App\Http\Controllers\Api\V1\Platform\Feedback;

use App\Http\Controllers\Controller;
use App\Models\SystemReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cross-tenant in-app feedback & bug reports (DigiDining platform admin only).
 */
class FeedbackReportController extends Controller
{
    private const STATUS_NEW = 'new';
    private const STATUS_RESOLVED = 'resolved';

    public function index(Request $request): JsonResponse
    {
        if (! config('features.feedback_system')) {
            abort(404);
        }

        $validated = $request->validate([
            'tenant_id' => ['nullable', 'string', 'max:36'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
            'page'      => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 20);

        $query = SystemReport::query()
            ->with([
                'submitter:id,name,email,role_id',
                'submitter.role:id,name,display_name',
                'tenant:id,name,subdomain,slug',
            ])
            ->orderByDesc('created_at');

        if (! empty($validated['tenant_id'])) {
            $query->where('tenant_id', $validated['tenant_id']);
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data'         => $paginator->items(),
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
            'per_page'     => $paginator->perPage(),
            'total'        => $paginator->total(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if (! config('features.feedback_system')) {
            abort(404);
        }

        $report = SystemReport::query()
            ->with([
                'submitter:id,name,email,role_id',
                'submitter.role:id,name,display_name',
                'tenant:id,name,subdomain,slug,email',
            ])
            ->findOrFail($id);

        return response()->json(['data' => $report]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        if (! config('features.feedback_system')) {
            abort(404);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:' . self::STATUS_NEW . ',' . self::STATUS_RESOLVED],
        ]);

        $report = SystemReport::query()->findOrFail($id);
        $report->status = $validated['status'] ?? self::STATUS_RESOLVED;
        $report->save();
        $report->refresh();

        return response()->json(['data' => $report]);
    }
}
