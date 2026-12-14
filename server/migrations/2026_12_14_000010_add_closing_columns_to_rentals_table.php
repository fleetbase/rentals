<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What closing a rental records: when the deposit came in and was settled, how much of it went
 * towards the invoice, when the rental closed and was paid, and the charges statement issued
 * when Ledger is not installed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rentals', function (Blueprint $table) {
            $table->unsignedBigInteger('deposit_applied')->default(0)->after('deposit_method');
            $table->timestamp('deposit_received_at')->nullable()->after('deposit_applied');
            $table->timestamp('deposit_settled_at')->nullable()->after('deposit_refund_due_at');
            $table->timestamp('closed_at')->nullable()->index()->after('returned_at');
            $table->timestamp('paid_at')->nullable()->after('closed_at');
            $table->char('statement_file_uuid', 36)->nullable()->after('agreement_file_uuid');
        });
    }

    public function down(): void
    {
        Schema::table('rentals', function (Blueprint $table) {
            $table->dropIndex(['closed_at']);
            $table->dropColumn(['deposit_applied', 'deposit_received_at', 'deposit_settled_at', 'closed_at', 'paid_at', 'statement_file_uuid']);
        });
    }
};
