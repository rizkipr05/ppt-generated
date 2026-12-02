<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAiSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'ai_provider' => ['required', Rule::in(['antigravity', 'openai', 'gemini', 'anthropic', 'custom'])],
            'ai_model' => ['required', 'string', 'max:100'],
            'ai_endpoint' => ['nullable', 'url', 'max:255'],
            'ai_api_key' => ['nullable', 'string', 'max:500'],
            'clear_ai_api_key' => ['nullable', 'boolean'],
            'ocr_provider' => ['required', Rule::in(['antigravity', 'ai_vision', 'gemini_vision', 'custom_ocr'])],
            'ocr_model' => ['required', 'string', 'max:100'],
            'ocr_endpoint' => ['nullable', 'url', 'max:255'],
            'ocr_api_key' => ['nullable', 'string', 'max:500'],
            'clear_ocr_api_key' => ['nullable', 'boolean'],
            'ai_system_prompt' => ['required', 'string', 'max:10000'],
            'soap_max_upload_mb' => ['required', 'integer', 'min:1', 'max:50'],
            'ai_fallback_enabled' => ['nullable', 'boolean'],
        ];
    }
}
