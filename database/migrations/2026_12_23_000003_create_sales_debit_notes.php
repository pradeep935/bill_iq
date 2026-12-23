<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A debit note raised on a customer against a posted invoice: a later charge or a rate that was billed too low.
// It adds to what the customer owes and to output GST (GSTR-1 CDNR as note type "D").
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_debit_notes')) {
            Schema::create('sales_debit_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('companies')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignId('sales_voucher_id')->nullable()->constrained('sales_vouchers')->nullOnDelete();
                $table->string('debit_note_number', 50);
                $table->date('note_date');
                $table->string('tax_type', 20)->default('intrastate');
                $table->unsignedBigInteger('place_of_supply_state_id')->nullable();
                $table->decimal('taxable_amount', 15, 2)->default(0);
                $table->decimal('cgst_amount', 15, 2)->default(0);
                $table->decimal('sgst_amount', 15, 2)->default(0);
                $table->decimal('igst_amount', 15, 2)->default(0);
                $table->decimal('cess_amount', 15, 2)->default(0);
                $table->decimal('round_off', 15, 2)->default(0);
                $table->decimal('grand_total', 15, 2)->default(0);
                $table->string('status', 20)->default('approved')->index();
                $table->text('reason')->nullable();
                $table->text('remarks')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->timestamps();

                $table->unique(['business_id', 'debit_note_number']);
                $table->index(['business_id', 'note_date']);
                $table->index(['sales_voucher_id', 'status']);
            });
        }

        if (! Schema::hasTable('sales_debit_note_items')) {
            Schema::create('sales_debit_note_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sales_debit_note_id')->constrained('sales_debit_notes')->cascadeOnDelete();
                $table->foreignId('sales_item_id')->nullable()->constrained('sales_items')->nullOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->string('description');
                $table->string('hsn_code', 20)->nullable();
                $table->decimal('taxable_amount', 15, 2)->default(0);
                $table->decimal('gst_rate', 5, 2)->default(0);
                $table->decimal('cgst_rate', 5, 2)->default(0);
                $table->decimal('sgst_rate', 5, 2)->default(0);
                $table->decimal('igst_rate', 5, 2)->default(0);
                $table->decimal('cgst_amount', 15, 2)->default(0);
                $table->decimal('sgst_amount', 15, 2)->default(0);
                $table->decimal('igst_amount', 15, 2)->default(0);
                $table->decimal('cess_rate', 5, 2)->default(0);
                $table->decimal('cess_amount', 15, 2)->default(0);
                $table->decimal('line_total', 15, 2)->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_debit_note_items');
        Schema::dropIfExists('sales_debit_notes');
    }
};
