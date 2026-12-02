<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppt_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('soap_record_id')->constrained('soap_records')->cascadeOnDelete();
            $table->foreignId('ppt_template_id')->nullable()->constrained('ppt_templates')->nullOnDelete();
            $table->foreignId('generated_by')->constrained('users')->restrictOnDelete();
            $table->string('file_name', 255);
            $table->string('file_path', 500);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->unsignedSmallInteger('slide_count')->default(0);
            $table->string('status', 20)->default('completed')->index();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('last_downloaded_at')->nullable();
            $table->timestamps();

            $table->index(['soap_record_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppt_exports');
    }
};
