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
        Schema::create('google_sheets_export_runs', function (Blueprint $table) {
            $table->id();
            $table->string('spreadsheet_id');
            $table->string('status')->default('pending');

            // Upper boundary of products included in this run.
            $table->unsignedBigInteger('source_max_id')->default(0);

            // Last fully exported product.
            $table->unsignedBigInteger('last_product_id')->default(0);

            // Row 1 contains headers.
            $table->unsignedBigInteger('next_product_row')->default(2);
            $table->unsignedBigInteger('next_device_row')->default(2);

            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_sheets_export_runs');
    }
};
