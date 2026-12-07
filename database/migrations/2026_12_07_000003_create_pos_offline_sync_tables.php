<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_offline_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('operator_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->uuid('device_uuid');
            $table->char('secret_hash', 64);
            $table->dateTime('created_at');
            $table->dateTime('revoked_at')->nullable();
            $table->unique(['business_id', 'device_uuid']);
        });

        Schema::create('pos_offline_sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');
            $table->foreignId('device_id')->constrained('pos_offline_devices')->restrictOnDelete();
            $table->uuid('transaction_uuid');
            $table->string('temporary_reference', 64);
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('sales_voucher_id')->nullable();
            $table->string('invoice_number')->nullable();
            $table->dateTime('offline_created_at');
            $table->dateTime('created_at');
            $table->unique(['business_id', 'transaction_uuid']);
            $table->unique(['business_id', 'temporary_reference']);
        });
    }

    public function down(): void
    {
        throw new \LogicException('POS transaction history is forward-only. Roll back code while preserving these tables.');
    }
};
