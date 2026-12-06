<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A fresh install needs the state and city lists. The state list is filled here;
// cities stay empty (city is also a free-text field on parties).
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('states')) {
            Schema::create('states', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('lgd_code')->nullable();
                $table->string('code', 10)->nullable();
                $table->string('name');
                $table->string('type', 30)->default('State');
                $table->boolean('status')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('cities')) {
            Schema::create('cities', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('state_id')->index();
                $table->string('code', 20)->nullable();
                $table->string('name');
                $table->boolean('status')->default(true);
                $table->timestamps();
            });
        }

        if (DB::table('states')->count() === 0) {
            $now = now();
            foreach ([
            [35, 'AN', 'Andaman and Nicobar Islands', 'Union Territory'],
            [28, 'AP', 'Andhra Pradesh', 'State'],
            [12, 'AR', 'Arunachal Pradesh', 'State'],
            [18, 'AS', 'Assam', 'State'],
            [10, 'BR', 'Bihar', 'State'],
            [4, 'CH', 'Chandigarh', 'Union Territory'],
            [22, 'CG', 'Chhattisgarh', 'State'],
            [7, 'DL', 'Delhi', 'Union Territory'],
            [30, 'GA', 'Goa', 'State'],
            [24, 'GJ', 'Gujarat', 'State'],
            [6, 'HR', 'Haryana', 'State'],
            [2, 'HP', 'Himachal Pradesh', 'State'],
            [1, 'JK', 'Jammu and Kashmir', 'Union Territory'],
            [20, 'JH', 'Jharkhand', 'State'],
            [29, 'KA', 'Karnataka', 'State'],
            [32, 'KL', 'Kerala', 'State'],
            [37, 'LA', 'Ladakh', 'Union Territory'],
            [31, 'LD', 'Lakshadweep', 'Union Territory'],
            [23, 'MP', 'Madhya Pradesh', 'State'],
            [27, 'MH', 'Maharashtra', 'State'],
            [14, 'MN', 'Manipur', 'State'],
            [17, 'ML', 'Meghalaya', 'State'],
            [15, 'MZ', 'Mizoram', 'State'],
            [13, 'NL', 'Nagaland', 'State'],
            [21, 'OD', 'Odisha', 'State'],
            [34, 'PY', 'Puducherry', 'Union Territory'],
            [3, 'PB', 'Punjab', 'State'],
            [8, 'RJ', 'Rajasthan', 'State'],
            [11, 'SK', 'Sikkim', 'State'],
            [33, 'TN', 'Tamil Nadu', 'State'],
            [36, 'TS', 'Telangana', 'State'],
            [38, 'DN', 'Dadra and Nagar Haveli and Daman and Diu', 'Union Territory'],
            [16, 'TR', 'Tripura', 'State'],
            [5, 'UK', 'Uttarakhand', 'State'],
            [9, 'UP', 'Uttar Pradesh', 'State'],
            [19, 'WB', 'West Bengal', 'State'],
            ] as [$lgd, $code, $name, $type]) {
                DB::table('states')->insert([
                    'lgd_code' => $lgd, 'code' => $code, 'name' => $name, 'type' => $type,
                    'status' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Left in place: these lists may hold data that other records point to.
    }
};
