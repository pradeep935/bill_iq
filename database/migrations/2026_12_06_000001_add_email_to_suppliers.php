<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('suppliers') && !Schema::hasColumn('suppliers', 'email')) {
            Schema::table('suppliers', fn (Blueprint $table) => $table->string('email')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('suppliers', 'email')) {
            Schema::table('suppliers', fn (Blueprint $table) => $table->dropColumn('email'));
        }
    }
};
