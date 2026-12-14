<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The first revision of the bank selection migration only added the two account IDs.
        if (! Schema::hasColumn('invoices', 'issued_payment_details')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->json('issued_payment_details')->nullable();
            });
        }
    }

    public function down(): void
    {
        // The original bank selection migration owns this column. Preserve issued snapshots on rollback.
    }
};
