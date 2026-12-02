import axios from 'axios';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { toPng } from 'html-to-image';
import { jsPDF } from 'jspdf';
import type { FormEvent, ReactNode } from 'react';
import { useRef, useState } from 'react';
import {
    BadgeCheck,
    BarChart3,
    CircleDollarSign,
    ClipboardCheck,
    FilePlus2,
    Receipt,
    ShieldCheck,
    TrendingUp,
} from 'lucide-react';

import Pagination from '@/components/Pagination';
import {
    ProfileModalHeader,
    type ProfileCrumb,
} from '@/components/profile-navigation';
import {
    FinancialActionButton,
    FinancialAlert,
    FinancialField,
} from '@/components/financial-disclosure/controls';
import { FilterButton, FilterChips, FilterPopup, type FilterChip } from '@/components/FilterPopup';
import {
    FinancialEmptyState,
    FinancialEmptyTableRow,
    FinancialMetric,
    FinancialNotice,
    FinancialPageHeader,
    FinancialSection,
    FinancialStatusBadge,
    FinancialTableShell,
} from '@/components/financial-disclosure/ui';
import AdminLayout from '@/layouts/AdminLayout';
import {
    formatCurrency,
    formatDate,
    type CertificateCollectionData,
    type CertificateRevenueType,
    type CertificateTypeDetails,
    type CollectionDetails,
    type CollectionPageProps,
    type CollectionRecord,
    type IncomeSourceData,
    type IncomeSourceDetails,
    type IncomeSourceSummary,
} from '@/types/financialDisclosure';

const baseUrl = '/admin/financial-disclosure/collections';

const tabKeys = ['all', 'certificates', 'income_sources', 'analytics'];

const tabLabels: Record<string, string> = {
    all: 'All Collections',
    certificates: 'Certificates',
    income_sources: 'Income Sources',
    analytics: 'Analytics',
};

const periodLabels: Record<string, string> = {
    daily: 'Daily',
    monthly: 'Monthly',
    quarterly: 'Quarterly',
    yearly: 'Annual',
    range: 'Custom Date Range',
    all: 'All Time',
};

type CollectionFormData = {
    collection_date: string;
    collection_type: string;
    amount: string;
    or_number: string;
    payee_name: string;
    is_waived: boolean;
    waive_reason: string;
};

type FilterForm = {
    tab: string;
    search: string;
    or_number: string;
    payee_name: string;
    collection_type: string;
    period: string;
    date: string;
    date_from: string;
    date_to: string;
    fiscal_year: number | '';
    status: string;
    waived: string;
    certificate: string;
    certificate_id: number | '';
    certificate_type: string;
    income_source: string;
    sort: string;
};

type Drilldown =
    | {
          kind: 'certificate';
          type: CertificateRevenueType;
          data: CertificateTypeDetails;
      }
    | {
          kind: 'income';
          source: IncomeSourceSummary;
          data: IncomeSourceDetails;
      };

function statusTone(status: string) {
    if (status === 'Verified') return 'success' as const;
    if (status === 'Voided') return 'danger' as const;

    return 'warning' as const;
}

function incomeCategory(record: CollectionRecord) {
    if (record.source_module === 'certificate') {
        return 'Certificate Fee';
    }

    const value = record.collection_type.toLowerCase();

    if (
        ['grant', 'donation', 'donor', 'subsidy', 'aid'].some((word) =>
            value.includes(word),
        )
    ) {
        return 'Grants and Donations';
    }

    if (
        ['service', 'processing', 'translation', 'photocopy', 'notar'].some(
            (word) => value.includes(word),
        )
    ) {
        return 'Service Fees';
    }

    if (
        [
            'tax',
            'revenue',
            'market',
            'business',
            'permit',
            'license',
            'sari',
            'rent',
        ].some((word) => value.includes(word))
    ) {
        return 'Local Revenue';
    }

    return 'Other Income';
}

const inputClass =
    'block w-full rounded-lg border border-line-soft bg-white px-3 py-2 text-sm text-ink-strong placeholder:text-ink-faint';

export default function Collection() {
    const {
        collections,
        summary,
        filterOptions,
        certificateData,
        incomeSourceData,
        analytics,
        filters,
        tab,
        flash,
    } = usePage<CollectionPageProps>().props;

    const [filterForm, setFilterForm] = useState<FilterForm>({ ...filters });
    const [filterDraft, setFilterDraft] = useState<FilterForm>({ ...filters });
    const [filterOpen, setFilterOpen] = useState(false);
    const [activeTab, setActiveTab] = useState(tab);
    const [busy, setBusy] = useState(false);
    const [navigationError, setNavigationError] = useState<string | null>(null);
    const [createOpen, setCreateOpen] = useState(false);
    const [editing, setEditing] = useState<CollectionRecord | null>(null);
    const [viewing, setViewing] = useState<CollectionRecord | null>(null);
    const [collectionDetails, setCollectionDetails] =
        useState<CollectionDetails | null>(null);
    const [voiding, setVoiding] = useState<CollectionRecord | null>(null);
    const [drilldown, setDrilldown] = useState<Drilldown | null>(null);
    const [drilldownLoading, setDrilldownLoading] = useState(false);
    const [reportPreviewOpen, setReportPreviewOpen] = useState(false);
    const [reportLoading, setReportLoading] = useState(false);
    const [reportError, setReportError] = useState<string | null>(null);
    const [reportData, setReportData] = useState<any | null>(null);
    const [reportKind, setReportKind] = useState<'overall' | { type: string; label: string }>('overall');
    const reportPrintRef = useRef<HTMLDivElement | null>(null);

    const emptyForm: CollectionFormData = {
        collection_date: new Date().toISOString().slice(0, 10),
        collection_type: '',
        amount: '',
        or_number: '',
        payee_name: '',
        is_waived: false,
        waive_reason: '',
    };

    const createForm = useForm<CollectionFormData>({ ...emptyForm });
    const editForm = useForm<CollectionFormData>({ ...emptyForm });
    const voidForm = useForm({ void_reason: '' });

    const queryParams = () => ({ ...filterForm, tab: activeTab });

    const navigate = (nextTab: string, overrides: Partial<FilterForm> = {}) => {
        const payload = { ...filterForm, ...overrides, tab: nextTab };
        setBusy(true);
        setNavigationError(null);
        setActiveTab(nextTab);
        router.get(baseUrl, payload, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: [
                'collections',
                'certificateData',
                'incomeSourceData',
                'analytics',
                'filters',
                'tab',
            ],
            onFinish: () => setBusy(false),
            onError: () =>
                setNavigationError('The collection data could not be loaded.'),
        });
    };

    const emptyFilters = (nextTab = activeTab): FilterForm => ({
        tab: nextTab,
        search: '',
        or_number: '',
        payee_name: '',
        collection_type: '',
        period: 'monthly',
        date: '',
        date_from: '',
        date_to: '',
        fiscal_year: '',
        status: '',
        waived: '',
        certificate: '',
        certificate_id: '',
        certificate_type: '',
        income_source: '',
        sort: 'date_desc',
    });

    const applyFilters = () => {
        const next = { ...filterDraft, tab: activeTab };
        setFilterForm(next);
        setFilterOpen(false);
        navigate(activeTab, next);
    };

    const clearFilters = () => {
        const empty = emptyFilters(activeTab);
        setFilterForm(empty);
        setFilterDraft(empty);
        setFilterOpen(false);
        navigate(activeTab, empty);
    };

    const closeFilters = () => {
        setFilterDraft({ ...filterForm });
        setFilterOpen(false);
    };

    const openEdit = (record: CollectionRecord) => {
        setEditing(record);
        editForm.setData({
            collection_date: record.collection_date ?? '',
            collection_type: record.collection_type,
            amount: String(record.amount),
            or_number: record.or_number ?? '',
            payee_name: record.payee_name,
            is_waived: record.is_waived,
            waive_reason: record.waive_reason ?? '',
        });
    };

    const submitCreate = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        createForm.post(baseUrl, {
            preserveScroll: true,
            onSuccess: () => {
                createForm.reset();
                setCreateOpen(false);
            },
        });
    };

    const submitEdit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!editing) return;

        editForm.put(`${baseUrl}/${editing.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        });
    };

    const verify = (record: CollectionRecord) => {
        setNavigationError(null);
        router.post(
            `${baseUrl}/${record.id}/verify`,
            {},
            {
                preserveScroll: true,
                onError: () =>
                    setNavigationError('The collection could not be verified.'),
            },
        );
    };

    const submitVoid = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!voiding) return;

        voidForm.post(`${baseUrl}/${voiding.id}/void`, {
            preserveScroll: true,
            onSuccess: () => {
                voidForm.reset();
                setVoiding(null);
            },
        });
    };

    const viewCollection = async (record: CollectionRecord) => {
        setNavigationError(null);
        setViewing(record);
        setCollectionDetails(null);

        try {
            const response = await axios.get<CollectionDetails>(
                `${baseUrl}/${record.id}`,
            );
            setCollectionDetails(response.data);
        } catch {
            setNavigationError('The collection details could not be loaded.');
        }
    };

    const openCertificateType = async (type: CertificateRevenueType) => {
        setNavigationError(null);
        setDrilldownLoading(true);

        try {
            const response = await axios.get<CertificateTypeDetails>(
                `${baseUrl}/certificate-types/${encodeURIComponent(type.key)}`,
                { params: queryParams() },
            );
            setDrilldown({ kind: 'certificate', type, data: response.data });
        } catch {
            setNavigationError(
                'The certificate type details could not be loaded.',
            );
        } finally {
            setDrilldownLoading(false);
        }
    };

    const openIncomeSource = async (source: IncomeSourceSummary) => {
        setNavigationError(null);
        setDrilldownLoading(true);

        try {
            const response = await axios.get<IncomeSourceDetails>(
                `${baseUrl}/income-sources/${source.key}`,
                { params: queryParams() },
            );
            setDrilldown({ kind: 'income', source, data: response.data });
        } catch {
            setNavigationError(
                'The income source details could not be loaded.',
            );
        } finally {
            setDrilldownLoading(false);
        }
    };

    const reportParams = () => {
        const params = queryParams();
        return params;
    };

    const reportUrl = (kind: 'overall' | { type: string; label: string }, excel = false) => {
        if (kind === 'overall') {
            return `${baseUrl}/certificates/report/overall${excel ? '/export-excel' : ''}`;
        }
        const key = encodeURIComponent(kind.type);
        return `${baseUrl}/certificates/report/types/${key}${excel ? '/export-excel' : ''}`;
    };

    const loadReport = async (kind: 'overall' | { type: string; label: string }) => {
        setReportKind(kind);
        setReportError(null);
        setReportLoading(true);
        try {
            const response = await axios.get(reportUrl(kind), { params: reportParams() });
            setReportData(response.data);
            return response.data;
        } catch (e: any) {
            setReportError(e?.response?.data?.message ?? 'Unable to load certificate collection report.');
            return null;
        } finally {
            setReportLoading(false);
        }
    };

    const certificateReportKind = (): 'overall' | { type: string; label: string } => {
        const id = filterForm.certificate_id;
        if (id === '' || id === null || id === undefined) return 'overall';
        const opt = filterOptions.certificates.find((c) => String(c.value) === String(id));
        return opt ? { type: `certificate:${opt.value}`, label: opt.label } : 'overall';
    };

    const openReportPreview = async (kind: 'overall' | { type: string; label: string }) => {
        setReportPreviewOpen(true);
        await loadReport(kind);
    };

    const exportReportExcel = (kind: 'overall' | { type: string; label: string }) => {
        const qs = new URLSearchParams();
        Object.entries(reportParams()).forEach(([k, v]) => {
            if (v !== null && v !== undefined && v !== '') qs.set(k, String(v));
        });
        window.location.href = `${reportUrl(kind, true)}?${qs.toString()}`;
    };

    const directPrintReport = async (kind: 'overall' | { type: string; label: string }) => {
        setReportPreviewOpen(true);
        const data = await loadReport(kind);
        if (data) {
            window.setTimeout(() => window.print(), 150);
        }
    };

    const downloadReportPdf = async (kind: 'overall' | { type: string; label: string }) => {
        setReportPreviewOpen(true);
        let data = reportData;
        if (!data || (kind === 'overall' ? reportKind !== 'overall' : reportKind === 'overall' || reportKind.type !== kind.type)) {
            data = await loadReport(kind);
        }
        await new Promise((r) => window.setTimeout(r, 100));
        if (!reportPrintRef.current || !data) return;
        try {
            const pdf = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });
            const dataUrl = await toPng(reportPrintRef.current, { cacheBust: true, pixelRatio: 2, backgroundColor: '#ffffff' });
            const pageW = pdf.internal.pageSize.getWidth();
            const pageH = pdf.internal.pageSize.getHeight();
            const imgProps = pdf.getImageProperties(dataUrl);
            const imgH = (imgProps.height * pageW) / imgProps.width;
            let y = 0;
            let remaining = imgH;
            pdf.addImage(dataUrl, 'PNG', 0, y, pageW, imgH);
            remaining -= pageH;
            while (remaining > 0) { y -= pageH; pdf.addPage(); pdf.addImage(dataUrl, 'PNG', 0, y, pageW, imgH); remaining -= pageH; }
            const pageCount = pdf.getNumberOfPages();
            for (let i = 1; i <= pageCount; i++) { pdf.setPage(i); pdf.setFontSize(9); pdf.setTextColor(90); pdf.text(`Page ${i} of ${pageCount}`, pageW - 10, pageH - 6, { align: 'right' }); }
            const name = kind === 'overall' ? 'overall-certificate-collection-report' : `detailed-certificate-collection-${kind.label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
            pdf.save(`${name}.pdf`);
        } catch {
            setReportError('Unable to generate the PDF report.');
        }
    };

    const canVoid = (record: CollectionRecord) =>
        record.source_module === 'manual' ||
        (record.certificate_request_status === 'For Payment' &&
            !record.certificate_ready_for_claim &&
            !record.certificate_released);

    const rows = collections?.data ?? [];

    const isPopupFilterActive = (key: keyof FilterForm, value: FilterForm[keyof FilterForm]) => {
        if (['search', 'sort', 'tab'].includes(key as string)) return false;
        if (key === 'period') return value !== 'monthly';
        if (key === 'fiscal_year') return value !== '' && value !== 0;
        if (key === 'date' && filterForm.period === 'range') return false;
        if ((key === 'date_from' || key === 'date_to') && filterForm.period !== 'range') return false;
        return value !== '' && value !== null && value !== undefined;
    };
    const filterChipLabel: Partial<Record<keyof FilterForm, string>> = {
        or_number: 'OR Number', payee_name: 'Payee', collection_type: 'Collection Type', fiscal_year: 'Fiscal Year',
        period: 'Reporting Period', date: 'Collection Date', date_from: 'Date From', date_to: 'Date To',
        status: 'Status', waived: 'Waived', certificate: 'Certificate Link', certificate_id: 'Certificate',
        certificate_type: 'Certificate Type', income_source: 'Income Source',
    };
    const filterChipValue = (key: keyof FilterForm, value: FilterForm[keyof FilterForm]): string => {
        const v = String(value ?? '');
        if (key === 'period') return periodLabels[v] ?? v;
        if (key === 'waived') return v === '1' ? 'Waived' : v === '0' ? 'Not waived' : v;
        if (key === 'certificate') return v === '1' ? 'Linked' : v === '0' ? 'Unlinked' : v;
        if (key === 'certificate_id') return filterOptions.certificates.find((c) => String(c.value) === v)?.label ?? v;
        if (key === 'income_source') return filterOptions.income_sources.find((s) => String(s.value) === v)?.label ?? v;
        return v;
    };
    const collectionFilterChips: FilterChip[] = (Object.keys(filterChipLabel) as Array<keyof FilterForm>)
        .filter((key) => isPopupFilterActive(key, filterForm[key]))
        .map((key) => ({ key: key as string, label: filterChipLabel[key] ?? key, value: filterChipValue(key, filterForm[key]) }));

    return (
        <>
            <Head title="Financial Disclosure - Collection" />
            <AdminLayout active="financial-disclosure-collection">
                <div className="mx-auto max-w-7xl space-y-8 p-4 sm:p-6 lg:p-8">
                    <FinancialPageHeader
                        eyebrow="Financial Disclosure / Admin"
                        title="Collection"
                        description="Manage and monitor all barangay income."
                    />

                    <FinancialAlert
                        success={flash?.success}
                        error={navigationError ?? flash?.error}
                    />

                    <section aria-labelledby="collection-summary">
                        <h2
                            id="collection-summary"
                            className="text-ink-strong mb-4 text-lg font-semibold"
                        >
                            Collection overview
                        </h2>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <FinancialMetric
                                label="Total Collections"
                                value={formatCurrency(
                                    summary.total_collections,
                                )}
                                hint="Verified, non-voided collections."
                                icon={CircleDollarSign}
                            />
                            <FinancialMetric
                                label="Certificate Revenue"
                                value={formatCurrency(
                                    summary.certificate_revenue,
                                )}
                                hint="Confirmed certificate payments only."
                                icon={Receipt}
                            />
                            <FinancialMetric
                                label="Other Collections"
                                value={formatCurrency(
                                    summary.other_collections,
                                )}
                                hint="Non-certificate collections."
                                icon={ShieldCheck}
                            />
                            <FinancialMetric
                                label="Pending Verification"
                                value={String(summary.pending_verification)}
                                hint="Awaiting authorized verification."
                                icon={ClipboardCheck}
                            />
                        </div>
                    </section>

                    <nav
                        aria-label="Collection sections"
                        className="border-line-soft bg-surface flex gap-1 overflow-x-auto rounded-xl border p-1"
                    >
                        {tabKeys.map((key) => (
                            <button
                                key={key}
                                type="button"
                                disabled={busy}
                                onClick={() => navigate(key)}
                                role="tab"
                                aria-selected={activeTab === key}
                                className={`text-ink-muted rounded-lg px-4 py-2 text-sm font-semibold whitespace-nowrap transition disabled:opacity-60 ${
                                    activeTab === key
                                        ? 'bg-brand text-white'
                                        : 'hover:text-ink-strong hover:bg-white'
                                }`}
                            >
                                {tabLabels[key]}
                            </button>
                        ))}
                    </nav>

                    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-line-soft bg-white p-3 shadow-card">
                        <input
                            className="min-w-52 flex-1 rounded-lg border border-line-soft bg-white px-3 py-2 text-sm text-ink"
                            value={filterForm.search}
                            onChange={(event) => {
                                const next = { ...filterForm, search: event.target.value };
                                setFilterForm(next);
                            }}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') { event.preventDefault(); navigate(activeTab, { ...filterForm }); }
                            }}
                            placeholder="Search OR, payee, type"
                        />
                        <FilterButton onClick={() => { setFilterDraft({ ...filterForm }); setFilterOpen(true); }} activeCount={collectionFilterChips.length} busy={busy} />
                        <select
                            className="rounded-lg border border-line-soft bg-white px-3 py-2 text-sm text-ink"
                            value={filterForm.sort}
                            onChange={(event) => {
                                const next = { ...filterForm, sort: event.target.value };
                                setFilterForm(next);
                                setFilterDraft(next);
                                navigate(activeTab, next);
                            }}
                        >
                            <option value="date_desc">Date ↓</option>
                            <option value="date_asc">Date ↑</option>
                            <option value="payee_asc">Payee A–Z</option>
                            <option value="payee_desc">Payee Z–A</option>
                            <option value="amount_desc">Amount ↓</option>
                            <option value="amount_asc">Amount ↑</option>
                            <option value="or_asc">OR number ↑</option>
                            <option value="or_desc">OR number ↓</option>
                        </select>
                        <FinancialActionButton onClick={() => setCreateOpen(true)}>New Collection</FinancialActionButton>
                    </div>

                    <FilterChips
                        chips={collectionFilterChips}
                        onRemove={(key) => {
                            const empty = emptyFilters(activeTab);
                            const next = { ...filterForm, [key]: (empty as any)[key] };
                            if (key === 'period') { next.date = ''; next.date_from = ''; next.date_to = ''; }
                            setFilterForm(next);
                            setFilterDraft(next);
                            navigate(activeTab, next);
                        }}
                        onClearAll={() => clearFilters()}
                    />

                    <p className="text-ink-muted text-xs">
                        <span className="font-semibold text-ink">Actual income only:</span> Verified, non-voided collections feed reports. Pending records and fee snapshots are not counted as income.
                    </p>

                    <FilterPopup
                        open={filterOpen}
                        onClose={closeFilters}
                        onApply={applyFilters}
                        onReset={clearFilters}
                        title="Collection Filters"
                        description="Group filters, apply to refresh collections."
                        busy={busy}
                    >
                        <div className="sm:col-span-2"><p className="text-[11px] font-semibold uppercase tracking-wide text-brand">Transaction Details</p></div>
                        <FinancialField label="OR Number">
                            <input className={inputClass} value={filterDraft.or_number} onChange={(e) => setFilterDraft({ ...filterDraft, or_number: e.target.value })} />
                        </FinancialField>
                        <FinancialField label="Payee Name">
                            <input className={inputClass} value={filterDraft.payee_name} onChange={(e) => setFilterDraft({ ...filterDraft, payee_name: e.target.value })} />
                        </FinancialField>
                        <FinancialField label="Collection Type">
                            <select className={inputClass} value={filterDraft.collection_type} onChange={(e) => setFilterDraft({ ...filterDraft, collection_type: e.target.value })}>
                                <option value="">All types</option>
                                {filterOptions.collection_types.map((type) => <option key={type} value={type}>{type}</option>)}
                            </select>
                        </FinancialField>

                        <div className="sm:col-span-2 mt-2"><p className="text-[11px] font-semibold uppercase tracking-wide text-brand">Reporting Period</p></div>
                        <FinancialField label="Fiscal Year">
                            <select className={inputClass} value={filterDraft.fiscal_year} onChange={(e) => setFilterDraft({ ...filterDraft, fiscal_year: e.target.value ? Number(e.target.value) : '' })}>
                                <option value="">All fiscal years</option>
                                {filterOptions.fiscal_years.map((year) => <option key={year} value={year}>{year}</option>)}
                            </select>
                        </FinancialField>
                        <FinancialField label="Reporting Period">
                            <select className={inputClass} value={filterDraft.period} onChange={(e) => {
                                const period = e.target.value;
                                const next = { ...filterDraft, period };
                                if (period !== 'range') { next.date_from = ''; next.date_to = ''; }
                                if (period === 'range' || period === 'all') { next.date = ''; }
                                setFilterDraft(next);
                            }}>
                                {Object.entries(periodLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                            </select>
                        </FinancialField>
                        {filterDraft.period === 'all' ? null : filterDraft.period !== 'range' ? (
                            <FinancialField label="Collection Date">
                                <input type="date" className={inputClass} value={filterDraft.date} onChange={(e) => setFilterDraft({ ...filterDraft, date: e.target.value })} />
                            </FinancialField>
                        ) : (
                            <>
                                <FinancialField label="Date From">
                                    <input type="date" className={inputClass} value={filterDraft.date_from} onChange={(e) => setFilterDraft({ ...filterDraft, date_from: e.target.value })} />
                                </FinancialField>
                                <FinancialField label="Date To">
                                    <input type="date" className={inputClass} value={filterDraft.date_to} onChange={(e) => setFilterDraft({ ...filterDraft, date_to: e.target.value })} />
                                </FinancialField>
                            </>
                        )}

                        <div className="sm:col-span-2 mt-2"><p className="text-[11px] font-semibold uppercase tracking-wide text-brand">Classification</p></div>
                        <FinancialField label="Status">
                            <select className={inputClass} value={filterDraft.status} onChange={(e) => setFilterDraft({ ...filterDraft, status: e.target.value })}>
                                <option value="">All statuses</option>
                                {filterOptions.statuses.map((status) => <option key={status} value={status}>{status}</option>)}
                            </select>
                        </FinancialField>
                        <FinancialField label="Waived">
                            <select className={inputClass} value={filterDraft.waived} onChange={(e) => setFilterDraft({ ...filterDraft, waived: e.target.value })}>
                                <option value="">All</option>
                                <option value="1">Waived</option>
                                <option value="0">Not waived</option>
                            </select>
                        </FinancialField>
                        <FinancialField label="Certificate Link">
                            <select className={inputClass} value={filterDraft.certificate} onChange={(e) => setFilterDraft({ ...filterDraft, certificate: e.target.value })}>
                                <option value="">All</option>
                                <option value="1">Linked</option>
                                <option value="0">Unlinked</option>
                            </select>
                        </FinancialField>
                        <FinancialField label="Certificate Type">
                            <select className={inputClass} value={filterDraft.certificate_id} onChange={(e) => setFilterDraft({ ...filterDraft, certificate_id: e.target.value ? Number(e.target.value) : '' })}>
                                <option value="">All certificates</option>
                                {filterOptions.certificates.map((certificate) => <option key={certificate.value} value={certificate.value}>{certificate.label}</option>)}
                            </select>
                        </FinancialField>
                        <FinancialField label="Income Source">
                            <select className={inputClass} value={filterDraft.income_source} onChange={(e) => setFilterDraft({ ...filterDraft, income_source: e.target.value })}>
                                <option value="">All income sources</option>
                                {filterOptions.income_sources.map((source) => <option key={source.value} value={source.value}>{source.label}</option>)}
                            </select>
                        </FinancialField>
                    </FilterPopup>

                    {activeTab === 'all' ? (
                        <AllCollectionsTab
                            rows={rows}
                            collections={collections}
                            openCreate={() => setCreateOpen(true)}
                            openEdit={openEdit}
                            openView={viewCollection}
                            verify={verify}
                            openVoid={(record) => {
                                setVoiding(record);
                                voidForm.reset();
                            }}
                            canVoid={canVoid}
                        />
                    ) : null}

                    {activeTab === 'certificates' ? (
                        <CertificatesTab
                            data={certificateData}
                            loading={busy || drilldownLoading}
                            onOpenType={openCertificateType}
                            onReportPreview={() => void openReportPreview(certificateReportKind())}
                            onReportPrint={() => void directPrintReport(certificateReportKind())}
                            onReportPdf={() => void downloadReportPdf(certificateReportKind())}
                            onReportExcel={() => exportReportExcel(certificateReportKind())}
                            reportLoading={reportLoading}
                            certificateOptions={filterOptions.certificates}
                            selectedCertificateId={filterForm.certificate_id}
                            onCertificateTypeChange={(value) => {
                                const next = { ...filterForm, certificate_id: value };
                                setFilterForm(next);
                                navigate(activeTab, { certificate_id: value });
                            }}
                        />
                    ) : null}

                    {activeTab === 'income_sources' ? (
                        <IncomeSourcesTab
                            data={incomeSourceData}
                            loading={busy || drilldownLoading}
                            onOpenSource={openIncomeSource}
                        />
                    ) : null}

                    {activeTab === 'analytics' ? (
                        <AnalyticsTab analytics={analytics} />
                    ) : null}

                    {createOpen ? (
                        <AppModal
                            title="New Collection"
                            description="Encode a non-certificate collection."
                            onClose={() => {
                                createForm.reset();
                                setCreateOpen(false);
                            }}
                            footer={
                                <>
                                    <FinancialActionButton
                                        variant="secondary"
                                        onClick={() => {
                                            createForm.reset();
                                            setCreateOpen(false);
                                        }}
                                    >
                                        Cancel
                                    </FinancialActionButton>
                                    <FinancialActionButton
                                        type="submit"
                                        form="collection-create-form"
                                        disabled={createForm.processing}
                                    >
                                        Save
                                    </FinancialActionButton>
                                </>
                            }
                        >
                            <CollectionForm
                                id="collection-create-form"
                                form={createForm}
                                onSubmit={submitCreate}
                            />
                        </AppModal>
                    ) : null}

                    {editing ? (
                        <AppModal
                            title="Edit Collection"
                            description="Only pending manual collections can be edited."
                            onClose={() => setEditing(null)}
                            footer={
                                <>
                                    <FinancialActionButton
                                        variant="secondary"
                                        onClick={() => setEditing(null)}
                                    >
                                        Cancel
                                    </FinancialActionButton>
                                    <FinancialActionButton
                                        type="submit"
                                        form="collection-edit-form"
                                        disabled={editForm.processing}
                                    >
                                        Save
                                    </FinancialActionButton>
                                </>
                            }
                        >
                            <CollectionForm
                                id="collection-edit-form"
                                form={editForm}
                                onSubmit={submitEdit}
                            />
                        </AppModal>
                    ) : null}

                    {voiding ? (
                        <AppModal
                            title="Void Collection"
                            description={
                                voiding.or_number
                                    ? `OR ${voiding.or_number}`
                                    : 'Waived collection'
                            }
                            onClose={() => setVoiding(null)}
                            footer={
                                <>
                                    <FinancialActionButton
                                        variant="secondary"
                                        onClick={() => setVoiding(null)}
                                    >
                                        Cancel
                                    </FinancialActionButton>
                                    <FinancialActionButton
                                        type="submit"
                                        form="collection-void-form"
                                        variant="danger"
                                        disabled={voidForm.processing}
                                    >
                                        Void
                                    </FinancialActionButton>
                                </>
                            }
                        >
                            <form
                                id="collection-void-form"
                                onSubmit={submitVoid}
                                className="space-y-4"
                            >
                                <FinancialField
                                    label="Void reason"
                                    required
                                    error={voidForm.errors.void_reason}
                                >
                                    <textarea
                                        className={inputClass}
                                        rows={3}
                                        value={voidForm.data.void_reason}
                                        onChange={(event) =>
                                            voidForm.setData(
                                                'void_reason',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </FinancialField>
                            </form>
                        </AppModal>
                    ) : null}

                    {drilldown ? (
                        <DrilldownModal
                            drilldown={drilldown}
                            onClose={() => setDrilldown(null)}
                            onView={viewCollection}
                            onReportPreview={(type) => void openReportPreview({ type: type.key, label: type.label })}
                            onReportPrint={(type) => void directPrintReport({ type: type.key, label: type.label })}
                            onReportPdf={(type) => void downloadReportPdf({ type: type.key, label: type.label })}
                            onReportExcel={(type) => exportReportExcel({ type: type.key, label: type.label })}
                            reportLoading={reportLoading}
                        />
                    ) : null}

                    {viewing ? (
                        <CollectionDetailModal
                            record={viewing}
                            details={collectionDetails}
                            onClose={() => {
                                setViewing(null);
                                setCollectionDetails(null);
                            }}
                        />
                    ) : null}

                    {reportPreviewOpen ? (
                        <CertificateReportPreviewModal
                            report={reportData}
                            loading={reportLoading}
                            error={reportError}
                            onClose={() => { setReportPreviewOpen(false); setReportError(null); }}
                            onPrint={() => window.print()}
                            onDownloadPdf={() => void downloadReportPdf(reportKind)}
                            onExportExcel={() => exportReportExcel(reportKind)}
                            printRef={reportPrintRef}
                        />
                    ) : null}
                </div>
            </AdminLayout>
        </>
    );
}

function CertificateReportPreviewModal({
    report,
    loading,
    error,
    onClose,
    onPrint,
    onDownloadPdf,
    onExportExcel,
    printRef,
}: {
    report: any;
    loading: boolean;
    error: string | null;
    onClose: () => void;
    onPrint: () => void;
    onDownloadPdf: () => void;
    onExportExcel: () => void;
    printRef: React.RefObject<HTMLDivElement | null>;
}) {
    const title = report?.title ?? 'Certificate Collection Report';
    return (
        <div className="fixed inset-0 z-[80] flex items-center justify-center bg-black/40 p-4" onClick={onClose}>
            <div className="max-h-[92vh] w-full max-w-6xl overflow-auto rounded-xl bg-white p-4" onClick={(e) => e.stopPropagation()}>
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 className="text-sm font-semibold text-ink-strong">{title} - Print Preview</h3>
                        <p className="text-xs text-ink-muted">Preview respects the currently applied Collection filters.</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <button type="button" onClick={onPrint} disabled={loading || !report} className="border-line rounded border px-3 py-1.5 text-xs disabled:opacity-50">Direct Print</button>
                        <button type="button" onClick={onDownloadPdf} disabled={loading || !report} className="border-line rounded border px-3 py-1.5 text-xs disabled:opacity-50">Download PDF</button>
                        <button type="button" onClick={onExportExcel} className="border-line rounded border px-3 py-1.5 text-xs">Export Excel</button>
                        <button type="button" onClick={onClose} className="border-line rounded border px-3 py-1.5 text-xs">Close</button>
                    </div>
                </div>
                {loading && <p className="text-xs text-ink-muted">Loading report...</p>}
                {error && <p className="text-xs text-red-700">{error}</p>}
                <style>{`@page { size: A4 landscape; margin: 12mm; } @media print { html, body { background: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; } body * { visibility: hidden !important; } #certificate-collection-report-print, #certificate-collection-report-print * { visibility: visible !important; } #certificate-collection-report-print { position: absolute; left: 0; top: 0; width: 100% !important; margin: 0 !important; padding: 0 !important; box-shadow: none !important; } table { width: 100%; border-collapse: collapse; } thead { display: table-header-group; } tr, td, th { break-inside: avoid; page-break-inside: avoid; } }`}</style>
                <div className="overflow-auto rounded-lg border bg-[#f8f8f8] p-3 print:border-0 print:p-0">
                    <div id="certificate-collection-report-print" ref={printRef} className="mx-auto bg-white p-6 text-black shadow print:shadow-none" style={{ width: '297mm', minHeight: '210mm' }}>
                        {report ? (
                            <div>
                                <div className="mb-4 border-b pb-3">
                                    <p className="text-xs uppercase tracking-wide text-gray-500">{report.barangay?.name ? `Barangay ${report.barangay.name}` : 'Barangay'}</p>
                                    <h2 className="text-xl font-semibold">{report.title}</h2>
                                    <p className="text-sm text-gray-600">{report.period_label}{report.certificate_type_filter ? ` | ${report.certificate_type_filter}` : ''}</p>
                                    <p className="text-xs text-gray-500">Generated: {report.generated_at_display}</p>
                                </div>
                                {(report.sections ?? []).map((section: any, idx: number) => (
                                    <div key={idx} className="mb-5">
                                        <h4 className="mb-2 text-sm font-semibold">{section.title}</h4>
                                        <table className="w-full text-left text-xs">
                                            <thead>
                                                <tr className="border-b border-gray-300">
                                                    {(section.columns ?? []).map((col: string) => <th key={col} className="px-2 py-1.5 font-medium">{col}</th>)}
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {(section.rows ?? []).length === 0 ? (
                                                    <tr><td colSpan={Math.max(1, (section.columns ?? []).length)} className="px-2 py-6 text-center text-gray-500">No records found for the selected filters.</td></tr>
                                                ) : (section.rows ?? []).map((row: any[], rIdx: number) => (
                                                    <tr key={rIdx} className="border-b border-gray-200">
                                                        {row.map((cell: any, cIdx: number) => <td key={cIdx} className="px-2 py-1.5 align-top">{String(cell ?? '')}</td>)}
                                                    </tr>
                                                ))}
                                                {section.totals ? (
                                                    <tr className="border-t-2 border-gray-400 font-semibold">
                                                        {section.totals.map((cell: any, cIdx: number) => <td key={cIdx} className="px-2 py-1.5">{String(cell ?? '')}</td>)}
                                                    </tr>
                                                ) : null}
                                            </tbody>
                                        </table>
                                    </div>
                                ))}
                                {(report.notes ?? []).length > 0 && (
                                    <div className="mt-4 border-t pt-3 text-[11px] text-gray-600">
                                        {report.notes.map((note: string, i: number) => <p key={i}>- {note}</p>)}
                                    </div>
                                )}
                            </div>
                        ) : !loading ? <p className="text-sm text-gray-500">No report data available.</p> : null}
                    </div>
                </div>
            </div>
        </div>
    );
}

function AllCollectionsTab({
    rows,
    collections,
    openCreate,
    openEdit,
    openView,
    verify,
    openVoid,
    canVoid,
}: {
    rows: CollectionRecord[];
    collections: CollectionPageProps['collections'];
    openCreate: () => void;
    openEdit: (record: CollectionRecord) => void;
    openView: (record: CollectionRecord) => void;
    verify: (record: CollectionRecord) => void;
    openVoid: (record: CollectionRecord) => void;
    canVoid: (record: CollectionRecord) => boolean;
}) {
    return (
        <FinancialSection
            id="all-collections"
            title="All Collections"
            description="Search, filter, and review saved collections."
        >
            <div className="flex justify-end">
                <FinancialActionButton onClick={openCreate}>
                    <FilePlus2 className="size-4" />
                    New Collection
                </FinancialActionButton>
            </div>

            <FinancialTableShell>
                <table className="text-ink-muted w-full min-w-[900px] text-left text-sm">
                    <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                        <tr>
                            <th className="px-5 py-3">Collection</th>
                            <th className="px-5 py-3">Date Received</th>
                            <th className="px-5 py-3 text-right">Amount</th>
                            <th className="px-5 py-3">Status</th>
                            <th className="px-5 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody className="divide-line-soft divide-y">
                        {rows.length === 0 ? (
                            <FinancialEmptyTableRow
                                colSpan={5}
                                title="No collection records found"
                                description="Add a collection or adjust the active filters."
                            />
                        ) : (
                            rows.map((record) => (
                                <tr key={record.id} className="bg-white">
                                    <td className="px-5 py-3">
                                        <div className="text-ink-strong font-semibold">
                                            {record.collection_type}
                                        </div>
                                        <div className="text-ink-faint mt-1 text-xs">
                                            {record.or_number ?? 'No OR'}
                                            {' · '}
                                            {incomeCategory(record)}
                                            {' · '}
                                            {record.source_module ===
                                            'certificate'
                                                ? 'Automatic'
                                                : 'Manual'}
                                        </div>
                                    </td>
                                    <td className="px-5 py-3">
                                        {formatDate(record.collection_date)}
                                    </td>
                                    <td className="tnum px-5 py-3 text-right">
                                        {formatCurrency(record.amount)}
                                    </td>
                                    <td className="px-5 py-3">
                                        <FinancialStatusBadge
                                            tone={statusTone(record.status)}
                                        >
                                            {record.status}
                                        </FinancialStatusBadge>
                                    </td>
                                    <td className="px-5 py-3">
                                        <div className="flex flex-wrap gap-3">
                                            <button
                                                type="button"
                                                onClick={() => openView(record)}
                                                className="text-brand-deep text-xs font-semibold underline"
                                            >
                                                View
                                            </button>
                                            {record.status === 'Pending' &&
                                            record.source_module ===
                                                'manual' ? (
                                                <>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            openEdit(record)
                                                        }
                                                        className="text-brand-deep text-xs font-semibold underline"
                                                    >
                                                        Edit
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            verify(record)
                                                        }
                                                        className="text-brand-deep text-xs font-semibold underline"
                                                    >
                                                        Verify
                                                    </button>
                                                </>
                                            ) : null}
                                            {record.status !== 'Voided' &&
                                            canVoid(record) ? (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        openVoid(record)
                                                    }
                                                    className="text-destructive text-xs font-semibold underline"
                                                >
                                                    Void
                                                </button>
                                            ) : null}
                                        </div>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </FinancialTableShell>

            {collections ? (
                <Pagination paginator={collections} label="Collection" />
            ) : null}
        </FinancialSection>
    );
}

function CertificatesTab({
    data,
    loading,
    onOpenType,
    onReportPreview,
    onReportPrint,
    onReportPdf,
    onReportExcel,
    reportLoading,
    certificateOptions,
    selectedCertificateId,
    onCertificateTypeChange,
}: {
    data: CertificateCollectionData | null;
    loading: boolean;
    onOpenType: (type: CertificateRevenueType) => void;
    onReportPreview: () => void;
    onReportPrint: () => void;
    onReportPdf: () => void;
    onReportExcel: () => void;
    reportLoading: boolean;
    certificateOptions: Array<{ value: number | string; label: string }>;
    selectedCertificateId: number | '' | string;
    onCertificateTypeChange: (value: number | '') => void;
}) {
    const [reportMenuOpen, setReportMenuOpen] = useState(false);
    if (!data) {
        return (
            <FinancialEmptyState
                title="Certificate data is unavailable"
                description="Switch tabs again to reload certificate revenue."
            />
        );
    }

    const runReport = (action: 'preview' | 'print' | 'pdf' | 'excel') => {
        setReportMenuOpen(false);
        if (action === 'preview') onReportPreview();
        if (action === 'print') onReportPrint();
        if (action === 'pdf') onReportPdf();
        if (action === 'excel') onReportExcel();
    };

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <FinancialMetric
                    label="Total Certificate Revenue"
                    value={formatCurrency(data.revenue)}
                    hint="Confirmed and eligible payments."
                    icon={CircleDollarSign}
                />
                <FinancialMetric
                    label="Paid Certificates"
                    value={String(data.paid_count)}
                    hint="Verified payment transactions."
                    icon={BadgeCheck}
                />
                <FinancialMetric
                    label="Free / Waived Certificates"
                    value={String(data.free_waived_count)}
                    hint="Recorded with zero revenue."
                    icon={ShieldCheck}
                />
                <FinancialMetric
                    label="Pending Payments"
                    value={String(data.pending_payments.length)}
                    hint="Fee-bearing requests awaiting confirmation."
                    icon={ClipboardCheck}
                />
            </div>

            <FinancialSection
                id="revenue-per-certificate-type"
                title="Revenue per Certificate Type"
                description="Open a certificate type to review its actual transactions."
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <label className="text-xs font-medium text-ink-muted">
                            Certificate Type
                            <select
                                className="ml-2 rounded-lg border border-line-soft bg-white px-2 py-1.5 text-xs text-ink"
                                value={selectedCertificateId === '' ? '' : String(selectedCertificateId)}
                                onChange={(e) => onCertificateTypeChange(e.target.value ? Number(e.target.value) : '')}
                            >
                                <option value="">All Certificate Types</option>
                                {certificateOptions.map((opt) => (
                                    <option key={String(opt.value)} value={String(opt.value)}>{opt.label}</option>
                                ))}
                            </select>
                        </label>
                        <div className="relative">
                            <button type="button" disabled={reportLoading} onClick={() => setReportMenuOpen((v) => !v)} className="border-line rounded-lg border bg-white px-3 py-1.5 text-xs font-medium text-ink hover:bg-canvas disabled:opacity-60">
                                {reportLoading ? 'Loading...' : 'Generate Report ▾'}
                            </button>
                            {reportMenuOpen ? (
                                <div className="absolute right-0 z-20 mt-1 w-44 rounded-lg border border-line-soft bg-white py-1 shadow-lg">
                                    <button type="button" onClick={() => runReport('preview')} className="block w-full px-3 py-2 text-left text-xs hover:bg-canvas">Print Preview</button>
                                    <button type="button" onClick={() => runReport('print')} className="block w-full px-3 py-2 text-left text-xs hover:bg-canvas">Direct Print</button>
                                    <button type="button" onClick={() => runReport('pdf')} className="block w-full px-3 py-2 text-left text-xs hover:bg-canvas">Download PDF</button>
                                    <button type="button" onClick={() => runReport('excel')} className="block w-full px-3 py-2 text-left text-xs hover:bg-canvas">Export Excel</button>
                                </div>
                            ) : null}
                        </div>
                    </div>
                }
            >
                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[900px] text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="px-5 py-3">Certificate Type</th>
                                <th className="px-5 py-3 text-right">Paid</th>
                                <th className="px-5 py-3 text-right">
                                    Free / Waived
                                </th>
                                <th className="px-5 py-3 text-right">
                                    Total Revenue
                                </th>
                                <th className="px-5 py-3">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {data.types.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={5}
                                    title="No certificate revenue found"
                                    description="Adjust the period or filters to see certificate collections."
                                />
                            ) : (
                                <>
                                    {data.types.map((type) => (
                                        <tr key={type.key} className="bg-white">
                                            <td className="text-ink-strong px-5 py-3 font-medium">
                                                {type.label}
                                            </td>
                                            <td className="tnum px-5 py-3 text-right">
                                                {type.paid_count}
                                            </td>
                                            <td className="tnum px-5 py-3 text-right">
                                                {type.free_waived_count}
                                            </td>
                                            <td className="tnum px-5 py-3 text-right">
                                                {formatCurrency(
                                                    type.paid_amount,
                                                )}
                                            </td>
                                            <td className="px-5 py-3">
                                                <button
                                                    type="button"
                                                    disabled={loading}
                                                    onClick={() =>
                                                        onOpenType(type)
                                                    }
                                                    className="text-brand-deep text-xs font-semibold underline disabled:opacity-60"
                                                >
                                                    View
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                    <tr className="bg-canvas font-semibold">
                                        <td className="px-5 py-3">
                                            Grand Total
                                        </td>
                                        <td className="tnum px-5 py-3 text-right">
                                            {data.types.reduce(
                                                (sum, type) =>
                                                    sum + type.paid_count,
                                                0,
                                            )}
                                        </td>
                                        <td className="tnum px-5 py-3 text-right">
                                            {data.types.reduce(
                                                (sum, type) =>
                                                    sum +
                                                    type.free_waived_count,
                                                0,
                                            )}
                                        </td>
                                        <td className="tnum px-5 py-3 text-right">
                                            {formatCurrency(
                                                data.types.reduce(
                                                    (sum, type) =>
                                                        sum + type.paid_amount,
                                                    0,
                                                ),
                                            )}
                                        </td>
                                        <td className="px-5 py-3" />
                                    </tr>
                                </>
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>
            </FinancialSection>

            <FinancialSection
                id="pending-certificate-payments"
                title="Pending Certificate Payments"
                description="Informational queue from certificate requests awaiting Clerk confirmation."
            >
                {data.pending_payments.length === 0 ? (
                    <FinancialEmptyState
                        title="No pending fee-bearing requests"
                        description="Certificate requests requiring payment will appear here."
                    />
                ) : (
                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {data.pending_payments.map((certificate) => (
                            <div
                                key={certificate.id}
                                className="border-brand-muted bg-brand-soft rounded-xl border p-4"
                            >
                                <div className="flex items-center justify-between gap-3">
                                    <p className="text-brand-deep text-sm font-semibold">
                                        {certificate.reference}
                                    </p>
                                    <FinancialStatusBadge tone="warning">
                                        {certificate.status}
                                    </FinancialStatusBadge>
                                </div>
                                <p className="text-brand-deep mt-2 text-sm">
                                    {certificate.certificate_name}
                                </p>
                                <p className="text-ink-muted mt-1 text-xs">
                                    {certificate.payee_name}
                                </p>
                                <p className="tnum text-brand-deep mt-2 text-lg font-semibold">
                                    {formatCurrency(certificate.amount)}
                                </p>
                            </div>
                        ))}
                    </div>
                )}
            </FinancialSection>

            {(data.reconciliation_needed?.length ?? 0) > 0 ? (
                <FinancialSection
                    id="certificate-reconciliation-needed"
                    title="Historical Reconciliation Needed"
                    description="Issued fee-bearing requests with no verified collection/payment confirmation. These are excluded from collectible pending payments and require authorized reconciliation with authoritative evidence. No amounts are fabricated."
                >
                    <div className="overflow-x-auto rounded-xl border border-red-200 bg-red-50/30">
                        <table className="w-full min-w-[720px] text-left text-sm">
                            <thead className="bg-red-50 text-red-900">
                                <tr>
                                    <th className="px-4 py-3 font-medium">Reference</th>
                                    <th className="px-4 py-3 font-medium">Resident</th>
                                    <th className="px-4 py-3 font-medium">Certificate</th>
                                    <th className="px-4 py-3 font-medium">Issuance</th>
                                    <th className="px-4 py-3 font-medium">Amount</th>
                                    <th className="px-4 py-3 font-medium">Reason</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-red-100">
                                {data.reconciliation_needed?.map((item) => (
                                    <tr key={item.id}>
                                        <td className="px-4 py-3 font-medium text-red-900">{item.reference}</td>
                                        <td className="px-4 py-3">{item.payee_name}</td>
                                        <td className="px-4 py-3">{item.certificate_name}</td>
                                        <td className="px-4 py-3 text-xs text-[#4d5963]">
                                            {item.issuance_reference ?? '—'}
                                            {item.issuance_control_no ? ` / ${item.issuance_control_no}` : ''}
                                            {item.issued_at ? ` / ${item.issued_at}` : ''}
                                        </td>
                                        <td className="tnum px-4 py-3">{formatCurrency(item.amount)}</td>
                                        <td className="px-4 py-3 text-xs text-red-800">{item.reason}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </FinancialSection>
            ) : null}
        </div>
    );
}

function IncomeSourcesTab({
    data,
    loading,
    onOpenSource,
}: {
    data: IncomeSourceData | null;
    loading: boolean;
    onOpenSource: (source: IncomeSourceSummary) => void;
}) {
    if (!data) {
        return (
            <FinancialEmptyState
                title="Income source data is unavailable"
                description="Switch tabs again to reload income sources."
            />
        );
    }

    return (
        <FinancialSection
            id="income-sources"
            title="Income Sources"
            description="Verified collections grouped by their actual income source."
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <FinancialMetric
                    label="Total Actual Income"
                    value={formatCurrency(data.total_amount)}
                    hint="Verified, non-voided collections."
                    icon={CircleDollarSign}
                />
                <FinancialMetric
                    label="Verified Transactions"
                    value={String(data.total_count)}
                    hint="Transactions counted in actual income."
                    icon={BadgeCheck}
                />
            </div>

            <div className="border-line-soft mt-5 rounded-xl border bg-white p-4">
                <h3 className="text-ink-strong mb-3 text-sm font-semibold">
                    Income source breakdown
                </h3>
                {data.sources.length === 0 ? (
                    <FinancialEmptyState
                        title="No income sources found"
                        description="Adjust the period or filters to see grouped income."
                    />
                ) : (
                    <div className="space-y-3">
                        {data.sources.map((source) => (
                            <div key={source.key}>
                                <div className="mb-1 flex items-center justify-between gap-3 text-sm">
                                    <span className="text-ink-strong font-medium">
                                        {source.label}
                                    </span>
                                    <span className="tnum text-ink-muted">
                                        {formatCurrency(source.amount)}
                                        {' · '}
                                        {source.percentage}%
                                    </span>
                                </div>
                                <div className="bg-canvas h-2 overflow-hidden rounded-full">
                                    <div
                                        className="bg-brand h-full rounded-full"
                                        style={{
                                            width: `${Math.min(source.percentage, 100)}%`,
                                        }}
                                    />
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            <div className="mt-5">
                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[700px] text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="px-5 py-3">Income Source</th>
                                <th className="px-5 py-3 text-right">
                                    Verified Transactions
                                </th>
                                <th className="px-5 py-3 text-right">
                                    Total Amount
                                </th>
                                <th className="px-5 py-3 text-right">Share</th>
                                <th className="px-5 py-3">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {data.sources.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={5}
                                    title="No income sources found"
                                    description="Adjust the period or filters to see grouped income."
                                />
                            ) : (
                                <>
                                    {data.sources.map((source) => (
                                        <tr
                                            key={source.key}
                                            className="bg-white"
                                        >
                                            <td className="text-ink-strong px-5 py-3 font-medium">
                                                {source.label}
                                            </td>
                                            <td className="tnum px-5 py-3 text-right">
                                                {source.transaction_count}
                                            </td>
                                            <td className="tnum px-5 py-3 text-right">
                                                {formatCurrency(source.amount)}
                                            </td>
                                            <td className="tnum px-5 py-3 text-right">
                                                {source.percentage}%
                                            </td>
                                            <td className="px-5 py-3">
                                                <button
                                                    type="button"
                                                    disabled={loading}
                                                    onClick={() =>
                                                        onOpenSource(source)
                                                    }
                                                    className="text-brand-deep text-xs font-semibold underline disabled:opacity-60"
                                                >
                                                    View
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                    <tr className="bg-canvas font-semibold">
                                        <td className="px-5 py-3">
                                            Grand Total
                                        </td>
                                        <td className="tnum px-5 py-3 text-right">
                                            {data.total_count}
                                        </td>
                                        <td className="tnum px-5 py-3 text-right">
                                            {formatCurrency(data.total_amount)}
                                        </td>
                                        <td className="tnum px-5 py-3 text-right">
                                            100%
                                        </td>
                                        <td className="px-5 py-3" />
                                    </tr>
                                </>
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>
            </div>
        </FinancialSection>
    );
}

function AnalyticsTab({
    analytics,
}: {
    analytics: CollectionPageProps['analytics'];
}) {
    if (!analytics) {
        return (
            <FinancialEmptyState
                title="Analytics data is unavailable"
                description="Switch tabs again to reload analytics."
            />
        );
    }

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <FinancialMetric
                    label="Actual Collections"
                    value={formatCurrency(analytics.totals.amount)}
                    hint={`${analytics.date_from} to ${analytics.date_to}`}
                    icon={CircleDollarSign}
                />
                <FinancialMetric
                    label="Verified Transactions"
                    value={String(analytics.totals.paid_count)}
                    hint="Eligible paid collections."
                    icon={BadgeCheck}
                />
                <FinancialMetric
                    label="Free / Waived"
                    value={String(analytics.totals.waived_count)}
                    hint="Recorded with zero revenue."
                    icon={ShieldCheck}
                />
                <FinancialMetric
                    label="Voided"
                    value={String(analytics.totals.voided_count)}
                    hint="Preserved with void reason."
                    icon={ClipboardCheck}
                />
            </div>

            <FinancialSection
                id="collection-trends"
                title="Collection Trends"
                description={`${periodLabels[analytics.period] ?? analytics.period} amounts in ${analytics.timezone}.`}
            >
                {analytics.comparison ? (
                    <div className="border-brand-muted bg-brand-soft mb-4 rounded-xl border p-4 text-sm">
                        <span className="text-brand-deep font-semibold">
                            Previous period:{' '}
                            {formatCurrency(analytics.comparison.amount)}
                        </span>
                        {' · '}
                        <span className="text-ink-muted">
                            Change:{' '}
                            {formatCurrency(analytics.comparison.change_amount)}
                            {analytics.comparison.change_percentage !== null
                                ? ` (${analytics.comparison.change_percentage}%)`
                                : ''}
                        </span>
                    </div>
                ) : null}

                {analytics.trend.length === 0 ? (
                    <FinancialEmptyState
                        title="No trend data"
                        description="Adjust the reporting period to see collection trends."
                    />
                ) : (
                    <div className="max-h-96 overflow-y-auto">
                        <table className="text-ink-muted w-full text-left text-sm">
                            <thead className="text-ink-muted sticky top-0 bg-white text-xs font-semibold tracking-wide uppercase">
                                <tr>
                                    <th className="py-2 pr-3">Period</th>
                                    <th className="py-2 pr-3 text-right">
                                        Transactions
                                    </th>
                                    <th className="py-2 text-right">Amount</th>
                                </tr>
                            </thead>
                            <tbody className="divide-line-soft divide-y">
                                {analytics.trend.map((entry) => (
                                    <tr key={entry.key}>
                                        <td className="text-ink-strong py-2 pr-3 font-medium">
                                            {entry.label}
                                        </td>
                                        <td className="tnum py-2 pr-3 text-right">
                                            {entry.count}
                                        </td>
                                        <td className="tnum py-2 text-right">
                                            {formatCurrency(entry.amount)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </FinancialSection>

            <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
                <FinancialSection
                    id="analytics-by-source"
                    title="Revenue by Income Source"
                    description="Actual income only."
                >
                    <FinancialTableShell>
                        <table className="text-ink-muted w-full text-left text-sm">
                            <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                                <tr>
                                    <th className="px-4 py-3">Source</th>
                                    <th className="px-4 py-3 text-right">
                                        Amount
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        Share
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-line-soft divide-y">
                                {analytics.by_income_source.sources.length ===
                                0 ? (
                                    <FinancialEmptyTableRow
                                        colSpan={3}
                                        title="No source data"
                                        description="No eligible collections in this period."
                                    />
                                ) : (
                                    analytics.by_income_source.sources.map(
                                        (source) => (
                                            <tr
                                                key={source.key}
                                                className="bg-white"
                                            >
                                                <td className="px-4 py-2">
                                                    {source.label}
                                                </td>
                                                <td className="tnum px-4 py-2 text-right">
                                                    {formatCurrency(
                                                        source.amount,
                                                    )}
                                                </td>
                                                <td className="tnum px-4 py-2 text-right">
                                                    {source.percentage}%
                                                </td>
                                            </tr>
                                        ),
                                    )
                                )}
                            </tbody>
                        </table>
                    </FinancialTableShell>
                </FinancialSection>

                <FinancialSection
                    id="analytics-by-type"
                    title="Revenue by Collection Type"
                    description="Grouped from saved collection records."
                >
                    <FinancialTableShell>
                        <table className="text-ink-muted w-full text-left text-sm">
                            <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                                <tr>
                                    <th className="px-4 py-3">Type</th>
                                    <th className="px-4 py-3 text-right">
                                        Count
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        Amount
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-line-soft divide-y">
                                {analytics.by_certificate_type.length === 0 ? (
                                    <FinancialEmptyTableRow
                                        colSpan={3}
                                        title="No type data"
                                        description="No eligible collections in this period."
                                    />
                                ) : (
                                    analytics.by_certificate_type.map(
                                        (type) => (
                                            <tr
                                                key={type.key}
                                                className="bg-white"
                                            >
                                                <td className="px-4 py-2">
                                                    {type.label}
                                                </td>
                                                <td className="tnum px-4 py-2 text-right">
                                                    {type.count}
                                                </td>
                                                <td className="tnum px-4 py-2 text-right">
                                                    {formatCurrency(
                                                        type.amount,
                                                    )}
                                                </td>
                                            </tr>
                                        ),
                                    )
                                )}
                            </tbody>
                        </table>
                    </FinancialTableShell>
                </FinancialSection>
            </div>

            <FinancialSection
                id="analytics-collection-modes"
                title="Manual and Automatic Collections"
                description="How collections were recorded."
            >
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <FinancialMetric
                        label="Manual"
                        value={formatCurrency(
                            analytics.collection_mode.manual.amount,
                        )}
                        hint={`${analytics.collection_mode.manual.transaction_count} verified transactions.`}
                        icon={FilePlus2}
                    />
                    <FinancialMetric
                        label="Automatic"
                        value={formatCurrency(
                            analytics.collection_mode.automatic.amount,
                        )}
                        hint={`${analytics.collection_mode.automatic.transaction_count} Clerk confirmations.`}
                        icon={Receipt}
                    />
                </div>
            </FinancialSection>
        </div>
    );
}

function AppModal({
    title,
    description,
    crumbs = [],
    onBack,
    onClose,
    footer,
    children,
    wide = false,
    top = false,
}: {
    title: string;
    description: string;
    crumbs?: ProfileCrumb[];
    onBack?: () => void;
    onClose: () => void;
    footer?: ReactNode;
    children: ReactNode;
    wide?: boolean;
    top?: boolean;
}) {
    return (
        <div
            className={`fixed inset-0 flex items-start justify-center overflow-y-auto p-4 sm:p-8 ${
                top ? 'bg-ink-strong/50 z-[60]' : 'bg-ink-strong/40 z-50'
            }`}
        >
            <div
                role="dialog"
                aria-modal="true"
                className={`border-line-soft flex max-h-[92vh] w-full flex-col overflow-hidden rounded-2xl border bg-white shadow-xl ${
                    wide ? 'max-w-5xl' : 'max-w-2xl'
                }`}
            >
                <ProfileModalHeader
                    title={title}
                    description={description}
                    crumbs={crumbs}
                    onBack={onBack}
                    onClose={onClose}
                    showBack={onBack !== undefined}
                />
                <div className="min-h-0 flex-1 overflow-y-auto p-5">
                    {children}
                </div>
                {footer ? (
                    <div className="border-line-soft bg-white px-5 py-4">
                        <div className="flex justify-end gap-2">{footer}</div>
                    </div>
                ) : null}
            </div>
        </div>
    );
}

function CollectionForm({
    id,
    form,
    onSubmit,
}: {
    id: string;
    form: ReturnType<typeof useForm<CollectionFormData>>;
    onSubmit: (event: FormEvent<HTMLFormElement>) => void;
}) {
    return (
        <form
            id={id}
            onSubmit={onSubmit}
            className="grid grid-cols-1 gap-4 sm:grid-cols-2"
        >
            <FinancialField
                label="Collection date"
                required
                error={form.errors.collection_date}
            >
                <input
                    type="date"
                    className={inputClass}
                    value={form.data.collection_date}
                    onChange={(event) =>
                        form.setData('collection_date', event.target.value)
                    }
                />
            </FinancialField>
            <FinancialField
                label="Collection type / income source"
                required
                error={form.errors.collection_type}
            >
                <input
                    className={inputClass}
                    value={form.data.collection_type}
                    onChange={(event) =>
                        form.setData('collection_type', event.target.value)
                    }
                />
            </FinancialField>
            <FinancialField
                label="OR number / transaction reference"
                required={!form.data.is_waived}
                error={form.errors.or_number}
                hint="Required unless the collection is waived."
            >
                <input
                    className={inputClass}
                    value={form.data.or_number}
                    onChange={(event) =>
                        form.setData('or_number', event.target.value)
                    }
                />
            </FinancialField>
            <FinancialField
                label="Payee / source of funds"
                required
                error={form.errors.payee_name}
            >
                <input
                    className={inputClass}
                    value={form.data.payee_name}
                    onChange={(event) =>
                        form.setData('payee_name', event.target.value)
                    }
                />
            </FinancialField>
            <FinancialField label="Amount" required error={form.errors.amount}>
                <input
                    className={inputClass}
                    inputMode="decimal"
                    value={form.data.amount}
                    onChange={(event) =>
                        form.setData('amount', event.target.value)
                    }
                />
            </FinancialField>
            <label className="text-ink-strong flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={form.data.is_waived}
                    onChange={(event) => {
                        const isWaived = event.target.checked;
                        form.setData({
                            ...form.data,
                            is_waived: isWaived,
                            amount: isWaived ? '0' : form.data.amount,
                        });
                    }}
                />
                Waived collection
            </label>
            <FinancialField
                label="Waive reason"
                error={form.errors.waive_reason}
                hint="Required when waived."
                required={form.data.is_waived}
            >
                <input
                    className={inputClass}
                    required={form.data.is_waived}
                    value={form.data.waive_reason}
                    onChange={(event) =>
                        form.setData('waive_reason', event.target.value)
                    }
                />
            </FinancialField>
        </form>
    );
}

function CollectionDetailModal({
    record,
    details,
    onClose,
}: {
    record: CollectionRecord;
    details: CollectionDetails | null;
    onClose: () => void;
}) {
    const certificate = details?.certificate ?? null;

    return (
        <AppModal
            title="Collection Details"
            description={
                record.or_number
                    ? `OR ${record.or_number}`
                    : 'Waived collection'
            }
            onClose={onClose}
            wide
            top
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <FinancialMetric
                    label="Amount"
                    value={formatCurrency(record.amount)}
                    hint="Saved collection amount."
                    icon={CircleDollarSign}
                />
                <FinancialMetric
                    label="Status"
                    value={record.status}
                    hint="Current persisted status."
                    icon={ShieldCheck}
                />
                <FinancialMetric
                    label="Date Received"
                    value={formatDate(record.collection_date)}
                    hint="Collection date."
                    icon={ClipboardCheck}
                />
                <FinancialMetric
                    label="Source"
                    value={
                        record.source_module === 'certificate'
                            ? 'Automatic'
                            : 'Manual'
                    }
                    hint={
                        record.source_module === 'certificate'
                            ? 'Clerk confirmation'
                            : 'Encoded manually'
                    }
                    icon={Receipt}
                />
            </div>

            <div className="mt-5 space-y-2 text-sm">
                <p>
                    <span className="text-ink-strong font-semibold">
                        Collection:
                    </span>{' '}
                    {record.collection_type}
                </p>
                <p>
                    <span className="text-ink-strong font-semibold">
                        Payee:
                    </span>{' '}
                    {record.payee_name}
                </p>
                <p>
                    <span className="text-ink-strong font-semibold">
                        Income category:
                    </span>{' '}
                    {incomeCategory(record)}
                </p>
                <p>
                    <span className="text-ink-strong font-semibold">
                        Encoded by:
                    </span>{' '}
                    {record.encoded_by}
                </p>
                <p>
                    <span className="text-ink-strong font-semibold">
                        Verified by:
                    </span>{' '}
                    {record.verified_by ?? 'Not verified'}
                </p>
                {record.is_waived ? (
                    <p>
                        <span className="text-ink-strong font-semibold">
                            Waive reason:
                        </span>{' '}
                        {record.waive_reason}
                    </p>
                ) : null}
                {record.void_reason ? (
                    <p>
                        <span className="text-destructive font-semibold">
                            Void reason:
                        </span>{' '}
                        {record.void_reason}
                    </p>
                ) : null}
            </div>

            {certificate ? (
                <div className="border-line-soft mt-5 rounded-xl border bg-white p-4">
                    <h3 className="text-ink-strong text-sm font-semibold">
                        Certificate payment record
                    </h3>
                    <div className="text-ink-muted mt-3 grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
                        <p>Reference: {certificate.reference}</p>
                        <p>Type: {certificate.certificate_name}</p>
                        <p>Payee: {certificate.payee_name}</p>
                        <p>
                            Assessed fee:{' '}
                            {formatCurrency(certificate.assessed_fee)}
                        </p>
                        <p>
                            Amount paid:{' '}
                            {certificate.amount_paid === null
                                ? 'Not paid'
                                : formatCurrency(certificate.amount_paid)}
                        </p>
                        <p>Status: {certificate.status}</p>
                        <p>
                            Confirmed: {certificate.payment_confirmed_at ?? '—'}
                        </p>
                        <p>Released: {certificate.released_at ?? '—'}</p>
                    </div>
                    {certificate.status_history.length > 0 ? (
                        <div className="mt-4">
                            <h4 className="text-ink-strong text-xs font-semibold uppercase">
                                Status history
                            </h4>
                            <div className="mt-2 space-y-1 text-xs">
                                {certificate.status_history.map(
                                    (history, index) => (
                                        <p
                                            key={`${history.changed_at}-${index}`}
                                        >
                                            {history.changed_at ?? '—'} ·{' '}
                                            {history.new_status} ·{' '}
                                            {history.action}
                                            {history.remarks
                                                ? ` · ${history.remarks}`
                                                : ''}
                                        </p>
                                    ),
                                )}
                            </div>
                        </div>
                    ) : null}
                </div>
            ) : null}
        </AppModal>
    );
}

function DrilldownModal({
    drilldown,
    onClose,
    onView,
    onReportPreview,
    onReportPrint,
    onReportPdf,
    onReportExcel,
    reportLoading,
}: {
    drilldown: Drilldown;
    onClose: () => void;
    onView: (record: CollectionRecord) => void;
    onReportPreview: (type: CertificateRevenueType) => void;
    onReportPrint: (type: CertificateRevenueType) => void;
    onReportPdf: (type: CertificateRevenueType) => void;
    onReportExcel: (type: CertificateRevenueType) => void;
    reportLoading: boolean;
}) {
    const title =
        drilldown.kind === 'certificate'
            ? drilldown.type.label
            : drilldown.source.label;
    const description =
        drilldown.kind === 'certificate'
            ? 'Confirmed collections for this certificate type.'
            : 'Verified collections for this income source.';
    const crumbs: ProfileCrumb[] = [
        {
            id: 'collection',
            label: 'Collection',
            onNavigate: onClose,
        },
        {
            id: drilldown.kind,
            label:
                drilldown.kind === 'certificate'
                    ? 'Certificates'
                    : 'Income Sources',
            onNavigate: onClose,
        },
        {
            id: title,
            label: title,
        },
    ];
    const transactions = drilldown.data.transactions;

    return (
        <AppModal
            title={title}
            description={description}
            crumbs={crumbs}
            onBack={onClose}
            onClose={onClose}
            wide
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <FinancialMetric
                    label="Revenue"
                    value={formatCurrency(
                        drilldown.kind === 'certificate'
                            ? drilldown.type.paid_amount
                            : drilldown.source.amount,
                    )}
                    hint="Actual confirmed or verified amount."
                    icon={CircleDollarSign}
                />
                <FinancialMetric
                    label="Transactions"
                    value={String(transactions.total)}
                    hint="Matching collection records."
                    icon={BadgeCheck}
                />
                {drilldown.kind === 'certificate' ? (
                    <FinancialMetric
                        label="Released / Reversals"
                        value={`${drilldown.type.released_count} / ${formatCurrency(drilldown.type.reversal_amount)}`}
                        hint={drilldown.type.reversal_note}
                        icon={BarChart3}
                    />
                ) : (
                    <FinancialMetric
                        label="Share"
                        value={`${drilldown.source.percentage}%`}
                        hint="Of verified income in this period."
                        icon={TrendingUp}
                    />
                )}
            </div>

            <div className="mt-5">
                {drilldown.kind === 'certificate' ? (
                    <div className="mb-3 flex flex-wrap items-center gap-2">
                        <span className="text-xs font-medium text-ink-muted mr-1">Detailed Report:</span>
                        <button type="button" disabled={reportLoading} onClick={() => onReportPreview(drilldown.type)} className="border-line rounded-lg border bg-white px-3 py-1.5 text-xs font-medium text-ink hover:bg-canvas disabled:opacity-60">{reportLoading ? 'Loading...' : 'Print Preview'}</button>
                        <button type="button" disabled={reportLoading} onClick={() => onReportPrint(drilldown.type)} className="border-line rounded-lg border bg-white px-3 py-1.5 text-xs font-medium text-ink hover:bg-canvas disabled:opacity-60">Direct Print</button>
                        <button type="button" disabled={reportLoading} onClick={() => onReportPdf(drilldown.type)} className="border-line rounded-lg border bg-white px-3 py-1.5 text-xs font-medium text-ink hover:bg-canvas disabled:opacity-60">Download PDF</button>
                        <button type="button" disabled={reportLoading} onClick={() => onReportExcel(drilldown.type)} className="border-line rounded-lg border bg-white px-3 py-1.5 text-xs font-medium text-ink hover:bg-canvas disabled:opacity-60">Export Excel</button>
                    </div>
                ) : null}
                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[700px] text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="px-4 py-3">Collection</th>
                                <th className="px-4 py-3">Date Received</th>
                                <th className="px-4 py-3 text-right">Amount</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {transactions.data.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={5}
                                    title="No matching transactions"
                                    description="Adjust the filters or reporting period."
                                />
                            ) : (
                                transactions.data.map((record) => (
                                    <tr key={record.id} className="bg-white">
                                        <td className="px-4 py-3">
                                            <div className="text-ink-strong font-medium">
                                                {record.collection_type}
                                            </div>
                                            <div className="text-ink-faint text-xs">
                                                {record.or_number ?? 'No OR'}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            {formatDate(record.collection_date)}
                                        </td>
                                        <td className="tnum px-4 py-3 text-right">
                                            {formatCurrency(record.amount)}
                                        </td>
                                        <td className="px-4 py-3">
                                            <FinancialStatusBadge
                                                tone={statusTone(record.status)}
                                            >
                                                {record.status}
                                            </FinancialStatusBadge>
                                        </td>
                                        <td className="px-4 py-3">
                                            <button
                                                type="button"
                                                onClick={() => onView(record)}
                                                className="text-brand-deep text-xs font-semibold underline"
                                            >
                                                View
                                            </button>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>
            </div>

            <div className="text-ink-muted mt-4 flex items-center justify-between text-xs">
                <span>
                    Page {transactions.current_page} of{' '}
                    {Math.max(transactions.last_page, 1)}
                </span>
                <span>{transactions.total} records</span>
            </div>
        </AppModal>
    );
}
