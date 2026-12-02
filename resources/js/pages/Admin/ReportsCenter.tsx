import { Head, router } from '@inertiajs/react';
import {
    type FormEvent,
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { Download, FileText, Printer, Search } from 'lucide-react';

import {
    FinancialActionButton,
    FinancialAlert,
    FinancialField,
    FinancialModal,
} from '@/components/financial-disclosure/controls';
import { FilterButton, FilterChips, FilterPopup, type FilterChip } from '@/components/FilterPopup';
import {
    FinancialEmptyTableRow,
    FinancialNotice,
    FinancialPageHeader,
    FinancialTableShell,
} from '@/components/financial-disclosure/ui';
import AdminLayout from '@/layouts/AdminLayout';
import {
    captureReportPdf,
    downloadReportPdf,
    reportPrintCss,
} from '@/lib/reportOutput';
import { cn } from '@/lib/utils';

type RawOption =
    | string
    | {
          key?: string | number;
          id?: string | number;
          label?: string;
          name?: string;
      };
type OptionItem = { key: string; label: string };
type FilterSummaryItem = { label: string; value: string };
type Column = { key: string; label: string };
type ReportType = {
    key: string;
    label: string;
    description: string;
    filters: string[];
    columns: Column[];
    notes?: string[];
    export_allowed?: boolean;
    unavailable?: string | null;
};
type Category = { key: string; label: string; report_types: ReportType[] };
type FilterOptions = Record<string, RawOption[] | undefined>;
type Catalog = {
    categories: Category[];
    filter_options: FilterOptions;
    default_report_key: string;
};
type ReportRow = Record<string, string | number>;
type TablePayload = {
    report_key: string;
    title: string;
    columns: Column[];
    rows: ReportRow[];
    total: number;
    unique_residents?: number | null;
    per_page: number;
    current_page: number;
    last_page: number;
    notes: string[];
    unavailable?: string | null;
    summary?: Record<string, number | string>;
};
type RecordDetail = {
    resident: {
        id: number;
        resident_number: string;
        full_name: string;
        purok?: string | null;
    };
    source_type: string;
    source_id: number;
    can: {
        encode: boolean;
        correct: boolean;
        review: boolean;
        approve: boolean;
        preview_report: boolean;
        export_report: boolean;
    };
    policy: {
        enabled: boolean;
        final_approval_enabled: boolean;
        certificate_enabled: boolean;
    };
    decision: {
        verification_outcome: string;
        remarks?: string | null;
        reviewed_by?: string | null;
        reviewed_at?: string | null;
        approved_by?: string | null;
        approved_at?: string | null;
    } | null;
    manual: Record<string, string | number | null> | null;
    resident_records: Array<{
        key: string;
        record_source: string;
        official_reference_number: string;
        record_date: string;
        resident_role: string;
        case_disposition: string;
        verification_status: string;
    }>;
    history: Array<{
        previous_outcome: string | null;
        new_outcome: string;
        remarks: string | null;
        actor: string | null;
        action: string;
        changed_at: string | null;
    }>;
};
type PreviewDocument = {
    title: string;
    generated_at: string;
    report_period: string;
    filter_summary: FilterSummaryItem[];
    barangay: {
        name: string;
        municipality?: string;
        province?: string;
        barangay_logo_url?: string | null;
        city_logo_url?: string | null;
    };
    signatories: { role: string; name: string; position: string }[];
    paper: { size: string; orientation: string };
    columns: Column[];
    rows: ReportRow[];
    total: number;
    notes: string[];
    confidential: boolean;
    unavailable?: string | null;
    summary?: Record<string, number | string>;
};
type Props = { reports_center: Catalog };

const FILTER_LABELS: Record<string, string> = {
    purok_id: 'Purok',
    sex: 'Sex',
    civil_status: 'Civil status',
    age_group: 'Age group',
    resident_status: 'Resident status',
    sector: 'Sector',
    household_id: 'Household ID',
    family_id: 'Family ID',
    household_head: 'Household head',
    family_head: 'Family head',
    min_members: 'Minimum members',
    max_members: 'Maximum members',
    indicator: 'Indicator',
    field_key: 'Profiling field',
    certificate_type: 'Certificate type',
    status: 'Status',
    case_reference: 'Case reference',
    case_type: 'Case type',
    case_status: 'Case status',
    program_id: 'Program',
    category: 'Program category',
    program_status: 'Program status',
    participant_sector: 'Participant sector',
    source: 'Record source',
    verification_status: 'Verification status',
    resident_reference: 'Resident reference',
    date_from: 'Date from',
    date_to: 'Date to',
    search: 'Search',
    assistance_type: 'Assistance type',
    supplier_id: 'Supplier',
    allocation_id: 'Allocation',
    beneficiary_id: 'Beneficiary',
    fiscal_year: 'Fiscal year',
    period: 'Period',
    quarter: 'Quarter',
};

const inputClass =
    'border-line-soft text-ink bg-white rounded-lg border px-3 py-2 text-sm outline-none focus:border-brand focus:ring-2 focus:ring-brand/15';

function humanize(value: string): string {
    return value
        .replaceAll('_', ' ')
        .replace(/\b\w/g, (character) => character.toUpperCase());
}

function normalizeOptions(input: unknown): OptionItem[] {
    if (!Array.isArray(input)) {
        return [];
    }

    return input
        .map((item) => {
            if (typeof item === 'string') {
                return { key: item, label: humanize(item) };
            }
            const raw = item as RawOption;
            if (typeof raw !== 'object' || raw === null) {
                return { key: '', label: '' };
            }
            const key = String(raw.key ?? raw.id ?? '');
            return {
                key,
                label: String(raw.label ?? raw.name ?? humanize(key)),
            };
        })
        .filter((option) => option.key !== '');
}

function queryString(
    filters: Record<string, string>,
    extras: Record<string, string | number>,
): string {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries({ ...filters, ...extras })) {
        if (
            value === null ||
            value === undefined ||
            value === '' ||
            value === 'all'
        ) {
            continue;
        }
        params.set(key, String(value));
    }

    return params.toString();
}

async function fetchJson<T>(url: string, signal?: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        signal,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
    const payload = await response.json().catch(() => null);
    if (!response.ok) {
        const errors = payload?.errors as Record<string, string[]> | undefined;
        const firstError = errors ? Object.values(errors)[0]?.[0] : undefined;
        throw new Error(
            firstError ?? payload?.message ?? 'The report request failed.',
        );
    }

    return payload as T;
}

export default function ReportsCenter({ reports_center: catalog }: Props) {
    const categories = catalog.categories ?? [];
    const initialCategory = categories[0]?.key ?? '';
    const initialReportKey = categories.some((category) =>
        category.report_types.some(
            (type) => type.key === catalog.default_report_key,
        ),
    )
        ? catalog.default_report_key
        : (categories[0]?.report_types[0]?.key ?? '');

    const [activeCategory, setActiveCategory] = useState(initialCategory);
    const [reportKey, setReportKey] = useState(initialReportKey);
    const [draft, setDraft] = useState<Record<string, string>>({
        paper_size: 'A4',
        orientation: 'portrait',
    });
    const [applied, setApplied] = useState<Record<string, string>>({
        paper_size: 'A4',
        orientation: 'portrait',
    });
    const [filterOpen, setFilterOpen] = useState(false);
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState('default');
    const [direction, setDirection] = useState('asc');
    const [hasLoaded, setHasLoaded] = useState(false);
    const [table, setTable] = useState<TablePayload | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [previewOpen, setPreviewOpen] = useState(false);
    const [previewDocument, setPreviewDocument] =
        useState<PreviewDocument | null>(null);
    const [previewLoading, setPreviewLoading] = useState(false);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [printSettings, setPrintSettings] = useState({
        paper_size: 'A4',
        orientation: 'portrait',
    });
    const [pdfBusy, setPdfBusy] = useState(false);
    const [detailOpen, setDetailOpen] = useState(false);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState<string | null>(null);
    const [detailData, setDetailData] = useState<RecordDetail | null>(null);
    const [reviewOutcome, setReviewOutcome] = useState('for_review');
    const [reviewReference, setReviewReference] = useState('');
    const [reviewBasis, setReviewBasis] = useState('');
    const [reviewRemarks, setReviewRemarks] = useState('');
    const [reviewBusy, setReviewBusy] = useState(false);
    const [reviewError, setReviewError] = useState<string | null>(null);
    const printRef = useRef<HTMLDivElement>(null);
    const requestId = useRef(0);
    const previewRequestId = useRef(0);
    const tableAbortRef = useRef<AbortController | null>(null);
    const previewAbortRef = useRef<AbortController | null>(null);

    const activeTypes = useMemo(
        () =>
            categories.find((category) => category.key === activeCategory)
                ?.report_types ?? [],
        [categories, activeCategory],
    );
    const activeReport = useMemo(
        () =>
            activeTypes.find((type) => type.key === reportKey) ??
            activeTypes[0] ??
            null,
        [activeTypes, reportKey],
    );
    const reportFilters = activeReport?.filters ?? [];
    const unavailableReason = activeReport?.unavailable ?? null;

    const makeBase = useCallback(
        (key: string): Record<string, string> => {
            const type = categories
                .flatMap((category) => category.report_types)
                .find((item) => item.key === key);
            const values: Record<string, string> = {
                paper_size: 'A4',
                orientation: 'portrait',
            };
            for (const filter of type?.filters ?? []) {
                values[filter] = filter === 'resident_status' ? 'all' : '';
            }
            values.search = '';
            return values;
        },
        [categories],
    );

    useEffect(() => {
        const base = makeBase(initialReportKey);
        setDraft(base);
        setApplied(base);
        setPrintSettings({
            paper_size: base.paper_size ?? 'A4',
            orientation: base.orientation ?? 'portrait',
        });
        if (initialReportKey) {
            setHasLoaded(true);
        }
    }, [initialReportKey, makeBase]);

    useEffect(() => {
        if (!hasLoaded || !reportKey) {
            return;
        }
        const currentId = ++requestId.current;
        tableAbortRef.current?.abort();
        const controller = new AbortController();
        tableAbortRef.current = controller;
        setLoading(true);
        setError(null);
        const query = queryString(applied, {
            page,
            per_page: 15,
            sort,
            direction,
        });
        fetchJson<TablePayload>(
            `/admin/reports/center/${reportKey}/data?${query}`,
            controller.signal,
        )
            .then((payload) => {
                if (currentId === requestId.current) {
                    setTable(payload);
                }
            })
            .catch((cause: unknown) => {
                if (
                    currentId === requestId.current &&
                    !controller.signal.aborted
                ) {
                    setTable(null);
                    setError(
                        cause instanceof Error
                            ? cause.message
                            : 'The report could not be loaded.',
                    );
                }
            })
            .finally(() => {
                if (currentId === requestId.current) {
                    setLoading(false);
                }
            });

        return () => controller.abort();
    }, [applied, direction, hasLoaded, page, reportKey, sort]);

    useEffect(() => {
        if (draft.search === applied.search) {
            return;
        }
        const timer = window.setTimeout(() => {
            setApplied((previous) => ({
                ...previous,
                search: draft.search ?? '',
            }));
            setPage(1);
            setHasLoaded(true);
        }, 350);

        return () => window.clearTimeout(timer);
    }, [applied.search, draft.search]);

    const optionsFor = (filter: string): OptionItem[] => {
        const options = catalog.filter_options ?? {};
        switch (filter) {
            case 'purok_id':
                return normalizeOptions(options.puroks).map((option) => ({
                    key: option.key,
                    label: option.label,
                }));
            case 'program_id':
                return normalizeOptions(options.programs);
            case 'sex':
                return normalizeOptions(options.sexes);
            case 'civil_status':
                return normalizeOptions(options.civil_statuses);
            case 'age_group':
                return normalizeOptions(options.age_groups);
            case 'sector':
            case 'participant_sector':
                return normalizeOptions(options.sectors);
            case 'resident_status':
                return normalizeOptions(options.resident_statuses);
            case 'certificate_type':
                return normalizeOptions(options.certificate_types);
            case 'status':
                if (activeCategory === 'financial_assistance') {
                    return reportKey === 'supplier_master_list'
                        ? normalizeOptions([{ key: 'Active', label: 'Active' }, { key: 'Inactive', label: 'Inactive' }])
                        : normalizeOptions(options.disbursement_statuses);
                }
                return normalizeOptions(options.certificate_statuses);
            case 'case_type':
                return normalizeOptions(options.case_types);
            case 'case_status':
                return normalizeOptions(options.case_statuses);
            case 'category':
                return normalizeOptions(options.program_categories);
            case 'program_status':
                return normalizeOptions(options.program_statuses);
            case 'indicator':
                return normalizeOptions(options.indicators);
            case 'source':
                return normalizeOptions(options.sources);
            case 'verification_status':
                return normalizeOptions(options.verification_statuses);
            case 'assistance_type':
                return normalizeOptions(options.assistance_types);
            case 'supplier_id':
                return normalizeOptions(options.suppliers);
            case 'allocation_id':
                return normalizeOptions(options.allocations);
            case 'beneficiary_id':
                return normalizeOptions(options.beneficiaries);
            case 'fiscal_year':
                return normalizeOptions(options.fa_fiscal_years);
            case 'period':
                return normalizeOptions(options.fa_periods);
            case 'quarter':
                return normalizeOptions(options.fa_quarters);
            default:
                return [];
        }
    };

    const updateDraft = (key: string, value: string): void => {
        setDraft((previous) => ({ ...previous, [key]: value }));
    };

    const updatePrintOption = (
        key: 'paper_size' | 'orientation',
        value: string,
    ): void => {
        setPrintSettings((previous) => ({ ...previous, [key]: value }));
    };

    const selectReport = (key: string): void => {
        const category = categories.find((item) =>
            item.report_types.some((type) => type.key === key),
        );
        if (category) {
            setActiveCategory(category.key);
        }
        const base = makeBase(key);
        previewAbortRef.current?.abort();
        previewRequestId.current += 1;
        setReportKey(key);
        setDraft(base);
        setApplied(base);
        setPrintSettings({
            paper_size: base.paper_size ?? 'A4',
            orientation: base.orientation ?? 'portrait',
        });
        setPage(1);
        setSort('default');
        setDirection('asc');
        setTable(null);
        setError(null);
        setPreviewDocument(null);
        setPreviewError(null);
        setPreviewLoading(false);
        setPreviewOpen(false);
        setHasLoaded(true);
    };

    const applyFilters = (): void => {
        setApplied({ ...draft });
        setPage(1);
        setHasLoaded(true);
        setFilterOpen(false);
    };

    const resetFilters = (): void => {
        const base = makeBase(reportKey);
        setDraft(base);
        setApplied(base);
        setPage(1);
        setHasLoaded(true);
        setFilterOpen(false);
    };

    const closeFilters = (): void => {
        setDraft({ ...applied });
        setFilterOpen(false);
    };

    const sortBy = (key: string): void => {
        if (sort === key) {
            setDirection((previous) => (previous === 'asc' ? 'desc' : 'asc'));
        } else {
            setSort(key);
            setDirection('asc');
        }
        setPage(1);
        setHasLoaded(true);
    };

    const openPreview = async (): Promise<void> => {
        if (!reportKey || unavailableReason) {
            return;
        }
        const currentId = ++previewRequestId.current;
        previewAbortRef.current?.abort();
        const controller = new AbortController();
        previewAbortRef.current = controller;
        setPreviewLoading(true);
        setPreviewError(null);
        const query = queryString(
            { ...applied, ...printSettings },
            { sort, direction },
        );
        try {
            const payload = await fetchJson<PreviewDocument>(
                `/admin/reports/center/${reportKey}/preview?${query}`,
                controller.signal,
            );
            if (currentId === previewRequestId.current) {
                setPreviewDocument(payload);
                setPrintSettings({
                    paper_size: payload.paper.size,
                    orientation: payload.paper.orientation,
                });
                setPreviewOpen(true);
            }
        } catch (cause) {
            if (
                currentId === previewRequestId.current &&
                !controller.signal.aborted
            ) {
                setPreviewError(
                    cause instanceof Error
                        ? cause.message
                        : 'The print preview could not be generated.',
                );
            }
        } finally {
            if (currentId === previewRequestId.current) {
                setPreviewLoading(false);
            }
        }
    };

    const closePreview = (): void => {
        previewAbortRef.current?.abort();
        previewRequestId.current += 1;
        setPreviewOpen(false);
        setPreviewLoading(false);
    };

    const loadRecordDetail = async (
        sourceType: string,
        sourceId: number,
        residentId: number,
    ): Promise<void> => {
        setDetailLoading(true);
        setDetailError(null);
        try {
            const payload = await fetchJson<RecordDetail>(
                `/admin/record-verification/${encodeURIComponent(sourceType)}/${sourceId}?resident_id=${residentId}`,
            );
            setDetailData(payload);
            setReviewOutcome(
                payload.decision?.verification_outcome ?? 'for_review',
            );
            setReviewReference('');
            setReviewBasis('');
            setReviewRemarks('');
            setReviewError(null);
        } catch (cause: unknown) {
            setDetailError(
                cause instanceof Error
                    ? cause.message
                    : 'Unable to load record details.',
            );
        } finally {
            setDetailLoading(false);
        }
    };

    const openRecordDetail = async (row: ReportRow): Promise<void> => {
        const sourceType = String(row.source_type ?? '');
        const sourceId = Number(row.source_id ?? 0);
        const residentId = Number(row.resident_id ?? 0);
        if (!sourceType || !sourceId || !residentId) {
            return;
        }
        setDetailOpen(true);
        setDetailData(null);
        await loadRecordDetail(sourceType, sourceId, residentId);
    };

    const submitReview = (): void => {
        if (!detailData) {
            return;
        }
        setReviewBusy(true);
        setReviewError(null);
        router.post(
            `/admin/record-verification/${encodeURIComponent(detailData.source_type)}/${detailData.source_id}/decision`,
            {
                resident_id: detailData.resident.id,
                verification_outcome: reviewOutcome,
                official_reference: reviewReference,
                supporting_basis: reviewBasis,
                remarks: reviewRemarks,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    void loadRecordDetail(
                        detailData.source_type,
                        detailData.source_id,
                        detailData.resident.id,
                    );
                },
                onError: (errors: Record<string, string>) => {
                    setReviewError(
                        Object.values(errors)[0] ??
                            'The certification decision could not be saved.',
                    );
                },
                onFinish: () => setReviewBusy(false),
            },
        );
    };

    const exportPdf = async (): Promise<void> => {
        if (printRef.current === null || previewDocument === null) {
            return;
        }
        setPdfBusy(true);
        try {
            const blob = await captureReportPdf(
                printRef.current,
                previewDocument.title,
                previewDocument.paper.size,
                previewDocument.paper.orientation,
            );
            downloadReportPdf(
                blob,
                `${reportKey}-${new Date().toISOString().slice(0, 10)}.pdf`,
            );
        } catch {
            setPreviewError('The PDF could not be generated.');
        } finally {
            setPdfBusy(false);
        }
    };

    const renderControl = (filter: string) => {
        const options = optionsFor(filter);
        const value = draft[filter] ?? '';
        const label = FILTER_LABELS[filter] ?? humanize(filter);
        if (options.length > 0) {
            return (
                <FinancialField key={filter} label={label}>
                    <select
                        className={inputClass}
                        value={value}
                        onChange={(event) =>
                            updateDraft(filter, event.target.value)
                        }
                    >
                        <option value="">All</option>
                        {options.map((option) => (
                            <option key={option.key} value={option.key}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                </FinancialField>
            );
        }
        const type = filter.startsWith('date_')
            ? 'date'
            : filter.endsWith('_id') ||
                filter.startsWith('min_') ||
                filter.startsWith('max_')
              ? 'number'
              : 'text';
        return (
            <FinancialField key={filter} label={label}>
                <input
                    className={inputClass}
                    type={type}
                    value={value}
                    onChange={(event) =>
                        updateDraft(filter, event.target.value)
                    }
                    placeholder={
                        type === 'text'
                            ? `Filter by ${label.toLowerCase()}`
                            : undefined
                    }
                />
            </FinancialField>
        );
    };

    const columns = table?.columns ?? activeReport?.columns ?? [];
    const hasActionColumn =
        reportKey === 'verified_derogatory' ||
        reportKey === 'lupon_cases';
    const isLuponCategory = activeCategory === 'lupon';
    const luponSubReports = useMemo(
        () =>
            activeTypes.filter(
                (type) =>
                    type.key === 'lupon_cases' ||
                    type.key === 'lupon_case_summary',
            ),
        [activeTypes],
    );
    const derogatoryReportType = useMemo(
        () => activeTypes.find((type) => type.key === 'verified_derogatory'),
        [activeTypes],
    );
    const isLuponSubTabActive =
        isLuponCategory &&
        (reportKey === 'lupon_cases' || reportKey === 'lupon_case_summary');
    const totalColSpan = Math.max(
        columns.length + (hasActionColumn ? 1 : 0),
        1,
    );
    const rows = table?.rows ?? [];
    const total = table?.total ?? 0;
    const lastPage = table?.last_page ?? 1;
    const perPage = table?.per_page ?? 15;
    const firstRow =
        total === 0 ? 0 : ((table?.current_page ?? 1) - 1) * perPage + 1;
    const lastRow = Math.min(total, (table?.current_page ?? 1) * perPage);
    const shownUnavailable = table?.unavailable ?? unavailableReason;
    const exportAllowed =
        activeReport?.export_allowed !== false && !shownUnavailable;
    const excelHref = `/admin/reports/center/${reportKey}/export-excel?${queryString({ ...applied, ...printSettings }, { sort, direction })}`;
    const isFilterActive = (filter: string, value: string): boolean => {
        if (filter === 'search') return false;
        if (filter === 'resident_status') return value !== '' && value !== 'all';
        return value !== '';
    };
    const popupFilters = reportFilters.filter((filter) => filter !== 'search');
    const activeFilterChips: FilterChip[] = popupFilters
        .filter((filter) => isFilterActive(filter, applied[filter] ?? ''))
        .map((filter) => {
            const selected = applied[filter] ?? '';
            const option = optionsFor(filter).find((item) => item.key === selected);
            return {
                key: filter,
                label: FILTER_LABELS[filter] ?? humanize(filter),
                value: option?.label ?? selected,
            };
        });

    return (
        <AdminLayout active="reports">
            <Head title="Reports Center" />
            <style>
                {reportPrintCss(
                    printSettings.paper_size,
                    printSettings.orientation,
                )}
            </style>
            <div className="space-y-5">
                <FinancialPageHeader
                    eyebrow="Administration"
                    title="Reports Center"
                    description="Generate official barangay reports with scoped filters, on-demand print preview, PDF, and Excel output."
                />

                <div
                    role="tablist"
                    aria-label="Report categories"
                    className="border-line-soft shadow-card flex gap-1 overflow-x-auto rounded-xl border bg-white p-1"
                >
                    {categories.map((category) => (
                        <button
                            key={category.key}
                            type="button"
                            role="tab"
                            aria-selected={category.key === activeCategory}
                            onClick={() => {
                                const first = category.report_types[0];
                                if (first) {
                                    selectReport(first.key);
                                }
                            }}
                            className={cn(
                                'text-ink-muted hover:bg-canvas shrink-0 rounded-lg px-3 py-2 text-sm font-semibold whitespace-nowrap transition',
                                category.key === activeCategory &&
                                    'bg-brand hover:bg-brand text-white',
                            )}
                        >
                            {category.label}
                        </button>
                    ))}
                </div>

                {isLuponCategory ? (
                    <div className="space-y-2">
                        <div
                            className="flex gap-2 overflow-x-auto pb-1"
                            aria-label="Barangay Records & Cases sub-tabs"
                        >
                            {luponSubReports.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        selectReport(
                                            isLuponSubTabActive
                                                ? reportKey
                                                : luponSubReports[0].key,
                                        )
                                    }
                                    className={cn(
                                        'border-line-soft text-ink-muted hover:border-brand-muted hover:text-brand shrink-0 rounded-full border bg-white px-3 py-1.5 text-xs font-semibold transition',
                                        isLuponSubTabActive &&
                                            'border-brand-muted bg-brand-soft text-brand-deep',
                                    )}
                                >
                                    Lupon Reports
                                </button>
                            )}
                            {derogatoryReportType && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        selectReport(derogatoryReportType.key)
                                    }
                                    className={cn(
                                        'border-line-soft text-ink-muted hover:border-brand-muted hover:text-brand shrink-0 rounded-full border bg-white px-3 py-1.5 text-xs font-semibold transition',
                                        reportKey ===
                                            derogatoryReportType.key &&
                                            'border-brand-muted bg-brand-soft text-brand-deep',
                                    )}
                                >
                                    Derogatory Records
                                </button>
                            )}

                        </div>
                        {isLuponSubTabActive && luponSubReports.length > 0 && (
                            <div
                                className="flex gap-2 overflow-x-auto pb-1 pl-2"
                                aria-label="Lupon report selections"
                            >
                                {luponSubReports.map((type) => (
                                    <button
                                        key={type.key}
                                        type="button"
                                        onClick={() => selectReport(type.key)}
                                        className={cn(
                                            'border-line-soft text-ink-muted hover:border-brand-muted hover:text-brand shrink-0 rounded-full border bg-white px-3 py-1 text-xs font-medium transition',
                                            type.key === reportKey &&
                                                'border-brand-muted bg-brand-soft text-brand-deep font-semibold',
                                        )}
                                    >
                                        {type.label}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                ) : (
                    <div
                        className="flex gap-2 overflow-x-auto pb-1"
                        aria-label="Report types"
                    >
                        {activeTypes.map((type) => (
                            <button
                                key={type.key}
                                type="button"
                                onClick={() => selectReport(type.key)}
                                className={cn(
                                    'border-line-soft text-ink-muted hover:border-brand-muted hover:text-brand shrink-0 rounded-full border bg-white px-3 py-1.5 text-xs font-semibold transition',
                                    type.key === reportKey &&
                                        'border-brand-muted bg-brand-soft text-brand-deep',
                                )}
                            >
                                {type.label}
                            </button>
                        ))}
                    </div>
                )}

                {activeReport ? (
                    <div className="border-line-soft shadow-card rounded-xl border bg-white p-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="text-ink-strong text-base font-semibold">
                                    {activeReport.label}
                                </h2>
                                <p className="text-ink-muted mt-1 text-sm">
                                    {activeReport.description}
                                </p>
                            </div>
                            <div className="text-ink-muted text-xs">
                                {hasLoaded
                                    ? `${total.toLocaleString()} record${total === 1 ? '' : 's'}${typeof table?.unique_residents === 'number' ? ` · ${table.unique_residents.toLocaleString()} unique resident${table.unique_residents === 1 ? '' : 's'}` : ''}`
                                    : 'No report data loaded'}
                            </div>
                        </div>
                        {activeReport.notes?.length ? (
                            <div className="mt-3">
                                <FinancialNotice
                                    title="Report basis"
                                    tone="neutral"
                                >
                                    {activeReport.notes.map((note) => (
                                        <p key={note}>{note}</p>
                                    ))}
                                </FinancialNotice>
                            </div>
                        ) : null}
                        {shownUnavailable ? (
                            <div className="mt-3">
                                <FinancialNotice
                                    title="Report unavailable"
                                    tone="warning"
                                >
                                    {shownUnavailable}
                                </FinancialNotice>
                            </div>
                        ) : null}
                    </div>
                ) : null}

                <div className="border-line-soft shadow-card flex flex-wrap items-center gap-2 rounded-xl border bg-white p-3">
                    <label className="relative min-w-56 flex-1">
                        <Search className="text-ink-faint absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                        <input
                            className={cn(inputClass, 'w-full pl-9')}
                            type="search"
                            value={draft.search ?? ''}
                            onChange={(event) =>
                                updateDraft('search', event.target.value)
                            }
                            placeholder="Search report records"
                        />
                    </label>
                    {popupFilters.length > 0 ? (
                        <FilterButton
                            onClick={() => {
                                setDraft({ ...applied });
                                setFilterOpen(true);
                            }}
                            activeCount={activeFilterChips.length}
                            busy={loading}
                        />
                    ) : null}
                    <select
                        aria-label="Paper size"
                        className={inputClass}
                        value={printSettings.paper_size}
                        onChange={(event) =>
                            updatePrintOption('paper_size', event.target.value)
                        }
                    >
                        <option value="A4">A4</option>
                        <option value="SHORT">Short</option>
                        <option value="LONG">Long</option>
                    </select>
                    <select
                        aria-label="Orientation"
                        className={inputClass}
                        value={printSettings.orientation}
                        onChange={(event) =>
                            updatePrintOption('orientation', event.target.value)
                        }
                    >
                        <option value="portrait">Portrait</option>
                        <option value="landscape">Landscape</option>
                    </select>
                    <FinancialActionButton
                        variant="secondary"
                        disabled={
                            previewLoading ||
                            !reportKey ||
                            Boolean(shownUnavailable)
                        }
                        onClick={() => void openPreview()}
                    >
                        <FileText className="size-4" />
                        {previewLoading ? 'Preparing…' : 'Print preview'}
                    </FinancialActionButton>
                    {exportAllowed ? (
                        <a
                            href={excelHref}
                            className="border-line-soft text-ink hover:bg-canvas inline-flex items-center justify-center gap-2 rounded-lg border bg-white px-4 py-2 text-sm font-semibold transition"
                        >
                            <Download className="size-4" />
                            Excel
                        </a>
                    ) : null}
                </div>

                <FilterChips
                    chips={activeFilterChips}
                    onRemove={(key) => {
                        const base = makeBase(reportKey);
                        const next = { ...applied, [key]: base[key] ?? '' };
                        setDraft(next);
                        setApplied(next);
                        setPage(1);
                        setHasLoaded(true);
                    }}
                    onClearAll={() => {
                        const base = makeBase(reportKey);
                        const next = { ...applied };
                        for (const filter of popupFilters) next[filter] = base[filter] ?? '';
                        setDraft(next);
                        setApplied(next);
                        setPage(1);
                        setHasLoaded(true);
                    }}
                />

                <FinancialAlert error={error ?? previewError} />

                <FilterPopup
                    open={filterOpen && popupFilters.length > 0}
                    onClose={closeFilters}
                    onApply={applyFilters}
                    onReset={resetFilters}
                    title="Report Filters"
                    description="Select filters to refine the report, then apply."
                    busy={loading}
                >
                    {popupFilters.map(renderControl)}
                </FilterPopup>

                <FinancialTableShell>
                    <table className="w-full min-w-[720px] border-collapse text-left text-sm">
                        <thead className="bg-canvas text-ink-muted border-line-soft border-b text-xs uppercase">
                            <tr>
                                {columns.map((column) => (
                                    <th
                                        key={column.key}
                                        className="px-3 py-2 font-semibold whitespace-nowrap"
                                    >
                                        <button
                                            type="button"
                                            onClick={() => sortBy(column.key)}
                                            className="hover:text-brand inline-flex items-center gap-1"
                                        >
                                            {column.label}
                                            <span className="text-ink-faint">
                                                {sort === column.key
                                                    ? direction === 'asc'
                                                        ? '↑'
                                                        : '↓'
                                                    : ''}
                                            </span>
                                        </button>
                                    </th>
                                ))}
                                {hasActionColumn && (
                                    <th className="px-3 py-2 font-semibold whitespace-nowrap">
                                        Action
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {!hasLoaded ? (
                                <FinancialEmptyTableRow
                                    colSpan={totalColSpan}
                                    title="No report loaded"
                                    description="Choose a report type and apply filters to load records."
                                />
                            ) : loading ? (
                                <tr>
                                    <td
                                        colSpan={totalColSpan}
                                        className="text-ink-muted px-3 py-8 text-center text-sm"
                                    >
                                        Loading report…
                                    </td>
                                </tr>
                            ) : rows.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={totalColSpan}
                                    title={
                                        shownUnavailable
                                            ? 'Report unavailable'
                                            : 'No matching records'
                                    }
                                    description={
                                        shownUnavailable ??
                                        'Adjust the filters and try again.'
                                    }
                                />
                            ) : (
                                rows.map((row, index) => (
                                    <tr
                                        key={`${reportKey}-${page}-${index}`}
                                        className="border-line-soft border-b last:border-0"
                                    >
                                        {columns.map((column) => (
                                            <td
                                                key={column.key}
                                                className="text-ink px-3 py-2 whitespace-nowrap"
                                            >
                                                {String(row[column.key] ?? '—')}
                                            </td>
                                        ))}
                                        {hasActionColumn && (
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        openRecordDetail(row)
                                                    }
                                                    disabled={
                                                        !row.source_type ||
                                                        !row.source_id
                                                    }
                                                    className="text-brand text-xs font-semibold hover:underline disabled:opacity-40"
                                                >
                                                    View
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>

                {hasLoaded ? (
                    <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                        <div className="text-ink-muted space-y-1">
                            <span>
                                {total === 0
                                    ? '0 records'
                                    : `${firstRow}–${lastRow} of ${total.toLocaleString()} records`}
                            </span>
                            {table?.summary && reportKey === 'verified_derogatory' ? (
                                <div className="flex flex-wrap gap-3 text-xs">
                                    <span>Linked cases for review: <span className="font-semibold text-ink-strong">{Number(table.summary.linked_case_count ?? 0)}</span></span>
                                    <span>Verified derogatory findings: <span className="font-semibold text-ink-strong">{Number(table.summary.verified_derogatory_count ?? 0)}</span></span>
                                </div>
                            ) : null}
                        </div>
                        <div className="flex items-center gap-2">
                            <FinancialActionButton
                                variant="secondary"
                                disabled={loading || page <= 1}
                                onClick={() => {
                                    setPage((previous) =>
                                        Math.max(1, previous - 1),
                                    );
                                    setHasLoaded(true);
                                }}
                            >
                                Previous
                            </FinancialActionButton>
                            <span className="text-ink-muted">
                                Page {page} of {lastPage}
                            </span>
                            <FinancialActionButton
                                variant="secondary"
                                disabled={loading || page >= lastPage}
                                onClick={() => {
                                    setPage((previous) => previous + 1);
                                    setHasLoaded(true);
                                }}
                            >
                                Next
                            </FinancialActionButton>
                        </div>
                    </div>
                ) : null}
            </div>

            {previewOpen && previewDocument ? (
                <FinancialModal
                    wide
                    title={`${previewDocument.title} — Print preview`}
                    description="Use the print dialog or download the same report as a PDF."
                    onClose={closePreview}
                >
                    <div className="mb-4 flex flex-wrap items-center gap-2">
                        <FinancialActionButton onClick={() => window.print()}>
                            <Printer className="size-4" />
                            Print
                        </FinancialActionButton>
                        <FinancialActionButton
                            variant="secondary"
                            disabled={pdfBusy}
                            onClick={() => void exportPdf()}
                        >
                            <Download className="size-4" />
                            {pdfBusy ? 'Preparing PDF…' : 'PDF'}
                        </FinancialActionButton>
                    </div>
                    <div
                        ref={printRef}
                        id="reports-center-print"
                        className="mx-auto max-w-[210mm] bg-white p-8 text-sm text-black shadow-lg"
                    >
                        <div className="flex items-start justify-between gap-4 border-b-2 border-slate-800 pb-4">
                            <div className="flex items-center gap-3">
                                {previewDocument.barangay.barangay_logo_url ? (
                                    <img
                                        src={
                                            previewDocument.barangay
                                                .barangay_logo_url
                                        }
                                        alt="Barangay seal"
                                        className="size-14 object-contain"
                                    />
                                ) : null}
                                <div>
                                    <p className="text-base font-bold uppercase">
                                        {previewDocument.barangay.name}
                                    </p>
                                    <p className="text-xs">
                                        {[
                                            previewDocument.barangay
                                                .municipality,
                                            previewDocument.barangay.province,
                                        ]
                                            .filter(Boolean)
                                            .join(', ')}
                                    </p>
                                </div>
                            </div>
                            {previewDocument.barangay.city_logo_url ? (
                                <img
                                    src={previewDocument.barangay.city_logo_url}
                                    alt="City seal"
                                    className="size-14 object-contain"
                                />
                            ) : null}
                        </div>
                        <div className="mt-6 text-center">
                            <h3 className="text-lg font-bold uppercase">
                                {previewDocument.title}
                            </h3>
                            <p className="mt-1 text-xs">
                                {previewDocument.report_period}
                            </p>
                            <p className="mt-1 text-xs">
                                Generated {previewDocument.generated_at}
                            </p>
                        </div>
                        {previewDocument.filter_summary.length > 0 ? (
                            <div className="mt-4 flex flex-wrap justify-center gap-x-5 gap-y-1 border-y border-slate-200 py-2 text-xs">
                                {previewDocument.filter_summary.map(
                                    (item, index) => (
                                        <span key={`${item.label}-${index}`}>
                                            <strong>{item.label}:</strong>{' '}
                                            {item.value}
                                        </span>
                                    ),
                                )}
                            </div>
                        ) : null}
                        <table className="mt-5 w-full border-collapse border border-slate-300 text-xs">
                            <thead>
                                <tr className="bg-slate-100">
                                    {previewDocument.columns.map((column) => (
                                        <th
                                            key={column.key}
                                            className="border border-slate-300 px-2 py-1.5 text-left font-semibold"
                                        >
                                            {column.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {previewDocument.rows.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={Math.max(
                                                previewDocument.columns.length,
                                                1,
                                            )}
                                            className="border border-slate-300 px-2 py-4 text-center"
                                        >
                                            No matching records
                                        </td>
                                    </tr>
                                ) : (
                                    previewDocument.rows.map((row, index) => (
                                        <tr key={`preview-${index}`}>
                                            {previewDocument.columns.map(
                                                (column) => (
                                                    <td
                                                        key={column.key}
                                                        className="border border-slate-300 px-2 py-1.5 align-top"
                                                    >
                                                        {String(
                                                            row[column.key] ??
                                                                '—',
                                                        )}
                                                    </td>
                                                ),
                                            )}
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                        <p className="mt-3 text-xs font-semibold">
                            Total records: {previewDocument.total}
                        </p>
                        <div className="mt-10 grid grid-cols-2 gap-8">
                            {previewDocument.signatories.map(
                                (signatory, index) => (
                                    <div
                                        key={`${signatory.role}-${index}`}
                                        className="text-center"
                                    >
                                        <p className="border-b border-slate-800 pb-8 text-xs font-semibold">
                                            {signatory.name ||
                                                '________________'}
                                        </p>
                                        <p className="mt-1 text-xs font-semibold">
                                            {signatory.position}
                                        </p>
                                        <p className="text-[11px]">
                                            {signatory.role}
                                        </p>
                                    </div>
                                ),
                            )}
                        </div>
                        {previewDocument.summary && reportKey === 'verified_derogatory' ? (
                            <div className="mt-6 border-t border-slate-300 pt-3 text-[11px]">
                                <p><span className="font-semibold">Linked cases for review:</span> {Number(previewDocument.summary.linked_case_count ?? 0)}</p>
                                <p><span className="font-semibold">Verified derogatory findings:</span> {Number(previewDocument.summary.verified_derogatory_count ?? 0)}</p>
                            </div>
                        ) : null}
                        {previewDocument.notes.length > 0 ? (
                            <div className="mt-4 border-t border-slate-300 pt-3 text-[11px]">
                                {previewDocument.notes.map((note) => (
                                    <p key={note}>{note}</p>
                                ))}
                            </div>
                        ) : null}
                        {previewDocument.confidential ? (
                            <p className="mt-4 text-center text-[11px] font-bold uppercase">
                                Confidential — For official barangay use only
                            </p>
                        ) : null}
                    </div>
                </FinancialModal>
            ) : null}

            {detailOpen ? (
                <FinancialModal
                    wide
                    title={
                        detailData
                            ? `${detailData.resident.full_name} (${detailData.resident.resident_number})`
                            : 'Record Verification Details'
                    }
                    description="Authorized resident record details and verification history."
                    onClose={() => setDetailOpen(false)}
                >
                    {detailLoading ? (
                        <p className="text-ink-muted py-6 text-center text-sm">
                            Loading record details…
                        </p>
                    ) : detailError ? (
                        <FinancialAlert error={detailError} />
                    ) : detailData ? (
                        <div className="space-y-4 text-sm">
                            <div className="border-line-soft grid gap-3 rounded-lg border p-3 sm:grid-cols-3">
                                <div>
                                    <p className="text-ink-muted text-xs">
                                        Resident
                                    </p>
                                    <p className="font-semibold">
                                        {detailData.resident.full_name}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-ink-muted text-xs">
                                        Purok
                                    </p>
                                    <p className="font-medium">
                                        {detailData.resident.purok ?? '—'}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-ink-muted text-xs">
                                        Current Outcome
                                    </p>
                                    <p className="font-medium">
                                        {detailData.decision
                                            ? humanize(
                                                  detailData.decision
                                                      .verification_outcome,
                                              )
                                            : 'For Review'}
                                    </p>
                                </div>
                            </div>

                            {detailData.can.review &&
                            detailData.policy.enabled ? (
                                <div className="border-line-soft rounded-lg border p-3">
                                    <h4 className="text-ink-strong mb-2 text-xs font-semibold uppercase">
                                        Authorized Assessment
                                    </h4>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <FinancialField label="Certification outcome">
                                            <select
                                                className={inputClass}
                                                value={reviewOutcome}
                                                onChange={(event) =>
                                                    setReviewOutcome(
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="for_review">
                                                    For Review
                                                </option>
                                                <option value="under_verification">
                                                    Under Verification
                                                </option>
                                                <option value="no_adverse_finding">
                                                    No Adverse Finding
                                                </option>
                                                <option value="superseded_or_corrected">
                                                    Superseded / Corrected
                                                </option>
                                                <option
                                                    value="verified_derogatory_finding"
                                                    disabled={
                                                        !detailData.can.approve ||
                                                        !detailData.policy
                                                            .final_approval_enabled
                                                    }
                                                >
                                                    Verified Derogatory Finding
                                                    {!detailData.can.approve ||
                                                    !detailData.policy
                                                        .final_approval_enabled
                                                        ? ' (disabled until authorized policy/approver is configured)'
                                                        : ''}
                                                </option>
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Official reference (optional)">
                                            <input
                                                className={inputClass}
                                                value={reviewReference}
                                                maxLength={120}
                                                onChange={(event) =>
                                                    setReviewReference(
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="Official reference"
                                            />
                                        </FinancialField>
                                    </div>
                                    <div className="mt-3">
                                        <FinancialField label="Supporting basis (optional)">
                                            <input
                                                className={inputClass}
                                                value={reviewBasis}
                                                maxLength={500}
                                                onChange={(event) =>
                                                    setReviewBasis(
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="Official supporting information reviewed"
                                            />
                                        </FinancialField>
                                    </div>
                                    <div className="mt-3">
                                        <FinancialField label="Assessment remarks (optional)">
                                            <textarea
                                                className={`${inputClass} min-h-20 w-full`}
                                                value={reviewRemarks}
                                                maxLength={2000}
                                                onChange={(event) =>
                                                    setReviewRemarks(
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="Assessment notes"
                                            />
                                        </FinancialField>
                                    </div>
                                    {!detailData.policy
                                        .final_approval_enabled ? (
                                        <p className="text-ink-muted mt-2 text-xs">
                                            Final adverse-finding certification
                                            remains disabled until official
                                            policy requirements and the
                                            approving authority are configured.
                                        </p>
                                    ) : null}
                                    {reviewError ? (
                                        <div className="mt-3">
                                            <FinancialAlert
                                                error={reviewError}
                                            />
                                        </div>
                                    ) : null}
                                    <div className="mt-3 flex justify-end">
                                        <FinancialActionButton
                                            disabled={reviewBusy}
                                            onClick={submitReview}
                                        >
                                            {reviewBusy
                                                ? 'Saving…'
                                                : 'Save assessment'}
                                        </FinancialActionButton>
                                    </div>
                                </div>
                            ) : null}

                            {detailData.resident_records.length > 0 ? (
                                <div>
                                    <h4 className="text-ink-strong mb-2 text-xs font-semibold uppercase">
                                        Associated Records (
                                        {detailData.resident_records.length})
                                    </h4>
                                    <div className="border-line-soft overflow-x-auto rounded-lg border">
                                        <table className="w-full text-left text-xs">
                                            <thead className="bg-canvas border-line-soft border-b">
                                                <tr>
                                                    <th className="px-3 py-2">
                                                        Source
                                                    </th>
                                                    <th className="px-3 py-2">
                                                        Reference
                                                    </th>
                                                    <th className="px-3 py-2">
                                                        Date
                                                    </th>
                                                    <th className="px-3 py-2">
                                                        Role
                                                    </th>
                                                    <th className="px-3 py-2">
                                                        Status
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {detailData.resident_records.map(
                                                    (rec) => (
                                                        <tr
                                                            key={rec.key}
                                                            className="border-line-soft border-b last:border-0"
                                                        >
                                                            <td className="px-3 py-2">
                                                                {
                                                                    rec.record_source
                                                                }
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {
                                                                    rec.official_reference_number
                                                                }
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {
                                                                    rec.record_date
                                                                }
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {
                                                                    rec.resident_role
                                                                }
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {humanize(
                                                                    rec.verification_status,
                                                                )}
                                                            </td>
                                                        </tr>
                                                    ),
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            ) : null}

                            {detailData.history.length > 0 ? (
                                <div>
                                    <h4 className="text-ink-strong mb-2 text-xs font-semibold uppercase">
                                        Assessment History
                                    </h4>
                                    <ul className="border-line-soft divide-line-soft divide-y rounded-lg border text-xs">
                                        {detailData.history.map((item, idx) => (
                                            <li key={idx} className="px-3 py-2">
                                                <div className="flex justify-between font-medium">
                                                    <span>
                                                        {humanize(item.action)}:{' '}
                                                        {humanize(
                                                            item.new_outcome,
                                                        )}
                                                    </span>
                                                    <span className="text-ink-muted">
                                                        {item.changed_at ?? ''}
                                                    </span>
                                                </div>
                                                {item.actor ? (
                                                    <p className="text-ink-muted">
                                                        By {item.actor}
                                                    </p>
                                                ) : null}
                                                {item.remarks ? (
                                                    <p className="mt-1">
                                                        {item.remarks}
                                                    </p>
                                                ) : null}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            ) : null}
                        </div>
                    ) : null}
                </FinancialModal>
            ) : null}
        </AdminLayout>
    );
}
