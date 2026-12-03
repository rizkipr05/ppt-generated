<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoapDetail extends Model
{
    use HasFactory;

    protected $fillable = [
        'soap_record_id',
        'anamnesis_type',
        'chief_complaint',
        'complaint_onset',
        'complaint_location',
        'complaint_quality',
        'complaint_quantity',
        'complaint_chronology',
        'aggravating_factors',
        'relieving_factors',
        'associated_symptoms',
        'history_of_present_illness',
        'past_medical_history',
        'hospitalization_history',
        'family_history',
        'medication_history',
        'allergy_history',
        'social_history',
        'general_condition',
        'gcs',
        'blood_pressure',
        'heart_rate',
        'temperature',
        'respiratory_rate',
        'oxygen_saturation',
        'physical_examination',
        'exam_head_neck',
        'exam_thorax',
        'exam_abdomen',
        'exam_extremities',
        'physical_exam_checklist',
        'supporting_examination',
        'lab_blood',
        'lab_urine',
        'ekg_findings',
        'cxr_findings',
        'diagnosis',
        'secondary_diagnoses',
        'complication_diagnoses',
        'differential_diagnosis',
        'medical_problems',
        'temporary_problem_list',
        'permanent_problem_list',
        'diagnostic_plan',
        'therapy',
        'medication_plan',
        'monitoring_plan',
        'education',
        'follow_up_plan',
        'ai_subjective',
        'ai_objective',
        'ai_assessment',
        'ai_planning',
        'missing_info_notes',
        'morning_report_structured_json',
    ];

    protected function casts(): array
    {
        return [
            'physical_exam_checklist' => 'array',
            'missing_info_notes' => 'array',
            'morning_report_structured_json' => 'array',
        ];
    }

    public function soapRecord(): BelongsTo
    {
        return $this->belongsTo(SoapRecord::class);
    }

    public function originalSnapshot(): array
    {
        return [
            'subjective' => [
                'anamnesis_type' => $this->anamnesis_type,
                'chief_complaint' => $this->chief_complaint,
                'complaint_onset' => $this->complaint_onset,
                'complaint_location' => $this->complaint_location,
                'complaint_quality' => $this->complaint_quality,
                'complaint_quantity' => $this->complaint_quantity,
                'complaint_chronology' => $this->complaint_chronology,
                'aggravating_factors' => $this->aggravating_factors,
                'relieving_factors' => $this->relieving_factors,
                'associated_symptoms' => $this->associated_symptoms,
                'history_of_present_illness' => $this->history_of_present_illness,
                'past_medical_history' => $this->past_medical_history,
                'hospitalization_history' => $this->hospitalization_history,
                'family_history' => $this->family_history,
                'medication_history' => $this->medication_history,
                'allergy_history' => $this->allergy_history,
                'social_history' => $this->social_history,
            ],
            'objective' => [
                'general_condition' => $this->general_condition,
                'gcs' => $this->gcs,
                'blood_pressure' => $this->blood_pressure,
                'heart_rate' => $this->heart_rate,
                'temperature' => $this->temperature,
                'respiratory_rate' => $this->respiratory_rate,
                'oxygen_saturation' => $this->oxygen_saturation,
                'physical_examination' => $this->physical_examination,
                'exam_head_neck' => $this->exam_head_neck,
                'exam_thorax' => $this->exam_thorax,
                'exam_abdomen' => $this->exam_abdomen,
                'exam_extremities' => $this->exam_extremities,
                'supporting_examination' => $this->supporting_examination,
                'lab_blood' => $this->lab_blood,
                'lab_urine' => $this->lab_urine,
                'ekg_findings' => $this->ekg_findings,
                'cxr_findings' => $this->cxr_findings,
            ],
            'assessment' => [
                'diagnosis' => $this->diagnosis,
                'secondary_diagnoses' => $this->secondary_diagnoses,
                'complication_diagnoses' => $this->complication_diagnoses,
                'differential_diagnosis' => $this->differential_diagnosis,
                'medical_problems' => $this->medical_problems,
                'temporary_problem_list' => $this->temporary_problem_list,
                'permanent_problem_list' => $this->permanent_problem_list,
            ],
            'planning' => [
                'diagnostic_plan' => $this->diagnostic_plan,
                'therapy' => $this->therapy,
                'medication_plan' => $this->medication_plan,
                'monitoring_plan' => $this->monitoring_plan,
                'education' => $this->education,
                'follow_up_plan' => $this->follow_up_plan,
            ],
        ];
    }

    public function vitalSignsSummary(): string
    {
        $parts = array_filter([
            $this->blood_pressure ? 'TD: '.$this->blood_pressure.' mmHg' : null,
            $this->heart_rate ? 'Nadi: '.$this->heart_rate.' x/mnt' : null,
            $this->temperature ? 'Suhu: '.$this->temperature.' °C' : null,
            $this->respiratory_rate ? 'RR: '.$this->respiratory_rate.' x/mnt' : null,
            $this->oxygen_saturation ? 'SpO2: '.$this->oxygen_saturation.' %' : null,
        ]);

        return implode(' | ', $parts) ?: 'Tanda vital belum tercatat';
    }
}
