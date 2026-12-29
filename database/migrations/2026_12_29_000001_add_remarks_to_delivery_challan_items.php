<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Size or packing typed against an item on a challan; it is printed on the bill made from it. */
    public function up(): void
    {
        if (Schema::hasTable('delivery_challan_items') && !Schema::hasColumn('delivery_challan_items', 'remarks')) {
            Schema::table('delivery_challan_items', function (Blueprint $table) {
                $table->string('remarks', 1000)->nullable()->after('warehouse_location');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('delivery_challan_items', 'remarks')) {
            Schema::table('delivery_challan_items', fn (Blueprint $table) => $table->dropColumn('remarks'));
        }
    }
};
