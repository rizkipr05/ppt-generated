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
        Schema::table('soap_records', function (Blueprint $table) {
            $table->string('preferred_ppt_filename', 150)
                ->nullable()
                ->after('preferred_ppt_template_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('soap_records', function (Blueprint $table) {
            $table->dropColumn('preferred_ppt_filename');
        });
    }
};
