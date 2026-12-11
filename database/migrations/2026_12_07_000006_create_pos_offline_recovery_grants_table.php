<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_offline_recovery_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_device_id')->constrained('pos_offline_devices')->restrictOnDelete();
            $table->uuid('source_uuid');
            $table->unsignedBigInteger('approved_by');
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['target_device_id', 'source_uuid'], 'pos_recovery_device_pair_unique');
        });
    }

    public function down(): void
    {
        throw new \LogicException('POS recovery authorization history is forward-only.');
    }
};
