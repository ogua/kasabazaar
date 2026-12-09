<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a compounding investment pay its interest out in cash instead of adding it to
 * the balance. A payout created from a posted interest credit points back at that
 * credit, so revising or reversing the credit can follow it, and the P&L does not
 * expense the same interest twice (once as the credit, once as the payout).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('investments', function (Blueprint $table) {
            $table->string('interest_handling')->default('compound')->after('capital_type');
        });

        Schema::table('investment_interest_payouts', function (Blueprint $table) {
            $table->uuid('interest_transaction_id')->nullable()->after('investor_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('investment_interest_payouts', function (Blueprint $table) {
            $table->dropIndex(['interest_transaction_id']);
            $table->dropColumn('interest_transaction_id');
        });

        Schema::table('investments', function (Blueprint $table) {
            $table->dropColumn('interest_handling');
        });
    }
};
