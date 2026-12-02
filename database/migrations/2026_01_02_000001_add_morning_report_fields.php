<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->string('occupation', 120)->nullable()->after('address');
        });

        Schema::table('soap_details', function (Blueprint $table) {
            $table->string('anamnesis_type', 60)->nullable()->after('soap_record_id');
            $table->text('family_history')->nullable()->after('past_medical_history');
            $table->text('social_history')->nullable()->after('allergy_history');

            $table->string('general_condition', 120)->nullable()->after('social_history');
            $table->string('gcs', 30)->nullable()->after('general_condition');
            $table->text('exam_head_neck')->nullable()->after('physical_examination');
            $table->text('exam_thorax')->nullable()->after('exam_head_neck');
            $table->text('exam_abdomen')->nullable()->after('exam_thorax');
            $table->text('exam_extremities')->nullable()->after('exam_abdomen');

            $table->longText('lab_blood')->nullable()->after('supporting_examination');
            $table->longText('lab_urine')->nullable()->after('lab_blood');
            $table->longText('ekg_findings')->nullable()->after('lab_urine');
            $table->longText('cxr_findings')->nullable()->after('ekg_findings');

            $table->longText('temporary_problem_list')->nullable()->after('medical_problems');
            $table->longText('permanent_problem_list')->nullable()->after('temporary_problem_list');
            $table->text('secondary_diagnoses')->nullable()->after('diagnosis');
            $table->text('complication_diagnoses')->nullable()->after('secondary_diagnoses');
            $table->text('monitoring_plan')->nullable()->after('medication_plan');
            $table->json('morning_report_structured_json')->nullable()->after('missing_info_notes');
        });
    }

    public function down(): void
    {
        Schema::table('soap_details', function (Blueprint $table) {
            $table->dropColumn([
                'anamnesis_type',
                'family_history',
                'social_history',
                'general_condition',
                'gcs',
                'exam_head_neck',
                'exam_thorax',
                'exam_abdomen',
                'exam_extremities',
                'lab_blood',
                'lab_urine',
                'ekg_findings',
                'cxr_findings',
                'temporary_problem_list',
                'permanent_problem_list',
                'secondary_diagnoses',
                'complication_diagnoses',
                'monitoring_plan',
                'morning_report_structured_json',
            ]);
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->dropColumn('occupation');
        });
    }
};
