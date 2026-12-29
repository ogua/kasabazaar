<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('tax_treatment', 20)->default('personal')->after('vat');
            $table->decimal('import_tax', 10, 2)->default(0)->after('tax_treatment')->comment('Billed inside total');
            $table->decimal('vehicle_tax_billed', 10, 2)->default(0)->after('import_tax')->comment('Assessed vehicle duty, part of import_tax');
            $table->decimal('import_tax_estimate_unbilled', 10, 2)->default(0)->after('vehicle_tax_billed')->comment('Vehicle duty payable on clearance');
            $table->boolean('import_tax_overridden')->default(false)->after('import_tax_estimate_unbilled');
            $table->string('import_tax_note', 500)->nullable()->after('import_tax_overridden');
            $table->json('tax_rates')->nullable()->after('import_tax_note')->comment('Rates in force when the tax was first worked out');

            $table->dateTime('payment_due_at')->nullable()->after('payment_status')->index();
            $table->decimal('late_fee', 10, 2)->default(0)->after('payment_due_at');
            $table->decimal('late_fee_percent', 5, 2)->nullable()->after('late_fee')->comment('Rate in force when the fee was charged');
            $table->dateTime('late_fee_assessed_at')->nullable()->after('late_fee_percent');
            $table->dateTime('late_fee_waived_at')->nullable()->after('late_fee_assessed_at');
            $table->foreignUuid('late_fee_waived_by')->nullable()->after('late_fee_waived_at');
            $table->string('late_fee_waived_reason', 500)->nullable()->after('late_fee_waived_by');
        });

        // Import tax is collected for the authorities, so it is part of what the customer
        // owes but never of what the company earned. Reports sum these instead of total.
        Schema::table('shipments', function (Blueprint $table) {
            $table->decimal('revenue', 10, 2)->virtualAs('total - import_tax')->after('total');
            $table->decimal('revenue_ghs', 12, 2)->virtualAs('total_ghs - import_tax * COALESCE(exchange_rate_at_shipment, 0)')->after('total_ghs');
        });

        Schema::table('shipment_items', function (Blueprint $table) {
            $table->decimal('declared_value', 10, 2)->nullable()->after('item_cost')->comment('Goods value of the line, as declared');
            $table->decimal('taxable_value', 10, 2)->nullable()->after('declared_value')->comment('Declared value, or the typical one when none was declared');
            $table->decimal('duty_percent', 5, 2)->nullable()->after('taxable_value');
            $table->decimal('tax_amount', 10, 2)->default(0)->after('duty_percent');
            $table->boolean('tax_billed')->default(false)->after('tax_amount');
        });

        $this->addLiabilityAccount();
    }

    /**
     * Where the collected tax sits until it is paid over, plus the expense category staff
     * record that payment under. Only for a chart already seeded; ChartOfAccountsSeeder
     * covers a fresh install.
     */
    private function addLiabilityAccount(): void
    {
        $sibling = DB::table('chart_of_accounts')->where('code', 'LIA-WHT')->first();

        if (! $sibling) {
            return;
        }

        if (! DB::table('chart_of_accounts')->where('code', 'LIA-IMPORT-TAX')->exists()) {
            DB::table('chart_of_accounts')->insert([
                'id' => (string) Str::uuid(),
                'code' => 'LIA-IMPORT-TAX',
                'name' => 'Import Duty & Taxes Collected',
                'type' => $sibling->type,
                'subtype' => $sibling->subtype,
                'statement_line' => $sibling->statement_line,
                'sort_order' => $sibling->sort_order,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! DB::table('expense_categories')->where('code', 'IMPORT_TAX_REMITTED')->exists()) {
            DB::table('expense_categories')->insert([
                'id' => (string) Str::uuid(),
                'name' => 'Import Tax Paid Over (collected from customers)',
                'code' => 'IMPORT_TAX_REMITTED',
                'chart_of_account_id' => DB::table('chart_of_accounts')->where('code', 'LIA-IMPORT-TAX')->value('id'),
                'description' => 'Duty and taxes billed to customers on their invoices and now paid to customs. Settles a liability, so it is not a cost to the company.',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('shipment_items', function (Blueprint $table) {
            $table->dropColumn(['declared_value', 'taxable_value', 'duty_percent', 'tax_amount', 'tax_billed']);
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn(['revenue', 'revenue_ghs']);
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex(['payment_due_at']);
            $table->dropColumn([
                'tax_treatment', 'import_tax', 'vehicle_tax_billed', 'import_tax_estimate_unbilled', 'import_tax_overridden',
                'import_tax_note', 'tax_rates', 'payment_due_at', 'late_fee', 'late_fee_percent', 'late_fee_assessed_at',
                'late_fee_waived_at', 'late_fee_waived_by', 'late_fee_waived_reason',
            ]);
        });
    }
};
