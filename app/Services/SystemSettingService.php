<?php

namespace App\Services;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemSettingService
{
    protected array $cache = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $value = $this->readFromDatabase($key);

        if ($value === null) {
            $value = $default ?? $this->fallbackConfig($key);
        }

        $this->cache[$key] = $value;

        return $value;
    }

    public function set(string $key, mixed $value, array $meta = []): void
    {
        $isEncrypted = (bool) ($meta['is_encrypted'] ?? false);
        $storedValue = $value;

        if ($isEncrypted && is_string($value) && $value !== '') {
            $storedValue = Crypt::encryptString($value);
        } elseif (is_bool($value)) {
            $storedValue = $value ? '1' : '0';
        } elseif (is_array($value)) {
            $storedValue = json_encode($value);
        }

        SystemSetting::query()->updateOrCreate(
            ['key' => $key],
            [
                'group' => $meta['group'] ?? 'general',
                'value' => $storedValue,
                'is_encrypted' => $isEncrypted,
                'type' => $meta['type'] ?? 'string',
                'label' => $meta['label'] ?? $key,
                'description' => $meta['description'] ?? null,
                'updated_by' => $meta['updated_by'] ?? auth()->id(),
            ]
        );

        unset($this->cache[$key]);
    }

    public function getMaskedSecret(string $key, ?string $envConfigKey = null): array
    {
        $dbValue = $this->readFromDatabase($key);
        if (is_string($dbValue) && $dbValue !== '') {
            return [
                'has_value' => true,
                'source' => 'database',
                'masked' => $this->maskSecret($dbValue),
            ];
        }

        $envValue = $envConfigKey ? config($envConfigKey) : null;
        if (is_string($envValue) && $envValue !== '') {
            return [
                'has_value' => true,
                'source' => 'env',
                'masked' => $this->maskSecret($envValue),
            ];
        }

        return [
            'has_value' => false,
            'source' => 'none',
            'masked' => 'Belum dikonfigurasi',
        ];
    }

    public function resolveSecret(string $dbKey, string $envConfigKey): string
    {
        $dbValue = $this->readFromDatabase($dbKey);
        if (is_string($dbValue) && trim($dbValue) !== '') {
            return trim($dbValue);
        }

        return trim((string) config($envConfigKey, ''));
    }

    public function maskSecret(string $secret): string
    {
        $length = strlen($secret);
        if ($length <= 8) {
            return str_repeat('•', max(4, $length));
        }

        return substr($secret, 0, 4) . str_repeat('•', 8) . substr($secret, -4);
    }

    protected function readFromDatabase(string $key): mixed
    {
        try {
            if (! Schema::hasTable('system_settings')) {
                return null;
            }

            $setting = SystemSetting::query()->where('key', $key)->first();
            if (! $setting || $setting->value === null || $setting->value === '') {
                return null;
            }

            $raw = $setting->value;
            if ($setting->is_encrypted) {
                $raw = Crypt::decryptString($raw);
            }

            return match ($setting->type) {
                'boolean' => filter_var($raw, FILTER_VALIDATE_BOOLEAN),
                'integer' => (int) $raw,
                'json' => json_decode($raw, true),
                default => $raw,
            };
        } catch (Throwable) {
            return null;
        }
    }

    protected function fallbackConfig(string $key): mixed
    {
        return match ($key) {
            'hospital_name' => config('ai_soap.hospital.name'),
            'hospital_default_department' => config('ai_soap.hospital.department_default'),
            'hospital_report_title' => config('ai_soap.hospital.report_title'),
            'hospital_address' => config('ai_soap.hospital.address'),
            'ai_provider' => config('ai_soap.ai.provider'),
            'ai_model' => config('ai_soap.ai.model'),
            'ai_endpoint' => config('ai_soap.ai.endpoint'),
            'ai_system_prompt' => config('ai_soap.ai.system_prompt'),
            'ai_fallback_enabled' => config('ai_soap.ai.fallback_enabled'),
            'ocr_provider' => config('ai_soap.ocr.provider'),
            'ocr_model' => config('ai_soap.ocr.model'),
            'ocr_endpoint' => config('ai_soap.ocr.endpoint'),
            'soap_max_upload_mb' => config('ai_soap.uploads.max_upload_mb'),
            default => null,
        };
    }
}
