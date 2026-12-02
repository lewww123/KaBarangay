import type { PaginatedData } from '@/types';

export type FinancialFundSourceRef = {
    id: string;
    code: string | null;
    label: string;
    is_standard?: boolean;
};

export type AllocationRecord = {
    id: string;
    fiscal_year: number;
    name: string;
    fund_type: string;
    category: string;
    source: string;
    amount_approved: number;
    amendments_total: number;
    reference_no: string | null;
    status: string;
    created_by: string;
    amount_used: number;
    remaining_balance: number;
    percentage_used: number;
    reserved_balance: number;
    available_for_disbursement: number;
    annual_budget_id: string | null;
    fund_source_id: string | null;
    fund_source_label: string | null;
    mandatory_fund_code: string | null;
    is_assistance: boolean;
    attributed_amount: number;
};

export type FundingSourceSummary = {
    id: string;
    code: string | null;
    label: string;
    is_standard: boolean;
    original_amount: number;
    amendments_amount: number;
    adjusted_amount: number;
    allocated_amount: number;
    available_amount: number;
};

export type MandatoryFundSummary = {
    code: string;
    label: string;
    required_percentage: number;
    calculation_basis: string;
    required_budget: number;
    actual_allocated_budget: number;
    allocation_shortfall: number;
    amount_used: number;
    remaining_allocated_budget: number;
    compliance_status: string;
    official_reference: string | null;
    legal_basis: string | null;
    attribution_allowed: boolean;
    restrictions: string[] | Record<string, unknown> | null;
    is_verified: boolean;
};

export type AllocationSummary = {
    fiscal_year: number | null;
    total_approved: number;
    total_amendments: number;
    adjusted_budget: number;
    record_count: number;
    sources: Array<{ source: string; total: number }>;
    has_annual_budget: boolean;
    annual_budget_id: string | null;
    original_budget: number;
    annual_amendments: number;
    allocated_total: number;
    reserved_total: number;
    used_total: number;
    available_total: number;
    allocation_percentage: number;
    reconciliation_required: boolean;
    funding_sources: FundingSourceSummary[];
    mandatory_funds: MandatoryFundSummary[];
    fiscal_years: number[];
};

export type MandatoryFund = {
    label: string;
    total: number;
};

export type MandatoryFundRuleRecord = {
    id: string;
    code: string;
    label: string;
    percentage: number;
    basis: string;
    legal_basis: string | null;
    official_reference_url: string | null;
    attribution_allowed: boolean;
    restrictions: string[] | Record<string, unknown> | null;
    effective_from_year: number | null;
    effective_to_year: number | null;
    is_active: boolean;
};

export type AnnualBudgetFundingSourceRecord = {
    id: string;
    annual_budget_id: string;
    fund_source_id: string;
    original_amount: number;
    fund_source?: FinancialFundSourceRef | null;
};

export type AnnualBudgetAmendmentRecord = {
    id: string;
    annual_budget_id: string;
    fund_source_id: string;
    amount: number;
    reference_no: string | null;
    reason: string | null;
    status: string;
    effective_date: string | null;
    approved_by: { id: number; name: string } | string | null;
    created_by: { id: number; name: string } | string | null;
    created_at: string | null;
    annual_budget?: { id: string; fiscal_year: number } | null;
    fund_source?: FinancialFundSourceRef | null;
};

export type AnnualBudgetRecord = {
    id: string;
    fiscal_year: number;
    original_total: number;
    status: string;
    approved_at: string | null;
    approved_by: { id: number; name: string } | string | null;
    created_by: { id: number; name: string } | string | null;
    funding_sources?: AnnualBudgetFundingSourceRecord[];
    amendments?: AnnualBudgetAmendmentRecord[];
};

export type AllocationAmendmentRecord = {
    id: string;
    allocation_id: string;
    allocation_name: string | null;
    fiscal_year: number | null;
    fund_source_id: string | null;
    fund_source_label: string | null;
    amount: number;
    reference_no: string | null;
    reason: string | null;
    status: string | null;
    effective_date: string | null;
    requires_reconciliation: boolean;
    created_by: string | null;
    approved_by: string | null;
    created_at: string | null;
};

export type AllocationDetails = {
    allocation: AllocationRecord;
    balance: {
        approved: number;
        amendments: number;
        available: number;
        used: number;
        reserved: number;
        remaining: number;
        available_for_disbursement: number;
    };
    amendments: Array<{
        id: string;
        amendment_date: string | null;
        amount: number;
        reference_no: string | null;
        reason: string | null;
        status: string | null;
        effective_date: string | null;
        requires_reconciliation: boolean;
        fund_source_id: string | null;
        fund_source_label: string | null;
        created_by: string;
        approved_by: string | null;
    }>;
    disbursements: Array<{
        id: string;
        disbursement_date: string | null;
        payee: string;
        amount: number;
        status: string;
    }>;
};

export type CollectionRecord = {
    id: string;
    collection_date: string | null;
    collection_type: string;
    certificate_id: number | null;
    certificate_type: string;
    certificate_code: string | null;
    amount: number;
    or_number: string | null;
    payee_name: string;
    certificate_request_id: number | null;
    certificate_reference: string | null;
    certificate_request_status: string | null;
    certificate_ready_for_claim: boolean;
    certificate_released: boolean;
    is_waived: boolean;
    waive_reason: string | null;
    status: string;
    encoded_by: string;
    verified_by: string | null;
    verified_at: string | null;
    void_reason: string | null;
    source_module: 'certificate' | 'manual';
};

export type PendingCertificate = {
    id: number;
    reference: string;
    payee_name: string;
    certificate_id: number | null;
    certificate_name: string;
    amount: number;
    status: string;
};

export type CertificateReconciliationItem = {
    id: number;
    reference: string;
    payee_name: string;
    certificate_name: string;
    amount: number;
    issuance_reference: string | null;
    issuance_control_no: string | null;
    issued_at: string | null;
    reason: string;
};

export type CertificateRevenueType = {
    key: string;
    label: string;
    certificate_id: number | null;
    collection_type: string;
    paid_amount: number;
    paid_count: number;
    free_waived_count: number;
    pending_count: number;
    voided_count: number;
    released_count: number;
    reversal_amount: number;
    reversal_note: string;
};

export type IncomeSourceSummary = {
    key: string;
    label: string;
    amount: number;
    transaction_count: number;
    percentage: number;
};

export type IncomeSourceData = {
    sources: IncomeSourceSummary[];
    total_amount: number;
    total_count: number;
    basis: string;
};

export type CertificateCollectionData = {
    revenue: number;
    paid_count: number;
    free_waived_count: number;
    pending_payments: PendingCertificate[];
    reconciliation_needed?: CertificateReconciliationItem[];
    types: CertificateRevenueType[];
};

export type DisbursementRecord = {
    id: string;
    disbursement_date: string | null;
    allocation_id: string;
    allocation_name: string;
    allocation_category: string;
    fiscal_year: number;
    payee: string;
    purpose: string;
    amount: number;
    dv_number: string | null;
    supporting_reference: string | null;
    status: string;
    prepared_by: string;
    approved_by: string | null;
    released_by: string | null;
    void_reason: string | null;
    reversed_at: string | null;
    reversed_by: string | null;
    reversal_reason: string | null;
    is_financial_assistance: boolean;
    beneficiary_resident_id: number | null;
    beneficiary_name: string | null;
    beneficiary_sector: string | null;
    assistance_type: string | null;
    supplier_id: string | null;
    supplier_name: string | null;
    payee_type: string | null;
};

export type DisbursementBalance = {
    approved: number;
    amendments: number;
    available: number;
    used: number;
    reserved: number;
    remaining: number;
    available_for_disbursement: number;
    effective_allocation: number;
    actual_disbursed: number;
    outstanding_commitments: number;
    remaining_balance: number;
    available_balance: number;
};

export type DisbursementSummary = {
    total_allocated: number;
    effective_allocation: number;
    total_disbursed: number;
    released_amount: number;
    committed_funds: number;
    remaining_balance: number;
    available_balance: number;
    draft_count: number;
    approved_count: number;
    released_count: number;
    voided_count: number;
};

export type DisbursementProject = {
    id: string;
    name: string;
    fiscal_year: number;
    category: string;
    fund_type: string;
    total_allocated: number;
    disbursed_amount: number;
    committed_amount: number;
    remaining_balance: number;
    available_balance: number;
    percentage_used: number;
    transaction_count: number;
    latest_date: string | null;
};

export type DisbursementHistoryEntry = {
    id: number;
    event: string;
    event_label: string;
    entity_type: string | null;
    entity_uuid: string | null;
    entity_reference: string | null;
    actor: string;
    created_at: string | null;
    previous_status: string | null;
    new_status: string | null;
    reason_code: string | null;
};

export type DisbursementAnalytics = {
    period: string;
    granularity: string;
    date_from: string;
    date_to: string;
    boundary: string;
    totals: {
        actual_disbursed: number;
        committed_funds: number;
        reversal_amount: number;
        reversal_count: number;
        transaction_count: number;
    };
    by_status: Array<{
        status: string;
        amount: number;
        transaction_count: number;
    }>;
    by_category: Array<{ key: string; label: string; amount: number }>;
    by_fiscal_year: Array<{ key: string; label: string; amount: number }>;
    top_payees: Array<{ key: string; label: string; amount: number }>;
    trend: Array<{
        key: string;
        label: string;
        amount: number;
        transaction_count: number;
    }>;
};

export type DisbursementDetails = {
    disbursement: DisbursementRecord;
    balance: DisbursementBalance;
    history: DisbursementHistoryEntry[];
    attachments: Array<{
        id: string;
        title: string;
        uploaded_by: string;
        uploaded_at: string | null;
        url: string;
        download_url: string;
    }>;
};

export type DisbursementProjectDetails = {
    project: {
        id: string;
        name: string;
        fiscal_year: number;
        category: string;
        fund_type: string;
    };
    balance: DisbursementBalance;
    transactions: PaginatedData<DisbursementRecord>;
};

export type ReportAllocation = {
    id: string;
    fiscal_year: number;
    name: string;
    category: string;
    source: string;
    status: string;
    amount_approved: number;
    amendments: number;
    amount_used: number;
    amount_released: number;
    remaining_balance: number;
    percentage_used: number;
};

export type FinancialAuditEntry = {
    id: number;
    event: string;
    entity_type: string | null;
    actor: string;
    created_at: string | null;
    context: Record<string, unknown>;
};

export type BlockedSections = {
    project_status: string;
    bfdp_checklist: string;
    publication: string;
    documents: string;
    attachments: string;
};

export type FinancialFlash = {
    success?: string;
    error?: string;
};

export type AllocationPageProps = {
    allocations: PaginatedData<AllocationRecord>;
    summary: AllocationSummary;
    filterOptions: {
        categories: string[];
        fund_types: string[];
        sources: string[];
        statuses: string[];
        fund_sources: FinancialFundSourceRef[];
        mandatory_fund_rules: Array<{ code: string; label: string }>;
    };
    filters: {
        search: string;
        fiscal_year: number | '';
        category: string;
        fund_type: string;
        source: string;
        fund_source_id: string;
        status: string;
        sort: string;
        tab: string;
    };
    tabs: string[];
    tab: string;
    annualBudgets: AnnualBudgetRecord[];
    annualAmendments: AnnualBudgetAmendmentRecord[];
    allocationAmendments: AllocationAmendmentRecord[];
    mandatoryFundRules: MandatoryFundRuleRecord[];
    categories: string[];
    fundSources: string[];
    flash?: FinancialFlash;
};

export type CollectionAnalytics = {
    period: string;
    date: string;
    date_from: string;
    date_to: string;
    granularity: string;
    timezone: string;
    boundary: string;
    empty: boolean;
    totals: {
        amount: number;
        paid_count: number;
        recorded_count: number;
        waived_count: number;
        pending_count: number;
        voided_count: number;
    };
    by_certificate_type: Array<{
        key: string;
        label: string;
        amount: number;
        count: number;
    }>;
    certificate_types: CertificateRevenueType[];
    by_income_source: IncomeSourceData;
    collection_mode: {
        manual: { amount: number; transaction_count: number };
        automatic: { amount: number; transaction_count: number };
    };
    trend: Array<{
        key: string;
        label: string;
        amount: number;
        count: number;
    }>;
    comparison: {
        amount: number;
        paid_count: number;
        change_amount: number;
        change_percentage: number | null;
        date_from: string;
        date_to: string;
    } | null;
};

export type CollectionPageProps = {
    collections: PaginatedData<CollectionRecord> | null;
    summary: {
        total_collections: number;
        certificate_revenue: number;
        other_collections: number;
        pending_verification: number;
        verified_amount: number;
        pending_count: number;
        voided_count: number;
        waived_count: number;
    };
    analytics: CollectionAnalytics | null;
    certificateData: CertificateCollectionData | null;
    incomeSourceData: IncomeSourceData | null;
    filterOptions: {
        collection_types: string[];
        statuses: string[];
        certificates: Array<{ value: string; label: string }>;
        certificate_types: Array<{ value: string; label: string }>;
        income_sources: Array<{ value: string; label: string }>;
        fiscal_years: number[];
    };
    filters: {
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
    tabs: string[];
    tab: string;
    flash?: FinancialFlash;
};

export type CertificateTypeDetails = {
    type: CertificateRevenueType;
    transactions: {
        data: CollectionRecord[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
};

export type IncomeSourceDetails = {
    source: IncomeSourceSummary;
    transactions: {
        data: CollectionRecord[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
};

export type CollectionDetails = {
    collection: CollectionRecord;
    certificate: {
        id: number;
        reference: string;
        certificate_name: string;
        certificate_code: string | null;
        payee_name: string;
        assessed_fee: number;
        amount_paid: number | null;
        is_waived: boolean;
        status: string;
        payment_confirmed_at: string | null;
        released_at: string | null;
        status_history: Array<{
            new_status: string;
            action: string;
            changed_at: string | null;
            remarks: string | null;
        }>;
    } | null;
};

export type AssistanceSummary = {
    approved_assistance_allocation: number;
    released_assistance: number;
    approved_commitments: number;
    available_balance: number;
    beneficiaries_served: number;
};

export type SupplierRecord = {
    id: string;
    name: string;
    category: string | null;
    contact_person: string | null;
    contact_number: string | null;
    address: string | null;
    email: string | null;
    tin_registration: string | null;
    status: string;
    notes: string | null;
    linked_transactions_count: number;
    actual_payments: number;
};

export type SupplierSummary = {
    total: number;
    active: number;
};

export type DisbursementPageProps = {
    disbursements: PaginatedData<DisbursementRecord> | null;
    summary: DisbursementSummary;
    projects: PaginatedData<DisbursementProject> | null;
    history: PaginatedData<DisbursementHistoryEntry> | null;
    analytics: DisbursementAnalytics | null;
    allocationOptions: Array<{
        id: string;
        label: string;
        fiscal_year: number;
        category: string;
        status: string;
        is_assistance?: boolean;
        effective_allocation: number;
        actual_disbursed: number;
        outstanding_commitments: number;
        remaining_balance: number;
        available_balance: number;
        eligible: boolean;
    }>;
    assistanceDisbursements: PaginatedData<DisbursementRecord> | null;
    assistanceSummary: AssistanceSummary | null;
    supplierOptions: Array<{ id: string; name: string; category: string | null }>;
    suppliers: PaginatedData<SupplierRecord> | null;
    supplierSummary: SupplierSummary | null;
    filters: {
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
        assistance_type?: string;
        sector?: string;
        supplier_id?: string;
        supplier_status?: string;
    };
    statuses: string[];
    tabs: string[];
    flash?: FinancialFlash;
};

export type StatusAndReportsSummaryCards = {
    annual_budget: number | null;
    total_collections: number;
    total_disbursed: number;
    unallocated_budget: number | null;
    has_annual_budget: boolean;
    original_budget?: number | null;
    annual_amendments?: number;
    reconciliation_required?: boolean;
};

export type StatusAndReportsPageProps = {
    summary: {
        total_collections: number;
        total_disbursements: number;
        total_approved: number;
        total_amendments: number;
        adjusted_budget: number;
        used_budget: number;
        percentage_used: number;
        available_balance: number;
        reserved_budget: number;
        available_for_disbursement: number;
        reconciliation_required: boolean;
        has_annual_budget: boolean;
        annual_budget?: number | null;
        original_budget?: number | null;
        annual_amendments?: number;
        unallocated_budget?: number | null;
    };
    summaryCards?: StatusAndReportsSummaryCards;
    tab?: string;
    tabs?: string[];
    tabLabels?: Record<string, string>;
    fiscalYears?: number[];
    budgetUtilization?: {
        effective_annual_budget: number;
        total_allocated: number;
        actual_disbursed: number;
        outstanding_commitments: number;
        remaining_allocated_balance: number;
        available_project_balance: number;
        unallocated_annual_budget: number;
        budget_utilization_percentage: number;
        has_annual_budget: boolean;
        reconciliation_required: boolean;
    } | null;
    incomeBreakdown?: Array<{
        source: string;
        amount: number;
        transaction_count: number;
    }> | null;
    allocations: PaginatedData<ReportAllocation> | null;
    mandatoryFunds?: MandatoryFundSummary[] | null;
    reportDefinitions?: Array<{
        key: string;
        title: string;
        description: string;
        export_type: string;
        available: boolean;
    }> | null;
    reportPreviews?: Record<string, any> | null;
    auditHistory: PaginatedData<FinancialAuditEntry> | null;
    publicationPeriods: Array<{
        id: string;
        year: number;
        month: number;
        label: string;
        is_published: boolean;
        published_at: string | null;
        published_by: string;
    }> | null;
    attachments: PaginatedData<{
        id: string;
        title: string;
        record_type: string;
        record_id?: string | null;
        uploaded_by: string;
        uploaded_at: string | null;
        url: string;
        download_url: string;
    }> | Array<{
        id: string;
        title: string;
        record_type: string;
        record_id?: string | null;
        uploaded_by: string;
        uploaded_at: string | null;
        url: string;
        download_url: string;
    }> | null;
    selectorOptions?: {
        disclosure_periods: Array<{ id: string; label: string }>;
        allocations: Array<{ id: string; label: string }>;
        collections: Array<{ id: string; label: string }>;
        disbursements: Array<{ id: string; label: string }>;
    } | null;
    filterOptions: {
        allocations: Array<{ id: string; label: string }>;
        periods: Array<{ year: number; month: number; label: string }>;
        statuses: string[];
        fiscal_years?: number[];
    };
    blockedSections: BlockedSections;
    filters: {
        tab?: string;
        search: string;
        year: number | '';
        fiscal_year: number | '';
        month: number | '';
        quarter: number | '';
        period?: string;
        date_from?: string;
        date_to?: string;
        status: string;
        allocation_id: string;
        sort: string;
    };
    flash?: FinancialFlash;
};

export type ResidentFinancialDisclosurePageProps = {
    period: {
        year: number;
        month: number;
        label: string;
        published_at: string | null;
    };
    periods: Array<{ year: number; month: number; label: string }>;
    summary: {
        collections: number;
        disbursements: number;
        available_balance: number;
    };
    collections: Array<{
        id: string;
        collection_date: string | null;
        collection_type: string;
        amount: number;
    }>;
    disbursements: Array<{
        id: string;
        disbursement_date: string | null;
        allocation_name: string;
        purpose: string;
        amount: number;
    }>;
    allocations: Array<{
        id: string;
        name: string;
        category: string;
        source: string;
        amount_approved: number;
        amount_used: number;
        remaining_balance: number;
    }>;
    attachments: Array<{
        id: string;
        title: string;
        uploaded_at: string | null;
        url: string;
    }>;
};

export function formatCurrency(value: number): string {
    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        minimumFractionDigits: 2,
    }).format(Number.isFinite(value) ? value : 0);
}

export function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? value
        : date.toLocaleDateString('en-PH');
}
