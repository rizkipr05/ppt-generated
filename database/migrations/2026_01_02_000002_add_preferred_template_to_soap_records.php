<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soap_records', function (Blueprint $table) {
            $table->foreignId('preferred_ppt_template_id')
                ->nullable()
                ->after('department')
                ->constrained('ppt_templates')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('soap_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preferred_ppt_template_id');
        });
    }
};
