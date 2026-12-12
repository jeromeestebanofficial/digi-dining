<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class PlatformSetting extends Model
{
    public const KEY_OPENROUTER_API_KEY = 'openrouter_api_key';
    public const KEY_OPENROUTER_MODEL = 'openrouter_model';
    public const DEFAULT_OPENROUTER_MODEL = 'nvidia/nemotron-3-super-120b-a12b:free';

    public const OPENROUTER_MODELS = [
        'nvidia/nemotron-3-super-120b-a12b:free',
        'meta-llama/llama-3.1-8b-instruct:free',
        'kwaipilot/kat-coder-pro',
    ];

    public const LEGACY_MODEL_ALIASES = [
        'nvidia/llama-3.1-nemotron-70b-instruct:free' => 'nvidia/nemotron-3-super-120b-a12b:free',
    ];

    protected $table = 'platform_settings';

    protected $fillable = [
        'key',
        'value',
    ];

    public static function getDecrypted(string $key): ?string
    {
        $raw = static::query()->where('key', $key)->value('value');
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function putEncrypted(string $key, ?string $value): void
    {
        $clean = is_string($value) ? trim($value) : '';
        if ($clean === '') {
            static::query()->where('key', $key)->delete();

            return;
        }

        static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => Crypt::encryptString($clean)],
        );
    }

    public static function getPlain(string $key): ?string
    {
        $raw = static::query()->where('key', $key)->value('value');

        if (! is_string($raw)) {
            return null;
        }

        $clean = trim($raw);

        return $clean === '' ? null : $clean;
    }

    public static function putPlain(string $key, ?string $value): void
    {
        $clean = is_string($value) ? trim($value) : '';
        if ($clean === '') {
            static::query()->where('key', $key)->delete();

            return;
        }

        static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $clean],
        );
    }

    public static function normalizeModel(?string $model): string
    {
        $raw = is_string($model) ? trim($model) : '';
        if ($raw === '') {
            return self::DEFAULT_OPENROUTER_MODEL;
        }

        $mapped = self::LEGACY_MODEL_ALIASES[$raw] ?? $raw;
        if (! in_array($mapped, self::OPENROUTER_MODELS, true)) {
            return self::DEFAULT_OPENROUTER_MODEL;
        }

        return $mapped;
    }
}
