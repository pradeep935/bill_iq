<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Paid modules the Super Admin gives to a company. A company without a row does not have the module.
        if (!Schema::hasTable('company_features')) {
            Schema::create('company_features', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('companies')->cascadeOnDelete();
                $table->string('feature', 40);
                $table->boolean('enabled')->default(false);
                $table->date('expires_on')->nullable();
                $table->json('limits')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['business_id', 'feature']);
            });
        }

        if (!Schema::hasTable('online_stores')) {
            Schema::create('online_stores', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->unique()->constrained('companies')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
                $table->string('slug', 60)->unique();
                $table->string('name', 120);
                $table->boolean('is_published')->default(false);
                $table->string('theme', 20)->default('fresh');
                $table->string('primary_color', 7)->default('#1f7a4d');
                $table->string('logo_path')->nullable();
                $table->string('banner_path')->nullable();
                $table->string('headline', 120)->nullable();
                $table->string('tagline', 255)->nullable();
                $table->text('about')->nullable();
                $table->text('policy')->nullable();
                $table->string('phone', 20)->nullable();
                $table->string('whatsapp', 20)->nullable();
                $table->string('email')->nullable();
                $table->string('address', 500)->nullable();
                $table->string('fssai', 20)->nullable();
                $table->decimal('delivery_charge', 10, 2)->default(0);
                $table->decimal('free_delivery_above', 12, 2)->nullable();
                $table->decimal('minimum_order', 12, 2)->default(0);
                $table->text('pincodes')->nullable();
                $table->boolean('cod_enabled')->default(true);
                $table->boolean('upi_enabled')->default(false);
                $table->string('seo_title', 70)->nullable();
                $table->string('seo_description', 170)->nullable();
                $table->string('analytics_id', 20)->nullable();
                $table->string('search_console', 100)->nullable();
                $table->timestamps();
            });
        }

        // Which products the store shows, and their own search-engine text. Stock and price stay on the product.
        if (!Schema::hasTable('online_products')) {
            Schema::create('online_products', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('companies')->cascadeOnDelete();
                $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
                $table->boolean('is_visible')->default(false);
                $table->boolean('is_featured')->default(false);
                $table->string('seo_title', 70)->nullable();
                $table->string('seo_description', 170)->nullable();
                $table->timestamps();
                $table->index(['business_id', 'is_visible', 'is_featured']);
            });
        }

        if (!Schema::hasTable('online_orders')) {
            Schema::create('online_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
                $table->string('order_number', 30)->nullable()->unique();
                $table->string('token', 48)->unique();
                $table->uuid('submission_key')->unique();
                $table->string('status', 20)->default('new');
                $table->string('customer_name', 120);
                $table->string('mobile', 10);
                $table->string('email')->nullable();
                $table->string('address', 500);
                $table->string('city', 100);
                $table->string('pincode', 6);
                $table->unsignedBigInteger('state_id')->nullable();
                $table->string('note', 500)->nullable();
                $table->string('payment_method', 10);
                $table->decimal('items_total', 15, 2);
                $table->decimal('delivery_charge', 10, 2)->default(0);
                $table->decimal('grand_total', 15, 2);
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignId('sales_voucher_id')->nullable()->constrained('sales_vouchers')->nullOnDelete();
                $table->string('cancel_reason', 255)->nullable();
                $table->timestamp('accepted_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->unsignedBigInteger('handled_by')->nullable();
                $table->timestamps();
                $table->index(['business_id', 'status', 'id']);
                $table->index(['business_id', 'mobile', 'status']);
            });
        }

        if (!Schema::hasTable('online_order_items')) {
            Schema::create('online_order_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('online_order_id')->constrained('online_orders')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->string('product_name');
                $table->string('option_label', 40);
                $table->decimal('pack_factor', 12, 3)->nullable();
                $table->unsignedInteger('count');
                $table->decimal('stock_quantity', 15, 3);
                $table->decimal('price', 15, 2);
                $table->decimal('mrp', 15, 2)->nullable();
                $table->boolean('tax_inclusive')->default(false);
                $table->decimal('gst_rate', 6, 2)->default(0);
                $table->decimal('cess_rate', 6, 2)->default(0);
                $table->decimal('line_total', 15, 2);
            });
        }
    }

    public function down(): void
    {
        foreach (['online_order_items', 'online_orders', 'online_products', 'online_stores', 'company_features'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
