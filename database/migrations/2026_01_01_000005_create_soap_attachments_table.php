<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soap_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('soap_record_id')->constrained('soap_records')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('original_name', 255);
            $table->string('stored_path', 500);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('attachment_type', 30)->default('soap_form');
            $table->string('ocr_status', 30)->default('pending');
            $table->longText('ocr_raw_text')->nullable();
            $table->json('ocr_extracted_json')->nullable();
            $table->boolean('include_in_ppt')->default(false);
            $table->timestamps();

            $table->index(['soap_record_id', 'attachment_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soap_attachments');
    }
};
