import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    type FormEvent,
    type ReactNode,
    useEffect,
    useRef,
    useState,
} from 'react';
import {
    Banknote,
    CalendarDays,
    ChevronDown,
    CircleDollarSign,
    FilePlus2,
    Layers3,
    ShieldAlert,
    Wallet,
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
import {
    FinancialDetailList,
    FinancialEmptyState,
    FinancialEmptyTableRow,
    FinancialMetric,
    FinancialNotice,
    FinancialSection,
    FinancialStatusBadge,
    FinancialTableShell,
} from '@/components/financial-disclosure/ui';
import AdminLayout from '@/layouts/AdminLayout';
import {
    formatCurrency,
    formatDate,
    type AllocationDetails,
    type AllocationPageProps,
    type AllocationRecord,
    type AnnualBudgetRecord,
    type MandatoryFundRuleRecord,
    type MandatoryFundSummary,
} from '@/types/financialDisclosure';

const baseUrl = '/admin/financial-disclosure/allocations';
const budgetBaseUrl = '/admin/financial-disclosure/annual-budgets';
const fundSourceUrl = '/admin/financial-disclosure/fund-sources';

const allocationStatuses = ['Active', 'Amended', 'Closed', 'Archived'];

const tabKeys = [
    'allocation',
    'annual_budget',
    'mandatory_funds',
    'amendments',
];

const tabLabels: Record<string, string> = {
    allocation: 'Allocations',
    annual_budget: 'Sources of Funds',
    mandatory_funds: 'Mandatory Funds',
    amendments: 'Amendments',
};

function amountToCents(value: string): number {
    const amount = Number.parseFloat(value);
    return Number.isFinite(amount) ? Math.round(amount * 100) : 0;
}

type FilterForm = {
    search: string;
    fiscal_year: string;
    category: string;
    fund_type: string;
    source: string;
    fund_source_id: string;
    status: string;
    sort: string;
};

type AllocationFormData = {
    fiscal_year: string;
    annual_budget_id: string;
    fund_source_id: string;
    mandatory_fund_code: string;
    name: string;
    fund_type: string;
    category: string;
    source: string;
    amount_approved: string;
    attributed_amount: string;
    reference_no: string;
    status: string;
    is_assistance: boolean;
};

type AmendmentFormData = {
    amount: string;
    fund_source_id: string;
    effective_date: string;
    reference_no: string;
    reason: string;
};

type BudgetRow = {
    fund_source_id: string;
    code: string;
    label: string;
    original_amount: string;
};

type AnnualBudgetFormData = {
    fiscal_year: string;
    approved_at: string;
    official_reference: string;
    approved_total: string;
    funding_sources: BudgetRow[];
};

type AnnualAmendmentFormData = {
    fund_source_id: string;
    amount: string;
    effective_date: string;
    reference_no: string;
    reason: string;
};

type FundSourceFormData = {
    label: string;
};

function statusTone(status: string) {
    if (['Active', 'Approved', 'Released', 'Compliant'].includes(status)) {
        return 'success' as const;
    }
    if (status === 'Amended') {
        return 'info' as const;
    }
    if (['Closed', 'Pending', 'Unverified'].includes(status)) {
        return 'neutral' as const;
    }
    if (['Archived', 'Shortfall'].includes(status)) {
        return 'warning' as const;
    }
    if (['Voided', 'Rejected'].includes(status)) {
        return 'danger' as const;
    }
    return 'brand' as const;
}

function restrictionText(value: unknown): string {
    if (Array.isArray(value)) {
        return value.map((item) => String(item)).join(', ');
    }
    if (value && typeof value === 'object') {
        return Object.values(value)
            .flat()
            .map((item) => String(item))
            .join(', ');
    }
    return '—';
}

function personName(
    value: { name?: string | null } | string | null | undefined,
): string {
    if (value && typeof value === 'object') {
        return value.name ?? '—';
    }

    return value || '—';
}

function OfficialReference({ url }: { url: string | null }) {
    if (!url) {
        return '—';
    }

    if (!/^https?:\/\//i.test(url)) {
        return url;
    }

    return (
        <a
            href={url}
            target="_blank"
            rel="noopener noreferrer"
            className="text-brand-deep underline"
        >
            View reference
        </a>
    );
}

function ModalContainer({
    children,
    label,
    onClose,
}: {
    children: ReactNode;
    label: string;
    onClose: () => void;
}) {
    useEffect(() => {
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        window.addEventListener('keydown', handleKeyDown);

        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [onClose]);

    return (
        <div
            className="bg-ink-strong/40 fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:p-8"
            role="dialog"
            aria-modal="true"
            aria-label={label}
        >
            {children}
        </div>
    );
}

const inputClass =
    'block w-full rounded-lg border border-line-soft bg-white text-sm text-ink-strong placeholder:text-ink-faint';

export default function Allocation() {
    const {
        allocations,
        summary,
        filterOptions,
        filters,
        tab,
        annualBudgets,
        annualAmendments,
        allocationAmendments,
        mandatoryFundRules,
        categories,
        fundSources,
        flash,
    } = usePage<AllocationPageProps>().props;

    const [filterForm, setFilterForm] = useState<FilterForm>({
        search: filters.search,
        fiscal_year:
            filters.fiscal_year === '' ? '' : String(filters.fiscal_year),
        category: filters.category,
        fund_type: filters.fund_type,
        source: filters.source,
        fund_source_id: filters.fund_source_id ?? '',
        status: filters.status,
        sort: filters.sort,
    });
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [navigationError, setNavigationError] = useState<string | null>(null);

    const [createOpen, setCreateOpen] = useState(false);
    const [editing, setEditing] = useState<AllocationRecord | null>(null);
    const [details, setDetails] = useState<AllocationDetails | null>(null);
    const [detailsTarget, setDetailsTarget] = useState<AllocationRecord | null>(
        null,
    );
    const [detailsOpen, setDetailsOpen] = useState(false);
    const [detailsLoading, setDetailsLoading] = useState(false);
    const [detailsError, setDetailsError] = useState<string | null>(null);
    const detailsBodyRef = useRef<HTMLDivElement | null>(null);
    const detailsScrollRef = useRef(0);

    const [amendingOpen, setAmendingOpen] = useState(false);
    const [amendmentTargetId, setAmendmentTargetId] = useState('');

    const [annualBudgetOpen, setAnnualBudgetOpen] = useState(false);
    const [fundSourceOpen, setFundSourceOpen] = useState(false);
    const [selectedFundSourceId, setSelectedFundSourceId] = useState('');
    const [annualAmendmentOpen, setAnnualAmendmentOpen] = useState(false);
    const [annualAmendmentBudget, setAnnualAmendmentBudget] =
        useState<AnnualBudgetRecord | null>(null);

    const activeTab = tabKeys.includes(tab) ? tab : 'allocation';
    const rows = Array.isArray(allocations.data) ? allocations.data : [];
    const fundSourceOptions = Array.isArray(filterOptions.fund_sources)
        ? filterOptions.fund_sources
        : [];
    const approvedAnnualBudget =
        annualBudgets.find(
            (budget) =>
                budget.fiscal_year === summary.fiscal_year &&
                budget.status === 'Approved',
        ) ?? null;
    const approvedAnnualBudgets = annualBudgets.filter(
        (budget) => budget.status === 'Approved',
    );

    const annualBudgetAdjusted = (summary.funding_sources ?? []).reduce(
        (total, source) => total + Number(source.adjusted_amount ?? 0),
        0,
    );
    const annualBudgetAllocated = (summary.funding_sources ?? []).reduce(
        (total, source) => total + Number(source.allocated_amount ?? 0),
        0,
    );
    const availableForAllocation =
        Math.round((annualBudgetAdjusted - annualBudgetAllocated) * 100) / 100;
    const hasEffectiveAnnualAmendments =
        Math.abs(Number(summary.annual_amendments ?? 0)) > 0.005;
    const budgetUsagePercentage =
        annualBudgetAdjusted > 0
            ? Math.min(
                  100,
                  Math.max(
                      0,
                      (annualBudgetAllocated / annualBudgetAdjusted) * 100,
                  ),
              )
            : 0;
    const requiresReconciliation =
        summary.reconciliation_required && summary.record_count > 0;
    const activeFilterCount = [
        filterForm.search,
        filterForm.category,
        filterForm.fund_type,
        filterForm.source,
        filterForm.fund_source_id,
        filterForm.status,
    ].filter(Boolean).length;

    useEffect(() => {
        if (detailsOpen && details && detailsBodyRef.current) {
            detailsBodyRef.current.scrollTop = detailsScrollRef.current;
        }
    }, [detailsOpen, details]);

    const createForm = useForm<AllocationFormData>({
        fiscal_year: String(summary.fiscal_year ?? new Date().getFullYear()),
        annual_budget_id: approvedAnnualBudget?.id ?? '',
        fund_source_id: '',
        mandatory_fund_code: '',
        name: '',
        fund_type: '',
        category: categories[0] ?? 'PS',
        source: fundSources[0] ?? '',
        amount_approved: '',
        attributed_amount: '',
        reference_no: '',
        status: 'Active',
        is_assistance: false,
    });

    const editForm = useForm<AllocationFormData>({
        fiscal_year: '',
        annual_budget_id: '',
        fund_source_id: '',
        mandatory_fund_code: '',
        name: '',
        fund_type: '',
        category: categories[0] ?? 'PS',
        source: '',
        amount_approved: '',
        attributed_amount: '',
        reference_no: '',
        status: '',
        is_assistance: false,
    });

    const amendmentForm = useForm<AmendmentFormData>({
        amount: '',
        fund_source_id: '',
        effective_date: '',
        reference_no: '',
        reason: '',
    });

    const budgetForm = useForm<AnnualBudgetFormData>({
        fiscal_year: String(summary.fiscal_year ?? new Date().getFullYear()),
        approved_at: '',
        official_reference: '',
        approved_total: '',
        funding_sources: [],
    });

    const budgetApprovedCents = amountToCents(budgetForm.data.approved_total);
    const budgetSourceCents = budgetForm.data.funding_sources.reduce(
        (total, row) => total + amountToCents(row.original_amount),
        0,
    );
    const budgetDifferenceCents = budgetApprovedCents - budgetSourceCents;
    const budgetTotalsMatch =
        budgetApprovedCents > 0 && budgetDifferenceCents === 0;
    const canSaveAnnualBudget =
        budgetForm.data.approved_at !== '' &&
        budgetForm.data.official_reference.trim() !== '' &&
        budgetTotalsMatch;

    const annualAmendmentForm = useForm<AnnualAmendmentFormData>({
        fund_source_id: '',
        amount: '',
        effective_date: '',
        reference_no: '',
        reason: '',
    });

    const fundSourceForm = useForm<FundSourceFormData>({ label: '' });

    const dataPropsForTab = (tabName: string) => {
        const common = ['summary', 'filters', 'tab', 'flash'];
        if (tabName === 'allocation') {
            return [
                ...common,
                'allocations',
                'filterOptions',
                'annualBudgets',
                'categories',
                'fundSources',
                'mandatoryFundRules',
            ];
        }
        if (tabName === 'annual_budget') {
            return [
                ...common,
                'annualBudgets',
                'annualAmendments',
                'fundSources',
                'mandatoryFundRules',
            ];
        }
        if (tabName === 'mandatory_funds') {
            return [...common, 'mandatoryFundRules'];
        }
        return [
            ...common,
            'allocations',
            'allocationAmendments',
            'annualAmendments',
            'filterOptions',
        ];
    };

    const queryFrom = (form: FilterForm, tabName: string) => ({
        search: form.search || undefined,
        fiscal_year: form.fiscal_year || undefined,
        category: form.category || undefined,
        fund_type: form.fund_type || undefined,
        source: form.source || undefined,
        fund_source_id: form.fund_source_id || undefined,
        status: form.status || undefined,
        sort: form.sort,
        tab: tabName,
    });

    const closeModals = () => {
        setCreateOpen(false);
        setEditing(null);
        setDetailsOpen(false);
        setDetailsTarget(null);
        setAmendingOpen(false);
        setAnnualBudgetOpen(false);
        setFundSourceOpen(false);
        setAnnualAmendmentOpen(false);
    };

    const changeTab = (nextTab: string) => {
        if (nextTab === activeTab) {
            return;
        }

        closeModals();
        setFiltersOpen(false);
        setBusy(true);
        setNavigationError(null);
        router.get(baseUrl, queryFrom(filterForm, nextTab), {
            only: dataPropsForTab(nextTab),
            preserveState: true,
            preserveScroll: true,
            onFinish: () => setBusy(false),
            onError: () =>
                setNavigationError('The section could not be opened.'),
        });
    };

    const handleFiscalYearChange = (value: string) => {
        const nextForm = { ...filterForm, fiscal_year: value };
        setFilterForm(nextForm);
        setBusy(true);
        setNavigationError(null);
        router.get(baseUrl, queryFrom(nextForm, activeTab), {
            only: dataPropsForTab(activeTab),
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => setBusy(false),
            onError: () =>
                setNavigationError('The fiscal year could not be updated.'),
        });
    };

    const applyFilters = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        setBusy(true);
        setNavigationError(null);
        router.get(baseUrl, queryFrom(filterForm, activeTab), {
            only: dataPropsForTab(activeTab),
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => setBusy(false),
            onError: () =>
                setNavigationError(
                    'The allocation list could not be filtered.',
                ),
        });
    };

    const clearFilters = () => {
        const empty: FilterForm = {
            search: '',
            fiscal_year: '',
            category: '',
            fund_type: '',
            source: '',
            fund_source_id: '',
            status: '',
            sort: 'fiscal_year_desc',
        };
        setFilterForm(empty);
        setBusy(true);
        setNavigationError(null);
        router.get(baseUrl, queryFrom(empty, activeTab), {
            only: dataPropsForTab(activeTab),
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => setBusy(false),
        });
    };

    const openEdit = (record: AllocationRecord) => {
        setEditing(record);
        editForm.setData({
            fiscal_year: String(record.fiscal_year),
            annual_budget_id: record.annual_budget_id ?? '',
            fund_source_id: record.fund_source_id ?? '',
            mandatory_fund_code: record.mandatory_fund_code ?? '',
            name: record.name,
            fund_type: record.fund_type,
            category: record.category,
            source: record.source,
            amount_approved: String(record.amount_approved),
            attributed_amount: String(record.attributed_amount ?? 0),
            reference_no: record.reference_no ?? '',
            status: record.status,
            is_assistance: Boolean(record.is_assistance),
        });
    };

    const closeDetails = () => {
        detailsScrollRef.current =
            detailsBodyRef.current?.scrollTop ?? detailsScrollRef.current;
        setDetailsOpen(false);
        setDetailsTarget(null);
        setDetails(null);
        setDetailsError(null);
    };

    const openDetails = async (record: AllocationRecord) => {
        setDetailsLoading(true);
        setDetailsError(null);
        setDetails(null);
        setDetailsTarget(record);
        setDetailsOpen(true);

        try {
            const response = await fetch(`${baseUrl}/${record.id}`, {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                throw new Error('request failed');
            }

            setDetails((await response.json()) as AllocationDetails);
        } catch {
            setDetailsError('The allocation details could not be loaded.');
        } finally {
            setDetailsLoading(false);
        }
    };

    const openAmendment = (record?: AllocationRecord) => {
        amendmentForm.reset();
        amendmentForm.setData('fund_source_id', record?.fund_source_id ?? '');
        setAmendmentTargetId(record?.id ?? rows[0]?.id ?? '');
        setAmendingOpen(true);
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

        if (!editing) {
            return;
        }

        editForm.put(`${baseUrl}/${editing.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        });
    };

    const submitAmendment = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!amendmentTargetId) {
            return;
        }

        amendmentForm.post(`${baseUrl}/${amendmentTargetId}/amendments`, {
            preserveScroll: true,
            onSuccess: () => {
                amendmentForm.reset();
                setAmendingOpen(false);
            },
        });
    };

    const setStatus = (record: AllocationRecord, status: string) => {
        router.put(
            `${baseUrl}/${record.id}`,
            {
                fiscal_year: record.fiscal_year,
                annual_budget_id: record.annual_budget_id,
                fund_source_id: record.fund_source_id,
                mandatory_fund_code: record.mandatory_fund_code,
                name: record.name,
                fund_type: record.fund_type,
                category: record.category,
                source: record.source,
                attributed_amount: record.attributed_amount,
                reference_no: record.reference_no,
                status,
            },
            { preserveScroll: true },
        );
    };

    const openAnnualBudgetModal = () => {
        const seenStandardIds = new Set<string>();
        const standardRows = fundSourceOptions
            .filter((source) => {
                if (!source.is_standard || seenStandardIds.has(source.id)) {
                    return false;
                }

                seenStandardIds.add(source.id);
                return true;
            })
            .map((source) => ({
                fund_source_id: source.id,
                code: source.code ?? '',
                label: source.label,
                original_amount: '',
            }));

        budgetForm.clearErrors();
        budgetForm.setData({
            fiscal_year: String(
                summary.fiscal_year ?? new Date().getFullYear(),
            ),
            approved_at: '',
            official_reference: '',
            approved_total: '',
            funding_sources: standardRows.length > 0 ? standardRows : [],
        });
        setSelectedFundSourceId('');
        setFundSourceOpen(false);
        setAnnualBudgetOpen(true);
    };

    const addBudgetRow = () => {
        const source = fundSourceOptions.find(
            (option) => option.id === selectedFundSourceId,
        );

        if (
            !source ||
            budgetForm.data.funding_sources.some(
                (row) => row.fund_source_id === source.id,
            )
        ) {
            return;
        }

        budgetForm.setData('funding_sources', [
            ...budgetForm.data.funding_sources,
            {
                fund_source_id: source.id,
                code: source.code ?? '',
                label: source.label,
                original_amount: '',
            },
        ]);
        setSelectedFundSourceId('');
    };

    const updateBudgetRow = (index: number, originalAmount: string) => {
        budgetForm.setData(
            'funding_sources',
            budgetForm.data.funding_sources.map((row, rowIndex) =>
                rowIndex === index
                    ? { ...row, original_amount: originalAmount }
                    : row,
            ),
        );
    };

    const submitAnnualBudget = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (budgetForm.data.approved_at === '') {
            budgetForm.setError(
                'approved_at',
                'Select the official approval date.',
            );
        }
        if (budgetForm.data.official_reference.trim() === '') {
            budgetForm.setError(
                'official_reference',
                'Enter the appropriation ordinance or official budget reference.',
            );
        }
        if (!budgetTotalsMatch) {
            budgetForm.setError(
                'approved_total',
                'Funding source total must equal the approved annual budget.',
            );
        }
        if (!canSaveAnnualBudget) {
            return;
        }

        budgetForm.clearErrors('approved_total');
        budgetForm.clearErrors('funding_sources');
        budgetForm.post(budgetBaseUrl, {
            preserveScroll: true,
            onSuccess: () => {
                budgetForm.reset();
                setAnnualBudgetOpen(false);
            },
        });
    };

    const submitFundSource = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        fundSourceForm.post(fundSourceUrl, {
            preserveScroll: true,
            onSuccess: () => {
                fundSourceForm.reset();
                setFundSourceOpen(false);
                router.reload({ only: ['filterOptions'] });
            },
        });
    };

    const amendmentOptions =
        summary.funding_sources.length > 0
            ? summary.funding_sources
            : (approvedAnnualBudget?.funding_sources ?? []).map((funding) => ({
                  id: funding.fund_source_id,
                  code: funding.fund_source?.code ?? null,
                  label: funding.fund_source?.label ?? 'Unknown',
                  is_standard: Boolean(funding.fund_source?.is_standard),
                  original_amount: Number(funding.original_amount ?? 0),
                  amendments_amount: 0,
                  adjusted_amount: Number(funding.original_amount ?? 0),
                  allocated_amount: 0,
                  available_amount: Number(funding.original_amount ?? 0),
              }));

    const openAnnualAmendment = (budget: AnnualBudgetRecord) => {
        annualAmendmentForm.reset();
        annualAmendmentForm.setData(
            'fund_source_id',
            amendmentOptions[0]?.id ?? '',
        );
        setAnnualAmendmentBudget(budget);
        setAnnualAmendmentOpen(true);
    };

    const submitAnnualAmendment = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!annualAmendmentBudget) {
            return;
        }

        annualAmendmentForm.post(
            `${budgetBaseUrl}/${annualAmendmentBudget.id}/amendments`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    annualAmendmentForm.reset();
                    setAnnualAmendmentOpen(false);
                    setAnnualAmendmentBudget(null);
                },
            },
        );
    };

    const registerCrumbs = (current: string): ProfileCrumb[] => [
        {
            id: 'allocations',
            label: 'Allocations',
            onNavigate: () => {
                closeModals();
                changeTab('allocation');
            },
        },
        { id: 'current', label: current },
    ];

    const detailsCrumbs: ProfileCrumb[] = [
        {
            id: 'allocations',
            label: 'Allocations',
            onNavigate: () => {
                closeDetails();
                changeTab('allocation');
            },
        },
        {
            id: 'allocation',
            label:
                details?.allocation.name ?? detailsTarget?.name ?? 'Allocation',
            onNavigate: closeDetails,
        },
        { id: 'details', label: 'Details' },
    ];

    const fiscalYearOptions = Array.from(
        new Set(
            [
                ...(summary.fiscal_years ?? []),
                filterForm.fiscal_year ? Number(filterForm.fiscal_year) : 0,
            ].filter((year) => Number.isFinite(year) && year > 0),
        ),
    ).sort((left, right) => right - left);

    const budgetErrorEntries = Object.entries(budgetForm.errors) as Array<
        [string, string]
    >;

    const isEffectiveAmendment = (
        status: string | null,
        effectiveDate: string | null,
    ) => status === 'Approved' && Boolean(effectiveDate);

    const renderRegisterTab = () => (
        <div className="space-y-5">
            {!approvedAnnualBudget ? (
                <FinancialNotice
                    tone="warning"
                    title="Annual Budget Not Yet Set"
                >
                    Encode an approved annual budget before recording
                    allocations.
                </FinancialNotice>
            ) : null}

            {requiresReconciliation ? (
                <FinancialNotice tone="warning" title="Reconciliation required">
                    Some allocations in this fiscal year are not linked to an
                    approved annual budget.
                    <div className="mt-2">
                        <FinancialActionButton
                            variant="secondary"
                            onClick={() => changeTab('annual_budget')}
                        >
                            Open Sources of Funds
                        </FinancialActionButton>
                    </div>
                </FinancialNotice>
            ) : null}

            <section aria-labelledby="allocation-budget-overview">
                <h2
                    id="allocation-budget-overview"
                    className="text-ink-strong mb-3 text-lg font-semibold"
                >
                    Budget overview
                </h2>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <FinancialMetric
                        label="Annual Budget"
                        value={
                            approvedAnnualBudget
                                ? formatCurrency(summary.original_budget)
                                : 'Annual Budget Not Yet Set'
                        }
                        hint={
                            hasEffectiveAnnualAmendments
                                ? `Original ${formatCurrency(summary.original_budget)} · adjusted ${formatCurrency(summary.adjusted_budget)}`
                                : 'Approved annual budget for the selected fiscal year.'
                        }
                        icon={CalendarDays}
                    />
                    <FinancialMetric
                        label="Total Allocated"
                        value={formatCurrency(
                            approvedAnnualBudget
                                ? annualBudgetAllocated
                                : summary.allocated_total,
                        )}
                        hint="Effective allocations against the annual budget."
                        icon={Layers3}
                    />
                    <FinancialMetric
                        label="Available for Allocation"
                        value={
                            approvedAnnualBudget
                                ? formatCurrency(availableForAllocation)
                                : '—'
                        }
                        hint="Adjusted annual budget minus effective allocations."
                        icon={CircleDollarSign}
                    />
                    <FinancialMetric
                        label="Total Amount Used"
                        value={formatCurrency(summary.used_total)}
                        hint="Released disbursements."
                        icon={Wallet}
                    />
                </div>

                {approvedAnnualBudget ? (
                    <div className="border-line-soft shadow-card mt-3 rounded-xl border bg-white p-4">
                        <div className="flex items-center justify-between gap-3 text-xs">
                            <span className="text-ink-muted font-semibold tracking-wide uppercase">
                                Budget allocation progress
                            </span>
                            <span className="text-ink-strong tnum font-semibold">
                                {budgetUsagePercentage.toFixed(1)}%
                            </span>
                        </div>
                        <div className="bg-secondary mt-2 h-2 w-full overflow-hidden rounded-full">
                            <div
                                className="bg-brand h-2 rounded-full"
                                style={{ width: `${budgetUsagePercentage}%` }}
                            />
                        </div>
                        <p className="text-ink-muted mt-2 text-xs">
                            {formatCurrency(annualBudgetAllocated)} allocated of{' '}
                            {formatCurrency(annualBudgetAdjusted)} adjusted
                            annual budget.
                        </p>
                    </div>
                ) : null}
            </section>

            <FinancialSection
                id="allocation-records"
                title="Allocation records"
                description="Search, filter, and review saved allocations."
            >
                <div className="flex justify-end">
                    <span
                        title={
                            approvedAnnualBudget
                                ? undefined
                                : 'Set an approved annual budget first'
                        }
                    >
                        <FinancialActionButton
                            disabled={!approvedAnnualBudget}
                            onClick={() => setCreateOpen(true)}
                        >
                            <FilePlus2 className="size-4" />
                            New allocation
                        </FinancialActionButton>
                    </span>
                </div>

                <form
                    onSubmit={applyFilters}
                    className="border-line-soft shadow-card rounded-xl border bg-white p-3"
                >
                    <div className="flex flex-wrap items-center gap-2">
                        <input
                            className={`${inputClass} min-w-[220px] flex-1`}
                            value={filterForm.search}
                            onChange={(event) =>
                                setFilterForm({
                                    ...filterForm,
                                    search: event.target.value,
                                })
                            }
                            placeholder="Search allocations"
                            aria-label="Search allocations"
                        />
                        <button
                            type="button"
                            onClick={() => setFiltersOpen((open) => !open)}
                            aria-expanded={filtersOpen}
                            className="border-line-soft text-ink hover:bg-canvas inline-flex items-center gap-1 rounded-lg border px-3 py-2 text-sm font-semibold"
                        >
                            Filters
                            {activeFilterCount > 0 ? (
                                <span className="bg-brand-soft text-brand-deep rounded-full px-1.5 text-xs">
                                    {activeFilterCount}
                                </span>
                            ) : null}
                            <ChevronDown className="size-4" />
                        </button>
                        <FinancialActionButton type="submit" disabled={busy}>
                            Search
                        </FinancialActionButton>
                        <FinancialActionButton
                            type="button"
                            variant="secondary"
                            onClick={clearFilters}
                            disabled={busy}
                        >
                            Clear
                        </FinancialActionButton>
                    </div>

                    {filtersOpen ? (
                        <div className="border-line-soft mt-3 grid grid-cols-1 gap-3 border-t pt-3 sm:grid-cols-2 lg:grid-cols-3">
                            <FinancialField label="Category">
                                <select
                                    className={inputClass}
                                    value={filterForm.category}
                                    onChange={(event) =>
                                        setFilterForm({
                                            ...filterForm,
                                            category: event.target.value,
                                        })
                                    }
                                >
                                    <option value="">All categories</option>
                                    {filterOptions.categories.map(
                                        (category) => (
                                            <option
                                                key={category}
                                                value={category}
                                            >
                                                {category}
                                            </option>
                                        ),
                                    )}
                                </select>
                            </FinancialField>
                            <FinancialField label="Status">
                                <select
                                    className={inputClass}
                                    value={filterForm.status}
                                    onChange={(event) =>
                                        setFilterForm({
                                            ...filterForm,
                                            status: event.target.value,
                                        })
                                    }
                                >
                                    <option value="">All statuses</option>
                                    {filterOptions.statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </FinancialField>
                            <FinancialField label="Fund type">
                                <select
                                    className={inputClass}
                                    value={filterForm.fund_type}
                                    onChange={(event) =>
                                        setFilterForm({
                                            ...filterForm,
                                            fund_type: event.target.value,
                                        })
                                    }
                                >
                                    <option value="">All fund types</option>
                                    {filterOptions.fund_types.map(
                                        (fundType) => (
                                            <option
                                                key={fundType}
                                                value={fundType}
                                            >
                                                {fundType}
                                            </option>
                                        ),
                                    )}
                                </select>
                            </FinancialField>
                            <FinancialField label="Funding source">
                                <select
                                    className={inputClass}
                                    value={filterForm.fund_source_id}
                                    onChange={(event) =>
                                        setFilterForm({
                                            ...filterForm,
                                            fund_source_id: event.target.value,
                                        })
                                    }
                                >
                                    <option value="">
                                        All funding sources
                                    </option>
                                    {fundSourceOptions.map((source) => (
                                        <option
                                            key={source.id}
                                            value={source.id}
                                        >
                                            {source.label}
                                        </option>
                                    ))}
                                </select>
                            </FinancialField>
                            <FinancialField label="Legacy source">
                                <select
                                    className={inputClass}
                                    value={filterForm.source}
                                    onChange={(event) =>
                                        setFilterForm({
                                            ...filterForm,
                                            source: event.target.value,
                                        })
                                    }
                                >
                                    <option value="">All sources</option>
                                    {filterOptions.sources.map((source) => (
                                        <option key={source} value={source}>
                                            {source}
                                        </option>
                                    ))}
                                </select>
                            </FinancialField>
                            <FinancialField label="Sort">
                                <select
                                    className={inputClass}
                                    value={filterForm.sort}
                                    onChange={(event) =>
                                        setFilterForm({
                                            ...filterForm,
                                            sort: event.target.value,
                                        })
                                    }
                                >
                                    <option value="fiscal_year_desc">
                                        Fiscal year ↓
                                    </option>
                                    <option value="fiscal_year_asc">
                                        Fiscal year ↑
                                    </option>
                                    <option value="name_asc">Name A–Z</option>
                                    <option value="name_desc">Name Z–A</option>
                                    <option value="amount_desc">
                                        Amount ↓
                                    </option>
                                    <option value="amount_asc">Amount ↑</option>
                                </select>
                            </FinancialField>
                        </div>
                    ) : null}
                </form>

                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[680px] table-fixed text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="w-[34%] px-4 py-3">
                                    Program / Project
                                </th>
                                <th className="w-[18%] px-4 py-3">
                                    Allocated Amount
                                </th>
                                <th className="w-[16%] px-4 py-3">
                                    Amount Used
                                </th>
                                <th className="w-[18%] px-4 py-3">
                                    Remaining Balance
                                </th>
                                <th className="w-[14%] px-4 py-3 text-right">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {rows.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={5}
                                    title="No allocation records found"
                                    description="Create an allocation or adjust the active filters."
                                />
                            ) : (
                                rows.map((record) => (
                                    <tr key={record.id} className="bg-white">
                                        <td className="text-ink-strong px-4 py-3 font-medium">
                                            <span className="block truncate">
                                                {record.name}
                                            </span>
                                            <span className="text-ink-faint mt-1 block truncate text-xs font-normal">
                                                {record.fund_source_label ??
                                                    record.source}
                                            </span>
                                            <span className="mt-1 block">
                                                <FinancialStatusBadge
                                                    tone={statusTone(
                                                        record.status,
                                                    )}
                                                >
                                                    {record.status}
                                                </FinancialStatusBadge>
                                            </span>
                                        </td>
                                        <td className="tnum px-4 py-3">
                                            {formatCurrency(
                                                Number(
                                                    record.amount_approved ?? 0,
                                                ) +
                                                    Number(
                                                        record.amendments_total ??
                                                            0,
                                                    ),
                                            )}
                                        </td>
                                        <td className="tnum px-4 py-3">
                                            {formatCurrency(record.amount_used)}
                                        </td>
                                        <td className="tnum text-brand-deep px-4 py-3 font-semibold">
                                            {formatCurrency(
                                                record.remaining_balance,
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex items-center justify-end gap-3">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        void openDetails(record)
                                                    }
                                                    className="text-brand-deep text-xs font-semibold underline"
                                                >
                                                    View
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        openEdit(record)
                                                    }
                                                    className="text-brand-deep text-xs font-semibold underline"
                                                >
                                                    Edit
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>

                <Pagination paginator={allocations} label="Allocation" />
            </FinancialSection>
        </div>
    );

    const renderAnnualBudgetTab = () => {
        return (
            <div className="space-y-5">
                {approvedAnnualBudget ? (
                    <>
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h2 className="text-ink-strong text-lg font-semibold">
                                    FY {approvedAnnualBudget.fiscal_year} Annual
                                    Budget
                                </h2>
                                <p className="text-ink-muted mt-1 text-sm">
                                    Approved budget sources and effective
                                    amendments.
                                </p>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <FinancialActionButton
                                    variant="secondary"
                                    onClick={() =>
                                        openAnnualAmendment(
                                            approvedAnnualBudget,
                                        )
                                    }
                                >
                                    Record annual budget amendment
                                </FinancialActionButton>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <FinancialMetric
                                label="Original"
                                value={formatCurrency(
                                    approvedAnnualBudget.original_total,
                                )}
                                hint="Encoded annual budget."
                                icon={CalendarDays}
                            />
                            <FinancialMetric
                                label="Amendments"
                                value={formatCurrency(
                                    summary.annual_amendments,
                                )}
                                hint="Approved and effective."
                                icon={FilePlus2}
                            />
                            <FinancialMetric
                                label="Allocated"
                                value={formatCurrency(annualBudgetAllocated)}
                                hint="Effective allocations."
                                icon={Layers3}
                            />
                            <FinancialMetric
                                label="Available for Allocation"
                                value={formatCurrency(availableForAllocation)}
                                hint="Adjusted annual budget minus allocations."
                                icon={CircleDollarSign}
                            />
                        </div>

                        <FinancialSection
                            id="approved-budget-details"
                            title="Approved budget"
                            description="Approval details for the selected fiscal year."
                        >
                            <div className="border-line-soft shadow-card rounded-xl border bg-white p-5">
                                <FinancialDetailList
                                    items={[
                                        {
                                            label: 'Fiscal year',
                                            value: String(
                                                approvedAnnualBudget.fiscal_year,
                                            ),
                                        },
                                        {
                                            label: 'Approved at',
                                            value: formatDate(
                                                approvedAnnualBudget.approved_at,
                                            ),
                                        },
                                        {
                                            label: 'Approved by',
                                            value: personName(
                                                approvedAnnualBudget.approved_by,
                                            ),
                                        },
                                        {
                                            label: 'Original total',
                                            value: formatCurrency(
                                                approvedAnnualBudget.original_total,
                                            ),
                                        },
                                    ]}
                                />
                            </div>
                        </FinancialSection>

                        <FinancialSection
                            id="budget-funding-sources"
                            title="Sources of Funds"
                            description="Per-source adjusted balances and allocations."
                        >
                            <FinancialTableShell>
                                <table className="text-ink-muted w-full min-w-[760px] text-left text-sm">
                                    <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                                        <tr>
                                            <th className="px-4 py-3">
                                                Source
                                            </th>
                                            <th className="px-4 py-3">
                                                Original
                                            </th>
                                            <th className="px-4 py-3">
                                                Amendments
                                            </th>
                                            <th className="px-4 py-3">
                                                Adjusted
                                            </th>
                                            <th className="px-4 py-3">
                                                Allocated
                                            </th>
                                            <th className="px-4 py-3">
                                                Available
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-line-soft divide-y">
                                        {amendmentOptions.length === 0 ? (
                                            <FinancialEmptyTableRow
                                                colSpan={6}
                                                title="No funding sources"
                                                description="Add a funding source to this annual budget."
                                            />
                                        ) : (
                                            amendmentOptions.map((source) => (
                                                <tr
                                                    key={source.id}
                                                    className="bg-white"
                                                >
                                                    <td className="text-ink-strong px-4 py-3 font-medium">
                                                        {source.label}
                                                    </td>
                                                    <td className="tnum px-4 py-3">
                                                        {formatCurrency(
                                                            source.original_amount,
                                                        )}
                                                    </td>
                                                    <td className="tnum px-4 py-3">
                                                        {formatCurrency(
                                                            source.amendments_amount,
                                                        )}
                                                    </td>
                                                    <td className="tnum px-4 py-3">
                                                        {formatCurrency(
                                                            source.adjusted_amount,
                                                        )}
                                                    </td>
                                                    <td className="tnum px-4 py-3">
                                                        {formatCurrency(
                                                            source.allocated_amount,
                                                        )}
                                                    </td>
                                                    <td className="tnum text-brand-deep px-4 py-3 font-semibold">
                                                        {formatCurrency(
                                                            source.available_amount,
                                                        )}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </FinancialTableShell>
                        </FinancialSection>
                    </>
                ) : (
                    <FinancialEmptyState
                        title="No approved annual budget for this fiscal year"
                        description="Encode the approved annual budget and its funding sources to unlock allocation workflows."
                    />
                )}

                <div className="flex justify-end">
                    <FinancialActionButton onClick={openAnnualBudgetModal}>
                        Set Annual Budget
                    </FinancialActionButton>
                </div>
            </div>
        );
    };

    const renderAmendmentsTab = () => (
        <div className="space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="text-ink-strong text-lg font-semibold">
                        Budget amendments
                    </h2>
                    <p className="text-ink-muted mt-1 text-sm">
                        Approved amendments with effective dates affect
                        balances.
                    </p>
                </div>
                <FinancialActionButton
                    disabled={rows.length === 0}
                    onClick={() => openAmendment()}
                >
                    Record budget amendment
                </FinancialActionButton>
            </div>

            <FinancialSection
                id="annual-budget-amendments"
                title="Annual budget amendments"
                description="Amendments encoded against approved annual budget funding sources."
            >
                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[900px] text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="px-4 py-3">Fiscal Year</th>
                                <th className="px-4 py-3">Fund Source</th>
                                <th className="px-4 py-3">Amount</th>
                                <th className="px-4 py-3">Reference</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Effective Date</th>
                                <th className="px-4 py-3">Recorded By</th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {annualAmendments.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={7}
                                    title="No annual budget amendments"
                                    description="Approved annual budget amendments will appear here."
                                />
                            ) : (
                                annualAmendments.map((amendment) => (
                                    <tr key={amendment.id} className="bg-white">
                                        <td className="px-4 py-3">
                                            {amendment.annual_budget
                                                ?.fiscal_year ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            {amendment.fund_source?.label ??
                                                '—'}
                                        </td>
                                        <td className="tnum px-4 py-3">
                                            {formatCurrency(amendment.amount)}
                                        </td>
                                        <td className="px-4 py-3">
                                            {amendment.reference_no ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <FinancialStatusBadge
                                                tone={statusTone(
                                                    amendment.status,
                                                )}
                                            >
                                                {isEffectiveAmendment(
                                                    amendment.status,
                                                    amendment.effective_date,
                                                )
                                                    ? 'Applied'
                                                    : (amendment.status ??
                                                      'Pending')}
                                            </FinancialStatusBadge>
                                        </td>
                                        <td className="px-4 py-3">
                                            {formatDate(
                                                amendment.effective_date,
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {personName(amendment.created_by)}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>
            </FinancialSection>

            <FinancialSection
                id="allocation-amendments"
                title="Allocation amendments"
                description="Amendments encoded against individual allocation records."
            >
                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[1000px] text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="px-4 py-3">Fiscal Year</th>
                                <th className="px-4 py-3">Allocation</th>
                                <th className="px-4 py-3">Fund Source</th>
                                <th className="px-4 py-3">Amount</th>
                                <th className="px-4 py-3">Reference</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Effective Date</th>
                                <th className="px-4 py-3">Reconciliation</th>
                                <th className="px-4 py-3">Recorded By</th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {allocationAmendments.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={9}
                                    title="No allocation amendments"
                                    description="Approved allocation amendments will appear here."
                                />
                            ) : (
                                allocationAmendments.map((amendment) => (
                                    <tr key={amendment.id} className="bg-white">
                                        <td className="px-4 py-3">
                                            {amendment.fiscal_year ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            {amendment.allocation_name ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            {amendment.fund_source_label ?? '—'}
                                        </td>
                                        <td className="tnum px-4 py-3">
                                            {formatCurrency(amendment.amount)}
                                        </td>
                                        <td className="px-4 py-3">
                                            {amendment.reference_no ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <FinancialStatusBadge
                                                tone={statusTone(
                                                    isEffectiveAmendment(
                                                        amendment.status,
                                                        amendment.effective_date,
                                                    )
                                                        ? 'Approved'
                                                        : (amendment.status ??
                                                              ''),
                                                )}
                                            >
                                                {isEffectiveAmendment(
                                                    amendment.status,
                                                    amendment.effective_date,
                                                )
                                                    ? 'Applied'
                                                    : (amendment.status ??
                                                      'Pending')}
                                            </FinancialStatusBadge>
                                        </td>
                                        <td className="px-4 py-3">
                                            {formatDate(
                                                amendment.effective_date,
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {amendment.requires_reconciliation ? (
                                                <FinancialStatusBadge tone="warning">
                                                    Required
                                                </FinancialStatusBadge>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {personName(amendment.created_by)}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>
            </FinancialSection>
        </div>
    );

    const renderMandatoryFundsTab = () => {
        const rulesByCode = new Map(
            mandatoryFundRules.map((rule) => [rule.code, rule]),
        );

        const complianceTone = (fund: MandatoryFundSummary) => {
            if (!fund.is_verified || Number(summary.fiscal_year ?? 0) < 2026) {
                return 'neutral' as const;
            }
            if (fund.allocation_shortfall > 0.005) {
                return 'danger' as const;
            }
            return 'success' as const;
        };

        const statusLabel = (fund: MandatoryFundSummary) => {
            if (!fund.is_verified || Number(summary.fiscal_year ?? 0) < 2026) {
                return 'Pending/Unverified';
            }
            return fund.compliance_status;
        };

        return (
            <div className="space-y-5">
                {Number(summary.fiscal_year ?? 0) < 2026 ? (
                    <FinancialNotice title="Verification rules" tone="neutral">
                        Mandatory fund rules are verified for FY2026 onwards.
                        Earlier fiscal years remain pending/unverified.
                    </FinancialNotice>
                ) : null}

                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[1100px] text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="px-4 py-3">Fund</th>
                                <th className="px-4 py-3">Required %</th>
                                <th className="px-4 py-3">Basis</th>
                                <th className="px-4 py-3">Required Budget</th>
                                <th className="px-4 py-3">Allocated</th>
                                <th className="px-4 py-3">Shortfall</th>
                                <th className="px-4 py-3">Used</th>
                                <th className="px-4 py-3">Remaining</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Reference</th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {(summary.mandatory_funds ?? []).length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={10}
                                    title="No mandatory fund rules"
                                    description="No active rules apply to the selected fiscal year."
                                />
                            ) : (
                                (summary.mandatory_funds ?? []).map((fund) => {
                                    const rule:
                                        | MandatoryFundRuleRecord
                                        | undefined = rulesByCode.get(
                                        fund.code,
                                    );
                                    const verified =
                                        fund.is_verified &&
                                        Number(summary.fiscal_year ?? 0) >=
                                            2026;

                                    return (
                                        <tr
                                            key={fund.code}
                                            className="bg-white"
                                        >
                                            <td className="text-ink-strong px-4 py-3 font-medium">
                                                {fund.label}
                                            </td>
                                            <td className="tnum px-4 py-3">
                                                {Number(
                                                    fund.required_percentage ??
                                                        0,
                                                ).toFixed(3)}
                                                %
                                            </td>
                                            <td className="px-4 py-3">
                                                {fund.calculation_basis}
                                            </td>
                                            <td className="tnum px-4 py-3">
                                                {formatCurrency(
                                                    fund.required_budget,
                                                )}
                                            </td>
                                            <td className="tnum px-4 py-3">
                                                {formatCurrency(
                                                    fund.actual_allocated_budget,
                                                )}
                                            </td>
                                            <td
                                                className={`tnum px-4 py-3 ${
                                                    verified &&
                                                    fund.allocation_shortfall >
                                                        0.005
                                                        ? 'text-destructive font-semibold'
                                                        : ''
                                                }`}
                                            >
                                                {formatCurrency(
                                                    fund.allocation_shortfall,
                                                )}
                                            </td>
                                            <td className="tnum px-4 py-3">
                                                {formatCurrency(
                                                    fund.amount_used,
                                                )}
                                            </td>
                                            <td className="tnum px-4 py-3">
                                                {formatCurrency(
                                                    fund.remaining_allocated_budget,
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <FinancialStatusBadge
                                                    tone={complianceTone(fund)}
                                                >
                                                    {statusLabel(fund)}
                                                </FinancialStatusBadge>
                                            </td>
                                            <td className="px-4 py-3 text-xs">
                                                <OfficialReference
                                                    url={
                                                        fund.official_reference ??
                                                        rule?.official_reference_url ??
                                                        null
                                                    }
                                                />
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>

                <FinancialSection
                    id="mandatory-fund-rules"
                    title="Rule details"
                    description="Legal basis and restrictions for the active rules."
                >
                    <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                        {mandatoryFundRules.map((rule) => (
                            <div
                                key={rule.id}
                                className="border-line-soft shadow-card rounded-xl border bg-white p-4 text-sm"
                            >
                                <p className="text-ink-strong font-semibold">
                                    {rule.label}
                                </p>
                                <p className="text-ink-muted mt-1 text-xs leading-5">
                                    {rule.legal_basis ??
                                        'No legal basis recorded.'}
                                </p>
                                <p className="text-ink-muted mt-2 text-xs">
                                    {rule.restrictions
                                        ? restrictionText(rule.restrictions)
                                        : 'No restrictions recorded.'}
                                </p>
                            </div>
                        ))}
                    </div>
                </FinancialSection>
            </div>
        );
    };

    return (
        <>
            <Head title="Allocation" />
            <AdminLayout active="financial-disclosure-allocation">
                <div className="mx-auto max-w-7xl space-y-6 p-4 sm:p-6 lg:p-8">
                    <header className="border-line-soft border-b pb-5">
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <p className="text-brand text-sm font-medium">
                                    Financial Disclosure / Admin
                                </p>
                                <h1 className="text-ink-strong mt-1 text-2xl font-semibold">
                                    Allocation
                                </h1>
                                <p className="text-ink-muted mt-2 max-w-3xl text-sm leading-6">
                                    Manage annual budgets and fund allocations.
                                </p>
                            </div>
                            <div className="flex flex-wrap items-end gap-2">
                                <label className="block">
                                    <span className="text-ink-muted block text-xs font-semibold tracking-wide uppercase">
                                        Fiscal year
                                    </span>
                                    <select
                                        className={`${inputClass} mt-1 min-w-40`}
                                        value={filterForm.fiscal_year}
                                        onChange={(event) =>
                                            handleFiscalYearChange(
                                                event.target.value,
                                            )
                                        }
                                        aria-label="Select fiscal year"
                                    >
                                        <option value="">
                                            Latest fiscal year
                                        </option>
                                        {fiscalYearOptions.map((year) => (
                                            <option key={year} value={year}>
                                                {year}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <FinancialActionButton
                                    variant={
                                        approvedAnnualBudget
                                            ? 'secondary'
                                            : 'primary'
                                    }
                                    onClick={() =>
                                        approvedAnnualBudget
                                            ? changeTab('annual_budget')
                                            : openAnnualBudgetModal()
                                    }
                                >
                                    {approvedAnnualBudget
                                        ? 'View Annual Budget'
                                        : 'Set Annual Budget'}
                                </FinancialActionButton>
                            </div>
                        </div>
                    </header>

                    <FinancialAlert
                        success={flash?.success}
                        error={navigationError ?? flash?.error}
                    />

                    <nav
                        aria-label="Budget management sections"
                        className="border-line-soft bg-surface flex gap-1 overflow-x-auto rounded-xl border p-1"
                    >
                        {tabKeys.map((tabKey) => (
                            <button
                                key={tabKey}
                                type="button"
                                disabled={busy}
                                onClick={() => changeTab(tabKey)}
                                role="tab"
                                aria-selected={activeTab === tabKey}
                                className={`text-ink-muted rounded-lg px-4 py-2 text-sm font-semibold whitespace-nowrap transition disabled:opacity-60 ${
                                    activeTab === tabKey
                                        ? 'bg-brand text-white'
                                        : 'hover:text-ink-strong hover:bg-white'
                                }`}
                            >
                                {tabLabels[tabKey] ?? tabKey}
                            </button>
                        ))}
                    </nav>

                    {activeTab === 'allocation' ? renderRegisterTab() : null}
                    {activeTab === 'annual_budget'
                        ? renderAnnualBudgetTab()
                        : null}
                    {activeTab === 'mandatory_funds'
                        ? renderMandatoryFundsTab()
                        : null}
                    {activeTab === 'amendments' ? renderAmendmentsTab() : null}

                    {createOpen ? (
                        <ModalContainer
                            label="New allocation"
                            onClose={() => {
                                createForm.reset();
                                setCreateOpen(false);
                            }}
                        >
                            <div className="border-line-soft w-full max-w-3xl rounded-2xl border bg-white shadow-xl">
                                <ProfileModalHeader
                                    title="New allocation"
                                    description="Record an allocation against the approved annual budget."
                                    crumbs={registerCrumbs('New allocation')}
                                    onBack={() => setCreateOpen(false)}
                                    onClose={() => {
                                        createForm.reset();
                                        setCreateOpen(false);
                                    }}
                                />
                                <form
                                    onSubmit={submitCreate}
                                    className="space-y-4 p-5"
                                >
                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <FinancialField
                                            label="Program / Project"
                                            required
                                            error={createForm.errors.name}
                                        >
                                            <input
                                                className={inputClass}
                                                value={createForm.data.name}
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'name',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField
                                            label="Amount"
                                            required
                                            error={
                                                createForm.errors
                                                    .amount_approved
                                            }
                                        >
                                            <input
                                                type="number"
                                                step="0.01"
                                                className={inputClass}
                                                value={
                                                    createForm.data
                                                        .amount_approved
                                                }
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'amount_approved',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField
                                            label="Annual budget"
                                            required
                                        >
                                            <select
                                                className={inputClass}
                                                value={
                                                    createForm.data
                                                        .annual_budget_id
                                                }
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'annual_budget_id',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    Select annual budget
                                                </option>
                                                {approvedAnnualBudgets.map(
                                                    (budget) => (
                                                        <option
                                                            key={budget.id}
                                                            value={budget.id}
                                                        >
                                                            FY{' '}
                                                            {budget.fiscal_year}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Funding source">
                                            <select
                                                className={inputClass}
                                                value={
                                                    createForm.data
                                                        .fund_source_id
                                                }
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'fund_source_id',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    No specific funding source
                                                </option>
                                                {fundSourceOptions.map(
                                                    (source) => (
                                                        <option
                                                            key={source.id}
                                                            value={source.id}
                                                        >
                                                            {source.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Mandatory fund">
                                            <select
                                                className={inputClass}
                                                value={
                                                    createForm.data
                                                        .mandatory_fund_code
                                                }
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'mandatory_fund_code',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">None</option>
                                                {filterOptions.mandatory_fund_rules.map(
                                                    (rule) => (
                                                        <option
                                                            key={rule.code}
                                                            value={rule.code}
                                                        >
                                                            {rule.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField
                                            label="Fund type"
                                            required
                                        >
                                            <input
                                                className={inputClass}
                                                value={
                                                    createForm.data.fund_type
                                                }
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'fund_type',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField
                                            label="Category"
                                            required
                                        >
                                            <select
                                                className={inputClass}
                                                value={createForm.data.category}
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'category',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                {categories.map((category) => (
                                                    <option
                                                        key={category}
                                                        value={category}
                                                    >
                                                        {category}
                                                    </option>
                                                ))}
                                            </select>
                                        </FinancialField>
                                        <FinancialField
                                            label="Legacy source"
                                            required
                                        >
                                            <select
                                                className={inputClass}
                                                value={createForm.data.source}
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'source',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                {fundSources.map((source) => (
                                                    <option
                                                        key={source}
                                                        value={source}
                                                    >
                                                        {source}
                                                    </option>
                                                ))}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Reference">
                                            <input
                                                className={inputClass}
                                                value={
                                                    createForm.data.reference_no
                                                }
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'reference_no',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Attributed amount">
                                            <input
                                                type="number"
                                                step="0.01"
                                                className={inputClass}
                                                value={
                                                    createForm.data
                                                        .attributed_amount
                                                }
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'attributed_amount',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Classification">
                                            <label className="flex items-center gap-2 rounded-lg border border-line-soft px-3 py-2 text-sm text-ink-strong">
                                                <input
                                                    type="checkbox"
                                                    checked={createForm.data.is_assistance}
                                                    onChange={(event) =>
                                                        createForm.setData(
                                                            'is_assistance',
                                                            event.target.checked,
                                                        )
                                                    }
                                                />
                                                Financial assistance allocation
                                            </label>
                                        </FinancialField>
                                        <FinancialField label="Status" required>
                                            <select
                                                className={inputClass}
                                                value={createForm.data.status}
                                                onChange={(event) =>
                                                    createForm.setData(
                                                        'status',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                {allocationStatuses.map(
                                                    (status) => (
                                                        <option
                                                            key={status}
                                                            value={status}
                                                        >
                                                            {status}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                    </div>
                                    <div className="flex justify-end gap-2">
                                        <FinancialActionButton
                                            type="button"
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
                                            disabled={createForm.processing}
                                        >
                                            Save allocation
                                        </FinancialActionButton>
                                    </div>
                                </form>
                            </div>
                        </ModalContainer>
                    ) : null}

                    {editing ? (
                        <ModalContainer
                            label="Edit allocation"
                            onClose={() => setEditing(null)}
                        >
                            <div className="border-line-soft w-full max-w-3xl rounded-2xl border bg-white shadow-xl">
                                <ProfileModalHeader
                                    title="Edit allocation"
                                    description={editing.name}
                                    crumbs={registerCrumbs('Edit')}
                                    onBack={() => setEditing(null)}
                                    onClose={() => setEditing(null)}
                                />
                                <form
                                    onSubmit={submitEdit}
                                    className="space-y-4 p-5"
                                >
                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <FinancialField
                                            label="Program / Project"
                                            required
                                        >
                                            <input
                                                className={inputClass}
                                                value={editForm.data.name}
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'name',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Annual budget">
                                            <select
                                                className={inputClass}
                                                value={
                                                    editForm.data
                                                        .annual_budget_id
                                                }
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'annual_budget_id',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    No annual budget link
                                                </option>
                                                {approvedAnnualBudgets.map(
                                                    (budget) => (
                                                        <option
                                                            key={budget.id}
                                                            value={budget.id}
                                                        >
                                                            FY{' '}
                                                            {budget.fiscal_year}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Funding source">
                                            <select
                                                className={inputClass}
                                                value={
                                                    editForm.data.fund_source_id
                                                }
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'fund_source_id',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    No specific funding source
                                                </option>
                                                {fundSourceOptions.map(
                                                    (source) => (
                                                        <option
                                                            key={source.id}
                                                            value={source.id}
                                                        >
                                                            {source.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Mandatory fund">
                                            <select
                                                className={inputClass}
                                                value={
                                                    editForm.data
                                                        .mandatory_fund_code
                                                }
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'mandatory_fund_code',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">None</option>
                                                {filterOptions.mandatory_fund_rules.map(
                                                    (rule) => (
                                                        <option
                                                            key={rule.code}
                                                            value={rule.code}
                                                        >
                                                            {rule.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField
                                            label="Fund type"
                                            required
                                        >
                                            <input
                                                className={inputClass}
                                                value={editForm.data.fund_type}
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'fund_type',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField
                                            label="Category"
                                            required
                                        >
                                            <select
                                                className={inputClass}
                                                value={editForm.data.category}
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'category',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                {categories.map((category) => (
                                                    <option
                                                        key={category}
                                                        value={category}
                                                    >
                                                        {category}
                                                    </option>
                                                ))}
                                            </select>
                                        </FinancialField>
                                        <FinancialField
                                            label="Legacy source"
                                            required
                                        >
                                            <select
                                                className={inputClass}
                                                value={editForm.data.source}
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'source',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                {fundSources.map((source) => (
                                                    <option
                                                        key={source}
                                                        value={source}
                                                    >
                                                        {source}
                                                    </option>
                                                ))}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Reference">
                                            <input
                                                className={inputClass}
                                                value={
                                                    editForm.data.reference_no
                                                }
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'reference_no',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Attributed amount">
                                            <input
                                                type="number"
                                                step="0.01"
                                                className={inputClass}
                                                value={
                                                    editForm.data
                                                        .attributed_amount
                                                }
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'attributed_amount',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Classification">
                                            <label className="flex items-center gap-2 rounded-lg border border-line-soft px-3 py-2 text-sm text-ink-strong">
                                                <input
                                                    type="checkbox"
                                                    checked={editForm.data.is_assistance}
                                                    onChange={(event) =>
                                                        editForm.setData(
                                                            'is_assistance',
                                                            event.target.checked,
                                                        )
                                                    }
                                                />
                                                Financial assistance allocation
                                            </label>
                                        </FinancialField>
                                        <FinancialField label="Status" required>
                                            <select
                                                className={inputClass}
                                                value={editForm.data.status}
                                                onChange={(event) =>
                                                    editForm.setData(
                                                        'status',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                {allocationStatuses.map(
                                                    (status) => (
                                                        <option
                                                            key={status}
                                                            value={status}
                                                        >
                                                            {status}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                    </div>
                                    <div className="flex justify-end gap-2">
                                        <FinancialActionButton
                                            type="button"
                                            variant="secondary"
                                            onClick={() => setEditing(null)}
                                        >
                                            Cancel
                                        </FinancialActionButton>
                                        <FinancialActionButton
                                            type="submit"
                                            disabled={editForm.processing}
                                        >
                                            Save changes
                                        </FinancialActionButton>
                                    </div>
                                </form>
                            </div>
                        </ModalContainer>
                    ) : null}

                    {amendingOpen ? (
                        <ModalContainer
                            label="Record budget amendment"
                            onClose={() => setAmendingOpen(false)}
                        >
                            <div className="border-line-soft w-full max-w-2xl rounded-2xl border bg-white shadow-xl">
                                <ProfileModalHeader
                                    title="Record budget amendment"
                                    description="Signed amendments are preserved as separate records."
                                    crumbs={registerCrumbs('Amendment')}
                                    onBack={() => setAmendingOpen(false)}
                                    onClose={() => setAmendingOpen(false)}
                                />
                                <form
                                    onSubmit={submitAmendment}
                                    className="space-y-4 p-5"
                                >
                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <FinancialField label="Amount" required>
                                            <input
                                                type="number"
                                                step="0.01"
                                                className={inputClass}
                                                value={
                                                    amendmentForm.data.amount
                                                }
                                                onChange={(event) =>
                                                    amendmentForm.setData(
                                                        'amount',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Funding source">
                                            <select
                                                className={inputClass}
                                                value={
                                                    amendmentForm.data
                                                        .fund_source_id
                                                }
                                                onChange={(event) =>
                                                    amendmentForm.setData(
                                                        'fund_source_id',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    Use allocation source
                                                </option>
                                                {fundSourceOptions.map(
                                                    (source) => (
                                                        <option
                                                            key={source.id}
                                                            value={source.id}
                                                        >
                                                            {source.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Effective date">
                                            <input
                                                type="date"
                                                className={inputClass}
                                                value={
                                                    amendmentForm.data
                                                        .effective_date
                                                }
                                                onChange={(event) =>
                                                    amendmentForm.setData(
                                                        'effective_date',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Reference">
                                            <input
                                                className={inputClass}
                                                value={
                                                    amendmentForm.data
                                                        .reference_no
                                                }
                                                onChange={(event) =>
                                                    amendmentForm.setData(
                                                        'reference_no',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Reason" required>
                                            <textarea
                                                className={inputClass}
                                                rows={3}
                                                value={
                                                    amendmentForm.data.reason
                                                }
                                                onChange={(event) =>
                                                    amendmentForm.setData(
                                                        'reason',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                    </div>
                                    <div className="flex justify-end gap-2">
                                        <FinancialActionButton
                                            type="button"
                                            variant="secondary"
                                            onClick={() =>
                                                setAmendingOpen(false)
                                            }
                                        >
                                            Cancel
                                        </FinancialActionButton>
                                        <FinancialActionButton
                                            type="submit"
                                            disabled={amendmentForm.processing}
                                        >
                                            Record amendment
                                        </FinancialActionButton>
                                    </div>
                                </form>
                            </div>
                        </ModalContainer>
                    ) : null}

                    {annualBudgetOpen ? (
                        <ModalContainer
                            label="Set annual budget"
                            onClose={() => setAnnualBudgetOpen(false)}
                        >
                            <div className="border-line-soft flex max-h-[88vh] w-full max-w-4xl flex-col rounded-2xl border bg-white shadow-xl">
                                <ProfileModalHeader
                                    title="Set annual budget"
                                    description="Encode the approved annual budget and its funding sources."
                                    crumbs={registerCrumbs('Annual Budget')}
                                    onBack={() => setAnnualBudgetOpen(false)}
                                    onClose={() => setAnnualBudgetOpen(false)}
                                />
                                <form
                                    onSubmit={submitAnnualBudget}
                                    className="flex min-h-0 flex-1 flex-col"
                                >
                                    <div className="min-h-0 flex-1 space-y-4 overflow-y-auto p-5">
                                        {budgetErrorEntries.length > 0 ? (
                                            <FinancialAlert
                                                error={budgetErrorEntries
                                                    .map(
                                                        ([key, message]) =>
                                                            `${key}: ${message}`,
                                                    )
                                                    .join(' ')}
                                            />
                                        ) : null}
                                        <div className="border-line-soft bg-canvas/40 rounded-xl border p-4">
                                            <p className="text-ink-strong text-sm font-semibold">
                                                Official approval details
                                            </p>
                                            <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                <FinancialField
                                                    label="Fiscal year"
                                                    required
                                                >
                                                    <input
                                                        type="number"
                                                        className={inputClass}
                                                        value={
                                                            budgetForm.data
                                                                .fiscal_year
                                                        }
                                                        onChange={(event) =>
                                                            budgetForm.setData(
                                                                'fiscal_year',
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                    />
                                                </FinancialField>
                                                <FinancialField
                                                    label="Official approval date"
                                                    error={
                                                        budgetForm.errors
                                                            .approved_at
                                                    }
                                                    required
                                                >
                                                    <input
                                                        type="date"
                                                        className={inputClass}
                                                        value={
                                                            budgetForm.data
                                                                .approved_at
                                                        }
                                                        onChange={(event) =>
                                                            budgetForm.setData(
                                                                'approved_at',
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                    />
                                                </FinancialField>
                                                <div className="sm:col-span-2">
                                                    <FinancialField
                                                        label="Appropriation Ordinance / Official Budget Reference"
                                                        error={
                                                            budgetForm.errors
                                                                .official_reference
                                                        }
                                                        required
                                                    >
                                                        <input
                                                            type="text"
                                                            className={
                                                                inputClass
                                                            }
                                                            placeholder="e.g. Appropriation Ordinance No. 12-2026"
                                                            value={
                                                                budgetForm.data
                                                                    .official_reference
                                                            }
                                                            onChange={(event) =>
                                                                budgetForm.setData(
                                                                    'official_reference',
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                    </FinancialField>
                                                </div>
                                                <div className="sm:col-span-2">
                                                    <FinancialField
                                                        label="Total Approved Annual Budget"
                                                        error={
                                                            budgetForm.errors
                                                                .approved_total
                                                        }
                                                        required
                                                    >
                                                        <div className="relative">
                                                            <span className="text-ink-muted absolute top-1/2 left-3 -translate-y-1/2 text-sm">
                                                                ₱
                                                            </span>
                                                            <input
                                                                type="number"
                                                                inputMode="decimal"
                                                                min="0"
                                                                step="0.01"
                                                                className={`${inputClass} pl-8`}
                                                                placeholder="0.00"
                                                                value={
                                                                    budgetForm
                                                                        .data
                                                                        .approved_total
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    budgetForm.setData(
                                                                        'approved_total',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                            />
                                                        </div>
                                                    </FinancialField>
                                                </div>
                                            </div>
                                        </div>

                                        <div className="border-line-soft rounded-xl border p-4">
                                            <p className="text-ink-strong text-sm font-semibold">
                                                Sources of Funds
                                            </p>
                                            <div className="mt-3 flex flex-wrap items-end gap-2">
                                                <FinancialField label="Add funding source">
                                                    <select
                                                        className={inputClass}
                                                        value={
                                                            selectedFundSourceId
                                                        }
                                                        onChange={(event) =>
                                                            setSelectedFundSourceId(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                    >
                                                        <option value="">
                                                            Select source
                                                        </option>
                                                        {fundSourceOptions.map(
                                                            (source) => (
                                                                <option
                                                                    key={
                                                                        source.id
                                                                    }
                                                                    value={
                                                                        source.id
                                                                    }
                                                                >
                                                                    {
                                                                        source.label
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </FinancialField>
                                                <FinancialActionButton
                                                    type="button"
                                                    variant="secondary"
                                                    onClick={addBudgetRow}
                                                >
                                                    Add
                                                </FinancialActionButton>
                                                <FinancialActionButton
                                                    type="button"
                                                    variant="secondary"
                                                    onClick={() =>
                                                        setFundSourceOpen(true)
                                                    }
                                                >
                                                    Funding Sources
                                                </FinancialActionButton>
                                            </div>

                                            <div className="border-line-soft mt-3 grid grid-cols-1 gap-2 rounded-lg border bg-white p-3 sm:grid-cols-3">
                                                <div>
                                                    <p className="text-ink-faint text-[11px] font-semibold tracking-wide uppercase">
                                                        Approved budget
                                                    </p>
                                                    <p className="text-ink-strong text-sm font-semibold">
                                                        {formatCurrency(
                                                            budgetApprovedCents /
                                                                100,
                                                        )}
                                                    </p>
                                                </div>
                                                <div>
                                                    <p className="text-ink-faint text-[11px] font-semibold tracking-wide uppercase">
                                                        Sources total
                                                    </p>
                                                    <p className="text-ink-strong text-sm font-semibold">
                                                        {formatCurrency(
                                                            budgetSourceCents /
                                                                100,
                                                        )}
                                                    </p>
                                                </div>
                                                <div>
                                                    <p className="text-ink-faint text-[11px] font-semibold tracking-wide uppercase">
                                                        Difference
                                                    </p>
                                                    <p
                                                        className={`text-sm font-semibold ${budgetTotalsMatch ? 'text-ink-strong' : 'text-red-600'}`}
                                                    >
                                                        {formatCurrency(
                                                            budgetDifferenceCents /
                                                                100,
                                                        )}
                                                    </p>
                                                </div>
                                            </div>

                                            <div className="mt-3 space-y-2">
                                                {budgetForm.data.funding_sources
                                                    .length === 0 ? (
                                                    <p className="text-ink-muted text-sm">
                                                        Add at least one funding
                                                        source.
                                                    </p>
                                                ) : (
                                                    budgetForm.data.funding_sources.map(
                                                        (row, index) => (
                                                            <div
                                                                key={
                                                                    row.fund_source_id
                                                                }
                                                                className="border-line-soft flex flex-col gap-2 rounded-lg border bg-white px-3 py-2 sm:flex-row sm:items-center"
                                                            >
                                                                <p className="text-ink-strong min-w-0 flex-1 truncate text-sm font-medium">
                                                                    {row.label}
                                                                </p>
                                                                <div className="w-full sm:w-48">
                                                                    <FinancialField
                                                                        label="Amount"
                                                                        error={
                                                                            budgetForm
                                                                                .errors[
                                                                                `funding_sources.${index}.original_amount`
                                                                            ]
                                                                        }
                                                                    >
                                                                        <div className="relative">
                                                                            <span className="text-ink-muted absolute top-1/2 left-3 -translate-y-1/2 text-sm">
                                                                                ₱
                                                                            </span>
                                                                            <input
                                                                                type="number"
                                                                                inputMode="decimal"
                                                                                min="0"
                                                                                step="0.01"
                                                                                className={`${inputClass} pl-8`}
                                                                                placeholder="0.00"
                                                                                value={
                                                                                    row.original_amount
                                                                                }
                                                                                onChange={(
                                                                                    event,
                                                                                ) =>
                                                                                    updateBudgetRow(
                                                                                        index,
                                                                                        event
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                            />
                                                                        </div>
                                                                    </FinancialField>
                                                                </div>
                                                                <FinancialActionButton
                                                                    type="button"
                                                                    variant="secondary"
                                                                    onClick={() =>
                                                                        budgetForm.setData(
                                                                            'funding_sources',
                                                                            budgetForm.data.funding_sources.filter(
                                                                                (
                                                                                    _,
                                                                                    rowIndex,
                                                                                ) =>
                                                                                    rowIndex !==
                                                                                    index,
                                                                            ),
                                                                        )
                                                                    }
                                                                >
                                                                    Remove
                                                                </FinancialActionButton>
                                                            </div>
                                                        ),
                                                    )
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="border-line-soft flex justify-end gap-2 border-t bg-white px-5 py-4">
                                        <FinancialActionButton
                                            type="button"
                                            variant="secondary"
                                            onClick={() =>
                                                setAnnualBudgetOpen(false)
                                            }
                                        >
                                            Cancel
                                        </FinancialActionButton>
                                        <FinancialActionButton
                                            type="submit"
                                            disabled={budgetForm.processing}
                                        >
                                            Save annual budget
                                        </FinancialActionButton>
                                    </div>
                                </form>
                            </div>
                        </ModalContainer>
                    ) : null}

                    {fundSourceOpen && annualBudgetOpen ? (
                        <ModalContainer
                            label="Add funding source"
                            onClose={() => setFundSourceOpen(false)}
                        >
                            <div className="border-line-soft w-full max-w-lg rounded-2xl border bg-white shadow-xl">
                                <ProfileModalHeader
                                    title="Funding source"
                                    description="Add a custom funding source to the annual budget."
                                    crumbs={registerCrumbs('Funding Source')}
                                    onBack={() => setFundSourceOpen(false)}
                                    onClose={() => setFundSourceOpen(false)}
                                />
                                <form
                                    onSubmit={submitFundSource}
                                    className="space-y-4 p-5"
                                >
                                    <FinancialField
                                        label="Funding source name"
                                        error={fundSourceForm.errors.label}
                                        required
                                    >
                                        <input
                                            className={inputClass}
                                            placeholder="e.g. Grant"
                                            value={fundSourceForm.data.label}
                                            onChange={(event) =>
                                                fundSourceForm.setData(
                                                    'label',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </FinancialField>
                                    <div className="flex justify-end gap-2">
                                        <FinancialActionButton
                                            type="button"
                                            variant="secondary"
                                            onClick={() =>
                                                setFundSourceOpen(false)
                                            }
                                        >
                                            Cancel
                                        </FinancialActionButton>
                                        <FinancialActionButton
                                            type="submit"
                                            disabled={fundSourceForm.processing}
                                        >
                                            Add source
                                        </FinancialActionButton>
                                    </div>
                                </form>
                            </div>
                        </ModalContainer>
                    ) : null}

                    {annualAmendmentOpen && annualAmendmentBudget ? (
                        <ModalContainer
                            label="Record annual budget amendment"
                            onClose={() => {
                                setAnnualAmendmentOpen(false);
                                setAnnualAmendmentBudget(null);
                            }}
                        >
                            <div className="border-line-soft w-full max-w-2xl rounded-2xl border bg-white shadow-xl">
                                <ProfileModalHeader
                                    title="Record annual budget amendment"
                                    description={`FY ${annualAmendmentBudget.fiscal_year}`}
                                    crumbs={registerCrumbs('Annual Amendment')}
                                    onBack={() => {
                                        setAnnualAmendmentOpen(false);
                                        setAnnualAmendmentBudget(null);
                                    }}
                                    onClose={() => {
                                        setAnnualAmendmentOpen(false);
                                        setAnnualAmendmentBudget(null);
                                    }}
                                />
                                <form
                                    onSubmit={submitAnnualAmendment}
                                    className="space-y-4 p-5"
                                >
                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <FinancialField
                                            label="Funding source"
                                            required
                                        >
                                            <select
                                                className={inputClass}
                                                value={
                                                    annualAmendmentForm.data
                                                        .fund_source_id
                                                }
                                                onChange={(event) =>
                                                    annualAmendmentForm.setData(
                                                        'fund_source_id',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    Select source
                                                </option>
                                                {amendmentOptions.map(
                                                    (source) => (
                                                        <option
                                                            key={source.id}
                                                            value={source.id}
                                                        >
                                                            {source.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </FinancialField>
                                        <FinancialField label="Amount" required>
                                            <input
                                                type="number"
                                                step="0.01"
                                                className={inputClass}
                                                value={
                                                    annualAmendmentForm.data
                                                        .amount
                                                }
                                                onChange={(event) =>
                                                    annualAmendmentForm.setData(
                                                        'amount',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField
                                            label="Effective date"
                                            required
                                        >
                                            <input
                                                type="date"
                                                className={inputClass}
                                                value={
                                                    annualAmendmentForm.data
                                                        .effective_date
                                                }
                                                onChange={(event) =>
                                                    annualAmendmentForm.setData(
                                                        'effective_date',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField
                                            label="Reference"
                                            required
                                        >
                                            <input
                                                className={inputClass}
                                                value={
                                                    annualAmendmentForm.data
                                                        .reference_no
                                                }
                                                onChange={(event) =>
                                                    annualAmendmentForm.setData(
                                                        'reference_no',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                        <FinancialField label="Reason" required>
                                            <textarea
                                                className={inputClass}
                                                rows={3}
                                                value={
                                                    annualAmendmentForm.data
                                                        .reason
                                                }
                                                onChange={(event) =>
                                                    annualAmendmentForm.setData(
                                                        'reason',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </FinancialField>
                                    </div>
                                    <div className="flex justify-end gap-2">
                                        <FinancialActionButton
                                            type="button"
                                            variant="secondary"
                                            onClick={() => {
                                                setAnnualAmendmentOpen(false);
                                                setAnnualAmendmentBudget(null);
                                            }}
                                        >
                                            Cancel
                                        </FinancialActionButton>
                                        <FinancialActionButton
                                            type="submit"
                                            disabled={
                                                annualAmendmentForm.processing
                                            }
                                        >
                                            Record amendment
                                        </FinancialActionButton>
                                    </div>
                                </form>
                            </div>
                        </ModalContainer>
                    ) : null}

                    {detailsOpen ? (
                        <ModalContainer
                            label="Allocation details"
                            onClose={closeDetails}
                        >
                            <div className="border-line-soft w-full max-w-5xl rounded-2xl border bg-white shadow-xl">
                                <ProfileModalHeader
                                    title="Allocation details"
                                    description={
                                        details?.allocation.name ??
                                        detailsTarget?.name ??
                                        'Loading allocation…'
                                    }
                                    crumbs={detailsCrumbs}
                                    onBack={() => {
                                        closeDetails();
                                        changeTab('allocation');
                                    }}
                                    onClose={closeDetails}
                                />
                                <div
                                    ref={detailsBodyRef}
                                    className="max-h-[75vh] space-y-5 overflow-y-auto p-5"
                                >
                                    {detailsLoading ? (
                                        <p className="text-ink-muted text-sm">
                                            Loading details…
                                        </p>
                                    ) : null}
                                    {detailsError ? (
                                        <FinancialAlert error={detailsError} />
                                    ) : null}
                                    {details && !detailsLoading ? (
                                        <>
                                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                                <FinancialMetric
                                                    label="Original allocation"
                                                    value={formatCurrency(
                                                        details.balance
                                                            .approved,
                                                    )}
                                                    hint="Approved amount."
                                                    icon={Banknote}
                                                />
                                                <FinancialMetric
                                                    label="Adjusted allocation"
                                                    value={formatCurrency(
                                                        details.balance
                                                            .available,
                                                    )}
                                                    hint="Approved plus effective amendments."
                                                    icon={CircleDollarSign}
                                                />
                                                <FinancialMetric
                                                    label="Released amount"
                                                    value={formatCurrency(
                                                        details.balance.used,
                                                    )}
                                                    hint="Released disbursements."
                                                    icon={Wallet}
                                                />
                                                <FinancialMetric
                                                    label="Available for new disbursements"
                                                    value={formatCurrency(
                                                        details.balance
                                                            .available_for_disbursement,
                                                    )}
                                                    hint="Excludes reserved disbursements."
                                                    icon={ShieldAlert}
                                                />
                                            </div>

                                            <FinancialSection
                                                id="allocation-detail-fields"
                                                title="Financial details"
                                                description="Saved allocation metadata and effective balances."
                                            >
                                                <div className="border-line-soft shadow-card rounded-xl border bg-white p-5">
                                                    <FinancialDetailList
                                                        items={[
                                                            {
                                                                label: 'Fiscal year',
                                                                value: String(
                                                                    details
                                                                        .allocation
                                                                        .fiscal_year,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Category',
                                                                value: details
                                                                    .allocation
                                                                    .category,
                                                            },
                                                            {
                                                                label: 'Classification',
                                                                value: details.allocation.is_assistance
                                                                    ? 'Financial assistance'
                                                                    : 'General allocation',
                                                            },
                                                            {
                                                                label: 'Funding source',
                                                                value:
                                                                    details
                                                                        .allocation
                                                                        .fund_source_label ??
                                                                    details
                                                                        .allocation
                                                                        .source,
                                                            },
                                                            {
                                                                label: 'Original allocation',
                                                                value: formatCurrency(
                                                                    details
                                                                        .balance
                                                                        .approved,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Approved amendments',
                                                                value: formatCurrency(
                                                                    details
                                                                        .balance
                                                                        .amendments,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Adjusted allocation',
                                                                value: formatCurrency(
                                                                    details
                                                                        .balance
                                                                        .available,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Reserved amount',
                                                                value: formatCurrency(
                                                                    details
                                                                        .balance
                                                                        .reserved,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Released amount',
                                                                value: formatCurrency(
                                                                    details
                                                                        .balance
                                                                        .used,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Remaining balance',
                                                                value: formatCurrency(
                                                                    details
                                                                        .balance
                                                                        .remaining,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Available for new disbursements',
                                                                value: formatCurrency(
                                                                    details
                                                                        .balance
                                                                        .available_for_disbursement,
                                                                ),
                                                            },
                                                            {
                                                                label: 'Percentage used',
                                                                value: `${Number(
                                                                    details
                                                                        .allocation
                                                                        .percentage_used ??
                                                                        0,
                                                                ).toFixed(2)}%`,
                                                            },
                                                            {
                                                                label: 'Status',
                                                                value: details
                                                                    .allocation
                                                                    .status,
                                                            },
                                                            {
                                                                label: 'Reference',
                                                                value:
                                                                    details
                                                                        .allocation
                                                                        .reference_no ??
                                                                    '—',
                                                            },
                                                            {
                                                                label: 'Encoded by',
                                                                value: details
                                                                    .allocation
                                                                    .created_by,
                                                            },
                                                        ]}
                                                    />
                                                </div>
                                            </FinancialSection>

                                            <FinancialSection
                                                id="allocation-audit-history"
                                                title="Audit and amendment history"
                                                description="Preserved allocation records and disbursement history."
                                            >
                                                <div className="space-y-2">
                                                    {details.amendments
                                                        .length === 0 ? (
                                                        <FinancialEmptyState
                                                            title="No amendments"
                                                            description="No amendment records are linked to this allocation."
                                                        />
                                                    ) : (
                                                        details.amendments.map(
                                                            (amendment) => (
                                                                <div
                                                                    key={
                                                                        amendment.id
                                                                    }
                                                                    className="border-line-soft bg-surface rounded-lg border px-4 py-3 text-sm"
                                                                >
                                                                    <div className="flex flex-wrap items-center gap-2">
                                                                        <span className="text-ink-strong font-semibold">
                                                                            {formatCurrency(
                                                                                amendment.amount,
                                                                            )}
                                                                        </span>
                                                                        <FinancialStatusBadge
                                                                            tone={statusTone(
                                                                                amendment.status ??
                                                                                    '',
                                                                            )}
                                                                        >
                                                                            {amendment.status ??
                                                                                'Pending'}
                                                                        </FinancialStatusBadge>
                                                                        <span className="text-ink-muted">
                                                                            {formatDate(
                                                                                amendment.effective_date,
                                                                            )}
                                                                        </span>
                                                                        <span className="text-ink-muted">
                                                                            {amendment.fund_source_label ??
                                                                                'No fund source'}
                                                                        </span>
                                                                        {amendment.requires_reconciliation ? (
                                                                            <FinancialStatusBadge tone="warning">
                                                                                Requires
                                                                                reconciliation
                                                                            </FinancialStatusBadge>
                                                                        ) : null}
                                                                    </div>
                                                                    <p className="text-ink-muted mt-1 text-xs">
                                                                        {amendment.reference_no ??
                                                                            'No reference'}{' '}
                                                                        —{' '}
                                                                        {amendment.reason ??
                                                                            'No reason'}
                                                                    </p>
                                                                </div>
                                                            ),
                                                        )
                                                    )}
                                                    {details.disbursements.map(
                                                        (disbursement) => (
                                                            <div
                                                                key={
                                                                    disbursement.id
                                                                }
                                                                className="border-line-soft bg-surface flex items-center justify-between gap-3 rounded-lg border px-4 py-3 text-sm"
                                                            >
                                                                <span className="text-ink-strong">
                                                                    {
                                                                        disbursement.payee
                                                                    }
                                                                    <span className="text-ink-faint block text-xs font-normal">
                                                                        {formatDate(
                                                                            disbursement.disbursement_date,
                                                                        )}
                                                                    </span>
                                                                </span>
                                                                <span className="tnum">
                                                                    {formatCurrency(
                                                                        disbursement.amount,
                                                                    )}
                                                                </span>
                                                                <FinancialStatusBadge
                                                                    tone={statusTone(
                                                                        disbursement.status,
                                                                    )}
                                                                >
                                                                    {
                                                                        disbursement.status
                                                                    }
                                                                </FinancialStatusBadge>
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                            </FinancialSection>

                                            <div className="flex flex-wrap justify-end gap-2">
                                                <FinancialActionButton
                                                    variant="secondary"
                                                    onClick={() => {
                                                        openEdit(
                                                            details.allocation,
                                                        );
                                                        closeDetails();
                                                    }}
                                                >
                                                    Edit
                                                </FinancialActionButton>
                                                <FinancialActionButton
                                                    variant="secondary"
                                                    onClick={() => {
                                                        closeDetails();
                                                        openAmendment(
                                                            details.allocation,
                                                        );
                                                    }}
                                                >
                                                    Amend
                                                </FinancialActionButton>
                                                <FinancialActionButton
                                                    variant="danger"
                                                    onClick={() => {
                                                        setStatus(
                                                            details.allocation,
                                                            details.allocation
                                                                .status ===
                                                                'Archived'
                                                                ? 'Active'
                                                                : 'Archived',
                                                        );
                                                        closeDetails();
                                                    }}
                                                >
                                                    {details.allocation
                                                        .status === 'Archived'
                                                        ? 'Restore'
                                                        : 'Archive'}
                                                </FinancialActionButton>
                                            </div>
                                        </>
                                    ) : null}
                                </div>
                            </div>
                        </ModalContainer>
                    ) : null}
                </div>
            </AdminLayout>
        </>
    );
}
