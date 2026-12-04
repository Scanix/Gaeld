<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->foreignId('matched_transaction_line_id')
                ->nullable()
                ->after('journal_entry_id')
                ->constrained('transaction_lines')
                ->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('reference');
            $table->foreignUuid('cancellation_journal_entry_id')
                ->nullable()
                ->after('cancelled_at')
                ->constrained('journal_entries')
                ->restrictOnDelete();

            $table->index(['matched_transaction_line_id', 'cancelled_at']);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropIndex(['matched_transaction_line_id', 'cancelled_at']);
            $table->dropConstrainedForeignId('cancellation_journal_entry_id');
            $table->dropColumn('cancelled_at');
            $table->dropConstrainedForeignId('matched_transaction_line_id');
        });
    }
};
