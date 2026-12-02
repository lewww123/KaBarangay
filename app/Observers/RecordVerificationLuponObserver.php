<?php

namespace App\Observers;

use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\LuponHearing;
use App\Models\LuponSettlement;
use App\Support\RecordVerificationService;

class RecordVerificationLuponObserver
{
    public function saved(LuponCase|LuponComplaint|LuponCaseParty|LuponHearing|LuponSettlement $model): void
    {
        $this->sync($model);
    }

    public function deleted(LuponCase|LuponComplaint|LuponCaseParty|LuponHearing|LuponSettlement $model): void
    {
        $this->remove($model);
    }

    private function sync(object $model): void
    {
        if (! config('record_verification.enabled')) {
            return;
        }

        $service = app(RecordVerificationService::class);

        try {
            if ($model instanceof LuponComplaint) {
                $service->syncSource('lupon_complaint', (int) $model->id);

                return;
            }

            if ($model instanceof LuponCase) {
                $service->syncSource('lupon_case', (int) $model->id);

                return;
            }

            if ($model instanceof LuponCaseParty) {
                $caseId = (int) $model->case_id;
                if ($caseId > 0) {
                    $service->syncSource('lupon_case', $caseId);
                }

                return;
            }

            if ($model instanceof LuponHearing || $model instanceof LuponSettlement) {
                $caseId = (int) $model->case_id;
                if ($caseId > 0) {
                    $service->syncSource('lupon_case', $caseId);
                }
            }
        } catch (\Throwable $e) {
            $this->markStale($service, $model, $e);
        }
    }

    private function remove(object $model): void
    {
        if (! config('record_verification.enabled')) {
            return;
        }

        $service = app(RecordVerificationService::class);
        $barangayId = (int) ($model->barangay_id ?? 0) ?: null;

        try {
            if ($model instanceof LuponCase) {
                $service->markSourceDeleted('lupon_case', (int) $model->id, $barangayId);
                $complaintId = (int) ($model->complaint_id ?? 0);
                if ($complaintId > 0) {
                    $service->syncSource('lupon_complaint', $complaintId);
                }

                return;
            }

            if ($model instanceof LuponComplaint) {
                $service->markSourceDeleted('lupon_complaint', (int) $model->id, $barangayId);

                return;
            }

            if ($model instanceof LuponCaseParty) {
                $caseId = (int) $model->case_id;
                if ($caseId > 0) {
                    $service->syncSource('lupon_case', $caseId);
                }

                return;
            }

            if ($model instanceof LuponHearing || $model instanceof LuponSettlement) {
                $caseId = (int) $model->case_id;
                if ($caseId > 0) {
                    $service->syncSource('lupon_case', $caseId);
                }
            }
        } catch (\Throwable $e) {
            $this->markStale($service, $model, $e);
        }
    }

    private function markStale(RecordVerificationService $service, object $model, \Throwable $e): void
    {
        $type = match (true) {
            $model instanceof LuponComplaint => 'lupon_complaint',
            default => 'lupon_case',
        };
        $id = $model instanceof LuponComplaint ? (int) $model->id : (int) ($model->case_id ?? $model->id);
        $barangayId = (int) ($model->barangay_id ?? 0) ?: null;
        $service->markSourceStale($type, $id, $barangayId, $e->getMessage());
        report($e);
    }
}
