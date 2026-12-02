<?php

namespace App\Observers;

use App\Jobs\SendResidentUpdateEmail;
use App\Models\AnnouncementAttendance;
use App\Models\CertificateRequest;
use App\Models\ResidentInboxNotification;

class ResidentUpdateObserver
{
    private const CERTIFICATE_STATUSES = [
        'For Payment',
        'Processing',
        'Cancelled',
        'Rejected',
        'Released',
        'Ready for Claim',
    ];

    public function saved(CertificateRequest|AnnouncementAttendance $record): void
    {
        if ($record instanceof CertificateRequest) {
            if (! $record->wasRecentlyCreated && ! $record->wasChanged('status')) {
                return;
            }
            if (! $record->wasRecentlyCreated && in_array($record->status, self::CERTIFICATE_STATUSES, true)) {
                self::notifyCertificateRequest($record, 'status:'.$record->status);
            }

            return;
        }

        if (! $record->wasRecentlyCreated && ! $record->wasChanged('status')) {
            return;
        }

        if (! in_array($record->status, ['present', 'claimed'], true)) {
            return;
        }
        $record->loadMissing('announcement');
        $title = $record->status === 'present' ? 'Attendance confirmed' : 'Aid claim confirmed';
        $program = $record->announcement?->title ?? 'your program';
        $message = $record->status === 'present'
            ? "Your attendance at {$program} has been recorded by barangay staff."
            : "Your aid claim for {$program} has been recorded by barangay staff.";
        $url = '/resident/programs';

        $notification = ResidentInboxNotification::firstOrCreate(
            ['event_key' => $record->getTable().':'.$record->id.':'.$record->status],
            [
                'resident_id' => $record->resident_id,
                'barangay_id' => $record->barangay_id,
                'title' => $title,
                'message' => $message,
                'url' => $url,
            ],
        );

        if ($notification->wasRecentlyCreated) {
            SendResidentUpdateEmail::dispatch($notification->id)->afterCommit();
        }
    }

    public static function notifyCertificateRequest(CertificateRequest $record, string $action): void
    {
        if ($record->resident_id === null || $record->barangay_id === null) {
            return;
        }

        $status = str_starts_with($action, 'status:') ? substr($action, 7) : $record->status;
        $key = $status !== '' && in_array($status, self::CERTIFICATE_STATUSES, true)
            ? 'status:'.$status
            : $action;

        [$title, $message] = self::notificationCopy($action, $status);

        $notification = ResidentInboxNotification::updateOrCreate(
            [
                'event_key' => 'certificate_request:'.$record->barangay_id.':'.$record->resident_id.':'.$record->id.':'.$key,
            ],
            [
                'resident_id' => $record->resident_id,
                'barangay_id' => $record->barangay_id,
                'title' => $title,
                'message' => $message,
                'url' => '/resident/certificates',
            ],
        );

        if ($notification->wasRecentlyCreated) {
            SendResidentUpdateEmail::dispatch($notification->id)->afterCommit();
        }
    }

    private static function notificationCopy(string $action, string $status): array
    {
        if (! str_starts_with($action, 'status:')) {
            return match ($action) {
                'fee_assessed' => [
                    'Certificate fee assessed',
                    'Your certificate fee has been assessed. Open the resident tracker to view the amount.',
                ],
                'fee_waived' => [
                    'Certificate fee waived',
                    'Your certificate fee has been waived. No payment is required.',
                ],
                'sent_for_payment' => [
                    'Certificate ready for payment',
                    'Your certificate is ready for payment. Please proceed to the barangay office.',
                ],
                'payment_confirmed' => [
                    'Certificate payment confirmed',
                    'Your payment was confirmed. Your certificate is now being processed.',
                ],
                'resident_cancelled' => [
                    'Certificate request cancelled',
                    'Your certificate request was cancelled as requested.',
                ],
                default => [
                    'Certificate request updated',
                    'Your certificate request status was updated.',
                ],
            };
        }

        return match ($status) {
            'For Payment' => [
                'Certificate ready for payment',
                'Your certificate is ready for payment. Please proceed to the barangay office.',
            ],
            'Processing' => [
                'Certificate being processed',
                'Your certificate request is now being processed.',
            ],
            'Cancelled' => [
                'Certificate request cancelled',
                'Your certificate request was cancelled.',
            ],
            'Rejected' => [
                'Certificate request update',
                'Your certificate request was not approved. Please check the resident tracker.',
            ],
            'Released' => [
                'Certificate released',
                'Your certificate has been released.',
            ],
            'Ready for Claim' => [
                'Certificate ready for pickup',
                'Your certificate request is ready for claim. Please visit the barangay office during office hours and bring your valid ID.',
            ],
            default => [
                'Certificate request updated',
                'Your certificate request status was updated.',
            ],
        };
    }
}
