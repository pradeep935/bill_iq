<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_imports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('uploaded_by');
            $t->uuid('request_key');
            $t->string('filename');
            $t->char('fingerprint', 64);
            $t->json('files');
            $t->string('status', 32);
            $t->string('ocr_type', 32)->default('local');
            $t->unsignedSmallInteger('attempt')->default(0);
            $t->unsignedSmallInteger('progress')->default(0);
            $t->unsignedInteger('pages')->default(0);
            $t->unsignedInteger('credits')->default(0);
            $t->string('failure')->nullable();
            $t->longText('extraction')->nullable();
            $t->longText('review')->nullable();
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->string('supplier_name')->nullable();
            $t->string('invoice_number')->nullable();
            $t->decimal('amount', 16, 2)->nullable();
            $t->boolean('duplicate')->default(false);
            $t->unsignedInteger('new_products')->default(0);
            $t->unsignedBigInteger('voucher_id')->nullable()->unique();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('purged_at')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'request_key']);
            $t->index(['business_id', 'fingerprint']);
            $t->index(['business_id', 'status', 'created_at']);
        });
        Schema::create('purchase_import_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->index();
            $t->unsignedBigInteger('import_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('event');
            $t->json('details')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('purchase_import_settings', function (Blueprint $t) {
            $t->unsignedBigInteger('business_id')->primary();
            $t->json('options');
        });
        Schema::create('purchase_import_aliases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('supplier_id');
            $t->char('signature', 64);
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('import_id');
            $t->json('mapping');
            $t->unique(['business_id', 'supplier_id', 'signature'], 'import_supplier_alias');
        });
        Schema::create('purchase_credit_wallets', function (Blueprint $t) {
            $t->unsignedBigInteger('business_id')->primary();
            $t->unsignedBigInteger('balance')->default(0);
            $t->unsignedBigInteger('reserved')->default(0);
        });
        Schema::create('purchase_credit_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('import_id')->nullable();
            $t->string('operation', 120);
            $t->string('type', 32);
            $t->bigInteger('delta');
            $t->bigInteger('held');
            $t->unsignedBigInteger('balance');
            $t->unsignedBigInteger('reserved');
            $t->timestamp('created_at');
            $t->unique(['business_id', 'operation']);
        });
        Schema::create('purchase_credit_payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('business_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->unsignedInteger('credits');
            $t->unsignedInteger('paise');
            $t->string('status', 32);
            $t->string('transaction_id')->nullable()->unique();
            $t->string('refund_id')->nullable()->unique();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['credit_payments', 'credit_entries', 'credit_wallets', 'import_aliases', 'import_settings', 'import_events', 'imports'] as $table) {
            Schema::dropIfExists('purchase_'.$table);
        }
    }
};
