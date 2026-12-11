<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_offline_pilots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('operator_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('updated_by');
            $table->timestamps();
            $table->unique(['business_id', 'operator_id', 'branch_id', 'warehouse_id'], 'pos_pilot_counter_unique');
        });
    }

    public function down(): void
    {
        throw new \LogicException('POS pilot authorization is forward-only.');
    }
};
