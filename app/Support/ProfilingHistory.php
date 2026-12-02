<?php

namespace App\Support;

use App\Models\ProfilingChangeHistory;
use App\Models\ProfilingFieldDefinition;
use DateTimeInterface;
use Illuminate\Pagination\LengthAwarePaginator;

final class ProfilingHistory
{
    /**
     * @param  array<string, scalar|null>  $metadata
     */
    public function record(
        int $barangayId,
        ?int $actorId,
        string $ownerType,
        int $ownerId,
        ProfilingFieldDefinition|string $field,
        string $action,
        array $metadata = [],
    ): void {
        $this->persist($barangayId, $actorId, $ownerType, $ownerId, $field, $action, $metadata, false);
    }

    /**
     * @param  array<string, scalar|null>  $metadata
     */
    public function recordOrFail(
        int $barangayId,
        ?int $actorId,
        string $ownerType,
        int $ownerId,
        ProfilingFieldDefinition|string $field,
        string $action,
        array $metadata = [],
    ): void {
        $this->persist($barangayId, $actorId, $ownerType, $ownerId, $field, $action, $metadata, true);
    }

    /**
     * @param  array<string, scalar|null>  $metadata
     */
    public function recordConfigurationChange(
        int $barangayId,
        ?int $actorId,
        ProfilingFieldDefinition $field,
        string $action,
        array $metadata = [],
    ): void {
        $this->persistConfiguration($barangayId, $actorId, $field, $action, $metadata, false);
    }

    /**
     * @param  array<string, scalar|null>  $metadata
     */
    public function recordConfigurationChangeOrFail(
        int $barangayId,
        ?int $actorId,
        ProfilingFieldDefinition $field,
        string $action,
        array $metadata = [],
    ): void {
        $this->persistConfiguration($barangayId, $actorId, $field, $action, $metadata, true);
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function forOwner(int $barangayId, string $ownerType, int $ownerId, ?string $fieldKey, int $perPage = 20): LengthAwarePaginator
    {
        $query = ProfilingChangeHistory::query()
            ->with('actor:id,name')
            ->where('barangay_id', $barangayId)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);

        if ($fieldKey !== null && $fieldKey !== '') {
            $query->where('field_key', $fieldKey);
        }

        return $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(max(1, min(50, $perPage)))
            ->through(fn (ProfilingChangeHistory $history): array => $this->historyItem($history));
    }

    /** @return array<string, mixed> */
    private function historyItem(ProfilingChangeHistory $history): array
    {
        return [
            'id' => $history->id,
            'owner_type' => $history->owner_type,
            'owner_id' => $history->owner_id,
            'field_key' => $history->field_key,
            'action' => $history->action,
            'actor' => $history->actor === null
                ? null
                : ['id' => $history->actor->id, 'name' => $history->actor->name],
            'metadata' => $this->formatMetadata($history->getAttribute('metadata')),
            'occurred_at' => $this->formatOccurredAt($history->getAttribute('occurred_at')),
        ];
    }

    /** @return array<string, mixed> */
    private function formatMetadata(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function formatOccurredAt(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<string, scalar|null>  $metadata
     */
    private function persist(
        int $barangayId,
        ?int $actorId,
        string $ownerType,
        int $ownerId,
        ProfilingFieldDefinition|string $field,
        string $action,
        array $metadata,
        bool $strict,
    ): void {
        $fieldKey = $field instanceof ProfilingFieldDefinition ? $field->field_key : $field;

        ProfilingChangeHistory::query()->create(array_merge([
            'barangay_id' => $barangayId,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'field_key' => $fieldKey,
            'action' => $action,
            'actor_id' => $actorId,
            'metadata' => $this->metadata($metadata),
            'occurred_at' => now(),
        ], $this->ownerColumns($ownerType, $ownerId)));

        if ($strict) {
            AuditLogger::recordOrFail(
                'profiling.'.$action,
                $barangayId,
                $actorId,
                'profiling_value',
                $ownerId,
                [
                    'action' => $action,
                    'entity_reference' => $ownerType.':'.$ownerId.':'.$fieldKey,
                    'new_status' => $metadata['new_state'] ?? null,
                    'previous_status' => $metadata['previous_state'] ?? null,
                ],
            );

            return;
        }

        AuditLogger::record(
            'profiling.'.$action,
            $barangayId,
            $actorId,
            'profiling_value',
            $ownerId,
            [
                'action' => $action,
                'entity_reference' => $ownerType.':'.$ownerId.':'.$fieldKey,
                'new_status' => $metadata['new_state'] ?? null,
                'previous_status' => $metadata['previous_state'] ?? null,
            ],
        );
    }

    /**
     * @param  array<string, scalar|null>  $metadata
     */
    private function persistConfiguration(
        int $barangayId,
        ?int $actorId,
        ProfilingFieldDefinition $field,
        string $action,
        array $metadata,
        bool $strict,
    ): void {
        ProfilingChangeHistory::query()->create(array_merge([
            'barangay_id' => $barangayId,
            'owner_type' => 'definition',
            'owner_id' => $field->id,
            'field_key' => $field->field_key,
            'action' => $action,
            'actor_id' => $actorId,
            'metadata' => $this->metadata($metadata),
            'occurred_at' => now(),
        ], $this->ownerColumns('definition', $field->id)));

        $context = [
            'action' => $action,
            'entity_reference' => $field->field_key,
            'new_status' => $metadata['new_state'] ?? null,
            'previous_status' => $metadata['previous_state'] ?? null,
            'reason_code' => $metadata['reason_code'] ?? null,
        ];

        if ($strict) {
            AuditLogger::recordOrFail(
                'profiling.'.$action,
                $barangayId,
                $actorId,
                'profiling_definition',
                $field->id,
                $context,
            );

            return;
        }

        AuditLogger::record(
            'profiling.'.$action,
            $barangayId,
            $actorId,
            'profiling_definition',
            $field->id,
            $context,
        );
    }

    /** @return array<string, int|null> */
    private function ownerColumns(string $ownerType, int $ownerId): array
    {
        return [
            'resident_id' => $ownerType === 'resident' ? $ownerId : null,
            'family_id' => $ownerType === 'family' ? $ownerId : null,
            'household_id' => $ownerType === 'household' ? $ownerId : null,
        ];
    }

    /**
     * Only state metadata is stored; value payloads are never retained here.
     *
     * @param  array<string, scalar|null>  $metadata
     * @return array<string, scalar|null>
     */
    private function metadata(array $metadata): array
    {
        return array_filter(
            [
                'previous_state' => $metadata['previous_state'] ?? null,
                'new_state' => $metadata['new_state'] ?? null,
                'reason_code' => $metadata['reason_code'] ?? null,
            ],
            static fn (mixed $value): bool => $value !== null,
        );
    }
}
