<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soap_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('soap_record_id')->constrained('soap_records')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('action', 40);
            $table->json('original_snapshot')->nullable();
            $table->json('ai_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['soap_record_id', 'version_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soap_revisions');
    }
};
