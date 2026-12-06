<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('platform_notices')) {
            return;
        }
        Schema::create('platform_notices', function (Blueprint $table) {
            $table->id();
            $table->string('title', 180);
            $table->text('body')->nullable();
            $table->string('category', 20)->default('gst');
            $table->string('link', 300)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_notices');
    }
};
