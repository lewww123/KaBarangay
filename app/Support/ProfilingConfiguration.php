<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProfilingConfiguration
{
    public function __construct(
        private readonly ProfilingAccess $access,
        private readonly ProfilingCatalog $catalog,
        private readonly ProfilingHistory $history,
    ) {}

    public function assertHealthEnablementAllowed(User $actor): void
    {
        if (! $this->access->canEditSensitive($actor)) {
            throw ValidationException::withMessages([
                'health' => 'You are not authorized to review health-related profiling configuration.',
            ]);
        }

        if (! $this->access->healthConfigured() || ! $this->access->healthApprovalsComplete()) {
            throw ValidationException::withMessages([
                'health' => 'Health-related profiling approvals are incomplete.',
            ]);
        }

        $issues = $this->access->healthPolicyIssues($this->catalog->definitions());

        if ($issues !== []) {
            throw ValidationException::withMessages([
                'health' => 'Health-related profiling configuration is inconsistent: '.implode(', ', $issues).'.',
            ]);
        }

        DB::transaction(function () use ($actor): void {
            foreach (config('profiling.health.field_keys', []) as $fieldKey) {
                $field = $this->catalog->field((string) $fieldKey);

                if ($field === null) {
                    continue;
                }

                $this->history->recordConfigurationChangeOrFail(
                    (int) $actor->barangay_id,
                    $actor->id,
                    $field,
                    'enablement_reviewed',
                    [
                        'new_state' => 'pending_enablement',
                        'reason_code' => 'policy_review_complete',
                    ],
                );
            }
        });
    }
}
