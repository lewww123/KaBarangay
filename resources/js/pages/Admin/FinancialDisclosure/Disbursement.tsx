import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import axios from 'axios';
import type { FormEvent } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
    BadgeCheck,
    Ban,
    Banknote,
    BarChart3,
    CheckCircle2,
    ChevronDown,
    ClipboardCheck,
    FilePlus2,
    Landmark,
    Pencil,
    ShieldCheck,
    Wallet,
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
    type DisbursementAnalytics,
    type DisbursementDetails,
    type DisbursementHistoryEntry,
    type DisbursementPageProps,
    type DisbursementProject,
    type DisbursementProjectDetails,
    type DisbursementRecord,
    type SupplierRecord,
} from '@/types/financialDisclosure';

const baseUrl = '/admin/financial-disclosure/disbursements';

const tabKeys = ['all', 'by_project', 'assistance', 'suppliers', 'history', 'analytics'];

const tabLabels: Record<string, string> = {
    all: 'All Disbursements',
    by_project: 'By Project',
    assistance: 'Financial Assistance',
    suppliers: 'Supplier Repository',
    history: 'Transaction History',
    analytics: 'Analytics',
};

const categories = ['PS', 'MOOE', 'CO'];

const periodLabels: Record<string, string> = {
    monthly: 'Monthly',
    quarterly: 'Quarterly',
    yearly: 'Yearly',
};

type DisbursementFormData = {
    disbursement_date: string;
    allocation_id: string;
    payee: string;
    purpose: string;
    amount: string;
    dv_number: string;
    supporting_reference: string;
    is_financial_assistance: boolean;
    beneficiary_resident_id: string;
    supplier_id: string;
    assistance_type: string;
    beneficiary_sector: string;
    payee_type: string;
};

type FilterForm = {
    tab: string;
    search: string;
    payee: string;
    purpose: string;
    dv_number: string;
    date_from: string;
    date_to: string;
    status: string;
    allocation_id: string;
    category: string;
    fiscal_year: number | '';
    period: string;
    sort: string;
    assistance_type: string;
    sector: string;
    supplier_id: string;
    supplier_status: string;
};

type DisbursementAllocationOption =
    DisbursementPageProps['allocationOptions'][number];

function statusTone(status: string) {
    if (status === 'Released') return 'success' as const;
    if (status === 'Approved') return 'info' as const;
    if (status === 'Voided') return 'danger' as const;

    return 'warning' as const;
}

const inputClass =
    'block w-full rounded-lg border border-line-soft bg-white px-3 py-2 text-sm text-ink-strong placeholder:text-ink-faint';

export default function Disbursement() {
    const {
        disbursements,
        summary,
        projects,
        history,
        analytics,
        allocationOptions,
        assistanceDisbursements,
        assistanceSummary,
        supplierOptions,
        suppliers,
        supplierSummary,
        filters,
        statuses,
        flash,
    } = usePage<DisbursementPageProps>().props;

    const eligibleAllocations = allocationOptions.filter(
        (allocation) => allocation.eligible,
    );

    const [filterForm, setFilterForm] = useState<FilterForm>({
        ...filters,
        assistance_type: filters.assistance_type ?? '',
    } as FilterForm);
    const [activeTab, setActiveTab] = useState(
        tabKeys.includes(filters.tab) ? filters.tab : 'all',
    );
    const [busy, setBusy] = useState(false);
    const [navigationError, setNavigationError] = useState<string | null>(null);
    const [createOpen, setCreateOpen] = useState(false);
    const [editing, setEditing] = useState<DisbursementRecord | null>(null);
    const [viewing, setViewing] = useState<DisbursementDetails | null>(null);
    const [detailsError, setDetailsError] = useState<string | null>(null);
    const [detailsLoading, setDetailsLoading] = useState(false);
    const [projectView, setProjectView] =
        useState<DisbursementProjectDetails | null>(null);
    const [projectError, setProjectError] = useState<string | null>(null);
    const [projectLoading, setProjectLoading] = useState(false);
    const [voiding, setVoiding] = useState<DisbursementRecord | null>(null);

    const busyRef = useRef(false);
    const searchTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const requestSeq = useRef(0);
    const detailsController = useRef<AbortController | null>(null);
    const mounted = useRef(false);

    const emptyForm: DisbursementFormData = {
        disbursement_date: new Date().toISOString().slice(0, 10),
        allocation_id: eligibleAllocations[0]?.id ?? '',
        payee: '',
        purpose: '',
        amount: '',
        dv_number: '',
        supporting_reference: '',
        is_financial_assistance: false,
        beneficiary_resident_id: '',
        supplier_id: '',
        assistance_type: '',
        beneficiary_sector: '',
        payee_type: '',
    };

    const createForm = useForm<DisbursementFormData>({ ...emptyForm });
    const editForm = useForm<DisbursementFormData>({ ...emptyForm });
    const voidForm = useForm({ void_reason: '' });
    const [supplierModal, setSupplierModal] = useState<null | 'create' | { id: string; name: string; category: string | null; contact_person: string | null; contact_number: string | null; address: string | null; email: string | null; tin_registration: string | null; status: string; notes: string | null }>(null);
    const supplierForm = useForm({
        name: '',
        category: '',
        contact_person: '',
        contact_number: '',
        address: '',
        email: '',
        tin_registration: '',
        status: 'Active',
        notes: '',
    });
    const attachmentForm = useForm({
        title: '',
        record_type: 'disbursement',
        record_id: '',
        file: null as File | null,
    });

    useEffect(() => {
        setActiveTab(tabKeys.includes(filters.tab) ? filters.tab : 'all');
    }, [filters.tab]);

    useEffect(() => {
        if (!mounted.current) {
            mounted.current = true;

            return;
        }

        if (filterForm.search === filters.search) {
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

    useEffect(
        () => () => {
            detailsController.current?.abort();
            if (searchTimer.current) {
                clearTimeout(searchTimer.current);
            }
        },
        [],
    );

    const navigate = useCallback(
        (nextTab: string, overrides: Partial<FilterForm> = {}) => {
            if (busyRef.current) {
                return;
            }

            const payload = { ...filterForm, ...overrides, tab: nextTab };
            const sequence = ++requestSeq.current;

            busyRef.current = true;
            setBusy(true);
            setNavigationError(null);
            setActiveTab(nextTab);
            setFilterForm(payload);

            router.get(baseUrl, payload, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: [
                    'disbursements',
                    'projects',
                    'history',
                    'analytics',
                    'summary',
                    'allocationOptions',
                    'assistanceDisbursements',
                    'assistanceSummary',
                    'supplierOptions',
                    'suppliers',
                    'supplierSummary',
                    'filters',
                    'tabs',
                    'flash',
                ],
                onFinish: () => {
                    if (sequence !== requestSeq.current) {
                        return;
                    }

                    busyRef.current = false;
                    setBusy(false);
                },
                onError: () => {
                    if (sequence !== requestSeq.current) {
                        return;
                    }

                    setNavigationError(
                        'The disbursement data could not be loaded.',
                    );
                },
            });
        },
        [filterForm],
    );

    const applyFilters = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        navigate(activeTab);
    };

    const clearFilters = () => {
        const empty: FilterForm = {
            tab: activeTab,
            search: '',
            payee: '',
            purpose: '',
            dv_number: '',
            date_from: '',
            date_to: '',
            status: '',
            allocation_id: '',
            category: '',
            fiscal_year: '',
            period: 'monthly',
            sort: 'date_desc',
            assistance_type: '',
            sector: '',
            supplier_id: '',
            supplier_status: '',
        };
        navigate(activeTab, empty);
    };

    const openCreate = () => {
        createForm.reset();
        createForm.setData('allocation_id', eligibleAllocations[0]?.id ?? '');
        setCreateOpen(true);
    };

    const openEdit = (record: DisbursementRecord) => {
        setEditing(record);
        editForm.setData({
            disbursement_date: record.disbursement_date ?? '',
            allocation_id: record.allocation_id,
            payee: record.payee,
            purpose: record.purpose,
            amount: String(record.amount),
            dv_number: record.dv_number ?? '',
            supporting_reference: record.supporting_reference ?? '',
            is_financial_assistance: Boolean(record.is_financial_assistance),
            beneficiary_resident_id: record.beneficiary_resident_id ? String(record.beneficiary_resident_id) : '',
            supplier_id: record.supplier_id ?? '',
            assistance_type: record.assistance_type ?? '',
            beneficiary_sector: record.beneficiary_sector ?? '',
            payee_type: record.payee_type ?? '',
        });
    };

    const loadDetails = async <T,>(
        url: string,
        onSuccess: (data: T) => void,
        onError: (message: string) => void,
        finish: () => void,
    ) => {
        detailsController.current?.abort();
        const controller = new AbortController();
        detailsController.current = controller;

        try {
            const response = await axios.get<T>(url, {
                signal: controller.signal,
            });
            onSuccess(response.data);
        } catch (error) {
            if (!axios.isCancel(error)) {
                onError('The requested details could not be loaded.');
            }
        } finally {
            if (detailsController.current === controller) {
                finish();
            }
        }
    };

    const view = (record: DisbursementRecord) => {
        setDetailsError(null);
        setViewing(null);
        setDetailsLoading(true);

        void loadDetails<DisbursementDetails>(
            `${baseUrl}/${record.id}`,
            setViewing,
            setDetailsError,
            () => setDetailsLoading(false),
        );
    };

    const viewProject = (project: DisbursementProject) => {
        setProjectError(null);
        setProjectView(null);
        setProjectLoading(true);

        void loadDetails<DisbursementProjectDetails>(
            `${baseUrl}/projects/${project.id}`,
            setProjectView,
            setProjectError,
            () => setProjectLoading(false),
        );
    };

    const submitCreate = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (busyRef.current || createForm.processing) {
            return;
        }

        busyRef.current = true;
        setBusy(true);
        createForm.post(baseUrl, {
            preserveScroll: true,
            onSuccess: () => {
                createForm.reset();
                setCreateOpen(false);
            },
            onFinish: () => {
                busyRef.current = false;
                setBusy(false);
            },
        });
    };

    const submitEdit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!editing || busyRef.current || editForm.processing) {
            return;
        }

        busyRef.current = true;
        setBusy(true);
        editForm.put(`${baseUrl}/${editing.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
            onFinish: () => {
                busyRef.current = false;
                setBusy(false);
            },
        });
    };

    const transition = (
        record: DisbursementRecord,
        action: 'approve' | 'release',
    ) => {
        if (busyRef.current) {
            return;
        }

        setNavigationError(null);
        setBusy(true);
        busyRef.current = true;
        router.post(
            `${baseUrl}/${record.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    busyRef.current = false;
                    setBusy(false);
                },
                onError: () =>
                    setNavigationError(
                        `The disbursement could not be ${action}d.`,
                    ),
            },
        );
    };

    const submitVoid = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!voiding || busyRef.current || voidForm.processing) {
            return;
        }

        busyRef.current = true;
        setBusy(true);
        voidForm.post(`${baseUrl}/${voiding.id}/void`, {
            preserveScroll: true,
            onSuccess: () => {
                voidForm.reset();
                setVoiding(null);
            },
            onFinish: () => {
                busyRef.current = false;
                setBusy(false);
            },
        });
    };

    const submitSupplier = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (busyRef.current || supplierForm.processing) return;
        busyRef.current = true;
        setBusy(true);
        const isEdit = supplierModal !== null && supplierModal !== 'create';
        const url = isEdit ? `${baseUrl}/suppliers/${supplierModal.id}` : `${baseUrl}/suppliers`;
        const opts = {
            preserveScroll: true,
            onSuccess: () => {
                supplierForm.reset();
                setSupplierModal(null);
            },
            onFinish: () => {
                busyRef.current = false;
                setBusy(false);
            },
        } as const;
        if (isEdit) {
            supplierForm.put(url, opts);
        } else {
            supplierForm.post(url, opts);
        }
    };

    const uploadAttachment = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!viewing || busyRef.current || attachmentForm.processing) {
            return;
        }

        busyRef.current = true;
        setBusy(true);
        attachmentForm.transform((data) => ({
            ...data,
            record_id: viewing.disbursement.id,
        }));
        attachmentForm.post('/admin/financial-disclosure/attachments', {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                attachmentForm.reset();
                view(viewing.disbursement);
            },
            onFinish: () => {
                busyRef.current = false;
                setBusy(false);
            },
        });
    };

    const fiscalYears = Array.from(
        new Set(allocationOptions.map((allocation) => allocation.fiscal_year)),
    ).sort((left, right) => right - left);

    const rows = Array.isArray(disbursements?.data) ? disbursements.data : [];

    return (
        <>
            <Head title="Financial Disclosure - Disbursement" />
            <AdminLayout active="financial-disclosure-disbursement">
                <div className="mx-auto max-w-7xl space-y-8 p-4 sm:p-6 lg:p-8">
                    <div className="scroll-mt-20">
                        <FinancialPageHeader
                            eyebrow="Financial Disclosure / Admin"
                            title="Disbursement"
                            description="Manage barangay expenses and payments."
                            actions={
                                <FinancialActionButton
                                    onClick={openCreate}
                                    disabled={busy}
                                >
                                    <FilePlus2 className="size-4" />
                                    New Disbursement
                                </FinancialActionButton>
                            }
                        />
                    </div>

                    <FinancialAlert
                        success={flash?.success}
                        error={
                            navigationError ??
                            detailsError ??
                            projectError ??
                            flash?.error
                        }
                    />

                    <section aria-labelledby="disbursement-overview">
                        <h2
                            id="disbursement-overview"
                            className="text-ink-strong mb-4 text-lg font-semibold"
                        >
                            Overview
                        </h2>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <FinancialMetric
                                label="Total Allocated"
                                value={formatCurrency(summary.total_allocated)}
                                icon={Wallet}
                            />
                            <FinancialMetric
                                label="Total Disbursed"
                                value={formatCurrency(summary.total_disbursed)}
                                icon={Banknote}
                            />
                            <FinancialMetric
                                label="Committed Funds"
                                value={formatCurrency(summary.committed_funds)}
                                icon={ClipboardCheck}
                            />
                            <FinancialMetric
                                label="Available Balance"
                                value={formatCurrency(
                                    summary.available_balance,
                                )}
                                icon={ShieldCheck}
                            />
                        </div>
                    </section>

                    <nav
                        aria-label="Disbursement sections"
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

                    <DisbursementFilters
                        filterForm={filterForm}
                        setFilterForm={setFilterForm}
                        applyFilters={applyFilters}
                        clearFilters={clearFilters}
                        busy={busy}
                        statuses={statuses}
                        allocationOptions={allocationOptions}
                        fiscalYears={fiscalYears}
                    />

                    {activeTab === 'all' ? (
                        <FinancialSection
                            id="disbursement-records"
                            title="Disbursement records"
                            description="Search, filter, sort, and page through saved disbursements."
                        >
                            <DisbursementsTable
                                rows={rows}
                                busy={busy}
                                onView={view}
                                onEdit={openEdit}
                                onApprove={(record) =>
                                    transition(record, 'approve')
                                }
                                onRelease={(record) =>
                                    transition(record, 'release')
                                }
                                onVoid={(record) => {
                                    setVoiding(record);
                                    voidForm.reset();
                                }}
                            />
                            {disbursements ? (
                                <Pagination
                                    paginator={disbursements}
                                    label="Disbursement"
                                />
                            ) : null}
                        </FinancialSection>
                    ) : null}

                    {activeTab === 'by_project' ? (
                        <FinancialSection
                            id="disbursement-by-project"
                            title="By Project"
                            description="Allocation-level totals with authoritative balances and drill-down transactions."
                        >
                            <ProjectsTable
                                projects={projects?.data ?? []}
                                busy={busy}
                                onView={viewProject}
                            />
                            {projects ? (
                                <Pagination
                                    paginator={projects}
                                    label="Project"
                                />
                            ) : null}
                        </FinancialSection>
                    ) : null}

                    {activeTab === 'assistance' ? (
                        <FinancialSection
                            id="disbursement-assistance"
                            title="Financial Assistance"
                            description="Beneficiary-linked disbursements with allocation and supplier traceability."
                            actions={
                                <FinancialActionButton onClick={openCreate} disabled={busy}>
                                    <FilePlus2 className="size-4" />
                                    New Assistance
                                </FinancialActionButton>
                            }
                        >
                            {assistanceSummary ? (
                                <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
                                    <FinancialMetric label="Approved Allocation" value={formatCurrency(assistanceSummary.approved_assistance_allocation)} icon={Wallet} />
                                    <FinancialMetric label="Released Assistance" value={formatCurrency(assistanceSummary.released_assistance)} icon={Banknote} />
                                    <FinancialMetric label="Approved Commitments" value={formatCurrency(assistanceSummary.approved_commitments)} icon={ClipboardCheck} />
                                    <FinancialMetric label="Available Balance" value={formatCurrency(assistanceSummary.available_balance)} icon={ShieldCheck} />
                                    <FinancialMetric label="Beneficiaries Served" value={String(assistanceSummary.beneficiaries_served)} icon={BadgeCheck} />
                                </div>
                            ) : null}
                            <DisbursementsTable
                                rows={assistanceDisbursements?.data ?? []}
                                busy={busy}
                                onView={view}
                                onEdit={openEdit}
                                onApprove={(record) => transition(record, 'approve')}
                                onRelease={(record) => transition(record, 'release')}
                                onVoid={(record) => {
                                    setVoiding(record);
                                    voidForm.reset();
                                }}
                            />
                            {assistanceDisbursements ? <Pagination paginator={assistanceDisbursements} label="Assistance" /> : null}
                        </FinancialSection>
                    ) : null}

                    {activeTab === 'suppliers' ? (
                        <FinancialSection
                            id="disbursement-suppliers"
                            title="Supplier Repository"
                            description="Manage suppliers and review linked disbursement transactions."
                            actions={
                                <FinancialActionButton
                                    onClick={() => {
                                        supplierForm.reset();
                                        supplierForm.setData('status', 'Active');
                                        setSupplierModal('create');
                                    }}
                                    disabled={busy}
                                >
                                    <FilePlus2 className="size-4" />
                                    Add Supplier
                                </FinancialActionButton>
                            }
                        >
                            {supplierSummary ? (
                                <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <FinancialMetric label="Total Suppliers" value={String(supplierSummary.total)} icon={Landmark} />
                                    <FinancialMetric label="Active Suppliers" value={String(supplierSummary.active)} icon={BadgeCheck} />
                                </div>
                            ) : null}
                            <SuppliersTable
                                rows={suppliers?.data ?? []}
                                busy={busy}
                                onEdit={(s) => {
                                    supplierForm.setData({
                                        name: s.name ?? '',
                                        category: s.category ?? '',
                                        contact_person: s.contact_person ?? '',
                                        contact_number: s.contact_number ?? '',
                                        address: s.address ?? '',
                                        email: s.email ?? '',
                                        tin_registration: s.tin_registration ?? '',
                                        status: s.status ?? 'Active',
                                        notes: s.notes ?? '',
                                    });
                                    setSupplierModal(s);
                                }}
                            />
                            {suppliers ? <Pagination paginator={suppliers} label="Supplier" /> : null}
                        </FinancialSection>
                    ) : null}

                    {activeTab === 'history' ? (
                        <FinancialSection
                            id="disbursement-transaction-history"
                            title="Transaction History"
                            description="Append-only audit entries for disbursement creation, updates, approvals, releases, and voids."
                        >
                            <HistoryTable
                                entries={history?.data ?? []}
                                busy={busy}
                            />
                            {history ? (
                                <Pagination
                                    paginator={history}
                                    label="Transaction"
                                />
                            ) : null}
                        </FinancialSection>
                    ) : null}

                    {activeTab === 'analytics' ? (
                        <FinancialSection
                            id="disbursement-analytics"
                            title="Disbursement Analytics"
                            description="Aggregated, server-computed summaries from authoritative disbursement records."
                        >
                            <AnalyticsTab
                                analytics={analytics}
                                busy={busy}
                                period={filterForm.period}
                                onPeriodChange={(period) => {
                                    setFilterForm({
                                        ...filterForm,
                                        period,
                                    });
                                    navigate('analytics', { period });
                                }}
                            />
                        </FinancialSection>
                    ) : null}

                    {createOpen ? (
                        <FinancialModal
                            title="New Disbursement"
                            description="Record a planned payment against a project allocation."
                            onClose={() => {
                                createForm.reset();
                                setCreateOpen(false);
                            }}
                        >
                            {eligibleAllocations.length === 0 ? (
                                <FinancialNotice title="No available allocations">
                                    Fund an approved allocation before recording
                                    a disbursement.{' '}
                                    <Link
                                        href="/admin/financial-disclosure/allocations"
                                        className="text-brand-deep font-semibold underline"
                                    >
                                        Manage allocations
                                    </Link>
                                </FinancialNotice>
                            ) : (
                                <DisbursementForm
                                    form={createForm}
                                    allocations={eligibleAllocations}
                                    supplierOptions={supplierOptions}
                                    onSubmit={submitCreate}
                                />
                            )}
                        </FinancialModal>
                    ) : null}

                    {editing ? (
                        <FinancialModal
                            title="Edit disbursement"
                            description="Only draft disbursements can be edited."
                            onClose={() => setEditing(null)}
                        >
                            <DisbursementForm
                                form={editForm}
                                allocations={allocationOptions.filter(
                                    (allocation) =>
                                        allocation.eligible ||
                                        allocation.id === editing.allocation_id,
                                )}
                                supplierOptions={supplierOptions}
                                onSubmit={submitEdit}
                                disableAllocation
                            />
                        </FinancialModal>
                    ) : null}

                    {voiding ? (
                        <FinancialModal
                            title="Void disbursement"
                            description={`${voiding.dv_number ?? voiding.payee} — ${formatCurrency(voiding.amount)}`}
                            onClose={() => setVoiding(null)}
                        >
                            <form onSubmit={submitVoid} className="space-y-4">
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
                                <FinancialActionButton
                                    type="submit"
                                    variant="danger"
                                    disabled={voidForm.processing}
                                >
                                    Void disbursement
                                </FinancialActionButton>
                            </form>
                        </FinancialModal>
                    ) : null}

                    {supplierModal ? (
                        <FinancialModal
                            title={supplierModal === 'create' ? 'Add Supplier' : 'Edit Supplier'}
                            description="Suppliers can be linked to disbursements and financial assistance records."
                            onClose={() => setSupplierModal(null)}
                        >
                            <form onSubmit={submitSupplier} className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FinancialField label="Name" required error={supplierForm.errors.name}>
                                    <input className={inputClass} value={supplierForm.data.name} onChange={(e) => supplierForm.setData('name', e.target.value)} />
                                </FinancialField>
                                <FinancialField label="Category" error={supplierForm.errors.category}>
                                    <input className={inputClass} value={supplierForm.data.category} onChange={(e) => supplierForm.setData('category', e.target.value)} />
                                </FinancialField>
                                <FinancialField label="Contact person" error={supplierForm.errors.contact_person}>
                                    <input className={inputClass} value={supplierForm.data.contact_person} onChange={(e) => supplierForm.setData('contact_person', e.target.value)} />
                                </FinancialField>
                                <FinancialField label="Contact number" error={supplierForm.errors.contact_number}>
                                    <input className={inputClass} value={supplierForm.data.contact_number} onChange={(e) => supplierForm.setData('contact_number', e.target.value)} />
                                </FinancialField>
                                <FinancialField label="Email" error={supplierForm.errors.email}>
                                    <input className={inputClass} value={supplierForm.data.email} onChange={(e) => supplierForm.setData('email', e.target.value)} />
                                </FinancialField>
                                <FinancialField label="TIN / Registration" error={supplierForm.errors.tin_registration}>
                                    <input className={inputClass} value={supplierForm.data.tin_registration} onChange={(e) => supplierForm.setData('tin_registration', e.target.value)} />
                                </FinancialField>
                                <div className="sm:col-span-2">
                                    <FinancialField label="Address" error={supplierForm.errors.address}>
                                        <textarea className={inputClass} rows={2} value={supplierForm.data.address} onChange={(e) => supplierForm.setData('address', e.target.value)} />
                                    </FinancialField>
                                </div>
                                <FinancialField label="Status" required error={supplierForm.errors.status}>
                                    <select className={inputClass} value={supplierForm.data.status} onChange={(e) => supplierForm.setData('status', e.target.value)}>
                                        <option value="Active">Active</option>
                                        <option value="Inactive">Inactive</option>
                                    </select>
                                </FinancialField>
                                <div className="sm:col-span-2">
                                    <FinancialField label="Notes" error={supplierForm.errors.notes}>
                                        <textarea className={inputClass} rows={2} value={supplierForm.data.notes} onChange={(e) => supplierForm.setData('notes', e.target.value)} />
                                    </FinancialField>
                                </div>
                                <div className="sm:col-span-2">
                                    <FinancialActionButton type="submit" disabled={supplierForm.processing || busy}>
                                        Save supplier
                                    </FinancialActionButton>
                                </div>
                            </form>
                        </FinancialModal>
                    ) : null}

                    {detailsLoading && !viewing ? (
                        <LoadingModal title="Disbursement details" />
                    ) : null}

                    {viewing ? (
                        <FinancialModal
                            title="Disbursement details"
                            description={`${viewing.disbursement.dv_number ?? viewing.disbursement.payee} — ${viewing.disbursement.status}`}
                            onClose={() => setViewing(null)}
                            wide
                        >
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <FinancialMetric
                                    label="Amount"
                                    value={formatCurrency(
                                        viewing.disbursement.amount,
                                    )}
                                    hint="Saved disbursement amount."
                                    icon={Banknote}
                                />
                                <FinancialMetric
                                    label="Remaining"
                                    value={formatCurrency(
                                        viewing.balance.remaining_balance,
                                    )}
                                    hint="Allocation balance excluding this record."
                                    icon={Wallet}
                                />
                                <FinancialMetric
                                    label="Allocated"
                                    value={formatCurrency(
                                        viewing.balance.effective_allocation,
                                    )}
                                    hint="Approved plus effective amendments."
                                    icon={ShieldCheck}
                                />
                                <FinancialMetric
                                    label="Available"
                                    value={formatCurrency(
                                        viewing.balance.available_balance,
                                    )}
                                    hint="Remaining balance excluding commitments."
                                    icon={ClipboardCheck}
                                />
                                <FinancialMetric
                                    label="Used"
                                    value={formatCurrency(
                                        viewing.balance.actual_disbursed,
                                    )}
                                    hint="Released records without reversals."
                                    icon={Landmark}
                                />
                                <FinancialMetric
                                    label="Committed"
                                    value={formatCurrency(
                                        viewing.balance.outstanding_commitments,
                                    )}
                                    hint="Approved records awaiting release."
                                    icon={ClipboardCheck}
                                />
                            </div>
                            <div className="mt-5">
                                <FinancialDetailList
                                    items={[
                                        {
                                            label: 'Allocation',
                                            value: `${viewing.disbursement.fiscal_year} — ${viewing.disbursement.allocation_name}`,
                                        },
                                        {
                                            label: 'Category',
                                            value: viewing.disbursement
                                                .allocation_category,
                                        },
                                        {
                                            label: 'Payee',
                                            value: viewing.disbursement.payee,
                                        },
                                        {
                                            label: 'Purpose',
                                            value: viewing.disbursement.purpose,
                                        },
                                        {
                                            label: 'Date',
                                            value: formatDate(
                                                viewing.disbursement
                                                    .disbursement_date,
                                            ),
                                        },
                                        {
                                            label: 'Prepared by',
                                            value: viewing.disbursement.prepared_by,
                                        },
                                        {
                                            label: 'Approved by',
                                            value: viewing.disbursement.approved_by ?? 'Not approved',
                                        },
                                        {
                                            label: 'Released by',
                                            value: viewing.disbursement.released_by ?? 'Not released',
                                        },
                                        {
                                            label: 'Assistance',
                                            value: viewing.disbursement.is_financial_assistance
                                                ? `Yes${viewing.disbursement.assistance_type ? ` (${viewing.disbursement.assistance_type})` : ''}`
                                                : 'No',
                                        },
                                        {
                                            label: 'Beneficiary',
                                            value: viewing.disbursement.beneficiary_name ?? '—',
                                        },
                                        {
                                            label: 'Supplier',
                                            value: viewing.disbursement.supplier_name ?? '—',
                                        },
                                        {
                                            label: 'Supporting ref.',
                                            value: viewing.disbursement.supporting_reference ?? '—',
                                        },
                                        {
                                            label: 'Status',
                                            value: viewing.disbursement.status,
                                        },
                                    ]}
                                />
                            </div>
                            {viewing.disbursement.void_reason ? (
                                <p className="text-destructive mt-4 text-sm">
                                    Void reason:{' '}
                                    {viewing.disbursement.void_reason}
                                </p>
                            ) : null}
                            {viewing.disbursement.reversal_reason ? (
                                <p className="text-destructive mt-2 text-sm">
                                    Reversal:{' '}
                                    {viewing.disbursement.reversal_reason}
                                </p>
                            ) : null}
                            <div className="mt-6">
                                <p className="text-ink-strong mb-2 text-sm font-semibold">
                                    Supporting documents
                                </p>
                                {viewing.attachments.length === 0 ? (
                                    <p className="text-ink-muted text-sm">
                                        No supporting documents uploaded.
                                    </p>
                                ) : (
                                    <ul className="divide-line-soft border-line-soft divide-y rounded-xl border">
                                        {viewing.attachments.map(
                                            (attachment) => (
                                                <li
                                                    key={attachment.id}
                                                    className="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
                                                >
                                                    <div>
                                                        <p className="text-ink-strong text-sm font-medium">
                                                            {attachment.title}
                                                        </p>
                                                        <p className="text-ink-muted mt-1 text-xs">
                                                            {
                                                                attachment.uploaded_by
                                                            }
                                                            {attachment.uploaded_at
                                                                ? ` · ${formatDate(attachment.uploaded_at)}`
                                                                : ''}
                                                        </p>
                                                    </div>
                                                    <div className="flex gap-3">
                                                        <a
                                                            href={
                                                                attachment.url
                                                            }
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="text-brand-deep text-xs font-semibold underline"
                                                        >
                                                            Open
                                                        </a>
                                                        <a
                                                            href={
                                                                attachment.download_url
                                                            }
                                                            className="text-brand-deep text-xs font-semibold underline"
                                                        >
                                                            Download
                                                        </a>
                                                    </div>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                )}
                                <form
                                    onSubmit={uploadAttachment}
                                    className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2"
                                >
                                    <FinancialField
                                        label="Document title"
                                        required
                                        error={attachmentForm.errors.title}
                                    >
                                        <input
                                            className={inputClass}
                                            value={attachmentForm.data.title}
                                            onChange={(event) =>
                                                attachmentForm.setData(
                                                    'title',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="Receipt, invoice, or proof of payment"
                                        />
                                    </FinancialField>
                                    <FinancialField
                                        label="Document file"
                                        required
                                        error={attachmentForm.errors.file}
                                    >
                                        <input
                                            type="file"
                                            accept=".pdf,.jpg,.jpeg,.png"
                                            className={inputClass}
                                            onChange={(event) =>
                                                attachmentForm.setData(
                                                    'file',
                                                    event.target.files?.[0] ??
                                                        null,
                                                )
                                            }
                                        />
                                    </FinancialField>
                                    <div className="flex items-end sm:col-span-2">
                                        <FinancialActionButton
                                            type="submit"
                                            disabled={
                                                busy ||
                                                attachmentForm.processing
                                            }
                                        >
                                            Upload document
                                        </FinancialActionButton>
                                    </div>
                                </form>
                            </div>
                            <div className="mt-6">
                                <p className="text-ink-strong mb-2 text-sm font-semibold">
                                    Transaction history
                                </p>
                                <HistoryTable
                                    entries={viewing.history}
                                    busy={false}
                                    compact
                                />
                            </div>
                        </FinancialModal>
                    ) : null}

                    {projectLoading && !projectView ? (
                        <LoadingModal title="Project details" />
                    ) : null}

                    {projectView ? (
                        <FinancialModal
                            title={`${projectView.project.fiscal_year} — ${projectView.project.name}`}
                            description="Project allocation balance and authoritative disbursement transactions."
                            onClose={() => setProjectView(null)}
                            wide
                        >
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <FinancialMetric
                                    label="Allocated"
                                    value={formatCurrency(
                                        projectView.balance
                                            .effective_allocation,
                                    )}
                                    hint="Approved plus effective amendments."
                                    icon={Wallet}
                                />
                                <FinancialMetric
                                    label="Disbursed"
                                    value={formatCurrency(
                                        projectView.balance.actual_disbursed,
                                    )}
                                    hint="Released records without reversals."
                                    icon={Banknote}
                                />
                                <FinancialMetric
                                    label="Committed"
                                    value={formatCurrency(
                                        projectView.balance
                                            .outstanding_commitments,
                                    )}
                                    hint="Approved records awaiting release."
                                    icon={ClipboardCheck}
                                />
                                <FinancialMetric
                                    label="Available"
                                    value={formatCurrency(
                                        projectView.balance.available_balance,
                                    )}
                                    hint="Allocated less disbursed and committed."
                                    icon={ShieldCheck}
                                />
                            </div>
                            <div className="mt-5">
                                <DisbursementsTable
                                    rows={projectView.transactions.data}
                                    busy={false}
                                    onView={view}
                                    onEdit={openEdit}
                                    onApprove={(record) =>
                                        transition(record, 'approve')
                                    }
                                    onRelease={(record) =>
                                        transition(record, 'release')
                                    }
                                    onVoid={(record) => {
                                        setVoiding(record);
                                        voidForm.reset();
                                    }}
                                    compact
                                />
                            </div>
                            <Pagination
                                paginator={projectView.transactions}
                                label="Project transaction"
                            />
                        </FinancialModal>
                    ) : null}
                </div>
            </AdminLayout>
        </>
    );
}

function DisbursementFilters({
    filterForm,
    setFilterForm,
    applyFilters,
    clearFilters,
    busy,
    statuses,
    allocationOptions,
    fiscalYears,
}: {
    filterForm: FilterForm;
    setFilterForm: (form: FilterForm) => void;
    applyFilters: (event: FormEvent<HTMLFormElement>) => void;
    clearFilters: () => void;
    busy: boolean;
    statuses: string[];
    allocationOptions: Array<{
        id: string;
        label: string;
        fiscal_year: number;
        category: string;
    }>;
    fiscalYears: number[];
}) {
    const [filtersOpen, setFiltersOpen] = useState(false);
    const activeFilterCount = [
        filterForm.fiscal_year,
        filterForm.payee,
        filterForm.purpose,
        filterForm.dv_number,
        filterForm.date_from,
        filterForm.date_to,
        filterForm.status,
        filterForm.allocation_id,
        filterForm.category,
    ].filter((value) => value !== '' && value !== undefined).length;

    return (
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
                    placeholder="Search disbursements"
                    aria-label="Search disbursements"
                />
                <select
                    className={`${inputClass} w-auto min-w-[140px]`}
                    value={filterForm.fiscal_year}
                    onChange={(event) =>
                        setFilterForm({
                            ...filterForm,
                            fiscal_year:
                                event.target.value === ''
                                    ? ''
                                    : Number(event.target.value),
                        })
                    }
                    aria-label="Fiscal year"
                >
                    <option value="">All years</option>
                    {fiscalYears.map((year) => (
                        <option key={year} value={year}>
                            {year}
                        </option>
                    ))}
                </select>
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
                    onClick={() => {
                        setFiltersOpen(false);
                        clearFilters();
                    }}
                    disabled={busy}
                >
                    Clear
                </FinancialActionButton>
            </div>

            {filtersOpen ? (
                <div className="border-line-soft mt-3 grid grid-cols-1 gap-3 border-t pt-3 sm:grid-cols-2 lg:grid-cols-3">
                    <FinancialField label="Payee">
                        <input
                            className={inputClass}
                            value={filterForm.payee}
                            onChange={(event) =>
                                setFilterForm({
                                    ...filterForm,
                                    payee: event.target.value,
                                })
                            }
                        />
                    </FinancialField>
                    <FinancialField label="Purpose">
                        <input
                            className={inputClass}
                            value={filterForm.purpose}
                            onChange={(event) =>
                                setFilterForm({
                                    ...filterForm,
                                    purpose: event.target.value,
                                })
                            }
                        />
                    </FinancialField>
                    <FinancialField label="DV number">
                        <input
                            className={inputClass}
                            value={filterForm.dv_number}
                            onChange={(event) =>
                                setFilterForm({
                                    ...filterForm,
                                    dv_number: event.target.value,
                                })
                            }
                        />
                    </FinancialField>
                    <FinancialField label="Date from">
                        <input
                            type="date"
                            className={inputClass}
                            value={filterForm.date_from}
                            onChange={(event) =>
                                setFilterForm({
                                    ...filterForm,
                                    date_from: event.target.value,
                                })
                            }
                        />
                    </FinancialField>
                    <FinancialField label="Date to">
                        <input
                            type="date"
                            className={inputClass}
                            value={filterForm.date_to}
                            onChange={(event) =>
                                setFilterForm({
                                    ...filterForm,
                                    date_to: event.target.value,
                                })
                            }
                        />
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
                            {statuses.map((status) => (
                                <option key={status} value={status}>
                                    {status}
                                </option>
                            ))}
                        </select>
                    </FinancialField>
                    <FinancialField label="Allocation">
                        <select
                            className={inputClass}
                            value={filterForm.allocation_id}
                            onChange={(event) =>
                                setFilterForm({
                                    ...filterForm,
                                    allocation_id: event.target.value,
                                })
                            }
                        >
                            <option value="">All allocations</option>
                            {allocationOptions.map((allocation) => (
                                <option
                                    key={allocation.id}
                                    value={allocation.id}
                                >
                                    {allocation.label}
                                </option>
                            ))}
                        </select>
                    </FinancialField>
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
                            {categories.map((category) => (
                                <option key={category} value={category}>
                                    {category}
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
                            <option value="date_desc">Date ↓</option>
                            <option value="date_asc">Date ↑</option>
                            <option value="payee_asc">Payee A–Z</option>
                            <option value="payee_desc">Payee Z–A</option>
                            <option value="amount_desc">Amount ↓</option>
                            <option value="amount_asc">Amount ↑</option>
                        </select>
                    </FinancialField>
                </div>
            ) : null}
        </form>
    );
}

function BeneficiarySearchField({ form }: { form: ReturnType<typeof useForm<DisbursementFormData>> }) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<Array<{ id: number; name: string; resident_number?: string | null; sector?: string | null; purok?: string | null }>>([]);
    const [loading, setLoading] = useState(false);
    const [selected, setSelected] = useState<{ id: number; name: string; sector?: string | null } | null>(null);
    const [history, setHistory] = useState<{ totals?: { released: number; approved_pending_release: number; draft: number }; assistances?: Array<any> } | null>(null);
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

    useEffect(() => {
        const id = form.data.beneficiary_resident_id;
        if (!id) { setSelected(null); setHistory(null); return; }
        if (selected && String(selected.id) === String(id)) return;
        // load history for existing id (edit mode)
        void axios.get(`${baseUrl}/assistance/residents/${id}/history`).then((r) => {
            const resident = r.data?.resident;
            if (resident) setSelected({ id: resident.id, name: resident.name, sector: resident.sector });
            setHistory({ totals: r.data?.totals, assistances: r.data?.assistances ?? [] });
        }).catch(() => {});
    }, [form.data.beneficiary_resident_id]);

    useEffect(() => () => { if (timer.current) clearTimeout(timer.current); }, []);

    const onQueryChange = (value: string) => {
        setQuery(value);
        if (timer.current) clearTimeout(timer.current);
        if (value.trim().length < 2) { setResults([]); return; }
        timer.current = setTimeout(async () => {
            setLoading(true);
            try {
                const res = await axios.get(`${baseUrl}/assistance/residents/search`, { params: { q: value.trim() } });
                setResults(res.data?.residents ?? []);
            } catch { setResults([]); }
            finally { setLoading(false); }
        }, 350);
    };

    const selectResident = async (r: { id: number; name: string; sector?: string | null }) => {
        form.setData({
            ...form.data,
            beneficiary_resident_id: String(r.id),
            beneficiary_sector: !form.data.beneficiary_sector && r.sector ? r.sector : form.data.beneficiary_sector,
        } as any);
        setSelected(r);
        setQuery('');
        setResults([]);
        try {
            const res = await axios.get(`${baseUrl}/assistance/residents/${r.id}/history`);
            setHistory({ totals: res.data?.totals, assistances: res.data?.assistances ?? [] });
        } catch { setHistory(null); }
    };

    return (
        <div className="space-y-2">
            <FinancialField label="Beneficiary resident" required error={(form.errors as any).beneficiary_resident_id}>
                <div className="space-y-2">
                    <input
                        className={inputClass}
                        value={query}
                        onChange={(e) => onQueryChange(e.target.value)}
                        placeholder="Search resident by name..."
                        aria-label="Search beneficiary resident"
                    />
                    {loading ? <p className="text-xs text-ink-muted">Searching residents…</p> : null}
                    {!loading && query.trim().length >= 2 && results.length === 0 ? (
                        <p className="text-xs text-ink-muted">No residents found.</p>
                    ) : null}
                    {results.length > 0 ? (
                        <div className="border-line-soft max-h-40 overflow-auto rounded-lg border bg-white">
                            {results.map((r) => (
                                <button
                                    key={r.id}
                                    type="button"
                                    className="hover:bg-canvas block w-full px-3 py-2 text-left text-sm"
                                    onClick={() => selectResident(r)}
                                >
                                    <span className="font-medium text-ink-strong">{r.name}</span>
                                    <span className="text-ink-muted ml-2 text-xs">
                                        {[r.sector, r.purok ? `Purok ${r.purok}` : null].filter(Boolean).join(' · ')}
                                    </span>
                                </button>
                            ))}
                        </div>
                    ) : null}
                    {selected ? (
                        <div className="bg-brand-soft/20 border-line-soft rounded-lg border px-3 py-2 text-sm">
                            <div className="flex items-center justify-between gap-2">
                                <div>
                                    <span className="font-semibold text-ink-strong">{selected.name}</span>
                                    {selected.sector ? <span className="text-ink-muted ml-2 text-xs">{selected.sector}</span> : null}
                                </div>
                                <button type="button" className="text-xs font-semibold text-brand-deep underline" onClick={() => { form.setData('beneficiary_resident_id', ''); setSelected(null); setHistory(null); }}>Clear</button>
                            </div>
                            {history?.totals ? (
                                <p className="text-xs text-ink-muted mt-1">
                                    History: Released {formatCurrency(history.totals.released)} · Approved {formatCurrency(history.totals.approved_pending_release)} · Draft {formatCurrency(history.totals.draft)}
                                </p>
                            ) : null}
                        </div>
                    ) : null}
                </div>
            </FinancialField>
        </div>
    );
}

function SuppliersTable({
    rows,
    busy,
    onEdit,
}: {
    rows: SupplierRecord[];
    busy: boolean;
    onEdit: (record: SupplierRecord) => void;
}) {
    return (
        <FinancialTableShell>
            <table className="text-ink-muted w-full min-w-[980px] text-left text-sm">
                <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                    <tr>
                        <th className="px-5 py-3">Supplier</th>
                        <th className="px-5 py-3">Category</th>
                        <th className="px-5 py-3">Contact</th>
                        <th className="px-5 py-3">Status</th>
                        <th className="px-5 py-3">Linked Txns</th>
                        <th className="px-5 py-3">Actual Payments</th>
                        <th className="px-5 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody className="divide-line-soft divide-y">
                    {busy ? (
                        <tr><td colSpan={7} className="px-5 py-10 text-center">Loading suppliers…</td></tr>
                    ) : rows.length === 0 ? (
                        <FinancialEmptyTableRow colSpan={7} title="No suppliers found" description="Add a supplier to link disbursements and assistance payments." />
                    ) : rows.map((s) => (
                        <tr key={s.id} className="bg-white">
                            <td className="text-ink-strong px-5 py-3 font-medium">
                                <span className="block">{s.name}</span>
                                {s.tin_registration ? <span className="text-ink-muted mt-1 block text-xs">TIN/Reg: {s.tin_registration}</span> : null}
                            </td>
                            <td className="px-5 py-3">{s.category ?? '—'}</td>
                            <td className="px-5 py-3">
                                <span className="block text-xs">{s.contact_person ?? '—'}</span>
                                <span className="block text-xs">{s.contact_number ?? ''}</span>
                            </td>
                            <td className="px-5 py-3"><FinancialStatusBadge tone={s.status === 'Active' ? 'success' : 'warning'}>{s.status}</FinancialStatusBadge></td>
                            <td className="px-5 py-3 tnum">{s.linked_transactions_count}</td>
                            <td className="px-5 py-3 tnum">{formatCurrency(s.actual_payments)}</td>
                            <td className="px-5 py-3">
                                <button type="button" onClick={() => onEdit(s)} className="text-brand-deep text-xs font-semibold underline">Edit</button>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </FinancialTableShell>
    );
}

function LoadingModal({ title }: { title: string }) {
    return (
        <FinancialModal
            title={title}
            description="Loading the authoritative records."
            onClose={() => undefined}
            wide
        >
            <p className="text-ink-muted text-sm">Loading details…</p>
        </FinancialModal>
    );
}

function DisbursementsTable({
    rows,
    busy,
    onView,
    onEdit,
    onApprove,
    onRelease,
    onVoid,
    compact = false,
}: {
    rows: DisbursementRecord[];
    busy: boolean;
    onView: (record: DisbursementRecord) => void;
    onEdit: (record: DisbursementRecord) => void;
    onApprove: (record: DisbursementRecord) => void;
    onRelease: (record: DisbursementRecord) => void;
    onVoid: (record: DisbursementRecord) => void;
    compact?: boolean;
}) {
    return (
        <FinancialTableShell>
            <table
                className={`text-ink-muted w-full text-left text-sm ${compact ? 'min-w-[980px]' : 'min-w-[1240px]'}`}
            >
                <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                    <tr>
                        <th className="px-5 py-3">Date</th>
                        <th className="px-5 py-3">DV Number</th>
                        <th className="px-5 py-3">Payee</th>
                        <th className="px-5 py-3">Purpose</th>
                        <th className="px-5 py-3">Allocation</th>
                        <th className="px-5 py-3">Amount</th>
                        <th className="px-5 py-3">Status</th>
                        <th className="px-5 py-3">Attribution</th>
                        <th className="px-5 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody className="divide-line-soft divide-y">
                    {busy ? (
                        <tr>
                            <td colSpan={9} className="px-5 py-10 text-center">
                                <p className="text-ink-muted text-sm">
                                    Loading disbursement records…
                                </p>
                            </td>
                        </tr>
                    ) : rows.length === 0 ? (
                        <FinancialEmptyTableRow
                            colSpan={9}
                            title="No disbursement records found"
                            description="Create a disbursement draft or adjust the active filters."
                        />
                    ) : (
                        rows.map((record) => (
                            <tr key={record.id} className="bg-white">
                                <td className="px-5 py-3">
                                    {formatDate(record.disbursement_date)}
                                </td>
                                <td className="text-ink-strong px-5 py-3 font-medium">
                                    {record.dv_number ?? '—'}
                                </td>
                                <td className="px-5 py-3">{record.payee}</td>
                                <td
                                    className="max-w-[16rem] truncate px-5 py-3"
                                    title={record.purpose}
                                >
                                    {record.purpose}
                                </td>
                                <td className="px-5 py-3">
                                    {record.fiscal_year} —{' '}
                                    {record.allocation_name}
                                </td>
                                <td className="tnum px-5 py-3">
                                    {formatCurrency(record.amount)}
                                </td>
                                <td className="px-5 py-3">
                                    <FinancialStatusBadge
                                        tone={statusTone(record.status)}
                                    >
                                        {record.status}
                                    </FinancialStatusBadge>
                                    {record.reversal_reason ? (
                                        <span className="text-destructive mt-1 block text-[11px]">
                                            Reversed
                                        </span>
                                    ) : null}
                                </td>
                                <td className="px-5 py-3">
                                    <span className="block text-xs">
                                        Prepared: {record.prepared_by}
                                    </span>
                                    <span className="block text-xs">
                                        Approved: {record.approved_by ?? '—'}
                                    </span>
                                    <span className="block text-xs">
                                        Released: {record.released_by ?? '—'}
                                    </span>
                                </td>
                                <td className="px-5 py-3">
                                    <div className="flex flex-wrap gap-2">
                                        <button
                                            type="button"
                                            onClick={() => onView(record)}
                                            className="text-brand-deep text-xs font-semibold underline"
                                        >
                                            View
                                        </button>
                                        {record.status === 'Draft' ? (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onEdit(record)
                                                    }
                                                    className="text-brand-deep inline-flex items-center gap-1 text-xs font-semibold underline"
                                                >
                                                    <Pencil className="size-3" />{' '}
                                                    Edit
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onApprove(record)
                                                    }
                                                    className="text-brand-deep inline-flex items-center gap-1 text-xs font-semibold underline"
                                                >
                                                    <BadgeCheck className="size-3" />{' '}
                                                    Approve
                                                </button>
                                            </>
                                        ) : null}
                                        {record.status === 'Approved' ? (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onRelease(record)
                                                }
                                                className="text-brand-deep inline-flex items-center gap-1 text-xs font-semibold underline"
                                            >
                                                <CheckCircle2 className="size-3" />{' '}
                                                Release
                                            </button>
                                        ) : null}
                                        {record.status !== 'Voided' ? (
                                            <button
                                                type="button"
                                                onClick={() => onVoid(record)}
                                                className="text-destructive inline-flex items-center gap-1 text-xs font-semibold underline"
                                            >
                                                <Ban className="size-3" /> Void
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
    );
}

function ProjectsTable({
    projects,
    busy,
    onView,
}: {
    projects: DisbursementProject[];
    busy: boolean;
    onView: (project: DisbursementProject) => void;
}) {
    return (
        <FinancialTableShell>
            <table className="text-ink-muted w-full min-w-[1100px] text-left text-sm">
                <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                    <tr>
                        <th className="px-5 py-3">Project</th>
                        <th className="px-5 py-3">Category</th>
                        <th className="px-5 py-3">Allocated</th>
                        <th className="px-5 py-3">Disbursed</th>
                        <th className="px-5 py-3">Committed</th>
                        <th className="px-5 py-3">Available</th>
                        <th className="px-5 py-3">Usage</th>
                        <th className="px-5 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody className="divide-line-soft divide-y">
                    {busy ? (
                        <tr>
                            <td colSpan={8} className="px-5 py-10 text-center">
                                <p className="text-ink-muted text-sm">
                                    Loading project totals…
                                </p>
                            </td>
                        </tr>
                    ) : projects.length === 0 ? (
                        <FinancialEmptyTableRow
                            colSpan={8}
                            title="No projects found"
                            description="Adjust the active filters or create an allocation first."
                        />
                    ) : (
                        projects.map((project) => (
                            <tr key={project.id} className="bg-white">
                                <td className="text-ink-strong px-5 py-3 font-medium">
                                    <span className="block">
                                        {project.fiscal_year} — {project.name}
                                    </span>
                                    <span className="text-ink-muted mt-1 block text-xs">
                                        {project.fund_type || 'No fund type'} ·{' '}
                                        {project.transaction_count} transactions
                                    </span>
                                </td>
                                <td className="px-5 py-3">
                                    {project.category}
                                </td>
                                <td className="tnum px-5 py-3">
                                    {formatCurrency(project.total_allocated)}
                                </td>
                                <td className="tnum px-5 py-3">
                                    {formatCurrency(project.disbursed_amount)}
                                </td>
                                <td className="tnum px-5 py-3">
                                    {formatCurrency(project.committed_amount)}
                                </td>
                                <td className="tnum px-5 py-3">
                                    {formatCurrency(project.available_balance)}
                                </td>
                                <td className="px-5 py-3">
                                    <ProgressBar
                                        value={project.percentage_used}
                                    />
                                </td>
                                <td className="px-5 py-3">
                                    <button
                                        type="button"
                                        onClick={() => onView(project)}
                                        className="text-brand-deep text-xs font-semibold underline"
                                    >
                                        View transactions
                                    </button>
                                </td>
                            </tr>
                        ))
                    )}
                </tbody>
            </table>
        </FinancialTableShell>
    );
}

function HistoryTable({
    entries,
    busy,
    compact = false,
}: {
    entries: DisbursementHistoryEntry[];
    busy: boolean;
    compact?: boolean;
}) {
    return (
        <FinancialTableShell>
            <table
                className={`text-ink-muted w-full text-left text-sm ${compact ? 'min-w-[720px]' : 'min-w-[900px]'}`}
            >
                <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                    <tr>
                        <th className="px-5 py-3">When</th>
                        <th className="px-5 py-3">Event</th>
                        <th className="px-5 py-3">Reference</th>
                        <th className="px-5 py-3">Actor</th>
                        <th className="px-5 py-3">Transition</th>
                    </tr>
                </thead>
                <tbody className="divide-line-soft divide-y">
                    {busy ? (
                        <tr>
                            <td colSpan={5} className="px-5 py-10 text-center">
                                <p className="text-ink-muted text-sm">
                                    Loading history…
                                </p>
                            </td>
                        </tr>
                    ) : entries.length === 0 ? (
                        <FinancialEmptyTableRow
                            colSpan={5}
                            title="No history found"
                            description="Disbursement workflow events will appear here."
                        />
                    ) : (
                        entries.map((entry) => (
                            <tr key={entry.id} className="bg-white">
                                <td className="px-5 py-3">
                                    {entry.created_at ?? '—'}
                                </td>
                                <td className="text-ink-strong px-5 py-3 font-medium">
                                    {entry.event_label}
                                </td>
                                <td className="px-5 py-3">
                                    {entry.entity_reference ?? '—'}
                                </td>
                                <td className="px-5 py-3">{entry.actor}</td>
                                <td className="px-5 py-3">
                                    {entry.previous_status ?? '—'} →{' '}
                                    {entry.new_status ?? '—'}
                                </td>
                            </tr>
                        ))
                    )}
                </tbody>
            </table>
        </FinancialTableShell>
    );
}

function AnalyticsTab({
    analytics,
    busy,
    period,
    onPeriodChange,
}: {
    analytics: DisbursementAnalytics | null;
    busy: boolean;
    period: string;
    onPeriodChange: (period: string) => void;
}) {
    const periodControl = (
        <div className="border-line-soft bg-surface flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3">
            <span className="text-ink-muted text-sm font-semibold">
                Reporting period
            </span>
            <select
                className={`${inputClass} w-auto min-w-[150px]`}
                value={period}
                onChange={(event) => onPeriodChange(event.target.value)}
                disabled={busy}
                aria-label="Analytics period"
            >
                {Object.entries(periodLabels).map(([value, label]) => (
                    <option key={value} value={value}>
                        {label}
                    </option>
                ))}
            </select>
        </div>
    );

    if (busy || analytics === null) {
        return (
            <div className="space-y-6">
                {periodControl}
                <FinancialEmptyState
                    title="Loading analytics"
                    description="Aggregating authoritative disbursement records."
                />
            </div>
        );
    }

    const maximumTrend =
        Math.max(...analytics.trend.map((item) => item.amount), 0) || 1;

    return (
        <div className="space-y-6">
            {periodControl}
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <FinancialMetric
                    label="Actual Disbursed"
                    value={formatCurrency(analytics.totals.actual_disbursed)}
                    hint="Released records without reversals."
                    icon={Banknote}
                />
                <FinancialMetric
                    label="Committed Funds"
                    value={formatCurrency(analytics.totals.committed_funds)}
                    hint="Approved records awaiting release."
                    icon={ClipboardCheck}
                />
                <FinancialMetric
                    label="Reversals"
                    value={formatCurrency(analytics.totals.reversal_amount)}
                    hint={`${analytics.totals.reversal_count} reversed released records.`}
                    icon={Ban}
                />
                <FinancialMetric
                    label="Transactions"
                    value={String(analytics.totals.transaction_count)}
                    hint="Saved records in the active filter scope."
                    icon={BarChart3}
                />
            </div>

            <AnalyticsTable
                title="Status breakdown"
                rows={analytics.by_status.map((item) => ({
                    key: item.status,
                    label: item.status,
                    amount: item.amount,
                    detail: `${item.transaction_count} records`,
                }))}
            />

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <AnalyticsTable
                    title="By allocation category"
                    rows={analytics.by_category.map((item) => ({
                        key: item.key,
                        label: item.label,
                        amount: item.amount,
                    }))}
                />
                <AnalyticsTable
                    title="By fiscal year"
                    rows={analytics.by_fiscal_year.map((item) => ({
                        key: item.key,
                        label: item.label,
                        amount: item.amount,
                    }))}
                />
            </div>

            <FinancialSection
                id="disbursement-trend"
                title="Disbursement trend"
                description={`${periodLabels[analytics.period] ?? analytics.period} buckets from ${formatDate(analytics.date_from)} to ${formatDate(analytics.date_to)}.`}
            >
                <FinancialTableShell>
                    <table className="text-ink-muted w-full min-w-[620px] text-left text-sm">
                        <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                            <tr>
                                <th className="px-5 py-3">Period</th>
                                <th className="px-5 py-3">Disbursed</th>
                                <th className="px-5 py-3">Share</th>
                                <th className="px-5 py-3">Transactions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-line-soft divide-y">
                            {analytics.trend.length === 0 ? (
                                <FinancialEmptyTableRow
                                    colSpan={4}
                                    title="No trend data"
                                    description="Adjust the date range or status filters."
                                />
                            ) : (
                                analytics.trend.map((item) => (
                                    <tr key={item.key} className="bg-white">
                                        <td className="text-ink-strong px-5 py-3 font-medium">
                                            {item.label}
                                        </td>
                                        <td className="tnum px-5 py-3">
                                            {formatCurrency(item.amount)}
                                        </td>
                                        <td className="px-5 py-3">
                                            <ProgressBar
                                                value={
                                                    (item.amount /
                                                        maximumTrend) *
                                                    100
                                                }
                                            />
                                        </td>
                                        <td className="px-5 py-3">
                                            {item.transaction_count}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </FinancialTableShell>
            </FinancialSection>

            <AnalyticsTable
                title="Top payees"
                rows={analytics.top_payees.map((item) => ({
                    key: item.key,
                    label: item.label,
                    amount: item.amount,
                }))}
            />

            <FinancialNotice title="Reconciliation basis">
                {analytics.boundary}
            </FinancialNotice>
        </div>
    );
}

function AnalyticsTable({
    title,
    rows,
}: {
    title: string;
    rows: Array<{
        key: string;
        label: string;
        amount: number;
        detail?: string;
    }>;
}) {
    const maximum = Math.max(...rows.map((row) => row.amount), 0) || 1;

    return (
        <FinancialSection
            id={`analytics-${title.toLowerCase().replace(/\s+/g, '-')}`}
            title={title}
        >
            <FinancialTableShell>
                <table className="text-ink-muted w-full min-w-[520px] text-left text-sm">
                    <thead className="bg-canvas text-ink-muted text-xs font-semibold tracking-wide uppercase">
                        <tr>
                            <th className="px-5 py-3">Group</th>
                            <th className="px-5 py-3">Amount</th>
                            <th className="px-5 py-3">Share</th>
                        </tr>
                    </thead>
                    <tbody className="divide-line-soft divide-y">
                        {rows.length === 0 ? (
                            <FinancialEmptyTableRow
                                colSpan={3}
                                title="No data"
                                description="No records matched the active filters."
                            />
                        ) : (
                            rows.map((row) => (
                                <tr key={row.key} className="bg-white">
                                    <td className="text-ink-strong px-5 py-3 font-medium">
                                        {row.label}
                                        {row.detail ? (
                                            <span className="text-ink-muted mt-1 block text-xs">
                                                {row.detail}
                                            </span>
                                        ) : null}
                                    </td>
                                    <td className="tnum px-5 py-3">
                                        {formatCurrency(row.amount)}
                                    </td>
                                    <td className="px-5 py-3">
                                        <ProgressBar
                                            value={(row.amount / maximum) * 100}
                                        />
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </FinancialTableShell>
        </FinancialSection>
    );
}

function ProgressBar({ value }: { value: number }) {
    const width = Math.max(
        0,
        Math.min(100, Number.isFinite(value) ? value : 0),
    );

    return (
        <div className="flex items-center gap-2">
            <div className="bg-canvas h-2 w-full overflow-hidden rounded-full">
                <div
                    className="bg-brand h-2 rounded-full"
                    style={{ width: `${width}%` }}
                />
            </div>
            <span className="text-ink-muted tnum text-xs">
                {Math.round(width)}%
            </span>
        </div>
    );
}

function DisbursementForm({
    form,
    allocations,
    supplierOptions,
    onSubmit,
    disableAllocation = false,
}: {
    form: ReturnType<typeof useForm<DisbursementFormData>>;
    allocations: DisbursementAllocationOption[];
    supplierOptions: Array<{ id: string; name: string; category: string | null }>;
    onSubmit: (event: FormEvent<HTMLFormElement>) => void;
    disableAllocation?: boolean;
}) {
    const isAssistance = form.data.is_financial_assistance;
    const visibleAllocations = isAssistance
        ? allocations.filter((allocation) => allocation.is_assistance)
        : allocations;
    const selectedAllocation = allocations.find(
        (allocation) => allocation.id === form.data.allocation_id,
    );

    useEffect(() => {
        if (!isAssistance || !form.data.allocation_id) return;
        const selected = allocations.find((allocation) => allocation.id === form.data.allocation_id);
        if (selected && !selected.is_assistance) {
            form.setData('allocation_id', '');
        }
    }, [isAssistance]);

    return (
        <form
            onSubmit={onSubmit}
            className="grid grid-cols-1 gap-4 sm:grid-cols-2"
        >
            <FinancialField
                label="Disbursement date"
                required
                error={form.errors.disbursement_date}
            >
                <input
                    type="date"
                    className={inputClass}
                    value={form.data.disbursement_date}
                    onChange={(event) =>
                        form.setData('disbursement_date', event.target.value)
                    }
                />
            </FinancialField>
            <FinancialField
                label="Allocation"
                required
                error={form.errors.allocation_id}
            >
                <select
                    className={inputClass}
                    value={form.data.allocation_id}
                    disabled={disableAllocation}
                    onChange={(event) =>
                        form.setData('allocation_id', event.target.value)
                    }
                >
                    <option value="">Select allocation</option>
                    {visibleAllocations.map((allocation) => (
                        <option key={allocation.id} value={allocation.id}>
                            {allocation.label} — available{' '}
                            {formatCurrency(allocation.available_balance)}
                        </option>
                    ))}
                </select>
                {isAssistance ? (
                    <p className="text-ink-muted mt-2 text-xs">
                        Only assistance-classified allocations are selectable for financial assistance.
                    </p>
                ) : null}
                {selectedAllocation ? (
                    <p className="text-ink-muted mt-2 text-xs">
                        Available balance:{' '}
                        {formatCurrency(selectedAllocation.available_balance)} ·
                        Remaining balance:{' '}
                        {formatCurrency(selectedAllocation.remaining_balance)}
                    </p>
                ) : null}
            </FinancialField>
            <FinancialField label="Payee" required error={form.errors.payee}>
                <input
                    className={inputClass}
                    value={form.data.payee}
                    onChange={(event) =>
                        form.setData('payee', event.target.value)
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
            <div className="sm:col-span-2">
                <FinancialField
                    label="Purpose"
                    required
                    error={form.errors.purpose}
                >
                    <textarea
                        className={inputClass}
                        rows={3}
                        value={form.data.purpose}
                        onChange={(event) =>
                            form.setData('purpose', event.target.value)
                        }
                    />
                </FinancialField>
            </div>
            <FinancialField
                label="DV / check number"
                error={form.errors.dv_number}
            >
                <input
                    className={inputClass}
                    value={form.data.dv_number}
                    onChange={(event) =>
                        form.setData('dv_number', event.target.value)
                    }
                />
            </FinancialField>
            <FinancialField
                label="Supporting reference"
                error={(form.errors as any).supporting_reference}
            >
                <input
                    className={inputClass}
                    value={form.data.supporting_reference}
                    onChange={(event) =>
                        form.setData('supporting_reference', event.target.value)
                    }
                />
            </FinancialField>
            <div className="sm:col-span-2 border-line-soft rounded-lg border p-3 space-y-3">
                <label className="flex items-center gap-2 text-sm font-semibold text-ink-strong">
                    <input
                        type="checkbox"
                        checked={form.data.is_financial_assistance}
                        onChange={(event) => form.setData('is_financial_assistance', event.target.checked)}
                    />
                    Financial assistance disbursement
                </label>
                {form.data.is_financial_assistance ? (
                    <div className="space-y-3">
                        <BeneficiarySearchField form={form} />
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <FinancialField label="Assistance type" required error={(form.errors as any).assistance_type}>
                                <input
                                    className={inputClass}
                                    value={form.data.assistance_type}
                                    onChange={(event) => form.setData('assistance_type', event.target.value)}
                                    placeholder="Medical, Burial, Educational..."
                                />
                            </FinancialField>
                            <FinancialField label="Beneficiary sector" error={(form.errors as any).beneficiary_sector}>
                                <input
                                    className={inputClass}
                                    value={form.data.beneficiary_sector}
                                    onChange={(event) => form.setData('beneficiary_sector', event.target.value)}
                                    placeholder="Auto-filled from resident; editable if needed"
                                />
                            </FinancialField>
                        </div>
                        <p className="text-xs text-ink-muted">Beneficiary is the resident receiving assistance. Payee/supplier below is the actual payment recipient when different.</p>
                    </div>
                ) : null}
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <FinancialField label="Payee type" error={(form.errors as any).payee_type}>
                        <select
                            className={inputClass}
                            value={form.data.payee_type}
                            onChange={(event) => form.setData('payee_type', event.target.value)}
                        >
                            <option value="">Select payee type</option>
                            <option value="Beneficiary">Beneficiary</option>
                            <option value="Supplier">Supplier</option>
                        </select>
                    </FinancialField>
                    <FinancialField label="Supplier / payment recipient" error={(form.errors as any).supplier_id}>
                        <select
                            className={inputClass}
                            value={form.data.supplier_id}
                            onChange={(event) => form.setData('supplier_id', event.target.value)}
                        >
                            <option value="">No supplier</option>
                            {supplierOptions.map((s) => (
                                <option key={s.id} value={s.id}>{s.name}{s.category ? ` (${s.category})` : ''}</option>
                            ))}
                        </select>
                    </FinancialField>
                </div>
            </div>
            <div className="flex items-end sm:col-span-2">
                <FinancialActionButton type="submit" disabled={form.processing}>
                    Save disbursement
                </FinancialActionButton>
            </div>
        </form>
    );
}
