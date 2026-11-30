<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('invoice_pdf_template', 20)->default('classic')->after('invoice_show_branding');
            $table->string('phone', 50)->nullable()->after('contact_email');
            $table->string('website', 255)->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['invoice_pdf_template', 'phone', 'website']);
        });
    }
};
