<?php

namespace App\Services;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Http;

class OpenRouterTextProcessor
{
    private const FOUNDATION_MAX_CHARS = 7000;
    private const FOUNDATION_CACHE_TTL_SECONDS = 60;

    private static ?string $cachedFoundation = null;
    private static ?int $cachedFoundationAt = null;
    private static ?int $cachedFoundationMtime = null;

    public function processDescription(string $text, array $context = []): string
    {
        $apiKey = PlatformSetting::getDecrypted(PlatformSetting::KEY_OPENROUTER_API_KEY);
        if (! is_string($apiKey) || trim($apiKey) === '') {
            throw new \RuntimeException('OpenRouter API key is not configured in platform settings.');
        }
        $selectedModel = PlatformSetting::normalizeModel(
            PlatformSetting::getPlain(PlatformSetting::KEY_OPENROUTER_MODEL)
        );
        $candidates = array_values(array_unique([
            $selectedModel,
            ...PlatformSetting::OPENROUTER_MODELS,
        ]));

        $lastError = 'OpenRouter request failed.';
        foreach ($candidates as $model) {
            $result = $this->requestCompletion($apiKey, $model, trim($text), $context);
            if ($result['ok'] === true) {
                return (string) $result['text'];
            }

            $message = (string) ($result['error'] ?? 'OpenRouter request failed.');
            $lastError = $message;
            if (! $this->isRetryableModelError($message)) {
                throw new \RuntimeException($message);
            }
        }

        throw new \RuntimeException($lastError);
    }

    private function requestCompletion(string $apiKey, string $model, string $text, array $context): array
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$apiKey,
            'HTTP-Referer' => (string) config('app.url', 'https://digidining.app'),
            'X-Title' => 'DigiDining Feedback Assistant',
        ])
            ->timeout(30)
            ->post('https://openrouter.ai/api/v1/chat/completions', [
                'model' => $model,
                'temperature' => 0.2,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => $this->buildSystemPrompt($context),
                    ],
                    [
                        'role' => 'user',
                        'content' => $text,
                    ],
                ],
            ]);

        if ($response->failed()) {
            return [
                'ok' => false,
                'error' => (string) ($response->json('error.message') ?? 'OpenRouter request failed.'),
            ];
        }

        $improved = trim((string) $response->json('choices.0.message.content', ''));
        if ($improved === '') {
            return [
                'ok' => false,
                'error' => 'OpenRouter returned an empty result.',
            ];
        }

        return [
            'ok' => true,
            'text' => $improved,
        ];
    }

    private function isRetryableModelError(string $message): bool
    {
        $m = strtolower($message);

        return str_contains($m, 'no endpoints found')
            || str_contains($m, 'model not found')
            || str_contains($m, 'provider returned error')
            || str_contains($m, 'not available');
    }

    private function buildSystemPrompt(array $context): string
    {
        $foundation = $this->loadFoundationSpec();

        $contextLines = [];
        if (! empty($context['pathname']) && is_string($context['pathname'])) {
            $contextLines[] = 'Current page path: '.$context['pathname'];
        }
        if (! empty($context['report_type']) && is_string($context['report_type'])) {
            $contextLines[] = 'Report type: '.$context['report_type'];
        }
        if (! empty($context['loc_page_id']) && is_string($context['loc_page_id'])) {
            $contextLines[] = 'Location page id: '.$context['loc_page_id'];
        }
        if (! empty($context['loc_function_id']) && is_string($context['loc_function_id'])) {
            $contextLines[] = 'Location function id: '.$context['loc_function_id'];
        }

        $runtimeContext = empty($contextLines)
            ? 'No extra runtime page context provided.'
            : implode("\n", $contextLines);

        return implode("\n\n", [
            'You are the DigiDining AI text enhancement assistant.',
            'Task: Translate non-English text to English, then refine for clarity, conciseness, structure, grammar, and readability while preserving intent. Remove redundancy. Output only final improved English text.',
            'Constraints: Do not add new facts, do not change severity/intent, do not output markdown or explanations.',
            'Runtime context: '.$runtimeContext,
            'Foundation specification: '.$foundation,
        ]);
    }

    private function loadFoundationSpec(): string
    {
        $path = realpath(base_path('../../prd/ai_text_enhancement_foundation.md'));
        if (! is_string($path) || ! is_file($path)) {
            return 'Foundation spec unavailable. Use default enhancement constraints only.';
        }

        $mtime = @filemtime($path);
        $now = time();
        if (
            self::$cachedFoundation !== null
            && self::$cachedFoundationAt !== null
            && ($now - self::$cachedFoundationAt) < self::FOUNDATION_CACHE_TTL_SECONDS
            && self::$cachedFoundationMtime === ($mtime === false ? null : (int) $mtime)
        ) {
            return self::$cachedFoundation;
        }

        $raw = file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            return 'Foundation spec unavailable. Use default enhancement constraints only.';
        }

        $normalized = preg_replace('/\s+/', ' ', trim($raw)) ?? trim($raw);
        $result = mb_substr($normalized, 0, self::FOUNDATION_MAX_CHARS);

        self::$cachedFoundation = $result;
        self::$cachedFoundationAt = $now;
        self::$cachedFoundationMtime = $mtime === false ? null : (int) $mtime;

        return $result;
    }
}
