<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_offline_stock_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('pos_offline_devices')->restrictOnDelete();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('operator_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->uuid('transaction_uuid');
            $table->string('temporary_reference', 64);
            $table->string('action', 32);
            $table->string('outcome', 24);
            $table->string('reason', 48)->nullable();
            $table->text('message')->nullable();
            $table->string('invoice_number')->nullable();
            $table->json('stock_before')->nullable();
            $table->json('stock_after')->nullable();
            $table->json('conflict')->nullable();
            $table->dateTime('offline_created_at');
            $table->dateTime('attempted_at');
            $table->dateTime('recorded_at');
            $table->index(['business_id', 'transaction_uuid']);
        });
    }

    public function down(): void
    {
        throw new \LogicException('POS transaction history is forward-only. Roll back code while preserving these tables.');
    }
};
