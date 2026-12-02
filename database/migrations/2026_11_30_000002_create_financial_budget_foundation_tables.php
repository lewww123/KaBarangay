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
        Schema::create('financial_fund_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->string('code');
            $table->string('label');
            $table->boolean('is_standard')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['barangay_id', 'code'], 'financial_fund_sources_barangay_code_unique');
            $table->index(['barangay_id', 'is_active'], 'financial_fund_sources_barangay_active_idx');
            $table->index('created_by', 'financial_fund_sources_created_by_idx');

        });

        Schema::create('annual_budgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->integer('fiscal_year');
            $table->decimal('original_total', 15, 2)->default(0);
            $table->string('status')->default('Approved');
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['barangay_id', 'fiscal_year'], 'annual_budgets_barangay_year_unique');
            $table->index(['barangay_id', 'status'], 'annual_budgets_barangay_status_idx');
            $table->index('approved_by', 'annual_budgets_approved_by_idx');
            $table->index('created_by', 'annual_budgets_created_by_idx');

        });

        Schema::create('annual_budget_funding_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('annual_budget_id');
            $table->uuid('fund_source_id');
            $table->decimal('original_amount', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('annual_budget_id', 'annual_budget_funding_sources_budget_fk')
                ->references('id')->on('annual_budgets')->cascadeOnDelete();
            $table->foreign('fund_source_id', 'annual_budget_funding_sources_source_fk')
                ->references('id')->on('financial_fund_sources')->restrictOnDelete();
            $table->unique(['annual_budget_id', 'fund_source_id'], 'annual_budget_funding_sources_unique');
            $table->index('fund_source_id', 'annual_budget_funding_sources_source_idx');
        });

        Schema::create('annual_budget_amendments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('annual_budget_id');
            $table->uuid('fund_source_id');
            $table->decimal('amount', 15, 2);
            $table->string('reference_no')->nullable();
            $table->text('reason')->nullable();
            $table->string('status')->default('Approved');
            $table->date('effective_date')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('annual_budget_id', 'annual_budget_amendments_budget_fk')
                ->references('id')->on('annual_budgets')->cascadeOnDelete();
            $table->foreign('fund_source_id', 'annual_budget_amendments_source_fk')
                ->references('id')->on('financial_fund_sources')->restrictOnDelete();
            $table->index(['annual_budget_id', 'status'], 'annual_budget_amendments_budget_status_idx');
            $table->index('fund_source_id', 'annual_budget_amendments_source_idx');
            $table->index('effective_date', 'annual_budget_amendments_effective_idx');
            $table->index('approved_by', 'annual_budget_amendments_approved_by_idx');
            $table->index('created_by', 'annual_budget_amendments_created_by_idx');

        });

        Schema::create('mandatory_fund_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code')->unique();
            $table->string('label');
            $table->decimal('percentage', 6, 3);
            $table->string('basis');
            $table->text('legal_basis');
            $table->string('official_reference_url')->nullable();
            $table->boolean('attribution_allowed')->default(false);
            $table->json('restrictions')->nullable();
            $table->integer('effective_from_year');
            $table->integer('effective_to_year')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'effective_from_year'], 'mandatory_fund_rules_active_year_idx');
        });

        Schema::create('disbursement_reversals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('disbursement_id');
            $table->string('previous_status');
            $table->string('reversal_reason')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->useCurrent();

            $table->foreign('disbursement_id', 'disbursement_reversals_disbursement_fk')
                ->references('id')->on('disbursements')->cascadeOnDelete();
            $table->index('disbursement_id', 'disbursement_reversals_disbursement_idx');
            $table->index('reversed_by', 'disbursement_reversals_reversed_by_idx');
        });

        Schema::table('allocations', function (Blueprint $table) {
            $table->uuid('annual_budget_id')->nullable()->after('fiscal_year');
            $table->uuid('fund_source_id')->nullable()->after('annual_budget_id');
            $table->string('mandatory_fund_code')->nullable()->after('fund_type');
            $table->decimal('attributed_amount', 15, 2)->default(0)->after('amount_approved');

            $table->foreign('annual_budget_id', 'allocations_annual_budget_fk')
                ->references('id')->on('annual_budgets')->nullOnDelete();
            $table->foreign('fund_source_id', 'allocations_fund_source_fk')
                ->references('id')->on('financial_fund_sources')->nullOnDelete();
            $table->index('annual_budget_id', 'allocations_annual_budget_idx');
            $table->index('fund_source_id', 'allocations_fund_source_idx');
            $table->index('mandatory_fund_code', 'allocations_mandatory_fund_code_idx');
        });

        Schema::table('budget_amendments', function (Blueprint $table) {
            $table->uuid('fund_source_id')->nullable()->after('allocation_id');
            $table->string('status')->nullable()->after('reason');
            $table->date('effective_date')->nullable()->after('status');
            $table->foreignId('approved_by')->nullable()->after('effective_date')->constrained('users')->nullOnDelete();
            $table->boolean('requires_reconciliation')->default(false)->after('approved_by');

            $table->foreign('fund_source_id', 'budget_amendments_fund_source_fk')
                ->references('id')->on('financial_fund_sources')->nullOnDelete();
            $table->index('fund_source_id', 'budget_amendments_fund_source_idx');
            $table->index('status', 'budget_amendments_status_idx');
            $table->index('effective_date', 'budget_amendments_effective_date_idx');
            $table->index('approved_by', 'budget_amendments_approved_by_idx');

        });

        Schema::table('disbursements', function (Blueprint $table) {
            $table->timestamp('reversed_at')->nullable()->after('void_reason');
            $table->foreignId('reversed_by')->nullable()->after('reversed_at')->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable()->after('reversed_by');

            $table->index('reversed_at', 'disbursements_reversed_at_idx');
            $table->index('reversed_by', 'disbursements_reversed_by_idx');
        });

        $now = now();
        $standardSources = [
            ['code' => 'nta', 'label' => 'National Tax Allotment (NTA)'],
            ['code' => 'share_in_taxes', 'label' => 'Share in Taxes'],
            ['code' => 'local_revenue', 'label' => 'Sariling Kita / Local Revenue'],
            ['code' => 'other', 'label' => 'Other'],
        ];

        $barangayIds = DB::table('barangays')->pluck('id');
        foreach ($barangayIds as $barangayId) {
            foreach ($standardSources as $source) {
                DB::table('financial_fund_sources')->insert([
                    'id' => (string) Str::uuid(),
                    'barangay_id' => $barangayId,
                    'code' => $source['code'],
                    'label' => $source['label'],
                    'is_standard' => true,
                    'is_active' => true,
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $rules = [
            [
                'code' => 'development_fund',
                'label' => '20% Development Fund',
                'percentage' => 20.000,
                'basis' => 'NTA',
                'legal_basis' => 'Sec 287 RA 7160 + DBM-DOF-DILG JMC 1 s.2020 as supplemented by JMC 1 s.2023',
                'official_reference_url' => 'https://www.dbm.gov.ph/wp-content/uploads/Issuances/2026/Local-Budget-Circular/LOCAL-BUDGET-CIRCULAR-NO-170-BARANGAY%20BUDGETING%20MANUAL,%202026%20EDITION.pdf',
                'attribution_allowed' => false,
                'restrictions' => json_encode(['no PS', 'admin expenses', 'travel', 'training/registration fees', 'admin furniture/equipment/appliances', 'admin motor vehicles']),
            ],
            [
                'code' => 'ldrrmf',
                'label' => '5% LDRRMF',
                'percentage' => 5.000,
                'basis' => 'estimated revenue from regular sources',
                'legal_basis' => 'Sec 21 RA 10121 + NDRRMC-DBM-DILG JMC 2013-1',
                'official_reference_url' => 'https://www.dbm.gov.ph/wp-content/uploads/Issuances/2026/Local-Budget-Circular/LOCAL-BUDGET-CIRCULAR-NO-170-BARANGAY%20BUDGETING%20MANUAL,%202026%20EDITION.pdf',
                'attribution_allowed' => false,
                'restrictions' => json_encode(['30 QRF / 70 prevention-mitigation-preparedness-response-rehabilitation-recovery']),
            ],
            [
                'code' => 'sk_fund',
                'label' => '10% SK Fund',
                'percentage' => 10.000,
                'basis' => 'General Fund',
                'legal_basis' => 'Sec 20(a) RA 10742 as amended by RA 11768 + DBM-DILG-NYC JMC 2025-1 dated May 23 2025',
                'official_reference_url' => 'https://www.dbm.gov.ph/wp-content/uploads/Issuances/2025/Joint-Memorandum-Circular/DBM-DILG-NYC-JOINT-MEMORANDUM-CIRCULAR-(JMC)-NO.-1-DATED-MAY-23,-2025.pdf',
                'attribution_allowed' => false,
                'restrictions' => json_encode(['lump-sum', 'youth development only', 'not more than 25% PS and not more than 15% training']),
            ],
            [
                'code' => 'gad_fund',
                'label' => '5% GAD Fund',
                'percentage' => 5.000,
                'basis' => 'total budget appropriations',
                'legal_basis' => 'RA 7192 + RA 9710 + PCW-DILG-DBM-NEDA JMC 2016-01',
                'official_reference_url' => 'https://www.dbm.gov.ph/wp-content/uploads/Issuances/2026/Local-Budget-Circular/LOCAL-BUDGET-CIRCULAR-NO-170-BARANGAY%20BUDGETING%20MANUAL,%202026%20EDITION.pdf',
                'attribution_allowed' => true,
                'restrictions' => null,
            ],
            [
                'code' => 'lcpc_fund',
                'label' => '1% LCPC Fund',
                'percentage' => 1.000,
                'basis' => 'NTA',
                'legal_basis' => 'Sec 15 RA 9344 as amended by RA 10630',
                'official_reference_url' => 'https://www.dbm.gov.ph/wp-content/uploads/Issuances/2026/Local-Budget-Circular/LOCAL-BUDGET-CIRCULAR-NO-170-BARANGAY%20BUDGETING%20MANUAL,%202026%20EDITION.pdf',
                'attribution_allowed' => false,
                'restrictions' => null,
            ],
        ];

        foreach ($rules as $rule) {
            DB::table('mandatory_fund_rules')->insert([
                'id' => (string) Str::uuid(),
                'code' => $rule['code'],
                'label' => $rule['label'],
                'percentage' => $rule['percentage'],
                'basis' => $rule['basis'],
                'legal_basis' => $rule['legal_basis'],
                'official_reference_url' => $rule['official_reference_url'],
                'attribution_allowed' => $rule['attribution_allowed'],
                'restrictions' => $rule['restrictions'],
                'effective_from_year' => 2026,
                'effective_to_year' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('disbursements', function (Blueprint $table) {
            $table->dropIndex('disbursements_reversed_at_idx');
            $table->dropIndex('disbursements_reversed_by_idx');
            $table->dropConstrainedForeignId('reversed_by');
            $table->dropColumn(['reversed_at', 'reversal_reason']);
        });

        Schema::table('budget_amendments', function (Blueprint $table) {
            $table->dropForeign('budget_amendments_fund_source_fk');
            $table->dropIndex('budget_amendments_fund_source_idx');
            $table->dropIndex('budget_amendments_status_idx');
            $table->dropIndex('budget_amendments_effective_date_idx');
            $table->dropIndex('budget_amendments_approved_by_idx');
            $table->dropConstrainedForeignId('approved_by');

            $table->dropColumn(['fund_source_id', 'status', 'effective_date', 'requires_reconciliation']);
        });

        Schema::table('allocations', function (Blueprint $table) {
            $table->dropForeign('allocations_annual_budget_fk');
            $table->dropForeign('allocations_fund_source_fk');
            $table->dropIndex('allocations_annual_budget_idx');
            $table->dropIndex('allocations_fund_source_idx');
            $table->dropIndex('allocations_mandatory_fund_code_idx');
            $table->dropColumn(['annual_budget_id', 'fund_source_id', 'mandatory_fund_code', 'attributed_amount']);
        });

        Schema::dropIfExists('disbursement_reversals');
        Schema::dropIfExists('mandatory_fund_rules');
        Schema::dropIfExists('annual_budget_amendments');
        Schema::dropIfExists('annual_budget_funding_sources');
        Schema::dropIfExists('annual_budgets');
        Schema::dropIfExists('financial_fund_sources');
    }
};
