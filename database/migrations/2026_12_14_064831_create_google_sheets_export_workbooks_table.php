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
        Schema::create('google_sheets_export_workbooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('export_run_id')
                ->constrained('google_sheets_export_runs')
                ->cascadeOnDelete();

            $table->unsignedInteger('workbook_number');
            $table->string('spreadsheet_id')->nullable()->unique();
            $table->string('status')->default('pending');
            $table->timestamps();

            $table->unique(['export_run_id', 'workbook_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_sheets_export_workbooks');
    }
};
