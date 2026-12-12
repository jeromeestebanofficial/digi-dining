<?php

namespace App\Http\Controllers\Api\V1\Platform\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AiTextSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        $key = PlatformSetting::getDecrypted(PlatformSetting::KEY_OPENROUTER_API_KEY);
        $selectedModel = PlatformSetting::normalizeModel(
            PlatformSetting::getPlain(PlatformSetting::KEY_OPENROUTER_MODEL)
        );

        return response()->json([
            'has_openrouter_api_key' => is_string($key) && trim($key) !== '',
            'masked_openrouter_api_key' => $this->maskKey($key),
            'selected_model' => $selectedModel,
            'available_models' => $this->availableModels(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'openrouter_api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'selected_model' => ['nullable', 'string', Rule::in(PlatformSetting::OPENROUTER_MODELS)],
        ]);

        if (array_key_exists('openrouter_api_key', $data)) {
            PlatformSetting::putEncrypted(
                PlatformSetting::KEY_OPENROUTER_API_KEY,
                $data['openrouter_api_key']
            );
        }
        PlatformSetting::putPlain(
            PlatformSetting::KEY_OPENROUTER_MODEL,
            PlatformSetting::normalizeModel($data['selected_model'] ?? null)
        );

        $savedModel = PlatformSetting::normalizeModel($data['selected_model'] ?? null);
        $savedKey = PlatformSetting::getDecrypted(PlatformSetting::KEY_OPENROUTER_API_KEY);

        AuditLog::record(
            'platform.settings.ai_text.updated',
            'platform_settings',
            PlatformSetting::KEY_OPENROUTER_MODEL,
            null,
            [
                'has_openrouter_api_key' => is_string($savedKey) && trim($savedKey) !== '',
                'selected_model' => $savedModel,
            ],
        );

        return response()->json([
            'message' => 'AI text settings updated.',
            'has_openrouter_api_key' => is_string($savedKey) && trim($savedKey) !== '',
            'masked_openrouter_api_key' => $this->maskKey($savedKey),
            'selected_model' => $savedModel,
            'available_models' => $this->availableModels(),
        ]);
    }

    private function availableModels(): array
    {
        return [
            [
                'id' => 'nvidia/nemotron-3-super-120b-a12b:free',
                'label' => 'NVIDIA Nemotron 3 Super (free)',
            ],
            [
                'id' => 'meta-llama/llama-3.1-8b-instruct:free',
                'label' => 'Meta Llama 3.1 8B (free)',
            ],
            [
                'id' => 'kwaipilot/kat-coder-pro',
                'label' => 'KwaiPilot Kat Coder Pro ($0.21 / 1M tokens)',
            ],
        ];
    }

    private function maskKey(?string $key): ?string
    {
        if (! is_string($key)) {
            return null;
        }

        $trimmed = trim($key);
        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) <= 8) {
            return '********';
        }

        return str_repeat('*', strlen($trimmed) - 4).substr($trimmed, -4);
    }
}
