<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scrape_pages', fn (Blueprint $table) => $table->foreignId('redirect_to_page_id')->nullable()->constrained('scrape_pages'));
    }

    public function down(): void
    {
        Schema::table('scrape_pages', fn (Blueprint $table) => $table->dropConstrainedForeignId('redirect_to_page_id'));
    }
};
