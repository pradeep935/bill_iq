<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('online_stores') && !Schema::hasColumn('online_stores', 'offer_title')) {
            Schema::table('online_stores', function (Blueprint $table) {
                $table->string('offer_title', 60)->nullable();
                $table->string('offer_text', 120)->nullable();
                $table->string('offer_path')->nullable();
                // One promise per line: "Title | small text". Empty means they are made from the shop's own settings.
                $table->string('highlights', 600)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('online_stores', fn (Blueprint $table) => $table->dropColumn(['offer_title', 'offer_text', 'offer_path', 'highlights']));
    }
};
