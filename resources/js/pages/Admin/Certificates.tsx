import { Deferred, Head, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import AdminPageSkeleton from '@/components/AdminPageSkeleton';
import { StatusHistoryTimeline } from '@/components/StatusHistoryTimeline';
import AdminLayout from '@/layouts/AdminLayout';

interface CertificateRequestDetailRow {
    label: string;
    value: string;
}

interface StatusHistoryItem {
    previous_status: string | null;
    new_status: string;
    action: string;
    changed_at: string | null;
    changed_at_iso?: string | null;
    actor_name?: string | null;
    actor_role?: string | null;
    source?: string | null;
    remarks?: string | null;
}

interface CertificateRequestRow {
    id: number;
    reference: string;
    certificate: string;
    certificate_type?: string | null;
    resident: {
        name: string;
        resident_number?: string | null;
    };
    purpose: string;
    fee: number;
    business_name?: string | null;
    business_address?: string | null;
    additional_details?: string | null;
    details?: CertificateRequestDetailRow[];
    status: string;
    admin_note?: string | null;
    submitted_at: string;
    status_history?: StatusHistoryItem[];
}

interface Props {
    requests?: Paginator<CertificateRequestRow>;
    stats?: {
        total: number;
        byStatus: Record<string, number>;
    };
    statuses?: string[];
    filters?: {
        search?: string;
        status?: string;
    };
}

type Paginator<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
};

const emptyPaginator = <T,>(): Paginator<T> => ({
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
    from: null,
    to: null,
    prev_page_url: null,
    next_page_url: null,
});

const CERTIFICATE_PARTIAL_PROPS = ['requests', 'stats', 'filters'];

const statusStyles: Record<string, string> = {
    Pending: 'bg-[#fff4d8] text-[#8a6700]',
    // 7 official statuses only. Legacy statuses render via fallback.
    'For Payment': 'bg-[#f3ecff] text-[#6f42a5]',
    Processing: 'bg-[#eef3fb] text-[#416b9c]',
    'Ready for Claim': 'bg-canvas text-brand',
    Released: 'bg-secondary text-ink-muted',
    Rejected: 'bg-[#fdecec] text-[#a33a3a]',
};

function formatPeso(value: number): string {
    return `₱${value.toFixed(2)}`;
}

export default function AdminCertificates(props: Props) {
    return (
        <Deferred
            data={['requests', 'stats']}
            fallback={
                <AdminLayout active="certificates">
                    <AdminPageSkeleton metrics={4} />
                </AdminLayout>
            }
        >
            <CertificatesContent {...props} />
        </Deferred>
    );
}

function CertificatesContent({
    requests,
    stats,
    statuses = [],
    filters,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;

    const paginator: Paginator<CertificateRequestRow> =
        requests ?? emptyPaginator<CertificateRequestRow>();

    // Defensive: only ever render the paginator's data array.
    const rows = Array.isArray(paginator.data) ? paginator.data : [];

    const [filterStatus, setFilterStatus] = useState(filters?.status ?? '');
    const [searchQuery, setSearchQuery] = useState(filters?.search ?? '');

    const lastQueried = useRef((filters?.search ?? '').trim());
    const [selectedRequest, setSelectedRequest] = useState<CertificateRequestRow | null>(null);

    const hasFilters = searchQuery.trim() !== '' || filterStatus !== '';

    /*
     * Server-driven list reload. Only the paginated list, the global
     * statistics, and the echoed filters are requested, so an open modal and
     * the scroll position survive a search, filter, or page change. The status
     * parameter is dropped from the URL entirely when All is selected.
     */
    const reloadRequests = (
        params: { search?: string; status?: string; page?: number } = {},
    ) => {
        const searchValue = (params.search ?? searchQuery).trim();
        const statusValue = params.status ?? filterStatus;

        router.get(
            '/admin/certificates',
            {
                search: searchValue || undefined,
                status: statusValue || undefined,
                page: params.page ?? 1,
            },
            {
                only: CERTIFICATE_PARTIAL_PROPS,
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    };

    // Pagination reuses the server-generated links, which already carry the
    // active search and status filters.
    const navigateRequests = (url: string) => {
        router.get(
            url,
            {},
            {
                only: CERTIFICATE_PARTIAL_PROPS,
                preserveState: true,
                preserveScroll: true,
            },
        );
    };

    useEffect(() => {
        const trimmed = searchQuery.trim();

        if (trimmed === lastQueried.current) {
            return;
        }

        const timer = window.setTimeout(() => {
            lastQueried.current = trimmed;

            reloadRequests({ search: trimmed, page: 1 });
        }, 300);

        return () => window.clearTimeout(timer);
    }, [searchQuery]);

    const changeStatus = (value: string) => {
        setFilterStatus(value);
        reloadRequests({ status: value, page: 1 });
    };

    const clearFilters = () => {
        setSearchQuery('');
        setFilterStatus('');
        lastQueried.current = '';

        reloadRequests({ search: '', status: '', page: 1 });
    };

    return (
        <AdminLayout active="certificates">
            <Head title="Certificate Requests" />

            {flash?.success && (
                <div className="mb-4 rounded-lg border border-brand-muted bg-brand-soft px-4 py-3 text-sm font-medium text-brand-deep">
                    {flash.success}
                </div>
            )}

            <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 className="text-2xl font-semibold text-ink-strong">
                        Certificate Requests
                    </h1>
                    <p className="mt-1 text-sm text-ink-muted">
                        Monitor aggregate certificate request activity submitted
                        by residents.
                    </p>
                </div>
            </div>

            <div className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <StatCard label="Total" value={stats?.total ?? 0} highlight />
                <StatCard
                    label="Pending"
                    value={stats?.byStatus?.Pending ?? 0}
                />
                <StatCard
                    label="Processing"
                    value={stats?.byStatus?.Processing ?? 0}
                />
                <StatCard
                    label="Ready for Claim"
                    value={stats?.byStatus?.['Ready for Claim'] ?? 0}
                />
            </div>

            <div className="mb-4 flex flex-col gap-3 rounded-lg border border-line-soft bg-white p-3.5 shadow-card sm:flex-row sm:items-center sm:justify-between">
                <input
                    type="search"
                    aria-label="Search certificate requests"
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder="Search by reference, resident, resident no., certificate, or purpose..."
                    className="w-full rounded-lg border border-line px-3 py-1.5 text-xs outline-none focus:border-brand sm:w-96"
                />

                <div className="flex items-center gap-2">
                    <label className="text-xs font-medium text-ink-muted">
                        Status:
                    </label>
                    <select
                        aria-label="Filter by status"
                        value={filterStatus}
                        onChange={(e) => changeStatus(e.target.value)}
                        className="rounded-lg border border-line px-3 py-1.5 text-xs outline-none focus:border-brand"
                    >
                        <option value="">All Statuses</option>
                        {statuses.map((status) => (
                            <option key={status} value={status}>
                                {status}
                            </option>
                        ))}
                    </select>

                    {hasFilters && (
                        <button
                            type="button"
                            onClick={clearFilters}
                            className="rounded-lg border border-line px-3 py-1.5 text-xs font-medium text-ink-muted hover:bg-canvas"
                        >
                            Clear
                        </button>
                    )}
                </div>
            </div>

            <div className="mb-3 text-xs text-ink-muted">
                {paginator.total === 0
                    ? hasFilters
                        ? 'No requests match the current filters.'
                        : 'No certificate requests found.'
                    : `Showing ${paginator.from ?? 0}–${paginator.to ?? 0} of ${paginator.total} ${
                          hasFilters ? 'matching requests' : 'requests'
                      }`}
            </div>

            <div className="overflow-hidden rounded-lg border border-line-soft bg-white shadow-card">
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm text-ink-muted">
                        <thead className="border-b border-line-soft bg-canvas text-xs font-semibold text-ink-muted uppercase">
                            <tr>
                                <th className="px-5 py-3">Reference</th>
                                <th className="px-5 py-3">Resident</th>
                                <th className="px-5 py-3">Certificate</th>
                                <th className="px-5 py-3">Fee</th>
                                <th className="px-5 py-3">Status</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {rows.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="p-8 text-center text-sm text-ink-muted"
                                    >
                                        {hasFilters
                                            ? 'No requests match the current filters.'
                                            : 'No certificate requests found.'}
                                    </td>
                                </tr>
                            ) : (
                                rows.map((request) => (
                                    <tr
                                        key={request.id}
                                        className="cursor-pointer hover:bg-canvas/80"
                                        onClick={() => setSelectedRequest(request)}
                                    >
                                        <td className="px-5 py-3.5 font-mono text-xs font-semibold text-ink-strong">
                                            {request.reference}
                                        </td>
                                        <td className="px-5 py-3.5">
                                            <p className="font-semibold text-ink-strong">
                                                {request.resident.name}
                                            </p>
                                            {request.resident
                                                .resident_number && (
                                                <p className="text-xs text-ink-faint">
                                                    {
                                                        request.resident
                                                            .resident_number
                                                    }
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-5 py-3.5">
                                            <p className="text-ink-strong">
                                                {request.certificate}
                                            </p>
                                            <p className="text-xs text-ink-faint">
                                                {request.purpose}
                                            </p>
                                        </td>
                                        <td className="px-5 py-3.5 text-xs text-ink-muted">
                                            {formatPeso(request.fee)}
                                        </td>
                                        <td className="px-5 py-3.5">
                                            <span
                                                className={`rounded-full px-2.5 py-1 text-xs font-semibold ${statusStyles[request.status] ?? 'bg-secondary text-ink-muted'}`}
                                            >
                                                {request.status}
                                            </span>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination
                    paginator={paginator}
                    onNavigate={navigateRequests}
                />
            </div>

            {selectedRequest && (
                <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-4 sm:items-center">
                    <div className="max-h-[92vh] w-full max-w-4xl overflow-hidden rounded-2xl bg-white shadow-xl">
                        <div className="flex items-center justify-between border-b border-line-soft px-5 py-4">
                            <div>
                                <h2 className="text-lg font-semibold text-ink-strong">Certificate Request</h2>
                                <p className="text-sm text-ink-muted">{selectedRequest.reference} · {selectedRequest.resident.name}</p>
                            </div>
                            <button type="button" onClick={() => setSelectedRequest(null)} className="rounded-lg border border-line px-3 py-1.5 text-xs font-medium text-ink-muted hover:bg-canvas">Close</button>
                        </div>
                        <div className="space-y-4 overflow-y-auto p-5">
                            <div className="grid gap-3 sm:grid-cols-2 text-sm">
                                <div><p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Certificate</p><p className="font-medium text-ink-strong">{selectedRequest.certificate}</p></div>
                                <div><p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Status</p><span className={`inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ${statusStyles[selectedRequest.status] ?? 'bg-secondary text-ink-muted'}`}>{selectedRequest.status}</span></div>
                                <div><p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Purpose</p><p className="text-ink-strong">{selectedRequest.purpose || '—'}</p></div>
                                <div><p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Fee</p><p className="text-ink-strong">{formatPeso(selectedRequest.fee)}</p></div>
                            </div>
                            {selectedRequest.certificate === 'Certificate of No Derogatory Record' && <p className="mb-2 text-[11px] text-amber-800">Confidential verification details are restricted to authorized Clerk review. Admin monitoring shows status history only.</p>}
                            <StatusHistoryTimeline history={selectedRequest.status_history} internal />
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}

function Pagination<T>({
    paginator,
    onNavigate,
}: {
    paginator: Paginator<T>;
    onNavigate: (url: string) => void;
}) {
    if (paginator.last_page <= 1) {
        return null;
    }

    return (
        <div className="flex items-center justify-between border-t border-line-soft px-5 py-3">
            <span className="text-xs text-ink-muted">
                Page {paginator.current_page} of {paginator.last_page}
            </span>

            <div className="flex items-center gap-2">
                <button
                    type="button"
                    disabled={!paginator.prev_page_url}
                    onClick={() =>
                        paginator.prev_page_url &&
                        onNavigate(paginator.prev_page_url)
                    }
                    className="rounded-lg border border-line px-3 py-1.5 text-xs font-medium text-ink-muted hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-50"
                >
                    Previous
                </button>

                <button
                    type="button"
                    disabled={!paginator.next_page_url}
                    onClick={() =>
                        paginator.next_page_url &&
                        onNavigate(paginator.next_page_url)
                    }
                    className="rounded-lg border border-line px-3 py-1.5 text-xs font-medium text-ink-muted hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-50"
                >
                    Next
                </button>
            </div>
        </div>
    );
}

function StatCard({
    label,
    value,
    highlight = false,
}: {
    label: string;
    value: number;
    highlight?: boolean;
}) {
    return (
        <div
            className={`rounded-lg border p-4 shadow-card ${highlight ? 'border-brand bg-brand text-white' : 'border-line-soft bg-white'}`}
        >
            <p
                className={`text-[11px] font-medium tracking-wide uppercase ${highlight ? 'text-white/80' : 'text-ink-faint'}`}
            >
                {label}
            </p>
            <p
                className={`mt-2 text-2xl font-semibold ${highlight ? 'text-white' : 'text-ink-strong'}`}
            >
                {value}
            </p>
        </div>
    );
}
