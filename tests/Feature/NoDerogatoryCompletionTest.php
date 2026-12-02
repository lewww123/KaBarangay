<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateRequest;
use App\Support\CertificateRequestDetails;
use App\Support\CertificateRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class NoDerogatoryCompletionTest extends TestCase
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

    public function test_admin_cannot_access_other_barangay_certificate_request_payload(): void
    {
        $b1=$this->createBarangay('B1','B1'); $b2=$this->createBarangay('B2','B2');
        $p1=$this->createPurok($b1,'P1'); $p2=$this->createPurok($b2,'P2');
        $r2=$this->createResident($b2,$p2);
        $admin1=$this->createStaff($b1,'admin');
        $cert=Certificate::create(['barangay_id'=>$b2->id,'name'=>'Certificate of No Derogatory Record','code'=>'NO_DEROGATORY','fee'=>0,'is_active'=>true]);
        CertificateRequest::create(['barangay_id'=>$b2->id,'resident_id'=>$r2->id,'certificate_id'=>$cert->id,'reference'=>'ND-X','purpose'=>'Employment','fee'=>0,'status'=>'Pending','additional_details'=>CertificateRequestDetails::mergeMeta(null,'no_derogatory',['clerk_notes'=>'secret'])]);
        $res=$this->actingAsStaff($admin1)->get('/admin/certificates');
        $res->assertOk();
        $this->assertStringNotContainsString('ND-X', json_encode($res->original->getData()['page']['props']));
        $this->assertStringNotContainsString('secret', json_encode($res->original->getData()['page']['props']));
    }

    public function test_resident_payload_does_not_leak_confidential_no_derogatory_meta(): void
    {
        $b=$this->createBarangay('B3','B3'); $p=$this->createPurok($b,'P1'); $r=$this->createResident($b,$p);
        $cert=Certificate::create(['barangay_id'=>$b->id,'name'=>'Certificate of No Derogatory Record','code'=>'NO_DEROGATORY','fee'=>0,'is_active'=>true]);
        $req=CertificateRequest::create(['barangay_id'=>$b->id,'resident_id'=>$r->id,'certificate_id'=>$cert->id,'reference'=>'ND-R','purpose'=>'Employment','fee'=>0,'status'=>'Processing','additional_details'=>CertificateRequestDetails::mergeMeta(null,'no_derogatory',['clerk_notes'=>'secret','lupon_record_check'=>true,'physical_blotter_check'=>true,'clearance_status'=>'cleared'])]);
        CertificateRequestWorkflow::recordInitial($req);
        $user=\App\Models\User::factory()->create(['barangay_id'=>$b->id,'resident_id'=>$r->id]);
        $res=$this->actingAs($user)->withSession(['resident_id'=>$r->id,'resident_barangay_id'=>$b->id,'resident_logged_in'=>true])->get('/resident/certificates');
        $json=json_encode($res->original->getData()['page']['props']);
        $this->assertStringNotContainsString('secret', $json);
        $this->assertStringNotContainsString('clerk_notes', $json);
        $this->assertStringNotContainsString('lupon_record_check', $json);
    }
}
