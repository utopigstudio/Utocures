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
        Schema::table('assigned_hours_templates', function (Blueprint $table) {
            $table->json('occurrence_exceptions')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('assigned_hours_templates', function (Blueprint $table) {
            $table->dropColumn('occurrence_exceptions');
        });
    }
};
