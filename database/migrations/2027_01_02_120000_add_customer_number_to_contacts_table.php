<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table): void {
            $table->string('customer_number', 50)->nullable();
        });
        // "B-117" and "b-117" designate the same customer.
        DB::statement('CREATE UNIQUE INDEX contacts_customer_number_unique ON contacts (organization_id, lower(customer_number))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS contacts_customer_number_unique');
        Schema::table('contacts', function (Blueprint $table): void {
            $table->dropColumn('customer_number');
        });
    }
};
