<?php

namespace App\Support;

use App\Models\CertificateRequest;
use App\Models\CertificateRequestStatusHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single source of truth for certificate-request status transitions.
 *
 * Clerks own individual request processing. Administrators retain aggregate
 * monitoring only, so this workflow is never exposed through an admin route.
 */
final class CertificateRequestWorkflow
{
    /**
     * Canonical certificate request statuses. All certificate workflows, reports,
     * and portals must use only these 7 statuses.
     */
    private const STATUSES = [
        'Pending',
        'Processing',
        'For Payment',
        'Ready for Claim',
        'Released',
        'Rejected',
        'Cancelled',
    ];

    /**
     * No Derogatory uses the same 7 official statuses. Confidential Lupon/record
     * verification is enforced by controller guards, not by extra persisted statuses.
     *
     * @var array<string, array<int, string>>
     */
    private const NO_DEROGATORY_TRANSITIONS = [
        'Pending' => ['Processing', 'For Payment', 'Rejected', 'Cancelled'],
        'Processing' => ['For Payment', 'Ready for Claim', 'Rejected'],
        'For Payment' => ['Processing', 'Rejected'],
        'Ready for Claim' => ['Released', 'Rejected'],
        'Released' => [],
        'Rejected' => [],
        'Cancelled' => [],
    ];

    /**
     * Allowed status transitions for standard certificate requests.
     * Paid: Pending -> Processing -> For Payment -> Ready for Claim -> Released.
     * Free/waived: For Payment is bypassed.
     *
     * @var array<string, array<int, string>>
     */
    private const TRANSITIONS = [
        'Pending' => ['Processing', 'For Payment', 'Ready for Claim', 'Rejected', 'Cancelled'],
        'Processing' => ['For Payment', 'Ready for Claim', 'Rejected'],
        'For Payment' => ['Processing', 'Ready for Claim', 'Rejected'],
        'Ready for Claim' => ['Released', 'Rejected'],
        'Released' => [],
        'Rejected' => [],
        'Cancelled' => [],
    ];

    /**
     * Statuses that end the workflow and can never be left.
     */
    private const TERMINAL_STATUSES = [
        'Released',
        'Rejected',
        'Cancelled',
    ];

    /**
     * Statuses that map directly to a dedicated timestamp column.
     */
    private const STATUS_TIMESTAMPS = [
        'Processing' => 'processing_at',
        'Ready for Claim' => 'ready_for_claim_at',
        'Released' => 'released_at',
        'Rejected' => 'rejected_at',
        'Cancelled' => 'cancelled_at',
    ];

    /**
     * @return array<int, string>
     */
    public static function statuses(?string $certificateType = null): array
    {
        return self::STATUSES;
    }

    public static function effectiveFeeAssessmentState(CertificateRequest $certificateRequest): ?string
    {
        $state = $certificateRequest->fee_assessment_state;
        if ($state === 'paid' || $state === 'free') {
            return $state;
        }

        $fee = $certificateRequest->fee === null ? null : round((float) $certificateRequest->fee, 2);
        $hasPayment = $certificateRequest->collection_id !== null
            || $certificateRequest->or_number !== null
            || $certificateRequest->amount_paid !== null
            || $certificateRequest->payment_confirmed_at !== null;

        if ($hasPayment || in_array($certificateRequest->status, ['For Payment', 'Ready for Claim', 'Released'], true)) {
            return $fee !== null && $fee <= 0 ? 'free' : 'paid';
        }

        return null;
    }

    public static function isNoDerogatory(?string $certificateType): bool
    {
        $type = mb_strtolower(trim((string) $certificateType));

        return $type !== '' && str_contains($type, 'no derogatory');
    }

    /**
     * The current status plus every status it may move to. Re-applying the
     * current status remains available for note-only updates.
     *
     * @return array<int, string>
     */
    public static function allowedStatuses(string $currentStatus, ?string $certificateType = null): array
    {
        $transitions = self::isNoDerogatory($certificateType) ? self::NO_DEROGATORY_TRANSITIONS : self::TRANSITIONS;

        return array_values(array_unique([
            $currentStatus,
            ...($transitions[$currentStatus] ?? []),
        ]));
    }

    /**
     * Statuses available through the generic status dropdown.
     *
     * Protected statuses (For Payment, Ready for Claim, Released) require dedicated
     * workflow actions (issuance, clerk payment confirmation, clerk physical release)
     * and are excluded from the generic dropdown unless they match the current status
     * (which allows re-applying the status for note updates).
     *
     * @return array<int, string>
     */
    public static function genericStatuses(string $currentStatus, ?string $certificateType = null): array
    {
        $protected = ['For Payment', 'Ready for Claim', 'Released', 'Cancelled'];

        return array_values(array_filter(
            self::allowedStatuses($currentStatus, $certificateType),
            static fn (string $status) => $status !== 'Cancelled'
                && ($status === $currentStatus || ! in_array($status, $protected, true)),
        ));
    }

    /**
     * Validate and persist a status update.
     *
     * @param  array{actor_id?:int|null,actor_role?:string|null,action?:string,source?:string|null,remarks?:string|null,resident_message?:string|null,changed_at?:Carbon|\DateTimeInterface|string|null,force_history?:bool}  $context
     *
     * @throws ValidationException when the transition is not allowed.
     */
    public static function apply(
        CertificateRequest $certificateRequest,
        string $status,
        ?string $adminNote,
        array $context = [],
    ): bool {
        return (bool) DB::transaction(function () use ($certificateRequest, $status, $adminNote, $context): bool {
            $locked = CertificateRequest::query()
                ->whereKey($certificateRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            self::recordInitial($locked, [
                'actor_id' => null,
                'actor_role' => null,
                'action' => 'created',
                'source' => 'system',
                'changed_at' => $locked->submitted_at ?? $locked->created_at ?? now(),
            ], false);

            $currentStatus = $locked->status;
            $certType = $certificateRequest->certificate?->name ?? $locked->certificate?->name;
            $transitions = self::isNoDerogatory($certType) ? self::NO_DEROGATORY_TRANSITIONS : self::TRANSITIONS;

            if ($status !== $currentStatus) {
                if (in_array($currentStatus, self::TERMINAL_STATUSES, true)) {
                    throw ValidationException::withMessages([
                        'status' => "A {$currentStatus} request is final and cannot change status.",
                    ]);
                }

                if (! in_array($status, $transitions[$currentStatus] ?? [], true)) {
                    throw ValidationException::withMessages([
                        'status' => "A request cannot move from \"{$currentStatus}\" to \"{$status}\".",
                    ]);
                }
            }

            $attributes = [
                'status' => $status,
                'admin_note' => $adminNote,
            ];

            if ($status !== 'Pending' && $locked->reviewed_at === null) {
                $attributes['reviewed_at'] = now();
            }

            $timestampColumn = self::STATUS_TIMESTAMPS[$status] ?? null;

            if ($timestampColumn !== null && $locked->{$timestampColumn} === null) {
                $attributes[$timestampColumn] = now();
            }

            $locked->update($attributes);
            $changed = $locked->wasChanged('status');

            if ($changed) {
                self::recordHistory($locked, $currentStatus, $status, $context, true);
            }

            $certificateRequest->setRawAttributes($locked->getAttributes(), true);
            $certificateRequest->exists = $locked->exists;
            $certificateRequest->syncOriginal();

            return $changed;
        });
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function recordInitial(CertificateRequest $certificateRequest, array $context = [], bool $lock = true): void
    {
        $callback = function () use ($certificateRequest, $context, $lock): void {
            $locked = $lock
                ? CertificateRequest::query()->whereKey($certificateRequest->getKey())->lockForUpdate()->firstOrFail()
                : $certificateRequest;

            $exists = CertificateRequestStatusHistory::query()
                ->where('certificate_request_id', $locked->id)
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                return;
            }

            self::recordHistory($locked, null, $locked->status, $context + [
                'action' => $context['action'] ?? 'created',
                'source' => $context['source'] ?? 'system',
                'resident_message' => $context['resident_message'] ?? self::residentMessage($locked->status, 'created'),
                'changed_at' => $context['changed_at'] ?? $locked->submitted_at ?? $locked->created_at ?? now(),
            ], true);

            if ($lock) {
                $certificateRequest->setRawAttributes($locked->getAttributes(), true);
                $certificateRequest->exists = $locked->exists;
                $certificateRequest->syncOriginal();
            }
        };

        if ($lock) {
            DB::transaction($callback);

            return;
        }

        $callback();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function recordHistory(
        CertificateRequest $certificateRequest,
        ?string $previousStatus,
        string $newStatus,
        array $context,
        bool $statusChanged,
    ): void {
        $action = (string) ($context['action'] ?? ($statusChanged ? 'status_changed' : 'note_updated'));
        $changedAt = $context['changed_at'] ?? now();

        $last = CertificateRequestStatusHistory::query()
            ->where('certificate_request_id', $certificateRequest->id)
            ->latest('changed_at')
            ->latest('id')
            ->first();

        $remarks = $context['remarks'] ?? null;
        $idempotencyKey = $context['idempotency_key'] ?? null;
        if ($idempotencyKey !== null && $last
            && $last->previous_status === $previousStatus
            && $last->new_status === $newStatus
            && $last->action === $action
            && $last->remarks === $remarks) {
            return;
        }

        // Do not suppress legitimate repeated transitions. Only explicit retry/idempotency
        // callers may dedupe an identical latest row. Normal status transitions are append-only.

        $actor = Auth::user();

        CertificateRequestStatusHistory::create([
            'certificate_request_id' => $certificateRequest->id,
            'barangay_id' => $certificateRequest->barangay_id,
            'actor_id' => array_key_exists('actor_id', $context) ? $context['actor_id'] : $actor?->id,
            'actor_role' => $context['actor_role'] ?? $actor?->role?->name ?? null,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'action' => $action,
            'source' => $context['source'] ?? self::defaultSource($action),
            'remarks' => $remarks,
            'resident_message' => $context['resident_message'] ?? self::residentMessage($newStatus, $action),
            'changed_at' => $changedAt,
        ]);
    }

    public static function residentMessage(string $status, string $action = 'status_changed'): string
    {
        return match ($action) {
            'created' => 'Your certificate request was submitted.',
            'fee_assessed' => 'Your certificate fee has been assessed.',
            'fee_changed' => 'Your certificate fee has been reassessed.',
            'fee_waived' => 'Your certificate fee has been waived.',
            'sent_for_payment' => 'Your certificate is ready for payment.',
            'payment_confirmed' => 'Payment was confirmed. Your certificate is being processed.',
            'resident_cancelled' => 'Your certificate request was cancelled.',
            'released' => 'Your certificate has been released.',
            default => match ($status) {
                'Pending' => 'Your certificate request is pending review.',
                'For Payment' => 'Your certificate is ready for payment.',
                'Processing' => 'Your certificate request is being processed.',
                'Ready for Claim' => 'Your certificate is ready for claim.',
                'Released' => 'Your certificate has been released.',
                'Rejected' => 'Your certificate request was rejected.',
                'Cancelled' => 'Your certificate request was cancelled.',
                default => 'Your certificate request status was updated.',
            },
        };
    }

    private static function defaultSource(string $action): string
    {
        return match ($action) {
            'created' => 'resident',
            'payment_confirmed', 'released', 'fee_assessed', 'fee_changed', 'fee_waived', 'sent_for_payment', 'status_changed' => 'staff',
            'resident_cancelled' => 'resident',
            default => 'system',
        };
    }
}
