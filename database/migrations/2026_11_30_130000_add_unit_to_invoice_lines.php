<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional unit of measure per line ("3 Std.", "2 Stk."). Stored as a
 * UN/ECE Rec. 20 code (see InvoiceLineUnit); null keeps the previous
 * unit-less behaviour for all existing lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->string('unit', 8)->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropColumn('unit');
        });
    }
};
