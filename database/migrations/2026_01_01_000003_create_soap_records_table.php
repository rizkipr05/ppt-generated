<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soap_records', function (Blueprint $table) {
            $table->id();
            $table->string('soap_code', 40)->unique();
            $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->date('exam_date')->index();
            $table->string('department', 120)->index();
            $table->string('input_method', 20)->default('manual');
            $table->string('status', 30)->default('draft')->index();
            $table->longText('ai_generated_narrative')->nullable();
            $table->json('ai_structured_json')->nullable();
            $table->longText('approved_narrative')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('failure_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['doctor_id', 'status']);
            $table->index(['exam_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soap_records');
    }
};
