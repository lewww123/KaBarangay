<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\IncomeProfileController;
use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\Family;
use App\Models\Household;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\ResidentAccount;
use App\Models\ResidentIncomeProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class IncomeProfilingTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Purok $purok;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'income.collection_enabled' => true,
            'income.permissions.view.positions' => ['Income Reviewer'],
            'income.permissions.edit.positions' => ['Income Reviewer'],
        ]);

        $this->barangay = $this->createBarangay('Income Barangay', 'BRGY-INC-TEST');
        $this->purok = $this->createPurok($this->barangay, 'Income Purok');
        $this->admin = $this->createAssignedStaff(
            ['barangay' => $this->barangay, 'purok' => $this->purok],
            'admin',
            'Income Reviewer',
        );

        Route::put('/_test/income/profiles', [IncomeProfileController::class, 'store'])->middleware('web');
        Route::get('/_test/income/residents/{resident}/profile', [IncomeProfileController::class, 'residentProfile'])->middleware('web');
        Route::get('/_test/income/aggregates', [IncomeProfileController::class, 'aggregates'])->middleware('web');
        Route::get('/_test/income/families/{family}/summary', [IncomeProfileController::class, 'familySummary'])->middleware('web');
        Route::get('/_test/income/households/{household}/summary', [IncomeProfileController::class, 'householdSummary'])->middleware('web');

        $this->actingAs($this->admin);
    }

    public function test_family_and_household_summaries_use_decimal_safe_normalized_totals(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-001');
        $familyA = $this->familyFor($household, 'FAM-INC-001');
        $familyB = $this->familyFor($household, 'FAM-INC-002');
        $residentA = $this->residentFor($household, '09173001001', $familyA);
        $residentB = $this->residentFor($household, '09173001002', $familyA);
        $residentC = $this->residentFor($household, '09173001003', $familyB);

        $this->saveProfile($residentA->id, ['amount' => '1000.00', 'frequency' => 'monthly'])->assertCreated();
        $this->saveProfile($residentB->id, ['amount' => '1200.00', 'frequency' => 'annual'])->assertCreated();
        $this->saveProfile($residentC->id, ['amount' => '100.00', 'frequency' => 'weekly'])->assertCreated();

        $householdResponse = $this->getJson("/_test/income/households/{$household->id}/summary")
            ->assertOk()
            ->assertJsonPath('owner_type', 'household')
            ->assertJsonPath('combined_recorded_monthly_income', '1100.00')
            ->assertJsonPath('combined_recorded_monthly_income_cents', 110000)
            ->assertJsonPath('recipient_count', 3)
            ->assertJsonPath('normalized_recipient_count', 2)
            ->assertJsonPath('total_active_residents', 3)
            ->assertJsonPath('per_capita_monthly_income', '366.67')
            ->assertJsonPath('counts.unnormalizable', 1)
            ->assertJsonPath('counts.status_counts.Recorded', 3);

        $this->assertSame(110000, $householdResponse->json('combined_monthly_income_cents'));

        $this->getJson("/_test/income/families/{$familyA->id}/summary")
            ->assertOk()
            ->assertJsonPath('owner_type', 'family')
            ->assertJsonPath('combined_recorded_monthly_income', '1100.00')
            ->assertJsonPath('total_active_residents', 2)
            ->assertJsonPath('per_capita_monthly_income', '550.00')
            ->assertJsonPath('counts.unnormalizable', 0);
    }

    public function test_newborn_without_account_is_included_in_denominator(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-002');
        $family = $this->familyFor($household, 'FAM-INC-003');
        $adultA = $this->residentFor($household, '09173001004', $family);
        $adultB = $this->residentFor($household, '09173001005', $family);
        $newborn = $this->residentFor($household, '09173001006', $family);

        ResidentAccount::query()->where('resident_id', $newborn->id)->delete();
        $newborn->update(['birthdate' => now()->toDateString()]);

        $this->saveProfile($adultA->id, ['amount' => '1200.00', 'frequency' => 'monthly'])->assertCreated();
        $this->saveProfile($adultB->id, ['status' => 'No Income', 'amount' => null])->assertCreated();

        $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertOk()
            ->assertJsonPath('total_active_residents', 3)
            ->assertJsonPath('combined_recorded_monthly_income', '1200.00')
            ->assertJsonPath('per_capita_monthly_income', '400.00')
            ->assertJsonPath('completeness.status', 'partial')
            ->assertJsonPath('completeness.accounted_count', 2)
            ->assertJsonPath('completeness.missing_count', 1);
    }

    public function test_unknown_missing_and_bracket_only_values_are_not_zero(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-003');
        $family = $this->familyFor($household, 'FAM-INC-004');
        $unknown = $this->residentFor($household, '09173001007', $family);
        $bracketOnly = $this->residentFor($household, '09173001008', $family);
        $noIncome = $this->residentFor($household, '09173001009', $family);

        $this->saveProfile($unknown->id, ['status' => 'Unknown', 'amount' => null])->assertCreated();
        $this->saveProfile($bracketOnly->id, [
            'status' => 'Recorded',
            'amount' => null,
            'bracket' => 'Lower bracket',
            'frequency' => 'monthly',
        ])->assertCreated();
        $this->saveProfile($noIncome->id, ['status' => 'No Income', 'amount' => null])->assertCreated();

        $response = $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertOk()
            ->assertJsonPath('recipient_count', 0)
            ->assertJsonPath('normalized_recipient_count', 0)
            ->assertJsonPath('counts.missing_amount', 1)
            ->assertJsonPath('counts.bracket_only', 1)
            ->assertJsonPath('counts.status_counts.Unknown', 1)
            ->assertJsonPath('counts.status_counts.No Income', 1);

        $this->assertNull($response->json('combined_recorded_monthly_income'));
        $this->assertNull($response->json('combined_recorded_monthly_income_cents'));
        $this->assertNull($response->json('per_capita_monthly_income'));
        $this->assertStringNotContainsString('0.00', (string) $response->getContent());
    }

    public function test_shared_income_is_counted_once_per_scope(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-004');
        $family = $this->familyFor($household, 'FAM-INC-005');
        $parent = $this->residentFor($household, '09173001010', $family);
        $childA = $this->residentFor($household, '09173001011', $family);
        $childB = $this->residentFor($household, '09173001012', $family);

        $this->saveProfile($parent->id, ['amount' => '1000.00', 'frequency' => 'monthly'])->assertCreated();
        $this->saveProfile($childA->id, [
            'amount' => '1000.00',
            'frequency' => 'monthly',
            'is_shared_income' => true,
            'shared_income_owner_resident_id' => $parent->id,
        ])->assertCreated();
        $this->saveProfile($childB->id, [
            'amount' => '1000.00',
            'frequency' => 'monthly',
            'is_shared_income' => true,
            'shared_income_owner_resident_id' => $parent->id,
        ])->assertCreated();

        $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertOk()
            ->assertJsonPath('combined_recorded_monthly_income', '1000.00')
            ->assertJsonPath('combined_recorded_monthly_income_cents', 100000)
            ->assertJsonPath('recipient_count', 1)
            ->assertJsonPath('normalized_recipient_count', 1)
            ->assertJsonPath('total_active_residents', 3)
            ->assertJsonPath('counts.shared_duplicates_excluded', 2);
    }

    public function test_unauthorized_access_is_rejected_without_disclosing_amounts(): void
    {
        $secret = '987654.32';
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-005');
        $family = $this->familyFor($household, 'FAM-INC-006');
        $resident = $this->residentFor($household, '09173001013', $family);

        config(['income.collection_enabled' => false]);

        $this->putJson('/_test/income/profiles', $this->profilePayload($resident->id, ['amount' => $secret]))
            ->assertForbidden()
            ->assertDontSee($secret);
        $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertForbidden()
            ->assertDontSee($secret);

        config([
            'income.collection_enabled' => true,
            'income.permissions.view.positions' => [],
            'income.permissions.edit.positions' => [],
        ]);

        $this->putJson('/_test/income/profiles', $this->profilePayload($resident->id, ['amount' => $secret]))
            ->assertForbidden()
            ->assertDontSee($secret);
        $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertForbidden()
            ->assertDontSee($secret);

        config([
            'income.permissions.view.positions' => ['Income Reviewer'],
            'income.permissions.edit.positions' => ['Income Reviewer'],
        ]);

        $otherBarangay = $this->createBarangay('Income Other Barangay', 'BRGY-INC-OTHER');
        $otherPurok = $this->createPurok($otherBarangay, 'Income Other Purok');
        $otherHousehold = $this->householdFor($otherBarangay, $otherPurok, 'HH-INC-OTHER');
        $otherFamily = $this->familyFor($otherHousehold, 'FAM-INC-OTHER');
        $otherResident = $this->residentFor($otherHousehold, '09173001014', $otherFamily);

        ResidentIncomeProfile::query()->create([
            'barangay_id' => $otherBarangay->id,
            'resident_id' => $otherResident->id,
            'sources' => ['Employment'],
            'amount' => $secret,
            'frequency' => 'monthly',
            'status' => 'Recorded',
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $this->getJson("/_test/income/families/{$otherFamily->id}/summary")
            ->assertNotFound()
            ->assertDontSee($secret);
    }

    public function test_audit_log_does_not_contain_amounts_or_brackets(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-006');
        $family = $this->familyFor($household, 'FAM-INC-007');
        $resident = $this->residentFor($household, '09173001015', $family);

        $this->saveProfile($resident->id, [
            'amount' => '1234.56',
            'bracket' => 'Upper bracket',
            'frequency' => 'monthly',
        ])->assertCreated();

        $log = AuditLog::query()
            ->where('event', 'income_profile.saved')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $context = (string) DB::table('audit_logs')->where('id', $log->id)->value('context');
        $contextData = json_decode($context, true);
        $this->assertStringNotContainsString('1234.56', $context);
        $this->assertStringNotContainsString('Upper bracket', $context);
        $this->assertStringNotContainsString('bracket', $context);
        $this->assertSame('Recorded', is_array($contextData) ? ($contextData['new_status'] ?? null) : null);
    }

    public function test_resident_profile_returns_safe_dto_and_no_store_headers(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-007');
        $family = $this->familyFor($household, 'FAM-INC-008');
        $resident = $this->residentFor($household, '09173001016', $family);
        $owner = $this->residentFor($household, '09173001017', $family);

        $this->saveProfile($resident->id, [
            'amount' => '555.55',
            'frequency' => 'monthly',
            'is_shared_income' => true,
            'shared_income_owner_resident_id' => $owner->id,
        ])->assertCreated();

        $this->getJson("/_test/income/residents/{$resident->id}/profile")
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('resident_id', $resident->id)
            ->assertJsonPath('profile.status', 'Recorded')
            ->assertJsonPath('profile.amount', '555.55')
            ->assertJsonPath('profile.shared_income_owner_resident_id', $owner->id)
            ->assertJsonPath('related.profession.available', true)
            ->assertJsonPath('related.profession.recorded', false)
            ->assertJsonPath('options.status_labels.Recorded', 'Recorded')
            ->assertJsonPath('permissions.can_view_aggregate', false)
            ->assertJsonMissingPath('profile.id')
            ->assertJsonMissingPath('profile.barangay_id')
            ->assertJsonMissingPath('profile.created_by');
    }

    public function test_resident_profile_rejects_unauthorized_and_cross_barangay_access(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-008');
        $family = $this->familyFor($household, 'FAM-INC-009');
        $resident = $this->residentFor($household, '09173001018', $family);
        $secret = '3210.99';

        $this->saveProfile($resident->id, ['amount' => $secret])->assertCreated();
        config(['income.permissions.view.positions' => []]);

        $this->getJson("/_test/income/residents/{$resident->id}/profile")
            ->assertForbidden()
            ->assertDontSee($secret);

        config(['income.permissions.view.positions' => ['Income Reviewer']]);
        $otherBarangay = $this->createBarangay('Income Other Barangay 2', 'BRGY-INC-OTHER-2');
        $otherPurok = $this->createPurok($otherBarangay, 'Income Other Purok 2');
        $otherResident = $this->residentFor($this->householdFor($otherBarangay, $otherPurok, 'HH-INC-OTHER-2'), '09173001019');

        $this->getJson("/_test/income/residents/{$otherResident->id}/profile")
            ->assertNotFound()
            ->assertDontSee($secret);
    }

    public function test_aggregate_endpoint_is_permission_gated_and_metadata_only(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-009');
        $family = $this->familyFor($household, 'FAM-INC-010');
        $residentA = $this->residentFor($household, '09173001020', $family);
        $residentB = $this->residentFor($household, '09173001021', $family);
        $residentC = $this->residentFor($household, '09173001022', $family);
        $secret = '9999.99';

        $this->saveProfile($residentA->id, ['amount' => $secret, 'frequency' => 'monthly'])->assertCreated();
        $this->saveProfile($residentB->id, ['status' => 'Unknown', 'amount' => null])->assertCreated();
        $this->saveProfile($residentC->id, ['amount' => '10.00', 'frequency' => 'irregular'])->assertCreated();

        config(['income.permissions.aggregate.positions' => []]);
        $this->getJson('/_test/income/aggregates')
            ->assertForbidden()
            ->assertDontSee($secret);

        config(['income.permissions.aggregate.positions' => ['Income Reviewer']]);
        $response = $this->getJson('/_test/income/aggregates')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('total_active_residents', 4)
            ->assertJsonPath('recorded_count', 2)
            ->assertJsonPath('status_counts.Unknown', 1)
            ->assertJsonMissingPath('profiles')
            ->assertJsonMissingPath('resident_ids');

        $data = $response->json();
        $this->assertIsInt($data['missing_amount'] ?? null);
        $this->assertIsInt($data['unnormalizable_count'] ?? null);
        $this->assertIsArray($data['status_counts'] ?? null);
        $this->assertIsArray($data['completeness'] ?? null);
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString($secret, $content);
        $this->assertStringNotContainsString('"resident_id"', $content);
        $this->assertStringNotContainsString('"profiles"', $content);
    }

    public function test_income_responses_include_no_store_headers(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-010');
        $family = $this->familyFor($household, 'FAM-INC-011');
        $resident = $this->residentFor($household, '09173001023', $family);

        $this->saveProfile($resident->id, ['amount' => '100.00'])->assertCreated();
        config(['income.permissions.aggregate.positions' => ['Income Reviewer']]);

        $this->putJson('/_test/income/profiles', $this->profilePayload($resident->id, ['amount' => '101.00']))
            ->assertCreated()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->getJson("/_test/income/households/{$household->id}/summary")
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }

    public function test_applicable_shared_income_is_deduped_and_keeps_existing_summary_keys(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-011');
        $family = $this->familyFor($household, 'FAM-INC-012');
        $owner = $this->residentFor($household, '09173001024', $family);
        $memberA = $this->residentFor($household, '09173001025', $family);
        $memberB = $this->residentFor($household, '09173001026', $family);

        $this->saveProfile($owner->id, ['amount' => '1000.00', 'frequency' => 'monthly'])->assertCreated();
        $this->saveProfile($memberA->id, [
            'amount' => '1000.00',
            'frequency' => 'monthly',
            'is_shared_income' => true,
            'shared_income_owner_resident_id' => $owner->id,
        ])->assertCreated();
        $this->saveProfile($memberB->id, [
            'amount' => '1000.00',
            'frequency' => 'monthly',
            'is_shared_income' => true,
            'shared_income_owner_resident_id' => $owner->id,
        ])->assertCreated();

        $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertOk()
            ->assertJsonPath('combined_recorded_monthly_income', '1000.00')
            ->assertJsonPath('combined_recorded_monthly_income_cents', 100000)
            ->assertJsonPath('applicable_shared_income', '1000.00')
            ->assertJsonPath('applicable_shared_income_cents', 100000)
            ->assertJsonPath('recipient_count', 1)
            ->assertJsonPath('income_recipient_count', 1)
            ->assertJsonPath('counts.shared_duplicates_excluded', 2);
    }

    public function test_applicable_shared_income_is_normalized_before_dedupe(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-INC-012');
        $family = $this->familyFor($household, 'FAM-INC-013');
        $owner = $this->residentFor($household, '09173001027', $family);
        $member = $this->residentFor($household, '09173001028', $family);

        $this->saveProfile($owner->id, ['amount' => '1200.00', 'frequency' => 'annual'])->assertCreated();
        $this->saveProfile($member->id, [
            'amount' => '1200.00',
            'frequency' => 'annual',
            'is_shared_income' => true,
            'shared_income_owner_resident_id' => $owner->id,
        ])->assertCreated();

        $this->getJson("/_test/income/families/{$family->id}/summary")
            ->assertOk()
            ->assertJsonPath('combined_recorded_monthly_income', '100.00')
            ->assertJsonPath('applicable_shared_income', '100.00')
            ->assertJsonPath('applicable_shared_income_cents', 10000)
            ->assertJsonPath('recipient_count', 1)
            ->assertJsonPath('counts.shared_duplicates_excluded', 1);
    }

    public function test_env_driven_income_permissions_are_parsed_from_config(): void
    {
        $old = getenv('KABARANGAY_INCOME_VIEW_DEPARTMENTS');
        $oldAgg = getenv('KABARANGAY_INCOME_AGGREGATE_POSITIONS');
        putenv('KABARANGAY_INCOME_VIEW_DEPARTMENTS=admin, clerk,, ');
        $_ENV['KABARANGAY_INCOME_VIEW_DEPARTMENTS'] = 'admin, clerk,, ';
        $_SERVER['KABARANGAY_INCOME_VIEW_DEPARTMENTS'] = 'admin, clerk,, ';
        putenv('KABARANGAY_INCOME_AGGREGATE_POSITIONS=Aggregate Reviewer');
        $_ENV['KABARANGAY_INCOME_AGGREGATE_POSITIONS'] = 'Aggregate Reviewer';
        $_SERVER['KABARANGAY_INCOME_AGGREGATE_POSITIONS'] = 'Aggregate Reviewer';

        try {
            $config = require base_path('config/income.php');
            $this->assertSame(['admin', 'clerk'], $config['permissions']['view']['departments']);
            $this->assertSame(['Aggregate Reviewer'], $config['permissions']['aggregate']['positions']);
            $this->assertSame([], $config['permissions']['edit']['departments']);
        } finally {
            foreach (['KABARANGAY_INCOME_VIEW_DEPARTMENTS' => $old, 'KABARANGAY_INCOME_AGGREGATE_POSITIONS' => $oldAgg] as $key => $value) {
                if ($value === false) {
                    putenv($key);
                    unset($_ENV[$key], $_SERVER[$key]);
                } else {
                    putenv($key.'='.$value);
                    $_ENV[$key] = $value;
                    $_SERVER[$key] = $value;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return TestResponse<Response>
     */
    private function saveProfile(int $residentId, array $overrides = []): TestResponse
    {
        return $this->putJson('/_test/income/profiles', $this->profilePayload($residentId, $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function profilePayload(int $residentId, array $overrides = []): array
    {
        return array_merge([
            'resident_id' => $residentId,
            'status' => 'Recorded',
            'sources' => ['Employment'],
            'reporting_period' => '2026-11',
            'is_shared_income' => false,
        ], $overrides);
    }

    private function householdFor(Barangay $barangay, Purok $purok, string $code): Household
    {
        return Household::query()->create([
            'barangay_id' => $barangay->id,
            'purok_id' => $purok->id,
            'household_code' => $code,
        ]);
    }

    private function familyFor(Household $household, string $code): Family
    {
        return Family::query()->create([
            'barangay_id' => $household->barangay_id,
            'household_id' => $household->id,
            'family_code' => $code,
            'family_name' => 'Income Family '.$code,
        ]);
    }

    private function residentFor(Household $household, string $mobile, ?Family $family = null): Resident
    {
        $resident = $this->createResident(
            Barangay::query()->findOrFail($household->barangay_id),
            Purok::query()->findOrFail($household->purok_id),
            ['mobile' => $mobile],
        );
        $resident->update([
            'household_id' => $household->id,
            'household_relationship' => 'Member',
            'family_id' => $family?->id,
        ]);

        return $resident->refresh();
    }
}
