<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('products', 'sale_packs')) {
            Schema::table('products', fn (Blueprint $table) => $table->text('sale_packs')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'sale_packs')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('sale_packs'));
        }
    }
};
