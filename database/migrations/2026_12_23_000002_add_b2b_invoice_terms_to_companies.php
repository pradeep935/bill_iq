<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A declaration printed only on B2B tax invoices (payment terms, delivery terms, jurisdiction).
// Other bills keep printing the ordinary invoice terms.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('companies', 'b2b_invoice_terms')) {
            Schema::table('companies', fn (Blueprint $table) => $table->text('b2b_invoice_terms')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'b2b_invoice_terms')) {
            Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('b2b_invoice_terms'));
        }
    }
};
