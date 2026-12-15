<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers')->restrictOnDelete();
            $table->foreignId('issued_cost_center_id')->nullable()->index()->constrained('cost_centers')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('issued_cost_center_id');
            $table->dropConstrainedForeignId('cost_center_id');
        });
    }
};
