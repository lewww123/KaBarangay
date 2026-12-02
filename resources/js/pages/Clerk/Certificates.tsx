import SicsicanCertificatePreview from '@/components/certificates/SicsicanCertificatePreview';
import { resolveCertificateOfficials } from '@/lib/certificateOfficials';
import ResidentAutocomplete from '@/components/certificates/ResidentAutocomplete';
import { Head, router, useForm } from '@inertiajs/react';
import { StatusHistoryTimeline } from '@/components/StatusHistoryTimeline';
import { FilterButton, FilterChips, FilterPopup, type FilterChip } from '@/components/FilterPopup';
import ClerkLayout from '@/layouts/ClerkLayout';
import PortalPageSkeleton from '@/components/PortalPageSkeleton';
import withDeferredPage from '@/components/withDeferredPage';
import BrandedCertificatePreview, {
    CaptainSignature,
    hasConfirmedCertificatePayment,
    type CertificateBranding,
    type CertificateOfficial,
    type CertificatePayment,
} from '@/components/certificates/BrandedCertificatePreview';
import {
    captureCertificateOutput,
    printCertificateImage,
    printCertificateDocument,
    printCertificatePdf,
} from '@/lib/certificateDocument';
import { useEffect, useRef, useState } from 'react';
import axios from 'axios';

interface User {
    id: number;
    name: string;
    email: string;
    role: string;
    staff_id: string;
    department: string;
}

interface CertificateTypeOption {
    value: string;
    available: boolean;
}

interface SignatoryOption {
    name: string;
    title: string;
}

const signatoryOptionValue = (name: string, title: string) =>
    JSON.stringify([name, title]);

interface RequestRow {
    id: number;
    reference: string;
    certificate: string;
    resident: {
        name: string;
        resident_number: string | null;
    };
    status: string;
    feeAssessmentState?: string | null;
    fee_assessment_state?: string | null;
    payment?: CertificatePayment | null;
    canAssessFee?: boolean;
    canRequestPayment?: boolean;
    canConfirmPayment?: boolean;
    canIssue?: boolean;
    submitted_at: string;
}

interface RequestDetailRow {
    label: string;
    value: string;
}

interface RequestDetailField {
    key: string;
    label: string;
    type: 'text' | 'number';
    kind: 'text' | 'integer' | 'numeric';
    required: boolean;
    min?: number;
    max?: number;
    default?: string;
}

interface CollectionDetails {
    id: string;
    or_number: string | null;
    amount: string;
    is_waived: boolean;
    waive_reason: string | null;
    status: string;
    verified_at: string | null;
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
    resident_message?: string | null;
}

interface RecordVerificationRow {
    record_source?: string | null;
    official_reference_number?: string | null;
    resident_role?: string | null;
    record_date?: string | null;
    case_disposition?: string | null;
    verification_status?: string | null;
}

interface RequestDetails {
    id: number;
    reference: string;
    certificate: string;
    certificate_type: string | null;
    resident: {
        id?: number;
        name: string;
        resident_number: string | null;
        purok?: string;
    };
    purpose: string;
    fee: string;
    feeAssessmentState?: string | null;
    feeAssessedAt?: string | null;
    feeExemptionBasis?: string | null;
    fee_assessment_state?: string | null;
    fee_assessed_at?: string | null;
    fee_exemption_basis?: string | null;
    payment?: CertificatePayment | null;
    fee_assessment_allowed: boolean;
    canAssessFee?: boolean;
    canRequestPayment?: boolean;
    canConfirmPayment?: boolean;
    canIssue?: boolean;
    assessment_version: number;
    updated_at: string;
    business_name: string | null;
    business_address: string | null;
    notes: string | null;
    original_notes: string | null;
    details: RequestDetailRow[];
    original_details: RequestDetailRow[];
    details_fields: RequestDetailField[];
    detail_values: Record<string, string>;
    status: string;
    admin_note: string | null;
    template_available: boolean;
    allowed_statuses: string[];
    submitted_at: string;
    reviewed_at: string | null;
    issuance?: {
        id: number;
        reference: string;
        issued_at: string;
    } | null;
    collection?: CollectionDetails | null;
    payment_confirmed_at?: string | null;
    status_history?: StatusHistoryItem[];
    record_verification?: {
        rows: RecordVerificationRow[];
        status: string;
        enforcement_enabled: boolean;
        has_adverse?: boolean;
        has_pending?: boolean;
    } | null;
    no_derogatory?: {
        enabled: boolean;
        auto_record_check: string;
        lupon_record_check: boolean;
        physical_blotter_check: boolean;
        clerk_notes: string;
        clearance_status: 'pending' | 'cleared' | 'not_cleared' | 'on_hold' | string;
        checked_at?: string | null;
        checked_by?: number | null;
        has_adverse?: boolean;
        has_pending?: boolean;
        revalidation_required?: boolean;
    } | null;
}

interface WorkflowFlags {
    feeAssessmentState?: string | null;
    feeAssessedAt?: string | null;
    feeExemptionBasis?: string | null;
    fee_assessment_allowed?: boolean;
    canAssessFee?: boolean;
    canRequestPayment?: boolean;
    canConfirmPayment?: boolean;
    canIssue?: boolean;
}

const withWorkflowFlags = (
    current: RequestDetails,
    flags: WorkflowFlags,
): RequestDetails => ({
    ...current,
    feeAssessmentState: flags.feeAssessmentState ?? current.feeAssessmentState,
    feeAssessedAt: flags.feeAssessedAt ?? current.feeAssessedAt,
    feeExemptionBasis:
        flags.feeExemptionBasis ?? current.feeExemptionBasis,
    fee_assessment_allowed:
        flags.fee_assessment_allowed ?? current.fee_assessment_allowed,
    canAssessFee: flags.canAssessFee ?? current.canAssessFee,
    canRequestPayment: flags.canRequestPayment ?? current.canRequestPayment,
    canConfirmPayment: flags.canConfirmPayment ?? current.canConfirmPayment,
    canIssue: flags.canIssue ?? current.canIssue,
});

const workflowFlagsFrom = (source: any): WorkflowFlags => ({
    feeAssessmentState: source?.fee_assessment_state ?? source?.feeAssessmentState ?? null,
    feeAssessedAt: source?.fee_assessed_at ?? source?.feeAssessedAt ?? null,
    feeExemptionBasis: source?.fee_exemption_basis ?? source?.feeExemptionBasis ?? null,
    fee_assessment_allowed: source?.fee_assessment_allowed,
    canAssessFee: source?.canAssessFee ?? source?.can_assess_fee,
    canRequestPayment: source?.canRequestPayment ?? source?.can_request_payment,
    canConfirmPayment: source?.canConfirmPayment ?? source?.can_confirm_payment,
    canIssue: source?.canIssue ?? source?.can_issue,
});

const toIso = (value?: string | null): string | undefined => {
    if (!value) return undefined;
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? undefined : date.toISOString();
};

function requestErrorMessage(error: unknown, fallback: string): string {
    if (axios.isAxiosError(error)) {
        const data = error.response?.data as Record<string, unknown> | undefined;
        const errors = data?.errors;

        if (errors && typeof errors === 'object') {
            const flat = Object.values(errors as Record<string, unknown>)
                .flatMap((v) => (Array.isArray(v) ? v : [v]))
                .filter((v): v is string => typeof v === 'string' && v.trim() !== '');
            if (flat.length > 0) {
                return flat.join(' ');
            }
        }

        const message = data?.message;
        if (typeof message === 'string' && message.trim() !== '') {
            return message;
        }

        const status = error.response?.status;
        if (typeof status === 'number') {
            return `${fallback} (HTTP ${status})`;
        }
    }

    if (error instanceof Error && error.message.trim() !== '') {
        return error.message;
    }

    return fallback;
}

interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
}

interface CertificateOption {
    id: number;
    name: string;
}

interface IssuanceRow {
    id: number;
    reference: string;
    certificate_type: string;
    resident: {
        name: string;
        resident_number: string | null;
    };
    purok: string | null;
    issued_at: string;
    issued_by: string;
}

interface IssuanceDetails {
    id: number;
    reference: string;
    control_no: string | null;
    certificate_type: string;
    status: string;
    fee: string;
    purok: string | null;
    issued_at: string;
    issued_by: string;
    resident: {
        name: string;
        resident_number: string | null;
    };
    linked_request: {
        id: number;
        reference: string;
        purpose: string;
        business_name: string | null;
        business_address: string | null;
        submitted_at: string;
    } | null;
    purpose: string;
    business_name: string | null;
    business_address: string | null;
    notes: string | null;
    details: RequestDetailRow[];
    template_available: boolean;
}

type AllRecordType = 'request' | 'issuance';

interface AllRecordRow {
    record_type: AllRecordType;
    id: number;
    reference: string;
    certificate: string;
    resident: {
        name: string;
        resident_number: string | null;
    };
    purok: string | null;
    status: string | null;
    occurred_at: string;
}

interface RequestFilters {
    search: string;
    status: string;
    certificate_id: string;
    date_from: string;
    date_to: string;
    per_page: number;
}

interface IssuanceFilters {
    search: string;
    type: string;
    date_from: string;
    date_to: string;
    per_page: number;
}

interface AllRecordFilters {
    search: string;
    type: string;
    date_from: string;
    date_to: string;
    per_page: number;
}

const EMPTY_REQUESTS: Paginated<RequestRow> = {
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 10,
    total: 0,
    from: null,
    to: null,
    prev_page_url: null,
    next_page_url: null,
};

const EMPTY_FILTERS: RequestFilters = {
    search: '',
    status: '',
    certificate_id: '',
    date_from: '',
    date_to: '',
    per_page: 10,
};

const EMPTY_ISSUANCES: Paginated<IssuanceRow> = {
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 10,
    total: 0,
    from: null,
    to: null,
    prev_page_url: null,
    next_page_url: null,
};

const EMPTY_ISSUED_FILTERS: IssuanceFilters = {
    search: '',
    type: '',
    date_from: '',
    date_to: '',
    per_page: 10,
};

const EMPTY_ALL_RECORDS: Paginated<AllRecordRow> = {
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 10,
    total: 0,
    from: null,
    to: null,
    prev_page_url: null,
    next_page_url: null,
};

const EMPTY_ALL_FILTERS: AllRecordFilters = {
    search: '',
    type: '',
    date_from: '',
    date_to: '',
    per_page: 10,
};

const STATUS_OPTIONS = [
    'Pending',
    'Processing',
    'For Payment',
    'Ready for Claim',
    'Released',
    'Rejected',
    'Cancelled',
] as const;

const STATUS_STYLES: Record<string, string> = {
    Pending: 'bg-amber-100 text-amber-800',
    'For Payment': 'bg-blue-100 text-blue-800',
    Processing: 'bg-indigo-100 text-indigo-800',
    'Ready for Claim': 'bg-brand-soft text-brand-deep',
    Released: 'bg-brand-soft text-brand-deep',
    Rejected: 'bg-red-100 text-red-800',
    Cancelled: 'bg-secondary text-ink-muted',
};

const STATUS_LABELS: Record<string, string> = {
    Pending: 'Pending',
    'For Payment': 'For Payment',
    Processing: 'Processing',
    'Ready for Claim': 'Ready for Claim',
    Released: 'Released',
    Rejected: 'Rejected',
    Cancelled: 'Cancelled',
};

const statusLabel = (status: string): string => STATUS_LABELS[status] ?? status;

const formatCertificatePaymentDate = (date?: string | null): string =>
    date && date.trim() !== ''
        ? date.split('-').reverse().join('-')
        : '____________';

const formatClerkFee = (
    fee: string | number | null | undefined,
    assessmentState?: string | null,
): string => {
    if (assessmentState === 'free') return 'Free of Charge';

    if (
        assessmentState === 'paid' &&
        fee !== null &&
        fee !== undefined &&
        String(fee).trim() !== ''
    ) {
        return `₱${Number(fee).toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        })}`;
    }

    return 'To be assessed';
};

type CertificateTab = 'requests' | 'issued' | 'all';

const DELAYED_PSA_TYPE = 'Delayed PSA Registration';

// The Delayed PSA Registration template states its own purpose and carries
// its own Punong Barangay / Officer on Duty signature blocks, so the generic
// purpose and signatory inputs are not shown for this certificate type.
const DELAYED_PSA_PURPOSE = 'DELAYED REGISTRATION OF BIRTH';

// The Marriage Cohabitation template states its own purpose and carries its
// own Punong Barangay / Officer on Duty signature blocks as well, so the
// generic purpose and signatory inputs are not shown for it either.
const MARRIAGE_TYPE = 'Marriage Cohabitation';

const MARRIAGE_PURPOSE = 'Marriage Purposes';

const MARRIAGE_PARTNER_AGE_MIN = 1;
const MARRIAGE_PARTNER_AGE_MAX = 120;
const MARRIAGE_YEARS_MIN = 0;
const MARRIAGE_YEARS_MAX = 120;

// The Residency certificate template states its own purpose
// ("PROOF OF RESIDENCY."), carries its own Punong Barangay / Officer on Duty
// signature blocks, and prints no control number, so the generic purpose,
// signatory, and control number inputs are not shown for it.
const RESIDENCY_TYPE = 'Residency';

const RESIDENCY_PURPOSE = 'PROOF OF RESIDENCY.';

const RESIDENCY_YEARS_MIN = 0;
const RESIDENCY_YEARS_MAX = 120;

const DELAYED_PSA_DEFAULTS = {
    nationality: 'FILIPINO',
    birth_place: 'PUERTO PRINCESA CITY',
};

const ignoreLivePreviewReady = () => undefined;

const SEX_OPTIONS = ['MALE', 'FEMALE'];

const MONTH_NAMES = [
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
];

function ordinalSuffix(day: number): string {
    const remainder = day % 100;

    if (remainder >= 11 && remainder <= 13) {
        return 'th';
    }

    switch (day % 10) {
        case 1:
            return 'st';
        case 2:
            return 'nd';
        case 3:
            return 'rd';
        default:
            return 'th';
    }
}

// Mirrors the server-side "Nth day of Month YYYY" long form that the
// certificate uses for both the date of birth and its own issue date.
function _formatLongDate(value: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value.trim());

    if (!match) {
        return '';
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);

    if (month < 1 || month > 12 || day < 1 || day > 31) {
        return '';
    }

    const monthName = MONTH_NAMES[month - 1];

    if (!monthName) {
        return '';
    }

    return `${day}${ordinalSuffix(day)} day of ${monthName} ${year}`;
}

function formatIssueDate(): string {
    const today = new Date();
    const day = today.getDate();

    return `${day}${ordinalSuffix(day)} day of ${MONTH_NAMES[today.getMonth()]} ${today.getFullYear()}`;
}

function normalizeSexValue(value: string | null | undefined): string {
    const normalized = (value ?? '').trim().toUpperCase();

    return SEX_OPTIONS.includes(normalized) ? normalized : '';
}

/*
|--------------------------------------------------------------------------
| Marriage partner inputs
|--------------------------------------------------------------------------
|
| The partner details are whole numbers inside a fixed range. A fractional,
| negative, or malformed value is rejected here for immediate feedback; the
| server validates the same values and stays authoritative.
|
*/

function parseWholeNumber(value: string): number | null {
    const trimmed = value.trim();

    if (!/^\d+$/.test(trimmed)) {
        return null;
    }

    const parsed = Number(trimmed);

    return Number.isSafeInteger(parsed) ? parsed : null;
}

function calculateAge(birthdate: string): number | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(birthdate.trim());

    if (!match) {
        return null;
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);

    if (month < 1 || month > 12 || day < 1 || day > 31) {
        return null;
    }

    const today = new Date();
    let age = today.getFullYear() - year;
    const monthDifference = today.getMonth() + 1 - month;

    if (
        monthDifference < 0 ||
        (monthDifference === 0 && today.getDate() < day)
    ) {
        age -= 1;
    }

    return age >= 0 ? age : null;
}

function QrScanInput({
    onScanned,
    onEmpty,
    loading,
    focusSignal,
}: {
    onScanned: (code: string) => void;
    onEmpty: () => void;
    loading: boolean;
    focusSignal: number;
}) {
    const [code, setCode] = useState('');
    const inputRef = useRef<HTMLInputElement | null>(null);

    /*
    |--------------------------------------------------------------------------
    | Scanner focus
    |--------------------------------------------------------------------------
    |
    | A handheld 2D scanner types into whatever has focus, so the scan field
    | has to hold the focus again after every scan attempt. The signal is a
    | counter that only the QR workflow advances, so repeated identical
    | results still restore the focus and ordinary renders never steal it.
    | preventScroll keeps the page from jumping to the field.
    |
    */

    useEffect(() => {
        inputRef.current?.focus({ preventScroll: true });
    }, [focusSignal]);

    const submit = () => {
        if (loading) {
            return;
        }

        const trimmed = code.trim();

        if (trimmed === '') {
            onEmpty();

            return;
        }

        setCode('');
        onScanned(trimmed);
    };

    return (
        <div className="mx-auto flex max-w-sm flex-col gap-2 sm:flex-row">
            <input
                ref={inputRef}
                type="text"
                value={code}
                onChange={(e) => setCode(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        submit();
                    }
                }}
                onPaste={(e) => {
                    e.preventDefault();
                }}
                placeholder="Scan QR code here…"
                aria-label="Scan resident QR code"
                className="w-full flex-1 rounded-lg border px-3 py-2 text-sm"
                autoFocus
                autoComplete="off"
            />
            <button
                type="button"
                onClick={submit}
                disabled={loading}
                className="bg-brand rounded-lg px-4 py-2 text-sm text-white disabled:opacity-50"
            >
                {loading ? 'Looking up...' : 'Look up resident'}
            </button>
        </div>
    );
}

export default withDeferredPage(
    Dashboard,
    [
        'requests',
        'issuances',
        'allRecords',
        'certificateOptions',
        'signatories',
        'issuedFilters',
        'allFilters',
        'barangayBranding',
    ],
    (props) => (
        <ClerkLayout active="certificates" user={props.auth.user}>
            <PortalPageSkeleton showTabs />
        </ClerkLayout>
    ),
);

function Dashboard({
    auth,
    certificateTypes = [],
    certificateFees = {},
    signatories = [],
    default_punong_barangay = null,
    kagawads = [],
    active_kagawads = [],
    requests = EMPTY_REQUESTS,
    issuances = EMPTY_ISSUANCES,
    statuses = [...STATUS_OPTIONS],
    certificateOptions = [],
    filters = EMPTY_FILTERS,
    issuedFilters = EMPTY_ISSUED_FILTERS,
    allRecords = EMPTY_ALL_RECORDS,
    allFilters = EMPTY_ALL_FILTERS,
    barangayBranding = {
        cityLogoPath: null,
        barangayLogoPath: null,
        watermarkPath: null,
        footerGraphicPath: null,
    },
}: {
    auth: { user: User };
    certificateTypes?: CertificateTypeOption[];
    certificateFees?: Record<string, string | number | null>;
    signatories?: SignatoryOption[];
    punong_barangay?: CertificateOfficial | null;
    default_punong_barangay?: CertificateOfficial | null;
    kagawads?: CertificateOfficial[];
    active_kagawads?: CertificateOfficial[];
    requests?: Paginated<RequestRow>;
    issuances?: Paginated<IssuanceRow>;
    allRecords?: Paginated<AllRecordRow>;
    statuses?: string[];
    certificateOptions?: CertificateOption[];
    filters?: RequestFilters;
    issuedFilters?: IssuanceFilters;
    allFilters?: AllRecordFilters;
    barangayBranding?: CertificateBranding;
}) {
    const [activeTab, setActiveTab] = useState<CertificateTab>(() =>
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('tab') === 'issued'
            ? 'issued'
            : 'requests',
    );
    const [searchQuery, setSearchQuery] = useState(filters.search);
    const [statusQuery, setStatusQuery] = useState(filters.status);
    const [certificateQuery, setCertificateQuery] = useState(
        filters.certificate_id,
    );
    const [dateFromQuery, setDateFromQuery] = useState(filters.date_from);
    const [dateToQuery, setDateToQuery] = useState(filters.date_to);
    const [issuedSearchQuery, setIssuedSearchQuery] = useState(
        issuedFilters.search,
    );
    const [issuedTypeQuery, setIssuedTypeQuery] = useState(issuedFilters.type);
    const [issuedDateFromQuery, setIssuedDateFromQuery] = useState(
        issuedFilters.date_from,
    );
    const [issuedDateToQuery, setIssuedDateToQuery] = useState(
        issuedFilters.date_to,
    );
    const [allSearchQuery, setAllSearchQuery] = useState(allFilters.search);
    const [allTypeQuery, setAllTypeQuery] = useState(allFilters.type);
    const [allDateFromQuery, setAllDateFromQuery] = useState(
        allFilters.date_from,
    );
    const [allDateToQuery, setAllDateToQuery] = useState(allFilters.date_to);
    const [listLoading, setListLoading] = useState(false);
    const [popoverOpen, setPopoverOpen] = useState(false);
    const lastQueried = useRef(filters.search.trim());
    const lastIssuedQueried = useRef(issuedFilters.search.trim());
    const lastAllQueried = useRef(allFilters.search.trim());
    // FilterPopup handles outside click / Escape.

    useEffect(() => setListLoading(false), [requests, issuances, allRecords]);
    const activeRequestRows = requests.data.filter(
        (row) => row.status !== 'Cancelled',
    );

    // Shared FilterPopup handles its own dismiss behavior.

    const currentQuery = (): Record<string, string | number> => {
        const query: Record<string, string | number> = {
            search: searchQuery,
            status: statusQuery,
            certificate_id: certificateQuery,
            date_from: dateFromQuery,
            date_to: dateToQuery,
            per_page: filters.per_page,
        };
        Object.keys(query).forEach((key) => {
            if (query[key] === '' || query[key] === null) {
                delete query[key];
            }
        });
        return query;
    };

    const reload = (params: Record<string, string | number>) => {
        const query: Record<string, string | number> = {
            ...currentQuery(),
            ...params,
        };

        Object.keys(query).forEach((key) => {
            if (query[key] === '' || query[key] === null) {
                delete query[key];
            }
        });

        setListLoading(true);
        router.get('/clerk/certificates', query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['requests', 'filters'],
        });
    };

    const reloadIssued = (params: Record<string, string | number>) => {
        const query: Record<string, string | number> = {
            issued_search: issuedSearchQuery,
            issued_type: issuedTypeQuery,
            issued_date_from: issuedDateFromQuery,
            issued_date_to: issuedDateToQuery,
            issued_per_page: issuedFilters.per_page,
            ...params,
        };

        Object.keys(query).forEach((key) => {
            if (query[key] === '' || query[key] === null) {
                delete query[key];
            }
        });

        setListLoading(true);
        router.get('/clerk/certificates', query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['issuances', 'issuedFilters'],
        });
    };

    const reloadAll = (params: Record<string, string | number>) => {
        const query: Record<string, string | number> = {
            all_search: allSearchQuery,
            all_type: allTypeQuery,
            all_date_from: allDateFromQuery,
            all_date_to: allDateToQuery,
            all_per_page: allFilters.per_page,
            ...params,
        };

        Object.keys(query).forEach((key) => {
            if (query[key] === '' || query[key] === null) {
                delete query[key];
            }
        });

        setListLoading(true);
        router.get('/clerk/certificates', query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['allRecords', 'allFilters'],
        });
    };

    const applySearch = () => {
        if (activeTab === 'issued') {
            const trimmed = issuedSearchQuery.trim();
            if (
                trimmed === lastIssuedQueried.current &&
                trimmed === issuedFilters.search
            ) {
                return;
            }
            lastIssuedQueried.current = trimmed;
            reloadIssued({ issued_search: trimmed, issued_page: 1 });
            return;
        }

        if (activeTab === 'all') {
            const trimmed = allSearchQuery.trim();
            if (
                trimmed === lastAllQueried.current &&
                trimmed === allFilters.search
            ) {
                return;
            }
            lastAllQueried.current = trimmed;
            reloadAll({ all_search: trimmed, all_page: 1 });
            return;
        }

        const trimmed = searchQuery.trim();
        if (trimmed === lastQueried.current && trimmed === filters.search) {
            return;
        }
        lastQueried.current = trimmed;
        reload({ search: trimmed, page: 1 });
    };

    const applyFilters = () => {
        if (activeTab === 'issued') {
            reloadIssued({
                issued_type: issuedTypeQuery,
                issued_date_from: issuedDateFromQuery,
                issued_date_to: issuedDateToQuery,
                issued_page: 1,
            });
            setPopoverOpen(false);
            return;
        }

        if (activeTab === 'all') {
            reloadAll({
                all_type: allTypeQuery,
                all_date_from: allDateFromQuery,
                all_date_to: allDateToQuery,
                all_page: 1,
            });
            setPopoverOpen(false);
            return;
        }

        reload({
            status: statusQuery,
            certificate_id: certificateQuery,
            date_from: dateFromQuery,
            date_to: dateToQuery,
            page: 1,
        });
        setPopoverOpen(false);
    };

    const clearFilters = () => {
        if (activeTab === 'issued') {
            setIssuedTypeQuery('');
            setIssuedDateFromQuery('');
            setIssuedDateToQuery('');
            reloadIssued({
                issued_type: '',
                issued_date_from: '',
                issued_date_to: '',
                issued_page: 1,
            });
            setPopoverOpen(false);
            return;
        }

        if (activeTab === 'all') {
            setAllTypeQuery('');
            setAllDateFromQuery('');
            setAllDateToQuery('');
            reloadAll({
                all_type: '',
                all_date_from: '',
                all_date_to: '',
                all_page: 1,
            });
            setPopoverOpen(false);
            return;
        }

        setStatusQuery('');
        setCertificateQuery('');
        setDateFromQuery('');
        setDateToQuery('');
        reload({
            status: '',
            certificate_id: '',
            date_from: '',
            date_to: '',
            page: 1,
        });
        setPopoverOpen(false);
    };

    const changePerPage = (value: number) => {
        if (activeTab === 'issued') {
            reloadIssued({ issued_per_page: value, issued_page: 1 });
            return;
        }
        if (activeTab === 'all') {
            reloadAll({ all_per_page: value, all_page: 1 });
            return;
        }
        reload({ per_page: value, page: 1 });
    };

    const goToPage = (url: string | null) => {
        if (!url) {
            return;
        }
        setListLoading(true);
        router.get(
            url,
            {},
            {
                preserveState: true,
                preserveScroll: true,
                only:
                    activeTab === 'issued'
                        ? ['issuances', 'issuedFilters']
                        : activeTab === 'all'
                          ? ['allRecords', 'allFilters']
                          : ['requests', 'filters'],
            },
        );
    };

    const activeFilterCount =
        activeTab === 'issued'
            ? [
                  issuedTypeQuery !== '',
                  issuedDateFromQuery !== '',
                  issuedDateToQuery !== '',
              ].filter(Boolean).length
            : activeTab === 'all'
              ? [
                    allTypeQuery !== '',
                    allDateFromQuery !== '',
                    allDateToQuery !== '',
                ].filter(Boolean).length
              : [
                    statusQuery !== '',
                    certificateQuery !== '',
                    dateFromQuery !== '',
                    dateToQuery !== '',
                ].filter(Boolean).length;

    const hasFilters =
        activeTab === 'issued'
            ? issuedSearchQuery.trim() !== '' || activeFilterCount > 0
            : activeTab === 'all'
              ? allSearchQuery.trim() !== '' || activeFilterCount > 0
              : searchQuery.trim() !== '' || activeFilterCount > 0;

    const [isModalOpen, setIsModalOpen] = useState(false);
    const [requestDetailsOpen, setRequestDetailsOpen] = useState(false);
    const [requestDetails, setRequestDetails] = useState<RequestDetails | null>(
        null,
    );
    const [requestDetailsLoading, setRequestDetailsLoading] = useState(false);
    const [requestDetailsError, setRequestDetailsError] = useState<
        string | null
    >(null);
    const [issuanceDetailsOpen, setIssuanceDetailsOpen] = useState(false);
    const [issuanceDetails, setIssuanceDetails] =
        useState<IssuanceDetails | null>(null);
    const [issuanceDetailsLoading, setIssuanceDetailsLoading] = useState(false);
    const [issuanceDetailsError, setIssuanceDetailsError] = useState<
        string | null
    >(null);
    const [reprintLoading, setReprintLoading] = useState(false);
    const [detailDraft, setDetailDraft] = useState<Record<string, string>>({});
    const [statusDraft, setStatusDraft] = useState('');
    const [adminNoteDraft, setAdminNoteDraft] = useState('');
    const [noDerogatoryDraft, setNoDerogatoryDraft] = useState({ lupon_record_check:false, physical_blotter_check:false, clerk_notes:'', clearance_status:'pending' });
    const [savingDetails, setSavingDetails] = useState(false);
    const [savingStatus, setSavingStatus] = useState(false);
    const [rejectPopupOpen, setRejectPopupOpen] = useState(false);
    const [rejectReasonDraft, setRejectReasonDraft] = useState('');
    const [rejecting, setRejecting] = useState(false);
    const [recordVerificationExpanded, setRecordVerificationExpanded] = useState(false);
    const [requestActionError, setRequestActionError] = useState<string | null>(
        null,
    );
    const [requestActionSuccess, setRequestActionSuccess] = useState<
        string | null
    >(null);
    const [actionLoading, setActionLoading] = useState(false);
    const [showReleaseConfirm, setShowReleaseConfirm] = useState(false);
    const [modalMode, setModalMode] = useState<'manual' | 'qr'>('qr');
    const [scanLoading, setScanLoading] = useState(false);
    const [scanError, setScanError] = useState<string | null>(null);
    const [residentSource, setResidentSource] = useState<
        'none' | 'qr' | 'manual'
    >('none');
    const [lastScannedToken, setLastScannedToken] = useState<string | null>(
        null,
    );
    const [formStep, setFormStep] = useState<1 | 2>(1);
    const [generationLoading, setGenerationLoading] = useState(false);
    const [generationError, setGenerationError] = useState<string | null>(null);
    const [generationOutcomeUnknown, setGenerationOutcomeUnknown] =
        useState(false);
    const generationInFlightRef = useRef(false);
    const generationOutcomeUnknownRef = useRef(false);
    // Advances only on QR workflow events, so the scan field can be focused
    // again after a scan without refocusing on ordinary renders.
    const [qrFocusSignal, setQrFocusSignal] = useState(0);
    const [paymentAmountDraft, setPaymentAmountDraft] = useState('');
    const [paymentOrDraft, setPaymentOrDraft] = useState('');
    const [waivePaymentDraft, setWaivePaymentDraft] = useState(false);
    const [waiveReasonDraft, setWaiveReasonDraft] = useState('');
    const [feeAssessmentDraft, setFeeAssessmentDraft] = useState('');
    const [feeAssessmentMode, setFeeAssessmentMode] = useState<
        'paid' | 'free' | ''
    >('');
    const [feeAssessmentReasonDraft, setFeeAssessmentReasonDraft] =
        useState('');
    const [feeExemptionBasisDraft, setFeeExemptionBasisDraft] = useState('');
    const [requestPaymentLoading, setRequestPaymentLoading] = useState(false);
    const [savingFeeAssessment, setSavingFeeAssessment] = useState(false);
    const [previewPayment, setPreviewPayment] =
        useState<CertificatePayment | null>(null);

    const normalizeFeeDraft = (fee: unknown): string => {
        if (typeof fee === 'number') {
            return Number.isFinite(fee) ? String(fee) : '';
        }

        if (typeof fee !== 'string') {
            return '';
        }

        const trimmed = fee.trim();
        const wholeNumber = /^(\d+)(?:\.0+)?$/.exec(trimmed);

        return wholeNumber ? wholeNumber[1] : trimmed;
    };

    const initializePaymentDraft = (details: RequestDetails) => {
        setPaymentAmountDraft(
            hasConfirmedCertificatePayment(details.payment)
                ? String(details.payment?.amount ?? '')
                : details.fee,
        );
        setPaymentOrDraft(details.payment?.orNumber ?? '');
        setWaivePaymentDraft(Boolean(details.payment?.waived));
        setWaiveReasonDraft(details.collection?.waive_reason ?? '');
    };

    const initializeFeeAssessment = (details: RequestDetails) => {
        const state = details.feeAssessmentState;
        setFeeAssessmentMode(state === 'free' ? 'free' : state === 'paid' ? 'paid' : '');
        setFeeAssessmentDraft(normalizeFeeDraft(details.fee));
        setFeeAssessmentReasonDraft('');
        setFeeExemptionBasisDraft(details.feeExemptionBasis ?? '');
    };

    const openIssuanceDetails = async (id: number) => {
        setIssuanceDetailsOpen(true);
        setIssuanceDetails(null);
        setIssuanceDetailsError(null);
        setIssuanceDetailsLoading(true);

        try {
            const response = await axios.get<IssuanceDetails>(
                `/clerk/certificates/issuances/${id}`,
            );
            setIssuanceDetails(response.data);
        } catch {
            setIssuanceDetailsError(
                'Unable to load the issued certificate details right now.',
            );
        } finally {
            setIssuanceDetailsLoading(false);
        }
    };

    const closeIssuanceDetails = () => {
        setIssuanceDetailsOpen(false);
        setIssuanceDetails(null);
        setIssuanceDetailsError(null);
        setIssuanceDetailsLoading(false);
        setReprintLoading(false);
    };

    const reprintIssuance = async () => {
        if (!issuanceDetails || reprintLoading) {
            return;
        }

        setReprintLoading(true);
        setIssuanceDetailsError(null);

        try {
            const response = await fetch(
                `/clerk/certificates/issuances/${issuanceDetails.id}/reprint`,
                {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                },
            );

            if (!response.ok) {
                const result = await response.json().catch(() => null);
                throw new Error(
                    typeof result?.message === 'string'
                        ? result.message
                        : 'The certificate could not be reprinted.',
                );
            }

            const contentType = response.headers
                .get('Content-Type')
                ?.split(';')[0]
                .trim()
                .toLowerCase();
            const disposition =
                response.headers.get('Content-Disposition') || '';

            if (
                contentType === 'application/pdf' &&
                /attachment/i.test(disposition)
            ) {
                await printCertificatePdf(
                    await response.blob(),
                    `Reprint ${issuanceDetails.reference}`,
                );
                return;
            }

            if (
                !/attachment/i.test(disposition) ||
                contentType !==
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            ) {
                throw new Error(
                    'The reprint response did not contain a certificate document.',
                );
            }

            const documentBlob = await response.blob();
            const signature = new Uint8Array(
                await documentBlob.slice(0, 4).arrayBuffer(),
            );

            if (signature[0] !== 0x50 || signature[1] !== 0x4b) {
                throw new Error(
                    'The reprint document is not a valid DOCX file.',
                );
            }

            await printCertificateDocument(
                documentBlob,
                `Reprint ${issuanceDetails.reference}`,
            );
        } catch (reason) {
            setIssuanceDetailsError(
                reason instanceof Error
                    ? reason.message
                    : 'The certificate could not be reprinted.',
            );
        } finally {
            setReprintLoading(false);
        }
    };

    const openRequestDetails = async (id: number) => {
        setRequestDetailsOpen(true);
        setRequestDetails(null);
        setRequestDetailsError(null);
        setRequestDetailsLoading(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.get<RequestDetails>(
                `/clerk/certificates/requests/${id}`,
            );
            setRequestDetails(response.data);
            setDetailDraft(response.data.detail_values);
            setStatusDraft(response.data.status);
            setAdminNoteDraft(response.data.admin_note ?? '');
            if (response.data.no_derogatory) setNoDerogatoryDraft({lupon_record_check:!!response.data.no_derogatory.lupon_record_check,physical_blotter_check:!!response.data.no_derogatory.physical_blotter_check,clerk_notes:response.data.no_derogatory.clerk_notes ?? '',clearance_status:(response.data.no_derogatory.clearance_status as any) ?? 'pending'});
            initializeFeeAssessment(response.data);
            initializePaymentDraft(response.data);
        } catch {
            setRequestDetailsError('Unable to load request details right now.');
        } finally {
            setRequestDetailsLoading(false);
        }
    };

    const closeRequestDetails = () => {
        setRequestDetailsOpen(false);
        setRequestDetails(null);
        setRequestDetailsError(null);
        setRequestDetailsLoading(false);
        setDetailDraft({});
        setStatusDraft('');
        setAdminNoteDraft('');
        setPaymentAmountDraft('');
        setPaymentOrDraft('');
        setWaivePaymentDraft(false);
        setWaiveReasonDraft('');
        setFeeAssessmentDraft('');
        setFeeAssessmentMode('');
        setFeeAssessmentReasonDraft('');
        setFeeExemptionBasisDraft('');
        setRequestPaymentLoading(false);
        setSavingFeeAssessment(false);
        setRequestActionError(null);
        setRequestActionSuccess(null);
        setRejectPopupOpen(false);
        setRejectReasonDraft('');
        setRejecting(false);
        setRecordVerificationExpanded(false);
    };

    const saveRequestDetails = async () => {
        if (!requestDetails || savingDetails) return;

        setSavingDetails(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.patch<{
                message: string;
                updated_at: string;
                assessment_version: number;
                details: RequestDetailRow[];
                original_details: RequestDetailRow[];
                detail_values: Record<string, string>;
                notes: string | null;
                original_notes: string | null;
            }>(`/clerk/certificates/requests/${requestDetails.id}`, {
                details: detailDraft,
            });

            setRequestDetails((current) =>
                current
                    ? {
                          ...current,
                          details: response.data.details,
                          original_details: response.data.original_details,
                          detail_values: response.data.detail_values,
                          notes: response.data.notes,
                           original_notes: response.data.original_notes,
                           updated_at: response.data.updated_at,
                           assessment_version: response.data.assessment_version,
                       }

                    : current,
            );
            setDetailDraft(response.data.detail_values);
            setRequestActionSuccess(response.data.message);
        } catch (error) {
            setRequestActionError(
                requestErrorMessage(
                    error,
                    'Unable to save the reviewed details right now.',
                ),
            );
        } finally {
            setSavingDetails(false);
        }
    };

    const saveFeeAssessment = async (): Promise<RequestDetails | null> => {
        if (!requestDetails || savingFeeAssessment) return null;

        if (feeAssessmentMode !== 'paid' && feeAssessmentMode !== 'free') {
            setRequestActionError('Select With Payment or Free of Charge before saving the assessment.');
            return null;
        }

        const draft = feeAssessmentDraft.trim();
        const fee = feeAssessmentMode === 'free' ? '0' : draft;

        if (feeAssessmentMode === 'paid') {
            if (!/^\d+$/.test(fee)) {
                setRequestActionError('Enter a whole-number amount greater than zero.');
                return null;
            }
            if (parseInt(fee, 10) <= 0) {
                setRequestActionError('Enter a valid positive amount for With Payment.');
                return null;
            }
        }

        setSavingFeeAssessment(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.patch<{
                message: string;
                fee: string;
                feeAssessmentState: string;
                feeAssessedAt: string | null;
                feeExemptionBasis: string | null;
                updated_at: string;
                assessment_version: number;
            } & WorkflowFlags>(
                `/clerk/certificates/requests/${requestDetails.id}/assess-fee`,
                {
                    fee,
                    fee_exemption_basis:
                        feeAssessmentMode === 'free'
                            ? feeExemptionBasisDraft.trim() || null
                            : null,
                    reason: feeAssessmentReasonDraft.trim() || null,
                    expected_fee: requestDetails.fee,
                    updated_at: requestDetails.updated_at,
                    assessment_version: requestDetails.assessment_version,
                },
            );

            const next = withWorkflowFlags(
                {
                    ...requestDetails,
                    fee: response.data.fee,
                    updated_at: response.data.updated_at,
                    assessment_version: response.data.assessment_version,
                },
                response.data,
            );

            setRequestDetails(next);
            initializePaymentDraft(next);
            setFeeAssessmentDraft(normalizeFeeDraft(response.data.fee));
            setFeeAssessmentReasonDraft('');
            setRequestActionSuccess(response.data.message);
            router.visit(window.location.href, { only: ['requests'], preserveState: true, preserveScroll: true, replace: true });
            return next;
        } catch (error) {
            setRequestActionError(
                requestErrorMessage(
                    error,
                    'Unable to assess the certificate fee right now.',
                ),
            );
            return null;
        } finally {
            setSavingFeeAssessment(false);
        }
    };

    const handleRequestPayment = async () => {
        if (!requestDetails || requestPaymentLoading) return;

        setRequestPaymentLoading(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.post<{
                message: string;
                status: string;
                updated_at: string;
                allowed_statuses: string[];
                assessment_version: number;
            } & WorkflowFlags>(
                `/clerk/certificates/requests/${requestDetails.id}/request-payment`,
                {},
            );

            setRequestDetails((current) =>
                current
                    ? withWorkflowFlags(
                          {
                              ...current,
                              status: response.data.status,
                              updated_at: response.data.updated_at,
                              allowed_statuses: response.data.allowed_statuses,
                              assessment_version:
                                  response.data.assessment_version,
                          },
                          response.data,
                      )
                    : current,
            );
            setStatusDraft(response.data.status);
            setRequestActionSuccess(response.data.message);
            router.visit(window.location.href, { only: ['requests'], preserveState: true, preserveScroll: true, replace: true });
        } catch (error) {
            setRequestActionError(
                requestErrorMessage(error, 'Unable to request payment.'),
            );
        } finally {
            setRequestPaymentLoading(false);
        }
    };

    const handleReopenDraft = async () => {
        if (!requestDetails) return;
        setRequestActionError(null);
        setRequestActionSuccess(null);
        setActionLoading(true);
        try {
            const response = await axios.patch(`/clerk/certificates/requests/${requestDetails.id}/status`, {
                status: 'Processing',
                admin_note: 'Reopened unpaid draft for correction.',
            });
            const updated = withWorkflowFlags(
                { ...requestDetails, status: response.data.status ?? 'Processing' },
                workflowFlagsFrom(response.data),
            );
            setRequestDetails(updated);
            setRequestActionSuccess('Unpaid draft reopened for editing.');
            router.reload({ only: ['requests', 'requestsMeta', 'summary', 'flash'] });
            handleInitiateIssuance(updated);
        } catch (error: unknown) {
            setRequestActionError(requestErrorMessage(error, 'Unable to reopen draft.'));
        } finally {
            setActionLoading(false);
        }
    };

    const saveRequestStatus = async () => {
        if (!requestDetails || savingStatus || statusDraft === '') return;

        setSavingStatus(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.patch<{
                message: string;
                status: string;
                updated_at: string;
                assessment_version: number;
                allowed_statuses: string[];
                admin_note: string | null;
                payment: CertificatePayment | null;
            } & WorkflowFlags>(`/clerk/certificates/requests/${requestDetails.id}/status`, {
                status: statusDraft,
                admin_note: adminNoteDraft.trim() || null,
            });

            setRequestDetails((current) =>
                current
                    ? withWorkflowFlags(
                          {
                              ...current,
                              status: response.data.status,
                              updated_at: response.data.updated_at,
                              assessment_version:
                                  response.data.assessment_version,
                              allowed_statuses: response.data.allowed_statuses,
                              payment: response.data.payment,
                          },
                          response.data,
                      )
                    : current,
            );
            setStatusDraft(response.data.status);
            setAdminNoteDraft(response.data.admin_note ?? '');
            setRequestActionSuccess(response.data.message);
            router.visit(window.location.href, { only: ['requests'], preserveState: true, preserveScroll: true, replace: true });
        } catch (error) {
            setRequestActionError(
                requestErrorMessage(
                    error,
                    'Unable to update the request status right now.',
                ),
            );
        } finally {
            setSavingStatus(false);
        }
    };

    const handleRejectRequest = async () => {
        if (!requestDetails || rejecting) return;
        const reason = rejectReasonDraft.trim();
        if (!reason) {
            setRequestActionError('Rejection reason is required.');
            return;
        }

        setRejecting(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.patch<{
                message: string;
                status: string;
                updated_at: string;
                assessment_version: number;
                allowed_statuses: string[];
                admin_note: string | null;
                payment: CertificatePayment | null;
            } & WorkflowFlags>(`/clerk/certificates/requests/${requestDetails.id}/status`, {
                status: 'Rejected',
                admin_note: reason,
            });

            setRequestDetails((current) =>
                current
                    ? withWorkflowFlags(
                          {
                              ...current,
                              status: response.data.status,
                              updated_at: response.data.updated_at,
                              assessment_version: response.data.assessment_version,
                              allowed_statuses: response.data.allowed_statuses,
                              payment: response.data.payment,
                          },
                          response.data,
                      )
                    : current,
            );
            setStatusDraft(response.data.status);
            setAdminNoteDraft(response.data.admin_note ?? '');
            setRejectPopupOpen(false);
            setRejectReasonDraft('');
            setRequestActionSuccess(response.data.message || 'Request rejected successfully.');
            router.visit(window.location.href, { only: ['requests'], preserveState: true, preserveScroll: true, replace: true });
        } catch (error) {
            setRequestActionError(
                requestErrorMessage(error, 'Unable to reject the request right now.'),
            );
        } finally {
            setRejecting(false);
        }
    };

    const requestDetailsWereRevised =
        requestDetails !== null &&
        JSON.stringify(requestDetails.original_details) !==
            JSON.stringify(requestDetails.details);

    const defaultCertificateType =
        certificateTypes.find((type) => type.available)?.value ?? '';

    const resolveCertificateOption = (type: string) => {
        const wanted = String(type || '').trim();
        if (wanted === '') return undefined;
        const normalize = (value: string) =>
            value.toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
        const wantedNorm = normalize(wanted);
        const exact = certificateOptions.find((c) => c.name === wanted);
        if (exact) return exact;
        const norm = certificateOptions.find((c) => normalize(c.name) === wantedNorm);
        if (norm) return norm;
        const aliases: Record<string, string[]> = {
            'Indigency': ['Certificate of Indigency', 'Indigency'],
            'Residency': ['Certificate of Residency', 'Residency'],
            'Sari-sari Store': ['Sari-Sari Store', 'Sari sari Store'],
        };
        const candidates = [wanted, ...(aliases[wanted] ?? [])].map(normalize);
        return certificateOptions.find((c) => candidates.includes(normalize(c.name)));
    };

    const { data, setData, processing, reset } = useForm({
        certificate_request_id: '',
        control_no: '',
        resident_id: '',
        resident_name: '',
        civil_status: '',
        address_details: '',
        age: '',
        purok: '',
        certificate_type: defaultCertificateType,
        fee: normalizeFeeDraft(certificateFees[defaultCertificateType] ?? ''),
        purpose: '',
        acting_captain_id: '',
        signatory_name: '',
        signatory_title: '',
        franchise_no: '',
        business_name: '',
        business_address: '',
        business_type: '',
        or_number: '',
        receipt_date: '',
        amount_paid: '',
        school_institution: '',
        father_name: '',
        father_occupation: '',
        father_monthly_income: '',
        mother_name: '',
        mother_occupation: '',
        mother_monthly_income: '',
        date_of_birth: '',
        sex: '',
        nationality: DELAYED_PSA_DEFAULTS.nationality,
        birth_place: DELAYED_PSA_DEFAULTS.birth_place,
        mother_maiden_name: '',
        parents_marriage_details: '',
        residency_start_year: '',
        partner_full_name: '',
        partner_age: '',
        years_living_together: '',
        years_of_residency: '',
    });

    // The Delayed PSA detail review is a separate confirmation so that it is
    // never carried over from another certificate type, and so that any edit
    // to the reviewed details invalidates the confirmation.
    const [detailsConfirmed, setDetailsConfirmed] = useState(false);
    const [paymentIntent, setPaymentIntent] = useState<'paid' | 'free'>('paid');
    const [confirmingActualPayment, setConfirmingActualPayment] = useState(false);
    const [waiveReason, setWaiveReason] = useState('');
    const [saveForPaymentLoading, setSaveForPaymentLoading] = useState(false);
    const [profileLoading, setProfileLoading] = useState(false);
    const [profileError, setProfileError] = useState<string | null>(null);
    const [documentPreviewReady, setDocumentPreviewReady] = useState(false);

    const [controlNumberLoading, setControlNumberLoading] = useState(false);
    const [controlNumberError, setControlNumberError] = useState<string | null>(
        null,
    );
    useEffect(() => {
        if (!isModalOpen || !data.certificate_type) return;
        let active = true;
        setControlNumberLoading(true);
        setControlNumberError(null);
        setData('control_no', '');
        void axios
            .get('/clerk/certificates/control-number', {
                params: { certificate_type: data.certificate_type },
            })
            .then((response) => {
                if (active) setData('control_no', response.data.control_no);
            })
            .catch(() => {
                if (active)
                    setControlNumberError(
                        'Unable to load the control number. Close and reopen this form to retry.',
                    );
            })
            .finally(() => {
                if (active) setControlNumberLoading(false);
            });
        return () => {
            active = false;
        };
    }, [isModalOpen, data.certificate_type]);

    const { captain: currentCaptain, kagawads: currentKagawads } =
        resolveCertificateOfficials(
            default_punong_barangay,
            active_kagawads.length ? active_kagawads : kagawads,
            data.acting_captain_id,
        );
    const renderActingCaptainField = () => (
        <div className="mb-4">
            <label
                htmlFor="acting-captain"
                className="mb-1 block text-xs font-semibold text-blue-800"
            >
                OIC kapag naka-leave ang Punong Barangay (Optional)
            </label>
            <select
                id="acting-captain"
                value={data.acting_captain_id}
                onChange={(event) =>
                    setData('acting_captain_id', event.target.value)
                }
                className="w-full rounded-lg border bg-white px-3 py-2 text-sm"
            >
                <option value="">Use default Punong Barangay</option>
                {active_kagawads.map((member) => (
                    <option key={member.id} value={member.id}>
                        {member.name} — {member.title}
                    </option>
                ))}
            </select>
        </div>
    );

    const isDelayedPsa = data.certificate_type === DELAYED_PSA_TYPE;
    const isMarriage = data.certificate_type === MARRIAGE_TYPE;
    const isResidency = data.certificate_type === RESIDENCY_TYPE;
    const certificatePreviewBody = new URLSearchParams({
        ...data,
        details_confirmed: detailsConfirmed ? '1' : '',
    }).toString();

    // Editing any reviewed detail invalidates the Clerk's confirmation.
    useEffect(() => {
        setDetailsConfirmed(false);
    }, [
        data.date_of_birth,
        data.sex,
        data.nationality,
        data.birth_place,
        data.purok,
        data.father_name,
        data.mother_maiden_name,
        data.parents_marriage_details,
        data.residency_start_year,
    ]);

    /**
     * Load the certificate-relevant values of a linked resident.
     *
     * The resident profile is authoritative for the date of birth, sex, and
     * purok; anything the profile does not carry is left for the Clerk to
     * enter manually. A failed lookup is reported instead of silently
     * ignored, because the server still requires the complete detail set.
     */
    const applyResidentProfile = async (residentId: string) => {
        if (!residentId) {
            return;
        }

        setProfileLoading(true);
        setProfileError(null);

        try {
            const response = await axios.get(
                `/clerk/certificates/resident-details/${residentId}`,
            );
            const profile = response.data?.resident;

            if (!profile) {
                setProfileError(
                    'The resident record could not be loaded. Please enter the birth date, sex, and purok manually.',
                );
                return;
            }

            setData((current) => ({
                ...current,
                date_of_birth: profile.birthdate || current.date_of_birth,
                sex: normalizeSexValue(profile.sex) || current.sex,
                purok: profile.purok || current.purok,
            }));
        } catch {
            setProfileError(
                'The resident record could not be loaded. Please enter the birth date, sex, and purok manually.',
            );
        } finally {
            setProfileLoading(false);
        }
    };

    const handleStartProcessing = async (details?: RequestDetails | null) => {
        const currentDetails = details ?? requestDetails;
        if (!currentDetails || actionLoading) return;
        setActionLoading(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.patch<{
                message: string;
                status: string;
                updated_at: string;
                assessment_version: number;
                allowed_statuses: string[];
                admin_note: string | null;
                payment: CertificatePayment | null;
            } & WorkflowFlags>(`/clerk/certificates/requests/${currentDetails.id}/status`, {
                status: 'Processing',
                admin_note: adminNoteDraft.trim() || null,
            });

            setRequestDetails((current) =>
                current
                    ? withWorkflowFlags(
                          {
                              ...current,
                              status: response.data.status,
                              updated_at: response.data.updated_at,
                              assessment_version:
                                  response.data.assessment_version,
                              allowed_statuses: response.data.allowed_statuses,
                              payment: response.data.payment,
                          },
                          response.data,
                      )
                    : current,
            );
            setStatusDraft(response.data.status);
            setRequestActionSuccess('Request is now in processing.');
            router.visit(window.location.href, { only: ['requests'], preserveState: true, preserveScroll: true, replace: true });
        } catch (error) {
            setRequestActionError(
                requestErrorMessage(error, 'Unable to start processing.'),
            );
        } finally {
            setActionLoading(false);
        }
    };

    const handleInitiateIssuance = (req: RequestDetails) => {
        if (req.issuance) return;
        if (!req.canIssue && !['Pending', 'Processing', 'For Payment'].includes(req.status)) return;

        const certType = req.certificate_type || defaultCertificateType;
        const confirmedPayment = hasConfirmedCertificatePayment(req.payment);

        setPreviewPayment(confirmedPayment ? req.payment ?? null : null);

        setData((current) => ({
            ...current,
            certificate_request_id: String(req.id),
            certificate_type: certType,
            resident_id: req.resident.id ? String(req.resident.id) : '',
            resident_name: req.resident.name,
            purok: req.resident.purok || current.purok,
            fee: normalizeFeeDraft(req.fee),
            purpose: req.purpose || current.purpose,
            business_name: req.business_name || current.business_name,
            business_address: req.business_address || current.business_address,
            business_type: req.detail_values?.business_type || '',
            or_number: confirmedPayment ? req.payment?.orNumber ?? '' : '',
            receipt_date: confirmedPayment ? req.payment?.date ?? '' : '',
            amount_paid: confirmedPayment
                ? String(req.payment?.amount ?? '')
                : '',
            franchise_no:
                req.detail_values?.franchise_no || current.franchise_no,
            school_institution:
                req.detail_values?.school_institution ||
                current.school_institution,
            father_name: req.detail_values?.father_name || current.father_name,
            father_occupation:
                req.detail_values?.father_occupation ||
                current.father_occupation,
            father_monthly_income:
                req.detail_values?.father_monthly_income ||
                current.father_monthly_income,
            mother_name: req.detail_values?.mother_name || current.mother_name,
            mother_occupation:
                req.detail_values?.mother_occupation ||
                current.mother_occupation,
            mother_monthly_income:
                req.detail_values?.mother_monthly_income ||
                current.mother_monthly_income,
            date_of_birth:
                req.detail_values?.date_of_birth || current.date_of_birth,
            sex: req.detail_values?.sex || current.sex,
            nationality: req.detail_values?.nationality || current.nationality,
            birth_place: req.detail_values?.birth_place || current.birth_place,
            mother_maiden_name:
                req.detail_values?.mother_maiden_name ||
                current.mother_maiden_name,
            parents_marriage_details:
                req.detail_values?.parents_marriage_details ||
                current.parents_marriage_details,
            residency_start_year:
                req.detail_values?.residency_start_year ||
                current.residency_start_year,
            partner_full_name:
                req.detail_values?.partner_full_name ||
                current.partner_full_name,
            partner_age: req.detail_values?.partner_age || current.partner_age,
            years_living_together:
                req.detail_values?.years_living_together ||
                current.years_living_together,
            years_of_residency:
                req.detail_values?.years_of_residency ||
                current.years_of_residency,
        }));

        const isFreeRequest =
            req.feeAssessmentState === 'free' ||
            (Number(req.fee || 0) <= 0 && req.feeAssessmentState !== 'paid');
        setPaymentIntent(isFreeRequest ? 'free' : 'paid');
        setConfirmingActualPayment(false);
        setWaiveReason('');

        if (req.resident.id) {
            void applyResidentProfile(String(req.resident.id));
        }

        setRequestDetailsOpen(false);
        setFormStep(1);
        setModalMode('qr');
        setIsModalOpen(true);
    };

    const saveNoDerogatoryReview = async () => {
        if (!requestDetails) return;
        setRequestActionError(null); setRequestActionSuccess(null);
        try {
            const res = await (window as any).axios.patch(`/clerk/certificates/requests/${requestDetails.id}/no-derogatory-review`, noDerogatoryDraft);
            setRequestActionSuccess(res.data?.message ?? 'No derogatory checklist saved.');
            setRequestDetails((prev)=> prev ? ({...prev, no_derogatory: {...(prev.no_derogatory as any), ...noDerogatoryDraft}}) : prev);
        } catch (e:any) {
            const msg = e?.response?.data?.message ?? e?.response?.data?.errors?.status?.[0] ?? 'Unable to save no derogatory checklist.';
            setRequestActionError(msg);
        }
    };

    const handleConfirmPayment = async () => {
        if (!requestDetails || actionLoading) return;
        setActionLoading(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.post<{
                message: string;
                status: string;
                updated_at: string;
                assessment_version: number;
                allowed_statuses: string[];
                admin_note: string | null;
                collection: CollectionDetails;
                payment: CertificatePayment | null;
            } & WorkflowFlags>(
                `/clerk/certificates/requests/${requestDetails.id}/confirm-payment`,
                {
                    confirm_payment: true,
                    admin_note: adminNoteDraft.trim() || null,
                    amount: waivePaymentDraft ? '0' : paymentAmountDraft,
                    or_number: waivePaymentDraft
                        ? null
                        : paymentOrDraft.trim() || null,
                    is_waived: waivePaymentDraft,
                    waive_reason: waivePaymentDraft
                        ? waiveReasonDraft.trim() || null
                        : null,
                },
            );

            setRequestDetails((current) => {
                if (!current) return current;

                const next = withWorkflowFlags(
                    {
                        ...current,
                        status: response.data.status,
                        updated_at: response.data.updated_at,
                        assessment_version: response.data.assessment_version,
                        allowed_statuses: response.data.allowed_statuses,
                        admin_note: response.data.admin_note,
                        collection: response.data.collection,
                        payment: response.data.payment,
                    },
                    response.data,
                );
                initializePaymentDraft(next);

                return next;
            });
            setStatusDraft(response.data.status);
            setRequestActionSuccess(response.data.message);
            router.visit(window.location.href, { only: ['requests'], preserveState: true, preserveScroll: true, replace: true });
        } catch (error) {
            const axiosError = axios.isAxiosError(error) ? error : null;
            const message = String(
                (axiosError?.response?.data as { message?: string } | undefined)
                    ?.message ?? '',
            );
            if (axiosError?.response?.status === 422 && /already confirmed/i.test(message)) {
                try {
                    const refreshed = await axios.get(`/clerk/certificates/requests/${requestDetails.id}`);
                    setRequestDetails(refreshed.data);
                    setStatusDraft(refreshed.data.status);
                    setRequestActionSuccess('Payment is already confirmed. Certificate is being processed.');
                } catch {
                    setRequestActionError(message || 'Payment is already confirmed for this certificate request.');
                }
            } else {
                setRequestActionError(
                    requestErrorMessage(error, 'Unable to confirm payment.'),
                );
            }
        } finally {
            setActionLoading(false);
        }
    };

    const handleConfirmRelease = async () => {
        if (!requestDetails || actionLoading) return;
        setActionLoading(true);
        setRequestActionError(null);
        setRequestActionSuccess(null);

        try {
            const response = await axios.post<{
                message: string;
                status: string;
                allowed_statuses: string[];
                admin_note: string | null;
            }>(`/clerk/certificates/requests/${requestDetails.id}/release`, {
                confirm_handover: true,
                admin_note: adminNoteDraft.trim() || null,
            });

            setRequestDetails((current) =>
                current
                    ? {
                          ...current,
                          status: response.data.status,
                          allowed_statuses: response.data.allowed_statuses,
                      }
                    : current,
            );
            setStatusDraft(response.data.status);
            setShowReleaseConfirm(false);
            setRequestActionSuccess(response.data.message);
            router.visit(window.location.href, { only: ['requests'], preserveState: true, preserveScroll: true, replace: true });
        } catch (error) {
            setRequestActionError(
                requestErrorMessage(error, 'Unable to release certificate.'),
            );
        } finally {
            setActionLoading(false);
        }
    };

    const handleCertificateTypeChange = (type: string) => {
        const delayedPsa = type === DELAYED_PSA_TYPE;
        const _marriage = type === MARRIAGE_TYPE;
        const _residency = type === RESIDENCY_TYPE;

        setData((current) => ({
            ...current,
            certificate_type: type,
            fee: normalizeFeeDraft(certificateFees[type] ?? ''),
            franchise_no: '',
            business_name: '',
            business_address: '',
            business_type: '',
            or_number: hasConfirmedCertificatePayment(previewPayment)
                ? previewPayment?.orNumber ?? ''
                : '',
            receipt_date: hasConfirmedCertificatePayment(previewPayment)
                ? previewPayment?.date ?? ''
                : '',
            amount_paid: hasConfirmedCertificatePayment(previewPayment)
                ? String(previewPayment?.amount ?? '')
                : '',
            school_institution: '',
            father_name: '',
            father_occupation: '',
            father_monthly_income: '',
            mother_name: '',
            mother_occupation: '',
            mother_monthly_income: '',
            date_of_birth: '',
            sex: '',
            nationality: delayedPsa ? DELAYED_PSA_DEFAULTS.nationality : '',
            birth_place: delayedPsa ? DELAYED_PSA_DEFAULTS.birth_place : '',
            mother_maiden_name: '',
            parents_marriage_details: '',
            residency_start_year: '',
            partner_full_name: '',
            partner_age: '',
            years_living_together: '',
            years_of_residency: '',
        }));

        setDetailsConfirmed(false);
        setProfileError(null);

        // A resident linked before the type was chosen still supplies the
        // date of birth, sex, and purok once this certificate is selected.
        // The Marriage Cohabitation certificate reads the resident's age and
        // purok from the same profile. The Residency certificate names the
        // resident and reads the purok from the same profile.
        if (data.resident_id) {
            void applyResidentProfile(data.resident_id);
        }
    };

    const handleSignatoryChange = (selectedValue: string) => {
        const signatory = signatories.find(
            (sig) =>
                signatoryOptionValue(sig.name, sig.title) === selectedValue,
        );
        setData((data) => ({
            ...data,
            signatory_name: signatory?.name ?? '',
            signatory_title: signatory ? signatory.title : '',
        }));
    };

    const clearResidentIdentity = () => {
        setData((data) => ({
            ...data,
            resident_id: '',
            resident_name: '',
            civil_status: '',
            address_details: '',
            age: '',
            // The linked resident's own values are dropped with the link, so
            // a later certificate can never reuse them.
            date_of_birth: '',
            sex: '',
            purok: '',
        }));
        setResidentSource('none');
        setLastScannedToken(null);
        setDetailsConfirmed(false);
        setProfileError(null);
    };

    const switchMode = (mode: 'manual' | 'qr') => {
        if (mode === modalMode) {
            return;
        }
        setModalMode(mode);
        setScanError(null);
        clearResidentIdentity();
        setFormStep(1);

        if (mode === 'qr') {
            setQrFocusSignal((signal) => signal + 1);
        }
    };

    const handleEmptyScan = () => {
        setScanError('Please scan a resident QR code first.');
        setQrFocusSignal((signal) => signal + 1);
    };

    const handleQRCodeScanned = async (scannedCode: string) => {
        if (scanLoading) {
            return;
        }
        if (lastScannedToken !== null && lastScannedToken === scannedCode) {
            setScanError(
                'This QR code was already scanned. Scan a different code or switch to manual entry.',
            );
            setQrFocusSignal((signal) => signal + 1);
            return;
        }

        setScanLoading(true);
        setScanError(null);

        try {
            const response = await axios.get('/api/qr/verify-token', {
                params: { token: scannedCode },
            });

            const resident = response.data?.resident;

            if (!resident?.id || !resident?.full_name) {
                clearResidentIdentity();
                setScanError(
                    'Resident not found. Please scan the correct resident QR code.',
                );
                return;
            }

            setLastScannedToken(scannedCode);
            setResidentSource('qr');
            setData((data) => ({
                ...data,
                resident_id: String(resident.id),
                resident_name: resident.full_name,
            }));

            // The Delayed PSA certificate needs the linked resident's date of
            // birth, sex, and purok. The Marriage Cohabitation certificate
            // reads the resident's age and purok from the same profile. The
            // Residency certificate reads the resident's purok from it.
            if (data.certificate_type !== '') {
                void applyResidentProfile(String(resident.id));
            }
        } catch (error) {
            clearResidentIdentity();

            // A 400 (missing token) or 404 (unknown/inactive resident) means the
            // scanned value is not a valid, resolvable resident QR. Anything else
            // (network drop, 5xx, timeout) is a transient/server problem and must
            // not be mislabelled as an invalid QR code.
            const status = axios.isAxiosError(error)
                ? error.response?.status
                : undefined;

            if (status === 400 || status === 404) {
                setScanError(
                    'Invalid QR code. Please scan a valid resident QR code.',
                );
            } else {
                setScanError(
                    'Unable to verify the QR code right now. Please check your connection and try again.',
                );
            }
        } finally {
            setScanLoading(false);
            // The lookup is over (resident found, invalid QR, or a network
            // failure), so the scan field takes the focus back for the next
            // scan without the clerk clicking into it again.
            setQrFocusSignal((signal) => signal + 1);
        }
    };

    // ITO ANG MAGLILIPAT SA STEP 2 AT PIPIGIL SA AUTO-DOWNLOAD
    const handleProceedToReview = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault(); // Pinipigilan nito ang anumang form submission behavior
        if (data.resident_name.trim() === '') {
            return;
        }
        setFormStep(2);
    };

    // ITO LANG ANG MAY KARAPATANG MAG-DOWNLOAD
    const refreshIssuedCertificates = () => {
        setActiveTab('issued');
        setIssuedSearchQuery('');
        setIssuedTypeQuery('');
        setIssuedDateFromQuery('');
        setIssuedDateToQuery('');
        lastIssuedQueried.current = '';
        setListLoading(true);
        router.get(
            '/clerk/certificates',
            {
                ...Object.fromEntries(
                    new URL(window.location.href).searchParams,
                ),
                tab: 'issued',
                issued_page: 1,
                issued_search: '',
                issued_type: '',
                issued_date_from: '',
                issued_date_to: '',
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: [
                    'requests',
                    'issuances',
                    'allRecords',
                    'filters',
                    'issuedFilters',
                    'allFilters',
                ],
            },
        );
    };

    const handleSaveForPayment = async () => {
        if (paymentIntent !== 'paid') {
            setGenerationError('Free/waived certificates do not require Save for Payment.');
            return;
        }
        setSaveForPaymentLoading(true);
        setGenerationError(null);
        try {
            const assessedFee = Number(data.fee || 0);
            if (assessedFee <= 0) throw new Error('Assessed fee must be greater than zero for paid certificates.');
            let requestId = data.certificate_request_id;
            if (!requestId) {
                const cert = resolveCertificateOption(data.certificate_type);
                if (!cert) throw new Error('Select a valid certificate type. Please reselect the certificate type and try again.');
                if (!data.resident_id) throw new Error('Select a resident before saving for payment. For Manual Entry, search and select the resident record first.');
                const created = await axios.post('/clerk/certificates/requests', {
                    resident_id: Number(data.resident_id),
                    certificate_id: cert.id,
                    purpose: data.purpose || 'Walk-in request',
                    fee: assessedFee,
                    payment_intent: 'paid',
                });
                requestId = String(created.data.id);
                setData('certificate_request_id', requestId);
            } else {
                let details: any = requestDetails;
                if (!details || String(details.id) !== String(requestId)) {
                    const res = await axios.get(`/clerk/certificates/requests/${requestId}`);
                    details = res.data;
                }
                const canAssess = details?.canAssessFee ?? details?.can_assess_fee ?? details?.fee_assessment_allowed;
                const currentFee = Number(details?.fee ?? 0);
                if (canAssess && Math.abs(currentFee - assessedFee) > 0.001) {
                    await axios.patch(`/clerk/certificates/requests/${requestId}/assess-fee`, {
                        fee: assessedFee,
                        expected_fee: String(details?.fee ?? '0'),
                        updated_at: details?.updated_at ?? toIso(details?.updated_at) ?? undefined,
                        assessment_version: details?.assessment_version ?? 0,
                    });
                    const refreshed = await axios.get(`/clerk/certificates/requests/${requestId}`);
                    details = refreshed.data;
                }
                if (details?.status !== 'For Payment') {
                    await axios.post(`/clerk/certificates/requests/${requestId}/request-payment`);
                }
            }
            setGenerationError(null);
            alert('Certificate saved for payment.');
            router.reload({ only: ['requests', 'requestsMeta', 'summary', 'flash'] });
        } catch (error: unknown) {
            setGenerationError(requestErrorMessage(error, 'Unable to save for payment.'));
        } finally {
            setSaveForPaymentLoading(false);
        }
    };

    const handleFinalSubmit = async (
        action: 'download' | 'print' | 'confirm_and_issue' = 'download',
    ) => {
        if (
            generationInFlightRef.current ||
            generationOutcomeUnknownRef.current
        ) {
            return;
        }

        generationInFlightRef.current = true;
        setGenerationLoading(true);
        setGenerationError(null);

        const token =
            document
                .querySelector('meta[name="csrf-token"]')
                ?.getAttribute('content') || '';
        const payload = new FormData();
        Object.entries(data).forEach(([key, value]) =>
            payload.set(key, String(value ?? '')),
        );
        payload.set(
            'details_confirmed',
            data.certificate_type === DELAYED_PSA_TYPE && detailsConfirmed
                ? '1'
                : '',
        );
        payload.set('is_waived', paymentIntent === 'free' ? '1' : '0');
        payload.set('waive_reason', paymentIntent === 'free' ? waiveReason : '');
        if (paymentIntent === 'free') {
            payload.set('amount_paid', '0');
            payload.set('or_number', '');
        }

        let issuanceAttempted = false;
        try {
            const sheet = document.getElementById('certificate-print-sheet');
            if (!data.control_no || controlNumberLoading) {
                setGenerationError('Wait for the control number to load.');
                return;
            }
            const isPaidIntent = paymentIntent === 'paid' && Number(data.fee || 0) > 0;
            const alreadyIssued = Boolean(requestDetails?.issuance);
            if (alreadyIssued && (action === 'print' || action === 'download')) {
                if (!sheet) throw new Error('The certificate preview is not available.');
                const output = await captureCertificateOutput(sheet, `Certificate ${data.control_no}`);
                if (action === 'print') {
                    await printCertificateImage(output.image, `Certificate ${data.control_no}`);
                } else {
                    const objectUrl = URL.createObjectURL(output.pdf);
                    const link = document.createElement('a');
                    link.href = objectUrl;
                    link.download = `Certificate_${data.control_no}.pdf`;
                    document.body.appendChild(link);
                    link.click();
                    link.remove();
                    window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
                }
                return;
            }
            if (isPaidIntent && !alreadyIssued && (String(data.or_number || '').trim() === '' || Number(data.amount_paid || 0) <= 0)) {
                setGenerationError('OR Number and actual amount paid are required for paid certificate issuance.');
                return;
            }
            if (action === 'confirm_and_issue' && isPaidIntent) {
                let requestId = data.certificate_request_id;
                if (!requestId) {
                    const cert = resolveCertificateOption(data.certificate_type);
                    if (!cert) throw new Error('Select a valid certificate type. Please reselect the certificate type and try again.');
                    if (!data.resident_id) throw new Error('Select a resident before issuing.');
                    const created = await axios.post('/clerk/certificates/requests', {
                        resident_id: Number(data.resident_id),
                        certificate_id: cert.id,
                        purpose: data.purpose || 'Walk-in request',
                        fee: Number(data.fee || 0),
                        payment_intent: 'paid',
                    });
                    requestId = String(created.data.id);
                    setData('certificate_request_id', requestId);
                    payload.set('certificate_request_id', requestId);
                }

                let details: any = requestDetails;
                if (!details || String(details.id) !== String(requestId)) {
                    const res = await axios.get(`/clerk/certificates/requests/${requestId}`);
                    details = res.data;
                }

                const alreadyConfirmed = Boolean(details?.collection) || Boolean(details?.payment_confirmed_at) || ['Processing', 'Ready for Claim', 'Released'].includes(String(details?.status ?? ''));
                if (!alreadyConfirmed) {
                    const assessedFee = Number(data.fee || 0);
                    if (assessedFee <= 0) throw new Error('Assessed fee must be greater than zero for paid certificates.');
                    const canAssess = details?.canAssessFee ?? details?.can_assess_fee ?? details?.fee_assessment_allowed;
                    const currentFee = Number(details?.fee ?? 0);
                    if (canAssess && Math.abs(currentFee - assessedFee) > 0.001) {
                        await axios.patch(`/clerk/certificates/requests/${requestId}/assess-fee`, {
                            fee: assessedFee,
                            expected_fee: String(details?.fee ?? '0'),
                            updated_at: details?.updated_at ?? toIso(details?.updated_at) ?? undefined,
                            assessment_version: details?.assessment_version ?? 0,
                        });
                        const refreshed = await axios.get(`/clerk/certificates/requests/${requestId}`);
                        details = refreshed.data;
                    }
                    if (details?.status !== 'For Payment') {
                        try {
                            await axios.post(`/clerk/certificates/requests/${requestId}/request-payment`);
                        } catch (requestPaymentError: unknown) {
                            const refreshed = await axios.get(`/clerk/certificates/requests/${requestId}`).catch(() => null);
                            details = refreshed?.data ?? details;
                            if (details?.status !== 'For Payment') throw requestPaymentError;
                        }
                        const refreshed = await axios.get(`/clerk/certificates/requests/${requestId}`);
                        details = refreshed.data;
                    }

                    try {
                        await axios.post(`/clerk/certificates/requests/${requestId}/confirm-payment`, {
                            confirm_payment: true,
                            admin_note: 'Payment confirmed and certificate issued in the same session.',
                            amount: data.amount_paid,
                            or_number: data.or_number,
                            is_waived: false,
                            waive_reason: null,
                        });
                    } catch (confirmError: unknown) {
                        const refreshed = await axios.get(`/clerk/certificates/requests/${requestId}`).catch(() => null);
                        const latest = refreshed?.data;
                        const confirmedNow = Boolean(latest?.collection) || Boolean(latest?.payment_confirmed_at) || ['Processing', 'Ready for Claim', 'Released'].includes(String(latest?.status ?? ''));
                        if (!confirmedNow) throw confirmError;
                        details = latest;
                    }
                }

                const latestDetails = await axios.get(`/clerk/certificates/requests/${requestId}`).then((r) => r.data).catch(() => details);
                setRequestDetails(latestDetails);
                setPreviewPayment({
                    orNumber: String(data.or_number || latestDetails?.collection?.or_number || ''),
                    amount: String(data.amount_paid || latestDetails?.collection?.amount || ''),
                    date: data.receipt_date || latestDetails?.collection?.collection_date || new Date().toISOString().slice(0, 10),
                    waived: false,
                });
                await new Promise((resolve) => setTimeout(resolve, 200));
            } else if (paymentIntent === 'free' || Number(data.fee || 0) <= 0) {
                setPreviewPayment({ waived: true, date: data.receipt_date || new Date().toISOString().slice(0, 10) });
                await new Promise((resolve) => setTimeout(resolve, 150));
            }
            if (!sheet)
                throw new Error('The certificate preview is not available.');
            const output = await captureCertificateOutput(
                sheet,
                `Certificate ${data.control_no}`,
            );
            payload.set('output_format', 'pdf');
            payload.append('rendered_pdf', output.pdf, `certificate-${data.control_no}.pdf`);
            issuanceAttempted = true;
            const response = await fetch('/clerk/generate-certificate', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': token,
                },
                body: payload,
            });

            if (response.status === 422) {
                const result = await response.json().catch(() => null);
                const nextNumber = result?.errors?.next_control_no?.[0];
                if (typeof nextNumber === 'string')
                    setData('control_no', nextNumber);
                const firstError = result?.errors
                    ? Object.values(result.errors)
                          .flat()
                          .find((message) => typeof message === 'string')
                    : null;
                setGenerationError(
                    typeof firstError === 'string'
                        ? firstError
                        : 'The certificate could not be generated. Review the required details and try again.',
                );
                return;
            }

            if (response.status >= 400 && response.status < 500) {
                setGenerationError(
                    'The server rejected the certificate request. Review the details and try again.',
                );
                return;
            }

            // The controller redirects back for a missing/unavailable template
            // or another handled generation failure. Those responses are not
            // attachments and can be retried after the issue is corrected.
            if (response.redirected) {
                setGenerationError(
                    'The certificate could not be generated. Check the certificate details and template availability, then try again.',
                );
                return;
            }

            const disposition =
                response.headers.get('Content-Disposition') || '';
            const contentType = response.headers
                .get('Content-Type')
                ?.split(';')[0]
                .trim()
                .toLowerCase();
            if (
                !response.ok ||
                response.headers.get('X-Certificate-Issuance-Status') !==
                    'issued' ||
                !/attachment/i.test(disposition) ||
                ![
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/octet-stream',
                    'application/pdf',
                ].includes(contentType || '')
            ) {
                throw new Error(
                    'The issuance response did not contain the certificate PDF.',
                );
            }

            const documentBlob = await response.blob();
            const signature = new Uint8Array(
                await documentBlob.slice(0, 4).arrayBuffer(),
            );
            if (
                signature[0] !== 0x25 ||
                signature[1] !== 0x50 ||
                signature[2] !== 0x44 ||
                signature[3] !== 0x46
            ) {
                throw new Error(
                    'The downloaded document is not a valid PDF file.',
                );
            }

            if (action === 'print') {
                await printCertificateImage(
                    output.image,
                    `Certificate ${data.control_no}`,
                );
            } else {
                const objectUrl = URL.createObjectURL(output.pdf);
                const downloadLink = document.createElement('a');
                downloadLink.href = objectUrl;
                downloadLink.download = `Certificate_${data.control_no}.pdf`;
                document.body.appendChild(downloadLink);
                downloadLink.click();
                downloadLink.remove();
                window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
            }

            refreshIssuedCertificates();
            const issuedRequestId = data.certificate_request_id;
            if (issuedRequestId) {
                try {
                    const refreshed = await axios.get(`/clerk/certificates/requests/${issuedRequestId}`);
                    setRequestDetails(refreshed.data);
                    if (refreshed.data?.payment) {
                        setPreviewPayment(refreshed.data.payment);
                    }
                } catch {
                    // Issuance succeeded; keep the modal usable even if refresh fails.
                }
            }
            setGenerationError(null);
            setGenerationOutcomeUnknown(false);
            generationOutcomeUnknownRef.current = false;
            // Keep modal open after successful issuance so Clerk can print/download/release.
        } catch (error: unknown) {
            console.error('Certificate generation failed', error);
            if (!issuanceAttempted) {
                const message = requestErrorMessage(
                    error,
                    'The preview could not be prepared for printing. Check that all images loaded and try again.',
                );
                setGenerationError(message);
                return;
            }
            // A connection can fail after the server commits issuance. Allow a careful
            // retry: backend issuance is idempotent and will reject true duplicates.
            generationOutcomeUnknownRef.current = false;
            setGenerationOutcomeUnknown(false);
            setGenerationError(
                'The certificate may have been issued, or the download could not be confirmed. Check the request status before retrying. If payment is already confirmed and no issuance exists, you can safely retry issuance.',
            );
            refreshIssuedCertificates();
            const retryId = Number(data.certificate_request_id || requestDetails?.id || 0);
            if (retryId > 0) void openRequestDetails(retryId).catch(() => undefined);
        } finally {
            generationInFlightRef.current = false;
            setGenerationLoading(false);
        }
    };

    // Every reviewed detail must be present before the certificate may be
    // issued; the server enforces the same set of values.
    const delayedPsaDetailsComplete =
        data.date_of_birth.trim() !== '' &&
        data.sex.trim() !== '' &&
        data.nationality.trim() !== '' &&
        data.birth_place.trim() !== '' &&
        data.purok.trim() !== '' &&
        data.father_name.trim() !== '' &&
        data.mother_maiden_name.trim() !== '' &&
        data.parents_marriage_details.trim() !== '' &&
        data.residency_start_year.trim() !== '';

    // The Marriage Cohabitation certificate names the resident from the
    // linked resident profile, so only the partner details are collected.
    // A linked resident is required: the server reads the resident name, age,
    // and purok from the resident record and never trusts the form.
    const marriagePartnerAge = parseWholeNumber(data.partner_age);
    const marriageYearsLivingTogether = parseWholeNumber(
        data.years_living_together,
    );

    const marriageDetailsComplete =
        data.resident_id.trim() !== '' &&
        data.partner_full_name.trim() !== '' &&
        marriagePartnerAge !== null &&
        marriagePartnerAge >= MARRIAGE_PARTNER_AGE_MIN &&
        marriagePartnerAge <= MARRIAGE_PARTNER_AGE_MAX &&
        marriageYearsLivingTogether !== null &&
        marriageYearsLivingTogether >= MARRIAGE_YEARS_MIN &&
        marriageYearsLivingTogether <= MARRIAGE_YEARS_MAX;

    // The Residency certificate names the resident from the linked resident
    // profile, so only the years of residency are collected from the Clerk.
    // A linked resident is required: the server reads the resident name and
    // purok from the resident record and never trusts the form.
    const residencyYears = parseWholeNumber(data.years_of_residency);

    const residencyDetailsComplete =
        data.resident_id.trim() !== '' &&
        residencyYears !== null &&
        residencyYears >= RESIDENCY_YEARS_MIN &&
        residencyYears <= RESIDENCY_YEARS_MAX;

    const feeValue = Number(data.fee || 0);
    const paymentReady =
        feeValue <= 0 ||
        (String(data.or_number || '').trim() !== '' && Number(data.amount_paid || 0) > 0);
    const canIssueCertificate =
        (isDelayedPsa
            ? delayedPsaDetailsComplete && detailsConfirmed
            : isMarriage
              ? marriageDetailsComplete
              : isResidency
                ? residencyDetailsComplete
                : true) && paymentReady;
    const previewPaymentConfirmed = hasConfirmedCertificatePayment(previewPayment);
    const previewPaymentDate = previewPaymentConfirmed
        ? formatCertificatePaymentDate(previewPayment?.date)
        : formatCertificatePaymentDate(new Date().toISOString().slice(0, 10));
    const previewPaymentAmount = previewPaymentConfirmed
        ? Number(previewPayment?.amount).toLocaleString('en-PH', {
              minimumFractionDigits: 2,
              maximumFractionDigits: 2,
          })
        : '';

    const renderStoreFields = () => (
        <div className="mt-4 grid grid-cols-1 gap-3 rounded-lg border bg-blue-50 p-4 sm:grid-cols-2">
            <label className="text-xs font-semibold sm:col-span-2">
                Type of Business
                <input
                    type="text"
                    value={data.business_type}
                    onChange={(e) => setData('business_type', e.target.value)}
                    required
                    maxLength={255}
                    placeholder="e.g. Sari-sari Store or Retailer – Fruits & Vegetables"
                    className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm"
                />
            </label>
            <label className="text-xs font-semibold">
                OR Number (optional)
                <input
                    type="text"
                    value={data.or_number}
                    onChange={(e) => setData('or_number', e.target.value)}
                    readOnly={previewPaymentConfirmed}
                    maxLength={100}
                    className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm read-only:bg-secondary"
                />
            </label>
            <div className="text-xs font-semibold">
                Receipt Date
                <p className="text-ink mt-1 rounded-lg border bg-white px-3 py-2 text-sm">
                    {previewPaymentConfirmed
                        ? formatCertificatePaymentDate(previewPayment?.date)
                        : 'Recorded automatically on confirmation'}
                </p>
            </div>
            <label className="text-xs font-semibold">
                Amount Paid (₱, optional)
                <input
                    type="number"
                    min="0"
                    step="0.01"
                    value={data.amount_paid}
                    onChange={(e) => setData('amount_paid', e.target.value)}
                    readOnly={previewPaymentConfirmed}
                    placeholder={data.fee}
                    className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm read-only:bg-secondary"
                />
            </label>
        </div>
    );

    const renderDelayedPsaFields = () => (
        <div className="space-y-3 rounded-lg border border-sky-100 bg-sky-50 p-4">
            <h4 className="text-xs font-semibold text-sky-800 uppercase">
                Delayed PSA Registration Details
            </h4>

            {profileLoading && (
                <p className="text-xs text-sky-800">
                    Loading the linked resident's details…
                </p>
            )}

            {profileError && (
                <div
                    className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
                    role="alert"
                >
                    {profileError}
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Date of Birth
                    </label>
                    <input
                        type="date"
                        value={data.date_of_birth}
                        onChange={(e) =>
                            setData('date_of_birth', e.target.value)
                        }
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Sex
                    </label>
                    <select
                        value={data.sex}
                        onChange={(e) => setData('sex', e.target.value)}
                        required
                        className="w-full rounded-lg border bg-white px-3 py-2 text-sm"
                    >
                        <option value="">Select Sex...</option>
                        {SEX_OPTIONS.map((option) => (
                            <option key={option} value={option}>
                                {option}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Nationality
                    </label>
                    <input
                        type="text"
                        value={data.nationality}
                        onChange={(e) => setData('nationality', e.target.value)}
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Birth Place
                    </label>
                    <input
                        type="text"
                        value={data.birth_place}
                        onChange={(e) => setData('birth_place', e.target.value)}
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Purok
                    </label>
                    <input
                        type="text"
                        value={data.purok}
                        onChange={(e) => setData('purok', e.target.value)}
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Residency Start Year
                    </label>
                    <input
                        type="number"
                        min="1583"
                        max={new Date().getFullYear()}
                        step="1"
                        inputMode="numeric"
                        value={data.residency_start_year}
                        onChange={(e) =>
                            setData('residency_start_year', e.target.value)
                        }
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div className="sm:col-span-2">
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Full Name of the Father
                    </label>
                    <input
                        type="text"
                        value={data.father_name}
                        onChange={(e) => setData('father_name', e.target.value)}
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div className="sm:col-span-2">
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Maiden Name of the Mother
                    </label>
                    <input
                        type="text"
                        value={data.mother_maiden_name}
                        onChange={(e) =>
                            setData('mother_maiden_name', e.target.value)
                        }
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div className="sm:col-span-2">
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Date and Place of Marriage of Parents
                    </label>
                    <input
                        type="text"
                        value={data.parents_marriage_details}
                        onChange={(e) =>
                            setData('parents_marriage_details', e.target.value)
                        }
                        required
                        placeholder="e.g. 12 June 1985, Puerto Princesa City; or Not married"
                        maxLength={255}
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                    <p className="text-ink-muted mt-1 text-xs">
                        Enter the marriage date and place, or alternative text
                        such as Not married or Unknown.
                    </p>
                    <button
                        type="button"
                        onClick={() =>
                            setData('parents_marriage_details', 'Not married')
                        }
                        className="mt-1 text-xs font-semibold text-blue-700 underline"
                    >
                        Use Not married
                    </button>
                </div>
            </div>

            <label className="text-ink flex items-start gap-2 text-xs">
                <input
                    type="checkbox"
                    checked={detailsConfirmed}
                    onChange={(e) => setDetailsConfirmed(e.target.checked)}
                    className="mt-0.5"
                />
                <span>
                    I have reviewed the resident details above and confirm that
                    they are correct.
                </span>
            </label>
        </div>
    );

    const renderMarriageFields = () => (
        <div className="space-y-3 rounded-lg border border-rose-100 bg-rose-50 p-4">
            <h4 className="text-xs font-semibold text-rose-800 uppercase">
                Partner Details
            </h4>

            {profileLoading && (
                <p className="text-xs text-rose-800">
                    Loading the linked resident's details…
                </p>
            )}

            {profileError && (
                <div
                    className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
                    role="alert"
                >
                    The resident record could not be loaded. The age and purok
                    on this certificate come from the resident record, so the
                    certificate can only be issued against a linked resident.
                </div>
            )}

            {data.resident_id.trim() === '' && (
                <div
                    className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
                    role="alert"
                >
                    This certificate names the resident from the resident
                    record. Scan the resident's QR code to link the resident
                    before issuing it.
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="sm:col-span-2">
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Partner Full Name
                    </label>
                    <input
                        type="text"
                        value={data.partner_full_name}
                        onChange={(e) =>
                            setData('partner_full_name', e.target.value)
                        }
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Partner Age ({MARRIAGE_PARTNER_AGE_MIN}-
                        {MARRIAGE_PARTNER_AGE_MAX})
                    </label>
                    <input
                        type="number"
                        min={MARRIAGE_PARTNER_AGE_MIN}
                        max={MARRIAGE_PARTNER_AGE_MAX}
                        step="1"
                        inputMode="numeric"
                        value={data.partner_age}
                        onChange={(e) => setData('partner_age', e.target.value)}
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Years Living Together ({MARRIAGE_YEARS_MIN}-
                        {MARRIAGE_YEARS_MAX})
                    </label>
                    <input
                        type="number"
                        min={MARRIAGE_YEARS_MIN}
                        max={MARRIAGE_YEARS_MAX}
                        step="1"
                        inputMode="numeric"
                        value={data.years_living_together}
                        onChange={(e) =>
                            setData('years_living_together', e.target.value)
                        }
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
            </div>
        </div>
    );

    const renderResidencyFields = () => (
        <div className="border-brand-muted bg-brand-soft space-y-3 rounded-lg border p-4">
            <h4 className="text-brand-deep text-xs font-semibold uppercase">
                Residency Details
            </h4>

            {profileLoading && (
                <p className="text-brand-deep text-xs">
                    Loading the linked resident's details…
                </p>
            )}

            {profileError && (
                <div
                    className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
                    role="alert"
                >
                    The resident record could not be loaded. The name and purok
                    on this certificate come from the resident record, so the
                    certificate can only be issued against a linked resident.
                </div>
            )}

            {data.resident_id.trim() === '' && (
                <div
                    className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
                    role="alert"
                >
                    This certificate names the resident from the resident
                    record. Scan the resident's QR code to link the resident
                    before issuing it.
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label className="text-ink-muted mb-1 block text-xs font-semibold">
                        Years of Residency ({RESIDENCY_YEARS_MIN}-
                        {RESIDENCY_YEARS_MAX})
                    </label>
                    <input
                        type="number"
                        min={RESIDENCY_YEARS_MIN}
                        max={RESIDENCY_YEARS_MAX}
                        step="1"
                        inputMode="numeric"
                        value={data.years_of_residency}
                        onChange={(e) =>
                            setData('years_of_residency', e.target.value)
                        }
                        required
                        className="w-full rounded-lg border px-3 py-2 text-sm"
                    />
                </div>
            </div>

            <p className="text-ink-muted text-xs">
                The name and purok are taken from the linked resident record.
                The number of years is recorded on the certificate only.
            </p>
        </div>
    );

    const renderDocumentPreview = () => {
        if (
            [
                'Business Clearance',
                'Barangay Certification',
                'Sicsican Indigency',
                'Sicsican Clearance',
            ].includes(data.certificate_type)
        )
            return (
                <SicsicanCertificatePreview
                    type={data.certificate_type}
                    name={data.resident_name}
                    purok={data.purok}
                    purpose={data.purpose}
                    years={String(data.years_of_residency)}
                    businessName={data.business_name}
                    businessAddress={data.business_address}
                    captain={currentCaptain}
                    reference={data.control_no}
                    sex={data.sex}
                    officerName={data.signatory_name}
                />
            );
        if (data.certificate_type === DELAYED_PSA_TYPE) {
            const residentName =
                data.resident_name.trim().toUpperCase() ||
                '___________________';
            const purok =
                data.purok.trim().replace(/^purok\s+/i, '') || '__________';
            const birthDate = data.date_of_birth
                ? new Date(`${data.date_of_birth}T00:00:00`)
                      .toLocaleDateString('en-US', {
                          month: 'long',
                          day: 'numeric',
                          year: 'numeric',
                      })
                      .toUpperCase()
                : '__________';
            const residencyPeriod = data.residency_start_year.trim()
                ? `${data.residency_start_year.trim()} up to present`
                : '__________ up to present';

            return (
                <div className="certificate-copy certificate-delayed-psa-copy text-left">
                    <p className="psa-salutation">TO WHOM IT MAY CONCERN;</p>
                    <p className="psa-introduction">
                        This is to certify that the person whose{' '}
                        <strong>name, photo, signature/thumbmark</strong>{' '}
                        appears herein is bona fide resident of{' '}
                        <strong>Purok {purok}</strong>, Barangay San Jose,
                        Puerto Princesa City, Palawan.
                    </p>
                    <div
                        className="psa-photo-box"
                        aria-label="Resident photo box"
                    />
                    <div className="psa-person-details">
                        <p>NAME: {residentName}</p>
                        <p>SEX: {data.sex || '__________'}</p>
                        <p>
                            NATIONALITY:{' '}
                            {data.nationality.toUpperCase() || '__________'}
                        </p>
                        <p>BIRTHDAY: {birthDate}</p>
                        <p>
                            BIRTH PLACE:{' '}
                            {data.birth_place.toUpperCase() || '__________'}
                        </p>
                        <p>
                            BARANGAY ADDRESS: PUROK {purok.toUpperCase()},
                            BGY.SAN JOSE PPC
                        </p>
                        <p>
                            FULL NAME OF THE FATHER;{' '}
                            {data.father_name.toUpperCase() ||
                                '___________________'}
                        </p>
                        <p>
                            MAIDEN NAME OF THE MOTHER:{' '}
                            {data.mother_maiden_name.toUpperCase() ||
                                '___________________'}
                        </p>
                        <p>
                            DATE AND PLACE OF MARRIAGE OF PARENTS:{' '}
                            {data.parents_marriage_details.toUpperCase() ||
                                '___________________'}
                        </p>
                    </div>
                    <p className="psa-residency">
                        This is to certify further that the person named above
                        has been a resident of this Barangay{' '}
                        <span className="psa-period">
                            from <strong>{residencyPeriod}.</strong>
                        </span>
                    </p>
                    <p className="psa-purpose">
                        This certification is issued upon the request of{' '}
                        <strong>
                            <u>the above-named person</u>
                        </strong>{' '}
                        for the purpose of{' '}
                        <strong>{DELAYED_PSA_PURPOSE}.</strong>
                    </p>
                    <div className="psa-resident-signature">
                        <p>
                            <strong>
                                <u>{residentName}</u>
                            </strong>
                        </p>
                        <p>Name and signature/thumbmark of the resident</p>
                    </div>
                    <p className="psa-issue-date">
                        Issued on this <strong>{formatIssueDate()}</strong> at
                        Barangay Hall, Barangay San Jose, City of Puerto
                        Princesa.
                    </p>
                    <CaptainSignature />
                    <div className="certificate-authority">
                        <p>By the Authority of the Punong Barangay,</p>
                        <div>
                            <p className="font-semibold">
                                {data.signatory_name.toUpperCase() ||
                                    '___________________'}
                            </p>
                            <p>Officer on duty</p>
                        </div>
                    </div>
                    <p className="certificate-note">
                        Note: This Certification is valid only for Three (3)
                        Months from the day this was issued.
                    </p>
                    <p className="certificate-note">
                        Do not accept if a photocopy of this Certification is
                        not a Certified true Copy, with erasures or Alterations.
                    </p>
                </div>
            );
        }

        if (data.certificate_type === MARRIAGE_TYPE) {
            const residentName =
                data.resident_name.trim().toUpperCase() ||
                '___________________';
            const residentAge = calculateAge(data.date_of_birth);
            const partnerName =
                data.partner_full_name.trim().toUpperCase() ||
                '___________________';
            const partnerAge = parseWholeNumber(data.partner_age);
            const purokName = data.purok.trim().toUpperCase();
            const purok =
                purokName !== '' ? `PUROK ${purokName}` : '__________';
            const yearsLivingTogether = parseWholeNumber(
                data.years_living_together,
            );

            return (
                <div className="certificate-copy text-left">
                    <p>To Whom It May Concern:</p>

                    <p className="mt-4 text-justify leading-relaxed">
                        This is to certify that{' '}
                        <strong className="underline">{residentName}</strong>,{' '}
                        {residentAge !== null ? residentAge : '____'} and{' '}
                        <strong className="underline">{partnerName}</strong>,{' '}
                        {partnerAge !== null ? partnerAge : '____'}, both
                        resident of {purok}, Barangay San Jose, City of Puerto
                        Princesa.
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        That the above mentioned individuals are living together
                        for{' '}
                        {yearsLivingTogether !== null
                            ? yearsLivingTogether
                            : '____'}
                        .
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        This certification is being issued upon the request of{' '}
                        <strong className="underline">{residentName}</strong>{' '}
                        for {MARRIAGE_PURPOSE}.
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        Issued on this {formatIssueDate()} at Barangay Hall,
                        Barangay San Jose, City of Puerto Princesa.
                    </p>

                    <CaptainSignature />

                    <div className="certificate-authority">
                        <p className="text-sm">
                            By the Authority of the Punong Barangay,
                        </p>
                        <div className="mt-6 text-right">
                            <p className="text-sm font-semibold">
                                {data.signatory_name || '___________________'}
                            </p>
                            <p className="text-xs italic">Officer on duty</p>
                        </div>
                    </div>

                    <p className="certificate-note">
                        Note: This Certification is valid only for Three (3)
                        Months from the day this was issued.
                    </p>
                    <p className="certificate-note">
                        Do not accept if a photocopy of this Certification is
                        not a Certified true Copy, with erasures or Alterations.
                    </p>
                </div>
            );
        }

        if (data.certificate_type === RESIDENCY_TYPE) {
            const residentName =
                data.resident_name.trim().toUpperCase() ||
                '___________________';
            const purokName = data.purok.trim().toUpperCase();
            const purok =
                purokName !== ''
                    ? /^purok\b/i.test(purokName)
                        ? purokName
                        : `Purok ${data.purok.trim()}`
                    : '__________';
            const yearsOfResidency = parseWholeNumber(data.years_of_residency);

            return (
                <div className="certificate-copy certificate-residency-copy text-left">
                    <p className="residency-intro">This is to certify that</p>
                    <p className="residency-name font-semibold underline">
                        {residentName}
                    </p>
                    <p className="residency-bona-fide">
                        A bona fide resident of
                    </p>
                    <p className="residency-purok font-semibold underline">
                        {purok}
                    </p>
                    <p className="residency-address font-semibold">
                        Brgy. San Jose, Puerto Princesa City.
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        That the above-mentioned individual is a law abiding
                        citizen, with good moral character and has not been
                        convicted nor involved in any unlawful activity.
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        This further certifies that{' '}
                        <u>
                            {data.resident_name.trim() || '___________________'}
                        </u>
                        , is a resident of this barangay
                        <br />
                        for{' '}
                        <span className="residency-duration">
                            {yearsOfResidency !== null
                                ? yearsOfResidency
                                : '____'}{' '}
                            years
                        </span>
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        Issued this {formatIssueDate()} at the Barangay Hall of
                        Barangay San Jose, Puerto Princesa City.
                    </p>

                    <div className="certificate-purpose">
                        <span className="font-semibold text-blue-800 uppercase">
                            Purpose:{' '}
                        </span>
                        <strong>
                            <u>{RESIDENCY_PURPOSE}</u>
                        </strong>
                    </div>

                    <CaptainSignature />

                    <div className="certificate-authority">
                        <p className="text-sm">
                            By the Authority of the Punong Barangay,
                        </p>
                        <div className="mt-6 text-right">
                            <p className="text-sm font-semibold">
                                {data.signatory_name || '___________________'}
                            </p>
                            <p className="text-xs italic">Officer on duty</p>
                        </div>
                    </div>

                    <p className="certificate-note">
                        Note: This Certification is valid only for Three (3)
                        Months from the day this was issued.
                    </p>
                    <p className="certificate-note">
                        Do not accept if a photocopy of this Certification is
                        not a Certified true Copy, with erasures or Alterations.
                    </p>
                </div>
            );
        }

        if (data.certificate_type === 'Tricycle') {
            const owner =
                data.resident_name.trim().toUpperCase() ||
                '___________________';
            const purok =
                data.purok
                    .trim()
                    .replace(/^purok\s+/i, '')
                    .toUpperCase() || '__________';
            const permitYear = new Date().getFullYear();
            return (
                <div className="certificate-copy certificate-tricycle-copy">
                    <div className="tricycle-identity">
                        <p>This is to certify that</p>
                        <p className="tricycle-owner">
                            <strong>
                                <u>{owner}</u>
                            </strong>
                        </p>
                        <p className="tricycle-driver">
                            <strong>
                                <em>Operator /Driver of</em>
                            </strong>
                        </p>
                        <p>
                            <strong>
                                <u>
                                    ONE(1)UNIT TRICYCLE(FRANCHISE #
                                    {data.franchise_no.toUpperCase() ||
                                        '_______'}
                                    )
                                </u>
                            </strong>
                        </p>
                        <p>With a Business/Trade name</p>
                        <p>
                            <strong>
                                <u>
                                    {data.business_name.toUpperCase() ||
                                        '___________________'}
                                </u>
                            </strong>
                        </p>
                        <p>is lawfully operating at</p>
                        <p>
                            <strong>
                                <u>
                                    {data.business_address.toUpperCase() ||
                                        '___________________'}
                                </u>
                            </strong>
                        </p>
                        <p>Operator’s Address</p>
                        <p>
                            <strong>
                                <u>PUROK {purok}</u>
                            </strong>
                        </p>
                        <p>BARANGAY SAN JOSE PUERTO PRINCESA CITY</p>
                    </div>
                    <div className="tricycle-conditions-box">
                        <p>
                            <strong>AS OWNER/PROPRIETOR/OPERATOR</strong> of the
                            above-mentioned business, I agree to abide with the
                            following conditions:
                        </p>
                        <ol>
                            <li>
                                That my business shall not cause any public
                                disturbance.
                            </li>
                            <li>
                                That my business shall not exhibit or display
                                any picture or advertisement that shows indecent
                                or immoral acts.
                            </li>
                            <li>
                                That my business shall not constitute health
                                hazard/s to the residents and
                            </li>
                            <li>
                                That <strong>“Oplan Linis”</strong> and{' '}
                                <strong>“Republic Act 9003”</strong> will be
                                observed continuously around the premises of the
                                establishment.
                            </li>
                        </ol>
                        <div className="tricycle-owner-signature">
                            <p>
                                <strong>
                                    <u>{owner}</u>
                                </strong>
                            </p>
                            <p>
                                <strong>
                                    <em>Owner/Operator</em>
                                </strong>
                            </p>
                        </div>
                    </div>
                    <div className="tricycle-purpose">
                        PURPOSE:{' '}
                        <strong>
                            {data.purpose ||
                                `Application/Renewal of Mayor’s Permit for ${permitYear}`}
                        </strong>
                    </div>
                    <p className="tricycle-issued">
                        Issued on this <strong>{formatIssueDate()}</strong> at
                        Barangay Hall, Barangay San Jose, City of Puerto
                        Princesa.
                    </p>
                    <CaptainSignature />
                    <div className="tricycle-payment">
                        <p>
                            CONTROL NO.:{' '}
                            <u>{data.control_no || '____________'}</u>
                        </p>
                        {previewPaymentConfirmed && (
                            <p>
                                OR NUMBER:{' '}
                                <u>{previewPayment?.orNumber}</u>
                            </p>
                        )}
                        <p>
                            DATE: <u>{previewPaymentDate}</u>
                        </p>
                        {previewPaymentConfirmed && (
                            <p>
                                AMOUNT PD.: <u>₱ {previewPaymentAmount}</u>
                            </p>
                        )}
                    </div>
                    <div className="certificate-authority">
                        <p>By the Authority of the Punong Barangay,</p>
                        <div>
                            <p className="font-semibold">
                                {data.signatory_name.toUpperCase() ||
                                    '___________________'}
                            </p>
                            <p>Officer on duty</p>
                        </div>
                    </div>
                    <p className="certificate-note">
                        Note: This Certification is valid only until December
                        31, {permitYear}.
                    </p>
                    <p className="certificate-note">
                        Do not accept if a photocopy of this Certification is
                        not a Certified true Copy, with erasures or Alterations.
                    </p>
                </div>
            );
        }

        if (data.certificate_type === 'Sari-sari Store') {
            const owner =
                data.resident_name.trim().toUpperCase() ||
                '___________________';
            const purok =
                data.purok
                    .trim()
                    .replace(/^purok\s+/i, '')
                    .toUpperCase() || '__________';
            const permitYear = new Date().getFullYear();
            return (
                <div className="certificate-copy certificate-tricycle-copy certificate-store-copy">
                    <div className="tricycle-identity">
                        <p>This is to certify that</p>
                        <p className="tricycle-owner">
                            <strong>
                                <u>{owner}</u>
                            </strong>
                        </p>
                        <p className="tricycle-driver">
                            <strong>
                                <em>Operator/Owner</em>
                            </strong>
                        </p>
                        <p>
                            <strong>
                                <u>
                                    {data.business_type.toUpperCase() ||
                                        '___________________'}
                                </u>
                            </strong>
                        </p>
                        <p className="tricycle-driver">
                            <strong>
                                <em>(Type of Business)</em>
                            </strong>
                        </p>
                        <p>With a Business/Trade name</p>
                        <p>
                            <strong>
                                <u>
                                    {data.business_name.toUpperCase() ||
                                        '___________________'}
                                </u>
                            </strong>
                        </p>
                        <p className="tricycle-driver">
                            <strong>
                                <em>(Name of Business)</em>
                            </strong>
                        </p>
                        <p>
                            <em>is lawfully operating at</em>
                        </p>
                        <p>
                            <strong>
                                <u>
                                    {data.business_address.toUpperCase() ||
                                        `PUROK ${purok}`}
                                </u>
                            </strong>
                        </p>
                        <p>BARANGAY SAN JOSE PUERTO PRINCESA CITY</p>
                    </div>
                    <div className="tricycle-conditions-box">
                        <p>
                            <strong>AS OWNER/PROPRIETOR/OPERATOR</strong> of the
                            above-mentioned business, I agree to abide with the
                            following conditions:
                        </p>
                        <ol>
                            <li>
                                That my business shall not cause any public
                                disturbance.
                            </li>
                            <li>
                                That my business shall not exhibit or display
                                any picture or advertisement that shows indecent
                                or immoral acts.
                            </li>
                            <li>
                                That my business shall not constitute health
                                hazard/s to the residents and
                            </li>
                            <li>
                                That <strong>“Oplan Linis”</strong> and{' '}
                                <strong>“Republic Act 9003”</strong> will be
                                observed continuously around the premises of the
                                establishment.
                            </li>
                        </ol>
                        <div className="tricycle-owner-signature">
                            <p>
                                <strong>
                                    <u>{owner}</u>
                                </strong>
                            </p>
                            <p>
                                <strong>
                                    <em>Owner/Operator</em>
                                </strong>
                            </p>
                        </div>
                    </div>
                    <div className="tricycle-purpose">
                        PURPOSE:{' '}
                        <strong>
                            {data.purpose ||
                                `Application/Renewal of Mayor’s Permit for ${permitYear}`}
                        </strong>
                    </div>
                    <p className="tricycle-issued">
                        Issued on this <strong>{formatIssueDate()}</strong> at
                        Barangay Hall, Barangay San Jose, City of Puerto
                        Princesa.
                    </p>
                    <CaptainSignature />
                    <div className="tricycle-payment">
                        <p>
                            CONTROL NO.:{' '}
                            <u>{data.control_no || '____________'}</u>
                        </p>
                        {previewPaymentConfirmed && (
                            <p>
                                OR NUMBER:{' '}
                                <u>{previewPayment?.orNumber}</u>
                            </p>
                        )}
                        <p>
                            DATE: <u>{previewPaymentDate}</u>
                        </p>
                        {previewPaymentConfirmed && (
                            <p>
                                AMOUNT PD.: <u>₱ {previewPaymentAmount}</u>
                            </p>
                        )}
                    </div>
                    <div className="certificate-authority">
                        <p>By the Authority of the Punong Barangay,</p>
                        <div>
                            <p className="font-semibold">
                                {data.signatory_name.toUpperCase() ||
                                    '___________________'}
                            </p>
                            <p>Officer on duty</p>
                        </div>
                    </div>
                    <p className="certificate-note">
                        Note: This Certification is valid only until December
                        31, {permitYear}.
                    </p>
                    <p className="certificate-note">
                        Do not accept if a photocopy of this Certification is
                        not a Certified true Copy, with erasures or Alterations.
                    </p>
                </div>
            );
        }

        if (data.certificate_type === 'Scholarship Certificate') {
            return (
                <div className="certificate-copy certificate-scholarship-copy text-left">
                    <p className="mt-4 text-justify leading-relaxed">
                        This is to certify that{' '}
                        <strong className="underline">
                            {data.resident_name.toUpperCase() ||
                                '___________________'}
                        </strong>
                        , is a resident of{' '}
                        <strong className="underline">
                            {data.purok.toUpperCase() || '__________'}
                        </strong>{' '}
                        Barangay San Jose, City of Puerto Princesa. A{' '}
                        <strong>
                            {data.school_institution.toUpperCase() ||
                                '___________________'}
                        </strong>
                        .
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        This further certifies that he/she is a child of{' '}
                        <strong className="underline">
                            {data.father_name.toUpperCase() ||
                                '___________________'}
                        </strong>{' '}
                        (
                        <em className="font-semibold">
                            {data.father_occupation.toUpperCase() ||
                                '____________'}
                        </em>
                        ){' '}
                        <strong>
                            <em>
                                With Monthly Income (
                                {data.father_monthly_income || '__________'})
                                and
                            </em>
                        </strong>{' '}
                        <strong className="underline">
                            {data.mother_name.toUpperCase() ||
                                '___________________'}
                        </strong>{' '}
                        (
                        <em className="font-semibold">
                            {data.mother_occupation.toUpperCase() ||
                                '____________'}
                        </em>
                        ) who&lsquo;s monthly family income does not exceed to
                        the government&rsquo;s stipulated poverty threshold
                        level.{' '}
                        <strong>
                            Thus, is exempted from filing income tax.
                        </strong>
                    </p>

                    <p className="certificate-indigent-statement font-semibold">
                        THIS FURTHER CERTIFIES THAT THEY BELONG TO THE INDIGENT
                        FAMILY.
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        This certification is issued for the authentication of
                        the above-named person for declaration of his/her
                        residency and family income status./ for{' '}
                        <strong>
                            <em className="font-semibold">
                                <u>
                                    {data.purpose.toUpperCase() ||
                                        '___________________'}
                                </u>
                            </em>
                        </strong>
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        Issued on this <strong>{formatIssueDate()}</strong> at
                        Barangay Hall, Barangay San Jose, City of Puerto
                        Princesa.
                    </p>

                    <CaptainSignature />

                    <div className="certificate-authority">
                        <p className="text-sm">
                            By the Authority of the Punong Barangay,
                        </p>
                        <div className="certificate-signature">
                            <p className="text-sm font-semibold">
                                {data.signatory_name || '___________________'}
                            </p>
                            <p className="text-xs italic">Officer on duty</p>
                        </div>
                    </div>

                    <p className="certificate-note">
                        Note: This Certification is valid only for Three (3)
                        Months from the day this was issued.
                    </p>
                    <p className="certificate-note">
                        Do not accept if a photocopy of this Certification is
                        not a Certified true Copy, with erasures or Alterations.
                    </p>
                </div>
            );
        }

        if (data.certificate_type === 'Indigency') {
            return (
                <div className="certificate-copy text-left">
                    <p className="mt-4 text-justify leading-relaxed">
                        This is to certify that{' '}
                        <strong className="underline">
                            {data.resident_name.toUpperCase() ||
                                '___________________'}
                        </strong>
                        , is a bonafide resident of {data.purok || '__________'}{' '}
                        Barangay San Jose, City of Puerto Princesa. That she/he
                        belongs to the{' '}
                        <strong>
                            <em>indigent family</em>
                        </strong>
                        . That their Family&rsquo;s Monthly Income is not
                        sufficient for their other Needs.
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        This certification is being issued upon the request of
                        <strong>
                            <em className="underline">
                                the above-named person
                            </em>
                        </strong>{' '}
                        for the purpose of{' '}
                        <strong>
                            <em className="underline">
                                {data.purpose.toUpperCase() ||
                                    '___________________'}
                            </em>
                        </strong>
                        .
                    </p>

                    <p className="mt-4 text-justify leading-relaxed">
                        Issued on this <strong>{formatIssueDate()}</strong> at
                        Barangay Hall, Barangay San Jose, City of Puerto
                        Princesa.
                    </p>

                    <CaptainSignature />

                    <div className="certificate-authority">
                        <p className="text-sm">
                            By the Authority of the Punong Barangay,
                        </p>
                        <div className="certificate-signature">
                            <p className="text-sm font-semibold">
                                {data.signatory_name || '___________________'}
                            </p>
                            <p className="text-xs italic">Officer on duty</p>
                        </div>
                    </div>

                    <p className="certificate-note">
                        Note: This Certification is valid only for Three (3)
                        Months from the day this was issued.
                    </p>
                    <p className="certificate-note">
                        Do not accept if a photocopy of this Certification is
                        not a Certified true Copy, with erasures or Alterations.
                    </p>
                </div>
            );
        }

        return (
            <div className="certificate-copy text-left">
                <p>TO WHOM IT MAY CONCERN:</p>
                <p className="mt-4 text-justify leading-relaxed">
                    This is to certify that{' '}
                    <strong className="underline">
                        {data.resident_name.toUpperCase() ||
                            '___________________'}
                    </strong>{' '}
                    is a bona fide resident of Purok{' '}
                    {data.purok || '___________'}, Barangay San Jose, Puerto
                    Princesa City.
                </p>
                <p className="mt-4 text-justify leading-relaxed">
                    This certification is being issued upon the request of the
                    above-named person for whatever legal purpose it may serve.
                </p>

                <div className="certificate-purpose">
                    <span className="font-semibold text-blue-800 uppercase">
                        Purpose:{' '}
                    </span>
                    {data.purpose.toUpperCase() || '___________________'}
                </div>

                <p className="text-justify">
                    Issued on this <strong>{formatIssueDate()}</strong> at
                    Barangay Hall, Barangay San Jose, City of Puerto Princesa.
                </p>
                <CaptainSignature />
                <div className="certificate-authority">
                    <p>By the Authority of the Punong Barangay,</p>
                    <div>
                        <p className="font-semibold">
                            {data.signatory_name || '___________________'}
                        </p>
                        <p>Officer on duty</p>
                    </div>
                </div>
                <p className="certificate-note">
                    Note: This Certification is valid only for Three (3) Months
                    from the day this was issued.
                </p>
                <p className="certificate-note">
                    Do not accept if a photocopy of this Certification is not a
                    Certified true Copy, with erasures or Alterations.
                </p>
            </div>
        );
    };

    return (
        <ClerkLayout user={auth.user} active="certificates">
            <Head title="Certificate Issuance" />

            <div className="mx-auto max-w-7xl space-y-6">
                <div className="flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-center">
                    <div>
                        <h1 className="text-ink-strong text-xl font-semibold md:text-2xl">
                            Certificate Issuance
                        </h1>
                    </div>
                    <button
                        onClick={() => {
                            setModalMode('qr');
                            setIsModalOpen(true);
                            setFormStep(1);
                            setPreviewPayment(null);
                            setScanError(null);
                            if (!generationOutcomeUnknownRef.current) {
                                setGenerationError(null);
                            }
                            setResidentSource('none');
                            setLastScannedToken(null);
                            reset();
                            setData('control_no', '');
                        }}
                        className="bg-brand shadow-card hover:bg-brand-deep rounded-lg px-4 py-2 text-sm font-medium text-white transition-colors"
                    >
                        + Issue New Certificate
                    </button>
                </div>

                {/* CERTIFICATE MANAGEMENT */}
                <div className="shadow-card rounded-lg border border-[#c2cbd4] bg-white">
                    <div className="bg-canvas flex border-b border-[#c2cbd4]">
                        {(
                            [
                                ['requests', 'Requests'],
                                ['issued', 'Issued / Completed'],
                                ['all', 'All Records'],
                            ] as [CertificateTab, string][]
                        ).map(([tab, label]) => (
                            <button
                                key={tab}
                                type="button"
                                onClick={() => setActiveTab(tab)}
                                className={`border-b-2 px-4 py-3 text-sm font-medium transition-colors ${
                                    activeTab === tab
                                        ? 'border-brand text-brand bg-white'
                                        : 'hover:text-ink border-transparent text-[#6e747c]'
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    {/* SEARCH & FILTER BAR */}
                    <div className="flex flex-col gap-3 border-b border-[#c2cbd4] p-4 sm:flex-row sm:items-center">
                        <div className="relative flex-1">
                            <span
                                className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-[#6e747c]"
                                aria-hidden="true"
                            >
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    viewBox="0 0 20 20"
                                    fill="currentColor"
                                    className="h-4 w-4"
                                >
                                    <path
                                        fillRule="evenodd"
                                        d="M9 3.5a5.5 5.5 0 1 0 3.4 9.83l3.63 3.63a.75.75 0 1 0 1.06-1.06l-3.63-3.63A5.5 5.5 0 0 0 9 3.5Zm-4 5.5a4 4 0 1 1 8 0 4 4 0 0 1-8 0Z"
                                        clipRule="evenodd"
                                    />
                                </svg>
                            </span>
                            <input
                                type="text"
                                value={
                                    activeTab === 'issued'
                                        ? issuedSearchQuery
                                        : activeTab === 'all'
                                          ? allSearchQuery
                                          : searchQuery
                                }
                                onChange={(e) =>
                                    activeTab === 'issued'
                                        ? setIssuedSearchQuery(e.target.value)
                                        : activeTab === 'all'
                                          ? setAllSearchQuery(e.target.value)
                                          : setSearchQuery(e.target.value)
                                }
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') applySearch();
                                }}
                                placeholder={
                                    activeTab === 'issued'
                                        ? 'Search resident, resident no., or issuance reference...'
                                        : activeTab === 'all'
                                          ? 'Search all records by resident, resident no., or reference...'
                                          : 'Search resident, resident no., or reference...'
                                }
                                aria-label={
                                    activeTab === 'issued'
                                        ? 'Search certificate issuances'
                                        : activeTab === 'all'
                                          ? 'Search all certificate records'
                                          : 'Search certificate requests'
                                }
                                className="focus:border-brand w-full rounded-lg border border-[#c2cbd4] py-2 pr-3 pl-9 text-sm focus:ring-1 focus:ring-[#3b6fa8] focus:outline-none"
                            />
                        </div>

                        <div className="relative sm:shrink-0">
                            <FilterButton onClick={() => setPopoverOpen(true)} activeCount={activeFilterCount} />

                            <FilterPopup
                                open={popoverOpen}
                                onClose={() => setPopoverOpen(false)}
                                onApply={() => { applyFilters(); setPopoverOpen(false); }}
                                onReset={() => { clearFilters(); setPopoverOpen(false); }}
                                title="Filter Certificate Records"
                                description="Narrow records by status, type, and date range."
                            >
                                        {activeTab === 'issued' ? (
                                            <>
                                                <div>
                                                    <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                        Certificate Type
                                                    </label>
                                                    <select
                                                        value={issuedTypeQuery}
                                                        onChange={(e) =>
                                                            setIssuedTypeQuery(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm"
                                                    >
                                                        <option value="">
                                                            All types
                                                        </option>
                                                        {certificateTypes.map(
                                                            (type) => (
                                                                <option
                                                                    key={
                                                                        type.value
                                                                    }
                                                                    value={
                                                                        type.value
                                                                    }
                                                                >
                                                                    {type.value}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>

                                                {activeTab === 'issued' && (
                                                    <div>
                                                        <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                            Record Type
                                                        </label>
                                                        <select
                                                            value={activeTab}
                                                            onChange={(e) =>
                                                                setActiveTab(
                                                                    e.target
                                                                        .value as CertificateTab,
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm"
                                                        >
                                                            <option value="all">
                                                                All Records
                                                            </option>
                                                            <option value="requests">
                                                                Requests
                                                            </option>
                                                            <option value="issued">
                                                                Issued /
                                                                Completed
                                                            </option>
                                                        </select>
                                                    </div>
                                                )}

                                                <div className="grid grid-cols-2 gap-2">
                                                    <div>
                                                        <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                            From
                                                        </label>
                                                        <input
                                                            type="date"
                                                            value={
                                                                issuedDateFromQuery
                                                            }
                                                            onChange={(e) =>
                                                                setIssuedDateFromQuery(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm"
                                                        />
                                                    </div>
                                                    <div>
                                                        <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                            To
                                                        </label>
                                                        <input
                                                            type="date"
                                                            value={
                                                                issuedDateToQuery
                                                            }
                                                            onChange={(e) =>
                                                                setIssuedDateToQuery(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm"
                                                        />
                                                    </div>
                                                </div>
                                            </>
                                        ) : activeTab === 'all' ? (
                                            <>
                                                <div>
                                                    <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                        Certificate Type
                                                    </label>
                                                    <select
                                                        value={allTypeQuery}
                                                        onChange={(e) =>
                                                            setAllTypeQuery(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm"
                                                    >
                                                        <option value="">
                                                            All types
                                                        </option>
                                                        <optgroup label="Certificate Templates">
                                                            {certificateTypes.map(
                                                                (type) => (
                                                                    <option
                                                                        key={`tpl-${type.value}`}
                                                                        value={
                                                                            type.value
                                                                        }
                                                                    >
                                                                        {
                                                                            type.value
                                                                        }
                                                                    </option>
                                                                ),
                                                            )}
                                                        </optgroup>
                                                        {certificateOptions.length >
                                                            0 && (
                                                            <optgroup label="Barangay Certificates">
                                                                {certificateOptions.map(
                                                                    (
                                                                        option,
                                                                    ) => (
                                                                        <option
                                                                            key={`cert-${option.id}`}
                                                                            value={String(
                                                                                option.id,
                                                                            )}
                                                                        >
                                                                            {
                                                                                option.name
                                                                            }
                                                                        </option>
                                                                    ),
                                                                )}
                                                            </optgroup>
                                                        )}
                                                    </select>
                                                </div>

                                                <div className="grid grid-cols-2 gap-2">
                                                    <div>
                                                        <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                            From
                                                        </label>
                                                        <input
                                                            type="date"
                                                            value={
                                                                allDateFromQuery
                                                            }
                                                            onChange={(e) =>
                                                                setAllDateFromQuery(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm"
                                                        />
                                                    </div>
                                                    <div>
                                                        <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                            To
                                                        </label>
                                                        <input
                                                            type="date"
                                                            value={
                                                                allDateToQuery
                                                            }
                                                            onChange={(e) =>
                                                                setAllDateToQuery(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm"
                                                        />
                                                    </div>
                                                </div>
                                            </>
                                        ) : (
                                            <>
                                                <div>
                                                    <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                        Certificate Type
                                                    </label>
                                                    <select
                                                        value={certificateQuery}
                                                        onChange={(e) =>
                                                            setCertificateQuery(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm"
                                                    >
                                                        <option value="">
                                                            All types
                                                        </option>
                                                        {certificateOptions.map(
                                                            (option) => (
                                                                <option
                                                                    key={
                                                                        option.id
                                                                    }
                                                                    value={String(
                                                                        option.id,
                                                                    )}
                                                                >
                                                                    {
                                                                        option.name
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>

                                                <div>
                                                    <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                        Record Type
                                                    </label>
                                                    <select
                                                        value={activeTab}
                                                        onChange={(e) =>
                                                            setActiveTab(
                                                                e.target
                                                                    .value as CertificateTab,
                                                            )
                                                        }
                                                        className="w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm"
                                                    >
                                                        <option value="all">
                                                            All Records
                                                        </option>
                                                        <option value="requests">
                                                            Requests
                                                        </option>
                                                        <option value="issued">
                                                            Issued / Completed
                                                        </option>
                                                    </select>
                                                </div>

                                                <div>
                                                    <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                        Status
                                                    </label>
                                                    <select
                                                        value={statusQuery}
                                                        onChange={(e) =>
                                                            setStatusQuery(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm"
                                                    >
                                                        <option value="">
                                                            All Statuses
                                                        </option>
                                                        {statuses.map(
                                                            (status) => (
                                                                <option
                                                                    key={status}
                                                                    value={
                                                                        status
                                                                    }
                                                                >
                                                                    {statusLabel(
                                                                        status,
                                                                    )}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>

                                                <div className="grid grid-cols-2 gap-2">
                                                    <div>
                                                        <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                            From
                                                        </label>
                                                        <input
                                                            type="date"
                                                            value={
                                                                dateFromQuery
                                                            }
                                                            onChange={(e) =>
                                                                setDateFromQuery(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm"
                                                        />
                                                    </div>
                                                    <div>
                                                        <label className="mb-1 block text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                            To
                                                        </label>
                                                        <input
                                                            type="date"
                                                            value={dateToQuery}
                                                            onChange={(e) =>
                                                                setDateToQuery(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm"
                                                        />
                                                    </div>
                                                </div>
                                            </>
                                        )}
                            </FilterPopup>
                    </div>
                    </div>

                    {activeFilterCount > 0 && (
                        <div className="flex flex-wrap items-center gap-2 border-b border-[#c2cbd4] px-4 py-2">
                            {activeTab !== 'issued' && activeTab !== 'all' && statusQuery && (
                                <button type="button" onClick={() => { setStatusQuery(''); router.get('/clerk/certificates', { ...currentQuery(), status: '', page: 1 }, { preserveState: true, replace: true }); }} className="inline-flex items-center gap-1 rounded-full bg-brand-soft px-2.5 py-1 text-xs text-brand-deep">Status: {statusQuery} <span aria-hidden>×</span></button>
                            )}
                            {activeTab !== 'issued' && activeTab !== 'all' && certificateQuery && (
                                <button type="button" onClick={() => { setCertificateQuery(''); router.get('/clerk/certificates', { ...currentQuery(), certificate_id: '', page: 1 }, { preserveState: true, replace: true }); }} className="inline-flex items-center gap-1 rounded-full bg-brand-soft px-2.5 py-1 text-xs text-brand-deep">Type: {certificateOptions.find((t) => String(t.id) === String(certificateQuery))?.name ?? certificateQuery} <span aria-hidden>×</span></button>
                            )}
                            {((activeTab === 'requests' && (dateFromQuery || dateToQuery)) || (activeTab === 'issued' && (issuedDateFromQuery || issuedDateToQuery)) || (activeTab === 'all' && (allDateFromQuery || allDateToQuery))) && (
                                <button type="button" onClick={() => {
                                    if (activeTab === 'issued') { setIssuedDateFromQuery(''); setIssuedDateToQuery(''); }
                                    else if (activeTab === 'all') { setAllDateFromQuery(''); setAllDateToQuery(''); }
                                    else { setDateFromQuery(''); setDateToQuery(''); }
                                    router.get('/clerk/certificates', { ...currentQuery(), date_from: '', date_to: '', page: 1 }, { preserveState: true, replace: true });
                                }} className="inline-flex items-center gap-1 rounded-full bg-brand-soft px-2.5 py-1 text-xs text-brand-deep">Date: {(activeTab==='issued'?issuedDateFromQuery:activeTab==='all'?allDateFromQuery:dateFromQuery) || '…'} - {(activeTab==='issued'?issuedDateToQuery:activeTab==='all'?allDateToQuery:dateToQuery) || '…'} <span aria-hidden>×</span></button>
                            )}
                            <button type="button" onClick={clearFilters} className="text-xs font-medium text-brand hover:underline">Clear all</button>
                        </div>
                    )}

                    {activeTab === 'all' && (
                        <div className="border-b border-[#c2cbd4] bg-blue-50 px-4 py-2 text-xs text-blue-800">
                            Combined view of{' '}
                            <span className="font-semibold">requests</span> and{' '}
                            <span className="font-semibold">
                                issued certificates
                            </span>
                            . Each row shows its record type.
                        </div>
                    )}

                    {/* TABLE */}
                    <div className="overflow-x-auto">
                        {activeTab === 'issued' ? (
                            <table className="w-full text-left text-sm">
                                <thead className="bg-canvas text-[10px] tracking-wide text-[#6e747c] uppercase">
                                    <tr>
                                        <th className="px-4 py-3 font-semibold">
                                            Reference
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Resident
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Certificate
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Purok
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Issued
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Issued By
                                        </th>
                                        <th className="px-4 py-3 text-right font-semibold">
                                            Action
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#eef1f5]">
                                    {listLoading ? (
                                        <tr>
                                            <td
                                                colSpan={7}
                                                className="px-4 py-10 text-center text-sm text-[#6e747c]"
                                            >
                                                Loading…
                                            </td>
                                        </tr>
                                    ) : issuances.data.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={7}
                                                className="px-4 py-10 text-center text-sm text-[#6e747c]"
                                            >
                                                {hasFilters
                                                    ? 'No issued certificates match your search or filters.'
                                                    : 'No certificates have been issued yet.'}
                                            </td>
                                        </tr>
                                    ) : (
                                        issuances.data.map((row) => (
                                            <tr
                                                key={row.id}
                                                onClick={() =>
                                                    void openIssuanceDetails(
                                                        row.id,
                                                    )
                                                }
                                                className="hover:bg-surface cursor-pointer"
                                            >
                                                <td className="text-ink-strong px-4 py-3 font-mono text-xs font-medium">
                                                    {row.reference}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <p className="text-ink-strong font-medium">
                                                        {row.resident.name}
                                                    </p>
                                                    <p className="text-xs text-[#6e747c]">
                                                        {row.resident
                                                            .resident_number ??
                                                            '—'}
                                                    </p>
                                                </td>
                                                <td className="text-ink px-4 py-3">
                                                    {row.certificate_type}
                                                </td>
                                                <td className="text-ink-muted px-4 py-3">
                                                    {row.purok ?? '—'}
                                                </td>
                                                <td className="text-ink-muted px-4 py-3">
                                                    {row.issued_at}
                                                </td>
                                                <td className="text-ink-muted px-4 py-3">
                                                    {row.issued_by}
                                                </td>
                                                <td className="px-4 py-3 text-right">
                                                    <button
                                                        type="button"
                                                        onClick={(event) => {
                                                            event.stopPropagation();
                                                            void openIssuanceDetails(
                                                                row.id,
                                                            );
                                                        }}
                                                        className="text-brand hover:bg-surface rounded-lg border border-[#c2cbd4] bg-white px-3 py-1.5 text-xs font-semibold"
                                                    >
                                                        View
                                                    </button>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        ) : activeTab === 'all' ? (
                            <table className="w-full text-left text-sm">
                                <thead className="bg-canvas text-[10px] tracking-wide text-[#6e747c] uppercase">
                                    <tr>
                                        <th className="px-4 py-3 font-semibold">
                                            Type
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Reference
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Resident
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Certificate
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Purok
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Status
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Date
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#eef1f5]">
                                    {listLoading ? (
                                        <tr>
                                            <td
                                                colSpan={7}
                                                className="px-4 py-10 text-center text-sm text-[#6e747c]"
                                            >
                                                Loading…
                                            </td>
                                        </tr>
                                    ) : allRecords.data.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={7}
                                                className="px-4 py-10 text-center text-sm text-[#6e747c]"
                                            >
                                                {hasFilters
                                                    ? 'No records match your search or filters.'
                                                    : 'No certificate records yet.'}
                                            </td>
                                        </tr>
                                    ) : (
                                        allRecords.data.map((row) => (
                                            <tr
                                                key={`${row.record_type}-${row.id}`}
                                                className="hover:bg-surface"
                                            >
                                                <td className="px-4 py-3">
                                                    {row.record_type ===
                                                    'issuance' ? (
                                                        <span className="border-brand-muted bg-brand-soft text-brand-deep inline-flex rounded-full border px-2 py-0.5 text-xs font-semibold">
                                                            Issued
                                                        </span>
                                                    ) : (
                                                        <span className="bg-canvas inline-flex rounded-full border border-[#c2cbd4] px-2 py-0.5 text-xs font-semibold text-[#6e747c]">
                                                            Request
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="text-ink-strong px-4 py-3 font-mono text-xs font-medium">
                                                    {row.reference}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <p className="text-ink-strong font-medium">
                                                        {row.resident.name}
                                                    </p>
                                                    <p className="text-xs text-[#6e747c]">
                                                        {row.resident
                                                            .resident_number ??
                                                            '—'}
                                                    </p>
                                                </td>
                                                <td className="text-ink px-4 py-3">
                                                    {row.certificate}
                                                </td>
                                                <td className="text-ink-muted px-4 py-3">
                                                    {row.purok ?? '—'}
                                                </td>
                                                <td className="px-4 py-3">
                                                    {row.record_type ===
                                                        'issuance' ||
                                                    row.status === null ? (
                                                        <span className="bg-brand-soft text-brand-deep inline-flex rounded-full px-2 py-0.5 text-xs font-semibold">
                                                            Issued
                                                        </span>
                                                    ) : (
                                                        <span
                                                            className={`inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ${STATUS_STYLES[row.status] ?? 'bg-secondary text-ink'}`}
                                                        >
                                                            {statusLabel(row.status)}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="text-ink-muted px-4 py-3">
                                                    {row.occurred_at}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        ) : (
                            <table className="w-full text-left text-sm">
                                <thead className="bg-canvas text-[10px] tracking-wide text-[#6e747c] uppercase">
                                    <tr>
                                        <th className="px-4 py-3 font-semibold">
                                            Reference
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Resident
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Certificate
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Status
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Submitted
                                        </th>
                                        <th className="px-4 py-3 font-semibold">
                                            Action
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#eef1f5]">
                                    {listLoading ? (
                                        <tr>
                                            <td
                                                colSpan={6}
                                                className="px-4 py-10 text-center text-sm text-[#6e747c]"
                                            >
                                                Loading…
                                            </td>
                                        </tr>
                                                    ) : activeRequestRows.length === 0 ? (
                                                        <tr>
                                                            <td
                                                                colSpan={6}
                                                                className="px-4 py-10 text-center text-sm text-[#6e747c]"
                                                            >
                                                                {hasFilters
                                                                    ? 'No active requests match your search or filters.'
                                                                    : 'No certificate requests yet.'}
                                                            </td>
                                                        </tr>
                                                    ) : (
                                                        activeRequestRows.map((row) => (
                                            <tr
                                                key={row.id}
                                                className="hover:bg-surface"
                                            >
                                                <td className="text-ink-strong px-4 py-3 font-mono text-xs font-medium">
                                                    {row.reference}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <p className="text-ink-strong font-medium">
                                                        {row.resident.name}
                                                    </p>
                                                    <p className="text-xs text-[#6e747c]">
                                                        {row.resident
                                                            .resident_number ??
                                                            '—'}
                                                    </p>
                                                </td>
                                                <td className="text-ink px-4 py-3">
                                                    {row.certificate}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span
                                                        className={`inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ${STATUS_STYLES[row.status] ?? 'bg-secondary text-ink'}`}
                                                    >
                                                        {statusLabel(row.status)}
                                                    </span>
                                                </td>
                                                <td className="text-ink-muted px-4 py-3">
                                                    {row.submitted_at}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            openRequestDetails(
                                                                row.id,
                                                            )
                                                        }
                                                        className="text-brand hover:bg-canvas rounded-lg border border-[#c2cbd4] px-2.5 py-1 text-xs font-medium"
                                                    >
                                                        Details
                                                    </button>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        )}
                    </div>

                    {/* PAGINATION */}
                    {(() => {
                        const page =
                            activeTab === 'issued'
                                ? issuances
                                : activeTab === 'all'
                                  ? allRecords
                                  : requests;
                        // Row count is a paginator controller value, not a
                        // generated/printed/released claim about the document.
                        return (
                            <div className="flex flex-col items-center justify-between gap-3 border-t border-[#c2cbd4] px-4 py-3 text-xs text-[#6e747c] sm:flex-row">
                                <span>
                                    {page.total === 0
                                        ? 'No records'
                                        : `Showing ${page.from}–${page.to} of ${page.total}`}
                                </span>
                                <div className="flex items-center gap-3">
                                    <label className="flex items-center gap-1.5">
                                        <span>Rows per page</span>
                                        <select
                                            value={
                                                activeTab === 'issued'
                                                    ? issuedFilters.per_page
                                                    : filters.per_page
                                            }
                                            onChange={(e) =>
                                                changePerPage(
                                                    Number(e.target.value),
                                                )
                                            }
                                            className="text-ink rounded-lg border border-[#c2cbd4] bg-white px-2 py-1 text-xs"
                                        >
                                            {[10, 25, 50].map((size) => (
                                                <option key={size} value={size}>
                                                    {size}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                    <div className="flex items-center gap-2">
                                        <button
                                            type="button"
                                            disabled={!page.prev_page_url}
                                            onClick={() =>
                                                goToPage(page.prev_page_url)
                                            }
                                            className="text-ink rounded-lg border px-3 py-1.5 font-medium disabled:opacity-40"
                                        >
                                            Previous
                                        </button>
                                        <span>
                                            Page {page.current_page} of{' '}
                                            {page.last_page}
                                        </span>
                                        <button
                                            type="button"
                                            disabled={!page.next_page_url}
                                            onClick={() =>
                                                goToPage(page.next_page_url)
                                            }
                                            className="text-ink rounded-lg border px-3 py-1.5 font-medium disabled:opacity-40"
                                        >
                                            Next
                                        </button>
                                    </div>
                                </div>
                            </div>
                        );
                    })()}
                </div>

                {/* MODAL */}
                {isModalOpen && (
                    <>
                        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                            <div
                                className={`flex max-h-[92vh] ${formStep === 2 ? 'w-[calc(100vw-2rem)] max-w-6xl' : 'w-[calc(100vw-2rem)] max-w-7xl'} flex-col overflow-hidden rounded-lg bg-white shadow-xl`}
                            >
                                <div className="bg-brand flex shrink-0 items-center justify-between px-5 py-3 text-white">
                                    <h3 className="text-lg font-semibold text-white">
                                        {formStep === 1
                                            ? 'Issue New Certificate'
                                            : 'Full-Design Certificate Preview'}
                                    </h3>
                                    <button
                                        onClick={() => {
                                            setIsModalOpen(false);
                                            setScanError(null);
                                        }}
                                        className="text-xl font-semibold text-white/80 hover:text-white"
                                    >
                                        &times;
                                    </button>
                                </div>

                                <div className="min-h-0 flex-1 overflow-y-auto">
                                    {formStep === 1 ? (
                                        /* STEP 1: FORM ENTRY */
                                        <>
                                            <div className="bg-canvas flex border-b">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        switchMode('qr')
                                                    }
                                                    className={`flex-1 border-b-2 py-3 text-sm font-medium ${modalMode === 'qr' ? 'border-brand text-brand bg-white' : 'text-ink-muted border-transparent'}`}
                                                >
                                                    Scan QR
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        switchMode('manual')
                                                    }
                                                    className={`flex-1 border-b-2 py-3 text-sm font-medium ${modalMode === 'manual' ? 'border-brand text-brand bg-white' : 'text-ink-muted border-transparent'}`}
                                                >
                                                    Manual Entry
                                                </button>
                                            </div>

                                            <form
                                                onSubmit={handleProceedToReview}
                                                className="grid grid-cols-1 gap-5 p-4 sm:p-5 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]"
                                            >
                                                <div className="min-w-0 space-y-4 lg:max-h-[calc(92vh-11rem)] lg:overflow-y-auto lg:pr-4">
                                                    <div className="rounded-lg border bg-white p-3"><p className="text-xs font-semibold uppercase tracking-wide text-brand">Resident Information</p></div>
                                                    {modalMode === 'qr' ? (
                                                        <div className="space-y-4">
                                                            <div className="border-line bg-canvas rounded-lg border-2 border-dashed px-4 py-6">
                                                                <p className="text-ink-muted mb-1 text-center text-sm">
                                                                    Point the
                                                                    handheld 2D
                                                                    QR scanner
                                                                    at the
                                                                    resident's
                                                                    KaBarangay
                                                                    QR code. The
                                                                    scanner
                                                                    enters the
                                                                    code
                                                                    automatically.
                                                                </p>
                                                                <p className="text-ink-muted mb-3 text-center text-xs">
                                                                    Scan the QR
                                                                    code — do
                                                                    not type or
                                                                    paste into
                                                                    this field.
                                                                </p>
                                                                <QrScanInput
                                                                    onScanned={
                                                                        handleQRCodeScanned
                                                                    }
                                                                    onEmpty={
                                                                        handleEmptyScan
                                                                    }
                                                                    loading={
                                                                        scanLoading
                                                                    }
                                                                    focusSignal={
                                                                        qrFocusSignal
                                                                    }
                                                                />
                                                            </div>

                                                            {scanError && (
                                                                <div
                                                                    className="flex items-center justify-between gap-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"
                                                                    role="alert"
                                                                >
                                                                    <span>
                                                                        {
                                                                            scanError
                                                                        }
                                                                    </span>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => {
                                                                            setScanError(
                                                                                null,
                                                                            );
                                                                            setQrFocusSignal(
                                                                                (
                                                                                    signal,
                                                                                ) =>
                                                                                    signal +
                                                                                    1,
                                                                            );
                                                                        }}
                                                                        className="shrink-0 rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-medium text-red-700 hover:bg-red-100"
                                                                    >
                                                                        Try
                                                                        again
                                                                    </button>
                                                                </div>
                                                            )}

                                                            {residentSource ===
                                                                'qr' &&
                                                                data.resident_name !==
                                                                    '' && (
                                                                    <div className="border-brand-muted bg-brand-soft text-brand-deep rounded-lg border px-3 py-3 text-sm">
                                                                        <div className="flex items-center justify-between gap-3">
                                                                            <div>
                                                                                <span className="bg-brand inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold text-white">
                                                                                    QR
                                                                                    VERIFIED
                                                                                </span>
                                                                                <p className="mt-1 font-semibold">
                                                                                    {
                                                                                        data.resident_name
                                                                                    }
                                                                                </p>
                                                                                <p className="text-brand-deep text-xs">
                                                                                    Resident
                                                                                    ID:{' '}
                                                                                    {
                                                                                        data.resident_id
                                                                                    }
                                                                                </p>
                                                                            </div>
                                                                            <button
                                                                                type="button"
                                                                                onClick={() => {
                                                                                    setScanError(
                                                                                        null,
                                                                                    );
                                                                                    clearResidentIdentity();
                                                                                    setQrFocusSignal(
                                                                                        (
                                                                                            signal,
                                                                                        ) =>
                                                                                            signal +
                                                                                            1,
                                                                                    );
                                                                                }}
                                                                                className="border-brand-muted text-brand-deep hover:bg-brand-soft shrink-0 rounded-lg border bg-white px-3 py-1.5 text-xs font-medium"
                                                                            >
                                                                                {
                                                                                    'Scan another'
                                                                                }
                                                                            </button>
                                                                        </div>
                                                                    </div>
                                                                )}

                                                            <div className="grid grid-cols-2 gap-4">
                                                                {/* The Residency template prints no control number,
                                                            so the field is not shown for that certificate
                                                            type. */}
                                                                {data.certificate_type !==
                                                                    RESIDENCY_TYPE && (
                                                                    <div>
                                                                        <label className="text-ink-muted mb-1 block text-xs font-semibold uppercase">
                                                                            Control
                                                                            No.
                                                                        </label>
                                                                        <input
                                                                            type="text"
                                                                            value={
                                                                                data.control_no
                                                                            }
                                                                            readOnly
                                                                            className="bg-secondary w-full rounded-lg border px-3 py-2 text-sm"
                                                                        />
                                                                    </div>
                                                                )}
                                                                <div>
                                                                    <label className="text-ink-muted mb-1 block text-xs font-semibold uppercase">
                                                                        Resident
                                                                        Name
                                                                    </label>
                                                                    <input
                                                                        type="text"
                                                                        value={
                                                                            data.resident_name
                                                                        }
                                                                        readOnly
                                                                        placeholder="Scan a resident QR code to fill this"
                                                                        className="bg-secondary w-full rounded-lg border px-3 py-2 text-sm"
                                                                    />
                                                                </div>
                                                            </div>

                                                            <div className="rounded-lg border bg-white p-3"><p className="text-xs font-semibold uppercase tracking-wide text-brand">Certificate Details</p></div>
                                                            <div>
                                                                <label className="text-ink-muted mb-1 block text-xs font-semibold uppercase">
                                                                    Certificate
                                                                    Type
                                                                </label>
                                                                <select
                                                                    value={
                                                                        data.certificate_type
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) =>
                                                                        handleCertificateTypeChange(
                                                                            e
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                    className="w-full rounded-lg border bg-white px-3 py-2 text-sm"
                                                                >
                                                                    {certificateTypes.length ===
                                                                        0 && (
                                                                        <option value="">
                                                                            No
                                                                            certificate
                                                                            templates
                                                                            available
                                                                        </option>
                                                                    )}
                                                                    {certificateTypes.map(
                                                                        (
                                                                            type,
                                                                        ) => (
                                                                            <option
                                                                                key={
                                                                                    type.value
                                                                                }
                                                                                value={
                                                                                    type.value
                                                                                }
                                                                                disabled={
                                                                                    !type.available
                                                                                }
                                                                            >
                                                                                {type.available
                                                                                    ? type.value
                                                                                    : `${type.value} (Coming Soon)`}
                                                                            </option>
                                                                        ),
                                                                    )}
                                                                </select>
                                                            </div>

                                                            {data.certificate_type ===
                                                                DELAYED_PSA_TYPE &&
                                                                renderDelayedPsaFields()}

                                                            {data.certificate_type ===
                                                                MARRIAGE_TYPE &&
                                                                renderMarriageFields()}

                                                            {data.certificate_type ===
                                                                RESIDENCY_TYPE &&
                                                                renderResidencyFields()}
                                                            {[
                                                                'Barangay Certification',
                                                                'Sicsican Indigency',
                                                                'Sicsican Clearance',
                                                            ].includes(
                                                                data.certificate_type,
                                                            ) && (
                                                                <label className="block text-sm font-semibold">
                                                                    Sex
                                                                    <select
                                                                        value={
                                                                            data.sex
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            setData(
                                                                                'sex',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        className="mt-1 w-full rounded-lg border px-3 py-2"
                                                                    >
                                                                        <option value="">
                                                                            Select
                                                                            sex
                                                                        </option>
                                                                        <option value="MALE">
                                                                            Male
                                                                        </option>
                                                                        <option value="FEMALE">
                                                                            Female
                                                                        </option>
                                                                    </select>
                                                                </label>
                                                            )}
                                                            {data.certificate_type ===
                                                                'Barangay Certification' && (
                                                                <label className="block text-sm font-semibold">
                                                                    Years of
                                                                    Residency
                                                                    <input
                                                                        type="number"
                                                                        min="0"
                                                                        max="120"
                                                                        step="1"
                                                                        required
                                                                        value={
                                                                            data.years_of_residency
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            setData(
                                                                                'years_of_residency',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        className="mt-1 w-full rounded-lg border px-3 py-2"
                                                                    />
                                                                </label>
                                                            )}

                                                            {data.certificate_type ===
                                                                'Sari-sari Store' &&
                                                                renderStoreFields()}
                                                            {(data.certificate_type ===
                                                                'Tricycle' ||
                                                                data.certificate_type ===
                                                                    'Sari-sari Store' ||
                                                                data.certificate_type ===
                                                                    'Business Clearance') && (
                                                                <div className="space-y-3 rounded-lg border border-orange-100 bg-orange-50 p-4">
                                                                    <h4 className="text-xs font-semibold text-orange-800 uppercase">
                                                                        Business
                                                                        &
                                                                        Franchise
                                                                        Details
                                                                    </h4>
                                                                    {data.certificate_type ===
                                                                        'Tricycle' && (
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Franchise
                                                                                No.
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.franchise_no
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'franchise_no',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                required
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                    )}
                                                                    <div>
                                                                        <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                            Business
                                                                            Name
                                                                        </label>
                                                                        <input
                                                                            type="text"
                                                                            value={
                                                                                data.business_name
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                setData(
                                                                                    'business_name',
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            required
                                                                            className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                        />
                                                                    </div>
                                                                    <div>
                                                                        <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                            Business
                                                                            Address
                                                                        </label>
                                                                        <input
                                                                            type="text"
                                                                            value={
                                                                                data.business_address
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                setData(
                                                                                    'business_address',
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            required
                                                                            className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                        />
                                                                    </div>
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                'Scholarship Certificate' && (
                                                                <div className="border-brand-muted bg-brand-soft space-y-3 rounded-lg border p-4">
                                                                    <h4 className="text-brand-deep text-xs font-semibold uppercase">
                                                                        Scholarship
                                                                        & Family
                                                                        Details
                                                                    </h4>
                                                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                                                        <div className="sm:col-span-2">
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                School
                                                                                /
                                                                                Institution
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.school_institution
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'school_institution',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Father's
                                                                                Name
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.father_name
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'father_name',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Father's
                                                                                Occupation
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.father_occupation
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'father_occupation',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Father's
                                                                                Monthly
                                                                                Income
                                                                            </label>
                                                                            <input
                                                                                type="number"
                                                                                min="0"
                                                                                step="0.01"
                                                                                inputMode="decimal"
                                                                                value={
                                                                                    data.father_monthly_income
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'father_monthly_income',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Mother's
                                                                                Name
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.mother_name
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'mother_name',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Mother's
                                                                                Occupation
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.mother_occupation
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'mother_occupation',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Mother's
                                                                                Monthly
                                                                                Income
                                                                            </label>
                                                                            <input
                                                                                type="number"
                                                                                min="0"
                                                                                step="0.01"
                                                                                inputMode="decimal"
                                                                                value={
                                                                                    data.mother_monthly_income
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'mother_monthly_income',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            )}

                                                            <div className="grid grid-cols-2 gap-4">
                                                                {data.certificate_type !==
                                                                    DELAYED_PSA_TYPE && (
                                                                    <div className="col-span-2">
                                                                        {/* The Marriage Cohabitation and the Residency
                                                                    templates state their own purpose, so the
                                                                    generic purpose input is not collected for
                                                                    those certificate types. */}
                                                                        {data.certificate_type !==
                                                                            MARRIAGE_TYPE &&
                                                                            !isResidency && (
                                                                                <>
                                                                                    <label className="text-ink-muted mb-1 block text-xs font-semibold uppercase">
                                                                                        Purpose
                                                                                    </label>
                                                                                    <input
                                                                                        type="text"
                                                                                        value={
                                                                                            data.purpose
                                                                                        }
                                                                                        onChange={(
                                                                                            e,
                                                                                        ) =>
                                                                                            setData(
                                                                                                'purpose',
                                                                                                e
                                                                                                    .target
                                                                                                    .value,
                                                                                            )
                                                                                        }
                                                                                        required
                                                                                        className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                                    />
                                                                                </>
                                                                            )}
                                                                    </div>
                                                                )}
                                                            </div>

                                                            <div className="rounded-lg border bg-slate-50 p-4 space-y-3">
                                                                <div>
                                                                    <p className="text-xs font-semibold text-[#0b2b5e]">Fee Assessment</p>
                                                                    <p className="text-[11px] text-[#6e747c]">Select Paid or Free/Waived. OR and Amount Paid appear only when confirming actual payment.</p>
                                                                </div>
                                                                <div className="flex flex-wrap gap-2">
                                                                    <button type="button" onClick={() => { setPaymentIntent('paid'); setConfirmingActualPayment(false); if (Number(data.fee || 0) <= 0) setData('fee', normalizeFeeDraft(certificateFees[data.certificate_type] ?? '0')); }} className={`rounded-lg px-3 py-1.5 text-xs font-semibold border ${paymentIntent === 'paid' ? 'bg-brand text-white border-brand' : 'bg-white text-ink border-line-soft'}`}>Paid</button>
                                                                    <button type="button" onClick={() => { setPaymentIntent('free'); setConfirmingActualPayment(false); setData('fee', '0'); setData('or_number', ''); setData('amount_paid', '0'); }} className={`rounded-lg px-3 py-1.5 text-xs font-semibold border ${paymentIntent === 'free' ? 'bg-brand text-white border-brand' : 'bg-white text-ink border-line-soft'}`}>Free / Waived</button>
                                                                </div>
                                                                {paymentIntent === 'free' ? (
                                                                    <label className="block text-xs font-semibold">Exemption / Waiver Reason
                                                                        <input type="text" value={waiveReason} onChange={(e) => setWaiveReason(e.target.value)} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm" placeholder="Reason for free/waived certificate" />
                                                                    </label>
                                                                ) : (
                                                                    <div className="space-y-2">
                                                                        <label className="block text-xs font-semibold">Assessed Fee (₱)
                                                                            <input type="number" min="0" step="0.01" value={data.fee} onChange={(e) => setData('fee', e.target.value)} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm" />
                                                                        </label>
                                                                        <label className="flex items-center gap-2 text-xs font-semibold">
                                                                            <input type="checkbox" checked={confirmingActualPayment} onChange={(e) => { setConfirmingActualPayment(e.target.checked); if (!e.target.checked) { setData('or_number', ''); setData('amount_paid', ''); } }} />
                                                                            Actual payment received now
                                                                        </label>
                                                                        {confirmingActualPayment && (
                                                                            <div className="grid grid-cols-1 gap-3 rounded-lg border bg-blue-50 p-3 sm:grid-cols-2">
                                                                                <label className="text-xs font-semibold">OR Number
                                                                                    <input type="text" value={data.or_number} onChange={(e) => setData('or_number', e.target.value)} readOnly={previewPaymentConfirmed} maxLength={100} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm read-only:bg-secondary" />
                                                                                </label>
                                                                                <label className="text-xs font-semibold">Amount Paid (₱)
                                                                                    <input type="number" min="0" step="0.01" value={data.amount_paid} onChange={(e) => setData('amount_paid', e.target.value)} readOnly={previewPaymentConfirmed} placeholder={data.fee} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm read-only:bg-secondary" />
                                                                                </label>
                                                                                <div className="text-xs font-semibold sm:col-span-2">Receipt Date
                                                                                    <p className="text-ink mt-1 rounded-lg border bg-white px-3 py-2 text-sm">{previewPaymentConfirmed ? formatCertificatePaymentDate(previewPayment?.date) : 'Recorded automatically on confirmation'}</p>
                                                                                </div>
                                                                            </div>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </div>

                                                            {data.certificate_type ===
                                                                DELAYED_PSA_TYPE && (
                                                                <div className="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-900">
                                                                    The purpose
                                                                    of this
                                                                    certificate
                                                                    is fixed by
                                                                    the
                                                                    template:{' '}
                                                                    <strong>
                                                                        {
                                                                            DELAYED_PSA_PURPOSE
                                                                        }
                                                                    </strong>
                                                                    .
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                MARRIAGE_TYPE && (
                                                                <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-900">
                                                                    The purpose
                                                                    of this
                                                                    certificate
                                                                    is fixed by
                                                                    the
                                                                    template:{' '}
                                                                    <strong>
                                                                        {
                                                                            MARRIAGE_PURPOSE
                                                                        }
                                                                    </strong>
                                                                    .
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                RESIDENCY_TYPE && (
                                                                <div className="border-brand-muted bg-brand-soft text-brand-deep rounded-lg border px-3 py-2 text-xs">
                                                                    The purpose
                                                                    of this
                                                                    certificate
                                                                    is fixed by
                                                                    the
                                                                    template:{' '}
                                                                    <strong>
                                                                        {
                                                                            RESIDENCY_PURPOSE
                                                                        }
                                                                    </strong>
                                                                </div>
                                                            )}

                                                            {data.certificate_type !==
                                                                '' && (
                                                                <div className="rounded-lg border border-blue-100 bg-blue-50 p-4">
                                                                    <>
                                                                        {renderActingCaptainField()}
                                                                        <label className="mb-1 block text-xs font-semibold text-blue-800 uppercase">
                                                                            Signatory
                                                                        </label>
                                                                        <select
                                                                            required
                                                                            value={signatoryOptionValue(
                                                                                data.signatory_name,
                                                                                data.signatory_title,
                                                                            )}
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                handleSignatoryChange(
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            className="w-full rounded-lg border bg-white px-3 py-2 text-sm"
                                                                        >
                                                                            <option value="">
                                                                                Select
                                                                                Signatory...
                                                                            </option>
                                                                            {signatories.map(
                                                                                (
                                                                                    sig,
                                                                                    idx,
                                                                                ) => (
                                                                                    <option
                                                                                        key={
                                                                                            idx
                                                                                        }
                                                                                        value={signatoryOptionValue(
                                                                                            sig.name,
                                                                                            sig.title,
                                                                                        )}
                                                                                    >
                                                                                        {
                                                                                            sig.name
                                                                                        }{' '}
                                                                                        -{' '}
                                                                                        {
                                                                                            sig.title
                                                                                        }
                                                                                    </option>
                                                                                ),
                                                                            )}
                                                                        </select>
                                                                    </>
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                DELAYED_PSA_TYPE && (
                                                                <div className="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-900">
                                                                    Select the
                                                                    signatory
                                                                    for this
                                                                    certificate
                                                                    from the
                                                                    published
                                                                    Barangay
                                                                    Organizational
                                                                    Chart.
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                MARRIAGE_TYPE && (
                                                                <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-900">
                                                                    Select the
                                                                    signatory
                                                                    for this
                                                                    certificate
                                                                    from the
                                                                    published
                                                                    Barangay
                                                                    Organizational
                                                                    Chart.
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                RESIDENCY_TYPE && (
                                                                <div className="border-brand-muted bg-brand-soft text-brand-deep rounded-lg border px-3 py-2 text-xs">
                                                                    Select the
                                                                    signatory
                                                                    for this
                                                                    certificate
                                                                    from the
                                                                    published
                                                                    Barangay
                                                                    Organizational
                                                                    Chart.
                                                                </div>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <div className="space-y-4">
                                                            <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                                                                <span className="inline-flex items-center rounded-full bg-amber-500 px-2 py-0.5 text-xs font-semibold text-white">
                                                                    MANUAL ENTRY
                                                                </span>
                                                                <span className="ml-2">
                                                                    Enter the
                                                                    resident's
                                                                    details
                                                                    below. This
                                                                    information
                                                                    is not
                                                                    QR-verified.
                                                                </span>
                                                            </div>
                                                            <div className="grid grid-cols-2 gap-4">
                                                                {/* The Residency template prints no control number,
                                                            so the field is not shown for that certificate
                                                            type. */}
                                                                {data.certificate_type !==
                                                                    RESIDENCY_TYPE && (
                                                                    <div>
                                                                        <label className="text-ink-muted mb-1 block text-xs font-semibold uppercase">
                                                                            Control
                                                                            No.
                                                                        </label>
                                                                        <input
                                                                            type="text"
                                                                            value={
                                                                                data.control_no
                                                                            }
                                                                            readOnly
                                                                            className="bg-secondary w-full rounded-lg border px-3 py-2 text-sm"
                                                                        />
                                                                    </div>
                                                                )}
                                                                <div>
                                                                    <ResidentAutocomplete
                                                                        value={
                                                                            data.resident_name
                                                                        }
                                                                        onChange={(
                                                                            name,
                                                                        ) => {
                                                                            setData(
                                                                                (
                                                                                    current,
                                                                                ) => ({
                                                                                    ...current,
                                                                                    certificate_request_id:
                                                                                        '',
                                                                                    resident_id:
                                                                                        '',
                                                                                    resident_name:
                                                                                        name,
                                                                                    purok: current.resident_id
                                                                                        ? ''
                                                                                        : current.purok,
                                                                                    date_of_birth:
                                                                                        current.resident_id
                                                                                            ? ''
                                                                                            : current.date_of_birth,
                                                                                    sex: current.resident_id
                                                                                        ? ''
                                                                                        : current.sex,
                                                                                    civil_status:
                                                                                        current.resident_id
                                                                                            ? ''
                                                                                            : current.civil_status,
                                                                                    address_details:
                                                                                        current.resident_id
                                                                                            ? ''
                                                                                            : current.address_details,
                                                                                    age: current.resident_id
                                                                                        ? ''
                                                                                        : current.age,
                                                                                }),
                                                                            );
                                                                            setResidentSource(
                                                                                'manual',
                                                                            );
                                                                            setLastScannedToken(
                                                                                null,
                                                                            );
                                                                            setDetailsConfirmed(
                                                                                false,
                                                                            );
                                                                            setProfileError(
                                                                                null,
                                                                            );
                                                                        }}
                                                                        onSelect={(
                                                                            resident,
                                                                        ) => {
                                                                            setData(
                                                                                (
                                                                                    current,
                                                                                ) => ({
                                                                                    ...current,
                                                                                    certificate_request_id:
                                                                                        '',
                                                                                    resident_id:
                                                                                        String(
                                                                                            resident.id,
                                                                                        ),
                                                                                    resident_name:
                                                                                        resident.full_name,
                                                                                    purok: resident.purok,
                                                                                    date_of_birth:
                                                                                        resident.birthdate ||
                                                                                        '',
                                                                                    sex: normalizeSexValue(
                                                                                        resident.sex ||
                                                                                            '',
                                                                                    ),
                                                                                    civil_status:
                                                                                        resident.civil_status ||
                                                                                        '',
                                                                                    address_details:
                                                                                        resident.address_details,
                                                                                    age:
                                                                                        resident.age ===
                                                                                        null
                                                                                            ? ''
                                                                                            : String(
                                                                                                  resident.age,
                                                                                              ),
                                                                                }),
                                                                            );
                                                                            setResidentSource(
                                                                                'manual',
                                                                            );
                                                                            setLastScannedToken(
                                                                                null,
                                                                            );
                                                                            setDetailsConfirmed(
                                                                                false,
                                                                            );
                                                                            setProfileError(
                                                                                null,
                                                                            );
                                                                        }}
                                                                    />
                                                                </div>
                                                            </div>

                                                            <div>
                                                                <label className="text-ink-muted mb-1 block text-xs font-semibold uppercase">
                                                                    Certificate
                                                                    Type
                                                                </label>
                                                                <select
                                                                    value={
                                                                        data.certificate_type
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) =>
                                                                        handleCertificateTypeChange(
                                                                            e
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                    className="w-full rounded-lg border bg-white px-3 py-2 text-sm"
                                                                >
                                                                    {certificateTypes.length ===
                                                                        0 && (
                                                                        <option value="">
                                                                            No
                                                                            certificate
                                                                            templates
                                                                            available
                                                                        </option>
                                                                    )}
                                                                    {certificateTypes.map(
                                                                        (
                                                                            type,
                                                                        ) => (
                                                                            <option
                                                                                key={
                                                                                    type.value
                                                                                }
                                                                                value={
                                                                                    type.value
                                                                                }
                                                                                disabled={
                                                                                    !type.available
                                                                                }
                                                                            >
                                                                                {type.available
                                                                                    ? type.value
                                                                                    : `${type.value} (Coming Soon)`}
                                                                            </option>
                                                                        ),
                                                                    )}
                                                                </select>
                                                            </div>

                                                            {data.certificate_type ===
                                                                DELAYED_PSA_TYPE &&
                                                                renderDelayedPsaFields()}

                                                            {data.certificate_type ===
                                                                MARRIAGE_TYPE &&
                                                                renderMarriageFields()}

                                                            {data.certificate_type ===
                                                                RESIDENCY_TYPE &&
                                                                renderResidencyFields()}
                                                            {[
                                                                'Barangay Certification',
                                                                'Sicsican Indigency',
                                                                'Sicsican Clearance',
                                                            ].includes(
                                                                data.certificate_type,
                                                            ) && (
                                                                <label className="block text-sm font-semibold">
                                                                    Sex
                                                                    <select
                                                                        value={
                                                                            data.sex
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            setData(
                                                                                'sex',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        className="mt-1 w-full rounded-lg border px-3 py-2"
                                                                    >
                                                                        <option value="">
                                                                            Select
                                                                            sex
                                                                        </option>
                                                                        <option value="MALE">
                                                                            Male
                                                                        </option>
                                                                        <option value="FEMALE">
                                                                            Female
                                                                        </option>
                                                                    </select>
                                                                </label>
                                                            )}
                                                            {data.certificate_type ===
                                                                'Barangay Certification' && (
                                                                <label className="block text-sm font-semibold">
                                                                    Years of
                                                                    Residency
                                                                    <input
                                                                        type="number"
                                                                        min="0"
                                                                        max="120"
                                                                        step="1"
                                                                        required
                                                                        value={
                                                                            data.years_of_residency
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            setData(
                                                                                'years_of_residency',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        className="mt-1 w-full rounded-lg border px-3 py-2"
                                                                    />
                                                                </label>
                                                            )}

                                                            {data.certificate_type ===
                                                                'Sari-sari Store' &&
                                                                renderStoreFields()}
                                                            {(data.certificate_type ===
                                                                'Tricycle' ||
                                                                data.certificate_type ===
                                                                    'Sari-sari Store' ||
                                                                data.certificate_type ===
                                                                    'Business Clearance') && (
                                                                <div className="space-y-3 rounded-lg border border-orange-100 bg-orange-50 p-4">
                                                                    <h4 className="text-xs font-semibold text-orange-800 uppercase">
                                                                        Business
                                                                        &
                                                                        Franchise
                                                                        Details
                                                                    </h4>
                                                                    {data.certificate_type ===
                                                                        'Tricycle' && (
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Franchise
                                                                                No.
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.franchise_no
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'franchise_no',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                required
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                    )}
                                                                    <div>
                                                                        <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                            Business
                                                                            Name
                                                                        </label>
                                                                        <input
                                                                            type="text"
                                                                            value={
                                                                                data.business_name
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                setData(
                                                                                    'business_name',
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            required
                                                                            className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                        />
                                                                    </div>
                                                                    <div>
                                                                        <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                            Business
                                                                            Address
                                                                        </label>
                                                                        <input
                                                                            type="text"
                                                                            value={
                                                                                data.business_address
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                setData(
                                                                                    'business_address',
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            required
                                                                            className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                        />
                                                                    </div>
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                'Scholarship Certificate' && (
                                                                <div className="border-brand-muted bg-brand-soft space-y-3 rounded-lg border p-4">
                                                                    <h4 className="text-brand-deep text-xs font-semibold uppercase">
                                                                        Scholarship
                                                                        & Family
                                                                        Details
                                                                    </h4>
                                                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                                                        <div className="sm:col-span-2">
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                School
                                                                                /
                                                                                Institution
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.school_institution
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'school_institution',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Father's
                                                                                Name
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.father_name
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'father_name',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Father's
                                                                                Occupation
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.father_occupation
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'father_occupation',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Father's
                                                                                Monthly
                                                                                Income
                                                                            </label>
                                                                            <input
                                                                                type="number"
                                                                                min="0"
                                                                                step="0.01"
                                                                                inputMode="decimal"
                                                                                value={
                                                                                    data.father_monthly_income
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'father_monthly_income',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Mother's
                                                                                Name
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.mother_name
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'mother_name',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Mother's
                                                                                Occupation
                                                                            </label>
                                                                            <input
                                                                                type="text"
                                                                                value={
                                                                                    data.mother_occupation
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'mother_occupation',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                        <div>
                                                                            <label className="text-ink-muted mb-1 block text-xs font-semibold">
                                                                                Mother's
                                                                                Monthly
                                                                                Income
                                                                            </label>
                                                                            <input
                                                                                type="number"
                                                                                min="0"
                                                                                step="0.01"
                                                                                inputMode="decimal"
                                                                                value={
                                                                                    data.mother_monthly_income
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setData(
                                                                                        'mother_monthly_income',
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            )}

                                                            <div className="grid grid-cols-2 gap-4">
                                                                {data.certificate_type !==
                                                                    DELAYED_PSA_TYPE && (
                                                                    <div className="col-span-2">
                                                                        {/* The Marriage Cohabitation and the Residency
                                                                    templates state their own purpose, so the
                                                                    generic purpose input is not collected for
                                                                    those certificate types. */}
                                                                        {data.certificate_type !==
                                                                            MARRIAGE_TYPE &&
                                                                            !isResidency && (
                                                                                <>
                                                                                    <label className="text-ink-muted mb-1 block text-xs font-semibold uppercase">
                                                                                        Purpose
                                                                                    </label>
                                                                                    <input
                                                                                        type="text"
                                                                                        value={
                                                                                            data.purpose
                                                                                        }
                                                                                        onChange={(
                                                                                            e,
                                                                                        ) =>
                                                                                            setData(
                                                                                                'purpose',
                                                                                                e
                                                                                                    .target
                                                                                                    .value,
                                                                                            )
                                                                                        }
                                                                                        required
                                                                                        className="w-full rounded-lg border px-3 py-2 text-sm"
                                                                                    />
                                                                                </>
                                                                            )}
                                                                    </div>
                                                                )}
                                                            </div>

                                                            <div className="rounded-lg border bg-slate-50 p-4 space-y-3">
                                                                <div>
                                                                    <p className="text-xs font-semibold text-[#0b2b5e]">Fee Assessment</p>
                                                                    <p className="text-[11px] text-[#6e747c]">Select Paid or Free/Waived. OR and Amount Paid appear only when confirming actual payment.</p>
                                                                </div>
                                                                <div className="flex flex-wrap gap-2">
                                                                    <button type="button" onClick={() => { setPaymentIntent('paid'); setConfirmingActualPayment(false); if (Number(data.fee || 0) <= 0) setData('fee', normalizeFeeDraft(certificateFees[data.certificate_type] ?? '0')); }} className={`rounded-lg px-3 py-1.5 text-xs font-semibold border ${paymentIntent === 'paid' ? 'bg-brand text-white border-brand' : 'bg-white text-ink border-line-soft'}`}>Paid</button>
                                                                    <button type="button" onClick={() => { setPaymentIntent('free'); setConfirmingActualPayment(false); setData('fee', '0'); setData('or_number', ''); setData('amount_paid', '0'); }} className={`rounded-lg px-3 py-1.5 text-xs font-semibold border ${paymentIntent === 'free' ? 'bg-brand text-white border-brand' : 'bg-white text-ink border-line-soft'}`}>Free / Waived</button>
                                                                </div>
                                                                {paymentIntent === 'free' ? (
                                                                    <label className="block text-xs font-semibold">Exemption / Waiver Reason
                                                                        <input type="text" value={waiveReason} onChange={(e) => setWaiveReason(e.target.value)} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm" placeholder="Reason for free/waived certificate" />
                                                                    </label>
                                                                ) : (
                                                                    <div className="space-y-2">
                                                                        <label className="block text-xs font-semibold">Assessed Fee (₱)
                                                                            <input type="number" min="0" step="0.01" value={data.fee} onChange={(e) => setData('fee', e.target.value)} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm" />
                                                                        </label>
                                                                        <label className="flex items-center gap-2 text-xs font-semibold">
                                                                            <input type="checkbox" checked={confirmingActualPayment} onChange={(e) => { setConfirmingActualPayment(e.target.checked); if (!e.target.checked) { setData('or_number', ''); setData('amount_paid', ''); } }} />
                                                                            Actual payment received now
                                                                        </label>
                                                                        {confirmingActualPayment && (
                                                                            <div className="grid grid-cols-1 gap-3 rounded-lg border bg-blue-50 p-3 sm:grid-cols-2">
                                                                                <label className="text-xs font-semibold">OR Number
                                                                                    <input type="text" value={data.or_number} onChange={(e) => setData('or_number', e.target.value)} readOnly={previewPaymentConfirmed} maxLength={100} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm read-only:bg-secondary" />
                                                                                </label>
                                                                                <label className="text-xs font-semibold">Amount Paid (₱)
                                                                                    <input type="number" min="0" step="0.01" value={data.amount_paid} onChange={(e) => setData('amount_paid', e.target.value)} readOnly={previewPaymentConfirmed} placeholder={data.fee} className="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm read-only:bg-secondary" />
                                                                                </label>
                                                                                <div className="text-xs font-semibold sm:col-span-2">Receipt Date
                                                                                    <p className="text-ink mt-1 rounded-lg border bg-white px-3 py-2 text-sm">{previewPaymentConfirmed ? formatCertificatePaymentDate(previewPayment?.date) : 'Recorded automatically on confirmation'}</p>
                                                                                </div>
                                                                            </div>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </div>

                                                            {data.certificate_type ===
                                                                DELAYED_PSA_TYPE && (
                                                                <div className="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-900">
                                                                    The purpose
                                                                    of this
                                                                    certificate
                                                                    is fixed by
                                                                    the
                                                                    template:{' '}
                                                                    <strong>
                                                                        {
                                                                            DELAYED_PSA_PURPOSE
                                                                        }
                                                                    </strong>
                                                                    .
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                MARRIAGE_TYPE && (
                                                                <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-900">
                                                                    The purpose
                                                                    of this
                                                                    certificate
                                                                    is fixed by
                                                                    the
                                                                    template:{' '}
                                                                    <strong>
                                                                        {
                                                                            MARRIAGE_PURPOSE
                                                                        }
                                                                    </strong>
                                                                    .
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                RESIDENCY_TYPE && (
                                                                <div className="border-brand-muted bg-brand-soft text-brand-deep rounded-lg border px-3 py-2 text-xs">
                                                                    The purpose
                                                                    of this
                                                                    certificate
                                                                    is fixed by
                                                                    the
                                                                    template:{' '}
                                                                    <strong>
                                                                        {
                                                                            RESIDENCY_PURPOSE
                                                                        }
                                                                    </strong>
                                                                </div>
                                                            )}

                                                            {data.certificate_type !==
                                                                '' && (
                                                                <div className="rounded-lg border border-blue-100 bg-blue-50 p-4">
                                                                    <>
                                                                        {renderActingCaptainField()}
                                                                        <label className="mb-1 block text-xs font-semibold text-blue-800 uppercase">
                                                                            Signatory
                                                                        </label>
                                                                        <select
                                                                            required
                                                                            value={signatoryOptionValue(
                                                                                data.signatory_name,
                                                                                data.signatory_title,
                                                                            )}
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                handleSignatoryChange(
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            className="w-full rounded-lg border bg-white px-3 py-2 text-sm"
                                                                        >
                                                                            <option value="">
                                                                                Select
                                                                                Signatory...
                                                                            </option>
                                                                            {signatories.map(
                                                                                (
                                                                                    sig,
                                                                                    idx,
                                                                                ) => (
                                                                                    <option
                                                                                        key={
                                                                                            idx
                                                                                        }
                                                                                        value={signatoryOptionValue(
                                                                                            sig.name,
                                                                                            sig.title,
                                                                                        )}
                                                                                    >
                                                                                        {
                                                                                            sig.name
                                                                                        }{' '}
                                                                                        -{' '}
                                                                                        {
                                                                                            sig.title
                                                                                        }
                                                                                    </option>
                                                                                ),
                                                                            )}
                                                                        </select>
                                                                    </>
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                DELAYED_PSA_TYPE && (
                                                                <div className="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-900">
                                                                    Select the
                                                                    signatory
                                                                    for this
                                                                    certificate
                                                                    from the
                                                                    published
                                                                    Barangay
                                                                    Organizational
                                                                    Chart.
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                MARRIAGE_TYPE && (
                                                                <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-900">
                                                                    Select the
                                                                    signatory
                                                                    for this
                                                                    certificate
                                                                    from the
                                                                    published
                                                                    Barangay
                                                                    Organizational
                                                                    Chart.
                                                                </div>
                                                            )}

                                                            {data.certificate_type ===
                                                                RESIDENCY_TYPE && (
                                                                <div className="border-brand-muted bg-brand-soft text-brand-deep rounded-lg border px-3 py-2 text-xs">
                                                                    Select the
                                                                    signatory
                                                                    for this
                                                                    certificate
                                                                    from the
                                                                    published
                                                                    Barangay
                                                                    Organizational
                                                                    Chart.
                                                                </div>
                                                            )}
                                                        </div>
                                                    )}

                                                    {!isDelayedPsa && (
                                                        <div>
                                                            <label
                                                                htmlFor="certificate-purok"
                                                                className="text-ink-muted mb-1 block text-xs font-semibold uppercase"
                                                            >
                                                                Purok
                                                            </label>
                                                            <input
                                                                id="certificate-purok"
                                                                name="purok"
                                                                type="text"
                                                                value={
                                                                    data.purok
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    setData(
                                                                        'purok',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                readOnly={
                                                                    data.resident_id !==
                                                                    ''
                                                                }
                                                                placeholder="e.g. Purok Bagong Pag-asa"
                                                                maxLength={255}
                                                                className="read-only:bg-secondary w-full rounded-lg border px-3 py-2 text-sm"
                                                            />
                                                            <p className="text-ink-muted mt-1 text-xs">
                                                                Saved with the
                                                                issued
                                                                certificate.
                                                                Linked residents
                                                                use their
                                                                profile purok.
                                                                Templates
                                                                support{' '}
                                                                {'{PUROK}'} and{' '}
                                                                {
                                                                    '{RESIDENT_PUROK}'
                                                                }
                                                                .
                                                            </p>
                                                        </div>
                                                    )}
                                                    <div className="sticky bottom-0 z-10 mt-4 flex flex-wrap justify-end gap-2 border-t bg-white pt-4 pb-1">
                                                        {paymentIntent === 'paid' && !confirmingActualPayment && (data.certificate_request_id || data.resident_id) ? (
                                                            <button type="button" onClick={() => void handleSaveForPayment()} disabled={saveForPaymentLoading} className="rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white shadow-md hover:bg-amber-700 disabled:opacity-50">
                                                                {saveForPaymentLoading ? 'Saving...' : 'Save for Payment'}
                                                            </button>
                                                        ) : null}
                                                        <button
                                                            type="submit"
                                                            className="bg-brand shadow-card hover:bg-brand-deep rounded-lg px-4 py-2 text-sm font-medium text-white"
                                                        >
                                                            Preview Certificate
                                                            Design &rarr;
                                                        </button>
                                                    </div>
                                                </div>

                                                <aside className="border-line-soft min-w-0 border-t pt-5 lg:sticky lg:top-0 lg:self-start lg:border-t-0 lg:border-l lg:pt-0 lg:pl-5">
                                                    <div className="mb-3 flex items-center justify-between">
                                                        <h4 className="text-ink-strong text-sm font-semibold">
                                                            Live Certificate
                                                            Preview
                                                        </h4>
                                                        <span className="text-ink-muted text-xs">
                                                            Updates as you edit
                                                        </span>
                                                    </div>
                                                    <div className="bg-secondary max-h-[calc(92vh-13rem)] min-h-0 overflow-auto rounded-lg p-2 sm:p-3">
                                                        <div className="flex min-h-full items-center justify-center">
                                                            <BrandedCertificatePreview
                                                                body={
                                                                    certificatePreviewBody
                                                                }
                                                                branding={
                                                                    barangayBranding
                                                                }
                                                                controlNumber={
                                                                    data.control_no
                                                                }
                                                                payment={
                                                                    previewPayment
                                                                }
                                                                punong_barangay={
                                                                    currentCaptain
                                                                }
                                                                kagawads={
                                                                    currentKagawads
                                                                }
                                                                onReady={
                                                                    ignoreLivePreviewReady
                                                                }
                                                                liveContent={renderDocumentPreview()}
                                                                certificateType={
                                                                    data.certificate_type
                                                                }
                                                            />
                                                        </div>
                                                    </div>
                                                </aside>
                                            </form>
                                        </>
                                    ) : (
                                        /* STEP 2: REVIEW THE SAME PAGE USED FOR PRINT AND PDF EXPORT */
                                        <div className="bg-secondary p-6">
                                            <div className="mx-auto mb-4 max-w-[500px]">
                                                {residentSource === 'qr' ? (
                                                    <div className="border-brand-muted bg-brand-soft text-brand-deep rounded-lg border px-3 py-2 text-sm">
                                                        <span className="bg-brand inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold text-white">
                                                            QR VERIFIED
                                                        </span>
                                                        <span className="ml-2">
                                                            Resident identity
                                                            was confirmed by
                                                            scanning a
                                                            KaBarangay QR code.
                                                        </span>
                                                    </div>
                                                ) : (
                                                    <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                                                        <span className="inline-flex items-center rounded-full bg-amber-500 px-2 py-0.5 text-xs font-semibold text-white">
                                                            MANUAL ENTRY
                                                        </span>
                                                        <span className="ml-2">
                                                            Resident details
                                                            were entered
                                                            manually and are not
                                                            QR-verified.
                                                        </span>
                                                    </div>
                                                )}
                                            </div>
                                            <div className="flex justify-center">
                                                <BrandedCertificatePreview
                                                    body={
                                                        certificatePreviewBody
                                                    }
                                                    branding={barangayBranding}
                                                    controlNumber={
                                                        data.control_no
                                                    }
                                                    payment={previewPayment}
                                                    punong_barangay={
                                                        currentCaptain
                                                    }
                                                    kagawads={currentKagawads}
                                                    onReady={
                                                        setDocumentPreviewReady
                                                    }
                                                    liveContent={renderDocumentPreview()}
                                                    certificateType={
                                                        data.certificate_type
                                                    }
                                                />
                                            </div>

                                            <div className="mt-6 flex items-center justify-between">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setFormStep(1)
                                                    }
                                                    disabled={generationLoading}
                                                    className="border-line text-ink shadow-card hover:bg-canvas rounded-lg border bg-white px-4 py-2 text-sm"
                                                >
                                                    &larr; Back to Edit
                                                </button>
                                                <div className="flex gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => void handleFinalSubmit('print')}
                                                        disabled={!documentPreviewReady || generationLoading || generationOutcomeUnknown || controlNumberLoading || !data.control_no || !requestDetails?.issuance || (paymentIntent === 'paid' && !previewPaymentConfirmed)}
                                                        className="border-line text-ink shadow-card hover:bg-canvas rounded-lg border bg-white px-4 py-2 text-sm font-medium disabled:opacity-50"
                                                    >
                                                        Print Certificate
                                                    </button>
                                                    {requestDetails?.issuance ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => void handleFinalSubmit('download')}
                                                            disabled={generationLoading || controlNumberLoading || !data.control_no}
                                                            className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-md hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            {generationLoading ? 'Preparing...' : 'Download PDF'}
                                                        </button>
                                                    ) : paymentIntent === 'free' ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => void handleFinalSubmit('download')}
                                                            disabled={processing || generationLoading || generationOutcomeUnknown || controlNumberLoading || !data.control_no}
                                                            className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-md hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            {generationLoading ? 'Issuing...' : 'Issue Certificate'}
                                                        </button>
                                                    ) : confirmingActualPayment ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => void handleFinalSubmit('confirm_and_issue')}
                                                            disabled={processing || generationLoading || generationOutcomeUnknown || controlNumberLoading || !data.control_no}
                                                            className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-md hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            {generationLoading ? 'Confirming & Issuing...' : 'Confirm Payment & Issue'}
                                                        </button>
                                                    ) : (
                                                        <button
                                                            type="button"
                                                            onClick={() => void handleSaveForPayment()}
                                                            disabled={saveForPaymentLoading || generationLoading || controlNumberLoading || !data.control_no}
                                                            className="rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white shadow-md hover:bg-amber-700 disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            {saveForPaymentLoading ? 'Saving...' : 'Save for Payment'}
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                            {controlNumberError && (
                                                <p
                                                    role="alert"
                                                    className="mt-3 text-sm text-red-600"
                                                >
                                                    {controlNumberError}
                                                </p>
                                            )}
                                            {generationError && (
                                                <p
                                                    role="alert"
                                                    className={`mt-3 rounded-lg border px-3 py-2 text-sm ${generationOutcomeUnknown ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-red-200 bg-red-50 text-red-800'}`}
                                                >
                                                    {generationError}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    </>
                )}

                {requestDetailsOpen && (
                    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-labelledby="request-details-title">
                        <div className="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-lg bg-white shadow-xl">
                            <div className="bg-brand flex shrink-0 items-center justify-between px-5 py-3 text-white">
                                <h3 id="request-details-title" className="text-lg font-semibold">
                                    Certificate Request Details
                                </h3>
                                <button
                                    onClick={closeRequestDetails}
                                    className="text-xl font-semibold text-white/80 hover:text-white"
                                    aria-label="Close request details"
                                >
                                    &times;
                                </button>
                            </div>

                            <div className="flex-1 overflow-y-auto p-6">
                                {requestDetailsLoading ? (
                                    <p className="py-8 text-center text-sm text-[#6e747c]">
                                        Loading request details...
                                    </p>
                                ) : requestDetailsError ? (
                                    <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                                        {requestDetailsError}
                                    </div>
                                ) : requestDetails ? (
                                    <div className="space-y-5">
                                        <div className="rounded-lg border border-[#c2cbd4] bg-white p-3">
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Resident Information</p>
                                            <div className="grid gap-2 text-sm sm:grid-cols-2">
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Name</p><p className="text-ink-strong font-medium">{requestDetails.resident.name}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Resident No.</p><p className="text-ink-strong font-mono text-xs">{requestDetails.resident.resident_number ?? '—'}</p></div>
                                            </div>
                                        </div>

                                        <div className="rounded-lg border border-[#c2cbd4] bg-white p-3">
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Certificate Request Information</p>
                                            <div className="grid gap-2 text-sm sm:grid-cols-2">
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Reference</p><p className="text-ink-strong font-mono font-medium">{requestDetails.reference}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Certificate</p><p className="text-ink-strong font-medium">{requestDetails.certificate}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Submitted</p><p className="text-ink-strong">{requestDetails.submitted_at ?? '—'}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Status</p><p className="text-ink-strong">{statusLabel(requestDetails.status)}</p></div>
                                            </div>
                                            {!requestDetails.template_available && (
                                                <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">This service does not yet have a supported certificate layout. The request remains available for review.</p>
                                            )}
                                            {requestDetails.issuance && (
                                                <div className="mt-2 rounded-lg border border-brand-muted bg-brand-soft p-2.5">
                                                    <p className="text-brand-deep text-[10px] font-semibold tracking-wide uppercase">Certificate Issued</p>
                                                    <p className="text-brand-deep text-xs font-medium">Reference: <span className="font-mono">{requestDetails.issuance.reference}</span></p>
                                                    <p className="text-brand-deep text-[11px]">Issued on {requestDetails.issuance.issued_at}</p>
                                                </div>
                                            )}
                                        </div>

                                        <div className="rounded-lg border border-[#c2cbd4] bg-white p-3">
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-brand uppercase">Purpose and Request Details</p>
                                            <div className="grid gap-2 text-sm sm:grid-cols-2">
                                                <div className="sm:col-span-2"><p className="text-[10px] text-[#6e747c] uppercase">Purpose</p><p className="text-ink-strong">{requestDetails.purpose || '—'}</p></div>
                                                <div><p className="text-[10px] text-[#6e747c] uppercase">Assessed Fee</p><p className="text-ink-strong">{formatClerkFee(requestDetails.fee, requestDetails.feeAssessmentState)}</p></div>
                                            </div>
                                        </div>

                                        {(requestDetails.business_name ||
                                            requestDetails.business_address) && (
                                            <div className="bg-surface rounded-lg border border-[#c2cbd4] p-3">
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Business Details
                                                </p>
                                                <p className="text-ink-strong text-sm">
                                                    {requestDetails.business_name ||
                                                        '—'}
                                                </p>
                                                <p className="text-ink-muted text-sm">
                                                    {requestDetails.business_address ||
                                                        '—'}
                                                </p>
                                            </div>
                                        )}

                                        {requestActionError && (
                                            <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                                                {requestActionError}
                                            </div>
                                        )}

                                        {requestActionSuccess && (
                                            <div className="border-brand-muted bg-brand-soft text-brand-deep rounded-lg border px-3 py-2 text-sm">
                                                {requestActionSuccess}
                                            </div>
                                        )}

                                        {requestDetails.record_verification && (() => {
                                            const rows = requestDetails.record_verification.rows ?? [];
                                            const hasVerifiedDerogatory = rows.some((r) => (r.verification_status || '').includes('verified_derogatory'));
                                            const hasLuponCase = rows.length > 0;
                                            const tone = hasVerifiedDerogatory ? 'red' : hasLuponCase ? 'amber' : 'emerald';
                                            const boxClass = tone === 'red'
                                                ? 'border-red-300 bg-red-50/60'
                                                : tone === 'amber'
                                                    ? 'border-amber-300 bg-amber-50/40'
                                                    : 'border-emerald-200 bg-emerald-50/40';
                                            const labelClass = tone === 'red' ? 'text-red-900' : tone === 'amber' ? 'text-amber-900' : 'text-emerald-900';
                                            const badgeClass = tone === 'red'
                                                ? 'bg-red-100 text-red-800'
                                                : tone === 'amber'
                                                    ? 'bg-amber-100 text-amber-800'
                                                    : 'bg-emerald-100 text-emerald-800';
                                            const badgeText = hasVerifiedDerogatory
                                                ? 'Has Verified Derogatory Record'
                                                : hasLuponCase
                                                    ? 'Has Lupon Case — For Review'
                                                    : 'No linked Lupon case';
                                            return (
                                                <div className={`rounded-lg border p-3 ${boxClass}`}>
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <p className={`text-[10px] font-semibold tracking-wide uppercase ${labelClass}`}>Record Verification Warning</p>
                                                        <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${badgeClass}`}>{badgeText}</span>
                                                    </div>
                                                    <p className={`mt-1 text-[11px] ${labelClass}`}>
                                                        {hasVerifiedDerogatory
                                                            ? 'This resident has a verified derogatory record. Review the case details before proceeding. This does not automatically reject the certificate unless policy requires it.'
                                                            : hasLuponCase
                                                                ? 'This resident has a linked Lupon case for review. This does not automatically classify the resident as derogatory and does not automatically reject the certificate.'
                                                                : 'No linked Lupon case or verified derogatory finding found for this resident.'}
                                                    </p>
                                                    {hasLuponCase && (
                                                        <p className="mt-1 text-[11px] text-[#6e747c]">Matches are informational; complainant/respondent roles and verification status are shown below.</p>
                                                    )}
                                                    <button type="button" onClick={() => setRecordVerificationExpanded((v) => !v)} className="mt-2 text-xs font-semibold text-brand hover:underline">
                                                        {recordVerificationExpanded ? 'Hide Records' : 'View Records'}
                                                    </button>
                                                    {recordVerificationExpanded && (
                                                        <div className="mt-2 space-y-2">
                                                            {rows.length === 0 ? (
                                                                <p className="text-xs text-[#6e747c]">No linked Lupon case or verified derogatory finding found for this resident.</p>
                                                            ) : rows.map((r, i) => (
                                                                <div key={i} className="rounded border border-[#eef1f5] bg-white/70 px-2 py-1.5 text-xs">
                                                                    <div className="font-medium text-ink-strong">{r.record_source} - {r.official_reference_number || 'No reference'}</div>
                                                                    <div className="text-[#6e747c]">{r.resident_role || 'Role'} | {r.record_date || 'No date'} | {r.case_disposition || 'No disposition'} | {(r.verification_status || 'for_review').replaceAll('_', ' ')}</div>
                                                                </div>
                                                            ))}
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })()}

                                        {requestDetails.no_derogatory && (
                                            <div className="rounded-lg border border-amber-200 bg-amber-50/40 p-3">
                                                <p className="text-[10px] font-semibold tracking-wide text-amber-900 uppercase">No Derogatory Review Checklist</p>
                                                <p className="mt-1 text-[11px] text-amber-900">Confidential staff review only. Review linked Lupon cases and authorized verification records before clearance.</p>
                                                <div className="mt-2 space-y-2 text-sm">
                                                    <label className="flex items-center gap-2"><input type="checkbox" checked={noDerogatoryDraft.lupon_record_check} onChange={e=>setNoDerogatoryDraft(d=>({...d,lupon_record_check:e.target.checked}))} /> Lupon case/record verification check completed</label>
                                                    <label className="block text-xs text-[#6e747c]">Clearance status
                                                        <select value={noDerogatoryDraft.clearance_status} onChange={e=>setNoDerogatoryDraft(d=>({...d,clearance_status:e.target.value}))} className="mt-1 w-full rounded border px-2 py-1 text-sm"><option value="pending">Pending</option><option value="cleared">Cleared</option><option value="not_cleared">Not Cleared</option><option value="on_hold">On Hold</option></select>
                                                    </label>
                                                    <label className="block text-xs text-[#6e747c]">Confidential notes
                                                        <textarea value={noDerogatoryDraft.clerk_notes} onChange={e=>setNoDerogatoryDraft(d=>({...d,clerk_notes:e.target.value}))} className="mt-1 w-full rounded border px-2 py-1 text-sm" rows={3} />
                                                    </label>
                                                    <div className="flex items-center gap-2">
                                                        <button type="button" onClick={()=>void saveNoDerogatoryReview()} className="rounded bg-brand px-3 py-1.5 text-xs font-semibold text-white">Save Checklist</button>
                                                        <span className="text-[11px] text-[#6e747c]">{requestDetails.no_derogatory.revalidation_required ? 'Revalidation required before clearance/release.' : 'Checklist captured.'}</span>
                                                    </div>
                                                    {!requestDetails.no_derogatory.enabled && <p className="text-[11px] text-amber-800">No Derogatory certificate type is disabled by default in production until policy configuration is completed.</p>}
                                                </div>
                                            </div>
                                        )}

                                        {requestDetails.collection &&
                                            requestDetails.status !==
                                                'For Payment' && (
                                                <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-900">
                                                    <p className="font-semibold">
                                                        Payment recorded in the
                                                        financial ledger
                                                    </p>
                                                    <p>
                                                        {requestDetails.collection
                                                            .is_waived
                                                            ? `Waived — ${requestDetails.collection.waive_reason ?? 'No reason recorded'}`
                                                            : `OR ${requestDetails.collection.or_number ?? '—'} · ₱${requestDetails.collection.amount}`}
                                                    </p>
                                                    {requestDetails.collection.verified_at && (
                                                        <p className="text-emerald-800">
                                                            Verified{' '}
                                                            {
                                                                requestDetails
                                                                    .collection
                                                                    .verified_at
                                                            }
                                                        </p>
                                                    )}
                                                </div>
                                            )}

                                        {(requestDetails.canAssessFee ??
                                            requestDetails.fee_assessment_allowed) && (
                                            <div className="border-brand/30 shadow-card rounded-lg border bg-[#f7f5ee] p-3.5">
                                                <p className="text-brand mb-2 text-[10px] font-semibold tracking-wide uppercase">
                                                    Payment Assessment
                                                </p>
                                                <p className="text-ink-muted mb-3 text-[11px]">
                                                    Current assessment:{' '}
                                                    {formatClerkFee(
                                                        requestDetails.fee,
                                                        requestDetails.feeAssessmentState,
                                                    )}
                                                </p>
                                                <div className="mb-3 flex flex-wrap gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setFeeAssessmentMode(
                                                                'paid',
                                                            )
                                                        }
                                                        className={`rounded-lg border px-3 py-1.5 text-xs font-semibold ${
                                                            feeAssessmentMode ===
                                                            'paid'
                                                                ? 'border-brand bg-brand text-white'
                                                                : 'border-line bg-white text-ink'
                                                        }`}
                                                    >
                                                        With Payment
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setFeeAssessmentMode(
                                                                'free',
                                                            )
                                                        }
                                                        className={`rounded-lg border px-3 py-1.5 text-xs font-semibold ${
                                                            feeAssessmentMode ===
                                                            'free'
                                                                ? 'border-brand bg-brand text-white'
                                                                : 'border-line bg-white text-ink'
                                                        }`}
                                                    >
                                                        Free of Charge
                                                    </button>
                                                </div>
                                                <div className="space-y-3">
                                                    {feeAssessmentMode === '' ? (
                                                        <p className="text-ink-muted text-[11px]">Select With Payment or Free of Charge to continue.</p>
                                                    ) : feeAssessmentMode === 'paid' ? (
                                                        <label className="text-ink block text-[11px] font-medium">
                                                            Amount to collect (₱)
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                step="1"
                                                                value={feeAssessmentDraft}
                                                                onChange={(event) => setFeeAssessmentDraft(event.target.value)}
                                                                className="border-line bg-surface text-ink-strong mt-1 w-full rounded-lg border px-3 py-1.5 text-sm"
                                                            />
                                                        </label>
                                                    ) : (
                                                        <label className="text-ink block text-[11px] font-medium">
                                                            Basis for exemption
                                                            <input
                                                                type="text"
                                                                value={feeExemptionBasisDraft}
                                                                onChange={(event) => setFeeExemptionBasisDraft(event.target.value)}
                                                                placeholder="e.g. Indigent resident"
                                                                className="border-line bg-surface text-ink-strong mt-1 w-full rounded-lg border px-3 py-1.5 text-sm"
                                                            />
                                                        </label>
                                                    )}
                                                    {requestDetails.feeAssessmentState ? (
                                                        <label className="text-ink block text-[11px] font-medium">
                                                            Reason for change (if updating assessment)
                                                            <input
                                                                type="text"
                                                                value={feeAssessmentReasonDraft}
                                                                onChange={(event) => setFeeAssessmentReasonDraft(event.target.value)}
                                                                className="border-line bg-surface text-ink-strong mt-1 w-full rounded-lg border px-3 py-1.5 text-sm"
                                                            />
                                                        </label>
                                                    ) : null}
                                                </div>
                                            </div>
                                        )}

                                        {requestDetails.feeAssessmentState && (
                                            <div className="bg-canvas rounded-lg border border-[#c2cbd4] px-3 py-2 text-[11px] text-[#6e747c]">
                                                <p>
                                                    Assessment:{' '}
                                                    {requestDetails.feeAssessmentState ===
                                                    'free'
                                                        ? 'Free of Charge'
                                                        : 'With Payment'}
                                                </p>
                                                {requestDetails.feeAssessedAt && (
                                                    <p>
                                                        Assessed on{' '}
                                                        {
                                                            requestDetails.feeAssessedAt
                                                        }
                                                    </p>
                                                )}
                                                {requestDetails.feeExemptionBasis && (
                                                    <p>
                                                        Basis:{' '}
                                                        {
                                                            requestDetails.feeExemptionBasis
                                                        }
                                                    </p>
                                                )}
                                            </div>
                                        )}

                                        {requestDetails.status === 'For Payment' && !requestDetails.payment_confirmed_at && !requestDetails.collection && (
                                            <div className="flex items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3">
                                                <p className="text-xs text-amber-900">Unpaid draft saved for payment. You can reopen it to correct details before actual payment.</p>
                                                <button type="button" onClick={() => void handleReopenDraft()} className="rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100">Reopen Draft</button>
                                            </div>
                                        )}

                                        {requestDetails.canRequestPayment && (
                                            <div className="border-brand/30 shadow-card flex flex-col gap-2 rounded-lg border bg-[#f7f5ee] p-3.5 sm:flex-row sm:items-center sm:justify-between">
                                                <p className="text-ink text-xs">
                                                    Fee assessment is complete.
                                                    Send this request to the
                                                    resident for payment.
                                                </p>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        void handleRequestPayment()
                                                    }
                                                    disabled={requestPaymentLoading}
                                                    className="bg-brand shadow-card hover:bg-brand-deep inline-flex shrink-0 items-center justify-center rounded-lg px-3.5 py-1.5 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                                                >
                                                    {requestPaymentLoading
                                                        ? 'Sending...'
                                                        : 'Request Payment'}
                                                </button>
                                            </div>
                                        )}

                                        {(requestDetails.status === 'For Payment' && requestDetails.canConfirmPayment) && (
                                            <div className="border-brand/30 shadow-card rounded-lg border bg-[#f7f5ee] p-3.5 space-y-3">
                                                <p className="text-brand text-[10px] font-semibold tracking-wide uppercase">Payment Confirmation</p>
                                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                                    <label className="text-ink text-[11px] font-medium">
                                                        Amount to collect (₱)
                                                        <input type="number" min="0" step="0.01" value={paymentAmountDraft} disabled={actionLoading || waivePaymentDraft} onChange={(e) => setPaymentAmountDraft(e.target.value)} className="border-line text-ink mt-1 w-full rounded-lg border bg-white px-3 py-1.5 text-sm disabled:opacity-60" />
                                                    </label>
                                                    <label className="text-ink text-[11px] font-medium">
                                                        Official receipt number
                                                        <input type="text" value={paymentOrDraft} disabled={actionLoading || waivePaymentDraft} onChange={(e) => setPaymentOrDraft(e.target.value)} placeholder="e.g. OR-2026-0001" className="border-line text-ink mt-1 w-full rounded-lg border bg-white px-3 py-1.5 text-sm disabled:opacity-60" />
                                                    </label>
                                                </div>
                                                <p className="text-ink-muted text-[11px]">Date: Recorded automatically on confirmation</p>
                                                <label className="text-ink flex items-center gap-2 text-xs">
                                                    <input type="checkbox" checked={waivePaymentDraft} disabled={actionLoading} onChange={(e) => { setWaivePaymentDraft(e.target.checked); setPaymentAmountDraft(e.target.checked ? '0' : requestDetails.fee); }} className="border-line rounded" />
                                                    Payment is waived
                                                </label>
                                                {waivePaymentDraft && (
                                                    <label className="text-ink block text-[11px] font-medium">
                                                        Waiver reason
                                                        <textarea rows={2} value={waiveReasonDraft} disabled={actionLoading} onChange={(e) => setWaiveReasonDraft(e.target.value)} className="border-line text-ink mt-1 w-full rounded-lg border bg-white px-3 py-1.5 text-sm" />
                                                    </label>
                                                )}
                                                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                                    <div>
                                                        <p className="text-ink-strong text-xs font-medium">Fee Due: {formatClerkFee(requestDetails.fee, requestDetails.feeAssessmentState)}</p>
                                                        <p className="text-ink-muted text-[11px]">Confirming payment records a verified collection in the financial ledger and advances the request to Processing.</p>
                                                    </div>
                                                    <button type="button" onClick={() => void handleConfirmPayment()} disabled={actionLoading || (!waivePaymentDraft && (!paymentOrDraft.trim() || paymentAmountDraft.trim() === ''))} className="bg-brand shadow-card hover:bg-brand-deep inline-flex shrink-0 items-center justify-center rounded-lg px-3.5 py-1.5 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60">
                                                        {actionLoading ? 'Confirming...' : 'Confirm Payment Received'}
                                                    </button>
                                                </div>
                                            </div>
                                        )}

                                        {requestDetails.status === 'For Payment' && !requestDetails.canConfirmPayment && (
                                            <p className="text-ink-muted text-xs">Payment has been requested from the resident. Awaiting collection details to confirm payment.</p>
                                        )}

                                        {requestDetails.status === 'Ready for Claim' && (
                                            <div className="border-brand/30 shadow-card rounded-lg border bg-[#f7f5ee] p-3.5 space-y-2">
                                                <p className="text-brand text-[10px] font-semibold tracking-wide uppercase">Release</p>
                                                <p className="text-ink text-xs">Certificate has been issued and is ready for physical release to resident.</p>
                                                {!showReleaseConfirm ? (
                                                    <button type="button" onClick={() => setShowReleaseConfirm(true)} className="bg-brand shadow-card hover:bg-brand-deep inline-flex items-center justify-center rounded-lg px-3.5 py-1.5 text-xs font-semibold text-white">Confirm Physical Handover (Release)</button>
                                                ) : (
                                                    <div className="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-2.5">
                                                        <p className="text-xs font-medium text-amber-900">Confirm that the physical certificate was handed over to the resident?</p>
                                                        <div className="flex gap-2">
                                                            <button type="button" onClick={() => void handleConfirmRelease()} disabled={actionLoading} className="bg-brand hover:bg-brand rounded px-3 py-1 text-xs font-semibold text-white disabled:opacity-60">{actionLoading ? 'Releasing...' : 'Yes, Confirm Handover'}</button>
                                                            <button type="button" onClick={() => setShowReleaseConfirm(false)} className="border-line text-ink hover:bg-canvas rounded border bg-white px-3 py-1 text-xs font-medium">Cancel</button>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        )}

                                        {requestDetails.status === 'Released' && <p className="text-brand-deep text-xs font-medium">Certificate released and handed over to resident. Lifecycle is complete.</p>}
                                        {requestDetails.status === 'Rejected' && <p className="text-xs font-medium text-red-800">This certificate request was rejected.</p>}
                                        {requestDetails.status === 'Cancelled' && <p className="text-ink-muted text-xs font-medium">This request was cancelled by the resident. It remains in All Records for history and audit.</p>}

                                        {requestDetails.details_fields.length >
                                        0 ? (
                                            <div>
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Reviewed Certificate Details
                                                </p>
                                                <div className="grid gap-3 rounded-lg border border-[#c2cbd4] p-3 sm:grid-cols-2">
                                                    {requestDetails.details_fields.map(
                                                        (field) => (
                                                            <label
                                                                key={field.key}
                                                                className="text-xs font-medium text-[#6e747c]"
                                                            >
                                                                {field.label}
                                                                <input
                                                                    type={
                                                                        field.type
                                                                    }
                                                                    min={
                                                                        field.min
                                                                    }
                                                                    max={
                                                                        field.max
                                                                    }
                                                                    value={
                                                                        detailDraft[
                                                                            field
                                                                                .key
                                                                        ] ?? ''
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setDetailDraft(
                                                                            (
                                                                                current,
                                                                            ) => ({
                                                                                ...current,
                                                                                [field.key]:
                                                                                    event
                                                                                        .target
                                                                                        .value,
                                                                            }),
                                                                        )
                                                                    }
                                                                    className="text-ink-strong focus:border-brand mt-1 w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm outline-none"
                                                                />
                                                            </label>
                                                        ),
                                                    )}
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        void saveRequestDetails()
                                                    }
                                                    disabled={savingDetails}
                                                    className="bg-brand hover:bg-brand-deep mt-2 rounded-lg px-3 py-1.5 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                                                >
                                                    {savingDetails
                                                        ? 'Saving...'
                                                        : 'Save Details'}
                                                </button>

                                                {requestDetailsWereRevised &&
                                                    requestDetails
                                                        .original_details
                                                        .length > 0 && (
                                                        <div className="bg-surface mt-3 rounded-lg border border-[#c2cbd4] p-3">
                                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                                Originally
                                                                Submitted
                                                            </p>
                                                            <div className="divide-y divide-[#eef1f5]">
                                                                {requestDetails.original_details.map(
                                                                    (
                                                                        detail,
                                                                    ) => (
                                                                        <div
                                                                            key={
                                                                                detail.label
                                                                            }
                                                                            className="grid gap-1 py-1.5 text-sm sm:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]"
                                                                        >
                                                                            <span className="text-[#6e747c]">
                                                                                {
                                                                                    detail.label
                                                                                }
                                                                            </span>
                                                                            <span className="text-ink-strong">
                                                                                {
                                                                                    detail.value
                                                                                }
                                                                            </span>
                                                                        </div>
                                                                    ),
                                                                )}
                                                            </div>
                                                        </div>
                                                    )}
                                            </div>
                                        ) : requestDetails.details.length >
                                          0 ? (
                                            <div>
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Certificate Details
                                                </p>
                                                <div className="divide-y divide-[#eef1f5] rounded-lg border border-[#c2cbd4]">
                                                    {requestDetails.details.map(
                                                        (detail) => (
                                                            <div
                                                                key={
                                                                    detail.label
                                                                }
                                                                className="grid gap-1 px-3 py-2 text-sm sm:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]"
                                                            >
                                                                <span className="text-[#6e747c]">
                                                                    {
                                                                        detail.label
                                                                    }
                                                                </span>
                                                                <span className="text-ink-strong font-medium">
                                                                    {
                                                                        detail.value
                                                                    }
                                                                </span>
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                            </div>
                                        ) : null}

                                        {requestDetails.notes && (
                                            <div>
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Resident Notes
                                                </p>
                                                <p className="bg-surface text-ink rounded-lg border border-[#c2cbd4] p-3 text-sm whitespace-pre-wrap">
                                                    {requestDetails.notes}
                                                </p>
                                            </div>
                                        )}

                                        <StatusHistoryTimeline
                                            history={requestDetails.status_history}
                                            internal
                                        />
                                    </div>
                                ) : null}
                            </div>
                            <div className="flex shrink-0 items-center justify-between gap-2 border-t border-[#c2cbd4] bg-white px-5 py-3">
                                <div>
                                    {requestDetails && requestDetails.status === 'Pending' && (requestDetails.allowed_statuses?.includes('Rejected')) && (
                                        <button
                                            type="button"
                                            onClick={() => { setRejectReasonDraft(''); setRequestActionError(null); setRejectPopupOpen(true); }}
                                            disabled={actionLoading || rejecting}
                                            className="rounded-lg border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60"
                                        >
                                            Reject Request
                                        </button>
                                    )}
                                </div>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={closeRequestDetails}
                                        className="rounded-lg border border-[#c2cbd4] bg-white px-4 py-2 text-sm font-medium text-ink hover:bg-surface"
                                    >
                                        Close
                                    </button>
                                    {requestDetails?.status === 'Processing' && !requestDetails.issuance && requestDetails.template_available && (
                                        <button
                                            type="button"
                                            onClick={() => handleInitiateIssuance(requestDetails)}
                                            disabled={actionLoading || savingFeeAssessment || rejecting}
                                            className="bg-brand hover:bg-brand-deep rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                                        >
                                            Continue Processing
                                        </button>
                                    )}
                                    {requestDetails?.status === 'For Payment' && !requestDetails.issuance && requestDetails.template_available && (
                                        <button
                                            type="button"
                                            onClick={() => handleInitiateIssuance(requestDetails)}
                                            disabled={actionLoading || savingFeeAssessment || rejecting}
                                            className="bg-brand hover:bg-brand-deep rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                                        >
                                            Confirm Payment &amp; Issue
                                        </button>
                                    )}
                                    {requestDetails?.status === 'Ready for Claim' && requestDetails.issuance?.id && (
                                        <button
                                            type="button"
                                            onClick={() => void openIssuanceDetails(requestDetails.issuance!.id)}
                                            className="rounded-lg border border-[#c2cbd4] bg-white px-4 py-2 text-sm font-medium text-ink hover:bg-surface"
                                        >
                                            View Certificate
                                        </button>
                                    )}
                                    {requestDetails?.status === 'Released' && requestDetails.issuance?.id && (
                                        <button
                                            type="button"
                                            onClick={() => void openIssuanceDetails(requestDetails.issuance!.id)}
                                            className="rounded-lg border border-[#c2cbd4] bg-white px-4 py-2 text-sm font-medium text-ink hover:bg-surface"
                                        >
                                            View / Reprint
                                        </button>
                                    )}
                                    {requestDetails && (requestDetails.status === 'Pending' || (requestDetails.canIssue && !requestDetails.issuance && requestDetails.status !== 'Processing' && requestDetails.status !== 'For Payment')) && requestDetails.template_available && (
                                        <button
                                            type="button"
                                            onClick={async () => {
                                                let latest: RequestDetails | null = requestDetails;
                                                if (latest.fee_assessment_allowed && !latest.feeAssessmentState) {
                                                    if (feeAssessmentMode === '') { setRequestActionError('Select With Payment or Free of Charge before processing.'); return; }
                                                    latest = await saveFeeAssessment();
                                                    if (!latest) return;
                                                }
                                                if (latest.canIssue && !latest.issuance) {
                                                    handleInitiateIssuance(latest);
                                                    return;
                                                }
                                                if (latest.status === 'Pending') {
                                                    await handleStartProcessing(latest);
                                                }
                                            }}
                                            disabled={actionLoading || savingFeeAssessment || rejecting || (requestDetails.fee_assessment_allowed && !requestDetails.feeAssessmentState && feeAssessmentMode === '')}
                                            className="bg-brand hover:bg-brand-deep rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                                        >
                                            {actionLoading || savingFeeAssessment ? 'Processing...' : 'Process Certificate'}
                                        </button>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                {rejectPopupOpen && requestDetails && (
                    <div className="fixed inset-0 z-[70] flex items-center justify-center bg-black/40 p-4" role="dialog" aria-modal="true" aria-labelledby="reject-request-title">
                        <div className="w-full max-w-md rounded-xl bg-white shadow-xl">
                            <div className="border-b border-[#c2cbd4] px-5 py-4">
                                <h3 id="reject-request-title" className="text-base font-semibold text-ink-strong">Reject Certificate Request</h3>
                                <p className="mt-1 text-xs text-ink-muted">Provide a clear reason. This will be recorded in status history and visible to the resident.</p>
                            </div>
                            <div className="px-5 py-4 space-y-3">
                                <label className="block text-xs font-medium text-ink">
                                    Rejection reason <span className="text-red-600">*</span>
                                    <textarea
                                        rows={3}
                                        value={rejectReasonDraft}
                                        onChange={(e) => setRejectReasonDraft(e.target.value)}
                                        disabled={rejecting}
                                        className="mt-1 w-full rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm outline-none focus:border-brand"
                                        placeholder="Enter the reason for rejection"
                                    />
                                </label>
                                {requestActionError && <p className="text-xs text-red-700">{requestActionError}</p>}
                            </div>
                            <div className="flex justify-end gap-2 border-t border-[#c2cbd4] px-5 py-3">
                                <button type="button" onClick={() => { if (!rejecting) setRejectPopupOpen(false); }} className="rounded-lg border border-[#c2cbd4] bg-white px-4 py-2 text-sm font-medium text-ink hover:bg-surface disabled:opacity-60" disabled={rejecting}>Cancel</button>
                                <button type="button" onClick={() => void handleRejectRequest()} disabled={rejecting || rejectReasonDraft.trim() === ''} className="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-60">
                                    {rejecting ? 'Rejecting...' : 'Confirm Rejection'}
                                </button>
                            </div>
                        </div>
                    </div>
                )}

                {issuanceDetailsOpen && (
                    <div
                        className="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-4"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="issuance-details-title"
                    >
                        <div className="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-lg bg-white shadow-xl">
                            <div className="bg-brand flex shrink-0 items-center justify-between px-5 py-3 text-white">
                                <div>
                                    <h3
                                        id="issuance-details-title"
                                        className="text-lg font-semibold"
                                    >
                                        Issued Certificate
                                    </h3>
                                    <p className="text-xs text-white/80">
                                        Read-only archival record. Editing is
                                        disabled.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={closeIssuanceDetails}
                                    aria-label="Close issued certificate details"
                                    className="text-xl font-semibold text-white/80 hover:text-white"
                                >
                                    &times;
                                </button>
                            </div>

                            <div className="min-h-0 flex-1 overflow-y-auto p-5">
                                {issuanceDetailsLoading ? (
                                    <p className="py-10 text-center text-sm text-[#6e747c]">
                                        Loading issued certificate…
                                    </p>
                                ) : issuanceDetailsError ? (
                                    <div className="space-y-3">
                                        <p
                                            role="alert"
                                            className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800"
                                        >
                                            {issuanceDetailsError}
                                        </p>
                                        {!issuanceDetails && (
                                            <button
                                                type="button"
                                                onClick={closeIssuanceDetails}
                                                className="border-line text-ink hover:bg-canvas rounded-lg border bg-white px-3 py-1.5 text-sm font-medium"
                                            >
                                                Close
                                            </button>
                                        )}
                                    </div>
                                ) : issuanceDetails ? (
                                    <div className="space-y-5">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="border-brand-muted bg-brand-soft text-brand-deep inline-flex rounded-full border px-2.5 py-0.5 text-xs font-semibold">
                                                Issued
                                            </span>
                                            <span className="text-ink-strong font-mono text-sm font-semibold">
                                                {issuanceDetails.reference}
                                            </span>
                                        </div>

                                        <div className="bg-surface grid gap-3 rounded-lg border border-[#c2cbd4] p-4 text-sm sm:grid-cols-2">
                                            <ReadOnlyField
                                                label="Certificate Type"
                                                value={
                                                    issuanceDetails.certificate_type
                                                }
                                            />
                                            <ReadOnlyField
                                                label="Control No."
                                                value={
                                                    issuanceDetails.control_no ??
                                                    '—'
                                                }
                                            />
                                            <ReadOnlyField
                                                label="Issued At"
                                                value={
                                                    issuanceDetails.issued_at
                                                }
                                            />
                                            <ReadOnlyField
                                                label="Issued By"
                                                value={
                                                    issuanceDetails.issued_by
                                                }
                                            />
                                            <ReadOnlyField
                                                label="Fee"
                                                value={`₱${issuanceDetails.fee}`}
                                            />
                                            <ReadOnlyField
                                                label="Purok"
                                                value={
                                                    issuanceDetails.purok ?? '—'
                                                }
                                            />
                                        </div>

                                        <div>
                                            <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                Resident
                                            </p>
                                            <div className="rounded-lg border border-[#c2cbd4] p-3 text-sm">
                                                <p className="text-ink-strong font-medium">
                                                    {
                                                        issuanceDetails.resident
                                                            .name
                                                    }
                                                </p>
                                                <p className="text-xs text-[#6e747c]">
                                                    {issuanceDetails.resident
                                                        .resident_number ?? '—'}
                                                </p>
                                            </div>
                                        </div>

                                        {(issuanceDetails.purpose ||
                                            issuanceDetails.business_name ||
                                            issuanceDetails.business_address) && (
                                            <div>
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Request Details
                                                </p>
                                                <div className="grid gap-3 rounded-lg border border-[#c2cbd4] p-3 text-sm sm:grid-cols-2">
                                                    {issuanceDetails.purpose && (
                                                        <ReadOnlyField
                                                            label="Purpose"
                                                            value={
                                                                issuanceDetails.purpose
                                                            }
                                                        />
                                                    )}
                                                    {issuanceDetails.business_name && (
                                                        <ReadOnlyField
                                                            label="Business Name"
                                                            value={
                                                                issuanceDetails.business_name
                                                            }
                                                        />
                                                    )}
                                                    {issuanceDetails.business_address && (
                                                        <ReadOnlyField
                                                            label="Business Address"
                                                            value={
                                                                issuanceDetails.business_address
                                                            }
                                                        />
                                                    )}
                                                </div>
                                            </div>
                                        )}

                                        {issuanceDetails.linked_request && (
                                            <div>
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Linked Request
                                                </p>
                                                <div className="rounded-lg border border-[#c2cbd4] p-3 text-sm">
                                                    <p className="text-ink-strong font-mono text-xs font-medium">
                                                        {
                                                            issuanceDetails
                                                                .linked_request
                                                                .reference
                                                        }
                                                    </p>
                                                    <p className="mt-1 text-xs text-[#6e747c]">
                                                        Submitted{' '}
                                                        {
                                                            issuanceDetails
                                                                .linked_request
                                                                .submitted_at
                                                        }
                                                    </p>
                                                </div>
                                            </div>
                                        )}

                                        {issuanceDetails.details.length > 0 && (
                                            <div>
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Certificate Details
                                                </p>
                                                <div className="divide-y divide-[#eef1f5] rounded-lg border border-[#c2cbd4]">
                                                    {issuanceDetails.details.map(
                                                        (detail) => (
                                                            <div
                                                                key={
                                                                    detail.label
                                                                }
                                                                className="grid gap-1 px-3 py-2 text-sm sm:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]"
                                                            >
                                                                <span className="text-[#6e747c]">
                                                                    {
                                                                        detail.label
                                                                    }
                                                                </span>
                                                                <span className="text-ink-strong font-medium">
                                                                    {
                                                                        detail.value
                                                                    }
                                                                </span>
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                            </div>
                                        )}

                                        {issuanceDetails.notes && (
                                            <div>
                                                <p className="mb-2 text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                                                    Resident Notes
                                                </p>
                                                <p className="bg-surface text-ink rounded-lg border border-[#c2cbd4] p-3 text-sm whitespace-pre-wrap">
                                                    {issuanceDetails.notes}
                                                </p>
                                            </div>
                                        )}

                                        {!issuanceDetails.template_available && (
                                            <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                                The original template for this
                                                certificate is not available in
                                                this environment, so a reprint
                                                cannot be produced.
                                            </p>
                                        )}
                                    </div>
                                ) : null}
                            </div>

                            <div className="flex shrink-0 flex-col gap-2 border-t border-[#c2cbd4] bg-white px-5 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <p className="text-xs text-[#6e747c]">
                                    Re-printing never creates a new issuance or
                                    changes the stored record.
                                </p>
                                <div className="flex justify-end gap-2">
                                    <button
                                        type="button"
                                        onClick={closeIssuanceDetails}
                                        className="border-line text-ink hover:bg-canvas rounded-lg border bg-white px-4 py-2 text-sm font-medium"
                                    >
                                        Close
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => void reprintIssuance()}
                                        disabled={
                                            reprintLoading ||
                                            !issuanceDetails ||
                                            !issuanceDetails.template_available
                                        }
                                        className="bg-brand shadow-card hover:bg-brand-deep rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                                    >
                                        {reprintLoading
                                            ? 'Preparing reprint...'
                                            : 'Re-Print'}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </ClerkLayout>
    );
}

function ReadOnlyField({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <p className="text-[10px] font-semibold tracking-wide text-[#6e747c] uppercase">
                {label}
            </p>
            <p className="text-ink-strong mt-0.5 font-medium break-words">
                {value}
            </p>
        </div>
    );
}
