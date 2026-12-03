<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->string('religion', 60)->nullable()->after('address');
            $table->string('education_level', 80)->nullable()->after('religion');
        });

        Schema::table('soap_details', function (Blueprint $table) {
            $table->string('complaint_onset', 255)->nullable()->after('chief_complaint');
            $table->string('complaint_location', 255)->nullable()->after('complaint_onset');
            $table->string('complaint_quality', 255)->nullable()->after('complaint_location');
            $table->string('complaint_quantity', 255)->nullable()->after('complaint_quality');
            $table->text('complaint_chronology')->nullable()->after('complaint_quantity');
            $table->text('aggravating_factors')->nullable()->after('complaint_chronology');
            $table->text('relieving_factors')->nullable()->after('aggravating_factors');
            $table->text('associated_symptoms')->nullable()->after('relieving_factors');
            $table->text('hospitalization_history')->nullable()->after('past_medical_history');
            $table->json('physical_exam_checklist')->nullable()->after('exam_extremities');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('soap_details', function (Blueprint $table) {
            $table->dropColumn([
                'complaint_onset',
                'complaint_location',
                'complaint_quality',
                'complaint_quantity',
                'complaint_chronology',
                'aggravating_factors',
                'relieving_factors',
                'associated_symptoms',
                'hospitalization_history',
                'physical_exam_checklist',
            ]);
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->dropColumn([
                'religion',
                'education_level',
            ]);
        });
    }
};
