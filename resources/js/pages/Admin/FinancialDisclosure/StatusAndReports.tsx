import { Head, router, useForm, usePage } from '@inertiajs/react';
import axios from 'axios';
import type { FormEvent } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
    Banknote,
    BarChart3,
    CalendarDays,
    CheckCircle2,
    ChevronRight,
    Clock3,
    Download,
    Eye,
    FileSpreadsheet,
    FileText,
    Filter,
    FolderKanban,
    History,
    Landmark,
    Layers3,
    Paperclip,
    Scale,
    Send,
    ShieldAlert,
    ShieldCheck,
    TrendingUp,
    Upload,
    Wallet,
    X,
} from 'lucide-react';

import Pagination from '@/components/Pagination';
import {
    FinancialActionButton,
    FinancialAlert,
    FinancialField,
    FinancialModal,
} from '@/components/financial-disclosure/controls';
import {
    FinancialDetailList,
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
    type AllocationDetails,
    type MandatoryFundSummary,
    type StatusAndReportsPageProps,
} from '@/types/financialDisclosure';

const baseUrl = '/admin/financial-disclosure/status-reports';

const tabKeys = [
    'overview',
    'budget_status',
    'mandatory_funds',
    'financial_reports',
    'disclosure',
    'activity_history',
];

const tabLabels: Record<string, string> = {
    overview: 'Overview',
    budget_status: 'Budget Status',
    mandatory_funds: 'Mandatory Funds',
    financial_reports: 'Financial Reports',
    disclosure: 'Disclosure',
    activity_history: 'Activity History',
};

const tabIcons: Record<string, any> = {
    overview: BarChart3,
    budget_status: FolderKanban,
    mandatory_funds: Scale,
    financial_reports: FileSpreadsheet,
    disclosure: Send,
    activity_history: History,
};

type FilterForm = {
    tab: string;
    search: string;
    fiscal_year: number | '';
    period: string;
    month: number | '';
    quarter: number | '';
    date_from: string;
    date_to: string;
    status: string;
    allocation_id: string;
    sort: string;
};

export default function StatusAndReports() {
    const {
        summary,
        summaryCards,
        tab: currentTab = 'overview',
        tabs = tabKeys,
        fiscalYears = [],
        filters,
        filterOptions,
        budgetUtilization,
        incomeBreakdown,
        allocations,
        mandatoryFunds,
        reportDefinitions,
        reportPreviews,
        publicationPeriods = [],
        attachments,
        selectorOptions,
        auditHistory,
        flash,
    } = usePage<StatusAndReportsPageProps>().props;

    const [activeTab, setActiveTab] = useState<string>(
        tabKeys.includes(filters.tab || currentTab)
            ? filters.tab || currentTab
            : 'overview',
    );

    const [filterForm, setFilterForm] = useState<FilterForm>({
        tab: activeTab,
        search: filters.search ?? '',
        fiscal_year: filters.fiscal_year ?? '',
        period: filters.period ?? 'annual',
        month: filters.month ?? '',
        quarter: filters.quarter ?? '',
        date_from: filters.date_from ?? '',
        date_to: filters.date_to ?? '',
        status: filters.status ?? '',
        allocation_id: filters.allocation_id ?? '',
        sort: filters.sort ?? 'name_asc',
    });

    const [busy, setBusy] = useState(false);
    const [navigationError, setNavigationError] = useState<string | null>(null);
    const [showAdvancedFilters, setShowAdvancedFilters] = useState(false);
    const requestSeq = useRef(0);
    const searchTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const mounted = useRef(false);

    // Modals
    const [viewingAllocationId, setViewingAllocationId] = useState<string | null>(null);
    const [allocationDetails, setAllocationDetails] = useState<AllocationDetails | null>(null);
    const [loadingDetails, setLoadingDetails] = useState(false);

    const [selectedMandatoryRule, setSelectedMandatoryRule] = useState<MandatoryFundSummary | null>(null);
    const [previewReportKey, setPreviewReportKey] = useState<string | null>(null);
    const [selectedAuditEntry, setSelectedAuditEntry] = useState<any | null>(null);
    const [recordSearch, setRecordSearch] = useState('');

    const [uploadModalOpen, setUploadModalOpen] = useState(false);
    const [confirmPublish, setConfirmPublish] = useState<{
        year: number;
        month: number;
        publish: boolean;
        label: string;
    } | null>(null);

    // Publication manual form
    const [pubForm, setPubForm] = useState({
        year: new Date().getFullYear(),
        month: new Date().getMonth() + 1,
        publish: true,
    });

    // Attachment upload form
    const attachmentForm = useForm<{
        title: string;
        record_type: string;
        record_id: string;
        file: File | null;
    }>({
        title: '',
        record_type: 'general',
        record_id: '',
        file: null,
    });

    // Keep active tab in sync with prop changes
    useEffect(() => {
        if (filters.tab && tabKeys.includes(filters.tab)) {
            setActiveTab(filters.tab);
            setFilterForm((prev) => ({ ...prev, tab: filters.tab! }));
        }
    }, [filters.tab]);

    const navigate = useCallback(
        (nextTab: string, overrides: Partial<FilterForm> = {}) => {
            const payload = { ...filterForm, ...overrides, tab: nextTab };
            const sequence = ++requestSeq.current;
            setBusy(true);
            setNavigationError(null);
            setActiveTab(nextTab);
            setFilterForm(payload);

            router.get(baseUrl, payload, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onFinish: () => {
                    if (sequence !== requestSeq.current) {
                        return;
                    }
                    setBusy(false);
                },
                onError: () => {
                    if (sequence !== requestSeq.current) {
                        return;
                    }
                    setNavigationError('Financial records could not be loaded.');
                },
            });
        },
        [filterForm],
    );

    useEffect(() => {
        if (!mounted.current) {
            mounted.current = true;
            return;
        }
        if (filterForm.search === (filters.search ?? '')) {
            return;
        }
        if (searchTimer.current) {
            clearTimeout(searchTimer.current);
        }
        searchTimer.current = setTimeout(() => navigate(activeTab), 350);
        return () => {
            if (searchTimer.current) {
                clearTimeout(searchTimer.current);
            }
        };
    }, [filterForm.search]);

    const applyFilters = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        navigate(activeTab);
    };

    const clearFilters = () => {
        const empty: FilterForm = {
            tab: activeTab,
            search: '',
            fiscal_year: summaryCards?.has_annual_budget ? (filters.fiscal_year ?? '') : '',
            period: 'annual',
            month: '',
            quarter: '',
            date_from: '',
            date_to: '',
            status: '',
            allocation_id: '',
            sort: 'name_asc',
        };
        navigate(activeTab, empty);
    };

    const exportUrl = (type: string) => {
        const params = new URLSearchParams();
        if (filterForm.fiscal_year !== '') params.set('fiscal_year', String(filterForm.fiscal_year));
        if (filterForm.month !== '') params.set('month', String(filterForm.month));
        if (filterForm.quarter !== '') params.set('quarter', String(filterForm.quarter));
        if (filterForm.date_from !== '') params.set('date_from', filterForm.date_from);
        if (filterForm.date_to !== '') params.set('date_to', filterForm.date_to);
        if (filterForm.status !== '') params.set('status', filterForm.status);
        if (filterForm.allocation_id !== '') params.set('allocation_id', filterForm.allocation_id);
        if (filterForm.search !== '') params.set('search', filterForm.search);

        return `${baseUrl}/exports/${type}?${params.toString()}`;
    };

    const loadProjectDetails = async (id: string) => {
        setViewingAllocationId(id);
        setLoadingDetails(true);
        setAllocationDetails(null);

        try {
            const response = await axios.get<AllocationDetails>(
                `/admin/financial-disclosure/allocations/${id}`,
            );
            setAllocationDetails(response.data);
        } catch {
            setNavigationError('Failed to load project details.');
        } finally {
            setLoadingDetails(false);
        }
    };

    const handlePublishSubmit = (year: number, month: number, publish: boolean) => {
        setBusy(true);
        router.post(
            `${baseUrl}/publication`,
            { year, month, publish },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusy(false);
                    setConfirmPublish(null);
                },
                onError: () =>
                    setNavigationError('Failed to update publication status.'),
            },
        );
    };

    const handleAttachmentSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        attachmentForm.post('/admin/financial-disclosure/attachments', {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                attachmentForm.reset();
                setUploadModalOpen(false);
            },
        });
    };

    // Rows and datasets
    const allocationRows = allocations?.data ?? [];
    const auditRows = auditHistory?.data ?? [];
    const attachmentRows = Array.isArray(attachments)
        ? attachments
        : attachments?.data ?? [];

    const effectiveAnnualBudget = summaryCards?.annual_budget ?? summary.annual_budget;
    const hasAnnualBudget = summaryCards?.has_annual_budget ?? summary.has_annual_budget;
    const unallocatedBudget = summaryCards?.unallocated_budget ?? summary.unallocated_budget;

    // Selector options for attachment modal
    const currentRecordType = attachmentForm.data.record_type;
    const selectorItems =
        currentRecordType === 'disclosure_period'
            ? selectorOptions?.disclosure_periods ?? []
            : currentRecordType === 'allocation'
            ? selectorOptions?.allocations ?? []
            : currentRecordType === 'collection'
            ? selectorOptions?.collections ?? []
            : currentRecordType === 'disbursement'
            ? selectorOptions?.disbursements ?? []
            : [];

    return (
        <>
            <Head title="Status & Reports — Financial Disclosure" />
            <AdminLayout active="financial-disclosure-status-reports">
                <div className="mx-auto max-w-7xl space-y-6 p-4 sm:p-6 lg:p-8">
                    {/* Header */}
                    <FinancialPageHeader
                        eyebrow="Financial Disclosure / Admin"
                        title="Status & Reports"
                        description="Monitor barangay finances and manage financial reports."
                    />

                    {/* Alerts */}
                    <FinancialAlert
                        success={flash?.success}
                        error={navigationError ?? flash?.error}
                    />

                    {/* Actionable Warnings Only */}
                    {summary.reconciliation_required ? (
                        <FinancialNotice
                            title="Budget reconciliation notice"
                            tone="warning"
                        >
                            {hasAnnualBudget
                                ? 'Some allocations in this scope are not linked to an approved annual budget.'
                                : 'No approved annual budget is set for this fiscal year. Unallocated figures require budget approval.'}{' '}
                            Verify allocations in the Allocation module.
                        </FinancialNotice>
                    ) : null}

                    {/* Four Primary Summary Cards */}
                    <section aria-labelledby="primary-metrics">
                        <h2 id="primary-metrics" className="sr-only">
                            Primary Financial Metrics
                        </h2>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <FinancialMetric
                                label="Annual Budget"
                                value={
                                    hasAnnualBudget && effectiveAnnualBudget !== null && effectiveAnnualBudget !== undefined
                                        ? formatCurrency(effectiveAnnualBudget)
                                        : 'Not Set'
                                }
                                hint={
                                    hasAnnualBudget && summaryCards?.original_budget
                                        ? `Original: ${formatCurrency(summaryCards.original_budget)} · Signed Amendments: ${formatCurrency(summaryCards.annual_amendments ?? 0)}`
                                        : 'Approved barangay annual budget appropriation.'
                                }
                                icon={Landmark}
                            />
                            <FinancialMetric
                                label="Total Collections"
                                value={formatCurrency(
                                    summaryCards?.total_collections ?? summary.total_collections ?? 0,
                                )}
                                hint="Recognized, non-voided, non-waived revenue."
                                icon={Banknote}
                            />
                            <FinancialMetric
                                label="Total Disbursed"
                                value={formatCurrency(
                                    summaryCards?.total_disbursed ?? summary.total_disbursements ?? 0,
                                )}
                                hint="Actual released project expenditures."
                                icon={Wallet}
                            />
                            <FinancialMetric
                                label="Unallocated Budget"
                                value={
                                    hasAnnualBudget && unallocatedBudget !== null && unallocatedBudget !== undefined
                                        ? formatCurrency(unallocatedBudget)
                                        : 'Not Available'
                                }
                                hint={
                                    hasAnnualBudget
                                        ? 'Effective annual budget minus allocated projects.'
                                        : 'Requires an approved annual budget.'
                                }
                                icon={ShieldCheck}
                            />
                        </div>
                    </section>

                    {/* Six Horizontal Tabs Navigation */}
                    <nav
                        aria-label="Status & Reports Sections"
                        className="border-line-soft bg-surface flex gap-1.5 overflow-x-auto rounded-xl border p-1.5 shadow-sm"
                    >
                        {tabs.map((key) => {
                            const Icon = tabIcons[key] ?? BarChart3;
                            const isActive = activeTab === key;
                            return (
                                <button
                                    key={key}
                                    type="button"
                                    disabled={busy}
                                    onClick={() => navigate(key)}
                                    role="tab"
                                    aria-selected={isActive}
                                    className={`inline-flex items-center gap-2 rounded-lg px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition disabled:opacity-60 ${
                                        isActive
                                            ? 'bg-brand text-white shadow-sm'
                                            : 'text-ink-muted hover:text-ink-strong hover:bg-white'
                                    }`}
                                >
                                    <Icon className="size-4" />
                                    <span>{tabLabels[key] ?? key}</span>
                                </button>
                            );
                        })}
                    </nav>

                    {/* Compact Filters Section */}
                    <section
                        aria-label="Report Filters"
                        className="border-line-soft rounded-xl border bg-white p-4 shadow-sm"
                    >
                        <form
                            onSubmit={applyFilters}
                            className="flex flex-wrap items-end gap-3"
                        >
                            {/* Fiscal Year */}
                            <div className="w-36">
                                <FinancialField label="Fiscal Year">
                                    <select
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        value={filterForm.fiscal_year}
                                        onChange={(e) =>
                                            setFilterForm({
                                                ...filterForm,
                                                fiscal_year:
                                                    e.target.value === ''
                                                        ? ''
                                                        : Number(e.target.value),
                                            })
                                        }
                                    >
                                        <option value="">Current FY</option>
                                        {fiscalYears.map((yr) => (
                                            <option key={yr} value={yr}>
                                                FY {yr}
                                            </option>
                                        ))}
                                    </select>
                                </FinancialField>
                            </div>

                            {/* Reporting Period */}
                            <div className="w-36">
                                <FinancialField label="Period Type">
                                    <select
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        value={filterForm.period}
                                        onChange={(e) => {
                                            const p = e.target.value;
                                            setFilterForm({
                                                ...filterForm,
                                                period: p,
                                                month: p === 'monthly' ? filterForm.month || 1 : '',
                                                quarter: p === 'quarterly' ? filterForm.quarter || 1 : '',
                                                date_from: p === 'custom' ? filterForm.date_from : '',
                                                date_to: p === 'custom' ? filterForm.date_to : '',
                                            });
                                        }}
                                    >
                                        <option value="annual">Annual</option>
                                        <option value="quarterly">Quarterly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="custom">Custom Range</option>
                                    </select>
                                </FinancialField>
                            </div>

                            {filterForm.period === 'custom' ? (
                                <>
                                    <div className="w-36">
                                        <FinancialField label="Date From">
                                            <input
                                                type="date"
                                                className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                                value={filterForm.date_from}
                                                onChange={(e) =>
                                                    setFilterForm({
                                                        ...filterForm,
                                                        date_from: e.target.value,
                                                    })
                                                }
                                            />
                                        </FinancialField>
                                    </div>
                                    <div className="w-36">
                                        <FinancialField label="Date To">
                                            <input
                                                type="date"
                                                className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                                value={filterForm.date_to}
                                                onChange={(e) =>
                                                    setFilterForm({
                                                        ...filterForm,
                                                        date_to: e.target.value,
                                                    })
                                                }
                                            />
                                        </FinancialField>
                                    </div>
                                </>
                            ) : null}

                            {/* Quarter Selector */}
                            {filterForm.period === 'quarterly' ? (
                                <div className="w-32">
                                    <FinancialField label="Quarter">
                                        <select
                                            className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                            value={filterForm.quarter}
                                            onChange={(e) =>
                                                setFilterForm({
                                                    ...filterForm,
                                                    quarter:
                                                        e.target.value === ''
                                                            ? ''
                                                            : Number(e.target.value),
                                                })
                                            }
                                        >
                                            <option value="1">Q1 (Jan–Mar)</option>
                                            <option value="2">Q2 (Apr–Jun)</option>
                                            <option value="3">Q3 (Jul–Sep)</option>
                                            <option value="4">Q4 (Oct–Dec)</option>
                                        </select>
                                    </FinancialField>
                                </div>
                            ) : null}

                            {/* Month Selector */}
                            {filterForm.period === 'monthly' ? (
                                <div className="w-36">
                                    <FinancialField label="Month">
                                        <select
                                            className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                            value={filterForm.month}
                                            onChange={(e) =>
                                                setFilterForm({
                                                    ...filterForm,
                                                    month:
                                                        e.target.value === ''
                                                            ? ''
                                                            : Number(e.target.value),
                                                })
                                            }
                                        >
                                            {[
                                                'January',
                                                'February',
                                                'March',
                                                'April',
                                                'May',
                                                'June',
                                                'July',
                                                'August',
                                                'September',
                                                'October',
                                                'November',
                                                'December',
                                            ].map((name, i) => (
                                                <option key={i + 1} value={i + 1}>
                                                    {name}
                                                </option>
                                            ))}
                                        </select>
                                    </FinancialField>
                                </div>
                            ) : null}

                            {/* Search (when relevant) */}
                            {(activeTab === 'budget_status' || activeTab === 'activity_history') ? (
                                <div className="min-w-[200px] flex-1">
                                    <FinancialField label="Search">
                                        <input
                                            type="text"
                                            className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                            placeholder={
                                                activeTab === 'budget_status'
                                                    ? 'Search project or reference...'
                                                    : 'Search activity or actor...'
                                            }
                                            value={filterForm.search}
                                            onChange={(e) =>
                                                setFilterForm({
                                                    ...filterForm,
                                                    search: e.target.value,
                                                })
                                            }
                                        />
                                    </FinancialField>
                                </div>
                            ) : null}

                            {/* Filter Buttons */}
                            <div className="flex items-center gap-2">
                                <FinancialActionButton type="submit" disabled={busy}>
                                    <Filter className="size-3.5" />
                                    Filter
                                </FinancialActionButton>
                                <FinancialActionButton
                                    type="button"
                                    variant="secondary"
                                    onClick={clearFilters}
                                    disabled={busy}
                                >
                                    Reset
                                </FinancialActionButton>
                                {activeTab === 'budget_status' ? (
                                    <button
                                        type="button"
                                        onClick={() => setShowAdvancedFilters((prev) => !prev)}
                                        className="text-brand-deep hover:underline px-2 py-1.5 text-xs font-semibold"
                                    >
                                        {showAdvancedFilters ? 'Hide advanced' : 'More filters'}
                                    </button>
                                ) : null}
                            </div>
                        </form>
                        {showAdvancedFilters && activeTab === 'budget_status' ? (
                            <div className="border-line-soft mt-3 grid grid-cols-1 gap-3 border-t pt-3 sm:grid-cols-3">
                                <FinancialField label="Status">
                                    <select
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        value={filterForm.status}
                                        onChange={(e) =>
                                            setFilterForm({ ...filterForm, status: e.target.value })
                                        }
                                    >
                                        <option value="">All statuses</option>
                                        {(filterOptions?.statuses ?? []).map((s) => (
                                            <option key={s} value={s}>{s}</option>
                                        ))}
                                    </select>
                                </FinancialField>
                                <FinancialField label="Program / Project">
                                    <select
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        value={filterForm.allocation_id}
                                        onChange={(e) =>
                                            setFilterForm({ ...filterForm, allocation_id: e.target.value })
                                        }
                                    >
                                        <option value="">All projects</option>
                                        {(filterOptions?.allocations ?? []).map((a) => (
                                            <option key={a.id} value={a.id}>{a.label}</option>
                                        ))}
                                    </select>
                                </FinancialField>
                                <FinancialField label="Sort Order">
                                    <select
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        value={filterForm.sort}
                                        onChange={(e) =>
                                            setFilterForm({ ...filterForm, sort: e.target.value })
                                        }
                                    >
                                        <option value="name_asc">Name (A–Z)</option>
                                        <option value="name_desc">Name (Z–A)</option>
                                        <option value="amount_desc">Allocated (High–Low)</option>
                                        <option value="amount_asc">Allocated (Low–High)</option>
                                        <option value="used_desc">Used (High–Low)</option>
                                    </select>
                                </FinancialField>
                            </div>
                        ) : null}
                    </section>

                    {/* ========================================================================= */}
                    {/* TAB 1: OVERVIEW */}
                    {/* ========================================================================= */}
                    {activeTab === 'overview' ? (
                        <div className="space-y-6">
                            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                                {/* Budget Utilization Card */}
                                <FinancialSection
                                    id="budget-utilization-panel"
                                    title="Budget Utilization"
                                    description="Authoritative allocation balances and expenditure execution rate."
                                >
                                    <div className="border-line-soft space-y-4 rounded-xl border bg-white p-5 shadow-sm">
                                        {/* Progress Bar */}
                                        <div>
                                            <div className="flex items-center justify-between text-sm font-medium">
                                                <span className="text-ink-muted">
                                                    Execution Rate
                                                </span>
                                                <span className="text-ink-strong font-bold">
                                                    {budgetUtilization?.budget_utilization_percentage ??
                                                        summary.percentage_used}
                                                    %
                                                </span>
                                            </div>
                                            <div className="bg-canvas mt-2 h-3 w-full overflow-hidden rounded-full">
                                                <div
                                                    className="bg-brand h-full rounded-full transition-all duration-500"
                                                    style={{
                                                        width: `${Math.min(
                                                            budgetUtilization?.budget_utilization_percentage ??
                                                                summary.percentage_used,
                                                            100,
                                                        )}%`,
                                                    }}
                                                />
                                            </div>
                                        </div>

                                        {/* Breakdown List */}
                                        <FinancialDetailList
                                            items={[
                                                {
                                                    label: 'Effective Annual Budget',
                                                    value: formatCurrency(
                                                        budgetUtilization?.effective_annual_budget ??
                                                            summary.adjusted_budget,
                                                    ),
                                                },
                                                {
                                                    label: 'Total Allocated',
                                                    value: formatCurrency(
                                                        budgetUtilization?.total_allocated ??
                                                            summary.adjusted_budget,
                                                    ),
                                                },
                                                {
                                                    label: 'Actual Disbursed',
                                                    value: formatCurrency(
                                                        budgetUtilization?.actual_disbursed ??
                                                            summary.used_budget,
                                                    ),
                                                },
                                                {
                                                    label: 'Outstanding Commitments',
                                                    value: formatCurrency(
                                                        budgetUtilization?.outstanding_commitments ??
                                                            summary.reserved_budget,
                                                    ),
                                                },
                                                {
                                                    label: 'Remaining Allocated Balance',
                                                    value: formatCurrency(
                                                        budgetUtilization?.remaining_allocated_balance ??
                                                            summary.available_balance,
                                                    ),
                                                },
                                                {
                                                    label: 'Available Project Balance',
                                                    value: formatCurrency(
                                                        budgetUtilization?.available_project_balance ??
                                                            summary.available_for_disbursement,
                                                    ),
                                                },
                                                {
                                                    label: 'Unallocated Annual Budget',
                                                    value:
                                                        unallocatedBudget !== null && unallocatedBudget !== undefined
                                                            ? formatCurrency(unallocatedBudget)
                                                            : 'Not Available',
                                                },
                                            ]}
                                        />
                                    </div>
                                </FinancialSection>

                                {/* Income Breakdown Card */}
                                <FinancialSection
                                    id="income-breakdown-panel"
                                    title="Recognized Income Breakdown"
                                    description="Actual non-voided, non-waived revenues grouped by verified collection type."
                                >
                                    <div className="border-line-soft space-y-4 rounded-xl border bg-white p-5 shadow-sm">
                                        {(!incomeBreakdown || incomeBreakdown.length === 0) ? (
                                            <p className="text-ink-muted py-6 text-center text-sm">
                                                No verified collections recorded for this period.
                                            </p>
                                        ) : (
                                            <div className="space-y-3">
                                                {incomeBreakdown.map((item) => {
                                                    const totalInc =
                                                        summaryCards?.total_collections ??
                                                        summary.total_collections;
                                                    const pct =
                                                        totalInc > 0
                                                            ? Math.round(
                                                                  (item.amount /
                                                                      totalInc) *
                                                                      100,
                                                              )
                                                            : 0;
                                                    return (
                                                        <div
                                                            key={item.source}
                                                            className="border-line-soft bg-surface rounded-lg border p-3"
                                                        >
                                                            <div className="flex items-center justify-between text-sm">
                                                                <span className="text-ink-strong font-medium">
                                                                    {item.source}
                                                                </span>
                                                                <span className="text-ink-strong font-semibold">
                                                                    {formatCurrency(
                                                                        item.amount,
                                                                    )}
                                                                </span>
                                                            </div>
                                                            <div className="text-ink-muted mt-1 flex items-center justify-between text-xs">
                                                                <span>
                                                                    {item.transaction_count}{' '}
                                                                    transaction
                                                                    {item.transaction_count ===
                                                                    1
                                                                        ? ''
                                                                        : 's'}
                                                                </span>
                                                                <span>{pct}% of income</span>
                                                            </div>
                                                        </div>
                                                    );
                                                })}
                                                <div className="border-line-soft border-t pt-2 flex items-center justify-between text-sm font-semibold">
                                                    <span className="text-ink">
                                                        Total Realized Revenue
                                                    </span>
                                                    <span className="text-brand-deep">
                                                        {formatCurrency(
                                                            summaryCards?.total_collections ??
                                                                summary.total_collections,
                                                        )}
                                                    </span>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </FinancialSection>
                            </div>
                        </div>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* TAB 2: BUDGET STATUS */}
                    {/* ========================================================================= */}
                    {activeTab === 'budget_status' ? (
                        <FinancialSection
                            id="budget-status-panel"
                            title="Budget Status per Program / Project"
                            description="Authoritative program allocations, released disbursements, commitments, and available balances."
                        >
                            <FinancialTableShell>
                                <table className="text-ink-muted w-full min-w-[960px] text-left text-sm">
                                    <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Program / Project</th>
                                            <th className="px-4 py-3">Category</th>
                                            <th className="px-4 py-3 text-right">Allocated Amount</th>
                                            <th className="px-4 py-3 text-right">Amount Used</th>
                                            <th className="px-4 py-3 text-right">Committed Funds</th>
                                            <th className="px-4 py-3 text-right">Available Balance</th>
                                            <th className="px-4 py-3 text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-line-soft divide-y">
                                        {allocationRows.length === 0 ? (
                                            <FinancialEmptyTableRow
                                                colSpan={7}
                                                title="No program allocations found"
                                                description="No allocation records match the current fiscal year and filter criteria."
                                            />
                                        ) : (
                                            allocationRows.map((row) => (
                                                <tr key={row.id} className="bg-white hover:bg-slate-50/50">
                                                    <td className="px-4 py-3">
                                                        <div className="text-ink-strong font-medium">
                                                            {row.name}
                                                        </div>
                                                        <div className="text-ink-muted text-xs">
                                                            FY {row.fiscal_year} · {row.source}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <FinancialStatusBadge tone="neutral">
                                                            {row.category}
                                                        </FinancialStatusBadge>
                                                    </td>
                                                    <td className="tnum px-4 py-3 text-right font-medium">
                                                        {formatCurrency(
                                                            (row as any).effective_allocation ??
                                                                row.amount_approved + (row.amendments ?? 0),
                                                        )}
                                                    </td>
                                                    <td className="tnum px-4 py-3 text-right text-emerald-700">
                                                        {formatCurrency(row.amount_used)}
                                                    </td>
                                                    <td className="tnum px-4 py-3 text-right text-amber-700">
                                                        {formatCurrency(
                                                            (row as any).committed_funds ??
                                                                (row as any).reserved_budget ??
                                                                0,
                                                        )}
                                                    </td>
                                                    <td className="tnum px-4 py-3 text-right font-semibold text-brand-deep">
                                                        {formatCurrency(
                                                            (row as any).available_balance ??
                                                                row.remaining_balance,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-center">
                                                        <button
                                                            type="button"
                                                            onClick={() => loadProjectDetails(row.id)}
                                                            className="text-brand-deep hover:bg-brand-soft inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-semibold transition"
                                                        >
                                                            <Eye className="size-3.5" />
                                                            View
                                                        </button>
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </FinancialTableShell>

                            {allocations ? (
                                <Pagination
                                    paginator={allocations as any}
                                    label="Budget status"
                                />
                            ) : null}
                        </FinancialSection>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* TAB 3: MANDATORY FUNDS */}
                    {/* ========================================================================= */}
                    {activeTab === 'mandatory_funds' ? (
                        <FinancialSection
                            id="mandatory-funds-panel"
                            title="Mandatory Statutory Funds Monitoring"
                            description="Statutory percentage compliance for Development Fund, LDRRMF, SK, GAD, and LCPC."
                        >
                            <FinancialTableShell>
                                <table className="text-ink-muted w-full min-w-[960px] text-left text-sm">
                                    <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Fund Name</th>
                                            <th className="px-4 py-3 text-center">Required %</th>
                                            <th className="px-4 py-3 text-right">Required Amount</th>
                                            <th className="px-4 py-3 text-right">Allocated Amount</th>
                                            <th className="px-4 py-3 text-right">Utilized Amount</th>
                                            <th className="px-4 py-3 text-right">Remaining Balance</th>
                                            <th className="px-4 py-3 text-center">Status</th>
                                            <th className="px-4 py-3 text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-line-soft divide-y">
                                        {(!mandatoryFunds || mandatoryFunds.length === 0) ? (
                                            <FinancialEmptyTableRow
                                                colSpan={8}
                                                title="No mandatory fund rules active"
                                                description="Mandatory fund rules could not be loaded for this fiscal year."
                                            />
                                        ) : (
                                            mandatoryFunds.map((fund) => {
                                                const tone =
                                                    fund.compliance_status === 'Compliant'
                                                        ? 'success'
                                                        : fund.compliance_status === 'Shortfall'
                                                        ? 'danger'
                                                        : 'warning';
                                                return (
                                                    <tr key={fund.code} className="bg-white hover:bg-slate-50/50">
                                                        <td className="px-4 py-3 font-medium text-ink-strong">
                                                            {fund.label}
                                                            <div className="text-ink-muted text-xs font-normal">
                                                                Basis: {fund.calculation_basis}
                                                            </div>
                                                        </td>
                                                        <td className="px-4 py-3 text-center font-medium">
                                                            {fund.required_percentage}%
                                                        </td>
                                                        <td className="tnum px-4 py-3 text-right">
                                                            {formatCurrency(fund.required_budget)}
                                                        </td>
                                                        <td className="tnum px-4 py-3 text-right font-medium">
                                                            {formatCurrency(fund.actual_allocated_budget)}
                                                        </td>
                                                        <td className="tnum px-4 py-3 text-right">
                                                            {formatCurrency(fund.amount_used)}
                                                        </td>
                                                        <td className="tnum px-4 py-3 text-right font-semibold">
                                                            {formatCurrency(fund.remaining_allocated_budget)}
                                                        </td>
                                                        <td className="px-4 py-3 text-center">
                                                            <FinancialStatusBadge tone={tone}>
                                                                {fund.compliance_status}
                                                            </FinancialStatusBadge>
                                                        </td>
                                                        <td className="px-4 py-3 text-center">
                                                            <button
                                                                type="button"
                                                                onClick={() => setSelectedMandatoryRule(fund)}
                                                                className="text-brand-deep hover:bg-brand-soft inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-semibold transition"
                                                            >
                                                                <Eye className="size-3.5" />
                                                                Rules
                                                            </button>
                                                        </td>
                                                    </tr>
                                                );
                                            })
                                        )}
                                    </tbody>
                                </table>
                            </FinancialTableShell>
                        </FinancialSection>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* TAB 4: FINANCIAL REPORTS */}
                    {/* ========================================================================= */}
                    {activeTab === 'financial_reports' ? (
                        <FinancialSection
                            id="financial-reports-panel"
                            title="Structured Financial Reports"
                            description="Generate, preview, and download authoritative barangay financial statements."
                        >
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                {(reportDefinitions ?? []).map((report) => (
                                    <div
                                        key={report.key}
                                        className="border-line-soft flex flex-col justify-between rounded-xl border bg-white p-5 shadow-sm transition hover:shadow-md"
                                    >
                                        <div className="space-y-2">
                                            <div className="flex items-start justify-between gap-2">
                                                <h3 className="text-ink-strong text-base font-semibold">
                                                    {report.title}
                                                </h3>
                                                <span className="bg-brand-soft text-brand-deep inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium">
                                                    CSV
                                                </span>
                                            </div>
                                            <p className="text-ink-muted text-xs leading-relaxed">
                                                {report.description}
                                            </p>
                                        </div>

                                        <div className="mt-5 border-line-soft border-t pt-4 flex items-center justify-between">
                                            <button
                                                type="button"
                                                onClick={() => setPreviewReportKey(report.key)}
                                                className="text-brand-deep hover:bg-brand-soft inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold transition"
                                            >
                                                <Eye className="size-3.5" />
                                                View Preview
                                            </button>
                                            <a
                                                href={exportUrl(report.export_type)}
                                                className="bg-brand hover:bg-brand-deep inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold text-white transition shadow-sm"
                                            >
                                                <Download className="size-3.5" />
                                                Download
                                            </a>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </FinancialSection>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* TAB 5: DISCLOSURE */}
                    {/* ========================================================================= */}
                    {activeTab === 'disclosure' ? (
                        <div className="space-y-6">
                            {/* Publication Management */}
                            <FinancialSection
                                id="publication-panel"
                                title="Disclosure Publication Management"
                                description="Manage monthly financial disclosure publication accessible to barangay residents."
                            >
                                <div className="border-line-soft space-y-4 rounded-xl border bg-white p-5 shadow-sm">
                                    {/* Publication Controls */}
                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            setConfirmPublish({
                                                year: pubForm.year,
                                                month: pubForm.month,
                                                publish: pubForm.publish,
                                                label: sprintf('%d-%02d', pubForm.year, pubForm.month),
                                            });
                                        }}
                                        className="grid grid-cols-1 gap-3 sm:grid-cols-4"
                                    >
                                        <FinancialField label="Year" required>
                                            <input
                                                type="number"
                                                className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                                value={pubForm.year}
                                                onChange={(e) =>
                                                    setPubForm({
                                                        ...pubForm,
                                                        year: Number(e.target.value),
                                                    })
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Month" required>
                                            <select
                                                className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                                value={pubForm.month}
                                                onChange={(e) =>
                                                    setPubForm({
                                                        ...pubForm,
                                                        month: Number(e.target.value),
                                                    })
                                                }
                                            >
                                                {Array.from({ length: 12 }).map((_, i) => (
                                                    <option key={i + 1} value={i + 1}>
                                                        Month {i + 1}
                                                    </option>
                                                ))}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Action" required>
                                            <select
                                                className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                                value={pubForm.publish ? 'publish' : 'unpublish'}
                                                onChange={(e) =>
                                                    setPubForm({
                                                        ...pubForm,
                                                        publish: e.target.value === 'publish',
                                                    })
                                                }
                                            >
                                                <option value="publish">Publish for Residents</option>
                                                <option value="unpublish">Unpublish</option>
                                            </select>
                                        </FinancialField>
                                        <div className="flex items-end">
                                            <FinancialActionButton
                                                type="submit"
                                                disabled={busy}
                                            >
                                                Save Period
                                            </FinancialActionButton>
                                        </div>
                                    </form>

                                    {/* Existing Published Periods List */}
                                    <div className="border-line-soft border-t pt-4">
                                        <h4 className="text-ink-strong text-xs font-semibold uppercase tracking-wider mb-3">
                                            Disclosure Periods Status
                                        </h4>
                                        <div className="space-y-2">
                                            {(!publicationPeriods || publicationPeriods.length === 0) ? (
                                                <p className="text-ink-muted text-sm py-2">
                                                    No disclosure periods have been created yet.
                                                </p>
                                            ) : (
                                                (publicationPeriods ?? []).map((item) => (
                                                    <div
                                                        key={item.id}
                                                        className="border-line-soft bg-surface flex items-center justify-between rounded-lg border px-4 py-3"
                                                    >
                                                        <div>
                                                            <div className="flex items-center gap-2">
                                                                <span className="text-ink-strong text-sm font-semibold">
                                                                    {item.label}
                                                                </span>
                                                                <FinancialStatusBadge
                                                                    tone={item.is_published ? 'success' : 'neutral'}
                                                                >
                                                                    {item.is_published
                                                                        ? 'Published'
                                                                        : 'Unpublished'}
                                                                </FinancialStatusBadge>
                                                            </div>
                                                            <p className="text-ink-muted text-xs mt-0.5">
                                                                {item.is_published
                                                                    ? `Published by ${item.published_by} on ${item.published_at}`
                                                                    : 'Not accessible to residents.'}
                                                            </p>
                                                        </div>
                                                        <div className="flex items-center gap-3">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    navigate('financial_reports', {
                                                                        fiscal_year: item.year,
                                                                        month: item.month,
                                                                        period: 'monthly',
                                                                    })
                                                                }
                                                                className="text-brand-deep text-xs font-semibold underline"
                                                            >
                                                                View
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setConfirmPublish({
                                                                        year: item.year,
                                                                        month: item.month,
                                                                        publish: !item.is_published,
                                                                        label: item.label,
                                                                    })
                                                                }
                                                                className={`text-xs font-semibold underline ${
                                                                    item.is_published
                                                                        ? 'text-destructive'
                                                                        : 'text-brand-deep'
                                                                }`}
                                                            >
                                                                {item.is_published
                                                                    ? 'Unpublish'
                                                                    : 'Publish'}
                                                            </button>
                                                        </div>
                                                    </div>
                                                ))
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </FinancialSection>

                            {/* Supporting Financial Documents */}
                            <FinancialSection
                                id="documents-panel"
                                title="Supporting Financial Documents"
                                description="Upload and manage supporting vouchers, receipts, and disclosure documents."
                            >
                                <div className="space-y-4">
                                    <div className="flex justify-end">
                                        <FinancialActionButton
                                            type="button"
                                            onClick={() => setUploadModalOpen(true)}
                                        >
                                            <Upload className="size-4" />
                                            Upload Document
                                        </FinancialActionButton>
                                    </div>
                                    <FinancialTableShell>
                                        <table className="text-ink-muted w-full min-w-[760px] text-left text-sm">
                                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                                            <tr>
                                                <th className="px-4 py-3">Document Title</th>
                                                <th className="px-4 py-3">Record Type</th>
                                                <th className="px-4 py-3">Uploaded By</th>
                                                <th className="px-4 py-3">Upload Date</th>
                                                <th className="px-4 py-3 text-center">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-line-soft divide-y">
                                            {attachmentRows.length === 0 ? (
                                                <FinancialEmptyTableRow
                                                    colSpan={5}
                                                    title="No documents uploaded"
                                                    description="Upload PDF or image vouchers, receipts, and statutory records."
                                                />
                                            ) : (
                                                attachmentRows.map((doc: any) => (
                                                    <tr key={doc.id} className="bg-white hover:bg-slate-50/50">
                                                        <td className="px-4 py-3 font-medium text-ink-strong">
                                                            <div className="flex items-center gap-2">
                                                                <Paperclip className="size-4 text-ink-muted" />
                                                                <span>{doc.title}</span>
                                                            </div>
                                                        </td>
                                                        <td className="px-4 py-3">
                                                            <span className="capitalize">{doc.record_type.replace('_', ' ')}</span>
                                                        </td>
                                                        <td className="px-4 py-3">
                                                            {doc.uploaded_by}
                                                        </td>
                                                        <td className="px-4 py-3">
                                                            {formatDate(doc.uploaded_at)}
                                                        </td>
                                                        <td className="px-4 py-3 text-center">
                                                            <div className="flex items-center justify-center gap-3">
                                                                <a
                                                                    href={doc.url}
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    className="text-brand-deep hover:underline text-xs font-semibold"
                                                                >
                                                                    View
                                                                </a>
                                                                <a
                                                                    href={doc.download_url}
                                                                    className="text-brand-deep hover:underline text-xs font-semibold inline-flex items-center gap-1"
                                                                >
                                                                    <Download className="size-3" />
                                                                    Download
                                                                </a>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </FinancialTableShell>

                                {attachments && !Array.isArray(attachments) ? (
                                    <Pagination
                                        paginator={attachments as any}
                                        label="Supporting documents"
                                    />
                                ) : null}
                                </div>
                            </FinancialSection>
                        </div>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* TAB 6: ACTIVITY HISTORY */}
                    {/* ========================================================================= */}
                    {activeTab === 'activity_history' ? (
                        <FinancialSection
                            id="activity-history-panel"
                            title="Financial Activity History"
                            description="Audited events for budget approvals, amendments, disbursements, and publications."
                        >
                            <FinancialTableShell>
                                <table className="text-ink-muted w-full min-w-[800px] text-left text-sm">
                                    <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Timestamp</th>
                                            <th className="px-4 py-3">Activity</th>
                                            <th className="px-4 py-3">Related Record</th>
                                            <th className="px-4 py-3">Performed By</th>
                                            <th className="px-4 py-3">Details</th>
                                            <th className="px-4 py-3 text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-line-soft divide-y">
                                        {auditRows.length === 0 ? (
                                            <FinancialEmptyTableRow
                                                colSpan={6}
                                                title="No activity records found"
                                                description="Financial transactions and events will appear here as they are processed."
                                            />
                                        ) : (
                                            auditRows.map((entry) => (
                                                <tr key={entry.id} className="bg-white hover:bg-slate-50/50">
                                                    <td className="px-4 py-3 text-xs text-ink-muted whitespace-nowrap">
                                                        {formatDate(entry.created_at)}
                                                    </td>
                                                    <td className="px-4 py-3 font-medium text-ink-strong">
                                                        {(entry as any).event_label ?? entry.event}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        {entry.entity_type ?? 'Financial Record'}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        {entry.actor}
                                                    </td>
                                                    <td className="px-4 py-3 text-xs text-ink-muted max-w-xs truncate">
                                                        {entry.context && Object.keys(entry.context).length > 0
                                                            ? Object.entries(entry.context)
                                                                  .filter(([_, v]) => v !== null && v !== '')
                                                                  .map(([k, v]) => `${k}: ${v}`)
                                                                  .join(' · ')
                                                            : '—'}
                                                    </td>
                                                    <td className="px-4 py-3 text-center">
                                                        <button
                                                            type="button"
                                                            onClick={() => setSelectedAuditEntry(entry)}
                                                            className="text-brand-deep hover:bg-brand-soft inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-semibold transition"
                                                        >
                                                            <Eye className="size-3.5" />
                                                            View
                                                        </button>
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </FinancialTableShell>

                            {auditHistory ? (
                                <Pagination
                                    paginator={auditHistory as any}
                                    label="Activity history"
                                />
                            ) : null}
                        </FinancialSection>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* MODAL 1: PROJECT ALLOCATION DETAILS POPUP */}
                    {/* ========================================================================= */}
                    {viewingAllocationId ? (
                        <FinancialModal
                            title="Program / Project Allocation Details"
                            description="Comprehensive allocation balances, approved amendments, and linked disbursements."
                            onClose={() => {
                                setViewingAllocationId(null);
                                setAllocationDetails(null);
                            }}
                            wide
                        >
                            {loadingDetails ? (
                                <div className="py-12 text-center text-sm text-ink-muted">
                                    Loading project details...
                                </div>
                            ) : allocationDetails ? (
                                <div className="space-y-6">
                                    {/* Overview Header Details */}
                                    <div className="grid grid-cols-2 gap-4 rounded-xl bg-slate-50 p-4 sm:grid-cols-4">
                                        <div>
                                            <span className="text-xs text-ink-muted uppercase">Project Name</span>
                                            <p className="font-semibold text-ink-strong">{allocationDetails.allocation.name}</p>
                                        </div>
                                        <div>
                                            <span className="text-xs text-ink-muted uppercase">Fiscal Year</span>
                                            <p className="font-semibold text-ink-strong">FY {allocationDetails.allocation.fiscal_year}</p>
                                        </div>
                                        <div>
                                            <span className="text-xs text-ink-muted uppercase">Category</span>
                                            <p className="font-semibold text-ink-strong">{allocationDetails.allocation.category}</p>
                                        </div>
                                        <div>
                                            <span className="text-xs text-ink-muted uppercase">Funding Source</span>
                                            <p className="font-semibold text-ink-strong">{allocationDetails.allocation.source}</p>
                                        </div>
                                    </div>

                                    {/* Authoritative Balances */}
                                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                        <div className="rounded-lg border border-line-soft p-3">
                                            <span className="text-xs text-ink-muted">Original Approved</span>
                                            <p className="text-base font-bold text-ink-strong">
                                                {formatCurrency(allocationDetails.balance.approved)}
                                            </p>
                                        </div>
                                        <div className="rounded-lg border border-line-soft p-3">
                                            <span className="text-xs text-ink-muted">Approved Amendments</span>
                                            <p className="text-base font-bold text-ink-strong">
                                                {formatCurrency(allocationDetails.balance.amendments)}
                                            </p>
                                        </div>
                                        <div className="rounded-lg border border-line-soft p-3">
                                            <span className="text-xs text-ink-muted">Actual Disbursed</span>
                                            <p className="text-base font-bold text-emerald-700">
                                                {formatCurrency(allocationDetails.balance.used)}
                                            </p>
                                        </div>
                                        <div className="rounded-lg border border-line-soft p-3">
                                            <span className="text-xs text-ink-muted">Available Balance</span>
                                            <p className="text-base font-bold text-brand-deep">
                                                {formatCurrency(allocationDetails.balance.available_for_disbursement)}
                                            </p>
                                        </div>
                                    </div>

                                    {/* Linked Disbursements */}
                                    <div>
                                        <h4 className="text-xs font-semibold text-ink-muted uppercase tracking-wider mb-2">
                                            Linked Disbursements ({allocationDetails.disbursements.length})
                                        </h4>
                                        <div className="max-h-48 overflow-y-auto rounded-lg border border-line-soft">
                                            <table className="w-full text-left text-xs">
                                                <thead className="bg-canvas uppercase text-ink-muted">
                                                    <tr>
                                                        <th className="px-3 py-2">Date</th>
                                                        <th className="px-3 py-2">Payee</th>
                                                        <th className="px-3 py-2 text-right">Amount</th>
                                                        <th className="px-3 py-2 text-center">Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-line-soft">
                                                    {allocationDetails.disbursements.length === 0 ? (
                                                        <tr>
                                                            <td colSpan={4} className="p-3 text-center text-ink-muted">
                                                                No disbursements recorded.
                                                            </td>
                                                        </tr>
                                                    ) : (
                                                        allocationDetails.disbursements.map((d) => (
                                                            <tr key={d.id}>
                                                                <td className="px-3 py-2">{d.disbursement_date ?? '—'}</td>
                                                                <td className="px-3 py-2 font-medium">{d.payee}</td>
                                                                <td className="px-3 py-2 text-right font-semibold">
                                                                    {formatCurrency(d.amount)}
                                                                </td>
                                                                <td className="px-3 py-2 text-center">
                                                                    <FinancialStatusBadge tone={d.status === 'Released' ? 'success' : 'info'}>
                                                                        {d.status}
                                                                    </FinancialStatusBadge>
                                                                </td>
                                                            </tr>
                                                        ))
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>

                                    {/* Linked Amendments */}
                                    {allocationDetails.amendments.length > 0 ? (
                                        <div>
                                            <h4 className="text-xs font-semibold text-ink-muted uppercase tracking-wider mb-2">
                                                Approved Amendments ({allocationDetails.amendments.length})
                                            </h4>
                                            <div className="max-h-36 overflow-y-auto rounded-lg border border-line-soft">
                                                <table className="w-full text-left text-xs">
                                                    <thead className="bg-canvas uppercase text-ink-muted">
                                                        <tr>
                                                            <th className="px-3 py-2">Date</th>
                                                            <th className="px-3 py-2">Ref #</th>
                                                            <th className="px-3 py-2">Reason</th>
                                                            <th className="px-3 py-2 text-right">Amount</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-line-soft">
                                                        {allocationDetails.amendments.map((a) => (
                                                            <tr key={a.id}>
                                                                <td className="px-3 py-2">{a.amendment_date ?? '—'}</td>
                                                                <td className="px-3 py-2">{a.reference_no ?? '—'}</td>
                                                                <td className="px-3 py-2">{a.reason ?? '—'}</td>
                                                                <td className="px-3 py-2 text-right font-semibold">
                                                                    {formatCurrency(a.amount)}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}
                        </FinancialModal>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* MODAL 2: MANDATORY FUND RULE DETAILS POPUP */}
                    {/* ========================================================================= */}
                    {selectedMandatoryRule ? (
                        <FinancialModal
                            title={`${selectedMandatoryRule.label} — Regulatory Rules`}
                            description="Statutory legal basis, calculation guidelines, and statutory restrictions."
                            onClose={() => setSelectedMandatoryRule(null)}
                        >
                            <div className="space-y-4">
                                <div className="grid grid-cols-2 gap-4 rounded-xl bg-slate-50 p-4">
                                    <div>
                                        <span className="text-xs text-ink-muted uppercase">Required Percentage</span>
                                        <p className="font-bold text-ink-strong text-base">{selectedMandatoryRule.required_percentage}%</p>
                                    </div>
                                    <div>
                                        <span className="text-xs text-ink-muted uppercase">Calculation Basis</span>
                                        <p className="font-semibold text-ink-strong">{selectedMandatoryRule.calculation_basis}</p>
                                    </div>
                                </div>

                                <div>
                                    <span className="text-xs font-semibold text-ink-muted uppercase">Legal Basis</span>
                                    <p className="mt-1 text-sm text-ink-strong leading-relaxed bg-surface border border-line-soft rounded-lg p-3">
                                        {selectedMandatoryRule.legal_basis ?? 'Statutory Local Government Code rule.'}
                                    </p>
                                </div>

                                {selectedMandatoryRule.official_reference ? (
                                    <div>
                                        <span className="text-xs font-semibold text-ink-muted uppercase">Official DBM Reference</span>
                                        <p className="mt-1 text-sm">
                                            <a
                                                href={selectedMandatoryRule.official_reference}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="text-brand-deep hover:underline inline-flex items-center gap-1 font-medium break-all"
                                            >
                                                {selectedMandatoryRule.official_reference}
                                            </a>
                                        </p>
                                    </div>
                                ) : null}

                                <div>
                                    <span className="text-xs font-semibold text-ink-muted uppercase">Statutory Restrictions</span>
                                    <div className="mt-1 bg-surface border border-line-soft rounded-lg p-3 text-xs text-ink leading-relaxed">
                                        {selectedMandatoryRule.restrictions ? (
                                            Array.isArray(selectedMandatoryRule.restrictions) ? (
                                                <ul className="list-disc pl-4 space-y-1">
                                                    {selectedMandatoryRule.restrictions.map((r: string, idx: number) => (
                                                        <li key={idx}>{r}</li>
                                                    ))}
                                                </ul>
                                            ) : (
                                                JSON.stringify(selectedMandatoryRule.restrictions)
                                            )
                                        ) : (
                                            'Standard statutory utilization restrictions apply.'
                                        )}
                                    </div>
                                </div>
                            </div>
                        </FinancialModal>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* MODAL 3: REPORT PREVIEW POPUP */}
                    {/* ========================================================================= */}
                    {previewReportKey ? (
                        <FinancialModal
                            title={
                                reportDefinitions?.find((r) => r.key === previewReportKey)?.title ??
                                'Report Preview'
                            }
                            description={`Interactive database-backed preview for ${
                                filterForm.period === 'annual'
                                    ? `FY ${filterForm.fiscal_year || new Date().getFullYear()}`
                                    : filterForm.period === 'quarterly'
                                    ? `FY ${filterForm.fiscal_year || new Date().getFullYear()} Q${filterForm.quarter}`
                                    : `Month ${filterForm.month}`
                            }.`}
                            onClose={() => setPreviewReportKey(null)}
                            wide
                        >
                            <div className="space-y-4">
                                {reportPreviews && reportPreviews[previewReportKey] ? (
                                    <div className="space-y-4">
                                        {/* Annual Budget Summary Preview */}
                                        {previewReportKey === 'annual_budget_summary' ? (
                                            <div className="space-y-4">
                                                <div className="grid grid-cols-3 gap-3 rounded-xl bg-slate-50 p-4">
                                                    <div>
                                                        <span className="text-xs text-ink-muted uppercase">Original Budget</span>
                                                        <p className="font-bold text-base text-ink-strong">
                                                            {formatCurrency(reportPreviews.annual_budget_summary.original_total ?? 0)}
                                                        </p>
                                                    </div>
                                                    <div>
                                                        <span className="text-xs text-ink-muted uppercase">Approved Amendments</span>
                                                        <p className="font-bold text-base text-ink-strong">
                                                            {formatCurrency(reportPreviews.annual_budget_summary.amendments_total ?? 0)}
                                                        </p>
                                                    </div>
                                                    <div>
                                                        <span className="text-xs text-ink-muted uppercase">Effective Budget</span>
                                                        <p className="font-bold text-base text-brand-deep">
                                                            {formatCurrency(reportPreviews.annual_budget_summary.effective_total ?? 0)}
                                                        </p>
                                                    </div>
                                                </div>

                                                <h4 className="text-xs font-semibold uppercase tracking-wider text-ink-muted">
                                                    Funding Sources Breakdown
                                                </h4>
                                                <div className="rounded-lg border border-line-soft overflow-hidden">
                                                    <table className="w-full text-left text-xs">
                                                        <thead className="bg-canvas uppercase text-ink-muted">
                                                            <tr>
                                                                <th className="p-2.5">Source</th>
                                                                <th className="p-2.5 text-right">Original</th>
                                                                <th className="p-2.5 text-right">Amendments</th>
                                                                <th className="p-2.5 text-right">Adjusted</th>
                                                                <th className="p-2.5 text-right">Allocated</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="divide-y divide-line-soft">
                                                            {reportPreviews.annual_budget_summary.funding_sources.map((s: any) => (
                                                                <tr key={s.id}>
                                                                    <td className="p-2.5 font-medium">{s.label}</td>
                                                                    <td className="p-2.5 text-right">{formatCurrency(s.original_amount)}</td>
                                                                    <td className="p-2.5 text-right">{formatCurrency(s.amendments_amount)}</td>
                                                                    <td className="p-2.5 text-right font-semibold">{formatCurrency(s.adjusted_amount)}</td>
                                                                    <td className="p-2.5 text-right">{formatCurrency(s.allocated_amount)}</td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        ) : null}

                                        {/* Statement of Collections Preview */}
                                        {previewReportKey === 'statement_of_collections' ? (
                                            <div className="space-y-4">
                                                <div className="flex items-center justify-between rounded-xl bg-slate-50 p-4">
                                                    <span className="text-sm font-medium">Total Realized Collections</span>
                                                    <span className="text-lg font-bold text-brand-deep">
                                                        {formatCurrency(reportPreviews.statement_of_collections.total_amount)}
                                                    </span>
                                                </div>
                                                <div className="rounded-lg border border-line-soft overflow-hidden">
                                                    <table className="w-full text-left text-xs">
                                                        <thead className="bg-canvas uppercase text-ink-muted">
                                                            <tr>
                                                                <th className="p-2.5">Revenue Source</th>
                                                                <th className="p-2.5 text-center">Transactions</th>
                                                                <th className="p-2.5 text-right">Total Amount</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="divide-y divide-line-soft">
                                                            {reportPreviews.statement_of_collections.by_type.map((t: any) => (
                                                                <tr key={t.source}>
                                                                    <td className="p-2.5 font-medium">{t.source}</td>
                                                                    <td className="p-2.5 text-center">{t.transaction_count}</td>
                                                                    <td className="p-2.5 text-right font-semibold">{formatCurrency(t.amount)}</td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        ) : null}

                                        {/* Statement of Disbursements Preview */}
                                        {previewReportKey === 'statement_of_disbursements' ? (
                                            <div className="space-y-4">
                                                <div className="flex items-center justify-between rounded-xl bg-slate-50 p-4">
                                                    <span className="text-sm font-medium">Total Released Disbursements</span>
                                                    <span className="text-lg font-bold text-emerald-700">
                                                        {formatCurrency(reportPreviews.statement_of_disbursements.total_amount)}
                                                    </span>
                                                </div>
                                                <div className="rounded-lg border border-line-soft overflow-hidden">
                                                    <table className="w-full text-left text-xs">
                                                        <thead className="bg-canvas uppercase text-ink-muted">
                                                            <tr>
                                                                <th className="p-2.5">Date</th>
                                                                <th className="p-2.5">DV Number</th>
                                                                <th className="p-2.5">Payee</th>
                                                                <th className="p-2.5">Project</th>
                                                                <th className="p-2.5 text-right">Amount</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="divide-y divide-line-soft">
                                                            {reportPreviews.statement_of_disbursements.recent.map((d: any, idx: number) => (
                                                                <tr key={idx}>
                                                                    <td className="p-2.5">{d.date}</td>
                                                                    <td className="p-2.5 font-mono">{d.dv_number ?? '—'}</td>
                                                                    <td className="p-2.5 font-medium">{d.payee}</td>
                                                                    <td className="p-2.5">{d.allocation}</td>
                                                                    <td className="p-2.5 text-right font-semibold">{formatCurrency(d.amount)}</td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        ) : null}

                                        {/* Budget Utilization Report Preview */}
                                        {previewReportKey === 'budget_utilization_report' ? (
                                            <div className="space-y-3">
                                                <FinancialDetailList
                                                    items={[
                                                        {
                                                            label: 'Effective Budget',
                                                            value: formatCurrency(reportPreviews.budget_utilization_report.effective_budget),
                                                        },
                                                        {
                                                            label: 'Total Allocated',
                                                            value: formatCurrency(reportPreviews.budget_utilization_report.total_allocated),
                                                        },
                                                        {
                                                            label: 'Total Disbursed',
                                                            value: formatCurrency(reportPreviews.budget_utilization_report.total_disbursed),
                                                        },
                                                        {
                                                            label: 'Committed Funds',
                                                            value: formatCurrency(reportPreviews.budget_utilization_report.committed_funds),
                                                        },
                                                        {
                                                            label: 'Available Balance',
                                                            value: formatCurrency(reportPreviews.budget_utilization_report.available_balance),
                                                        },
                                                        {
                                                            label: 'Utilization Rate',
                                                            value: `${reportPreviews.budget_utilization_report.utilization_rate}%`,
                                                        },
                                                    ]}
                                                />
                                            </div>
                                        ) : null}

                                        {/* Mandatory Funds Report Preview */}
                                        {previewReportKey === 'mandatory_funds_report' ? (
                                            <div className="rounded-lg border border-line-soft overflow-hidden">
                                                <table className="w-full text-left text-xs">
                                                    <thead className="bg-canvas uppercase text-ink-muted">
                                                        <tr>
                                                            <th className="p-2.5">Fund</th>
                                                            <th className="p-2.5 text-right">Required</th>
                                                            <th className="p-2.5 text-right">Allocated</th>
                                                            <th className="p-2.5 text-right">Utilized</th>
                                                            <th className="p-2.5 text-center">Status</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-line-soft">
                                                        {reportPreviews.mandatory_funds_report.funds.map((f: any) => (
                                                            <tr key={f.code}>
                                                                <td className="p-2.5 font-medium">{f.label}</td>
                                                                <td className="p-2.5 text-right">{formatCurrency(f.required_budget)}</td>
                                                                <td className="p-2.5 text-right">{formatCurrency(f.actual_allocated_budget)}</td>
                                                                <td className="p-2.5 text-right">{formatCurrency(f.amount_used)}</td>
                                                                <td className="p-2.5 text-center font-semibold">
                                                                    {f.compliance_status}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        ) : null}

                                        {/* Consolidated Financial Report Preview */}
                                        {previewReportKey === 'consolidated_financial_report' ? (
                                            <div className="space-y-3">
                                                <FinancialDetailList
                                                    items={[
                                                        {
                                                            label: 'Reporting Period',
                                                            value: reportPreviews.consolidated_financial_report.period,
                                                        },
                                                        {
                                                            label: 'Effective Annual Budget',
                                                            value: formatCurrency(reportPreviews.consolidated_financial_report.annual_budget ?? 0),
                                                        },
                                                        {
                                                            label: 'Total Realized Collections',
                                                            value: formatCurrency(reportPreviews.consolidated_financial_report.collections),
                                                        },
                                                        {
                                                            label: 'Total Released Disbursements',
                                                            value: formatCurrency(reportPreviews.consolidated_financial_report.disbursements),
                                                        },
                                                        {
                                                            label: 'Unallocated Annual Budget',
                                                            value: formatCurrency(reportPreviews.consolidated_financial_report.unallocated_budget ?? 0),
                                                        },
                                                        {
                                                            label: 'Available Project Balance',
                                                            value: formatCurrency(reportPreviews.consolidated_financial_report.available_project_balance),
                                                        },
                                                    ]}
                                                />
                                            </div>
                                        ) : null}
                                    </div>
                                ) : (
                                    <p className="py-6 text-center text-sm text-ink-muted">
                                        Preview data is loading...
                                    </p>
                                )}
                            </div>
                        </FinancialModal>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* MODAL 4: DOCUMENT UPLOAD POPUP WITH RECORD SELECTOR */}
                    {/* ========================================================================= */}
                    {uploadModalOpen ? (
                        <FinancialModal
                            title="Upload Supporting Document"
                            description="Attach vouchers, official receipts, notice of award, or disclosure files."
                            onClose={() => setUploadModalOpen(false)}
                        >
                            <form onSubmit={handleAttachmentSubmit} className="space-y-4">
                                <FinancialField
                                    label="Document Title"
                                    required
                                    error={attachmentForm.errors.title}
                                >
                                    <input
                                        type="text"
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        placeholder="e.g. Official Receipt #10492"
                                        value={attachmentForm.data.title}
                                        onChange={(e) =>
                                            attachmentForm.setData('title', e.target.value)
                                        }
                                    />
                                </FinancialField>

                                <FinancialField
                                    label="Record Association Type"
                                    required
                                    error={attachmentForm.errors.record_type}
                                >
                                    <select
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        value={attachmentForm.data.record_type}
                                        onChange={(e) => {
                                            const rType = e.target.value;
                                            attachmentForm.setData({
                                                ...attachmentForm.data,
                                                record_type: rType,
                                                record_id: '',
                                            });
                                        }}
                                    >
                                        <option value="general">General (No record link)</option>
                                        <option value="disclosure_period">Disclosure Period</option>
                                        <option value="allocation">Program / Project Allocation</option>
                                        <option value="collection">Verified Collection</option>
                                        <option value="disbursement">Disbursement Voucher</option>
                                    </select>
                                </FinancialField>

                                {currentRecordType !== 'general' ? (
                                    <FinancialField
                                        label="Select Linked Record"
                                        required
                                        error={attachmentForm.errors.record_id}
                                        hint="Filter and select an authoritative record from the list."
                                    >
                                        <div className="space-y-2">
                                            <input
                                                type="text"
                                                className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                                placeholder="Search record by name, number, or payee..."
                                                value={recordSearch}
                                                onChange={(e) => setRecordSearch(e.target.value)}
                                            />
                                            <select
                                                className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                                value={attachmentForm.data.record_id}
                                                onChange={(e) =>
                                                    attachmentForm.setData('record_id', e.target.value)
                                                }
                                            >
                                                <option value="">— Choose a record —</option>
                                                {selectorItems
                                                    .filter((item) =>
                                                        recordSearch.trim() === ''
                                                            ? true
                                                            : item.label.toLowerCase().includes(recordSearch.toLowerCase()),
                                                    )
                                                    .map((item) => (
                                                        <option key={item.id} value={item.id}>
                                                            {item.label}
                                                        </option>
                                                    ))}
                                            </select>
                                        </div>
                                    </FinancialField>
                                ) : null}

                                <FinancialField
                                    label="Document File"
                                    required
                                    error={attachmentForm.errors.file}
                                    hint="Accepted formats: PDF, JPG, JPEG, PNG up to 10 MB."
                                >
                                    <input
                                        type="file"
                                        accept=".pdf,.jpg,.jpeg,.png"
                                        className="border-line-soft text-ink-strong w-full rounded-lg bg-white px-3 py-1.5 text-sm"
                                        onChange={(e) =>
                                            attachmentForm.setData('file', e.target.files?.[0] ?? null)
                                        }
                                    />
                                </FinancialField>

                                <div className="border-line-soft border-t pt-4 flex justify-end gap-2">
                                    <FinancialActionButton
                                        type="button"
                                        variant="secondary"
                                        onClick={() => setUploadModalOpen(false)}
                                    >
                                        Cancel
                                    </FinancialActionButton>
                                    <FinancialActionButton
                                        type="submit"
                                        disabled={attachmentForm.processing}
                                    >
                                        <Upload className="size-4" />
                                        Upload Document
                                    </FinancialActionButton>
                                </div>
                            </form>
                        </FinancialModal>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* MODAL 5: CONFIRM PUBLISH/UNPUBLISH */}
                    {/* ========================================================================= */}
                    {confirmPublish ? (
                        <FinancialModal
                            title={
                                confirmPublish.publish
                                    ? `Publish Disclosure for ${confirmPublish.label}?`
                                    : `Unpublish Disclosure for ${confirmPublish.label}?`
                            }
                            description={
                                confirmPublish.publish
                                    ? `Publishing will allow verified residents of this barangay to view financial reports for ${confirmPublish.label}.`
                                    : `Unpublishing will revoke resident access to financial disclosures for ${confirmPublish.label}.`
                            }
                            onClose={() => setConfirmPublish(null)}
                        >
                            <div className="space-y-4">
                                <p className="text-sm text-ink-muted">
                                    Are you sure you want to proceed with this publication status change?
                                </p>
                                <div className="border-line-soft border-t pt-4 flex justify-end gap-2">
                                    <FinancialActionButton
                                        type="button"
                                        variant="secondary"
                                        onClick={() => setConfirmPublish(null)}
                                    >
                                        Cancel
                                    </FinancialActionButton>
                                    <FinancialActionButton
                                        type="button"
                                        onClick={() =>
                                            handlePublishSubmit(
                                                confirmPublish.year,
                                                confirmPublish.month,
                                                confirmPublish.publish,
                                            )
                                        }
                                        disabled={busy}
                                    >
                                        Confirm {confirmPublish.publish ? 'Publish' : 'Unpublish'}
                                    </FinancialActionButton>
                                </div>
                            </div>
                        </FinancialModal>
                    ) : null}

                    {/* ========================================================================= */}
                    {/* MODAL 6: AUDIT ENTRY DETAILS */}
                    {/* ========================================================================= */}
                    {selectedAuditEntry ? (
                        <FinancialModal
                            title="Activity History Details"
                            description="Read-only financial audit record."
                            onClose={() => setSelectedAuditEntry(null)}
                        >
                            <div className="space-y-4">
                                <FinancialDetailList
                                    items={[
                                        {
                                            label: 'Activity',
                                            value: selectedAuditEntry.event_label ?? selectedAuditEntry.event,
                                        },
                                        {
                                            label: 'Event Key',
                                            value: selectedAuditEntry.event,
                                        },
                                        {
                                            label: 'Related Record',
                                            value: selectedAuditEntry.entity_type ?? 'Financial Record',
                                        },
                                        {
                                            label: 'Performed By',
                                            value: selectedAuditEntry.actor,
                                        },
                                        {
                                            label: 'Timestamp',
                                            value: formatDate(selectedAuditEntry.created_at),
                                        },
                                    ]}
                                />
                                {selectedAuditEntry.context && Object.keys(selectedAuditEntry.context).length > 0 ? (
                                    <div>
                                        <h4 className="text-ink-muted mb-2 text-xs font-semibold uppercase tracking-wider">
                                            Audit Context
                                        </h4>
                                        <div className="border-line-soft bg-surface space-y-1.5 rounded-lg border p-3 text-xs">
                                            {Object.entries(selectedAuditEntry.context).map(([k, v]) => (
                                                <div key={k} className="flex justify-between gap-4">
                                                    <span className="text-ink-muted font-medium">{k}</span>
                                                    <span className="text-ink-strong font-mono">{String(v ?? '—')}</span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                ) : null}
                            </div>
                        </FinancialModal>
                    ) : null}
                </div>
            </AdminLayout>
        </>
    );
}

function sprintf(format: string, ...args: any[]): string {
    let i = 0;
    return format.replace(/%0?(\d+)?d/g, (_, width) => {
        const val = String(args[i++]);
        return width ? val.padStart(Number(width), '0') : val;
    });
}
