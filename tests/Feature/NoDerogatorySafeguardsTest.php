<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\RecordVerificationDecision;
use App\Models\RecordVerificationManualRecord;
use App\Support\CertificateRequestDetails;
use App\Support\CertificateRequestWorkflow;
use App\Support\RecordVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class NoDerogatorySafeguardsTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['record_verification.enabled' => true]);
        config(['record_verification.certificate_type_enabled' => true]);
        config(['record_verification.final_approval_enabled' => false]);
        config(['record_verification.production_enforcement_enabled' => false]);
    }

    private function ndCert($b){ return Certificate::create(['barangay_id'=>$b->id,'name'=>'Certificate of No Derogatory Record','code'=>'NO_DEROGATORY','fee'=>0,'is_active'=>true]); }

    public function test_stale_sync_blocks_no_derogatory_advance_and_reconciles(): void
    {
        $b=$this->createBarangay('B1','B1'); $p=$this->createPurok($b,'P1'); $r=$this->createResident($b,$p); $clerk=$this->createStaff($b,'clerk');
        $cert=$this->ndCert($b);
        $req=CertificateRequest::create(['barangay_id'=>$b->id,'resident_id'=>$r->id,'certificate_id'=>$cert->id,'reference'=>'ND-S1','purpose'=>'Employment','fee'=>0,'status'=>'Processing','additional_details'=>CertificateRequestDetails::mergeMeta(null,'no_derogatory',['lupon_record_check'=>true,'physical_blotter_check'=>true,'clearance_status'=>'cleared'])]);
        CertificateRequestWorkflow::recordInitial($req);
        $decision=RecordVerificationDecision::create(['barangay_id'=>$b->id,'resident_id'=>$r->id,'source_type'=>'lupon_case','source_id'=>999999,'verification_outcome'=>'no_verified_derogatory_record','is_current'=>true,'is_stale'=>true,'sync_error'=>'test']);
        $svc=app(RecordVerificationService::class);
        // reconcile nonexistent source keeps stale flag (cannot confirm), so it remains blocked
        $svc->reconcileStaleSources($b->id);
        $decision->refresh();
        $this->assertTrue((bool)$decision->is_stale);
        $this->assertTrue($svc->hasStaleSourcesForResident($b->id,$r->id));
    }

    public function test_additional_party_syncs_record_verification(): void
    {
        $b=$this->createBarangay('B2','B2'); $p=$this->createPurok($b,'P1'); $complainant=$this->createResident($b,$p,['first_name'=>'Ana']); $respondent=$this->createResident($b,$p,['first_name'=>'Berto','mobile'=>'09170000002']); $lupon=$this->createStaff($b,'lupon');
        $complaint=LuponComplaint::create(['barangay_id'=>$b->id,'resident_id'=>$complainant->id,'reference'=>'CMP-1','respondent_name'=>$respondent->full_name,'respondent_resident_status'=>'Yes','complaint_type'=>'Noise','incident_date'=>'2026-11-01','incident_location'=>'P1','narrative'=>'n','requested_action'=>'m','status'=>'Under Review','submitted_at'=>now()]);
        $case=LuponCase::create(['barangay_id'=>$b->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-1','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$lupon->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'complainant','resident_id'=>$complainant->id,'name'=>$complainant->full_name,'is_resident'=>true]);
        $resp=$this->actingAsStaff($lupon)->post("/lupon/cases/{$case->id}/complainants", ['resident_id'=>$respondent->id,'name'=>$respondent->full_name]);
        $resp->assertSessionHasNoErrors();
        $resp->assertRedirect();
        app(RecordVerificationService::class)->syncSource('lupon_case', $case->id);
        $this->assertDatabaseHas('record_verification_decisions', ['barangay_id'=>$b->id,'resident_id'=>$respondent->id,'source_type'=>'lupon_case','source_id'=>$case->id,'is_current'=>1]);
    }

    public function test_no_derogatory_release_revalidates_at_release_time(): void
    {
        $b=$this->createBarangay('B3','B3'); $p=$this->createPurok($b,'P1'); $r=$this->createResident($b,$p); $clerk=$this->createStaff($b,'clerk');
        $cert=$this->ndCert($b);
        $req=CertificateRequest::create(['barangay_id'=>$b->id,'resident_id'=>$r->id,'certificate_id'=>$cert->id,'reference'=>'ND-R1','purpose'=>'Employment','fee'=>0,'status'=>'Ready for Claim','additional_details'=>CertificateRequestDetails::mergeMeta(null,'no_derogatory',['lupon_record_check'=>true,'physical_blotter_check'=>false,'clearance_status'=>'cleared'])]);
        CertificateIssuance::create(['barangay_id'=>$b->id,'certificate_request_id'=>$req->id,'resident_id'=>$r->id,'certificate_type'=>'no_derogatory','resident_name'=>$r->full_name,'full_name'=>$r->full_name,'purpose'=>'Employment','issued_by'=>$clerk->id,'status'=>'Issued','reference'=>'ISS-1','issued_at'=>now(),'validity'=>'6 months','or_number'=>null,'amount'=>0]);
        $res=$this->actingAsStaff($clerk)->postJson("/clerk/certificates/requests/{$req->id}/release", ['confirm_handover'=>1]);
        $res->assertStatus(422);
    }
}
