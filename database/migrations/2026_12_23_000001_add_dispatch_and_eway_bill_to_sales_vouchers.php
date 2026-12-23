<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Dispatch details printed on a B2B invoice (as in Tally), the transport details an e-Way Bill needs,
// and the e-Way Bill number the GST portal gives back. The seller's PIN code is needed for the e-Way Bill.
return new class extends Migration
{
    private array $saleColumns = [
        'delivery_note_no', 'dispatch_doc_no', 'dispatched_through', 'destination', 'carrier_name', 'transporter_id',
        'lr_rr_no', 'lr_rr_date', 'vehicle_no', 'transport_distance_km', 'eway_bill_no', 'eway_bill_date', 'eway_bill_valid_until',
    ];

    public function up(): void
    {
        Schema::table('sales_vouchers', function (Blueprint $table) {
            $add = fn (string $column) => ! Schema::hasColumn('sales_vouchers', $column);
            if ($add('delivery_note_no')) $table->string('delivery_note_no', 100)->nullable();
            if ($add('dispatch_doc_no')) $table->string('dispatch_doc_no', 100)->nullable();
            if ($add('dispatched_through')) $table->string('dispatched_through', 60)->nullable();
            if ($add('destination')) $table->string('destination', 120)->nullable();
            if ($add('carrier_name')) $table->string('carrier_name', 120)->nullable();
            if ($add('transporter_id')) $table->string('transporter_id', 15)->nullable();
            if ($add('lr_rr_no')) $table->string('lr_rr_no', 60)->nullable();
            if ($add('lr_rr_date')) $table->date('lr_rr_date')->nullable();
            if ($add('vehicle_no')) $table->string('vehicle_no', 20)->nullable();
            if ($add('transport_distance_km')) $table->unsignedInteger('transport_distance_km')->nullable();
            if ($add('eway_bill_no')) $table->string('eway_bill_no', 12)->nullable()->index();
            if ($add('eway_bill_date')) $table->dateTime('eway_bill_date')->nullable();
            if ($add('eway_bill_valid_until')) $table->dateTime('eway_bill_valid_until')->nullable();
        });

        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'city')) $table->string('city', 120)->nullable();
            if (! Schema::hasColumn('companies', 'pincode')) $table->string('pincode', 6)->nullable();
        });
    }

    public function down(): void
    {
        $columns = array_values(array_filter($this->saleColumns, fn ($column) => Schema::hasColumn('sales_vouchers', $column)));
        if ($columns) {
            Schema::table('sales_vouchers', fn (Blueprint $table) => $table->dropColumn($columns));
        }
        $company = array_values(array_filter(['city', 'pincode'], fn ($column) => Schema::hasColumn('companies', $column)));
        if ($company) {
            Schema::table('companies', fn (Blueprint $table) => $table->dropColumn($company));
        }
    }
};
