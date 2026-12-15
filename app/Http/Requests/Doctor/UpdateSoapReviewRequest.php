<?php

namespace App\Http\Requests\Doctor;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSoapReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isDoctor() ?? false;
    }

    public function rules(): array
    {
        return [
            'ai_subjective' => ['nullable', 'string', 'max:15000'],
            'ai_objective' => ['nullable', 'string', 'max:15000'],
            'ai_assessment' => ['nullable', 'string', 'max:15000'],
            'ai_planning' => ['nullable', 'string', 'max:15000'],
            'ai_generated_narrative' => ['required', 'string', 'max:30000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'ppt_file_name' => ['nullable', 'string', 'max:150'],
        ];
    }
}
