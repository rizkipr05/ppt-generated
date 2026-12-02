<?php

namespace App\Http\Requests\Doctor;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isDoctor() ?? false;
    }

    public function rules(): array
    {
        $userId = $this->user()?->id;
        $doctorId = $this->user()?->doctor?->id;

        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($userId)],
            'phone' => ['nullable', 'string', 'max:30'],
            'nip' => ['nullable', 'string', 'max:50', Rule::unique('doctors', 'nip')->ignore($doctorId)],
            'str_number' => ['nullable', 'string', 'max:80'],
            'sip_number' => ['nullable', 'string', 'max:80'],
            'specialization' => ['required', 'string', 'max:120'],
            'department' => ['required', 'string', 'max:120'],
            'title_prefix' => ['nullable', 'string', 'max:30'],
            'title_suffix' => ['nullable', 'string', 'max:50'],
        ];
    }
}
