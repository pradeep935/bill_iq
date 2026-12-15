<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Packing cost is kept apart from the cost price: purchases take the cost price as their rate,
// while profit on the product is worked out on cost price + packing cost.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'packing_cost')) {
            Schema::table('products', function (Blueprint $table) {
                $table->decimal('packing_cost', 15, 2)->default(0)->after('cost_price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'packing_cost')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('packing_cost'));
        }
    }
};
