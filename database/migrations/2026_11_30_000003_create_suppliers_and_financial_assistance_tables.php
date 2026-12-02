<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers')) {
            Schema::create('suppliers', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
                $table->string('name');
                $table->string('category')->nullable();
                $table->string('contact_person')->nullable();
                $table->string('contact_number')->nullable();
                $table->text('address')->nullable();
                $table->string('email')->nullable();
                $table->string('tin_registration')->nullable();
                $table->string('status')->default('Active');
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['barangay_id', 'status'], 'suppliers_barangay_status_idx');
                $table->index(['barangay_id', 'name'], 'suppliers_barangay_name_idx');
            });
        }

        if (Schema::hasTable('allocations') && ! Schema::hasColumn('allocations', 'is_assistance')) {
            Schema::table('allocations', function (Blueprint $table) {
                $table->boolean('is_assistance')->default(false)->after('status');
                $table->index('is_assistance', 'allocations_is_assistance_idx');
            });
        }

        if (Schema::hasTable('disbursements')) {
            Schema::table('disbursements', function (Blueprint $table) {
                if (! Schema::hasColumn('disbursements', 'beneficiary_resident_id')) {
                    $table->foreignId('beneficiary_resident_id')->nullable()->after('allocation_id')->constrained('residents')->nullOnDelete();
                }
                if (! Schema::hasColumn('disbursements', 'supplier_id')) {
                    $table->uuid('supplier_id')->nullable()->after('beneficiary_resident_id');
                }
                if (! Schema::hasColumn('disbursements', 'assistance_type')) {
                    $table->string('assistance_type')->nullable()->after('supplier_id');
                }
                if (! Schema::hasColumn('disbursements', 'beneficiary_sector')) {
                    $table->string('beneficiary_sector')->nullable()->after('assistance_type');
                }
                if (! Schema::hasColumn('disbursements', 'payee_type')) {
                    $table->string('payee_type')->nullable()->after('beneficiary_sector');
                }
                if (! Schema::hasColumn('disbursements', 'is_financial_assistance')) {
                    $table->boolean('is_financial_assistance')->default(false)->after('payee_type');
                }
                if (! Schema::hasColumn('disbursements', 'supporting_reference')) {
                    $table->string('supporting_reference')->nullable()->after('dv_number');
                }
            });

            Schema::table('disbursements', function (Blueprint $table) {
                if (Schema::hasColumn('disbursements', 'supplier_id')) {
                    $table->index('supplier_id', 'disbursements_supplier_id_idx');
                }
                if (Schema::hasColumn('disbursements', 'beneficiary_resident_id')) {
                    $table->index('beneficiary_resident_id', 'disbursements_beneficiary_resident_id_idx');
                }
                if (Schema::hasColumn('disbursements', 'is_financial_assistance')) {
                    $table->index('is_financial_assistance', 'disbursements_is_financial_assistance_idx');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('disbursements')) {
            Schema::table('disbursements', function (Blueprint $table) {
                $columns = [
                    'supporting_reference',
                    'is_financial_assistance',
                    'payee_type',
                    'beneficiary_sector',
                    'assistance_type',
                    'supplier_id',
                    'beneficiary_resident_id',
                ];
                foreach ($columns as $column) {
                    if (Schema::hasColumn('disbursements', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('allocations') && Schema::hasColumn('allocations', 'is_assistance')) {
            Schema::table('allocations', function (Blueprint $table) {
                $table->dropColumn('is_assistance');
            });
        }

        Schema::dropIfExists('suppliers');
    }
};
