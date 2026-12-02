import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import AdminLayout from '@/layouts/AdminLayout';
import ClerkLayout from '@/layouts/ClerkLayout';

type Row = {
    key: string;
    resident_id: number;
    resident_name: string;
    resident_number?: string | null;
    purok?: string | null;
    record_source: string;
    official_reference_number: string;
    resident_role: string;
    record_date?: string | null;
    case_disposition: string;
    verification_status: string;
    entry_type: string;
    source_type: string;
    source_id: number;
};
type ResidentMatch = {
    id: number;
    resident_number?: string | null;
    full_name: string;
    purok?: string | null;
    address?: string | null;
};
type Paginator = {
    data: Row[];
    links: { url: string | null; label: string; active: boolean }[];
    total: number;
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
};
type Props = {
    filters: Record<string, string>;
    records: Paginator;
    counts: {
        residents_with_records: number;
        lupon_records: number;
        manual_records: number;
        for_verification: number;
        verified_derogatory: number;
        total_records: number;
    };
    puroks: { id: number; name: string }[];
    can: {
        encode: boolean;
        correct: boolean;
        review: boolean;
        approve: boolean;
    };
    policy: {
        enabled: boolean;
        final_approval_enabled: boolean;
        certificate_enabled: boolean;
    };
    portal?: 'clerk' | 'admin';
    basePath?: string;
};

const tabs = [
    ['all', 'All Records'],
    ['for_verification', 'For Verification'],
    ['derogatory', 'Verified Derogatory Findings'],
    ['resolved', 'Resolved / Historical Records'],
] as const;
const outcomes = [
    'for_review',
    'under_verification',
    'no_adverse_finding',
    'verified_derogatory_finding',
    'superseded_or_corrected',
];

function useDebounced<T>(value: T, ms = 300) {
    const [v, setV] = useState(value);
    useEffect(() => {
        const t = setTimeout(() => setV(value), ms);
        return () => clearTimeout(t);
    }, [value, ms]);
    return v;
}

function formatRecordDate(value?: string | null) {
    if (!value) return '-';
    const m = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (m) {
        const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
        if (!Number.isNaN(d.getTime())) return d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
    }
    const d = new Date(value);
    if (!Number.isNaN(d.getTime())) return d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
    return String(value);
}

export default function RecordVerification({
    filters,
    records,
    counts,
    puroks,
    can,
    policy,
    portal = 'clerk',
    basePath,
}: Props) {
    const Layout = portal === 'admin' ? AdminLayout : ClerkLayout;
    const base = basePath ?? (portal === 'admin' ? '/admin/record-verification' : '/clerk/record-verification');
    const [tab, setTab] = useState((filters.tab as string) || 'all');
    const [search, setSearch] = useState(filters.search || '');
    const [localFilters, setLocalFilters] = useState({
        purok: filters.purok || '',
        record_source: filters.record_source || '',
        resident_role: filters.resident_role || '',
        disposition: filters.disposition || '',
        verification_status: filters.verification_status || '',
        date_from: filters.date_from || '',
        date_to: filters.date_to || '',
        entry_type: filters.entry_type || '',
    });
    const [page, setPage] = useState(
        Number(filters.page || records.current_page || 1),
    );
    const [showAdd, setShowAdd] = useState(false);
    const [editing, setEditing] = useState<Row | null>(null);
    const [detail, setDetail] = useState<any>(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState<string | null>(null);
    const [residentQuery, setResidentQuery] = useState('');
    const [residentMatches, setResidentMatches] = useState<ResidentMatch[]>([]);
    const [residentLoading, setResidentLoading] = useState(false);
    const [selectedResident, setSelectedResident] =
        useState<ResidentMatch | null>(null);
    const [customDisposition, setCustomDisposition] = useState('');
    const [recordPersonMode, setRecordPersonMode] = useState<'registered' | 'unregistered'>('registered');
    const debouncedResidentQuery = useDebounced(residentQuery, 300);
    const debouncedSearch = useDebounced(search, 350);
    const residentAbort = useRef<AbortController | null>(null);
    const detailAbort = useRef<AbortController | null>(null);
    const dirtyRef = useRef(false);
    const didMount = useRef(false);

    const addForm = useForm({
        resident_id: '',
        record_source: 'Physical Blotter',
        official_reference_number: '',
        record_date: '',
        resident_role: 'Respondent',
        record_disposition: 'Pending',
        factual_remarks: '',
        evidence_reference: '',
        correction_reason: '',
    });
    const decideForm = useForm({
        resident_id: '',
        verification_outcome: 'for_review',
        remarks: '',
    });
    const archiveForm = useForm({ reason: '' });

    const query = useMemo(
        () => ({
            ...filters,
            ...localFilters,
            tab,
            search: debouncedSearch,
            page: String(page),
        }),
        [filters, localFilters, tab, debouncedSearch, page],
    );

    useEffect(() => {
        const h = (e: BeforeUnloadEvent) => {
            if (dirtyRef.current) {
                e.preventDefault();
                e.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', h);
        return () => window.removeEventListener('beforeunload', h);
    }, []);
    useEffect(() => {
        dirtyRef.current = showAdd || !!editing;
    }, [showAdd, editing, addForm.data]);

    const visit = (
        extra: Record<string, any> = {},
        opts: Record<string, any> = {},
    ) =>
        router.get(
            base,
            { ...query, ...extra },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                ...opts,
            },
        );

    useEffect(() => {
        if (!didMount.current) {
            didMount.current = true;
            return;
        }
        visit({ page: 1 });
        setPage(1);
    }, [debouncedSearch, tab]);
    useEffect(() => {
        if (!didMount.current) return;
        visit({ page: 1 });
        setPage(1);
    }, [
        localFilters.purok,
        localFilters.record_source,
        localFilters.resident_role,
        localFilters.disposition,
        localFilters.verification_status,
        localFilters.date_from,
        localFilters.date_to,
        localFilters.entry_type,
    ]);

    useEffect(() => {
        if (!showAdd && !editing) return;
        if (debouncedResidentQuery.trim().length < 2) {
            setResidentMatches([]);
            return;
        }
        residentAbort.current?.abort();
        const ctrl = new AbortController();
        residentAbort.current = ctrl;
        setResidentLoading(true);
        fetch(
            `${base}/residents?q=${encodeURIComponent(debouncedResidentQuery)}`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: ctrl.signal,
            },
        )
            .then((r) => (r.ok ? r.json() : []))
            .then((d) => {
                if (!ctrl.signal.aborted)
                    setResidentMatches(Array.isArray(d) ? d : []);
            })
            .catch((e) => {
                if (e?.name !== 'AbortError') setResidentMatches([]);
            })
            .finally(() => {
                if (!ctrl.signal.aborted) setResidentLoading(false);
            });
        return () => ctrl.abort();
    }, [debouncedResidentQuery, showAdd, editing]);

    const closeModal = () => {
        if (
            dirtyRef.current &&
            !confirm('You have unsaved changes. Close this form?')
        )
            return;
        setShowAdd(false);
        setEditing(null);
        setSelectedResident(null);
        setResidentQuery('');
        setResidentMatches([]);
        setCustomDisposition('');
        setRecordPersonMode('registered');
        addForm.reset();
        addForm.clearErrors();
        dirtyRef.current = false;
    };

    const openDetail = async (row: Row) => {
        setDetail({ row, payload: null });
        setDetailError(null);
        setDetailLoading(true);
        decideForm.setData({
            resident_id: String(row.resident_id),
            verification_outcome: row.verification_status,
            remarks: '',
        });
        detailAbort.current?.abort();
        const ctrl = new AbortController();
        detailAbort.current = ctrl;
        try {
            const res = await fetch(
                `${base}/${row.source_type}/${row.source_id}?resident_id=${row.resident_id}`,
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: ctrl.signal,
                },
            );
            if (!res.ok)
                throw new Error(
                    res.status === 403
                        ? 'You do not have permission to view this record.'
                        : 'Unable to load record details.',
                );
            const payload = await res.json();
            if (!ctrl.signal.aborted) setDetail({ row, payload });
        } catch (e: any) {
            if (e?.name !== 'AbortError')
                setDetailError(e?.message || 'Unable to load record details.');
        } finally {
            if (!ctrl.signal.aborted) setDetailLoading(false);
        }
    };

    const openEdit = (row: Row, payload: any) => {
        if (row.source_type !== 'manual_record' || !payload?.manual) return;
        const m = payload.manual;
        setEditing(row);
        setSelectedResident({
            id: m.resident_id,
            resident_number: m.resident?.resident_number,
            full_name: m.resident?.full_name || row.resident_name,
            purok: m.resident?.purok?.name,
            address: null,
        });
        setResidentQuery(m.resident?.full_name || row.resident_name);
        const disposition = m.record_disposition || '';
        const standardDispositions = ['Pending','Under Investigation','Ongoing','Settled','Dismissed','Withdrawn','Resolved','Referred','Unknown'];
        setCustomDisposition(disposition && !standardDispositions.includes(disposition) ? disposition : '');
        addForm.setData({
            resident_id: String(m.resident_id),
            record_source: m.record_source || '',
            official_reference_number: m.official_reference_number || '',
            record_date: (m.record_date || '').slice(0, 10),
            resident_role: m.resident_role || '',
            record_disposition: disposition,
            factual_remarks: m.factual_remarks || '',
            evidence_reference: m.evidence_reference || '',
            correction_reason: '',
        });
        setShowAdd(true);
    };

    const submitManual = () => {
        if (recordPersonMode === 'unregistered' && !editing) {
            addForm.setError('resident_id', 'Unregistered person encoding is deferred pending approved schema update.');
            return;
        }
        if (!selectedResident) {
            addForm.setError(
                'resident_id',
                'Select a resident from search results.',
            );
            return;
        }
        addForm.transform((d) => ({
            ...d,
            resident_id: String(selectedResident.id),
        }));
        const opts = {
            preserveScroll: true,
            onSuccess: () => {
                closeModal();
                visit();
            },
        };
        if (editing)
            addForm.patch(
                `${base}/manual-records/${editing.source_id}`,
                opts,
            );
        else addForm.post(`${base}/manual-records`, opts);
    };

    const pageLinks = records.links || [];

    return (
        <Layout active={(portal === 'admin' ? 'record-verification' : 'overview') as any}>
            <Head title="Record Verification" />
            <div className="space-y-4 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-ink-strong text-2xl font-semibold">
                            Record Verification
                        </h1>
                        <p className="text-ink-muted text-sm">
                            Manage and review official barangay records.
                            Authorized staff only.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {can.encode && (
                            <button
                                onClick={() => {
                                    setShowAdd(true);
                                    setEditing(null);
                                    addForm.reset();
                                    addForm.clearErrors();
                                    setResidentQuery('');
                                    setSelectedResident(null);
                                }}
                                className="bg-brand rounded-lg px-3 py-2 text-sm font-medium text-white"
                            >
                                Add Record
                            </button>
                        )}
                    </div>
                </div>

                {!policy.final_approval_enabled && (
                    <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        Final adverse-finding approval and production
                        enforcement are disabled until barangay policy and
                        approving authority are confirmed.
                    </div>
                )}

                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    {[
                        [
                            'Residents with Records',
                            counts.residents_with_records,
                        ],
                        ['Lupon Records', counts.lupon_records],
                        ['Manual Records', counts.manual_records],
                        ['For Verification', counts.for_verification],
                        [
                            'Verified Derogatory Findings',
                            counts.verified_derogatory,
                        ],
                    ].map(([l, v]) => (
                        <div
                            key={String(l)}
                            className="border-line rounded-xl border bg-white p-4"
                        >
                            <div className="text-ink-muted text-xs">{l}</div>
                            <div className="text-ink-strong text-2xl font-semibold">
                                {Number(v || 0).toLocaleString()}
                            </div>
                        </div>
                    ))}
                </div>

                <div className="flex flex-wrap gap-2">
                    {tabs.map(([k, l]) => (
                        <button
                            key={k}
                            onClick={() => {
                                setTab(k);
                                setPage(1);
                            }}
                            className={`rounded-full px-3 py-1.5 text-sm ${tab === k ? 'bg-brand text-white' : 'border-line text-ink border bg-white'}`}
                        >
                            {l}
                        </button>
                    ))}
                </div>

                <div className="border-line rounded-xl border bg-white p-4">
                    <div className="mb-3 grid gap-2 md:grid-cols-4 xl:grid-cols-6">
                        <input
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Search resident name, resident ID, or reference..."
                            className="border-line rounded-lg border px-3 py-2 text-sm md:col-span-2"
                        />
                        <select
                            value={localFilters.purok}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    purok: e.target.value,
                                })
                            }
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        >
                            <option value="">All Puroks</option>
                            {puroks.map((p) => (
                                <option key={p.id} value={p.name}>
                                    {p.name}
                                </option>
                            ))}
                        </select>
                        <select
                            value={localFilters.record_source}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    record_source: e.target.value,
                                })
                            }
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        >
                            <option value="">All Sources</option>
                            {[
                                'Lupon Complaint',
                                'Lupon Case',
                                'Physical Blotter',
                                'Barangay Incident Report',
                                'VAWC Record',
                                'Other Official Record',
                            ].map((s) => (
                                <option key={s} value={s}>
                                    {s}
                                </option>
                            ))}
                        </select>
                        <select
                            value={localFilters.verification_status}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    verification_status: e.target.value,
                                })
                            }
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        >
                            <option value="">All Verification Statuses</option>
                            {outcomes.map((s) => (
                                <option key={s} value={s}>
                                    {s.replaceAll('_', ' ')}
                                </option>
                            ))}
                        </select>
                        <select
                            value={localFilters.entry_type}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    entry_type: e.target.value,
                                })
                            }
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        >
                            <option value="">All Entry Types</option>
                            <option value="Automatic">Automatic</option>
                            <option value="Manual">Manual</option>
                        </select>
                        <select
                            value={localFilters.resident_role}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    resident_role: e.target.value,
                                })
                            }
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        >
                            <option value="">All Roles</option>
                            <option value="Complainant">Complainant</option>
                            <option value="Respondent">Respondent</option>
                            <option value="Other Party">Other Party</option>
                        </select>
                        <input
                            value={localFilters.disposition}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    disposition: e.target.value,
                                })
                            }
                            placeholder="Disposition"
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        />
                        <input
                            type="date"
                            value={localFilters.date_from}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    date_from: e.target.value,
                                })
                            }
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        />
                        <input
                            type="date"
                            value={localFilters.date_to}
                            onChange={(e) =>
                                setLocalFilters({
                                    ...localFilters,
                                    date_to: e.target.value,
                                })
                            }
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        />
                    </div>
                    <div className="mb-3 flex flex-wrap gap-2">
                        <button
                            onClick={() => {
                                setPage(1);
                                visit({ page: 1 });
                            }}
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        >
                            Apply
                        </button>
                        <button
                            onClick={() => {
                                setSearch('');
                                setPage(1);
                                setLocalFilters({
                                    purok: '',
                                    record_source: '',
                                    resident_role: '',
                                    disposition: '',
                                    verification_status: '',
                                    date_from: '',
                                    date_to: '',
                                    entry_type: '',
                                });
                                router.get(
                                    '/clerk/record-verification',
                                    { tab, page: 1 },
                                    {
                                        preserveState: true,
                                        preserveScroll: true,
                                        replace: true,
                                    },
                                );
                            }}
                            className="border-line rounded-lg border px-3 py-2 text-sm"
                        >
                            Clear Filters
                        </button>
                    </div>

                    <div className="overflow-x-auto">
                        <table className="min-w-full text-sm">
                            <thead>
                                <tr className="border-line text-ink-muted border-b text-left">
                                    <th className="px-2 py-2">Resident ID</th>
                                    <th className="px-2 py-2">Resident Name</th>
                                    <th className="px-2 py-2">Purok</th>
                                    <th className="px-2 py-2">Source</th>
                                    <th className="px-2 py-2">Reference</th>
                                    <th className="px-2 py-2">Role</th>
                                    <th className="px-2 py-2">Date</th>
                                    <th className="px-2 py-2">Disposition</th>
                                    <th className="px-2 py-2">Verification</th>
                                    <th className="px-2 py-2">Entry</th>
                                    <th className="px-2 py-2">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {records.data.map((r) => (
                                    <tr
                                        key={r.key}
                                        className="border-line/60 border-b align-top"
                                    >
                                        <td className="px-2 py-2">
                                            {r.resident_number || r.resident_id}
                                        </td>
                                        <td className="px-2 py-2">
                                            <button
                                                className="text-brand text-left underline"
                                                onClick={() => openDetail(r)}
                                            >
                                                {r.resident_name}
                                            </button>
                                        </td>
                                        <td className="px-2 py-2">
                                            {r.purok || '-'}
                                        </td>
                                        <td className="px-2 py-2">
                                            {r.record_source}
                                        </td>
                                        <td className="px-2 py-2">
                                            {r.official_reference_number}
                                        </td>
                                        <td className="px-2 py-2">
                                            {r.resident_role}
                                        </td>
                                        <td className="px-2 py-2">
                                            {formatRecordDate(r.record_date)}
                                        </td>
                                        <td className="px-2 py-2">
                                            {r.case_disposition}
                                        </td>
                                        <td className="px-2 py-2">
                                            {r.verification_status.replaceAll(
                                                '_',
                                                ' ',
                                            )}
                                        </td>
                                        <td className="px-2 py-2">
                                            {r.entry_type}
                                        </td>
                                        <td className="px-2 py-2">
                                            <button
                                                className="text-brand underline"
                                                onClick={() => openDetail(r)}
                                            >
                                                View
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                                {!records.data.length && (
                                    <tr>
                                        <td
                                            colSpan={11}
                                            className="text-ink-muted px-2 py-8 text-center"
                                        >
                                            No authorized records found for the
                                            selected filters.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    <div className="mt-3 flex flex-wrap items-center gap-2 text-sm">
                        <span className="text-ink-muted">
                            Showing {records.from || 0}-{records.to || 0} of{' '}
                            {records.total}
                        </span>
                        <div className="ml-auto flex gap-1">
                            {pageLinks.map((l, i) => (
                                <button
                                    key={i}
                                    disabled={!l.url}
                                    onClick={() => {
                                        if (!l.url) return;
                                        const u = new URL(
                                            l.url,
                                            window.location.origin,
                                        );
                                        const p = Number(
                                            u.searchParams.get('page') || '1',
                                        );
                                        setPage(p);
                                        router.visit(l.url, {
                                            preserveState: true,
                                            preserveScroll: true,
                                            replace: true,
                                        });
                                    }}
                                    className={`rounded border px-2 py-1 text-xs ${l.active ? 'bg-brand border-brand text-white' : 'border-line'} disabled:opacity-40`}
                                    dangerouslySetInnerHTML={{
                                        __html: l.label,
                                    }}
                                />
                            ))}
                        </div>
                    </div>
                </div>
            </div>

            {(showAdd || editing) && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <div className="max-h-[90vh] w-full max-w-3xl overflow-auto rounded-xl bg-white p-4">
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="font-semibold">
                                {editing
                                    ? 'Correct Manual Record'
                                    : 'Add Manual Record'}
                            </h2>
                            <button onClick={closeModal} className="text-sm">
                                Close
                            </button>
                        </div>
                        {!editing && (
                            <div className="mb-3">
                                <label className="mb-1 block text-sm font-medium">Person Type</label>
                                <div className="flex gap-2">
                                    <button type="button" onClick={() => setRecordPersonMode('registered')} className={`rounded border px-3 py-1.5 text-sm ${recordPersonMode === 'registered' ? 'bg-brand border-brand text-white' : 'border-line'}`}>Registered Resident</button>
                                    <button type="button" onClick={() => setRecordPersonMode('unregistered')} className={`rounded border px-3 py-1.5 text-sm ${recordPersonMode === 'unregistered' ? 'bg-brand border-brand text-white' : 'border-line'}`}>Unregistered Person</button>
                                </div>
                            </div>
                        )}
                        {recordPersonMode === 'unregistered' && !editing ? (
                            <div className="mb-3 space-y-3 rounded border border-amber-200 bg-amber-50 p-3 text-sm">
                                <p className="font-medium text-amber-900">Unregistered person encoding requires an approved schema update.</p>
                                <p className="text-amber-800">Current schema requires <code>resident_id</code> (NOT NULL) on manual record and decision tables. Minimum proposal: make <code>record_verification_manual_records.resident_id</code> nullable, add <code>subject_name</code>, <code>subject_date_of_birth</code>, <code>subject_address</code>, and preserve source/reference/role/disposition/remarks; update decision/history linkage to allow subject-only records with later verified resident linking. No production migration executed.</p>
                                <div className="grid gap-2 md:grid-cols-3">
                                    <label className="text-sm"><span className="text-ink-muted mb-1 block">Full Name</span><input disabled className="w-full rounded border px-3 py-2 bg-white/70" placeholder="Pending schema approval" /></label>
                                    <label className="text-sm"><span className="text-ink-muted mb-1 block">Date of Birth</span><input disabled type="date" className="w-full rounded border px-3 py-2 bg-white/70" /></label>
                                    <label className="text-sm"><span className="text-ink-muted mb-1 block">Address</span><input disabled className="w-full rounded border px-3 py-2 bg-white/70" placeholder="Pending schema approval" /></label>
                                </div>
                            </div>
                        ) : (
                        <div className="mb-3">
                            <label className="mb-1 block text-sm font-medium">
                                Resident Search{' '}
                                <span className="text-ink-muted font-normal">
                                    (name, partial name, or resident ID)
                                </span>
                            </label>
                            <input
                                className="w-full rounded border px-3 py-2 text-sm"
                                placeholder="Search resident..."
                                value={residentQuery}
                                onChange={(e) => {
                                    setResidentQuery(e.target.value);
                                    setSelectedResident(null);
                                    addForm.setData('resident_id', '');
                                }}
                            />
                            {residentLoading && (
                                <div className="text-ink-muted mt-1 text-xs">
                                    Searching...
                                </div>
                            )}
                            {!selectedResident &&
                                debouncedResidentQuery.trim().length >= 2 &&
                                !residentLoading && (
                                    <div className="border-line mt-1 max-h-48 overflow-auto rounded border bg-white">
                                        {residentMatches.length ? (
                                            residentMatches.map((m) => (
                                                <button
                                                    type="button"
                                                    key={m.id}
                                                    onClick={() => {
                                                        setSelectedResident(m);
                                                        setResidentQuery(
                                                            m.full_name,
                                                        );
                                                        addForm.setData(
                                                            'resident_id',
                                                            String(m.id),
                                                        );
                                                        addForm.clearErrors(
                                                            'resident_id',
                                                        );
                                                    }}
                                                    className="border-line/50 hover:bg-surface block w-full border-b px-3 py-2 text-left text-sm"
                                                >
                                                    <div className="font-medium">
                                                        {m.full_name}
                                                    </div>
                                                    <div className="text-ink-muted text-xs">
                                                        {m.resident_number ||
                                                            `ID ${m.id}`}{' '}
                                                        ?{' '}
                                                        {m.purok || 'No purok'}
                                                        {m.address
                                                            ? ` ? ${m.address}`
                                                            : ''}
                                                    </div>
                                                </button>
                                            ))
                                        ) : (
                                            <div className="text-ink-muted px-3 py-2 text-xs">
                                                No matching residents found.
                                                Refine the search and select a
                                                resident explicitly.
                                            </div>
                                        )}
                                    </div>
                                )}
                            {selectedResident && (
                                <div className="mt-2 rounded border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm">
                                    Selected: {selectedResident.full_name} (
                                    {selectedResident.resident_number ||
                                        selectedResident.id}
                                    ){' '}
                                    <button
                                        className="ml-2 text-xs underline"
                                        onClick={() => {
                                            setSelectedResident(null);
                                            addForm.setData('resident_id', '');
                                        }}
                                    >
                                        Change
                                    </button>
                                </div>
                            )}
                            {addForm.errors.resident_id && (
                                <div className="mt-1 text-xs text-red-600">
                                    {addForm.errors.resident_id}
                                </div>
                            )}
                        </div>
                        )}
                        <div className="grid gap-2 md:grid-cols-2">
                            <label className="text-sm">
                                <span className="text-ink-muted mb-1 block">
                                    Record Source
                                </span>
                                <select
                                    className="w-full rounded border px-3 py-2"
                                    value={addForm.data.record_source}
                                    onChange={(e) =>
                                        addForm.setData(
                                            'record_source',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {[
                                        'Physical Blotter',
                                        'Barangay Incident Report',
                                        'VAWC Record',
                                        'Other Official Record',
                                    ].map((s) => (
                                        <option key={s} value={s}>
                                            {s}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="text-sm">
                                <span className="text-ink-muted mb-1 block">
                                    Official Reference Number
                                </span>
                                <input
                                    className="w-full rounded border px-3 py-2"
                                    value={
                                        addForm.data.official_reference_number
                                    }
                                    onChange={(e) =>
                                        addForm.setData(
                                            'official_reference_number',
                                            e.target.value,
                                        )
                                    }
                                />
                            </label>
                            <label className="text-sm">
                                <span className="text-ink-muted mb-1 block">
                                    Record Date
                                </span>
                                <input
                                    type="date"
                                    className="w-full rounded border px-3 py-2"
                                    value={addForm.data.record_date}
                                    onChange={(e) =>
                                        addForm.setData(
                                            'record_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </label>
                            <label className="text-sm">
                                <span className="text-ink-muted mb-1 block">
                                    Resident Role
                                </span>
                                <select
                                    className="w-full rounded border px-3 py-2"
                                    value={addForm.data.resident_role}
                                    onChange={(e) =>
                                        addForm.setData(
                                            'resident_role',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {[
                                        'Respondent',
                                        'Complainant',
                                        'Other Party',
                                    ].map((s) => (
                                        <option key={s} value={s}>
                                            {s}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="text-sm md:col-span-2">
                                <span className="text-ink-muted mb-1 block">
                                    Record Disposition
                                </span>
                                {(() => {
                                    const standard = ['Pending','Under Investigation','Ongoing','Settled','Dismissed','Withdrawn','Resolved','Referred','Unknown'];
                                    const current = addForm.data.record_disposition;
                                    const isCustom = current !== '' && !standard.includes(current) && current !== 'Other - Specify';
                                    const selectValue = isCustom || current === 'Other - Specify' ? 'Other - Specify' : current;
                                    return (
                                        <div className="space-y-2">
                                            <select
                                                className="w-full rounded border px-3 py-2"
                                                value={selectValue}
                                                onChange={(e) => {
                                                    const v = e.target.value;
                                                    if (v === 'Other - Specify') {
                                                        addForm.setData('record_disposition', customDisposition || '');
                                                    } else {
                                                        setCustomDisposition('');
                                                        addForm.setData('record_disposition', v);
                                                    }
                                                }}
                                            >
                                                {standard.map((s) => <option key={s} value={s}>{s}</option>)}
                                                <option value="Other - Specify">Other - Specify</option>
                                            </select>
                                            {selectValue === 'Other - Specify' && (
                                                <input
                                                    className="w-full rounded border px-3 py-2"
                                                    placeholder="Specify disposition"
                                                    value={isCustom ? current : customDisposition}
                                                    onChange={(e) => {
                                                        setCustomDisposition(e.target.value);
                                                        addForm.setData('record_disposition', e.target.value);
                                                    }}
                                                />
                                            )}
                                        </div>
                                    );
                                })()}
                            </label>
                            <label className="text-sm md:col-span-2">
                                <span className="text-ink-muted mb-1 block">
                                    Evidence Reference (optional)
                                </span>
                                <input
                                    className="w-full rounded border px-3 py-2"
                                    value={addForm.data.evidence_reference}
                                    onChange={(e) =>
                                        addForm.setData(
                                            'evidence_reference',
                                            e.target.value,
                                        )
                                    }
                                />
                            </label>
                            <label className="text-sm md:col-span-2">
                                <span className="text-ink-muted mb-1 block">
                                    Factual Verification Remarks
                                </span>
                                <textarea
                                    className="w-full rounded border px-3 py-2"
                                    value={addForm.data.factual_remarks}
                                    onChange={(e) =>
                                        addForm.setData(
                                            'factual_remarks',
                                            e.target.value,
                                        )
                                    }
                                />
                            </label>
                            {editing && (
                                <label className="text-sm md:col-span-2">
                                    <span className="text-ink-muted mb-1 block">
                                        Correction Reason (required)
                                    </span>
                                    <textarea
                                        className="w-full rounded border px-3 py-2"
                                        value={addForm.data.correction_reason}
                                        onChange={(e) =>
                                            addForm.setData(
                                                'correction_reason',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </label>
                            )}
                        </div>
                        {Object.entries(addForm.errors)
                            .filter(([, v]) => v)
                            .map(
                                ([k, v]) =>
                                    k !== 'resident_id' && (
                                        <div
                                            key={k}
                                            className="mt-1 text-xs text-red-600"
                                        >
                                            {String(v)}
                                        </div>
                                    ),
                            )}
                        <div className="mt-4 flex justify-end gap-2">
                            <button
                                onClick={closeModal}
                                className="rounded border px-3 py-2 text-sm"
                            >
                                Cancel
                            </button>
                            <button
                                disabled={addForm.processing || (recordPersonMode === 'unregistered' && !editing)}
                                onClick={submitManual}
                                className="bg-brand rounded px-3 py-2 text-sm text-white disabled:opacity-50"
                            >
                                {editing ? 'Save Correction' : 'Save Record'}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {detail && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" role="dialog" aria-modal="true" aria-labelledby="rv-detail-title">
                    <div className="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-xl bg-white shadow-xl">
                        <div className="bg-brand flex shrink-0 items-center justify-between px-5 py-3 text-white">
                            <div>
                                <h2 id="rv-detail-title" className="text-lg font-semibold">Record Details</h2>
                                <p className="text-xs text-white/80">Verification record and authorized actions</p>
                            </div>
                            <button
                                onClick={() => { detailAbort.current?.abort(); setDetail(null); setDetailError(null); }}
                                className="text-xl font-semibold text-white/80 hover:text-white"
                                aria-label="Close record details"
                            >&times;</button>
                        </div>

                        <div className="flex-1 overflow-y-auto p-5 space-y-4">
                            {detailLoading && <div className="text-ink-muted text-sm">Loading record details...</div>}
                            {detailError && <div className="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{detailError}</div>}
                            {!detailLoading && !detailError && (
                                <>
                                    <div className="grid gap-3 md:grid-cols-2">
                                        <div className="rounded-lg border border-[#c2cbd4] p-3">
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Resident Information</p>
                                            <div className="grid gap-2 text-sm sm:grid-cols-2">
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Name</p><p className="font-medium text-ink-strong">{detail.row.resident_name}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Resident ID/No.</p><p className="text-ink-strong">{detail.row.resident_number || detail.row.resident_id || '—'}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Role</p><p className="text-ink-strong">{detail.row.resident_role || '—'}</p></div>
                                            </div>
                                        </div>
                                        <div className="rounded-lg border border-[#c2cbd4] p-3">
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Record Source &amp; Details</p>
                                            <div className="grid gap-2 text-sm sm:grid-cols-2">
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Source</p><p className="text-ink-strong">{detail.row.record_source || '—'}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Reference</p><p className="text-ink-strong font-mono text-xs">{detail.row.official_reference_number || '—'}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Record Date</p><p className="text-ink-strong">{formatRecordDate(detail.row.record_date)}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Entry Type</p><p className="text-ink-strong">{detail.row.entry_type || '—'}</p></div>
                                            </div>
                                        </div>
                                    </div>

                                    <div className="rounded-lg border border-[#c2cbd4] p-3">
                                        <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Disposition &amp; Verification Status</p>
                                        <div className="grid gap-2 text-sm sm:grid-cols-3">
                                            <div><p className="text-[10px] text-[#6e747c] uppercase">Disposition</p><p className="text-ink-strong">{detail.row.case_disposition || '—'}</p></div>
                                            <div><p className="text-[10px] text-[#6e747c] uppercase">Verification Status</p><p className="text-ink-strong">{String(detail.row.verification_status || '—').replaceAll('_', ' ')}</p></div>
                                            <div><p className="text-[10px] text-[#6e747c] uppercase">Source Type</p><p className="text-ink-strong">{String(detail.row.source_type || '—').replaceAll('_', ' ')}</p></div>
                                        </div>
                                    </div>

                                    {detail.row.source_type === 'manual_record' && can.correct && (
                                        <div className="rounded-lg border border-[#c2cbd4] p-3">
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Authorized Actions</p>
                                            <div className="flex flex-wrap gap-2">
                                                <button className="rounded border border-[#c2cbd4] px-3 py-1.5 text-sm hover:bg-surface" onClick={() => { openEdit(detail.row, detail.payload); setDetail(null); }}>Correct</button>
                                                <button className="rounded border border-[#c2cbd4] px-3 py-1.5 text-sm hover:bg-surface" onClick={() => {
                                                    const reason = prompt('Archive reason (required)');
                                                    if (!reason) return;
                                                    archiveForm.setData('reason', reason);
                                                    archiveForm.post(`${base}/manual-records/${detail.row.source_id}/archive`, { preserveScroll: true, onSuccess: () => { setDetail(null); visit(); } });
                                                }}>Archive</button>
                                            </div>
                                        </div>
                                    )}

                                    {(can.review || can.approve) && (
                                        <div className="rounded-lg border border-[#c2cbd4] p-3">
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Verification Decision</p>
                                            <select className="w-full rounded border border-[#c2cbd4] px-3 py-2 text-sm" value={decideForm.data.verification_outcome} onChange={(e) => decideForm.setData('verification_outcome', e.target.value)}>
                                                {outcomes.map((s) => (
                                                    <option key={s} value={s} disabled={s === 'verified_derogatory_finding' && !can.approve}>
                                                        {s.replaceAll('_', ' ')}{s === 'verified_derogatory_finding' && !can.approve ? ' (disabled until approved policy)' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                            <textarea className="mt-2 w-full rounded border border-[#c2cbd4] px-3 py-2 text-sm" placeholder="Remarks / factual basis" value={decideForm.data.remarks} onChange={(e) => decideForm.setData('remarks', e.target.value)} />
                                            <div className="mt-2 flex justify-end">
                                                <button disabled={decideForm.processing} onClick={() => decideForm.post(`${base}/${detail.row.source_type}/${detail.row.source_id}/decision`, { preserveScroll: true, onSuccess: () => { setDetail(null); visit(); } })} className="bg-brand rounded px-3 py-2 text-sm text-white disabled:opacity-50">
                                                    {decideForm.processing ? 'Saving...' : 'Save Decision'}
                                                </button>
                                            </div>
                                            {decideForm.errors.verification_outcome && <div className="mt-2 text-sm text-red-600">{decideForm.errors.verification_outcome}</div>}
                                        </div>
                                    )}

                                    <div className="rounded-lg border border-[#c2cbd4] p-3">
                                        <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">All Records for Resident</p>
                                        <div className="overflow-x-auto">
                                            <table className="min-w-full text-xs">
                                                <thead><tr className="border-b text-left text-[#6e747c]"><th className="px-2 py-1">Source</th><th className="px-2 py-1">Reference</th><th className="px-2 py-1">Role</th><th className="px-2 py-1">Disposition</th><th className="px-2 py-1">Verification</th></tr></thead>
                                                <tbody>
                                                    {(detail.payload?.resident_records || []).map((r: any, i: number) => (
                                                        <tr key={i} className="border-b/50"><td className="px-2 py-1">{r.record_source}</td><td className="px-2 py-1">{r.official_reference_number}</td><td className="px-2 py-1">{r.resident_role}</td><td className="px-2 py-1">{r.case_disposition}</td><td className="px-2 py-1">{String(r.verification_status || '').replaceAll('_', ' ')}</td></tr>
                                                    ))}
                                                    {!(detail.payload?.resident_records || []).length && <tr><td colSpan={5} className="text-ink-muted px-2 py-3">No records found.</td></tr>}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>

                                    <div className="rounded-lg border border-[#c2cbd4] p-3">
                                        <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Review History</p>
                                        <div className="space-y-2 text-sm">
                                            {(detail.payload?.history || []).map((h: any, i: number) => (
                                                <div key={i} className="border-line rounded border p-2">
                                                    <div>{h.previous_outcome || '?'} → {h.new_outcome} ({h.action})</div>
                                                    <div className="text-ink-muted text-xs">{h.actor || 'System'} • {h.changed_at || ''}</div>
                                                    {h.remarks && <div className="mt-1 whitespace-pre-wrap text-xs">{h.remarks}</div>}
                                                </div>
                                            ))}
                                            {!(detail.payload?.history || []).length && <div className="text-ink-muted text-sm">No decision history yet.</div>}
                                        </div>
                                    </div>
                                </>
                            )}
                        </div>

                        <div className="flex shrink-0 items-center justify-end gap-2 border-t border-[#c2cbd4] bg-white px-5 py-3">
                            <button type="button" onClick={() => { detailAbort.current?.abort(); setDetail(null); setDetailError(null); }} className="rounded-lg border border-[#c2cbd4] bg-white px-4 py-2 text-sm font-medium text-ink hover:bg-surface">Close</button>
                        </div>
                    </div>
                </div>
            )}
        </Layout>
    );
}
