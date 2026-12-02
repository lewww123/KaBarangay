<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CertificateRequest;
use App\Support\CertificateRequestDetails;
use App\Support\CertificateRequestWorkflow;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Aggregate certificate-request monitoring for administrators.
 *
 * Administrators may search, filter, page, and view aggregate counts. They
 * cannot process individual requests or change a request status; that belongs
 * to the Clerk portal and is enforced by the absence of an admin status route.
 */
class CertificateRequestController extends Controller
{
    public function index(Request $request)
    {
        $barangayId = $request->user()->barangay_id;

        $search = trim((string) $request->query('search', ''));
        $requestedStatus = trim((string) $request->query('status', ''));

        // Treat a missing, empty, "ALL", or otherwise unknown status as no
        // filter so arbitrary input can never reach the query builder.
        $statusFilter = in_array($requestedStatus, CertificateRequestWorkflow::statuses(), true)
            ? $requestedStatus
            : null;

        // Every token must match at least one searchable field (AND across
        // tokens). LIKE wildcards are stripped so wildcard-only input cannot
        // silently match every request.
        $tokens = collect(preg_split('/\s+/', $search) ?: [])
            ->map(fn (string $token) => str_replace(['%', '_'], '', $token))
            ->filter(fn (string $token) => $token !== '')
            ->values();

        // Barangay scoping is applied first; the search predicate is wrapped in
        // its own grouped clause so its OR conditions can never escape the
        // administrator's barangay restriction.
        $query = CertificateRequest::query()
            ->where('barangay_id', $barangayId);

        if ($search !== '') {
            if ($tokens->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                foreach ($tokens as $token) {
                    $term = '%'.$token.'%';

                    $query->where(function ($group) use ($term) {
                        $group->where('reference', 'like', $term)
                            ->orWhere('purpose', 'like', $term)
                            ->orWhereHas('certificate', function ($certificate) use ($term) {
                                $certificate->where('name', 'like', $term);
                            })
                            ->orWhereHas('resident', function ($resident) use ($term) {
                                $resident->where('first_name', 'like', $term)
                                    ->orWhere('middle_name', 'like', $term)
                                    ->orWhere('last_name', 'like', $term)
                                    ->orWhere('suffix', 'like', $term)
                                    ->orWhere('resident_number', 'like', $term);
                            });
                    });
                }
            }
        }

        if ($statusFilter !== null) {
            $query->where('status', $statusFilter);
        }

        $requests = fn () => $query
            ->with([
                'resident:id,first_name,middle_name,last_name,suffix,resident_number',
                'certificate:id,name,code,form_schema',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (CertificateRequest $certificateRequest) {
                $payload = CertificateRequestDetails::decode(
                    $certificateRequest->additional_details,
                );
                $type = $payload['type']
                    ?? CertificateRequestDetails::typeForCertificate(
                        $certificateRequest->certificate,
                    );

                $historyRows = \App\Models\CertificateRequestStatusHistory::query()
                    ->with('actor:id,name')
                    ->where('certificate_request_id', $certificateRequest->id)
                    ->where('barangay_id', $certificateRequest->barangay_id)
                    ->orderBy('changed_at')->orderBy('id')
                    ->get();

                if ($historyRows->isEmpty()) {
                    $historyRows = collect([(object) [
                        'previous_status' => null,
                        'new_status' => $certificateRequest->status,
                        'action' => 'created',
                        'changed_at' => $certificateRequest->submitted_at ?? $certificateRequest->created_at ?? now(),
                        'actor' => null,
                        'actor_role' => null,
                        'source' => 'system',
                        'remarks' => null,
                    ]]);
                }

                return [
                    'id' => $certificateRequest->id,
                    'reference' => $certificateRequest->reference,
                    'certificate' => $certificateRequest->certificate?->name ?? 'Certificate',
                    'certificate_type' => $type,
                    'resident' => [
                        'name' => $certificateRequest->resident?->full_name ?? 'Unknown resident',
                        'resident_number' => $certificateRequest->resident?->resident_number,
                    ],
                    'purpose' => $certificateRequest->purpose,
                    'fee' => (float) $certificateRequest->fee,
                    'business_name' => $certificateRequest->business_name,
                    'business_address' => $certificateRequest->business_address,
                    'additional_details' => $payload['notes'],
                    'details' => CertificateRequestDetails::displayRows(
                        $type,
                        $payload['fields'],
                        $certificateRequest->certificate
                            ? CertificateRequestDetails::fieldsForCertificate($certificateRequest->certificate)
                            : null,
                    ),
                    'public_meta' => CertificateRequestDetails::publicMeta($certificateRequest->additional_details),
                    'status' => $certificateRequest->status,
                    'submitted_at' => $certificateRequest->submitted_at?->format('F j, Y') ?? '',
                    'status_history' => $historyRows->map(fn ($h) => [
                        'previous_status' => $h->previous_status,
                        'new_status' => $h->new_status,
                        'action' => $h->action,
                        'changed_at' => $h->changed_at?->format('F j, Y g:i A'),
                        'changed_at_iso' => $h->changed_at?->toIso8601String(),
                    ])->values()->all(),
                ];
            });

        // One grouped query replaces the previous seven per-status counts.
        // Statuses with no rows simply fall back to zero below, and the sum of
        // the groups is exactly the barangay's total request count.
        $loadStats = function () use ($barangayId): array {
            $statusCounts = CertificateRequest::query()
                ->where('barangay_id', $barangayId)
                ->selectRaw('status, count(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status');

            $byStatus = collect(CertificateRequestWorkflow::statuses())
                ->mapWithKeys(fn (string $status) => [
                    $status => (int) $statusCounts->get($status, 0),
                ])
                ->all();

            return ['total' => (int) $statusCounts->sum(), 'byStatus' => $byStatus];
        };

        return Inertia::render('Admin/Certificates', [
            'requests' => $this->deferProp($requests),
            'stats' => $this->deferProp($loadStats),
            'statuses' => CertificateRequestWorkflow::statuses(),
            'filters' => [
                'search' => $search,
                'status' => $statusFilter ?? '',
            ],
        ]);
    }
}
