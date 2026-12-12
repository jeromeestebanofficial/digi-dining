<?php

namespace App\Http\Controllers\Api\V1\Feedback;

use App\Http\Controllers\Controller;
use App\Services\OpenRouterTextProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeedbackTextController extends Controller
{
    public function __construct(
        private readonly OpenRouterTextProcessor $processor,
    ) {}

    public function processDescription(Request $request): JsonResponse
    {
        if (! config('features.feedback_system')) {
            abort(404);
        }

        $data = $request->validate([
            'description' => ['required', 'string', 'max:8000'],
            'pathname' => ['nullable', 'string', 'max:255'],
            'report_type' => ['nullable', 'string', 'max:32'],
            'loc_page_id' => ['nullable', 'string', 'max:64'],
            'loc_function_id' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $improved = $this->processor->processDescription((string) $data['description'], [
                'pathname' => $data['pathname'] ?? null,
                'report_type' => $data['report_type'] ?? null,
                'loc_page_id' => $data['loc_page_id'] ?? null,
                'loc_function_id' => $data['loc_function_id'] ?? null,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable) {
            return response()->json(['message' => 'Could not process description.'], 500);
        }

        return response()->json([
            'improved_text' => $improved,
        ]);
    }
}
