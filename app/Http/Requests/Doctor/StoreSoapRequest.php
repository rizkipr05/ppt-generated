<?php

namespace App\Http\Requests\Doctor;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSoapRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->isDoctor() ?? false) && $this->user()?->doctor !== null;
    }

    public function rules(): array
    {
        $maxKb = ((int) config('ai_soap.uploads.max_upload_mb', 10)) * 1024;

        return [
            'patient_mode' => ['nullable', Rule::in(['existing', 'new'])],
            'patient_id' => ['required_if:patient_mode,existing', 'nullable', Rule::exists('patients', 'id')],
            'new_patient_name' => ['required_if:patient_mode,new', 'nullable', 'string', 'max:150'],
            'new_patient_mrn' => ['required_if:patient_mode,new', 'nullable', 'string', 'max:50'],
            'new_patient_gender' => ['required_if:patient_mode,new', 'nullable', Rule::in(['L', 'P'])],
            'new_patient_dob' => ['nullable', 'date'],
            'new_patient_age' => ['nullable', 'integer', 'min:0', 'max:130'],
            'new_patient_address' => ['nullable', 'string', 'max:500'],
            'new_patient_religion' => ['nullable', 'string', 'max:60'],
            'new_patient_education' => ['nullable', 'string', 'max:80'],
            'new_patient_occupation' => ['nullable', 'string', 'max:120'],

            'exam_date' => ['required', 'date'],
            'department' => ['required', 'string', 'max:120'],
            'preferred_ppt_template_id' => ['nullable', Rule::exists('ppt_templates', 'id')],
            'input_method' => ['nullable', Rule::in(['manual', 'ocr'])],
            'action' => ['nullable', Rule::in(['draft', 'process_ai'])],

            // Subjective
            'anamnesis_type' => ['nullable', 'string', 'max:60'],
            'chief_complaint' => ['nullable', 'string', 'max:5000'],
            'complaint_onset' => ['nullable', 'string', 'max:255'],
            'complaint_location' => ['nullable', 'string', 'max:255'],
            'complaint_quality' => ['nullable', 'string', 'max:255'],
            'complaint_quantity' => ['nullable', 'string', 'max:255'],
            'complaint_chronology' => ['nullable', 'string', 'max:10000'],
            'aggravating_factors' => ['nullable', 'string', 'max:5000'],
            'relieving_factors' => ['nullable', 'string', 'max:5000'],
            'associated_symptoms' => ['nullable', 'string', 'max:5000'],
            'history_of_present_illness' => ['nullable', 'string', 'max:10000'],
            'past_medical_history' => ['nullable', 'string', 'max:5000'],
            'hospitalization_history' => ['nullable', 'string', 'max:5000'],
            'family_history' => ['nullable', 'string', 'max:5000'],
            'medication_history' => ['nullable', 'string', 'max:5000'],
            'allergy_history' => ['nullable', 'string', 'max:5000'],
            'social_history' => ['nullable', 'string', 'max:5000'],

            // Objective
            'general_condition' => ['nullable', 'string', 'max:120'],
            'gcs' => ['nullable', 'string', 'max:30'],
            'blood_pressure' => ['nullable', 'string', 'max:30'],
            'heart_rate' => ['nullable', 'string', 'max:30'],
            'temperature' => ['nullable', 'string', 'max:30'],
            'respiratory_rate' => ['nullable', 'string', 'max:30'],
            'oxygen_saturation' => ['nullable', 'string', 'max:30'],
            'physical_examination' => ['nullable', 'string', 'max:15000'],
            'exam_head_neck' => ['nullable', 'string', 'max:5000'],
            'exam_thorax' => ['nullable', 'string', 'max:5000'],
            'exam_abdomen' => ['nullable', 'string', 'max:5000'],
            'exam_extremities' => ['nullable', 'string', 'max:5000'],
            'physical_exam_checklist' => ['nullable', 'string', 'max:20000'],
            'supporting_examination' => ['nullable', 'string', 'max:15000'],
            'lab_blood' => ['nullable', 'string', 'max:15000'],
            'lab_urine' => ['nullable', 'string', 'max:15000'],
            'ekg_findings' => ['nullable', 'string', 'max:15000'],
            'cxr_findings' => ['nullable', 'string', 'max:15000'],

            // Assessment
            'diagnosis' => ['nullable', 'string', 'max:5000'],
            'secondary_diagnoses' => ['nullable', 'string', 'max:5000'],
            'complication_diagnoses' => ['nullable', 'string', 'max:5000'],
            'differential_diagnosis' => ['nullable', 'string', 'max:5000'],
            'medical_problems' => ['nullable', 'string', 'max:5000'],
            'temporary_problem_list' => ['nullable', 'string', 'max:10000'],
            'permanent_problem_list' => ['nullable', 'string', 'max:10000'],

            // Planning
            'diagnostic_plan' => ['nullable', 'string', 'max:5000'],
            'therapy' => ['nullable', 'string', 'max:10000'],
            'medication_plan' => ['nullable', 'string', 'max:10000'],
            'monitoring_plan' => ['nullable', 'string', 'max:5000'],
            'education' => ['nullable', 'string', 'max:5000'],
            'follow_up_plan' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured' => ['nullable', 'array'],
            'morning_report_structured.lab_chemistry_summary' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.lab_blood_impression' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.lab_urine_impression' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.dx_primary' => ['nullable', 'array'],
            'morning_report_structured.dx_primary.*' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.dx_secondary_1' => ['nullable', 'array'],
            'morning_report_structured.dx_secondary_1.*' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.dx_secondary_2' => ['nullable', 'array'],
            'morning_report_structured.dx_secondary_2.*' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.dx_secondary_3' => ['nullable', 'array'],
            'morning_report_structured.dx_secondary_3.*' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.dx_complication' => ['nullable', 'array'],
            'morning_report_structured.dx_complication.*' => ['nullable', 'string', 'max:5000'],
            'morning_report_structured.pediatric' => ['nullable', 'array'],
            'morning_report_structured.pediatric.*' => ['nullable'],
            'morning_report_structured.pediatric.plans' => ['nullable', 'array'],
            'morning_report_structured.pediatric.plans.*' => ['nullable', 'array'],
            'morning_report_structured.pediatric.plans.*.*' => ['nullable', 'string', 'max:5000'],

            // OCR & Lampiran Gambar Klinis
            'ocr_attachments_json' => ['nullable', 'string'],
            'ocr_temp_path' => ['nullable', 'string', 'max:500'],
            'ocr_original_name' => ['nullable', 'string', 'max:255'],
            'ocr_mime_type' => ['nullable', 'string', 'max:100'],
            'ocr_file_size' => ['nullable', 'integer'],
            'ocr_raw_text' => ['nullable', 'string'],
            'lab_blood_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'lab_urine_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'ekg_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'cxr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'physical_exam_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'remove_physical_exam_image' => ['nullable', 'boolean'],
            'clinical_images' => ['nullable', 'array', 'max:10'],
            'clinical_images.*' => ['file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
        ];
    }
}
