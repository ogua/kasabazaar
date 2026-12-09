<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Loans that repay principal in instalments, and payouts that are not part of a
 * loan's schedule.
 *
 * principal_per_period: the principal repaid with each scheduled payout. Null keeps
 * the old behaviour, where the whole principal is repaid at maturity.
 *
 * kind: scheduled (a loan's periodic payment), posted_interest (an investment's
 * posted interest paid out in cash), or carried_over (interest owed from an earlier
 * arrangement, paid as funds allow). Only scheduled payouts are a new interest cost;
 * the other two were already expensed when the interest was credited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('investments', function (Blueprint $table) {
            $table->decimal('principal_per_period', 14, 2)->nullable()->after('payout_frequency');
        });

        Schema::table('investment_interest_payouts', function (Blueprint $table) {
            $table->string('kind')->default('scheduled')->after('interest_transaction_id');
            $table->decimal('principal_due', 14, 2)->default(0)->after('amount_paid');
            $table->decimal('principal_paid', 14, 2)->default(0)->after('principal_due');
        });

        DB::table('investment_interest_payouts')
            ->whereNotNull('interest_transaction_id')
            ->update(['kind' => 'posted_interest']);
    }

    public function down(): void
    {
        Schema::table('investment_interest_payouts', function (Blueprint $table) {
            $table->dropColumn(['kind', 'principal_due', 'principal_paid']);
        });

        Schema::table('investments', function (Blueprint $table) {
            $table->dropColumn('principal_per_period');
        });
    }
};
