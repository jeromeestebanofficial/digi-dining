<?php

namespace App\Http\Controllers\Api\V1\Feedback;

use App\Http\Controllers\Controller;
use App\Models\SystemReport;
use App\Services\FeedbackReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FeedbackReportController extends Controller
{
    public function __construct(
        private readonly FeedbackReportService $notifyService,
    ) {}

    public function store(Request $request): JsonResponse
    {
        if (! config('features.feedback_system')) {
            abort(404);
        }

        $user = $request->user();

        $data = $request->validate([
            'type' => ['required', 'string', Rule::in([SystemReport::TYPE_BUG, SystemReport::TYPE_FEEDBACK])],
            'description' => ['required', 'string', 'max:8000'],
            'severity' => [
                Rule::requiredIf(fn () => $request->input('type') === SystemReport::TYPE_BUG),
                'nullable',
                'string',
                Rule::in(['low', 'medium', 'high']),
            ],
            'metadata' => ['nullable', 'array'],
        ]);

        if ($data['type'] === SystemReport::TYPE_FEEDBACK) {
            $data['severity'] = null;
        }

        $report = SystemReport::create([
            'user_id' => $user->id,
            'type' => $data['type'],
            'description' => $data['description'],
            'severity' => $data['severity'] ?? null,
            'metadata' => $data['metadata'] ?? null,
            'status' => SystemReport::STATUS_NEW,
        ]);

        if ($report->type === SystemReport::TYPE_BUG && $report->severity === 'high') {
            $this->notifyService->notifyHighSeverity($report);
        }

        return response()->json([
            'message' => 'Report submitted.',
            'data' => $report->fresh(),
        ], 201);
    }
}
