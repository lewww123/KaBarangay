<?php

namespace App\Support;

use App\Models\ProfilingFieldDefinition;
use App\Models\Resident;
use App\Models\ResidentAccount;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class ProfilingAccess
{
    public function canViewSensitive(?Authenticatable $user): bool
    {
        return $this->hasConfiguredAccess($user, 'view');
    }

    public function canEditSensitive(?Authenticatable $user): bool
    {
        return $this->hasConfiguredAccess($user, 'edit');
    }

    public function healthConfigured(): bool
    {
        return (bool) config('profiling.health.collection_enabled', false);
    }

    public function healthApprovalsComplete(): bool
    {
        $approvals = config('profiling.health.required_approvals', []);

        if (! is_array($approvals) || $approvals === []) {
            return false;
        }

        foreach ($approvals as $approved) {
            if ($approved !== true && $approved !== 1 && $approved !== '1') {
                return false;
            }
        }

        return true;
    }

    public function healthCollectionEnabled(): bool
    {
        return $this->healthConfigured() && $this->healthApprovalsComplete();
    }

    /**
     * @param  Collection<int, ProfilingFieldDefinition>  $definitions
     * @return array<int, string>
     */
    public function healthPolicyIssues(Collection $definitions): array
    {
        $issues = [];
        $configured = $this->healthConfigured();
        $enabled = $this->healthCollectionEnabled();
        $configuredKeys = $this->configured(config('profiling.health.field_keys', []));

        if ($configured && ! $this->healthApprovalsComplete()) {
            $issues[] = 'health_approvals_incomplete';
        }

        if ($configured && $configuredKeys === []) {
            $issues[] = 'health_fields_not_configured';
        }

        $keyed = $definitions->keyBy('field_key');

        foreach ($configuredKeys as $fieldKey) {
            $definition = $keyed->get($fieldKey);

            if ($definition === null) {
                $issues[] = 'health_field_missing';

                continue;
            }

            if (! (bool) $definition->is_sensitive) {
                $issues[] = 'health_field_not_sensitive';
            }

            if ($enabled && (
                ! (bool) $definition->is_active
                || $definition->availability_status !== 'available'
                || ! (bool) $definition->collection_enabled
            )) {
                $issues[] = 'health_definitions_not_enabled';
            }
        }

        if (! $configured && $enabled) {
            $issues[] = 'health_policy_conflict';
        }

        return array_values(array_unique($issues));
    }

    /** @return array<string, bool> */
    public function permissions(?Authenticatable $user): array
    {
        return [
            'view_sensitive' => $this->canViewSensitive($user),
            'edit_sensitive' => $this->canEditSensitive($user),
            'health_collection_enabled' => $this->healthCollectionEnabled(),
        ];
    }

    private function hasConfiguredAccess(?Authenticatable $user, string $action): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $signature = json_encode([
            $action,
            $user->id,
            $user->barangay_id,
            $user->resident_id,
            $user->status,
            config("profiling.sensitive_permissions.$action.departments", []),
            config("profiling.sensitive_permissions.$action.positions", []),
        ]);

        return ProfilingRequestCache::remember(
            'access.'.md5(is_string($signature) ? $signature : ''),
            fn (): bool => $this->computeConfiguredAccess($user, $action),
        );
    }

    private function computeConfiguredAccess(User $user, string $action): bool
    {
        if (! $user->hasActiveAssignment(['admin'])) {
            return false;
        }

        $departments = $this->configured(config("profiling.sensitive_permissions.$action.departments", []));
        $positions = $this->configured(config("profiling.sensitive_permissions.$action.positions", []));

        if ($departments !== [] && $user->hasActiveAssignment($departments)) {
            return true;
        }

        if ($positions === [] || $user->barangay_id === null || $user->resident_id === null) {
            return false;
        }

        return $user->staffAssignments()
            ->where('barangay_id', $user->barangay_id)
            ->where('resident_id', $user->resident_id)
            ->where('is_active', true)
            ->whereIn('position', $positions)
            ->whereHas('user', fn ($query) => $query
                ->where('status', 'active')
                ->where('barangay_id', $user->barangay_id)
                ->where('resident_id', $user->resident_id))
            ->whereHas('barangay', fn ($query) => $query->where('is_active', true))
            /** @param Builder<Resident> $query */
            ->whereHas('resident', function (Builder $query) use ($user): void {
                $query
                    ->where('barangay_id', $user->barangay_id)
                    ->where('status', 'active')
                    /** @param Builder<ResidentAccount> $account */
                    ->whereHas('account', function (Builder $account): void {
                        $account->where('is_active', true);
                    });
            })
            ->exists();
    }

    /** @return array<int, string> */
    private function configured(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $value),
            static fn (string $item): bool => $item !== '',
        ));
    }
}
