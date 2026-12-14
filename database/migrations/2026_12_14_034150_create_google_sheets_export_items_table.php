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
        Schema::create('google_sheets_export_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('export_run_id')->constrained('google_sheets_export_runs')->cascadeOnDelete();
            $table->foreignId('scraped_product_id')->constrained('scraped_products')->restrictOnDelete();

            $table->unsignedInteger('workbook_number');
            $table->unsignedInteger('product_row');
            $table->unsignedInteger('first_device_row')->nullable();
            $table->unsignedInteger('device_count');

            $table->unique(['export_run_id', 'scraped_product_id']);
            $table->unique(['export_run_id', 'workbook_number', 'product_row']);
        });
    }


    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_sheets_export_items');
    }
};
