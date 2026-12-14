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
        Schema::create('scraped_products', function (Blueprint $table) {
            $table->id();

            $table->foreignId('scrape_page_id')
                ->unique()
                ->constrained('scrape_pages')
                ->cascadeOnDelete();

            $table->string('item_number')->index();
            $table->json('product_data');
            $table->json('compatible_devices');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('scraped_products');
    }
};
