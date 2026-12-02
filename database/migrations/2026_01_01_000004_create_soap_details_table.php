<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soap_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('soap_record_id')->unique()->constrained('soap_records')->cascadeOnDelete();

            // Subjective (S) - Original clinician input
            $table->text('chief_complaint')->nullable();
            $table->longText('history_of_present_illness')->nullable();
            $table->text('past_medical_history')->nullable();
            $table->text('medication_history')->nullable();
            $table->text('allergy_history')->nullable();

            // Objective (O) - Original clinician input
            $table->string('blood_pressure', 30)->nullable();
            $table->string('heart_rate', 30)->nullable();
            $table->string('temperature', 30)->nullable();
            $table->string('respiratory_rate', 30)->nullable();
            $table->string('oxygen_saturation', 30)->nullable();
            $table->longText('physical_examination')->nullable();
            $table->longText('supporting_examination')->nullable();

            // Assessment (A) - Original clinician input
            $table->text('diagnosis')->nullable();
            $table->text('differential_diagnosis')->nullable();
            $table->text('medical_problems')->nullable();

            // Planning (P) - Original clinician input
            $table->text('diagnostic_plan')->nullable();
            $table->longText('therapy')->nullable();
            $table->longText('medication_plan')->nullable();
            $table->text('education')->nullable();
            $table->text('follow_up_plan')->nullable();

            // AI-structured output kept strictly separate from original input
            $table->longText('ai_subjective')->nullable();
            $table->longText('ai_objective')->nullable();
            $table->longText('ai_assessment')->nullable();
            $table->longText('ai_planning')->nullable();
            $table->json('missing_info_notes')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soap_details');
    }
};
