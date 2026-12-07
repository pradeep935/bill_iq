<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_online_attempts', function (Blueprint $table) {
            $table->uuid('transaction_uuid')->primary();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('operator_id');
            $table->unsignedBigInteger('sales_voucher_id')->nullable();
            $table->char('payload_hash', 64);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        throw new \LogicException('POS transaction history is forward-only. Roll back code while preserving these tables.');
    }
};
