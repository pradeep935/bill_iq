<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'browser_login_allowed')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('browser_login_allowed')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'browser_login_allowed')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('browser_login_allowed'));
        }
    }
};
