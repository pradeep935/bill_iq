<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_packing_material')->default(false);
            $table->string('packing_size', 80)->nullable();
            $table->boolean('auto_consume_packing')->default(true);
        });

        Schema::create('product_packing_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variant_items')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('products')->restrictOnDelete();
            $table->decimal('pack_factor', 12, 3)->nullable();
            $table->decimal('quantity', 12, 3);
            $table->decimal('capacity', 12, 3)->nullable();
            $table->boolean('enabled')->default(true);
            $table->index(['product_id', 'product_variant_id', 'pack_factor'], 'packing_sale_scope');
        });

        Schema::table('sales_items', function (Blueprint $table) {
            $table->json('packing_selection')->nullable();
            $table->json('sale_pack_snapshot')->nullable();
        });
        Schema::table('sales_vouchers', function (Blueprint $table) {
            $table->uuid('submission_key')->nullable();
            $table->uuid('completion_key')->nullable();
            $table->string('packing_override_reason')->nullable();
            $table->unique(['business_id', 'created_by', 'submission_key'], 'sales_submission_unique');
        });
    }

    public function down(): void
    {
        Schema::table('sales_vouchers', function (Blueprint $table) {
            $table->dropUnique('sales_submission_unique');
            $table->dropColumn(['submission_key', 'completion_key', 'packing_override_reason']);
        });
        Schema::table('sales_items', fn (Blueprint $table) => $table->dropColumn(['packing_selection', 'sale_pack_snapshot']));
        Schema::dropIfExists('product_packing_rules');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['is_packing_material', 'packing_size', 'auto_consume_packing']));
    }
};
