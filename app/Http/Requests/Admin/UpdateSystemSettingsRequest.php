<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSystemSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'hospital_name' => ['required', 'string', 'max:150'],
            'hospital_report_title' => ['required', 'string', 'max:150'],
            'hospital_default_department' => ['required', 'string', 'max:120'],
            'hospital_address' => ['nullable', 'string', 'max:500'],
            'hospital_logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048'],
        ];
    }
}
