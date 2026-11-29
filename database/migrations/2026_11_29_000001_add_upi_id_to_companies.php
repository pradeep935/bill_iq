<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('companies') && !Schema::hasColumn('companies', 'upi_id')) {
            Schema::table('companies', fn (Blueprint $table) => $table->string('upi_id', 100)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'upi_id')) {
            Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('upi_id'));
        }
    }
};
