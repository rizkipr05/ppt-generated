<?php

namespace App\Http\Requests\Admin;

use App\Services\SystemSettingService;
use Illuminate\Foundation\Http\FormRequest;

class StorePptTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        $maxKb = ((int) config('ai_soap.uploads.max_template_mb', 25)) * 1024;

        return [
            'name' => ['required', 'string', 'max:150'],
            'hospital_name' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'template_file' => ['required', 'file', 'mimes:pptx', "max:{$maxKb}"],
            'activate_now' => ['nullable', 'boolean'],
        ];
    }
}
