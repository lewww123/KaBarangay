import BirthdateInput from "@/components/BirthdateInput";
import { Deferred, Head, router, useForm, usePage } from "@inertiajs/react";
import {
    ChevronLeft,
    ChevronRight,
    Home,
    MoreHorizontal,
    Search,
    ShieldCheck,
    UserRoundPlus,
    Users,
} from "lucide-react";
import type { LucideIcon } from "lucide-react";
import {
    FormEvent,
    type ReactNode,
    type RefObject,
    useEffect,
    useRef,
    useState,
} from "react";
import { QRCodeSVG } from "qrcode.react";
import AdminPageSkeleton from "@/components/AdminPageSkeleton";
import ProfilingEditor, {
    invalidateProfilingCache,
    type ResidentListPayload,
} from "@/components/ProfilingEditor";
import {
    IncomeProfileEditor,
    IncomeSummary,
    invalidateIncomeCache,
} from "@/components/IncomeProfileEditor";
import RbimMemberSummary from "@/components/RbimMemberSummary";
import ProfilingResidentsModal from "@/components/ProfilingResidentsModal";
import {
    CommunityProfilePanel,
    FamiliesTab,
    invalidateFamilyDetailCache,
} from "@/components/CommunityProfiling";
import type {
    CommunityProfileStats,
    FamilyRow,
    ProfilingSummary,
} from "@/components/CommunityProfiling";
import AdminLayout from "@/layouts/AdminLayout";
import useLivePendingAccounts from "@/hooks/useLivePendingAccounts";
import {
    ProfileModalHeader,
    type ProfileCrumb,
} from "@/components/profile-navigation";

type Sector = {
    id: number;
    name: string;
    slug: string;
};

type RegistrationDocument = {
    id: number;
    type: string;
    label: string;
    mime_type: string | null;
    file_size: number | null;
    verification_status: string;
    url: string;
    is_image: boolean;
    is_superseded?: boolean;
    superseded_at?: string | null;
    sector_slug?: string | null;
};

type PendingRegistration = {
    id: number;
    reference: string;
    first_name: string;
    middle_name: string | null;
    last_name: string;
    suffix: string | null;
    birthdate: string;
    sex: string;
    civil_status: string;
    address_line: string;
    mobile: string;
    email: string | null;
    barangay: string | null;
    purok_id?: number | null;
    purok: string | null;
    sectors: Sector[];
    documents: RegistrationDocument[];
    status: "pending" | "needs_correction" | "rejected" | "approved";
    submitted_at: string | null;
    review_notes?: string | null;
    reviewed_at?: string | null;
    last_resubmitted_at?: string | null;
    correction_field_options?: string[];
    correction_document_options?: string[];
    decision_notification?: {
        id: number;
        status: string;
        attempts: number;
    } | null;
    has_verified_derogatory_record?: boolean;
    has_lupon_case_for_review?: boolean;
};

type ResidentCandidate = {
    id: number;
    resident_number: string;
    full_name: string;
    birthdate: string | null;
    sex: string | null;
    purok: string | null;
    email: string | null;
    status: string;
    account_exists: boolean;
    account_active: boolean;
    qr_suggested?: boolean;
};

type Stats = {
    totalResidents: number;
    activeResidents: number;
    verifiedAccounts: number;
    officialRecords: number;
    pendingRegistrations: number;
    totalHouseholds: number;
};

type TabCounts = {
    allResidents?: number;
    households?: number;
    addedByAdmin?: number;
    pendingRegistrations?: number;
    needsCorrectionRegistrations?: number;
    rejectedRegistrations?: number;
};

type ProfilingStatusFilter = "all" | "complete" | "incomplete" | "not_started";

type AssignmentFilter = "all" | "assigned" | "unassigned";

type Purok = {
    id: number;
    name: string;
    household_count: number;
    resident_count: number;
};

type Household = {
    id: number;
    code: string;
    head: string;
    purok: string | null;
    members_count: number;
};

type HouseholdMemberDetails = {
    id: number;
    resident_number?: string | null;
    name: string;
    first_name: string;
    last_name: string;
    relationship: string;
    family_id?: number | null;
    family_code?: string | null;
    family_relationship?: string | null;
    birthdate: string | null;
    sex: string | null;
    mobile: string | null;
    email: string | null;
    is_head: boolean;
};

type HouseholdFullDetails = {
    id: number;
    code: string;
    purok_id: number;
    purok_name: string | null;
    head_resident_id: number | null;
    head: {
        id: number;
        name: string;
        mobile: string | null;
        email: string | null;
    } | null;
    members_count: number;
    members: HouseholdMemberDetails[];
    families?: Array<{
        id: number;
        family_code: string;
        family_name: string | null;
        head_resident_id?: number | null;
        head?: { id: number; full_name: string } | null;
        members_count?: number;
        archived_at: string | null;
    }>;
    household_history?: Array<{
        id: number;
        resident_id: number;
        resident_name?: string | null;
        relationship: string | null;
        started_at: string | null;
        ended_at: string | null;
    }>;
    created_at: string | null;
};

type ProfileKind =
    | "householdView"
    | "householdEdit"
    | "familyView"
    | "familyEdit"
    | "residentView"
    | "residentEdit"
    | "profilingResidents";

type ProfileEntry = {
    key: string;
    kind: ProfileKind;
    id: number;
    label: string;
    tab?: Tab;
    residentList?: ResidentListPayload;
};

type FamilyAssignmentAction = "assign" | "change" | "remove";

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

type AllResidentRow = {
    type: "resident";
    id: number;
    reference: string;
    fullName: string;
    birthdate?: string | null;
    sex: string | null;
    purok: string;
    householdId?: number | null;
    householdCode?: string | null;
    familyId?: number | null;
    familyCode?: string | null;
    sectors: Sector[];
    status: string;
    accountActive: boolean | null;
    qrStatus: "active" | "revoked" | "none" | null;
};

type HouseholdRow = Household & {
    families_count?: number;
    families?: Array<{
        id: number;
        family_code: string;
        family_name: string | null;
        archived_at: string | null;
    }>;
};

type ResidentDetails = {
    id: number;
    resident_number: string;
    first_name: string;
    middle_name: string | null;
    last_name: string;
    suffix: string | null;
    birthdate: string | null;
    sex: string | null;
    civil_status: string | null;
    address_line: string | null;
    mobile: string | null;
    email: string | null;
    email_verified: boolean;
    status: string;
    source: string;
    approved_at: string | null;
    barangay: string | null;
    purok_id?: number | null;
    purok: string | null;
    account_exists: boolean;
    account_active: boolean;
    household: {
        id: number;
        code: string;
        head: string | null;
        relationship: string | null;
        members: Array<{
            id: number;
            full_name: string;
            relationship: string | null;
        }>;
    } | null;
    family?: {
        id: number;
        family_code: string;
        family_name: string | null;
        archived_at: string | null;
    } | null;
    family_history?: Array<{
        id: number;
        family_id: number;
        family_code?: string | null;
        family_name?: string | null;
        relationship?: string | null;
        started_at: string | null;
        ended_at: string | null;
    }>;
    household_history?: Array<{
        id: number;
        household_id: number;
        household_code?: string | null;
        relationship?: string | null;
        started_at: string | null;
        ended_at: string | null;
    }>;
    sectors: Sector[];
    designations?: string[];
    staff_assignments?: Array<{
        barangay: string | null;
        department: string | null;
        position: string | null;
    }>;
    decision_notification?: {
        id: number;
        status: string;
        attempts: number;
    } | null;
    has_verified_derogatory_record?: boolean;
    has_lupon_case_for_review?: boolean;
};

type RegistrationDetails = {
    reference: string;
    first_name: string;
    middle_name: string | null;
    last_name: string;
    suffix: string | null;
    birthdate: string | null;
    sex: string | null;
    civil_status: string | null;
    address_line: string | null;
    mobile: string | null;
    email: string | null;
    status: string;
    review_notes: string | null;
    submitted_at: string | null;
    reviewed_at: string | null;
    reviewer: string | null;
    matched_at: string | null;
    last_resubmitted_at: string | null;
    barangay: string | null;
    purok_id?: number | null;
    purok: string | null;
    sectors: Sector[];
    documents: RegistrationDocument[];
    matched_resident: {
        id: number;
        resident_number: string;
        full_name: string;
        birthdate: string | null;
        email: string | null;
        status: string;
        purok: string | null;
        account_exists: boolean;
        account_active: boolean;
    } | null;
    correction_cycles?: Array<{
        cycle_number: number;
        instructions: string;
        field_targets: string[];
        document_targets: string[];
        reviewer: string | null;
        requested_at: string | null;
        resubmitted_at: string | null;
    }>;
};

type DetailsTarget = "resident" | "registration";

type DetailsState = {
    loading: boolean;
    error: string | null;
    type: DetailsTarget;
    resident: ResidentDetails | null;
    registration: RegistrationDetails | null;
};

type SharedIncomeState = {
    available?: boolean;
    collection_enabled?: boolean;
    can_view?: boolean;
    can_edit?: boolean;
    canView?: boolean;
    canEdit?: boolean;
};

type Props = {
    allResidents?: Paginator<AllResidentRow>;
    pendingRegistrations?: Paginator<PendingRegistration>;
    needsCorrectionRegistrations?: Paginator<PendingRegistration>;
    rejectedRegistrations?: Paginator<PendingRegistration>;
    puroks?: Purok[];
    addedByAdmin?: Paginator<Resident>;
    households?: Paginator<HouseholdRow>;
    filters?: {
        search?: string;
        resident_search?: string;
        registration_search?: string;
        purok_id?: number | null;
        tab?: Tab;
        profiling_status?: ProfilingStatusFilter;
        household_assignment?: AssignmentFilter;
        family_assignment?: AssignmentFilter;
    };
    stats?: Stats;
    communityStats?: CommunityProfileStats | null;
    tabCounts?: TabCounts;
    profiling?: { available?: boolean; summary?: ProfilingSummary | null };
    flash?: { success?: string | null; error?: string | null };
};

type Tab =
    | "all"
    | "added_by_admin"
    | "pending"
    | "needs_correction"
    | "rejected"
    | "households"
    | "families";

type ResidentStatus = "active" | "inactive";

type Resident = {
    id: number;
    residentId: string;
    fullName: string;
    sex: string;
    purok: string;
    sectors: Sector[];
    status: ResidentStatus;
    source: string;
    accountExists: boolean;
    accountActive: boolean;
    emailVerified: boolean;
    qrStatus: "active" | "revoked" | "none";
};

type ResidentPaginator = Paginator<Resident>;

type AllResidentsPaginator = Paginator<AllResidentRow>;

type RegistrationPaginator = Paginator<PendingRegistration>;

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

const TAB_DATA_PROP: Record<Tab, string> = {
    all: "allResidents",
    added_by_admin: "addedByAdmin",
    households: "households",
    families: "communityStats",
    pending: "pendingRegistrations",
    needs_correction: "needsCorrectionRegistrations",
    rejected: "rejectedRegistrations",
};

const normalizeTab = (tab?: string): Tab =>
    tab && Object.prototype.hasOwnProperty.call(TAB_DATA_PROP, tab)
        ? (tab as Tab)
        : "all";

const normalizeProfilingStatus = (value?: string): ProfilingStatusFilter =>
    value === "complete" || value === "incomplete" || value === "not_started"
        ? value
        : "all";

const normalizeAssignment = (value?: string): AssignmentFilter =>
    value === "assigned" || value === "unassigned" ? value : "all";

const DEFAULT_TAB: Tab = "all";

const LEGACY_PAGE_PARAM_BY_TAB: Record<Tab, string | null> = {
    all: "all_page",
    added_by_admin: "added_page",
    households: "household_page",
    families: null,
    pending: "pending_page",
    needs_correction: "needs_correction_page",
    rejected: "rejected_page",
};

const householdDetailCache = new Map<
    number,
    { expiresAt: number; details: HouseholdFullDetails }
>();

export function invalidateHouseholdDetailCache(householdId?: number): void {
    if (householdId === undefined) {
        householdDetailCache.clear();
        return;
    }

    householdDetailCache.delete(householdId);
}

const calculateAge = (birthdate?: string | null): string => {
    if (!birthdate) {
        return "—";
    }

    const born = new Date(`${birthdate}T00:00:00`);
    if (Number.isNaN(born.getTime())) {
        return "—";
    }

    const today = new Date();
    let age = today.getFullYear() - born.getFullYear();
    const monthDiff = today.getMonth() - born.getMonth();
    if (
        monthDiff < 0 ||
        (monthDiff === 0 && today.getDate() < born.getDate())
    ) {
        age -= 1;
    }

    return String(Math.max(0, age));
};

type ResidentNavigationOverrides = {
    search?: string;
    page?: number;
    tab?: Tab;
    purok?: number | null;
    profiling_status?: ProfilingStatusFilter;
    household_assignment?: AssignmentFilter;
    family_assignment?: AssignmentFilter;
    all_page?: number;
    added_page?: number;
    household_page?: number;
    pending_page?: number;
    needs_correction_page?: number;
    rejected_page?: number;
    registration_search?: string;
};

export default function Residents({
    allResidents,
    pendingRegistrations,
    needsCorrectionRegistrations,
    rejectedRegistrations,
    puroks = [],
    addedByAdmin,
    households,
    filters,
    communityStats = null,
    stats = {
        totalResidents: 0,
        activeResidents: 0,
        verifiedAccounts: 0,
        officialRecords: 0,
        pendingRegistrations: 0,
        totalHouseholds: 0,
    },
    tabCounts,
    profiling,
    flash,
}: Props) {
    const { props: inertiaProps } = usePage<{
        url?: string;
        auth?: {
            user?: { id?: number; barangay_id?: number | null };
            activeBarangay?: { id?: number | null };
        };
        income?: SharedIncomeState;
    }>();
    const safePuroks = Array.isArray(puroks) ? puroks : [];
    const profilingAvailable = profiling?.available === true;
    const incomeAvailable =
        inertiaProps.income?.collection_enabled === true ||
        inertiaProps.income?.available === true;
    const incomeCanView =
        inertiaProps.income?.can_view === true ||
        inertiaProps.income?.canView === true;
    const incomeCanEdit =
        inertiaProps.income?.can_edit === true ||
        inertiaProps.income?.canEdit === true;
    const [profilingRefreshToken, setProfilingRefreshToken] = useState(0);
    const profilingCacheIdentity = [
        inertiaProps.auth?.user?.id ?? 0,
        inertiaProps.auth?.user?.barangay_id ?? "",
        inertiaProps.auth?.activeBarangay?.id ?? "",
        profilingRefreshToken,
    ].join(":");

    const selectedPurokId =
        typeof filters?.purok_id === "number" ? filters.purok_id : null;
    const selectedProfilingStatus = normalizeProfilingStatus(
        filters?.profiling_status,
    );
    const selectedHouseholdAssignment = normalizeAssignment(
        filters?.household_assignment,
    );
    const selectedFamilyAssignment = normalizeAssignment(
        filters?.family_assignment,
    );
    const initialTab = normalizeTab(filters?.tab);
    const [activeTab, setActiveTab] = useState<Tab>(initialTab);
    const incomingTab = normalizeTab(filters?.tab);

    useEffect(() => {
        setActiveTab((tab) => (tab === incomingTab ? tab : incomingTab));
    }, [incomingTab]);

    const flashKey = flash?.success ? `s:${flash.success}` : flash?.error ? `e:${flash.error}` : null;
    const [visibleFlashKey, setVisibleFlashKey] = useState<string | null>(flashKey);
    useEffect(() => {
        if (!flashKey) {
            setVisibleFlashKey(null);
            return;
        }
        setVisibleFlashKey(flashKey);
        const timer = setTimeout(() => setVisibleFlashKey(null), 4500);
        return () => clearTimeout(timer);
    }, [flashKey]);

    const queueQuery = new URLSearchParams({
        page: String(pendingRegistrations?.current_page ?? 1),
        search: filters?.search ?? filters?.registration_search ?? "",
        ...(selectedPurokId !== null ? { purok: String(selectedPurokId) } : {}),
    }).toString();
    const livePending = useLivePendingAccounts(
        pendingRegistrations,
        queueQuery,
        activeTab === "pending",
    );

    const addedByAdminPaginator: ResidentPaginator =
        addedByAdmin ?? emptyPaginator<Resident>();

    const allPaginator: AllResidentsPaginator =
        allResidents ?? emptyPaginator<AllResidentRow>();

    const pendingPaginator: RegistrationPaginator =
        livePending.data ?? emptyPaginator<PendingRegistration>();

    const needsCorrectionPaginator: RegistrationPaginator =
        needsCorrectionRegistrations ?? emptyPaginator<PendingRegistration>();

    const rejectedPaginator: RegistrationPaginator =
        rejectedRegistrations ?? emptyPaginator<PendingRegistration>();
    const householdPaginator = households ?? emptyPaginator<HouseholdRow>();

    useEffect(() => {
        setTabPages((pages) => ({
            ...pages,
            all: allPaginator.current_page,
            added_by_admin: addedByAdminPaginator.current_page,
            households: householdPaginator.current_page,
            pending: pendingPaginator.current_page,
            needs_correction: needsCorrectionPaginator.current_page,
            rejected: rejectedPaginator.current_page,
        }));
    }, [
        allPaginator.current_page,
        addedByAdminPaginator.current_page,
        householdPaginator.current_page,
        pendingPaginator.current_page,
        needsCorrectionPaginator.current_page,
        rejectedPaginator.current_page,
    ]);

    const allResidentsTotal =
        allResidents != null
            ? allPaginator.total
            : (tabCounts?.allResidents ?? 0);
    const householdTotal =
        households != null
            ? householdPaginator.total
            : (tabCounts?.households ?? 0);
    const addedByAdminTotal =
        addedByAdmin != null
            ? addedByAdminPaginator.total
            : (tabCounts?.addedByAdmin ?? 0);
    const needsCorrectionTotal =
        needsCorrectionRegistrations != null
            ? needsCorrectionPaginator.total
            : (tabCounts?.needsCorrectionRegistrations ?? 0);
    const rejectedTotal =
        rejectedRegistrations != null
            ? rejectedPaginator.total
            : (tabCounts?.rejectedRegistrations ?? 0);
    const pendingTotal =
        livePending.total ??
        (pendingRegistrations != null
            ? pendingPaginator.total
            : (tabCounts?.pendingRegistrations ?? stats.pendingRegistrations));

    const pendingRows = Array.isArray(pendingPaginator.data)
        ? pendingPaginator.data
        : [];

    const needsCorrectionRows = Array.isArray(needsCorrectionPaginator.data)
        ? needsCorrectionPaginator.data
        : [];

    const rejectedRows = Array.isArray(rejectedPaginator.data)
        ? rejectedPaginator.data
        : [];

    const adminAddedResidents = Array.isArray(addedByAdminPaginator.data)
        ? addedByAdminPaginator.data
        : [];

    useEffect(() => {
        if (activeTab === "pending") {
            void livePending.refresh();
        }
    }, [activeTab, livePending.refresh]);

    const initialSearch =
        filters?.search ??
        filters?.resident_search ??
        filters?.registration_search ??
        "";
    const [registrationSearch, setRegistrationSearch] = useState(initialSearch);
    const [approvedSearch, setApprovedSearch] = useState(initialSearch);
    const initialQuery = new URLSearchParams(inertiaProps.url ?? "");
    const initialResidentId = Number(initialQuery.get("resident_id") || 0);
    const [tabPages, setTabPages] = useState<Record<Tab, number>>(() => {
        const legacyPage = (param: string): number =>
            Number(initialQuery.get(param)) || 1;
        const pages: Record<Tab, number> = {
            all: legacyPage("all_page"),
            added_by_admin: legacyPage("added_page"),
            households: legacyPage("household_page"),
            families: 1,
            pending: legacyPage("pending_page"),
            needs_correction: legacyPage("needs_correction_page"),
            rejected: legacyPage("rejected_page"),
        };
        pages[initialTab] =
            Number(initialQuery.get("page")) || pages[initialTab];

        return pages;
    });
    const [directoryLoading, setDirectoryLoading] = useState(false);
    const [directoryError, setDirectoryError] = useState<string | null>(
        flash?.error ?? null,
    );
    const lastQueriedByTab = useRef<Record<Tab, string>>({
        all: initialSearch.trim(),
        added_by_admin: initialSearch.trim(),
        households: initialSearch.trim(),
        families: initialSearch.trim(),
        pending: initialSearch.trim(),
        needs_correction: initialSearch.trim(),
        rejected: initialSearch.trim(),
    });
    const [selectedApplication, setSelectedApplication] =
        useState<PendingRegistration | null>(null);
    const [correctingApplication, setCorrectingApplication] =
        useState<PendingRegistration | null>(null);
    const [rejectingApplication, setRejectingApplication] =
        useState<PendingRegistration | null>(null);
    const [rejectionReason, setRejectionReason] = useState("");
    const [emailSafeRejectionReason, setEmailSafeRejectionReason] =
        useState("");
    const [rejectError, setRejectError] = useState("");
    const [processingReject, setProcessingReject] = useState(false);

    const [processingApproveId, setProcessingApproveId] = useState<
        number | null
    >(null);
    const [approveError, setApproveError] = useState("");
    const [residentActionError, setResidentActionError] = useState("");

    const [details, setDetails] = useState<DetailsState | null>(null);
    const detailsRequestId = useRef(0);
    const householdRequestId = useRef(0);
    const [familyProfileRequest, setFamilyProfileRequest] = useState<
        number | null
    >(null);
    const [familyEditRequest, setFamilyEditRequest] = useState<number | null>(
        null,
    );
    const [familyViewDismissToken, setFamilyViewDismissToken] = useState(0);
    const [profileStack, setProfileStack] = useState<ProfileEntry[]>([]);
    const initialResidentHandled = useRef(false);
    useEffect(() => {
        if (initialResidentHandled.current || initialResidentId <= 0) return;
        initialResidentHandled.current = true;
        openResidentDetails(initialResidentId, { push: false });
    }, [initialResidentId, openResidentDetails]);
    const [profilingResidentList, setProfilingResidentList] =
        useState<ResidentListPayload | null>(null);
    const [profilingDirty, setProfilingDirty] = useState(false);
    const [profileReturnTab, setProfileReturnTab] = useState<Tab | null>(null);
    const [profileScrollPositions, setProfileScrollPositions] = useState<
        Record<string, number>
    >({});
    const profileBodyRef = useRef<HTMLDivElement | null>(null);
    const lastQueriedRegistration = useRef("");
    const [householdFamilyDetails, setHouseholdFamilyDetails] = useState<
        Record<number, any>
    >({});
    const [creatingFamilyForHousehold, setCreatingFamilyForHousehold] =
        useState<HouseholdFullDetails | null>(null);
    const [submittingHouseholdFamily, setSubmittingHouseholdFamily] =
        useState(false);
    const [householdFamilyError, setHouseholdFamilyError] = useState<
        string | null
    >("");
    const [householdFamilyNotice, setHouseholdFamilyNotice] = useState<
        string | null
    >("");
    const [householdFamilyForm, setHouseholdFamilyForm] = useState<any>({
        head_resident_id: "",
        member_ids: [],
        family_name: "",
    });
    const [householdMemberSearch, setHouseholdMemberSearch] = useState("");
    const [householdFamilySearch, setHouseholdFamilySearch] = useState("");
    const [householdFamilyFilter, setHouseholdFamilyFilter] =
        useState<string>("all");
    const [familyAssignment, setFamilyAssignment] = useState<any>(null);
    const [submittingFamilyAssignment, setSubmittingFamilyAssignment] =
        useState(false);
    const [familyAssignmentError, setFamilyAssignmentError] = useState<
        string | null
    >("");
    const [familyAssignmentForm, setFamilyAssignmentForm] = useState<any>({
        family_id: "",
        relationship: "",
        create_new_family: false,
        new_family_head: "",
        family_relationship: "",
        household_relationship: "",
    });

    const [showCreateResident, setShowCreateResident] = useState(false);
    const [editingResident, setEditingResident] =
        useState<ResidentDetails | null>(null);
    const [loadingEditResidentId, setLoadingEditResidentId] = useState<
        number | null
    >(null);

    const editResidentForm = useForm({
        purok_id: "",
        first_name: "",
        middle_name: "",
        last_name: "",
        suffix: "",
        birthdate: "",
        sex: "",
        civil_status: "",
        address_line: "",
        mobile: "",
        email: "",
        household_mode: "preserve",
        household_id: "",
        household_relationship: "",
    });
    const [editHouseholdSearch, setEditHouseholdSearch] = useState("");
    const [editHouseholdMatches, setEditHouseholdMatches] = useState<
        Household[]
    >([]);

    const createResidentForm = useForm({
        purok_id: "",
        first_name: "",
        middle_name: "",
        last_name: "",
        suffix: "",
        birthdate: "",
        sex: "",
        civil_status: "",
        address_line: "",
        mobile: "",
        email: "",
        household_mode: "none",
        household_id: "",
        household_relationship: "",
        family_id: "",
        family_relationship: "",
    });
    const [householdSearch, setHouseholdSearch] = useState("");
    const [householdMatches, setHouseholdMatches] = useState<Household[]>([]);
    const createReturnProfile = useRef<{
        kind: "familyView" | "householdView" | "householdEdit";
        id: number;
    } | null>(null);

    const usesDirectorySearch =
        activeTab === "all" ||
        activeTab === "added_by_admin" ||
        activeTab === "households";
    const activeSearchValue = usesDirectorySearch
        ? approvedSearch
        : registrationSearch;
    const activeSearchPlaceholder =
        activeTab === "households"
            ? "Search household code or head..."
            : usesDirectorySearch
              ? "Search resident..."
              : "Search applicant...";

    const buildResidentQuery = (
        tab: Tab,
        overrides: ResidentNavigationOverrides = {},
    ) => {
        const fallbackSearch =
            tab === "pending" ||
            tab === "needs_correction" ||
            tab === "rejected"
                ? registrationSearch
                : approvedSearch;
        const search = (overrides.search ?? fallbackSearch).trim();
        const selectedPurok =
            "purok" in overrides ? overrides.purok : selectedPurokId;
        const profilingStatus =
            "profiling_status" in overrides
                ? overrides.profiling_status
                : selectedProfilingStatus;
        const householdAssignment =
            "household_assignment" in overrides
                ? overrides.household_assignment
                : selectedHouseholdAssignment;
        const familyAssignment =
            "family_assignment" in overrides
                ? overrides.family_assignment
                : selectedFamilyAssignment;
        const page = overrides.page ?? tabPages[tab];
        const query: Record<string, string | number> = {};

        if (tab !== DEFAULT_TAB) {
            query.tab = tab;
        }
        if (search !== "") {
            query.search = search;
        }
        if (selectedPurok !== null && selectedPurok !== undefined) {
            query.purok = selectedPurok;
        }
        if (profilingStatus && profilingStatus !== "all") {
            query.profiling_status = profilingStatus;
        }
        if (householdAssignment && householdAssignment !== "all") {
            query.household_assignment = householdAssignment;
        }
        if (familyAssignment && familyAssignment !== "all") {
            query.family_assignment = familyAssignment;
        }

        if (page > 1) {
            query.page = page;
        }

        return query;
    };

    const navigateResidentsWith = (
        overrides: ResidentNavigationOverrides = {},
    ) => {
        const targetTab = overrides.tab ?? activeTab;
        if (overrides.page !== undefined) {
            setTabPages((pages) => ({
                ...pages,
                [targetTab]: overrides.page!,
            }));
        }

        const requestId = ++directoryRequestId.current;
        router.get(
            "/admin/residents",
            buildResidentQuery(targetTab, overrides),
            {
                only: [
                    TAB_DATA_PROP[targetTab],
                    "filters",
                    "stats",
                    "tabCounts",
                    "communityStats",
                ],
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => {
                    if (requestId !== directoryRequestId.current) return;
                    setDirectoryLoading(true);
                    setDirectoryError(null);
                },
                onFinish: () => {
                    if (requestId === directoryRequestId.current) {
                        setDirectoryLoading(false);
                    }
                },
                onError: () => {
                    if (requestId !== directoryRequestId.current) return;
                    setDirectoryLoading(false);
                    setDirectoryError("Unable to load residents. Try again.");
                },
            },
        );
    };

    const directoryRequestId = useRef(0);

    const selectTab = (tab: Tab) => {
        if (tab === activeTab) {
            return;
        }

        setActiveTab(tab);
        navigateResidentsWith({ tab, page: tabPages[tab] });
    };

    const profileKey = (kind: ProfileKind, id: number) => `${kind}:${id}`;

    const loadHouseholdFamilySummaries = async (
        household: HouseholdFullDetails,
    ) => {
        const families = household.families ?? [];
        setHouseholdFamilyDetails(
            Object.fromEntries(
                families.map((family) => [
                    family.id,
                    {
                        head: family.head?.full_name ?? null,
                        members_count: family.members_count ?? 0,
                    },
                ]),
            ),
        );
    };

    const clearProfileStates = () => {
        detailsRequestId.current += 1;
        householdRequestId.current += 1;
        setDetails(null);
        setViewingHousehold(null);
        setEditingHousehold(null);
        setEditingResident(null);
        setTransferringMember(null);
        setCreatingFamilyForHousehold(null);
        setFamilyAssignment(null);
        setFamilyProfileRequest(null);
        setFamilyEditRequest(null);
        setProfilingResidentList(null);
        setFamilyViewDismissToken((token) => token + 1);
    };

    const pushProfile = (kind: ProfileKind, id: number, label: string) => {
        if (profileStack.length === 0) {
            setProfileReturnTab(activeTab);
        }

        const key = profileKey(kind, id);
        setProfileStack((stack) => {
            const existingIndex = stack.findIndex((entry) => entry.key === key);
            if (existingIndex >= 0) {
                return stack.slice(0, existingIndex + 1);
            }

            return [
                ...stack,
                {
                    key,
                    kind,
                    id,
                    label,
                    tab: stack[0]?.tab ?? activeTab,
                },
            ];
        });
    };

    const openProfilingResidentList = (payload: ResidentListPayload) => {
        if (profileStack.length === 0) {
            setProfileReturnTab(activeTab);
        }

        const key = `profilingResidents:${payload.indicator}`;
        setProfileStack((stack) => {
            const existingIndex = stack.findIndex((entry) => entry.key === key);
            if (existingIndex >= 0) {
                return stack.slice(0, existingIndex + 1);
            }

            return [
                ...stack,
                {
                    key,
                    kind: "profilingResidents",
                    id: 0,
                    label: `${payload.label} Residents`,
                    tab: stack[0]?.tab ?? activeTab,
                    residentList: payload,
                },
            ];
        });
        setProfilingResidentList(payload);
        restoreProfileScroll(key);
    };

    const updateProfileLabel = (
        kind: ProfileKind,
        id: number,
        label: string,
    ) => {
        const key = profileKey(kind, id);
        setProfileStack((stack) =>
            stack.map((entry) =>
                entry.key === key ? { ...entry, label } : entry,
            ),
        );
    };

    const recordProfileScroll = (key: string, scrollTop: number) => {
        setProfileScrollPositions((positions) => ({
            ...positions,
            [key]: scrollTop,
        }));
    };

    const restoreProfileScroll = (key: string) => {
        window.requestAnimationFrame(() => {
            if (profileBodyRef.current) {
                profileBodyRef.current.scrollTop =
                    profileScrollPositions[key] ?? 0;
            }
        });
    };

    const confirmProfilingDiscard = () =>
        !profilingDirty ||
        window.confirm(
            "Discard unsaved profiling changes before leaving this profile?",
        );

    const closeProfileViewer = () => {
        if (!confirmProfilingDiscard()) {
            return;
        }

        clearProfileStates();
        setProfileStack([]);
        setProfilingDirty(false);
        if (profileReturnTab) {
            setActiveTab(profileReturnTab);
        }
        setProfileReturnTab(null);
    };

    function restoreProfileEntry(entry: ProfileEntry) {
        clearProfileStates();
        if (entry.kind === "householdView") {
            void openViewHousehold(entry.id, { push: false });
        } else if (entry.kind === "householdEdit") {
            void openEditHousehold(entry.id, { push: false });
        } else if (entry.kind === "familyView") {
            setActiveTab("families");
            setFamilyProfileRequest(entry.id);
        } else if (entry.kind === "familyEdit") {
            setActiveTab("families");
            setFamilyEditRequest(entry.id);
        } else if (entry.kind === "residentView") {
            loadDetails("resident", entry.id);
        } else if (entry.kind === "residentEdit") {
            void openEditResident(entry.id, { push: false });
        } else if (entry.kind === "profilingResidents" && entry.residentList) {
            setProfilingResidentList(entry.residentList);
        }
        restoreProfileScroll(entry.key);
    }

    const goBack = () => {
        if (!confirmProfilingDiscard()) {
            return;
        }

        setProfilingDirty(false);

        if (profileStack.length <= 1) {
            clearProfileStates();
            setProfileStack([]);
            if (profileReturnTab) {
                setActiveTab(profileReturnTab);
            }
            setProfileReturnTab(null);
            return;
        }

        const previous = profileStack[profileStack.length - 2];
        setProfileStack((stack) => stack.slice(0, -1));
        restoreProfileEntry(previous);
    };

    const goToCrumb = (index: number) => {
        if (index < 0 || index >= profileStack.length) {
            return;
        }

        if (!confirmProfilingDiscard()) {
            return;
        }

        const target = profileStack[index];
        setProfilingDirty(false);
        setProfileStack((stack) => stack.slice(0, index + 1));
        restoreProfileEntry(target);
    };

    const profileCrumbs = (): ProfileCrumb[] => [
        {
            id: "residents",
            label: "Residents",
            onNavigate:
                profileStack.length > 0
                    ? () => closeProfileViewer()
                    : undefined,
        },
        ...profileStack.map((entry, index) => ({
            id: entry.key,
            label: entry.label,
            onNavigate:
                index < profileStack.length - 1
                    ? () => goToCrumb(index)
                    : undefined,
        })),
    ];

    const activeProfileEntry = profileStack[profileStack.length - 1];
    const householdViewId =
        activeProfileEntry?.kind === "householdView"
            ? activeProfileEntry.id
            : null;
    const householdEditId =
        activeProfileEntry?.kind === "householdEdit"
            ? activeProfileEntry.id
            : null;

    const openFamilyProfile = (
        familyId: number,
        options?: { push?: boolean; edit?: boolean },
    ) => {
        clearProfileStates();
        if (options?.push !== false) {
            pushProfile(
                options?.edit ? "familyEdit" : "familyView",
                familyId,
                `FAM-${familyId}`,
            );
        }
        setActiveTab("families");
        if (options?.edit) {
            setFamilyEditRequest(familyId);
        } else {
            setFamilyProfileRequest(familyId);
        }
        restoreProfileScroll(
            profileKey(options?.edit ? "familyEdit" : "familyView", familyId),
        );
    };

    const openCreateResident = () => {
        createResidentForm.reset();
        createReturnProfile.current = null;
        setHouseholdSearch("");
        setHouseholdMatches([]);
        setShowCreateResident(true);
    };

    const openCreateResidentForHousehold = (
        household: HouseholdFullDetails,
        familyId?: number | null,
    ) => {
        createResidentForm.clearErrors();
        createResidentForm.setData((current: any) => ({
            ...current,
            purok_id: String(household.purok_id ?? ""),
            first_name: "",
            middle_name: "",
            last_name: "",
            suffix: "",
            birthdate: "",
            sex: "",
            civil_status: "",
            address_line: "",
            mobile: "",
            email: "",
            household_mode: "existing",
            household_id: String(household.id),
            household_relationship: "Member",
            family_id: familyId ? String(familyId) : "",
            family_relationship: familyId ? "Member" : "",
        }));
        createReturnProfile.current = {
            kind:
                viewingHousehold?.id === household.id
                    ? "householdView"
                    : "householdEdit",
            id: household.id,
        };
        setHouseholdSearch(
            `${household.code}${household.head ? ` · ${household.head.name}` : ""}`,
        );
        setHouseholdMatches([]);
        setShowCreateResident(true);
    };

    const openCreateResidentForFamily = (family: FamilyRow) => {
        createResidentForm.reset();
        const purokId = safePuroks.find(
            (purok) => purok.name === family.purok_name,
        )?.id;
        createResidentForm.setData({
            purok_id: purokId ? String(purokId) : "",
            household_mode: family.household_id ? "existing" : "none",
            household_id: family.household_id
                ? String(family.household_id)
                : "",
            household_relationship: "Member",
            family_id: String(family.id),
            family_relationship: "Member",
        });
        createReturnProfile.current = { kind: "familyView", id: family.id };
        setHouseholdSearch(
            family.household_code ?? `HH-${family.household_id ?? ""}`,
        );
        setHouseholdMatches([]);
        setShowCreateResident(true);
    };

    useEffect(() => {
        if (activeTab === "families") {
            return;
        }

        const currentSearch =
            activeTab === "pending" ||
            activeTab === "needs_correction" ||
            activeTab === "rejected"
                ? registrationSearch
                : approvedSearch;
        const trimmedSearch = currentSearch.trim();
        if (lastQueriedByTab.current[activeTab] === trimmedSearch) {
            return;
        }

        let active = true;
        const timer = window.setTimeout(() => {
            if (!active) {
                return;
            }

            lastQueriedByTab.current[activeTab] = trimmedSearch;
            navigateResidentsWith({ search: trimmedSearch, page: 1 });
        }, 350);

        return () => {
            active = false;
            window.clearTimeout(timer);
        };
    }, [approvedSearch, registrationSearch, activeTab]);

    useEffect(() => {
        if (
            createResidentForm.data.household_mode !== "existing" ||
            householdSearch.trim().length < 2
        ) {
            setHouseholdMatches([]);
            return;
        }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(
                `/admin/residents/households/search?q=${encodeURIComponent(householdSearch.trim())}`,
                {
                    headers: { Accept: "application/json" },
                    signal: controller.signal,
                },
            )
                .then((response) =>
                    response.ok ? response.json() : Promise.reject(),
                )
                .then((payload: { data?: Household[] }) =>
                    setHouseholdMatches(
                        Array.isArray(payload.data) ? payload.data : [],
                    ),
                )
                .catch(() => setHouseholdMatches([]));
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [householdSearch, createResidentForm.data.household_mode]);

    useEffect(() => {
        if (
            editResidentForm.data.household_mode !== "existing" ||
            editHouseholdSearch.trim().length < 2
        ) {
            setEditHouseholdMatches([]);
            return;
        }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(
                `/admin/residents/households/search?q=${encodeURIComponent(editHouseholdSearch.trim())}`,
                {
                    headers: { Accept: "application/json" },
                    signal: controller.signal,
                },
            )
                .then((response) =>
                    response.ok ? response.json() : Promise.reject(),
                )
                .then((payload: { data?: Household[] }) =>
                    setEditHouseholdMatches(
                        Array.isArray(payload.data) ? payload.data : [],
                    ),
                )
                .catch(() => setEditHouseholdMatches([]));
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [editHouseholdSearch, editResidentForm.data.household_mode]);

    // Household Management States
    const [showCreateHousehold, setShowCreateHousehold] = useState(false);
    const [viewingHousehold, setViewingHousehold] =
        useState<HouseholdFullDetails | null>(null);
    const [householdDetailTab, setHouseholdDetailTab] = useState<
        "families" | "members" | "rbim" | "family_profile" | "pdra" | "history"
    >("families");
    const [editingHousehold, setEditingHousehold] =
        useState<HouseholdFullDetails | null>(null);
    const [loadingHouseholdId, setLoadingHouseholdId] = useState<number | null>(
        null,
    );
    const [householdDetailError, setHouseholdDetailError] = useState<
        Record<number, string>
    >({});
    const [transferringMember, setTransferringMember] =
        useState<HouseholdMemberDetails | null>(null);

    const createHouseholdForm = useForm({
        purok_id: "",
        household_code: "",
        head_resident_id: "",
        members: [] as Array<{
            resident_id: number;
            resident_name: string;
            household_relationship: string;
        }>,
    });
    const [createHouseholdResidentSearch, setCreateHouseholdResidentSearch] =
        useState("");
    const [createHouseholdResidentMatches, setCreateHouseholdResidentMatches] =
        useState<Array<{ id: number; full_name: string; purok: string }>>([]);

    // Household codes are immutable after creation, so the edit form only
    // carries the mutable location and head assignment.
    const editHouseholdForm = useForm({
        purok_id: "",
        head_resident_id: "",
    });

    const addMemberForm = useForm({
        resident_id: "",
        household_relationship: "Member",
        is_head: false,
        family_membership_decision: "unassigned",
        family_id: "",
        family_relationship: "",
    });
    const [addMemberResidentSearch, setAddMemberResidentSearch] = useState("");
    const [addMemberResidentMatches, setAddMemberResidentMatches] = useState<
        Array<{ id: number; full_name: string; purok: string }>
    >([]);
    const [selectedAddMemberResident, setSelectedAddMemberResident] = useState<{
        id: number;
        full_name: string;
    } | null>(null);
    const [addMemberPopup, setAddMemberPopup] = useState<{
        household: HouseholdFullDetails;
        familyId?: number | null;
        familyCode?: string | null;
    } | null>(null);
    const [addMemberPopupMode, setAddMemberPopupMode] = useState<"choose" | "assign">("choose");
    const addMemberTargetHousehold = addMemberPopup?.household ?? editingHousehold;
    const addMemberOptions = addMemberResidentMatches.filter(
        (resident) =>
            !addMemberTargetHousehold?.members.some(
                (member) => member.id === resident.id,
            ),
    );
    const filteredHouseholdMembers = (
        household: HouseholdFullDetails | null,
    ): HouseholdMemberDetails[] => {
        if (!household) {
            return [];
        }

        const search = householdMemberSearch.trim().toLowerCase();
        return household.members.filter((member) => {
            const matchesSearch =
                search === "" ||
                member.name.toLowerCase().includes(search) ||
                (member.resident_number ?? "").toLowerCase().includes(search) ||
                (member.family_code ?? "").toLowerCase().includes(search);
            const matchesFamily =
                householdFamilyFilter === "all" ||
                (householdFamilyFilter === "unassigned"
                    ? !member.family_id
                    : member.family_id === Number(householdFamilyFilter));

            return matchesSearch && matchesFamily;
        });
    };

    const transferMemberForm = useForm({
        target_household_id: "",
        household_relationship: "Member",
        is_head: false,
        family_membership_decision: "unassigned",
        family_id: "",
        family_relationship: "",
    });
    const [transferHouseholdSearch, setTransferHouseholdSearch] = useState("");
    const [transferHouseholdMatches, setTransferHouseholdMatches] = useState<
        Household[]
    >([]);

    useEffect(() => {
        if (createHouseholdResidentSearch.trim().length < 2) {
            setCreateHouseholdResidentMatches([]);
            return;
        }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(
                `/admin/residents/search?q=${encodeURIComponent(createHouseholdResidentSearch.trim())}`,
                {
                    headers: { Accept: "application/json" },
                    signal: controller.signal,
                },
            )
                .then((res) => (res.ok ? res.json() : Promise.reject()))
                .then(
                    (data: {
                        residents?: Array<{
                            id: number;
                            full_name: string;
                            purok: string;
                        }>;
                    }) =>
                        setCreateHouseholdResidentMatches(
                            Array.isArray(data.residents) ? data.residents : [],
                        ),
                )
                .catch(() => setCreateHouseholdResidentMatches([]));
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [createHouseholdResidentSearch]);

    useEffect(() => {
        // Once a resident is chosen, the filled name must not trigger a new
        // suggestion fetch that would reopen the dropdown.
        if (selectedAddMemberResident) {
            setAddMemberResidentMatches([]);
            return;
        }
        if (addMemberResidentSearch.trim().length < 2) {
            setAddMemberResidentMatches([]);
            return;
        }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(
                `/admin/residents/search?q=${encodeURIComponent(addMemberResidentSearch.trim())}`,
                {
                    headers: { Accept: "application/json" },
                    signal: controller.signal,
                },
            )
                .then((res) => (res.ok ? res.json() : Promise.reject()))
                .then(
                    (data: {
                        residents?: Array<{
                            id: number;
                            full_name: string;
                            purok: string;
                        }>;
                    }) =>
                        setAddMemberResidentMatches(
                            Array.isArray(data.residents) ? data.residents : [],
                        ),
                )
                .catch(() => setAddMemberResidentMatches([]));
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [addMemberResidentSearch, selectedAddMemberResident]);

    useEffect(() => {
        if (transferHouseholdSearch.trim().length < 2) {
            setTransferHouseholdMatches([]);
            return;
        }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(
                `/admin/residents/households/search?q=${encodeURIComponent(transferHouseholdSearch.trim())}`,
                {
                    headers: { Accept: "application/json" },
                    signal: controller.signal,
                },
            )
                .then((res) => (res.ok ? res.json() : Promise.reject()))
                .then((data: { data?: Household[] }) =>
                    setTransferHouseholdMatches(
                        Array.isArray(data.data) ? data.data : [],
                    ),
                )
                .catch(() => setTransferHouseholdMatches([]));
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [transferHouseholdSearch]);

    const clearHouseholdDetailError = (householdId: number) => {
        setHouseholdDetailError((errors) => {
            if (!(householdId in errors)) {
                return errors;
            }

            const next = { ...errors };
            delete next[householdId];
            return next;
        });
    };

    const openViewHousehold = async (
        householdId: number,
        options?: { push?: boolean; force?: boolean },
    ) => {
        if (options?.push !== false) {
            clearProfileStates();
            setHouseholdDetailTab("families");
            pushProfile(
                "householdView",
                householdId,
                `Household ${householdId}`,
            );
        }

        const requestId = ++householdRequestId.current;
        clearHouseholdDetailError(householdId);

        const cached = householdDetailCache.get(householdId);
        if (!options?.force && cached && cached.expiresAt > Date.now()) {
            if (requestId === householdRequestId.current) {
                setViewingHousehold(cached.details);
                void loadHouseholdFamilySummaries(cached.details);
                updateProfileLabel(
                    "householdView",
                    householdId,
                    cached.details.code,
                );
            }
            return;
        }

        setLoadingHouseholdId(householdId);
        try {
            const bust = options?.force ? `?_=${requestId}` : "";
            const response = await fetch(
                `/admin/households/${householdId}${bust}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                },
            );
            if (!response.ok) {
                throw new Error(
                    `Unable to load household details (HTTP ${response.status}).`,
                );
            }

            const payload = await response.json();
            const data = payload.data as HouseholdFullDetails;
            if (requestId !== householdRequestId.current) {
                return;
            }

            householdDetailCache.set(householdId, {
                details: data,
                expiresAt: Date.now() + 30_000,
            });
            setViewingHousehold(data);
            void loadHouseholdFamilySummaries(data);
            updateProfileLabel("householdView", householdId, data.code);
        } catch (error) {
            if (requestId !== householdRequestId.current) {
                return;
            }

            setViewingHousehold(null);
            setHouseholdDetailError((errors) => ({
                ...errors,
                [householdId]:
                    error instanceof Error
                        ? error.message
                        : "Unable to load household details. Please try again.",
            }));
        } finally {
            if (requestId === householdRequestId.current) {
                setLoadingHouseholdId(null);
            }
        }
    };

    const openEditHousehold = async (
        householdId: number,
        options?: { push?: boolean; force?: boolean },
    ) => {
        if (options?.push !== false) {
            clearProfileStates();
            pushProfile(
                "householdEdit",
                householdId,
                `Household ${householdId}`,
            );
        }

        const requestId = ++householdRequestId.current;
        clearHouseholdDetailError(householdId);

        const applyHouseholdForEdit = (data: HouseholdFullDetails) => {
            if (requestId !== householdRequestId.current) {
                return;
            }

            setEditingHousehold(data);
            void loadHouseholdFamilySummaries(data);
            editHouseholdForm.setData({
                purok_id: String(data.purok_id),
                head_resident_id: data.head_resident_id
                    ? String(data.head_resident_id)
                    : "",
            });
            addMemberForm.reset();
            setAddMemberResidentSearch("");
            setAddMemberResidentMatches([]);
            setSelectedAddMemberResident(null);
            updateProfileLabel("householdEdit", householdId, data.code);
        };

        const cached = householdDetailCache.get(householdId);
        if (!options?.force && cached && cached.expiresAt > Date.now()) {
            applyHouseholdForEdit(cached.details);
            return;
        }

        setLoadingHouseholdId(householdId);
        try {
            const bust = options?.force ? `?_=${requestId}` : "";
            const response = await fetch(
                `/admin/households/${householdId}${bust}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                },
            );
            if (!response.ok) {
                throw new Error(
                    `Unable to load household details (HTTP ${response.status}).`,
                );
            }

            const payload = await response.json();
            const data = payload.data as HouseholdFullDetails;
            if (requestId === householdRequestId.current) {
                householdDetailCache.set(householdId, {
                    details: data,
                    expiresAt: Date.now() + 30_000,
                });
            }
            applyHouseholdForEdit(data);
        } catch (error) {
            if (requestId !== householdRequestId.current) {
                return;
            }

            setEditingHousehold(null);
            setHouseholdDetailError((errors) => ({
                ...errors,
                [householdId]:
                    error instanceof Error
                        ? error.message
                        : "Unable to load household details. Please try again.",
            }));
        } finally {
            if (requestId === householdRequestId.current) {
                setLoadingHouseholdId(null);
            }
        }
    };

    const submitCreateHousehold = (e: React.FormEvent) => {
        e.preventDefault();
        createHouseholdForm.post("/admin/households", {
            preserveScroll: true,
            onSuccess: () => {
                setShowCreateHousehold(false);
                createHouseholdForm.reset();
                setCreateHouseholdResidentSearch("");
                invalidateHouseholdDetailCache();
                router.visit(window.location.href, { only: ["households"], preserveState: true, preserveScroll: true, replace: true });
            },
        });
    };

    const submitEditHousehold = (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingHousehold) return;
        editHouseholdForm.put(`/admin/households/${editingHousehold.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                invalidateHouseholdDetailCache();
                void openEditHousehold(editingHousehold.id, {
                    push: false,
                    force: true,
                });
                router.visit(window.location.href, { only: ["households"], preserveState: true, preserveScroll: true, replace: true });
            },
        });
    };

    const submitAddMember = (e: React.FormEvent) => {
        e.preventDefault();
        const targetHouseholdId = addMemberPopup?.household.id ?? editingHousehold?.id;
        if (!targetHouseholdId || !selectedAddMemberResident || !addMemberForm.data.resident_id) {
            return;
        }
        addMemberForm.post(`/admin/households/${targetHouseholdId}/members`, {
            preserveScroll: true,
            onSuccess: () => {
                invalidateProfilingCache();
                invalidateIncomeCache("all");
                addMemberForm.reset();
                setAddMemberResidentSearch("");
                setSelectedAddMemberResident(null);
                setAddMemberResidentMatches([]);
                invalidateHouseholdDetailCache();
                if (addMemberPopup) {
                    setAddMemberPopup(null);
                    setAddMemberPopupMode("choose");
                    if (viewingHousehold?.id === targetHouseholdId) {
                        void openViewHousehold(targetHouseholdId, { push: false, force: true });
                    }
                } else if (editingHousehold) {
                    void openEditHousehold(editingHousehold.id, { push: false, force: true });
                }
                router.visit(window.location.href, { only: ["households"], preserveState: true, preserveScroll: true, replace: true });
            },
        });
    };

    const handleRemoveMember = (householdId: number, residentId: number) => {
        if (
            !confirm(
                "Are you sure you want to remove this resident from the household? The resident record will remain intact.",
            )
        ) {
            return;
        }
        router.delete(
            `/admin/households/${householdId}/members/${residentId}`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (editingHousehold) {
                        openEditHousehold(householdId);
                    }
                    invalidateHouseholdDetailCache();
                    router.visit(window.location.href, { only: ["households"], preserveState: true, preserveScroll: true, replace: true });
                },
            },
        );
    };

    const submitTransferMember = (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingHousehold || !transferringMember) return;
        transferMemberForm.post(
            `/admin/households/${editingHousehold.id}/members/${transferringMember.id}/transfer`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    setTransferringMember(null);
                    transferMemberForm.reset();
                    setTransferHouseholdSearch("");
                    void openEditHousehold(editingHousehold.id, {
                        push: false,
                    });
                    invalidateHouseholdDetailCache();
                    router.visit(window.location.href, { only: ["households"], preserveState: true, preserveScroll: true, replace: true });
                },
            },
        );
    };

    const confirmDiscard = (dirty: boolean, action: () => void) => {
        if (!dirty || window.confirm("Discard unsaved changes?")) {
            action();
        }
    };

    const csrfToken = () =>
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? "";

    const readResponseError = async (response: Response, fallback: string) => {
        let payload: unknown;
        try {
            payload = await response.json();
        } catch {
            return fallback;
        }

        if (!payload || typeof payload !== "object") {
            return fallback;
        }

        const record = payload as {
            message?: unknown;
            errors?: Record<string, unknown>;
        };
        if (typeof record.message === "string" && record.message) {
            return record.message;
        }

        const firstError = Object.values(record.errors ?? {})
            .flat()
            .find((value) => typeof value === "string" && value);
        return typeof firstError === "string" ? firstError : fallback;
    };

    const refreshCurrentHousehold = async (householdId: number) => {
        const current = profileStack[profileStack.length - 1];
        if (current?.kind === "householdView" || viewingHousehold) {
            await openViewHousehold(householdId, { push: false, force: true });
        } else if (current?.kind === "householdEdit" || editingHousehold) {
            await openEditHousehold(householdId, { push: false, force: true });
        }
    };

    const openCreateFamilyForHousehold = (household: HouseholdFullDetails) => {
        setHouseholdFamilyError(null);
        setHouseholdFamilyNotice(null);
        setHouseholdFamilyForm({
            family_name: "",
            head_resident_id: "",
            member_ids: [],
        });
        setCreatingFamilyForHousehold(household);
    };

    const submitHouseholdFamily = async (event: React.FormEvent) => {
        event.preventDefault();
        if (!creatingFamilyForHousehold || submittingHouseholdFamily) {
            return;
        }

        setSubmittingHouseholdFamily(true);
        setHouseholdFamilyError(null);
        setHouseholdFamilyNotice(null);

        const headId = householdFamilyForm.head_resident_id
            ? Number(householdFamilyForm.head_resident_id)
            : null;
        const members = householdFamilyForm.member_ids.map((id: number) => {
            const relationship =
                String(id) === String(headId)
                    ? 'Head'
                    : String(
                          (
                              document.querySelector(
                                  `select[data-household-family-relationship="${id}"]`,
                              ) as HTMLSelectElement | null
                          )?.value ?? '',
                      ).trim() || 'Member';
            return { resident_id: id, family_relationship: relationship };
        });

        try {
            const response = await fetch('/admin/families', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    household_id: creatingFamilyForHousehold.id,
                    family_name:
                        householdFamilyForm.family_name.trim() || null,
                    head_resident_id: headId,
                    members,
                }),
            });

            if (!response.ok) {
                throw new Error(
                    await readResponseError(
                        response,
                        'Unable to create the family.',
                    ),
                );
            }

            const payload = await response.json();
            const familyCode = payload.family?.family_code ?? 'the family';

            setCreatingFamilyForHousehold(null);
            invalidateHouseholdDetailCache();
            invalidateFamilyDetailCache();
            invalidateProfilingCache();
            setProfilingRefreshToken((token) => token + 1);
            await refreshCurrentHousehold(creatingFamilyForHousehold.id);
            router.visit(window.location.href, { only: ['households','communityStats','stats','tabCounts'], preserveState: true, preserveScroll: true, replace: true });
            setHouseholdFamilyNotice(
                `${familyCode} was created and assigned to this household.`,
            );
        } catch (error) {
            setHouseholdFamilyError(
                error instanceof Error
                    ? error.message
                    : 'Unable to create the family.',
            );
        } finally {
            setSubmittingHouseholdFamily(false);
        }
    };
    const openFamilyAssignment = (
        action: FamilyAssignmentAction,
        householdId: number,
        resident: HouseholdMemberDetails,
    ) => {
        setFamilyAssignmentError(null);
        setFamilyAssignment({ action, householdId, resident });
        setFamilyAssignmentForm({
            family_id:
                action === "remove"
                    ? ""
                    : resident.family_id
                      ? String(resident.family_id)
                      : "",
            family_relationship: resident.family_relationship || "Member",
            household_relationship: resident.relationship || "Member",
        });
    };

    const submitFamilyAssignment = async (event: React.FormEvent) => {
        event.preventDefault();
        if (!familyAssignment || submittingFamilyAssignment) {
            return;
        }

        setSubmittingFamilyAssignment(true);
        setFamilyAssignmentError(null);

        const { action, householdId, resident } = familyAssignment;

        try {
            let response: Response;
            if (action === "remove") {
                if (!resident.family_id) {
                    throw new Error("This resident has no family to remove.");
                }
                response = await fetch(
                    `/admin/families/${resident.family_id}/members/${resident.id}`,
                    {
                        method: "DELETE",
                        headers: {
                            Accept: "application/json",
                            "X-CSRF-TOKEN": csrfToken(),
                            "X-Requested-With": "XMLHttpRequest",
                        },
                        credentials: "same-origin",
                    },
                );
            } else if (
                action === "change" &&
                resident.family_id &&
                familyAssignmentForm.family_id &&
                Number(familyAssignmentForm.family_id) !== resident.family_id
            ) {
                response = await fetch(
                    `/admin/families/${resident.family_id}/members/${resident.id}/transfer`,
                    {
                        method: "POST",
                        headers: {
                            Accept: "application/json",
                            "Content-Type": "application/json",
                            "X-CSRF-TOKEN": csrfToken(),
                            "X-Requested-With": "XMLHttpRequest",
                        },
                        credentials: "same-origin",
                        body: JSON.stringify({
                            target_family_id: Number(
                                familyAssignmentForm.family_id,
                            ),
                            family_relationship:
                                familyAssignmentForm.family_relationship,
                            household_relationship:
                                familyAssignmentForm.household_relationship,
                        }),
                    },
                );
            } else if (familyAssignmentForm.family_id) {
                response = await fetch(
                    `/admin/families/${familyAssignmentForm.family_id}/members`,
                    {
                        method: "POST",
                        headers: {
                            Accept: "application/json",
                            "Content-Type": "application/json",
                            "X-CSRF-TOKEN": csrfToken(),
                            "X-Requested-With": "XMLHttpRequest",
                        },
                        credentials: "same-origin",
                        body: JSON.stringify({
                            resident_id: resident.id,
                            family_relationship:
                                familyAssignmentForm.family_relationship,
                        }),
                    },
                );
            } else {
                throw new Error("Select a family before continuing.");
            }

            if (!response.ok) {
                throw new Error(
                    await readResponseError(
                        response,
                        "Unable to update the family assignment.",
                    ),
                );
            }

            setFamilyAssignment(null);
            invalidateHouseholdDetailCache();
            await refreshCurrentHousehold(householdId);
            router.visit(window.location.href, { only: ["households"], preserveState: true, preserveScroll: true, replace: true });
        } catch (error: unknown) {
            setFamilyAssignmentError(
                error instanceof Error
                    ? error.message
                    : "Unable to update the family assignment.",
            );
        } finally {
            setSubmittingFamilyAssignment(false);
        }
    };

    const activeFamiliesForAssignment = () => {
        if (!familyAssignment) {
            return [];
        }

        const household =
            viewingHousehold?.id === familyAssignment.householdId
                ? viewingHousehold
                : editingHousehold?.id === familyAssignment.householdId
                  ? editingHousehold
                  : null;

        return (household?.families ?? []).filter(
            (family) =>
                !family.archived_at &&
                !(
                    familyAssignment.action === "change" &&
                    family.id === familyAssignment.resident.family_id
                ),
        );
    };

    const RESIDENT_PARTIAL_PROPS = [
        "allResidents",
        "pendingRegistrations",
        "needsCorrectionRegistrations",
        "rejectedRegistrations",
        "addedByAdmin",
        "households",
        "communityStats",
        "filters",
        "puroks",
        "onboarding",
        "income",
        "profiling",
        "unregisteredResidents",
        "availableFamilies",
    ];

    const navigateResidents = (url: string) => {
        const tabProps: Record<string, string> = {
            all: "allResidents",
            added_by_admin: "addedByAdmin",
            households: "households",
            pending: "pendingRegistrations",
            needs_correction: "needsCorrectionRegistrations",
            rejected: "rejectedRegistrations",
        };
        router.get(
            url,
            {},
            {
                only: tabProps[activeTab]
                    ? [tabProps[activeTab], "filters"]
                    : RESIDENT_PARTIAL_PROPS,
                preserveState: true,
                preserveScroll: true,
            },
        );
    };

    const selectPurok = (purokId: number | null) => {
        if (purokId === selectedPurokId) {
            return;
        }

        navigateResidentsWith({
            purok: purokId ?? undefined,
            all_page: 1,
            added_page: 1,
            household_page: 1,
            pending_page: 1,
            needs_correction_page: 1,
            rejected_page: 1,
        });
    };

    const selectDirectoryFilter = (
        key: "profiling_status" | "household_assignment" | "family_assignment",
        value: string,
    ) => {
        navigateResidentsWith({
            [key]: value === "all" ? undefined : value,
            all_page: 1,
            added_page: 1,
            household_page: 1,
            pending_page: 1,
            needs_correction_page: 1,
            rejected_page: 1,
        });
    };

    function openResidentDetails(
        residentId: number,
        options?: { push?: boolean },
    ) {
        if (options?.push !== false) {
            clearProfileStates();
            pushProfile("residentView", residentId, `RES-${residentId}`);
        }
        loadDetails("resident", residentId);
        restoreProfileScroll(profileKey("residentView", residentId));
    }

    const openEditResident = async (
        residentId: number,
        options?: { push?: boolean },
    ) => {
        if (options?.push !== false) {
            clearProfileStates();
            pushProfile("residentEdit", residentId, `RES-${residentId}`);
        }
        setLoadingEditResidentId(residentId);
        setResidentActionError("");

        try {
            const response = await fetch(
                `/admin/residents/${residentId}/details`,
                {
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                    },
                    credentials: "same-origin",
                },
            );

            if (!response.ok) {
                throw new Error(
                    `Could not load resident details (HTTP ${response.status}).`,
                );
            }

            const payload = await response.json();
            const resident: ResidentDetails = payload.data;

            editResidentForm.setData({
                purok_id: resident.purok_id ? String(resident.purok_id) : "",
                first_name: resident.first_name || "",
                middle_name: resident.middle_name || "",
                last_name: resident.last_name || "",
                suffix: resident.suffix || "",
                birthdate: resident.birthdate || "",
                sex: resident.sex || "",
                civil_status: resident.civil_status || "",
                address_line: resident.address_line || "",
                mobile: resident.mobile || "",
                email: resident.email || "",
                household_mode: resident.household ? "preserve" : "none",
                household_id: resident.household
                    ? String(resident.household.id)
                    : "",
                household_relationship: resident.household?.relationship || "",
            });

            if (resident.household) {
                setEditHouseholdSearch(
                    `${resident.household.code} · ${resident.household.head || "No head"}`,
                );
            } else {
                setEditHouseholdSearch("");
            }
            setEditHouseholdMatches([]);
            setEditingResident(resident);
            updateProfileLabel(
                "residentEdit",
                residentId,
                resident.resident_number || `RES-${residentId}`,
            );
        } catch (err: unknown) {
            setResidentActionError(
                err instanceof Error
                    ? err.message
                    : "Unable to load resident for editing.",
            );
        } finally {
            setLoadingEditResidentId(null);
        }
    };

    const submitEditResident = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!editingResident) {
            return;
        }

        editResidentForm.put(`/admin/residents/${editingResident.id}`, {
            preserveScroll: true,
            preserveState: true,
            only: ['allResidents', 'households', 'families', 'communityStats', 'stats', 'tabCounts', 'flash'],
            onSuccess: () => {
                void openEditResident(editingResident.id, { push: false });
            },
        });
    };

    const openRegistrationDetails = (registrationId: number) => {
        loadDetails("registration", registrationId);
    };

    const loadDetails = (type: DetailsTarget, id: number) => {
        detailsRequestId.current += 1;
        const requestId = detailsRequestId.current;

        setDetails({
            loading: true,
            error: null,
            type,
            resident: null,
            registration: null,
        });

        const url =
            type === "resident"
                ? `/admin/residents/${id}/details`
                : `/admin/resident-registrations/${id}/details`;

        fetch(url, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error(
                        `Could not load these details (HTTP ${response.status}).`,
                    );
                }

                const payload = await response.json();
                if (
                    !payload ||
                    payload.type !== type ||
                    !payload.data ||
                    typeof payload.data !== "object"
                ) {
                    throw new Error(
                        "The server returned details in an unexpected format.",
                    );
                }
                return payload;
            })
            .then((payload) => {
                if (requestId !== detailsRequestId.current) {
                    return;
                }

                if (type === "resident") {
                    updateProfileLabel(
                        "residentView",
                        id,
                        payload.data.resident_number || `RES-${id}`,
                    );
                }

                setDetails({
                    loading: false,
                    error: null,
                    type,
                    resident:
                        type === "resident"
                            ? (payload.data as ResidentDetails)
                            : null,
                    registration:
                        type === "registration"
                            ? (payload.data as RegistrationDetails)
                            : null,
                });
            })
            .catch((error: unknown) => {
                if (requestId !== detailsRequestId.current) {
                    return;
                }

                setDetails({
                    loading: false,
                    error:
                        error instanceof Error
                            ? error.message
                            : "Unable to load the details for this record. Please try again.",
                    type,
                    resident: null,
                    registration: null,
                });
            });
    };

    const closeDetails = () => {
        if (profileStack.length > 0) {
            goBack();
            return;
        }

        detailsRequestId.current += 1;
        setDetails(null);
    };

    const toggleResidentStatus = (resident: Resident) => {
        const next: ResidentStatus =
            resident.status === "active" ? "inactive" : "active";

        if (
            next === "inactive" &&
            !window.confirm(
                `Deactivate ${resident.fullName}? They will lose portal access until reactivated.`,
            )
        ) {
            return;
        }

        setResidentActionError("");

        router.patch(
            `/admin/residents/${resident.id}/status`,
            { status: next },
            {
                preserveScroll: true,
                onError: (errors) => {
                    setResidentActionError(
                        typeof errors.status === "string"
                            ? errors.status
                            : "Unable to update the resident status.",
                    );
                },
            },
        );
    };

    const toggleAccountStatus = (
        resident:
            | Resident
            | { id: number; fullName: string; accountActive: boolean | null },
    ) => {
        const next = !Boolean(resident.accountActive);

        const promptText = next
            ? `Enable the login account for ${resident.fullName}? They will be able to sign in.`
            : `Disable the login account for ${resident.fullName}? They will not be able to sign in.`;

        if (!window.confirm(promptText)) {
            return;
        }

        setResidentActionError("");

        router.patch(
            `/admin/residents/${resident.id}/account-status`,
            { is_active: next },
            {
                preserveScroll: true,
                onError: (errors) => {
                    setResidentActionError(
                        typeof errors.is_active === "string"
                            ? errors.is_active
                            : "Unable to update the login account.",
                    );
                },
            },
        );
    };

    const revokeQrCredential = (resident: Resident) => {
        if (
            !window.confirm(
                `Revoke the QR credential for ${resident.fullName}? Their current QR code will stop working immediately.`,
            )
        ) {
            return;
        }

        setResidentActionError("");

        router.post(
            `/admin/residents/${resident.id}/qr/revoke`,
            {},
            {
                preserveScroll: true,
                onError: (errors) => {
                    setResidentActionError(
                        typeof errors.qr === "string"
                            ? errors.qr
                            : "Unable to revoke the QR credential.",
                    );
                },
            },
        );
    };

    const reissueQrCredential = (resident: Resident) => {
        if (
            !window.confirm(
                `Reissue the QR credential for ${resident.fullName}? Any previously issued QR code will stop working immediately.`,
            )
        ) {
            return;
        }

        setResidentActionError("");

        router.post(
            `/admin/residents/${resident.id}/qr/reissue`,
            {},
            {
                preserveScroll: true,
                onError: () => {
                    setResidentActionError(
                        "Unable to reissue the QR credential.",
                    );
                },
            },
        );
    };

    const submitCreateResident = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        createResidentForm.post("/admin/residents", {
            preserveScroll: true,
            onSuccess: () => {
                const returnProfile = createReturnProfile.current;
                createReturnProfile.current = null;
                createResidentForm.reset();
                setShowCreateResident(false);
                invalidateProfilingCache();
                invalidateFamilyDetailCache();
                invalidateHouseholdDetailCache();
                router.visit(window.location.href, { only: ["allResidents","addedByAdmin","households","communityStats","stats","tabCounts"], preserveState: true, preserveScroll: true, replace: true });

                if (returnProfile?.kind === "familyView") {
                    openFamilyProfile(returnProfile.id, { push: false });
                } else if (returnProfile?.kind === "householdView") {
                    void openViewHousehold(returnProfile.id, {
                        push: false,
                        force: true,
                    });
                } else if (returnProfile?.kind === "householdEdit") {
                    void openEditHousehold(returnProfile.id, {
                        push: false,
                        force: true,
                    });
                }
            },
        });
    };

    const openReject = (application: PendingRegistration) => {
        setSelectedApplication(null);
        setRejectingApplication(application);
        setRejectionReason("");
        setEmailSafeRejectionReason("");
        setRejectError("");
        setApproveError("");
    };

    const openApplicationReview = (application: PendingRegistration) => {
        setApproveError("");
        setSelectedApplication(application);
    };

    const approveRegistration = (
        application: PendingRegistration,
        residentId: number,
    ) => {
        if (processingApproveId !== null || !Number.isInteger(residentId)) {
            return;
        }

        const confirmed = window.confirm(
            `Link ${getApplicantName(application)} to the selected official Resident record? This will create portal access without changing the Resident's existing identity or QR record.`,
        );

        if (!confirmed) {
            return;
        }

        setProcessingApproveId(application.id);
        setApproveError("");

        router.post(
            `/admin/residents/${application.id}/approve`,
            { resident_id: residentId },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSelectedApplication(null);
                    setApproveError("");
                },
                onError: (errors) => {
                    const message =
                        (typeof errors.resident_id === "string" &&
                            errors.resident_id) ||
                        (typeof errors.approval === "string" &&
                            errors.approval) ||
                        "Unable to link this registration. Please review the application and selected Resident.";

                    setApproveError(message);
                },
                onFinish: () => {
                    setProcessingApproveId(null);
                },
            },
        );
    };

    const rejectRegistration = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!rejectingApplication) {
            return;
        }

        const reason = rejectionReason.trim();
        const emailSafeReason = emailSafeRejectionReason.trim();

        if (reason.length < 5) {
            setRejectError("Please enter a clear rejection reason.");
            return;
        }

        setProcessingReject(true);
        setRejectError("");

        router.post(
            `/admin/residents/${rejectingApplication.id}/reject`,
            { reason, email_safe_reason: emailSafeReason || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setRejectingApplication(null);
                    setRejectionReason("");
                    setEmailSafeRejectionReason("");
                    setRejectError("");
                },
                onError: (errors) => {
                    setRejectError(
                        typeof errors.reason === "string"
                            ? errors.reason
                            : "Unable to reject this application.",
                    );
                },
                onFinish: () => {
                    setProcessingReject(false);
                },
            },
        );
    };

    const retryDecisionNotification = (notificationId: number) => {
        router.post(
            `/admin/resident-registration-notifications/${notificationId}/retry`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (details?.resident) {
                        openResidentDetails(details.resident.id);
                    }
                },
            },
        );
    };

    return (
        <>
            <Head title="Residents" />

            <AdminLayout active="residents">
                <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
                    <div className="min-w-0">
                        <p className="text-[11px] font-semibold tracking-wider text-brand uppercase">
                            Admin
                        </p>
                        <h1 className="mt-1 text-xl font-semibold tracking-tight text-ink-strong">
                            Resident Management
                        </h1>
                        <p className="mt-1 max-w-2xl text-sm text-ink-muted">
                            Manage verified online accounts and official
                            Resident records
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={openCreateResident}
                            className="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg bg-brand px-3.5 text-sm font-semibold text-white transition-colors hover:bg-brand/90"
                        >
                            <UserRoundPlus className="size-4" />
                            Add Resident
                        </button>
                    </div>
                </div>

                <Deferred
                    data={["stats", "communityStats", "puroks", "tabCounts"]}
                    fallback={
                        <AdminPageSkeleton
                            metrics={2}
                            rows={7}
                            columns={4}
                            showTabs
                        />
                    }
                >
                    <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <SummaryCard
                            icon={Users}
                            title="Total Residents"
                            value={stats.totalResidents}
                            hint="Registered residents in your barangay"
                        />
                        <SummaryCard
                            icon={Home}
                            title="Households"
                            value={stats.totalHouseholds}
                            hint="Registered households"
                            tone="neutral"
                        />
                        <SummaryCard
                            icon={Users}
                            title="Families"
                            value={communityStats?.families ?? 0}
                            hint="Registered families"
                        />
                    </div>

                    <div className="overflow-hidden rounded-xl border border-line-soft bg-surface">
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line-soft px-5 py-3">
                            <div className="scrollbar-slim inline-flex max-w-full flex-nowrap gap-1 overflow-x-auto rounded-lg border border-line-soft bg-canvas p-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                                <TabButton
                                    label="All Residents"
                                    count={allResidentsTotal}
                                    active={activeTab === "all"}
                                    onClick={() => selectTab("all")}
                                />
                                <TabButton
                                    label="Households"
                                    count={householdTotal}
                                    active={activeTab === "households"}
                                    onClick={() => selectTab("households")}
                                />
                                <TabButton
                                    label="Families"
                                    count={communityStats?.families ?? 0}
                                    active={activeTab === "families"}
                                    onClick={() => selectTab("families")}
                                />
                                <TabButton
                                    label="Added by Admin"
                                    count={addedByAdminTotal}
                                    active={activeTab === "added_by_admin"}
                                    onClick={() => selectTab("added_by_admin")}
                                />
                                <TabButton
                                    label="Pending Accounts"
                                    count={pendingTotal}
                                    active={activeTab === "pending"}
                                    onClick={() => selectTab("pending")}
                                />
                                <TabButton
                                    label="Needs Correction"
                                    count={needsCorrectionTotal}
                                    active={activeTab === "needs_correction"}
                                    onClick={() =>
                                        selectTab("needs_correction")
                                    }
                                />
                                <TabButton
                                    label="Rejected"
                                    count={rejectedTotal}
                                    active={activeTab === "rejected"}
                                    onClick={() => selectTab("rejected")}
                                />
                            </div>
                            <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto sm:justify-end">
                                {(activeTab === "all" ||
                                    activeTab === "added_by_admin" ||
                                    activeTab === "households") && (
                                    <>
                                        <select
                                            value={selectedPurokId ?? ""}
                                            onChange={(e) =>
                                                selectPurok(
                                                    e.target.value === ""
                                                        ? null
                                                        : Number(
                                                              e.target.value,
                                                          ),
                                                )
                                            }
                                            className="h-9 rounded-lg border border-line-soft bg-surface px-2 text-xs text-ink outline-none focus:border-brand"
                                        >
                                            <option value="">All Puroks</option>
                                            {safePuroks.map((p) => (
                                                <option key={p.id} value={p.id}>
                                                    {p.name}
                                                </option>
                                            ))}
                                        </select>
                                        {(activeTab === "all" ||
                                            activeTab === "added_by_admin") && (
                                            <>
                                                <select
                                                    value={
                                                        selectedHouseholdAssignment
                                                    }
                                                    onChange={(e) =>
                                                        selectDirectoryFilter(
                                                            "household_assignment",
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="h-9 rounded-lg border border-line-soft bg-surface px-2 text-xs text-ink outline-none focus:border-brand"
                                                >
                                                    <option value="all">
                                                        Household: All
                                                    </option>
                                                    <option value="assigned">
                                                        Household: Assigned
                                                    </option>
                                                    <option value="unassigned">
                                                        Household: Unassigned
                                                    </option>
                                                </select>
                                                <select
                                                    value={
                                                        selectedFamilyAssignment
                                                    }
                                                    onChange={(e) =>
                                                        selectDirectoryFilter(
                                                            "family_assignment",
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="h-9 rounded-lg border border-line-soft bg-surface px-2 text-xs text-ink outline-none focus:border-brand"
                                                >
                                                    <option value="all">
                                                        Family: All
                                                    </option>
                                                    <option value="assigned">
                                                        Family: Assigned
                                                    </option>
                                                    <option value="unassigned">
                                                        Family: Unassigned
                                                    </option>
                                                </select>
                                                {profilingAvailable && (
                                                    <select
                                                        value={
                                                            selectedProfilingStatus
                                                        }
                                                        onChange={(e) =>
                                                            selectDirectoryFilter(
                                                                "profiling_status",
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="h-9 rounded-lg border border-line-soft bg-surface px-2 text-xs text-ink outline-none focus:border-brand"
                                                    >
                                                        <option value="all">
                                                            Profiling: All
                                                        </option>
                                                        <option value="complete">
                                                            Profiling: Complete
                                                        </option>
                                                        <option value="incomplete">
                                                            Profiling:
                                                            Incomplete
                                                        </option>
                                                        <option value="not_started">
                                                            Profiling: Not
                                                            Started
                                                        </option>
                                                    </select>
                                                )}
                                            </>
                                        )}
                                        {(selectedPurokId !== null ||
                                            selectedHouseholdAssignment !==
                                                "all" ||
                                            selectedFamilyAssignment !==
                                                "all" ||
                                            selectedProfilingStatus !==
                                                "all") && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    navigateResidentsWith({
                                                        purok: undefined,
                                                        household_assignment:
                                                            undefined,
                                                        family_assignment:
                                                            undefined,
                                                        profiling_status:
                                                            undefined,
                                                        all_page: 1,
                                                        added_page: 1,
                                                        household_page: 1,
                                                    })
                                                }
                                                className="h-9 rounded-lg border border-line-soft px-3 text-xs font-medium text-ink-muted hover:bg-canvas"
                                            >
                                                Clear Filters
                                            </button>
                                        )}
                                    </>
                                )}
                                {activeTab !== "families" && (
                                    <div className="relative w-full sm:w-72">
                                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-faint" />
                                        <input
                                            type="search"
                                            value={
                                                usesDirectorySearch
                                                    ? approvedSearch
                                                    : registrationSearch
                                            }
                                            onChange={(event) => {
                                                if (usesDirectorySearch)
                                                    setApprovedSearch(
                                                        event.target.value,
                                                    );
                                                else
                                                    setRegistrationSearch(
                                                        event.target.value,
                                                    );
                                            }}
                                            placeholder={
                                                activeSearchPlaceholder
                                            }
                                            className="h-9 w-full rounded-lg border border-line-soft bg-surface pr-3 pl-9 text-sm text-ink outline-none placeholder:text-ink-faint focus:border-brand focus:ring-2 focus:ring-brand/20"
                                        />
                                    </div>
                                )}
                            </div>{" "}
                        </div>

                        {flash?.success && visibleFlashKey === flashKey && (
                            <div className="fixed top-4 right-4 z-[80] max-w-sm rounded-lg border border-success/30 bg-white px-4 py-3 shadow-lg">
                                <p className="text-sm font-medium text-success">
                                    {flash.success}
                                </p>
                            </div>
                        )}
                        {flash?.error && visibleFlashKey === flashKey && (
                            <div className="fixed top-4 right-4 z-[80] max-w-sm rounded-lg border border-red-200 bg-white px-4 py-3 shadow-lg">
                                <p className="text-sm font-medium text-red-700">
                                    {flash.error}
                                </p>
                            </div>
                        )}

                        {approveError && (
                            <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3">
                                <p className="text-sm font-medium text-red-700">
                                    {approveError}
                                </p>
                            </div>
                        )}

                        {residentActionError && (
                            <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3">
                                <p className="text-sm font-medium text-red-700">
                                    {residentActionError}
                                </p>
                            </div>
                        )}

                        {activeTab === "all" && (
                            <Deferred
                                data="allResidents"
                                fallback={
                                    <AdminPageSkeleton rows={7} columns={4} />
                                }
                            >
                                <AllResidentsTable
                                    paginator={allPaginator}
                                    onNavigate={navigateResidents}
                                    onViewResident={openResidentDetails}
                                    onEditResident={openEditResident}
                                    onToggleAccount={toggleAccountStatus}
                                    onOpenHousehold={(householdId) => {
                                        void openViewHousehold(householdId);
                                    }}
                                    onOpenFamily={openFamilyProfile}
                                    loadingEditResidentId={
                                        loadingEditResidentId
                                    }
                                />
                            </Deferred>
                        )}

                        {activeTab === "added_by_admin" && (
                            <Deferred
                                data="addedByAdmin"
                                fallback={
                                    <AdminPageSkeleton rows={7} columns={4} />
                                }
                            >
                                <AddedByAdminResidentsTable
                                    residents={adminAddedResidents}
                                    paginator={addedByAdminPaginator}
                                    onNavigate={navigateResidents}
                                    onToggleStatus={toggleResidentStatus}
                                    onToggleAccount={toggleAccountStatus}
                                    onRevokeQr={revokeQrCredential}
                                    onReissueQr={reissueQrCredential}
                                    onView={(resident) =>
                                        openResidentDetails(resident.id)
                                    }
                                />
                            </Deferred>
                        )}
                        {activeTab === "households" && (
                            <Deferred
                                data="households"
                                fallback={
                                    <AdminPageSkeleton rows={7} columns={4} />
                                }
                            >
                                <div className="space-y-4">
                                    <div className="flex justify-end">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                createHouseholdForm.reset();
                                                setShowCreateHousehold(true);
                                            }}
                                            className="inline-flex items-center gap-1.5 rounded-lg bg-brand px-4 py-2 text-xs font-semibold text-white shadow-card hover:bg-brand/90"
                                        >
                                            + Create Household
                                        </button>
                                    </div>
                                    <HouseholdsTable
                                        paginator={householdPaginator}
                                        onNavigate={navigateResidents}
                                        onViewHousehold={openViewHousehold}
                                        onEditHousehold={openEditHousehold}
                                        onOpenFamily={openFamilyProfile}
                                        loadingHouseholdId={loadingHouseholdId}
                                    />
                                </div>
                            </Deferred>
                        )}

                        {activeTab === "families" && (
                            <FamiliesTab
                                puroks={safePuroks}
                                selectedPurokId={selectedPurokId}
                                requestedFamilyId={familyProfileRequest}
                                requestedFamilyEditId={familyEditRequest}
                                familyViewDismissToken={familyViewDismissToken}
                                onFamilyProfileHandled={() => setFamilyProfileRequest(null)}


                                onOpenResident={openResidentDetails}
                                onRegisterFamilyMember={openCreateResidentForFamily}
                                onOpenHousehold={(householdId) => { void openViewHousehold(householdId); }}

                                onProfileBack={goBack}
                                onProfileClose={clearProfileStates}
                                profilingAvailable={profilingAvailable}
                            />
                        )}

                        {activeTab === "pending" &&
                            (livePending.error ||
                                selectedPurokId !== null ||
                                registrationSearch.trim() !== "" ||
                                pendingPaginator.current_page > 1) && (
                                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 text-sm text-ink">
                                    <div>
                                        {livePending.error && (
                                            <p
                                                role="alert"
                                                className="mt-1 text-red-700"
                                            >
                                                {livePending.error}
                                            </p>
                                        )}
                                        {(selectedPurokId !== null ||
                                            registrationSearch.trim() !==
                                                "") && (
                                            <p className="mt-1">
                                                Filters are active: showing{" "}
                                                {pendingPaginator.total} of{" "}
                                                {livePending.total ??
                                                    stats.pendingRegistrations}{" "}
                                                pending applications in your
                                                barangay.
                                            </p>
                                        )}
                                    </div>
                                    <div className="flex gap-3">
                                        {(selectedPurokId !== null ||
                                            registrationSearch.trim() !== "" ||
                                            pendingPaginator.current_page >
                                                1) && (
                                            <button
                                                type="button"
                                                className="text-sm font-semibold text-brand underline"
                                                onClick={() => {
                                                    setRegistrationSearch("");
                                                    lastQueriedRegistration.current =
                                                        "";
                                                    navigateResidentsWith({
                                                        purok: undefined,
                                                        registration_search:
                                                            undefined,
                                                        pending_page: 1,
                                                    });
                                                }}
                                            >
                                                View all pending accounts
                                            </button>
                                        )}
                                    </div>
                                </div>
                            )}

                        {activeTab === "pending" && (
                            <Deferred
                                data="pendingRegistrations"
                                fallback={
                                    <AdminPageSkeleton rows={7} columns={4} />
                                }
                            >
                                <PendingRegistrationsTable
                                    applications={pendingRows}
                                    paginator={pendingPaginator}
                                    onNavigate={navigateResidents}
                                    searchActive={
                                        registrationSearch.trim() !== ""
                                    }
                                    onView={openApplicationReview}
                                    onReject={openReject}
                                    onApprove={openApplicationReview}
                                    processingApproveId={processingApproveId}
                                    onRetryNotification={
                                        retryDecisionNotification
                                    }
                                />
                            </Deferred>
                        )}

                        {activeTab === "needs_correction" && (
                            <Deferred
                                data="needsCorrectionRegistrations"
                                fallback={
                                    <AdminPageSkeleton rows={7} columns={4} />
                                }
                            >
                                <PendingRegistrationsTable
                                    applications={needsCorrectionRows}
                                    paginator={needsCorrectionPaginator}
                                    onNavigate={navigateResidents}
                                    searchActive={
                                        registrationSearch.trim() !== ""
                                    }
                                    onView={openApplicationReview}
                                    onReject={openReject}
                                    onApprove={openApplicationReview}
                                    processingApproveId={processingApproveId}
                                    onRetryNotification={
                                        retryDecisionNotification
                                    }
                                />
                            </Deferred>
                        )}

                        {activeTab === "rejected" && (
                            <Deferred
                                data="rejectedRegistrations"
                                fallback={
                                    <AdminPageSkeleton rows={7} columns={4} />
                                }
                            >
                                <RejectedRegistrationsTable
                                    applications={rejectedRows}
                                    paginator={rejectedPaginator}
                                    onNavigate={navigateResidents}
                                    searchActive={
                                        registrationSearch.trim() !== ""
                                    }
                                    onView={(application) =>
                                        openRegistrationDetails(application.id)
                                    }
                                    onRetryNotification={
                                        retryDecisionNotification
                                    }
                                />
                            </Deferred>
                        )}
                    </div>
                </Deferred>

                {selectedApplication && (
                    <ApplicationModal
                        key={selectedApplication.id}
                        application={selectedApplication}
                        approveError={approveError}
                        onClose={() => {
                            if (processingApproveId !== null) {
                                return;
                            }

                            setSelectedApplication(null);
                            setApproveError("");
                        }}
                        onReject={() => openReject(selectedApplication)}
                        onRequestCorrection={() => {
                            setCorrectingApplication(selectedApplication);
                            setSelectedApplication(null);
                        }}
                        onApprove={(residentId) =>
                            approveRegistration(selectedApplication, residentId)
                        }
                        processingApprove={
                            processingApproveId === selectedApplication.id
                        }
                    />
                )}

                {correctingApplication && (
                    <CorrectionRequestModal
                        application={correctingApplication}
                        onClose={() => setCorrectingApplication(null)}
                    />
                )}

                {rejectingApplication && (
                    <RejectModal
                        application={rejectingApplication}
                        reason={rejectionReason}
                        setReason={(value) => {
                            setRejectionReason(value);
                            if (rejectError) {
                                setRejectError("");
                            }
                        }}
                        emailSafeReason={emailSafeRejectionReason}
                        setEmailSafeReason={setEmailSafeRejectionReason}
                        error={rejectError}
                        processing={processingReject}
                        onCancel={() => {
                            if (processingReject) {
                                return;
                            }

                            setRejectingApplication(null);
                            setRejectionReason("");
                            setEmailSafeRejectionReason("");
                            setRejectError("");
                        }}
                        onSubmit={rejectRegistration}
                    />
                )}

                {showCreateResident && (
                    <ModalContainer>
                        <div className="my-auto w-full max-w-2xl overflow-hidden rounded-xl bg-white shadow-xl">
                            <ModalHeader
                                title="Add Resident"
                                description="Create a canonical Resident record without creating a portal account."
                                onBack={
                                    createReturnProfile.current
                                        ? () =>
                                              confirmDiscard(
                                                  createResidentForm.isDirty,
                                                  () => {
                                                      if (
                                                          createResidentForm.processing
                                                      )
                                                          return;
                                                      const rp =
                                                          createReturnProfile.current;
                                                      setShowCreateResident(
                                                          false,
                                                      );
                                                      if (
                                                          rp?.kind ===
                                                          "householdView"
                                                      )
                                                          void openViewHousehold(
                                                              rp.id,
                                                              { push: false },
                                                          );
                                                      else if (
                                                          rp?.kind ===
                                                          "householdEdit"
                                                      )
                                                          void openEditHousehold(
                                                              rp.id,
                                                              { push: false },
                                                          );
                                                      else if (
                                                          rp?.kind ===
                                                          "familyView"
                                                      )
                                                          openFamilyProfile(
                                                              rp.id,
                                                              { push: false },
                                                          );
                                                  },
                                              )
                                        : undefined
                                }
                                onClose={() =>
                                    confirmDiscard(
                                        createResidentForm.isDirty,
                                        () => {
                                            if (!createResidentForm.processing) {
                                                createReturnProfile.current =
                                                    null;
                                                setShowCreateResident(false);
                                            }
                                        },
                                    )
                                }
                            />

                            <form
                                onSubmit={submitCreateResident}
                                className="max-h-[70vh] space-y-4 overflow-y-auto px-5 py-5"
                            >
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <CreateField
                                        label="Purok"
                                        error={
                                            createResidentForm.errors.purok_id
                                        }
                                    >
                                        <select
                                            value={
                                                createResidentForm.data.purok_id
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "purok_id",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            <option value="">
                                                Select purok
                                            </option>
                                            {safePuroks.map((purok) => (
                                                <option
                                                    key={purok.id}
                                                    value={purok.id}
                                                >
                                                    {purok.name}
                                                </option>
                                            ))}
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="Household"
                                        error={
                                            createResidentForm.errors
                                                .household_mode
                                        }
                                    >
                                        <select
                                            value={
                                                createResidentForm.data
                                                    .household_mode
                                            }
                                            onChange={(event) => {
                                                createResidentForm.setData(
                                                    "household_mode",
                                                    event.target.value,
                                                );
                                                createResidentForm.setData({
                                                    household_id: "",
                                                    family_id: "",
                                                    family_relationship: "",
                                                });
                                            }}
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        >
                                            <option value="none">
                                                No household assignment
                                            </option>
                                            <option value="new">
                                                Create household, set as head
                                            </option>
                                            <option value="existing">
                                                Attach to existing household
                                            </option>
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="First Name"
                                        error={
                                            createResidentForm.errors.first_name
                                        }
                                    >
                                        <input
                                            value={
                                                createResidentForm.data
                                                    .first_name
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "first_name",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Middle Name"
                                        error={
                                            createResidentForm.errors
                                                .middle_name
                                        }
                                    >
                                        <input
                                            value={
                                                createResidentForm.data
                                                    .middle_name
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "middle_name",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Last Name"
                                        error={
                                            createResidentForm.errors.last_name
                                        }
                                    >
                                        <input
                                            value={
                                                createResidentForm.data
                                                    .last_name
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "last_name",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Suffix"
                                        error={createResidentForm.errors.suffix}
                                    >
                                        <input
                                            value={
                                                createResidentForm.data.suffix
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "suffix",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Birthdate"
                                        error={
                                            createResidentForm.errors.birthdate
                                        }
                                    >
                                        <BirthdateInput
                                            value={
                                                createResidentForm.data
                                                    .birthdate
                                            }
                                            onChange={(value) =>
                                                createResidentForm.setData(
                                                    "birthdate",
                                                    value,
                                                )
                                            }
                                            className="mt-1"
                                            required
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Sex"
                                        error={createResidentForm.errors.sex}
                                    >
                                        <select
                                            value={createResidentForm.data.sex}
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "sex",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            <option value="">Select sex</option>
                                            <option value="Male">Male</option>
                                            <option value="Female">
                                                Female
                                            </option>
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="Civil Status"
                                        error={
                                            createResidentForm.errors
                                                .civil_status
                                        }
                                    >
                                        <select
                                            value={
                                                createResidentForm.data
                                                    .civil_status
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "civil_status",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            <option value="">
                                                Select civil status
                                            </option>
                                            <option value="Single">
                                                Single
                                            </option>
                                            <option value="Married">
                                                Married
                                            </option>
                                            <option value="Widowed">
                                                Widowed
                                            </option>
                                            <option value="Separated">
                                                Separated
                                            </option>
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="Mobile Number (optional)"
                                        error={createResidentForm.errors.mobile}
                                    >
                                        <input
                                            value={
                                                createResidentForm.data.mobile
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "mobile",
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="09XXXXXXXXX"
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Email Address (optional)"
                                        error={createResidentForm.errors.email}
                                    >
                                        <input
                                            type="email"
                                            value={
                                                createResidentForm.data.email
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "email",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>
                                </div>

                                {createResidentForm.data.household_mode ===
                                    "existing" && (
                                    <div className="rounded-lg border border-line-soft p-3">
                                        <CreateField
                                            label="Search household head or code"
                                            error={
                                                createResidentForm.errors
                                                    .household_id
                                            }
                                        >
                                            <input
                                                value={householdSearch}
                                                onChange={(event) => {
                                                    setHouseholdSearch(
                                                        event.target.value,
                                                    );
                                                    createResidentForm.setData(
                                                        "household_id",
                                                        "",
                                                    );
                                                }}
                                                placeholder="Name or HH code"
                                                className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            />
                                        </CreateField>
                                        <div className="mt-2 space-y-1">
                                            {householdMatches.map(
                                                (household) => (
                                                    <button
                                                        type="button"
                                                        key={household.id}
                                                        onClick={() => {
                                                            createResidentForm.setData(
                                                                "household_id",
                                                                String(
                                                                    household.id,
                                                                ),
                                                            );
                                                            setHouseholdSearch(
                                                                `${household.code} · ${household.head}`,
                                                            );
                                                            setHouseholdMatches(
                                                                [],
                                                            );
                                                        }}
                                                        className="block w-full rounded border border-line-soft px-3 py-2 text-left text-xs hover:bg-canvas"
                                                    >
                                                        {household.code} ·{" "}
                                                        {household.head} ·{" "}
                                                        {
                                                            household.members_count
                                                        }{" "}
                                                        member(s)
                                                    </button>
                                                ),
                                            )}
                                        </div>
                                    </div>
                                )}

                                {createResidentForm.data.household_mode !==
                                    "none" && (
                                    <CreateField
                                        label="Relationship to household head"
                                        error={
                                            createResidentForm.errors
                                                .household_relationship
                                        }
                                    >
                                        <input
                                            value={
                                                createResidentForm.data
                                                    .household_relationship
                                            }
                                            onChange={(event) =>
                                                createResidentForm.setData(
                                                    "household_relationship",
                                                    event.target.value,
                                                )
                                            }
                                            placeholder={
                                                createResidentForm.data
                                                    .household_mode === "new"
                                                    ? "Head"
                                                    : "e.g. Spouse, Child"
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        />
                                    </CreateField>
                                )}

                                <CreateField
                                    label="Address"
                                    error={
                                        createResidentForm.errors.address_line
                                    }
                                >
                                    <textarea
                                        value={
                                            createResidentForm.data.address_line
                                        }
                                        onChange={(event) =>
                                            createResidentForm.setData(
                                                "address_line",
                                                event.target.value,
                                            )
                                        }
                                        rows={3}
                                        className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        required
                                    />
                                </CreateField>

                                <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900">
                                    An invitation is sent when an email address
                                    is provided. The QR code is not emailed;
                                    deliver it securely from the Resident
                                    details view.
                                </p>

                                <div className="flex justify-end gap-2 border-t border-line-soft pt-4">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setShowCreateResident(false)
                                        }
                                        className="rounded-lg border border-line px-4 py-2 text-sm font-medium text-ink-muted hover:bg-canvas"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={createResidentForm.processing}
                                        className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand/90 disabled:opacity-60"
                                    >
                                        {createResidentForm.processing
                                            ? "Creating..."
                                            : "Create Resident"}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </ModalContainer>
                )}

                {editingResident && (
                    <ModalContainer
                        label={`Edit resident ${editingResident.resident_number}`}
                        onClose={() =>
                            confirmDiscard(editResidentForm.isDirty, () => {
                                if (!editResidentForm.processing) {
                                    setEditingResident(null);
                                    editResidentForm.reset();
                                    goBack();
                                }
                            })
                        }
                    >
                        <div className="my-auto w-full max-w-2xl overflow-hidden rounded-xl bg-white shadow-xl">
                            <ProfileModalHeader
                                title={`Edit Resident · ${editingResident.resident_number}`}
                                description="Update resident profile and household assignment."
                                crumbs={profileCrumbs()}
                                onBack={() =>
                                    confirmDiscard(
                                        editResidentForm.isDirty,
                                        goBack,
                                    )
                                }
                                onClose={() =>
                                    confirmDiscard(
                                        editResidentForm.isDirty,
                                        () => {
                                            if (!editResidentForm.processing) {
                                                setEditingResident(null);
                                                editResidentForm.reset();
                                                closeProfileViewer();
                                            }
                                        },
                                    )
                                }
                            />

                            <form
                                onSubmit={submitEditResident}
                                className="max-h-[70vh] space-y-4 overflow-y-auto px-5 py-5"
                            >
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <CreateField
                                        label="Purok"
                                        error={editResidentForm.errors.purok_id}
                                    >
                                        <select
                                            value={
                                                editResidentForm.data.purok_id
                                            }
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "purok_id",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            <option value="">
                                                Select purok
                                            </option>
                                            {safePuroks.map((purok) => (
                                                <option
                                                    key={purok.id}
                                                    value={purok.id}
                                                >
                                                    {purok.name}
                                                </option>
                                            ))}
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="Household"
                                        error={
                                            editResidentForm.errors
                                                .household_mode
                                        }
                                    >
                                        <select
                                            value={
                                                editResidentForm.data
                                                    .household_mode
                                            }
                                            onChange={(event) => {
                                                const mode = event.target.value;
                                                editResidentForm.setData(
                                                    "household_mode",
                                                    mode,
                                                );
                                                if (mode === "none") {
                                                    editResidentForm.setData(
                                                        "household_id",
                                                        "",
                                                    );
                                                    editResidentForm.setData(
                                                        "household_relationship",
                                                        "",
                                                    );
                                                } else if (mode === "new") {
                                                    editResidentForm.setData(
                                                        "household_id",
                                                        "",
                                                    );
                                                    editResidentForm.setData(
                                                        "household_relationship",
                                                        "Head",
                                                    );
                                                }
                                            }}
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        >
                                            {editingResident.household && (
                                                <option value="preserve">
                                                    Current (
                                                    {
                                                        editingResident
                                                            .household.code
                                                    }
                                                    )
                                                </option>
                                            )}
                                            <option value="none">
                                                No household assignment
                                            </option>
                                            <option value="existing">
                                                Assign to existing household
                                            </option>
                                            <option value="new">
                                                Create household, set as head
                                            </option>
                                        </select>
                                    </CreateField>
                                </div>

                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <CreateField
                                        label="First name"
                                        error={
                                            editResidentForm.errors.first_name
                                        }
                                    >
                                        <input
                                            value={
                                                editResidentForm.data.first_name
                                            }
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "first_name",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Middle name"
                                        error={
                                            editResidentForm.errors.middle_name
                                        }
                                    >
                                        <input
                                            value={
                                                editResidentForm.data
                                                    .middle_name
                                            }
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "middle_name",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>
                                </div>

                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <CreateField
                                        label="Last name"
                                        error={
                                            editResidentForm.errors.last_name
                                        }
                                    >
                                        <input
                                            value={
                                                editResidentForm.data.last_name
                                            }
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "last_name",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Suffix"
                                        error={editResidentForm.errors.suffix}
                                    >
                                        <input
                                            value={editResidentForm.data.suffix}
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "suffix",
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="Jr., Sr., III"
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>
                                </div>

                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    <CreateField
                                        label="Birthdate"
                                        error={
                                            editResidentForm.errors.birthdate
                                        }
                                    >
                                        <BirthdateInput
                                            value={
                                                editResidentForm.data.birthdate
                                            }
                                            onChange={(val) =>
                                                editResidentForm.setData(
                                                    "birthdate",
                                                    val,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Sex"
                                        error={editResidentForm.errors.sex}
                                    >
                                        <select
                                            value={editResidentForm.data.sex}
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "sex",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            <option value="">Select sex</option>
                                            <option value="Male">Male</option>
                                            <option value="Female">
                                                Female
                                            </option>
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="Civil status"
                                        error={
                                            editResidentForm.errors.civil_status
                                        }
                                    >
                                        <select
                                            value={
                                                editResidentForm.data
                                                    .civil_status
                                            }
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "civil_status",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            <option value="">
                                                Select status
                                            </option>
                                            <option value="Single">
                                                Single
                                            </option>
                                            <option value="Married">
                                                Married
                                            </option>
                                            <option value="Widowed">
                                                Widowed
                                            </option>
                                            <option value="Separated">
                                                Separated
                                            </option>
                                        </select>
                                    </CreateField>
                                </div>

                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <CreateField
                                        label="Mobile number (optional)"
                                        error={editResidentForm.errors.mobile}
                                    >
                                        <input
                                            value={editResidentForm.data.mobile}
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "mobile",
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="09XXXXXXXXX"
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>

                                    <CreateField
                                        label="Email"
                                        error={editResidentForm.errors.email}
                                    >
                                        <input
                                            type="email"
                                            value={editResidentForm.data.email}
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "email",
                                                    event.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        />
                                    </CreateField>
                                </div>

                                {editResidentForm.data.household_mode ===
                                    "existing" && (
                                    <div className="rounded-lg border border-line-soft p-3">
                                        <CreateField
                                            label="Search household head or code"
                                            error={
                                                editResidentForm.errors
                                                    .household_id
                                            }
                                        >
                                            <input
                                                value={editHouseholdSearch}
                                                onChange={(event) => {
                                                    setEditHouseholdSearch(
                                                        event.target.value,
                                                    );
                                                    editResidentForm.setData(
                                                        "household_id",
                                                        "",
                                                    );
                                                }}
                                                placeholder="Name or HH code"
                                                className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            />
                                        </CreateField>
                                        <div className="mt-2 space-y-1">
                                            {editHouseholdMatches.map(
                                                (household) => (
                                                    <button
                                                        type="button"
                                                        key={household.id}
                                                        onClick={() => {
                                                            editResidentForm.setData(
                                                                "household_id",
                                                                String(
                                                                    household.id,
                                                                ),
                                                            );
                                                            setEditHouseholdSearch(
                                                                `${household.code} · ${household.head}`,
                                                            );
                                                            setEditHouseholdMatches(
                                                                [],
                                                            );
                                                        }}
                                                        className="block w-full rounded border border-line-soft px-3 py-2 text-left text-xs hover:bg-canvas"
                                                    >
                                                        {household.code} ·{" "}
                                                        {household.head} ·{" "}
                                                        {
                                                            household.members_count
                                                        }{" "}
                                                        member(s)
                                                    </button>
                                                ),
                                            )}
                                        </div>
                                    </div>
                                )}

                                {editResidentForm.data.household_mode !==
                                    "none" && (
                                    <CreateField
                                        label="Relationship to household head"
                                        error={
                                            editResidentForm.errors
                                                .household_relationship
                                        }
                                    >
                                        <input
                                            value={
                                                editResidentForm.data
                                                    .household_relationship
                                            }
                                            onChange={(event) =>
                                                editResidentForm.setData(
                                                    "household_relationship",
                                                    event.target.value,
                                                )
                                            }
                                            placeholder={
                                                editResidentForm.data
                                                    .household_mode === "new"
                                                    ? "Head"
                                                    : "e.g. Spouse, Child"
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        />
                                    </CreateField>
                                )}

                                <CreateField
                                    label="Address"
                                    error={editResidentForm.errors.address_line}
                                >
                                    <textarea
                                        value={
                                            editResidentForm.data.address_line
                                        }
                                        onChange={(event) =>
                                            editResidentForm.setData(
                                                "address_line",
                                                event.target.value,
                                            )
                                        }
                                        rows={3}
                                        className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        required
                                    />
                                </CreateField>

                                <div className="flex justify-end gap-2 border-t border-line-soft pt-4">
                                    <button
                                        type="button"
                                        onClick={() => setEditingResident(null)}
                                        className="rounded-lg border border-line px-4 py-2 text-sm font-medium text-ink-muted hover:bg-canvas"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={editResidentForm.processing}
                                        className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand/90 disabled:opacity-60"
                                    >
                                        {editResidentForm.processing
                                            ? "Saving..."
                                            : "Save Changes"}
                                    </button>
                                </div>
                            </form>

                            <div className="border-line-soft border-t px-5 py-5">
                                <ProfilingEditor
                                    ownerType="resident"
                                    ownerId={editingResident.id}
                                    available={profilingAvailable}
                                    cacheIdentity={profilingCacheIdentity}
                                    onDirtyChange={setProfilingDirty}
                                    onNavigate={(targetType, targetId) => {
                                        if (targetType === "household") {
                                            void openViewHousehold(targetId);
                                        } else if (targetType === "family") {
                                            void openFamilyProfile(targetId);
                                        }
                                    }}
                                    onSaved={() => {
                                        setProfilingRefreshToken(
                                            (token) => token + 1,
                                        );
                                        void openEditResident(
                                            editingResident.id,
                                            { push: false },
                                        );
                                    }}
                                />
                            </div>
                        </div>
                    </ModalContainer>
                )}

                {details && !showCreateResident && (
                    <ResidentDetailsModal
                        details={details}
                        onClose={closeDetails}
                        onBack={goBack}
                        crumbs={profileCrumbs()}
                        bodyRef={profileBodyRef}
                        onBodyScroll={(scrollTop) => {
                            const current =
                                profileStack[profileStack.length - 1];
                            if (current) {
                                recordProfileScroll(current.key, scrollTop);
                            }
                        }}
                        onRetryNotification={retryDecisionNotification}
                        onOpenFamilyProfile={openFamilyProfile}
                        onOpenHousehold={(householdId) => {
                            void openViewHousehold(householdId);
                        }}
                        profilingAvailable={profilingAvailable}
                        onProfilingDirtyChange={setProfilingDirty}
                        onProfilingNavigate={(_targetType, _targetId) => {}}
                        onProfilingSaved={(residentId) => {
                            setProfilingRefreshToken((token) => token + 1);
                            void loadDetails("resident", residentId);
                        }}
                        cacheIdentity={profilingCacheIdentity}
                        incomeAvailable={Boolean(incomeAvailable)}
                        incomeCanView={Boolean(incomeCanView)}
                        incomeCanEdit={Boolean(incomeCanEdit)}
                        onIncomeSaved={() => {
                            if (details?.resident)
                                void loadDetails(
                                    "resident",
                                    details.resident.id,
                                );
                        }}
                    />
                )}

                {creatingFamilyForHousehold && (
                    <ModalContainer
                        label="Create New Family"
                        onClose={() =>
                            !submittingHouseholdFamily &&
                            setCreatingFamilyForHousehold(null)
                        }
                    >
                        <div className="my-auto w-full max-w-2xl overflow-hidden rounded-xl bg-white shadow-xl">
                            <ModalHeader
                                title="Create New Family"
                                description={`Household ${creatingFamilyForHousehold.code} is preselected. Select members and designate a family head.`}
                                onClose={() =>
                                    !submittingHouseholdFamily &&
                                    setCreatingFamilyForHousehold(null)
                                }
                            />
                            <form
                                onSubmit={submitHouseholdFamily}
                                className="max-h-[70vh] space-y-4 overflow-y-auto px-5 py-5 text-sm"
                            >
                                <CreateField label="Household">
                                    <input
                                        value={`${creatingFamilyForHousehold.code} — ${creatingFamilyForHousehold.purok_name || "Unassigned"}`}
                                        disabled
                                        className="mt-1 w-full rounded-lg border border-line bg-canvas px-3 py-2 text-sm text-ink-muted"
                                    />
                                </CreateField>
                                <CreateField label="Family Name (optional)">
                                    <input
                                        value={householdFamilyForm.family_name}
                                        onChange={(e) =>
                                            setHouseholdFamilyForm(
                                                (f: any) => ({
                                                    ...f,
                                                    family_name: e.target.value,
                                                }),
                                            )
                                        }
                                        className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                    />
                                </CreateField>
                                <div>
                                    <p className="text-[11px] font-semibold text-ink">
                                        Members to include
                                    </p>
                                    <p className="mt-1 text-[11px] text-ink-muted">
                                        Only unassigned household residents are
                                        selectable. Head is required.
                                    </p>
                                    <div className="mt-2 max-h-56 space-y-2 overflow-y-auto rounded-lg border border-line-soft p-3">
                                        {creatingFamilyForHousehold.members
                                            .filter((m) => !m.family_id)
                                            .map((m) => {
                                                const checked =
                                                    householdFamilyForm.member_ids.includes(
                                                        m.id,
                                                    ) ||
                                                    String(
                                                        householdFamilyForm.head_resident_id,
                                                    ) === String(m.id);
                                                const isHead =
                                                    String(
                                                        householdFamilyForm.head_resident_id,
                                                    ) === String(m.id);
                                                return (
                                                    <label
                                                        key={m.id}
                                                        className="flex items-center justify-between gap-2 rounded border border-line-soft px-3 py-2 text-xs"
                                                    >
                                                        <span className="flex items-center gap-2">
                                                            <input
                                                                type="checkbox"
                                                                checked={
                                                                    checked
                                                                }
                                                                onChange={(
                                                                    e,
                                                                ) => {
                                                                    const id =
                                                                        m.id;
                                                                    setHouseholdFamilyForm(
                                                                        (
                                                                            f: any,
                                                                        ) => {
                                                                            const ids =
                                                                                new Set<number>(
                                                                                    f.member_ids,
                                                                                );
                                                                            if (
                                                                                e
                                                                                    .target
                                                                                    .checked
                                                                            )
                                                                                ids.add(
                                                                                    id,
                                                                                );
                                                                            else
                                                                                ids.delete(
                                                                                    id,
                                                                                );
                                                                            let head =
                                                                                f.head_resident_id;
                                                                            if (
                                                                                !e
                                                                                    .target
                                                                                    .checked &&
                                                                                String(
                                                                                    head,
                                                                                ) ===
                                                                                    String(
                                                                                        id,
                                                                                    )
                                                                            )
                                                                                head =
                                                                                    "";
                                                                            return {
                                                                                ...f,
                                                                                member_ids:
                                                                                    Array.from(
                                                                                        ids,
                                                                                    ),
                                                                                head_resident_id:
                                                                                    head,
                                                                            };
                                                                        },
                                                                    );
                                                                }}
                                                            />
                                                            <span className="font-medium text-ink-strong">
                                                                {m.name}
                                                            </span>
                                                            <span className="text-ink-muted">
                                                                {m.relationship ||
                                                                    "Member"}
                                                            </span>
                                                        </span>
                                                        <span className="flex items-center gap-2">
                                                            <input
                                                                type="radio"
                                                                name="new-family-head"
                                                                checked={isHead}
                                                                onChange={() =>
                                                                    setHouseholdFamilyForm(
                                                                        (
                                                                            f: any,
                                                                        ) => ({
                                                                            ...f,
                                                                            head_resident_id:
                                                                                String(
                                                                                    m.id,
                                                                                ),
                                                                            member_ids:
                                                                                Array.from(
                                                                                    new Set(
                                                                                        [
                                                                                            ...(f.member_ids ||
                                                                                                []),
                                                                                            m.id,
                                                                                        ],
                                                                                    ),
                                                                                ),
                                                                        }),
                                                                    )
                                                                }
                                                            />
                                                            <span className="text-[11px] text-ink-muted">
                                                                Head
                                                            </span>
                                                        </span>
                                                    </label>
                                                );
                                            })}
                                        {creatingFamilyForHousehold.members.filter(
                                            (m) => !m.family_id,
                                        ).length === 0 && (
                                            <p className="text-xs text-ink-muted">
                                                No unassigned household members
                                                available.
                                            </p>
                                        )}
                                    </div>
                                </div>
                                {householdFamilyError && (
                                    <p className="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">
                                        {householdFamilyError}
                                    </p>
                                )}
                                <div className="flex justify-end gap-3 pt-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setCreatingFamilyForHousehold(null)
                                        }
                                        disabled={submittingHouseholdFamily}
                                        className="rounded-lg border border-line px-4 py-2 text-sm font-medium text-ink-muted hover:bg-canvas disabled:opacity-50"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={
                                            submittingHouseholdFamily ||
                                            !householdFamilyForm.head_resident_id
                                        }
                                        className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand/90 disabled:opacity-60"
                                    >
                                        {submittingHouseholdFamily
                                            ? "Creating..."
                                            : "Create Family"}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </ModalContainer>
                )}

                {showCreateHousehold && (
                    <ModalContainer>
                        <div className="my-auto w-full max-w-2xl overflow-hidden rounded-xl bg-white shadow-xl">
                            <ModalHeader
                                title="Create Household"
                                description="Establish a new household, select purok, and optionally attach initial members."
                                onClose={() => {
                                    if (!createHouseholdForm.processing) {
                                        setShowCreateHousehold(false);
                                    }
                                }}
                            />
                            <form
                                onSubmit={submitCreateHousehold}
                                className="max-h-[75vh] space-y-4 overflow-y-auto px-5 py-5"
                            >
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <CreateField
                                        label="Purok"
                                        error={
                                            createHouseholdForm.errors.purok_id
                                        }
                                    >
                                        <select
                                            value={
                                                createHouseholdForm.data
                                                    .purok_id
                                            }
                                            onChange={(e) =>
                                                createHouseholdForm.setData(
                                                    "purok_id",
                                                    e.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            <option value="">
                                                Select purok
                                            </option>
                                            {safePuroks.map((p) => (
                                                <option key={p.id} value={p.id}>
                                                    {p.name}
                                                </option>
                                            ))}
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="Household Code (optional)"
                                        error={
                                            createHouseholdForm.errors
                                                .household_code
                                        }
                                    >
                                        <input
                                            type="text"
                                            value={
                                                createHouseholdForm.data
                                                    .household_code
                                            }
                                            onChange={(e) =>
                                                createHouseholdForm.setData(
                                                    "household_code",
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Leave blank to auto-generate"
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm uppercase"
                                        />
                                    </CreateField>
                                </div>

                                <div className="rounded-lg border border-line-soft bg-canvas p-4">
                                    <h4 className="text-xs font-semibold uppercase tracking-wide text-ink">
                                        Household Members (optional)
                                    </h4>
                                    <p className="mt-1 text-xs text-ink-muted">
                                        Search and select residents to attach to
                                        this household.
                                    </p>

                                    <div className="relative mt-3">
                                        <input
                                            type="text"
                                            value={
                                                createHouseholdResidentSearch
                                            }
                                            onChange={(e) =>
                                                setCreateHouseholdResidentSearch(
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Search resident by name..."
                                            className="w-full rounded-lg border border-line bg-white px-3 py-2 text-sm"
                                        />
                                        {createHouseholdResidentMatches.length >
                                            0 && (
                                            <div className="absolute z-10 mt-1 max-h-40 w-full overflow-y-auto rounded-lg border border-line-soft bg-white shadow-lg">
                                                {createHouseholdResidentMatches.map(
                                                    (res) => {
                                                        const alreadyAdded =
                                                            createHouseholdForm.data.members.some(
                                                                (m) =>
                                                                    m.resident_id ===
                                                                    res.id,
                                                            );
                                                        return (
                                                            <button
                                                                key={res.id}
                                                                type="button"
                                                                disabled={
                                                                    alreadyAdded
                                                                }
                                                                onClick={() => {
                                                                    createHouseholdForm.setData(
                                                                        "members",
                                                                        [
                                                                            ...createHouseholdForm
                                                                                .data
                                                                                .members,
                                                                            {
                                                                                resident_id:
                                                                                    res.id,
                                                                                resident_name:
                                                                                    res.full_name,
                                                                                household_relationship:
                                                                                    createHouseholdForm
                                                                                        .data
                                                                                        .members
                                                                                        .length ===
                                                                                    0
                                                                                        ? "Head"
                                                                                        : "Member",
                                                                            },
                                                                        ],
                                                                    );
                                                                    if (
                                                                        createHouseholdForm
                                                                            .data
                                                                            .members
                                                                            .length ===
                                                                        0
                                                                    ) {
                                                                        createHouseholdForm.setData(
                                                                            "head_resident_id",
                                                                            String(
                                                                                res.id,
                                                                            ),
                                                                        );
                                                                    }
                                                                    setCreateHouseholdResidentSearch(
                                                                        "",
                                                                    );
                                                                    setCreateHouseholdResidentMatches(
                                                                        [],
                                                                    );
                                                                }}
                                                                className="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-canvas disabled:opacity-50"
                                                            >
                                                                <span className="font-medium text-ink-strong">
                                                                    {
                                                                        res.full_name
                                                                    }
                                                                </span>
                                                                <span className="text-ink-faint">
                                                                    {res.purok ||
                                                                        "Resident"}
                                                                </span>
                                                            </button>
                                                        );
                                                    },
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    {createHouseholdForm.data.members.length >
                                        0 && (
                                        <div className="mt-3 space-y-2">
                                            {createHouseholdForm.data.members.map(
                                                (member, idx) => (
                                                    <div
                                                        key={member.resident_id}
                                                        className="flex flex-wrap items-center justify-between gap-2 rounded border border-line-soft bg-white p-2.5 text-xs"
                                                    >
                                                        <div className="flex items-center gap-2">
                                                            <input
                                                                type="radio"
                                                                name="create_head_radio"
                                                                checked={
                                                                    createHouseholdForm
                                                                        .data
                                                                        .head_resident_id ===
                                                                    String(
                                                                        member.resident_id,
                                                                    )
                                                                }
                                                                onChange={() =>
                                                                    createHouseholdForm.setData(
                                                                        "head_resident_id",
                                                                        String(
                                                                            member.resident_id,
                                                                        ),
                                                                    )
                                                                }
                                                                title="Designate as head"
                                                            />
                                                            <span className="font-medium text-ink-strong">
                                                                {
                                                                    member.resident_name
                                                                }
                                                            </span>
                                                            {createHouseholdForm
                                                                .data
                                                                .head_resident_id ===
                                                                String(
                                                                    member.resident_id,
                                                                ) && (
                                                                <span className="rounded bg-[#f4f7f4] px-1.5 py-0.5 text-[10px] font-semibold text-[#2d5a27]">
                                                                    Head
                                                                </span>
                                                            )}
                                                        </div>
                                                        <div className="flex items-center gap-2">
                                                            <input
                                                                type="text"
                                                                value={
                                                                    member.household_relationship
                                                                }
                                                                onChange={(
                                                                    e,
                                                                ) => {
                                                                    const updated =
                                                                        [
                                                                            ...createHouseholdForm
                                                                                .data
                                                                                .members,
                                                                        ];
                                                                    updated[
                                                                        idx
                                                                    ].household_relationship =
                                                                        e.target.value;
                                                                    createHouseholdForm.setData(
                                                                        "members",
                                                                        updated,
                                                                    );
                                                                }}
                                                                placeholder="Relationship"
                                                                className="w-28 rounded border border-line px-2 py-1 text-xs"
                                                                required
                                                            />
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    const updated =
                                                                        createHouseholdForm.data.members.filter(
                                                                            (
                                                                                _,
                                                                                i,
                                                                            ) =>
                                                                                i !==
                                                                                idx,
                                                                        );
                                                                    createHouseholdForm.setData(
                                                                        "members",
                                                                        updated,
                                                                    );
                                                                    if (
                                                                        createHouseholdForm
                                                                            .data
                                                                            .head_resident_id ===
                                                                        String(
                                                                            member.resident_id,
                                                                        )
                                                                    ) {
                                                                        createHouseholdForm.setData(
                                                                            "head_resident_id",
                                                                            "",
                                                                        );
                                                                    }
                                                                }}
                                                                className="text-red-600 hover:text-red-800"
                                                            >
                                                                &times;
                                                            </button>
                                                        </div>
                                                    </div>
                                                ),
                                            )}
                                        </div>
                                    )}
                                </div>

                                <div className="flex justify-end gap-3 pt-3">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setShowCreateHousehold(false)
                                        }
                                        className="rounded-lg border border-line px-4 py-2 text-sm font-medium text-ink-muted hover:bg-canvas"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={
                                            createHouseholdForm.processing
                                        }
                                        className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand/90 disabled:opacity-60"
                                    >
                                        {createHouseholdForm.processing
                                            ? "Creating..."
                                            : "Create Household"}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </ModalContainer>
                )}

                {addMemberPopup && (
                    <ModalContainer label="Add Member" zClass="z-[60]" onClose={() => { if (!addMemberForm.processing) { setAddMemberPopup(null); setAddMemberPopupMode("choose"); addMemberForm.reset(); setAddMemberResidentSearch(""); setSelectedAddMemberResident(null); setAddMemberResidentMatches([]); } }}>
                        <div className="my-auto flex max-h-[calc(100dvh-2rem)] w-full max-w-lg flex-col overflow-hidden rounded-xl bg-white shadow-xl">
                            <ProfileModalHeader
                                title="Add Member"
                                description={`Household ${addMemberPopup.household.code}${addMemberPopup.familyCode ? ` / Family ${addMemberPopup.familyCode}` : ""}`}
                                crumbs={profileCrumbs()}
                                onBack={() => { if (addMemberForm.processing) return; if (addMemberPopupMode !== "choose") { setAddMemberPopupMode("choose"); } else { setAddMemberPopup(null); } }}
                                onClose={() => { if (!addMemberForm.processing) { setAddMemberPopup(null); setAddMemberPopupMode("choose"); addMemberForm.reset(); setAddMemberResidentSearch(""); setSelectedAddMemberResident(null); setAddMemberResidentMatches([]); } }}
                            />
                            <div className="min-h-0 space-y-4 overflow-y-auto px-5 py-5 text-sm">
                                {addMemberPopupMode === "choose" ? (
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <button type="button" onClick={() => { setAddMemberPopup(null); setAddMemberPopupMode("choose"); openCreateResidentForHousehold(addMemberPopup.household, addMemberPopup.familyId ?? null); }} className="rounded-lg border border-line-soft p-4 text-left hover:bg-canvas">
                                            <p className="font-semibold text-ink-strong">Register New Resident</p>
                                            <p className="mt-1 text-xs text-ink-muted">Create a new resident record and add them to the selected household/family.</p>
                                        </button>
                                        <button type="button" onClick={() => { setAddMemberPopupMode("assign"); addMemberForm.reset(); setAddMemberResidentSearch(""); setSelectedAddMemberResident(null); setAddMemberResidentMatches([]); }} className="rounded-lg border border-line-soft p-4 text-left hover:bg-canvas">
                                            <p className="font-semibold text-ink-strong">Assign Existing Resident</p>
                                            <p className="mt-1 text-xs text-ink-muted">Search for an existing resident and assign them without creating a duplicate record.</p>
                                        </button>
                                    </div>
                                ) : (
                                    <form onSubmit={submitAddMember} className="space-y-3">
                                        <div className="relative">
                                            <label className="text-xs font-semibold uppercase tracking-wide text-ink-muted">Search resident</label>
                                            <input
                                                type="text"
                                                value={addMemberResidentSearch}
                                                onChange={(e) => { setAddMemberResidentSearch(e.target.value); setSelectedAddMemberResident(null); addMemberForm.setData("resident_id", ""); addMemberForm.clearErrors("resident_id"); }}
                                                placeholder="Search resident by full name..."
                                                className="mt-1 w-full rounded-lg border border-line bg-white px-3 py-2 text-xs"
                                                autoComplete="off"
                                            />
                                            {addMemberOptions.length > 0 && (
                                                <div className="absolute z-10 mt-1 max-h-40 w-full overflow-y-auto rounded-lg border border-line-soft bg-white shadow-lg">
                                                    {addMemberOptions.map((res) => (
                                                        <button key={res.id} type="button" onClick={() => { addMemberForm.setData("resident_id", String(res.id)); setSelectedAddMemberResident({ id: res.id, full_name: res.full_name }); setAddMemberResidentSearch(res.full_name); setAddMemberResidentMatches([]); }} className="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-canvas">
                                                            <span className="font-medium text-ink-strong">{res.full_name}</span>
                                                            <span className="text-ink-faint">{res.purok}</span>
                                                        </button>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                        {selectedAddMemberResident && (
                                            <div className="rounded-lg bg-canvas p-3 text-xs text-ink-muted">
                                                Selected: <span className="font-medium text-ink-strong">{selectedAddMemberResident.full_name}</span>. If the resident is already assigned elsewhere, use the transfer workflow from the household/family actions.
                                            </div>
                                        )}
                                        <div>
                                            <label className="text-xs font-semibold uppercase tracking-wide text-ink-muted">Relationship to household head</label>
                                            <input value={addMemberForm.data.household_relationship} onChange={(e) => addMemberForm.setData("household_relationship", e.target.value)} className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-xs" placeholder="e.g. Spouse, Child" required />
                                        </div>
                                        {addMemberForm.errors.resident_id && <p className="text-xs text-red-600">{addMemberForm.errors.resident_id}</p>}
                                        <div className="flex justify-end gap-2">
                                            <button type="button" onClick={() => setAddMemberPopupMode("choose")} className="rounded-lg border border-line px-3 py-1.5 text-xs font-medium text-ink-muted hover:bg-canvas">Back</button>
                                            <button type="submit" disabled={addMemberForm.processing || !selectedAddMemberResident} className="rounded-lg bg-brand px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60">{addMemberForm.processing ? "Adding..." : "Assign Resident"}</button>
                                        </div>
                                    </form>
                                )}
                            </div>
                        </div>
                    </ModalContainer>
                )}

                {householdViewId !== null &&
                    !showCreateResident &&
                    !creatingFamilyForHousehold &&
                    (viewingHousehold !== null ||
                        loadingHouseholdId === householdViewId ||
                        Boolean(householdDetailError[householdViewId])) && (
                    <ModalContainer
                        label={`Household ${viewingHousehold?.code ?? householdViewId}`}
                        onClose={closeProfileViewer}
                    >
                        <div className="my-auto w-full max-w-4xl overflow-hidden rounded-xl bg-white shadow-xl">
                            <ProfileModalHeader
                                title={`Household ${viewingHousehold?.code ?? householdViewId}`}
                                description={`Purok: ${viewingHousehold?.purok_name || "Unassigned"} · Created: ${viewingHousehold?.created_at || "N/A"}`}
                                crumbs={profileCrumbs()}
                                onBack={goBack}
                                onClose={closeProfileViewer}
                            />
                            <div
                                ref={profileBodyRef}
                                onScroll={(event) => {
                                    const current =
                                        profileStack[profileStack.length - 1];
                                    if (current) {
                                        recordProfileScroll(
                                            current.key,
                                            event.currentTarget.scrollTop,
                                        );
                                    }
                                }}
                                className="max-h-[75vh] space-y-5 overflow-y-auto px-5 py-5 text-sm"
                            >
                                {loadingHouseholdId === householdViewId ? (
                                    <div className="rounded-lg border border-line-soft bg-canvas px-4 py-10 text-center text-sm text-ink-muted">
                                        Loading household details…
                                    </div>
                                ) : householdViewId !== null &&
                                  householdDetailError[householdViewId] ? (
                                    <div className="space-y-3 rounded-lg border border-red-200 bg-red-50 px-4 py-6 text-center text-sm text-red-700">
                                        <p>
                                            {householdDetailError[householdViewId]}
                                        </p>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                void openViewHousehold(
                                                    householdViewId,
                                                    { push: false, force: true },
                                                )
                                            }
                                            className="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-medium"
                                        >
                                            Retry
                                        </button>
                                    </div>
                                ) : viewingHousehold ? (
                                <>
                                    {householdFamilyNotice && (
                                        <p className="rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-700">
                                            {householdFamilyNotice}
                                        </p>
                                    )}
                                <div className="grid grid-cols-2 gap-3 rounded-lg bg-canvas p-3 sm:grid-cols-4">
                                    <div>
                                        <p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Household</p>
                                        <p className="mt-1 text-sm font-medium text-ink-strong">{viewingHousehold.code}</p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Household Head</p>
                                        <p className="mt-1 text-sm font-medium text-ink-strong">{viewingHousehold.head?.name || "No Head Assigned"}</p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Purok / Families</p>
                                        <p className="mt-1 text-sm font-medium text-ink-strong">{viewingHousehold.purok_name || "—"} / {(viewingHousehold.families ?? []).filter((f) => !f.archived_at).length}</p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] font-semibold uppercase tracking-wide text-ink-muted">Total Members</p>
                                        <p className="mt-1 text-sm font-medium text-ink-strong">{viewingHousehold.members_count}</p>
                                    </div>
                                </div>

                                <div className="flex flex-wrap gap-1 border-b border-line-soft pb-2">
                                    {([
                                        ["families", "Families"],
                                        ["members", "Members"],
                                        ["rbim", "RBIM"],
                                        ["family_profile", "Family Profile"],
                                        ["pdra", "PDRA"],
                                        ["history", "History"],
                                    ] as const).map(([key, label]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            onClick={() => setHouseholdDetailTab(key)}
                                            className={`rounded-lg px-3 py-1.5 text-xs font-medium ${householdDetailTab === key ? "bg-brand text-white" : "text-ink-muted hover:bg-canvas"}`}
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>

                                {householdDetailTab === "families" && (
                                    <HouseholdFamiliesSection
                                        household={viewingHousehold}
                                        summaries={householdFamilyDetails}
                                        onViewFamily={(familyId) => openFamilyProfile(familyId)}
                                        onEditFamily={(familyId) => openFamilyProfile(familyId, { edit: true })}
                                        onCreateFamily={() => openCreateFamilyForHousehold(viewingHousehold)}
                                        onAssigned={() => refreshCurrentHousehold(viewingHousehold.id)}
                                    />
                                )}

                                {householdDetailTab === "members" && (
                                    <div>
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <h4 className="text-xs font-semibold uppercase tracking-wide text-ink">Members Roster</h4>
                                            <div className="flex flex-wrap gap-2">
                                                <input
                                                    value={householdMemberSearch}
                                                    onChange={(e) => setHouseholdMemberSearch(e.target.value)}
                                                    placeholder="Search name, ID, family..."
                                                    className="w-52 rounded-lg border border-line px-2 py-1.5 text-xs"
                                                />
                                                <select
                                                    value={householdFamilyFilter}
                                                    onChange={(e) => setHouseholdFamilyFilter(e.target.value)}
                                                    className="rounded-lg border border-line px-2 py-1.5 text-xs"
                                                >
                                                    <option value="all">All families</option>
                                                    <option value="unassigned">Unassigned</option>
                                                    {(viewingHousehold.families ?? []).map((f) => (
                                                        <option key={f.id} value={String(f.id)}>{f.family_code}</option>
                                                    ))}
                                                </select>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setAddMemberPopup({ household: viewingHousehold, familyId: householdFamilyFilter !== "all" && householdFamilyFilter !== "unassigned" ? Number(householdFamilyFilter) : null });
                                                        setAddMemberPopupMode("choose");
                                                        addMemberForm.reset();
                                                        setAddMemberResidentSearch("");
                                                        setSelectedAddMemberResident(null);
                                                        setAddMemberResidentMatches([]);
                                                    }}
                                                    className="border-brand text-brand hover:bg-brand/5 rounded-lg border px-3 py-1.5 text-xs font-medium"
                                                >
                                                    Add Member
                                                </button>
                                            </div>
                                        </div>
                                        <div className="mt-2 overflow-hidden rounded-lg border border-line-soft">
                                            <table className="w-full text-left text-xs">
                                                <thead className="border-b border-line-soft bg-canvas font-semibold text-ink-muted">
                                                    <tr>
                                                        <th className="px-3 py-2">Name</th>
                                                        <th className="px-3 py-2">Relationship</th>
                                                        <th className="px-3 py-2">Family</th>
                                                        <th className="px-3 py-2">Sex</th>
                                                        <th className="px-3 py-2">Birthdate</th>
                                                        <th className="px-3 py-2 text-right">Action</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-gray-100">
                                                    {filteredHouseholdMembers(viewingHousehold).map((m) => (
                                                        <tr key={m.id}>
                                                            <td className="px-3 py-2.5 font-medium text-ink-strong">
                                                                {m.name}
                                                                {m.is_head && <span className="ml-2 inline-flex items-center rounded bg-[#f4f7f4] px-1.5 py-0.5 text-[10px] font-semibold text-[#2d5a27]">Head</span>}
                                                            </td>
                                                            <td className="px-3 py-2.5 text-ink-muted">{m.relationship || "Member"}</td>
                                                            <td className="px-3 py-2.5 text-ink-muted">{m.family_code || "Unassigned"}{m.family_relationship ? ` — ${m.family_relationship}` : ""}</td>
                                                            <td className="px-3 py-2.5 text-ink-muted">{m.sex || "—"}</td>
                                                            <td className="px-3 py-2.5 text-ink-muted">{m.birthdate || "—"}</td>
                                                            <td className="px-3 py-2.5 text-right">
                                                                <div className="flex justify-end gap-2">
                                                                    <button type="button" onClick={() => { setViewingHousehold(null); openResidentDetails(m.id); }} className="font-medium text-brand hover:underline">View</button>
                                                                    <button type="button" onClick={() => { setViewingHousehold(null); openEditResident(m.id); }} className="font-medium text-ink-muted hover:underline">Edit</button>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    ))}
                                                    {filteredHouseholdMembers(viewingHousehold).length === 0 && (
                                                        <tr><td colSpan={6} className="px-3 py-6 text-center text-ink-faint">No members match the current search/filter.</td></tr>
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                )}

                                {householdDetailTab === "rbim" && (
                                    <RbimMemberSummary
                                        ownerType="household"
                                        ownerId={viewingHousehold.id}
                                        cacheIdentity={profilingCacheIdentity}
                                        families={(viewingHousehold.families ?? []).filter((f) => !f.archived_at).map((f) => ({ id: f.id, family_code: f.family_code, family_name: f.family_name }))}
                                        onOpenResident={(id: number) => { setViewingHousehold(null); openResidentDetails(id); }}
                                    />
                                )}

                                {householdDetailTab === "family_profile" && (
                                    <div className="rounded-lg border border-line-soft p-4">
                                        <ProfilingEditor
                                            ownerType="household"
                                            ownerId={viewingHousehold.id}
                                            available={profilingAvailable}
                                            cacheIdentity={profilingCacheIdentity}
                                            initialTab="family_profile"
                                            showTabs={false}
                                            onDirtyChange={setProfilingDirty}
                                            onNavigate={(targetType, targetId) => {
                                                if (targetType === "family") openFamilyProfile(targetId);
                                                if (targetType === "resident") openResidentDetails(targetId);
                                            }}
                                            onOpenResidentList={openProfilingResidentList}
                                            onSaved={() => {
                                                setProfilingRefreshToken((token) => token + 1);
                                                void openViewHousehold(viewingHousehold.id, { push: false, force: true });
                                            }}
                                        />
                                    </div>
                                )}

                                {householdDetailTab === "pdra" && (
                                    <div className="rounded-lg border border-line-soft p-4">
                                        <ProfilingEditor
                                            ownerType="household"
                                            ownerId={viewingHousehold.id}
                                            available={profilingAvailable}
                                            cacheIdentity={profilingCacheIdentity}
                                            initialTab="pdra"
                                            showTabs={false}
                                            onDirtyChange={setProfilingDirty}
                                            onNavigate={(targetType, targetId) => {
                                                if (targetType === "family") openFamilyProfile(targetId);
                                                if (targetType === "resident") openResidentDetails(targetId);
                                            }}
                                            onOpenResidentList={openProfilingResidentList}
                                            onSaved={() => {
                                                setProfilingRefreshToken((token) => token + 1);
                                                void openViewHousehold(viewingHousehold.id, { push: false, force: true });
                                            }}
                                        />
                                    </div>
                                )}

                                {householdDetailTab === "history" && (
                                    <div className="rounded-lg border border-line-soft p-4">
                                        <p className="text-xs font-semibold uppercase tracking-wide text-ink-muted">Membership History</p>
                                        {(viewingHousehold.household_history?.length ?? 0) > 0 ? (
                                            <div className="mt-2 space-y-2">
                                                {viewingHousehold.household_history?.map((entry) => (
                                                    <div key={entry.id} className="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft pb-2 text-xs last:border-0 last:pb-0">
                                                        <div className="min-w-0">
                                                            <p className="font-medium text-ink-strong">{entry.resident_name || `Resident #${entry.resident_id}`}{entry.relationship ? ` — ${entry.relationship}` : ""}</p>
                                                            <p className="text-ink-muted">{entry.started_at ? new Date(entry.started_at).toLocaleDateString() : "—"}{" — "}{entry.ended_at ? new Date(entry.ended_at).toLocaleDateString() : "Present"}</p>
                                                        </div>
                                                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${entry.ended_at ? "bg-gray-100 text-gray-600" : "bg-emerald-50 text-emerald-700"}`}>{entry.ended_at ? "Ended" : "Active"}</span>
                                                    </div>
                                                ))}
                                            </div>
                                        ) : (
                                            <p className="mt-2 text-xs text-ink-muted">No household membership history yet.</p>
                                        )}
                                    </div>
                                )}

                                <div className="flex justify-end pt-2">
                                    <button
                                        type="button"
                                        onClick={() => setViewingHousehold(null)}
                                        className="rounded-lg border border-line px-4 py-2 text-xs font-medium text-ink hover:bg-canvas"
                                    >
                                        Close
                                    </button>
                                </div>
                                </>
                                ) : null}
                            </div>
                        </div>
                    </ModalContainer>
                )}

                {householdEditId !== null &&
                    !showCreateResident &&
                    !creatingFamilyForHousehold &&
                    !transferringMember &&
                    (editingHousehold !== null ||
                        loadingHouseholdId === householdEditId ||
                        Boolean(householdDetailError[householdEditId])) && (
                    <ModalContainer
                        label={`Edit household ${editingHousehold?.code ?? householdEditId}`}
                        onClose={() =>
                            confirmDiscard(editHouseholdForm.isDirty, () => {
                                if (!editHouseholdForm.processing) {
                                    setEditingHousehold(null);
                                    editHouseholdForm.reset();
                                    closeProfileViewer();
                                }
                            })
                        }
                    >
                        <div className="my-auto w-full max-w-4xl overflow-hidden rounded-xl bg-white shadow-xl">
                            <ProfileModalHeader
                                title={`Edit Household — ${editingHousehold?.code ?? householdEditId}`}
                                description="Update household details, manage families and members, or transfer members."
                                crumbs={profileCrumbs()}
                                onBack={() =>
                                    confirmDiscard(
                                        editHouseholdForm.isDirty,
                                        goBack,
                                    )
                                }
                                onClose={() =>
                                    confirmDiscard(
                                        editHouseholdForm.isDirty,
                                        () => {
                                            if (!editHouseholdForm.processing) {
                                                setEditingHousehold(null);
                                                editHouseholdForm.reset();
                                                closeProfileViewer();
                                            }
                                        },
                                    )
                                }
                            />
                            <div
                                ref={profileBodyRef}
                                onScroll={(event) => {
                                    const current =
                                        profileStack[profileStack.length - 1];
                                    if (current) {
                                        recordProfileScroll(
                                            current.key,
                                            event.currentTarget.scrollTop,
                                        );
                                    }
                                }}
                                className="max-h-[75vh] space-y-5 overflow-y-auto px-5 py-5 text-sm"
                            >
                                {loadingHouseholdId === householdEditId ? (
                                    <div className="rounded-lg border border-line-soft bg-canvas px-4 py-10 text-center text-sm text-ink-muted">
                                        Loading household details…
                                    </div>
                                ) : householdEditId !== null &&
                                  householdDetailError[householdEditId] ? (
                                    <div className="space-y-3 rounded-lg border border-red-200 bg-red-50 px-4 py-6 text-center text-sm text-red-700">
                                        <p>
                                            {householdDetailError[householdEditId]}
                                        </p>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                void openEditHousehold(
                                                    householdEditId,
                                                    { push: false, force: true },
                                                )
                                            }
                                            className="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-medium"
                                        >
                                            Retry
                                        </button>
                                    </div>
                                ) : editingHousehold ? (
                                <>
                                    {householdFamilyNotice && (
                                        <p className="rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-700">
                                            {householdFamilyNotice}
                                        </p>
                                    )}
                                <HouseholdFamiliesSection
                                    household={editingHousehold}
                                    summaries={householdFamilyDetails}
                                    onViewFamily={(familyId) =>
                                        openFamilyProfile(familyId)
                                    }
                                    onEditFamily={(familyId) =>
                                        openFamilyProfile(familyId, {
                                            edit: true,
                                        })
                                    }
                                    onCreateFamily={() =>
                                        openCreateFamilyForHousehold(
                                            editingHousehold,
                                        )
                                    }
                                    onAssigned={() =>
                                        refreshCurrentHousehold(
                                            editingHousehold.id,
                                        )
                                    }
                                />
                                <form
                                    onSubmit={submitEditHousehold}
                                    className="space-y-4"
                                >
                                    <CreateField
                                        label="Purok"
                                        error={
                                            editHouseholdForm.errors.purok_id
                                        }
                                    >
                                        <select
                                            value={
                                                editHouseholdForm.data.purok_id
                                            }
                                            onChange={(e) =>
                                                editHouseholdForm.setData(
                                                    "purok_id",
                                                    e.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                            required
                                        >
                                            {safePuroks.map((p) => (
                                                <option key={p.id} value={p.id}>
                                                    {p.name}
                                                </option>
                                            ))}
                                        </select>
                                    </CreateField>

                                    <CreateField
                                        label="Designated Head"
                                        error={
                                            editHouseholdForm.errors
                                                .head_resident_id
                                        }
                                    >
                                        <select
                                            value={
                                                editHouseholdForm.data
                                                    .head_resident_id
                                            }
                                            onChange={(e) =>
                                                editHouseholdForm.setData(
                                                    "head_resident_id",
                                                    e.target.value,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-sm"
                                        >
                                            <option value="">
                                                No head assigned
                                            </option>
                                            {editingHousehold.members.map(
                                                (m) => (
                                                    <option
                                                        key={m.id}
                                                        value={m.id}
                                                    >
                                                        {m.name} (
                                                        {m.relationship ||
                                                            "Member"}
                                                        )
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                    </CreateField>

                                    <div className="flex justify-end">
                                        <button
                                            type="submit"
                                            disabled={
                                                editHouseholdForm.processing
                                            }
                                            className="rounded-lg bg-brand px-4 py-2 text-xs font-semibold text-white hover:bg-brand/90 disabled:opacity-60"
                                        >
                                            {editHouseholdForm.processing
                                                ? "Saving..."
                                                : "Update Details"}
                                        </button>
                                    </div>
                                </form>

                                <div className="border-t border-line-soft pt-4">
                                    <h4 className="text-xs font-semibold uppercase tracking-wide text-ink">
                                        Current Members (
                                        {editingHousehold.members.length})
                                    </h4>

                                    <div className="mt-2 divide-y divide-gray-100 rounded-lg border border-line-soft">
                                        {editingHousehold.members.map((m) => (
                                            <div
                                                key={m.id}
                                                className="flex items-center justify-between p-3 text-xs"
                                            >
                                                <div>
                                                    <span className="font-medium text-ink-strong">
                                                        {m.name}
                                                    </span>
                                                    {m.is_head && (
                                                        <span className="ml-2 rounded bg-[#f4f7f4] px-1.5 py-0.5 text-[10px] font-semibold text-[#2d5a27]">
                                                            Head
                                                        </span>
                                                    )}
                                                    <p className="text-ink-muted">
                                                        {m.relationship ||
                                                            "Member"}
                                                    </p>
                                                </div>
                                                <div className="flex gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setTransferringMember(
                                                                m,
                                                            );
                                                            transferMemberForm.setData(
                                                                {
                                                                    target_household_id:
                                                                        "",
                                                                    household_relationship:
                                                                        m.relationship ||
                                                                        "Member",
                                                                    is_head: false,
                                                                },
                                                            );
                                                        }}
                                                        className="rounded border border-line px-2 py-1 text-ink-muted hover:bg-canvas"
                                                    >
                                                        Transfer
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            handleRemoveMember(
                                                                editingHousehold.id,
                                                                m.id,
                                                            )
                                                        }
                                                        className="rounded border border-red-200 px-2 py-1 text-red-600 hover:bg-red-50"
                                                    >
                                                        Remove
                                                    </button>
                                                </div>
                                            </div>
                                        ))}
                                        {editingHousehold.members.length ===
                                            0 && (
                                            <p className="p-4 text-center text-xs text-ink-faint">
                                                No members in this household.
                                            </p>
                                        )}
                                    </div>
                                </div>

                                <RbimMemberSummary
                                    ownerType="household"
                                    ownerId={editingHousehold.id}
                                    cacheIdentity={`${profilingCacheIdentity}|edit`}
                                    families={(editingHousehold.families ?? [])
                                        .filter((f) => !f.archived_at)
                                        .map((f) => ({
                                            id: f.id,
                                            family_code: f.family_code,
                                            family_name: f.family_name,
                                        }))}
                                    onOpenResident={(id: number) => {
                                        setEditingHousehold(null);
                                        openResidentDetails(id);
                                    }}
                                />

                                <div className="rounded-lg border border-line-soft p-4">
                                    <ProfilingEditor
                                        ownerType="household"
                                        ownerId={editingHousehold.id}
                                        available={profilingAvailable}
                                        cacheIdentity={profilingCacheIdentity}
                                        onDirtyChange={setProfilingDirty}
                                        onNavigate={(targetType, targetId) => {
                                            if (targetType === "family")
                                                openFamilyProfile(targetId);
                                            if (targetType === "resident")
                                                openResidentDetails(targetId);
                                        }}
                                        onOpenResidentList={
                                            openProfilingResidentList
                                        }
                                        onSaved={() => {
                                            setProfilingRefreshToken(
                                                (token) => token + 1,
                                            );
                                            void openEditHousehold(
                                                editingHousehold.id,
                                                { push: false, force: true },
                                            );
                                        }}
                                    />
                                </div>

                                <div className="rounded-lg border border-line-soft bg-canvas p-4">
                                    <div className="flex items-center justify-between gap-2">
                                        <h4 className="text-xs font-semibold uppercase tracking-wide text-ink">
                                            Add Member to Household
                                        </h4>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                openCreateResidentForHousehold(
                                                    editingHousehold,
                                                )
                                            }
                                            className="border-brand text-brand hover:bg-brand/5 rounded-lg border px-3 py-1.5 text-xs font-medium"
                                        >
                                            Register New Household Member
                                        </button>
                                    </div>
                                    <div className="mt-3 space-y-3">
                                        <div className="relative">
                                            <input
                                                type="text"
                                                value={addMemberResidentSearch}
                                                onChange={(e) => {
                                                    setAddMemberResidentSearch(
                                                        e.target.value,
                                                    );
                                                    // Typing always invalidates a prior pick, so
                                                    // free text can never be submitted as an id.
                                                    setSelectedAddMemberResident(
                                                        null,
                                                    );
                                                    addMemberForm.setData(
                                                        "resident_id",
                                                        "",
                                                    );
                                                    addMemberForm.clearErrors(
                                                        "resident_id",
                                                    );
                                                }}
                                                placeholder="Search resident by full name..."
                                                className="w-full rounded-lg border border-line bg-white px-3 py-2 text-xs"
                                                autoComplete="off"
                                            />
                                            {addMemberOptions.length > 0 && (
                                                <div className="absolute z-10 mt-1 max-h-36 w-full overflow-y-auto rounded-lg border border-line-soft bg-white shadow-lg">
                                                    {addMemberOptions.map(
                                                        (res) => (
                                                            <button
                                                                key={res.id}
                                                                type="button"
                                                                onClick={() => {
                                                                    addMemberForm.setData(
                                                                        "resident_id",
                                                                        String(
                                                                            res.id,
                                                                        ),
                                                                    );
                                                                    setSelectedAddMemberResident(
                                                                        {
                                                                            id: res.id,
                                                                            full_name:
                                                                                res.full_name,
                                                                        },
                                                                    );
                                                                    setAddMemberResidentSearch(
                                                                        res.full_name,
                                                                    );
                                                                    setAddMemberResidentMatches(
                                                                        [],
                                                                    );
                                                                }}
                                                                className="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-canvas"
                                                            >
                                                                <span className="font-medium text-ink-strong">
                                                                    {
                                                                        res.full_name
                                                                    }
                                                                </span>
                                                                <span className="text-ink-faint">
                                                                    {res.purok}
                                                                </span>
                                                            </button>
                                                        ),
                                                    )}
                                                </div>
                                            )}
                                        </div>

                                        {addMemberForm.errors.resident_id && (
                                            <p className="text-[11px] text-red-600">
                                                {
                                                    addMemberForm.errors
                                                        .resident_id
                                                }
                                            </p>
                                        )}

                                        {selectedAddMemberResident && (
                                            <div className="flex items-center justify-between rounded-lg border border-[#d6e4d4] bg-white px-3 py-2 text-xs">
                                                <span className="text-ink">
                                                    Selected:{" "}
                                                    <span className="font-semibold text-ink-strong">
                                                        {
                                                            selectedAddMemberResident.full_name
                                                        }
                                                    </span>
                                                </span>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setSelectedAddMemberResident(
                                                            null,
                                                        );
                                                        setAddMemberResidentSearch(
                                                            "",
                                                        );
                                                        addMemberForm.setData(
                                                            "resident_id",
                                                            "",
                                                        );
                                                    }}
                                                    className="font-medium text-brand hover:underline"
                                                >
                                                    Change
                                                </button>
                                            </div>
                                        )}

                                        {selectedAddMemberResident && (
                                            <form
                                                onSubmit={submitAddMember}
                                                className="flex flex-wrap items-center gap-3"
                                            >
                                                <input
                                                    type="text"
                                                    value={
                                                        addMemberForm.data
                                                            .household_relationship
                                                    }
                                                    onChange={(e) =>
                                                        addMemberForm.setData(
                                                            "household_relationship",
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Relationship (e.g. Spouse, Child)"
                                                    className="w-48 rounded border border-line px-3 py-1.5 text-xs"
                                                    required
                                                />
                                                <label className="flex items-center gap-1.5 text-xs text-ink">
                                                    <input
                                                        type="checkbox"
                                                        checked={
                                                            addMemberForm.data
                                                                .is_head
                                                        }
                                                        onChange={(e) =>
                                                            addMemberForm.setData(
                                                                "is_head",
                                                                e.target
                                                                    .checked,
                                                            )
                                                        }
                                                    />
                                                    Designate as Head
                                                </label>
                                                <button
                                                    type="submit"
                                                    disabled={
                                                        addMemberForm.processing ||
                                                        !addMemberForm.data
                                                            .resident_id
                                                    }
                                                    className="rounded bg-brand px-3 py-1.5 text-xs font-medium text-white hover:bg-brand/90 disabled:opacity-50"
                                                >
                                                    {addMemberForm.processing
                                                        ? "Adding..."
                                                        : "Add Member"}
                                                </button>
                                            </form>
                                        )}
                                    </div>
                                </div>

                                <div className="flex justify-end pt-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setEditingHousehold(null)
                                        }
                                        className="rounded-lg border border-line px-4 py-2 text-xs font-medium text-ink hover:bg-canvas"
                                    >
                                        Close
                                    </button>
                                </div>
                                </>
                                ) : null}
                            </div>
                        </div>
                    </ModalContainer>
                )}

                {transferringMember && editingHousehold && (
                    <ModalContainer>
                        <div className="my-auto w-full max-w-md overflow-hidden rounded-xl bg-white shadow-xl">
                            <ModalHeader
                                title={`Transfer ${transferringMember.name}`}
                                description={`Transfer out of ${editingHousehold.code} to another household.`}
                                onClose={() => setTransferringMember(null)}
                            />
                            <form
                                onSubmit={submitTransferMember}
                                className="space-y-4 px-5 py-5 text-xs"
                            >
                                <div>
                                    <label className="font-semibold text-ink">
                                        Target Household
                                    </label>
                                    <div className="relative mt-1">
                                        <input
                                            type="text"
                                            value={transferHouseholdSearch}
                                            onChange={(e) =>
                                                setTransferHouseholdSearch(
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Search target household code or head..."
                                            className="w-full rounded-lg border border-line px-3 py-2 text-xs"
                                        />
                                        {transferHouseholdMatches.length >
                                            0 && (
                                            <div className="absolute z-10 mt-1 max-h-36 w-full overflow-y-auto rounded-lg border border-line-soft bg-white shadow-lg">
                                                {transferHouseholdMatches
                                                    .filter(
                                                        (h) =>
                                                            h.id !==
                                                            editingHousehold.id,
                                                    )
                                                    .map((h) => (
                                                        <button
                                                            key={h.id}
                                                            type="button"
                                                            onClick={() => {
                                                                transferMemberForm.setData(
                                                                    "target_household_id",
                                                                    String(
                                                                        h.id,
                                                                    ),
                                                                );
                                                                setTransferHouseholdSearch(
                                                                    `${h.code} (${h.head})`,
                                                                );
                                                                setTransferHouseholdMatches(
                                                                    [],
                                                                );
                                                            }}
                                                            className="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-canvas"
                                                        >
                                                            <span className="font-mono font-medium text-brand">
                                                                {h.code}
                                                            </span>
                                                            <span className="text-ink-muted">
                                                                {h.head}
                                                            </span>
                                                        </button>
                                                    ))}
                                            </div>
                                        )}
                                    </div>
                                    {transferMemberForm.errors
                                        .target_household_id && (
                                        <p className="mt-1 text-red-600">
                                            {
                                                transferMemberForm.errors
                                                    .target_household_id
                                            }
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="font-semibold text-ink">
                                        Relationship in New Household
                                    </label>
                                    <input
                                        type="text"
                                        value={
                                            transferMemberForm.data
                                                .household_relationship
                                        }
                                        onChange={(e) =>
                                            transferMemberForm.setData(
                                                "household_relationship",
                                                e.target.value,
                                            )
                                        }
                                        className="mt-1 w-full rounded-lg border border-line px-3 py-2 text-xs"
                                        required
                                    />
                                </div>

                                <div>
                                    <label className="flex items-center gap-2 text-ink">
                                        <input
                                            type="checkbox"
                                            checked={
                                                transferMemberForm.data.is_head
                                            }
                                            onChange={(e) =>
                                                transferMemberForm.setData(
                                                    "is_head",
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        Designate as head in target household
                                    </label>
                                </div>

                                <div className="flex justify-end gap-2 pt-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setTransferringMember(null)
                                        }
                                        className="rounded border border-line px-3 py-1.5 text-ink-muted hover:bg-canvas"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={
                                            transferMemberForm.processing ||
                                            !transferMemberForm.data
                                                .target_household_id
                                        }
                                        className="rounded bg-brand px-3 py-1.5 font-medium text-white hover:bg-brand/90 disabled:opacity-50"
                                    >
                                        {transferMemberForm.processing
                                            ? "Transferring..."
                                            : "Confirm Transfer"}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </ModalContainer>
                )}

                {profilingResidentList && (
                    <ProfilingResidentsModal
                        payload={profilingResidentList}
                        crumbs={profileCrumbs()}
                        onBack={goBack}
                        onClose={closeProfileViewer}
                        onOpenResident={(residentId) =>
                            openResidentDetails(residentId)
                        }
                    />
                )}
            </AdminLayout>
        </>
    );
}

function HouseholdsTable({
    paginator,
    onNavigate,
    onViewHousehold,
    onEditHousehold,
    onOpenFamily,
    loadingHouseholdId,
}: {
    paginator: Paginator<HouseholdRow>;
    onNavigate: (url: string) => void;
    onViewHousehold: (householdId: number) => void;
    onEditHousehold: (householdId: number) => void;
    onOpenFamily: (familyId: number) => void;
    loadingHouseholdId: number | null;
}) {
    return (
        <div className="overflow-hidden bg-white">
            <div className="overflow-x-auto">
                <table className="w-full min-w-[820px]">
                    <thead className="border-b border-line-soft bg-surface">
                        <tr>
                            <TableHead>Household Code</TableHead>
                            <TableHead>Family Head</TableHead>
                            <TableHead>Families</TableHead>
                            <TableHead>Purok</TableHead>
                            <TableHead>Members</TableHead>
                            <th className="px-5 py-3 text-right text-sm font-medium text-ink-muted">
                                Action
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {paginator.data.map((household) => (
                            <tr
                                key={household.id}
                                className="border-b border-line-soft"
                            >
                                <td className="px-5 py-4 font-mono text-xs font-semibold text-ink-muted">
                                    {household.code}
                                </td>
                                <td className="px-5 py-4 text-sm text-ink-strong">
                                    {household.head}
                                </td>
                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    <div className="flex flex-wrap gap-1">
                                        {(household.families ?? []).map(
                                            (family) => (
                                                <button
                                                    key={family.id}
                                                    type="button"
                                                    onClick={() =>
                                                        onOpenFamily(family.id)
                                                    }
                                                    className="rounded border border-line-soft px-2 py-0.5 font-mono text-[11px] text-brand hover:bg-canvas"
                                                >
                                                    {family.family_code}
                                                </button>
                                            ),
                                        )}
                                        {(household.families ?? []).length ===
                                            0 && <span>Unassigned</span>}
                                        {(household.families_count ?? 0) >
                                            (household.families ?? [])
                                                .length && (
                                            <span className="text-ink-faint">
                                                +
                                                {(household.families_count ??
                                                    0) -
                                                    (household.families ?? [])
                                                        .length}
                                            </span>
                                        )}
                                    </div>
                                </td>
                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {household.purok}
                                </td>
                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {household.members_count}
                                </td>
                                <td className="px-5 py-4">
                                    <div className="flex justify-end gap-3">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onViewHousehold(household.id)
                                            }
                                            disabled={
                                                loadingHouseholdId ===
                                                household.id
                                            }
                                            className="rounded-lg border border-line px-3 py-1.5 text-xs font-medium text-ink-muted hover:bg-canvas disabled:opacity-50"
                                        >
                                            {loadingHouseholdId === household.id
                                                ? "Loading..."
                                                : "View"}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onEditHousehold(household.id)
                                            }
                                            disabled={
                                                loadingHouseholdId ===
                                                household.id
                                            }
                                            className="rounded-lg border border-line px-3 py-1.5 text-xs font-medium text-ink hover:bg-canvas disabled:opacity-50"
                                        >
                                            Edit
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {paginator.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={6}
                                    className="px-5 py-12 text-center text-sm text-ink-muted"
                                >
                                    No households match this filter.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <Pagination
                paginator={paginator}
                onNavigate={onNavigate}
                label="households"
            />
        </div>
    );
}

function AddedByAdminResidentsTable({
    residents,
    paginator,
    onNavigate,
    onToggleStatus,
    onToggleAccount,
    onRevokeQr,
    onReissueQr,
    onView,
}: {
    residents: Resident[];
    paginator: ResidentPaginator;
    onNavigate: (url: string) => void;
    onToggleStatus: (resident: Resident) => void;
    onToggleAccount: (resident: Resident) => void;
    onRevokeQr: (resident: Resident) => void;
    onReissueQr: (resident: Resident) => void;
    onView: (resident: Resident) => void;
}) {
    return (
        <div className="overflow-hidden bg-white">
            <div className="overflow-x-auto">
                <table className="w-full min-w-[1120px]">
                    <thead className="border-b border-line-soft bg-surface">
                        <tr>
                            <TableHead>Resident ID</TableHead>
                            <TableHead>Resident</TableHead>
                            <TableHead>Purok</TableHead>
                            <TableHead>Sector</TableHead>
                            <TableHead>Resident Status</TableHead>
                            <TableHead>Login Account</TableHead>
                            <TableHead>QR Code</TableHead>
                            <th className="px-5 py-3 text-right text-sm font-medium text-ink-muted">
                                Action
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {residents.map((resident, index) => (
                            <tr
                                key={resident.id}
                                className={
                                    index !== residents.length - 1
                                        ? "border-b border-line-soft"
                                        : ""
                                }
                            >
                                <td className="px-5 py-4 font-mono text-xs font-semibold text-ink-muted">
                                    <button
                                        type="button"
                                        onClick={() => onView(resident)}
                                        className="text-left hover:underline focus-visible:rounded focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none"
                                        aria-label={`View details for Resident ID ${resident.residentId}`}
                                    >
                                        {resident.residentId}
                                    </button>
                                </td>
                                <td className="px-5 py-4">
                                    <button
                                        type="button"
                                        onClick={() => onView(resident)}
                                        className="text-left text-sm font-medium text-ink-strong hover:text-brand hover:underline"
                                    >
                                        {resident.fullName}
                                    </button>
                                    <p className="mt-0.5 text-xs text-ink-faint">
                                        {resident.sex}
                                    </p>
                                </td>
                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {resident.purok}
                                </td>
                                <td className="px-5 py-4">
                                    <SectorBadges sectors={resident.sectors} />
                                </td>
                                <td className="px-5 py-4">
                                    <StatusBadge
                                        active={resident.status === "active"}
                                        activeLabel="Active"
                                        inactiveLabel="Inactive"
                                    />
                                </td>
                                <td className="px-5 py-4">
                                    <StatusBadge
                                        active={resident.accountActive}
                                        activeLabel="Enabled"
                                        inactiveLabel="Disabled"
                                    />
                                </td>
                                <td className="px-5 py-4">
                                    <StatusBadge
                                        active={resident.qrStatus === "active"}
                                        activeLabel="Active"
                                        inactiveLabel={
                                            resident.qrStatus === "revoked"
                                                ? "Revoked"
                                                : "Not issued"
                                        }
                                    />
                                </td>
                                <td className="px-5 py-4">
                                    <RowActionsMenu>
                                        {(close) => (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        close();
                                                        onToggleStatus(resident);
                                                    }}
                                                    className="block w-full px-3 py-2 text-left text-xs font-medium text-ink hover:bg-canvas"
                                                >
                                                    {resident.status === "active"
                                                        ? "Deactivate"
                                                        : "Activate"}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        close();
                                                        onToggleAccount(resident);
                                                    }}
                                                    className="block w-full px-3 py-2 text-left text-xs font-medium text-ink hover:bg-canvas"
                                                >
                                                    {resident.accountActive
                                                        ? "Disable Login"
                                                        : "Enable Login"}
                                                </button>
                                                {resident.qrStatus === "active" && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            close();
                                                            onRevokeQr(resident);
                                                        }}
                                                        className="block w-full px-3 py-2 text-left text-xs font-medium text-red-600 hover:bg-canvas"
                                                    >
                                                        Revoke QR
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        close();
                                                        onReissueQr(resident);
                                                    }}
                                                    className="block w-full px-3 py-2 text-left text-xs font-medium text-brand hover:bg-canvas"
                                                >
                                                    {resident.qrStatus === "none"
                                                        ? "Issue QR"
                                                        : "Reissue QR"}
                                                </button>
                                            </>
                                        )}
                                    </RowActionsMenu>
                                </td>
                            </tr>
                        ))}

                        {residents.length === 0 && (
                            <tr>
                                <td
                                    colSpan={8}
                                    className="px-5 py-12 text-center"
                                >
                                    <p className="text-sm font-medium text-ink-muted">
                                        No Residents added by Admin yet
                                    </p>
                                    <p className="mt-1 text-xs text-ink-faint">
                                        Approved resident accounts will appear
                                        here.
                                    </p>
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <Pagination paginator={paginator} onNavigate={onNavigate} />
        </div>
    );
}

function StatusBadge({
    active,
    activeLabel,
    inactiveLabel,
}: {
    active: boolean;
    activeLabel: string;
    inactiveLabel: string;
}) {
    return (
        <span
            className={`inline-flex rounded-full px-3 py-1 text-xs font-medium ${
                active
                    ? "bg-success-soft text-success"
                    : "bg-secondary text-ink-muted"
            }`}
        >
            {active ? activeLabel : inactiveLabel}
        </span>
    );
}

function Pagination<T>({
    paginator,
    onNavigate,
    label = "residents",
}: {
    paginator: Paginator<T>;
    onNavigate: (url: string) => void;
    label?: string;
}) {
    if (!paginator.total) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line-soft px-5 py-3 text-xs text-ink-muted">
            <p>
                Showing{" "}
                <span className="font-medium text-ink tnum">
                    {paginator.from ?? 0}&ndash;{paginator.to ?? 0}
                </span>{" "}
                of{" "}
                <span className="font-medium text-ink tnum">
                    {paginator.total}
                </span>
                {label ? ` ${label}` : ""}
            </p>

            <div className="flex items-center gap-1.5">
                <button
                    type="button"
                    disabled={!paginator.prev_page_url}
                    onClick={() =>
                        paginator.prev_page_url &&
                        onNavigate(paginator.prev_page_url)
                    }
                    aria-label="Previous page"
                    className="grid size-8 place-items-center rounded-md border border-line-soft bg-surface text-ink-muted transition-colors hover:text-brand disabled:pointer-events-none disabled:opacity-40"
                >
                    <ChevronLeft className="size-4" />
                </button>

                <span className="px-1 text-ink tnum">
                    {paginator.current_page} / {paginator.last_page}
                </span>

                <button
                    type="button"
                    disabled={!paginator.next_page_url}
                    onClick={() =>
                        paginator.next_page_url &&
                        onNavigate(paginator.next_page_url)
                    }
                    aria-label="Next page"
                    className="grid size-8 place-items-center rounded-md border border-line-soft bg-surface text-ink-muted transition-colors hover:text-brand disabled:pointer-events-none disabled:opacity-40"
                >
                    <ChevronRight className="size-4" />
                </button>
            </div>
        </div>
    );
}

function PendingRegistrationsTable({
    applications,
    paginator,
    onNavigate,
    searchActive,
    onView,
    onReject,
    onApprove,
    processingApproveId,
    onRetryNotification,
}: {
    applications: PendingRegistration[];
    paginator: RegistrationPaginator;
    onNavigate: (url: string) => void;
    searchActive: boolean;
    onView: (application: PendingRegistration) => void;
    onReject: (application: PendingRegistration) => void;
    onApprove: (application: PendingRegistration) => void;
    processingApproveId: number | null;
    onRetryNotification: (notificationId: number) => void;
}) {
    return (
        <div className="overflow-hidden bg-white">
            <div className="overflow-x-auto">
                <table className="w-full min-w-[950px]">
                    <thead className="border-b border-line-soft bg-surface">
                        <tr>
                            <TableHead>Applicant</TableHead>
                            <TableHead>Purok</TableHead>
                            <TableHead>Sector</TableHead>
                            <TableHead>Submitted</TableHead>
                            <th className="px-5 py-3 text-right text-sm font-medium text-ink-muted">
                                Action
                            </th>
                        </tr>
                    </thead>

                    <tbody>
                        {applications.map((application, index) => (
                            <tr
                                key={application.id}
                                className={
                                    index !== applications.length - 1
                                        ? "border-b border-line-soft"
                                        : ""
                                }
                            >
                                <td className="px-5 py-4">
                                    <p className="text-sm font-medium text-ink-strong">
                                        {getApplicantName(application)}
                                    </p>
                                    <p className="mt-0.5 text-xs text-ink-faint">
                                        {application.mobile}
                                    </p>
                                    {application.decision_notification && (
                                        <p className="mt-1 text-xs text-ink-muted">
                                            Decision email:{" "}
                                            {
                                                application
                                                    .decision_notification
                                                    .status
                                            }
                                        </p>
                                    )}
                                </td>

                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {application.purok || "—"}
                                </td>

                                <td className="px-5 py-4">
                                    <SectorBadges
                                        sectors={application.sectors}
                                    />
                                </td>

                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {application.submitted_at || "—"}
                                </td>

                                <td className="px-5 py-4">
                                    <div className="flex justify-end gap-2">
                                        <button
                                            type="button"
                                            onClick={() => onView(application)}
                                            className="rounded-lg border border-line px-3 py-2 text-xs font-medium text-ink-muted hover:bg-canvas"
                                        >
                                            View
                                        </button>

                                        {application.decision_notification
                                            ?.status === "failed" && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onRetryNotification(
                                                        application
                                                            .decision_notification!
                                                            .id,
                                                    )
                                                }
                                                className="rounded-lg border border-amber-300 px-3 py-2 text-xs font-medium text-amber-800 hover:bg-amber-50"
                                            >
                                                Retry email
                                            </button>
                                        )}

                                        <button
                                            type="button"
                                            onClick={() =>
                                                onReject(application)
                                            }
                                            className="rounded-lg border border-red-200 px-3 py-2 text-xs font-medium text-red-600 hover:bg-red-50"
                                        >
                                            Reject
                                        </button>

                                        <button
                                            type="button"
                                            onClick={() =>
                                                onApprove(application)
                                            }
                                            disabled={
                                                processingApproveId !== null
                                            }
                                            className="rounded-lg bg-brand px-3 py-2 text-xs font-medium text-white transition hover:bg-brand/90 disabled:cursor-not-allowed disabled:opacity-50"
                                        >
                                            {processingApproveId ===
                                            application.id
                                                ? "Approving..."
                                                : "Approve"}
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        ))}

                        {applications.length === 0 && (
                            <tr>
                                <td
                                    colSpan={5}
                                    className="px-5 py-12 text-center"
                                >
                                    <p className="text-sm font-medium text-ink-muted">
                                        {searchActive
                                            ? "No matching registrations"
                                            : "No pending registrations"}
                                    </p>
                                    <p className="mt-1 text-xs text-ink-faint">
                                        {searchActive
                                            ? "Try a different name, ID, or contact number."
                                            : "New resident registrations will appear here."}
                                    </p>
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <Pagination
                paginator={paginator}
                onNavigate={onNavigate}
                label="registrations"
            />
        </div>
    );
}

function RowActionsMenu({
    children,
}: {
    children: (close: () => void) => ReactNode;
}) {
    const [open, setOpen] = useState(false);
    const rootRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        const handlePointerDown = (event: PointerEvent) => {
            if (
                rootRef.current &&
                !rootRef.current.contains(event.target as Node)
            ) {
                setOpen(false);
            }
        };
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === "Escape") {
                setOpen(false);
            }
        };

        document.addEventListener("pointerdown", handlePointerDown);
        document.addEventListener("keydown", handleKeyDown);

        return () => {
            document.removeEventListener("pointerdown", handlePointerDown);
            document.removeEventListener("keydown", handleKeyDown);
        };
    }, [open]);

    return (
        <div ref={rootRef} className="relative flex justify-end">
            <button
                type="button"
                aria-label="Open resident actions"
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
                className="rounded-lg border border-line p-1.5 text-ink-muted hover:bg-canvas"
            >
                <MoreHorizontal className="h-4 w-4" />
            </button>
            {open && (
                <div className="border-line absolute right-0 top-full z-20 mt-1 w-40 rounded-lg border bg-white py-1 shadow-lg">
                    {children(() => setOpen(false))}
                </div>
            )}
        </div>
    );
}

function AllResidentsTable({
    paginator,
    onNavigate,
    onViewResident,
    onEditResident,
    onToggleAccount,
    onOpenHousehold,
    onOpenFamily,
    loadingEditResidentId,
}: {
    paginator: AllResidentsPaginator;
    onNavigate: (url: string) => void;
    onViewResident: (id: number) => void;
    onEditResident: (id: number) => void;
    onToggleAccount: (resident: {
        id: number;
        fullName: string;
        accountActive: boolean | null;
    }) => void;
    onOpenHousehold?: (id: number) => void;
    onOpenFamily?: (id: number) => void;
    loadingEditResidentId?: number | null;
}) {
    const rows = Array.isArray(paginator.data) ? paginator.data : [];

    return (
        <div className="overflow-hidden bg-white">
            <div className="overflow-x-auto">
                <table className="w-full min-w-[1320px]">
                    <thead className="border-b border-line-soft bg-surface">
                        <tr>
                            <TableHead>Resident ID</TableHead>
                            <TableHead>Resident</TableHead>
                            <TableHead>Purok</TableHead>
                            <TableHead>Household ID</TableHead>
                            <TableHead>Family ID</TableHead>
                            <TableHead>Sector</TableHead>
                            <TableHead>Account</TableHead>
                            <TableHead>Resident Status</TableHead>
                            <th className="px-5 py-3 text-right text-sm font-medium text-ink-muted">
                                Action
                            </th>
                        </tr>
                    </thead>

                    <tbody>
                        {rows.map((row, index) => (
                            <tr
                                key={`${row.type}-${row.id}`}
                                className={
                                    index !== rows.length - 1
                                        ? "border-b border-line-soft transition-colors hover:bg-canvas/60"
                                        : "transition-colors hover:bg-canvas/60"
                                }
                            >
                                <td className="px-5 py-4 font-mono text-xs font-semibold text-ink-muted">
                                    {row.reference}
                                </td>

                                <td className="px-5 py-4">
                                    <p className="text-sm font-semibold text-ink-strong">
                                        {row.fullName}
                                    </p>
                                    <p className="mt-0.5 text-xs text-ink-faint">
                                        {row.sex || "—"}
                                    </p>
                                </td>

                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {row.purok || "Unassigned"}
                                </td>

                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {row.householdId !== null &&
                                    row.householdId !== undefined &&
                                    onOpenHousehold ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onOpenHousehold(
                                                    row.householdId!,
                                                )
                                            }
                                            className="font-mono text-xs text-brand hover:underline"
                                        >
                                            {row.householdCode ?? "Unassigned"}
                                        </button>
                                    ) : (
                                        (row.householdCode ?? "Unassigned")
                                    )}
                                </td>

                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {row.familyId !== null &&
                                    row.familyId !== undefined &&
                                    onOpenFamily ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onOpenFamily(row.familyId!)
                                            }
                                            className="font-mono text-xs text-brand hover:underline"
                                        >
                                            {row.familyCode ?? "Unassigned"}
                                        </button>
                                    ) : (
                                        (row.familyCode ?? "Unassigned")
                                    )}
                                </td>

                                <td className="px-5 py-4">
                                    <SectorBadges sectors={row.sectors} />
                                </td>

                                <td className="px-5 py-4">
                                    <StatusBadge
                                        active={Boolean(row.accountActive)}
                                        activeLabel="Linked"
                                        inactiveLabel="Disabled"
                                    />
                                </td>

                                <td className="px-5 py-4">
                                    <StatusPill status={row.status} />
                                </td>

                                <td className="px-5 py-4">
                                    <RowActionsMenu>
                                        {(close) => (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        close();
                                                        onViewResident(row.id);
                                                    }}
                                                    className="block w-full px-3 py-2 text-left text-xs font-medium text-ink-muted hover:bg-canvas"
                                                >
                                                    View
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        close();
                                                        onEditResident(row.id);
                                                    }}
                                                    disabled={
                                                        loadingEditResidentId ===
                                                        row.id
                                                    }
                                                    className="block w-full px-3 py-2 text-left text-xs font-medium text-ink hover:bg-canvas disabled:opacity-50"
                                                >
                                                    {loadingEditResidentId ===
                                                    row.id
                                                        ? "Loading..."
                                                        : "Edit"}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        close();
                                                        onToggleAccount(row);
                                                    }}
                                                    className="block w-full px-3 py-2 text-left text-xs font-medium text-brand hover:bg-canvas"
                                                >
                                                    {row.accountActive
                                                        ? "Disable"
                                                        : "Enable"}
                                                </button>
                                            </>
                                        )}
                                    </RowActionsMenu>
                                </td>
                            </tr>
                        ))}

                        {rows.length === 0 && (
                            <tr>
                                <td
                                    colSpan={9}
                                    className="px-5 py-12 text-center"
                                >
                                    <p className="text-sm font-medium text-ink-muted">
                                        No residents found
                                    </p>
                                    <p className="mt-1 text-xs text-ink-faint">
                                        Verified Residents with linked online
                                        accounts will appear here.
                                    </p>
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <Pagination
                paginator={paginator}
                onNavigate={onNavigate}
                label="records"
            />
        </div>
    );
}

function RejectedRegistrationsTable({
    applications,
    paginator,
    onNavigate,
    searchActive,
    onView,
    onRetryNotification,
}: {
    applications: PendingRegistration[];
    paginator: RegistrationPaginator;
    onNavigate: (url: string) => void;
    searchActive: boolean;
    onView: (application: PendingRegistration) => void;
    onRetryNotification: (notificationId: number) => void;
}) {
    return (
        <div className="overflow-hidden bg-white">
            <div className="overflow-x-auto">
                <table className="w-full min-w-[950px]">
                    <thead className="border-b border-line-soft bg-surface">
                        <tr>
                            <TableHead>Applicant</TableHead>
                            <TableHead>Purok</TableHead>
                            <TableHead>Sector</TableHead>
                            <TableHead>Reviewed</TableHead>
                            <th className="px-5 py-3 text-right text-sm font-medium text-ink-muted">
                                Action
                            </th>
                        </tr>
                    </thead>

                    <tbody>
                        {applications.map((application, index) => (
                            <tr
                                key={application.id}
                                className={
                                    index !== applications.length - 1
                                        ? "border-b border-line-soft"
                                        : ""
                                }
                            >
                                <td className="px-5 py-4">
                                    <p className="text-sm font-medium text-ink-strong">
                                        {getApplicantName(application)}
                                    </p>
                                    <p className="mt-0.5 text-xs text-ink-faint">
                                        {application.mobile}
                                    </p>
                                    {application.decision_notification && (
                                        <p className="mt-1 text-xs text-ink-muted">
                                            Decision email:{" "}
                                            {
                                                application
                                                    .decision_notification
                                                    .status
                                            }
                                        </p>
                                    )}
                                </td>

                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {application.purok || "—"}
                                </td>

                                <td className="px-5 py-4">
                                    <SectorBadges
                                        sectors={application.sectors}
                                    />
                                </td>

                                <td className="px-5 py-4 text-sm text-ink-muted">
                                    {application.reviewed_at ||
                                        application.submitted_at ||
                                        "—"}
                                </td>

                                <td className="px-5 py-4">
                                    <div className="flex justify-end">
                                        {application.decision_notification
                                            ?.status === "failed" && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onRetryNotification(
                                                        application
                                                            .decision_notification!
                                                            .id,
                                                    )
                                                }
                                                className="mr-2 rounded-lg border border-amber-300 px-3 py-2 text-xs font-medium text-amber-800 hover:bg-amber-50"
                                            >
                                                Retry email
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => onView(application)}
                                            className="rounded-lg border border-line px-3 py-2 text-xs font-medium text-ink-muted hover:bg-canvas"
                                        >
                                            View
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        ))}

                        {applications.length === 0 && (
                            <tr>
                                <td
                                    colSpan={5}
                                    className="px-5 py-12 text-center"
                                >
                                    <p className="text-sm font-medium text-ink-muted">
                                        {searchActive
                                            ? "No matching rejected registrations"
                                            : "No rejected registrations"}
                                    </p>
                                    <p className="mt-1 text-xs text-ink-faint">
                                        {searchActive
                                            ? "Try a different name, ID, or contact number."
                                            : "Rejected registrations will appear here."}
                                    </p>
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <Pagination
                paginator={paginator}
                onNavigate={onNavigate}
                label="registrations"
            />
        </div>
    );
}

function StatusPill({ status }: { status: string }) {
    const normalized = (status || "").toLowerCase();

    const styles: Record<string, string> = {
        active: "bg-success-soft text-success",
        approved: "bg-success-soft text-success",
        pending: "bg-warning-soft text-warning",
        needs_correction: "bg-danger-soft text-destructive",
        rejected: "bg-danger-soft text-destructive",
        inactive: "bg-secondary text-ink-muted",
    };

    return (
        <span
            className={`inline-flex rounded-full px-3 py-1 text-xs font-medium capitalize ${
                styles[normalized] ?? "bg-secondary text-ink-muted"
            }`}
        >
            {normalized.replace(/_/g, " ") || "—"}
        </span>
    );
}

function fullNameOf(person: {
    first_name: string;
    middle_name: string | null;
    last_name: string;
    suffix: string | null;
}) {
    return [
        person.first_name,
        person.middle_name,
        person.last_name,
        person.suffix,
    ]
        .filter(Boolean)
        .join(" ");
}

function ResidentDetailsBody({
    resident,
    onRetryNotification,
    onOpenFamilyProfile,
    onOpenHousehold,
}: {
    resident: ResidentDetails;
    onRetryNotification: (notificationId: number) => void;
    onOpenFamilyProfile: (familyId: number) => void;
    onOpenHousehold?: (householdId: number) => void;
}) {
    return (
        <div className="space-y-5">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Info label="Resident ID" value={resident.resident_number} />
                <div>
                    <Info label="Full Name" value={fullNameOf(resident)} />
                    {resident.has_verified_derogatory_record && (
                        <p className="mt-1 text-xs font-medium text-red-600">
                            Has Verified Derogatory Record
                        </p>
                    )}
                    {resident.has_lupon_case_for_review && (
                        <p className="mt-1 text-xs font-medium text-amber-600">
                            Has Lupon Case — For Review
                        </p>
                    )}
                </div>
                <Info label="Birthdate" value={resident.birthdate || "—"} />
                <Info label="Sex" value={resident.sex || "—"} />
                <Info
                    label="Civil Status"
                    value={resident.civil_status || "—"}
                />
                <Info label="Mobile" value={resident.mobile || "—"} />
                <Info label="Email" value={resident.email || "—"} />
                <Info
                    label="Email Verification"
                    value={resident.email_verified ? "Verified" : "Unverified"}
                />
                <Info label="Address" value={resident.address_line || "—"} />
                <Info label="Barangay" value={resident.barangay || "—"} />
                <Info label="Purok" value={resident.purok || "—"} />
                <Info label="Resident Status" value={resident.status || "—"} />
                <Info
                    label="Source"
                    value={
                        resident.source === "admin"
                            ? "Admin-created"
                            : "Registration"
                    }
                />
                <Info label="Approved At" value={resident.approved_at || "—"} />
                <Info
                    label="Portal Account"
                    value={
                        !resident.account_exists
                            ? "No account yet"
                            : resident.account_active
                              ? "Active"
                              : "Inactive"
                    }
                />
            </div>

            {resident.decision_notification && (
                <div className="flex items-center justify-between rounded-lg border border-line-soft px-3 py-2">
                    <p className="text-xs text-ink-muted">
                        Registration email:{" "}
                        {resident.decision_notification.status} ·{" "}
                        {resident.decision_notification.attempts} attempt(s)
                    </p>
                    {resident.decision_notification.status === "failed" && (
                        <button
                            type="button"
                            onClick={() =>
                                onRetryNotification(
                                    resident.decision_notification!.id,
                                )
                            }
                            className="rounded-lg border border-amber-300 px-3 py-1.5 text-xs font-medium text-amber-800 hover:bg-amber-50"
                        >
                            Retry email
                        </button>
                    )}
                </div>
            )}

            <ResidentQrPanel residentId={resident.id} />

            <div className="rounded-lg border border-line-soft p-4">
                <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                    Family / Household
                </p>
                {resident.household ? (
                    <>
                        <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <Info
                                label="Household ID"
                                value={resident.household.code}
                            />
                            <Info
                                label="Household head"
                                value={
                                    resident.household.head || "Not assigned"
                                }
                            />
                            <Info
                                label="Relationship"
                                value={
                                    resident.household.relationship ||
                                    "Not recorded"
                                }
                            />
                        </div>
                        {onOpenHousehold && (
                            <div className="mt-3 flex justify-end">
                                <button
                                    type="button"
                                    onClick={() =>
                                        onOpenHousehold(resident.household!.id)
                                    }
                                    className="border-line text-brand hover:bg-canvas rounded-lg border px-3 py-1.5 text-xs font-medium"
                                >
                                    View Household Profile
                                </button>
                            </div>
                        )}
                        <div className="mt-4 border-t border-line-soft pt-3">
                            <p className="text-xs font-medium text-ink-muted">
                                Members
                            </p>
                            <div className="mt-2 space-y-1 text-xs text-ink-muted">
                                {resident.household.members.map((member) => (
                                    <p key={member.id}>
                                        {member.full_name}
                                        {member.relationship
                                            ? ` · ${member.relationship}`
                                            : ""}
                                    </p>
                                ))}
                            </div>
                        </div>
                    </>
                ) : (
                    <p className="mt-2 text-sm text-ink-muted">
                        No household assignment.
                    </p>
                )}
            </div>

            <div>
                <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                    Sectors
                </p>
                <div className="mt-2">
                    <SectorBadges sectors={resident.sectors} />
                </div>
            </div>

            {resident.designations && resident.designations.length > 0 && (
                <div>
                    <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                        Designations
                    </p>
                    <div className="mt-2 flex flex-wrap gap-1.5">
                        {resident.designations.map((designation, idx) => (
                            <span
                                key={idx}
                                className="inline-flex items-center rounded-full bg-[#f4f7f4] px-2.5 py-0.5 text-xs font-medium text-[#2d5a27]"
                            >
                                {designation}
                            </span>
                        ))}
                    </div>
                </div>
            )}

            {resident.staff_assignments &&
                resident.staff_assignments.length > 0 && (
                    <div className="rounded-lg border border-line-soft p-4">
                        <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                            Active Staff Assignments
                        </p>
                        <div className="mt-3 space-y-2">
                            {resident.staff_assignments.map(
                                (assignment, idx) => (
                                    <div
                                        key={idx}
                                        className="flex flex-col text-xs sm:flex-row sm:items-center sm:justify-between"
                                    >
                                        <span className="font-medium text-ink-strong">
                                            {assignment.position ||
                                                "Staff Member"}
                                            {assignment.department
                                                ? ` · ${assignment.department}`
                                                : ""}
                                        </span>
                                        <span className="text-ink-muted">
                                            {assignment.barangay || "Barangay"}
                                        </span>
                                    </div>
                                ),
                            )}
                        </div>
                    </div>
                )}
        </div>
    );
}

function ResidentQrPanel({ residentId }: { residentId: number }) {
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const [credential, setCredential] = useState<{
        resident_number: string;
        full_name: string;
        verification_url: string;
    } | null>(null);

    const reveal = async () => {
        setLoading(true);
        setError("");

        try {
            const response = await fetch(
                `/admin/residents/${residentId}/qr/credential`,
                {
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                    },
                },
            );

            const payload = await response.json();

            if (!response.ok) {
                throw new Error(
                    payload?.errors?.qr?.[0] ||
                        "Unable to load the QR credential.",
                );
            }

            setCredential(payload);
        } catch (requestError) {
            setError(
                requestError instanceof Error
                    ? requestError.message
                    : "Unable to load the QR credential.",
            );
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="rounded-lg border border-line-soft bg-canvas/60 p-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                        QR Credential Delivery
                    </p>
                    <p className="mt-1 text-xs leading-5 text-ink-muted">
                        Reveal only when handing the credential to the Resident
                        in person or through an approved secure channel. This
                        action is audited.
                    </p>
                </div>
                <button
                    type="button"
                    onClick={reveal}
                    disabled={loading}
                    className="rounded-lg border border-brand px-3 py-2 text-xs font-semibold text-brand transition-colors hover:bg-brand-soft disabled:opacity-60"
                >
                    {loading
                        ? "Loading..."
                        : credential
                          ? "Refresh QR"
                          : "Reveal QR"}
                </button>
            </div>

            {error && (
                <p className="mt-3 text-xs font-medium text-red-600">{error}</p>
            )}

            {credential && (
                <div className="mt-4 flex flex-col items-center gap-3 rounded-lg bg-white p-4 sm:flex-row">
                    <QRCodeSVG value={credential.verification_url} size={148} />
                    <div className="min-w-0 text-center sm:text-left">
                        <p className="text-sm font-semibold text-ink-strong">
                            {credential.full_name}
                        </p>
                        <p className="mt-1 font-mono text-xs text-ink-muted">
                            {credential.resident_number}
                        </p>
                        <p className="mt-2 text-[10px] leading-4 break-all text-ink-faint">
                            {credential.verification_url}
                        </p>
                    </div>
                </div>
            )}
        </div>
    );
}

function CreateField({
    label,
    error,
    children,
}: {
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div>
            <label className="block text-xs font-semibold text-ink">
                {label}
            </label>
            {children}
            {error && <p className="mt-1 text-xs text-red-600">{error}</p>}
        </div>
    );
}

function RegistrationDetailsBody({
    registration,
}: {
    registration: RegistrationDetails;
}) {
    return (
        <div className="space-y-5">
            <div className="flex items-center gap-2">
                <StatusPill status={registration.status} />
                <span className="font-mono text-xs text-ink-muted">
                    {registration.reference}
                </span>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Info label="Full Name" value={fullNameOf(registration)} />
                <Info label="Birthdate" value={registration.birthdate || "—"} />
                <Info label="Sex" value={registration.sex || "—"} />
                <Info
                    label="Civil Status"
                    value={registration.civil_status || "—"}
                />
                <Info label="Mobile" value={registration.mobile || "—"} />
                <Info label="Email" value={registration.email || "—"} />
                <Info
                    label="Address"
                    value={registration.address_line || "—"}
                />
                <Info label="Barangay" value={registration.barangay || "—"} />
                <Info label="Purok" value={registration.purok || "—"} />
                <Info
                    label="Submitted At"
                    value={registration.submitted_at || "—"}
                />
                <Info
                    label="Reviewed At"
                    value={registration.reviewed_at || "—"}
                />
                <Info
                    label="Last Resubmitted"
                    value={registration.last_resubmitted_at || "—"}
                />
            </div>

            {registration.review_notes && (
                <div className="rounded-lg border border-line-soft bg-canvas/60 p-4">
                    <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                        Review Notes
                    </p>
                    <p className="mt-1 text-sm whitespace-pre-line text-ink">
                        {registration.review_notes}
                    </p>
                </div>
            )}

            {registration.matched_resident && (
                <section className="rounded-lg border border-[#b7d8b2] bg-[#edf4ea] p-4">
                    <p className="text-[10px] font-semibold tracking-wide text-[#3f6f3d] uppercase">
                        Linked Official Resident
                    </p>
                    <div className="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Info
                            label="Resident ID"
                            value={
                                registration.matched_resident.resident_number
                            }
                        />
                        <Info
                            label="Name"
                            value={registration.matched_resident.full_name}
                        />
                        <Info
                            label="Birthdate"
                            value={
                                registration.matched_resident.birthdate || "—"
                            }
                        />
                        <Info
                            label="Purok"
                            value={registration.matched_resident.purok || "—"}
                        />
                        <Info
                            label="Resident status"
                            value={registration.matched_resident.status}
                        />
                        <Info
                            label="Account"
                            value={
                                registration.matched_resident.account_exists
                                    ? registration.matched_resident
                                          .account_active
                                        ? "Linked and enabled"
                                        : "Linked and disabled"
                                    : "No account linked"
                            }
                        />
                    </div>
                    {registration.matched_at && (
                        <p className="mt-2 text-xs text-ink-muted">
                            Linked at {registration.matched_at}
                        </p>
                    )}
                </section>
            )}

            <div>
                <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                    Sectors
                </p>
                <div className="mt-2">
                    <SectorBadges sectors={registration.sectors} />
                </div>
            </div>

            <div>
                <p className="mb-2 text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                    Documents
                </p>
                <ApplicationDocuments documents={registration.documents} />
            </div>

            {(registration.correction_cycles?.length ?? 0) > 0 && (
                <section className="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4">
                    <p className="text-[10px] font-semibold tracking-wide text-amber-900 uppercase">
                        Correction history
                    </p>
                    {registration.correction_cycles?.map((cycle) => (
                        <div
                            key={cycle.cycle_number}
                            className="border-t border-amber-200 pt-3 first:border-0 first:pt-0"
                        >
                            <p className="text-xs font-semibold text-ink-strong">
                                Cycle {cycle.cycle_number} ·{" "}
                                {cycle.requested_at ||
                                    "Request time unavailable"}
                                {cycle.resubmitted_at
                                    ? ` · Resubmitted ${cycle.resubmitted_at}`
                                    : " · Awaiting applicant"}
                            </p>
                            <p className="mt-1 text-sm whitespace-pre-line text-ink">
                                {cycle.instructions}
                            </p>
                            <p className="mt-1 text-xs text-ink-muted">
                                Reviewer: {cycle.reviewer || "—"}
                            </p>
                        </div>
                    ))}
                </section>
            )}
        </div>
    );
}

function ResidentDetailsModal({
    details,
    onClose,
    onBack,
    crumbs = [],
    bodyRef,
    onBodyScroll,
    onRetryNotification,
    onOpenFamilyProfile,
    onOpenHousehold,
    profilingAvailable,
    onProfilingDirtyChange,
    onProfilingSaved,
    cacheIdentity = "",
    incomeAvailable,
    incomeCanView,
    incomeCanEdit,
    onIncomeSaved,
}: {
    details: DetailsState;
    onClose: () => void;
    onBack?: () => void;
    crumbs?: ProfileCrumb[];
    bodyRef?: RefObject<HTMLDivElement | null>;
    onBodyScroll?: (scrollTop: number) => void;
    onRetryNotification: (notificationId: number) => void;
    onOpenFamilyProfile: (familyId: number) => void;
    onOpenHousehold?: (householdId: number) => void;
    profilingAvailable: boolean;
    onProfilingDirtyChange: (dirty: boolean) => void;
    onProfilingNavigate: (
        targetType: "family" | "household",
        targetId: number,
    ) => void;
    onProfilingSaved: (residentId: number) => void;
    cacheIdentity?: string;
    incomeAvailable?: boolean;
    incomeCanView?: boolean;
    incomeCanEdit?: boolean;
    onIncomeSaved?: () => void;
}) {
    const isResident = details.type === "resident";

    return (
        <ModalContainer
            label={
                isResident ? "Resident details profile" : "Registration details"
            }
            onClose={onClose}
        >
            <div className="my-auto w-full max-w-2xl overflow-hidden rounded-xl bg-white shadow-xl">
                <ProfileModalHeader
                    title={
                        isResident ? "Resident Details" : "Registration Details"
                    }
                    description={
                        isResident
                            ? "Read-only summary of this resident record."
                            : "Read-only summary of this registration record."
                    }
                    crumbs={crumbs}
                    onBack={onBack ?? onClose}
                    onClose={onClose}
                />

                <div
                    ref={bodyRef}
                    onScroll={(event) =>
                        onBodyScroll?.(event.currentTarget.scrollTop)
                    }
                    className="max-h-[70vh] overflow-y-auto px-5 py-5"
                >
                    {details.loading && (
                        <p className="text-sm text-ink-muted">Loading…</p>
                    )}

                    {!details.loading && details.error && (
                        <p className="text-sm text-red-600">{details.error}</p>
                    )}

                    {!details.loading && !details.error && details.resident && (
                        <>
                            <ResidentDetailsBody
                                resident={details.resident}
                                onRetryNotification={onRetryNotification}
                                onOpenFamilyProfile={onOpenFamilyProfile}
                                onOpenHousehold={onOpenHousehold}
                            />
                            <div className="mt-5">
                                <ProfilingEditor
                                    ownerType="resident"
                                    ownerId={details.resident.id}
                                    available={profilingAvailable}
                                    cacheIdentity={cacheIdentity}
                                    onDirtyChange={onProfilingDirtyChange}
                                    onNavigate={(targetType, targetId) => {
                                        if (targetType === "household") {
                                            onOpenHousehold?.(targetId);
                                        } else if (targetType === "family") {
                                            onOpenFamilyProfile(targetId);
                                        }
                                    }}
                                    onSaved={() =>
                                        onProfilingSaved(details.resident!.id)
                                    }
                                />
                            </div>
                            <div className="mt-5">
                                <IncomeProfileEditor
                                    residentId={details.resident.id}
                                    available={Boolean(incomeAvailable)}
                                    canView={Boolean(incomeCanView)}
                                    canEdit={Boolean(incomeCanEdit)}
                                    cacheIdentity={cacheIdentity}
                                    onSaved={onIncomeSaved}
                                    onOpenProfiling={() => {
                                        document
                                            .querySelector(
                                                "[data-profiling-editor]",
                                            )
                                            ?.scrollIntoView({
                                                behavior: "smooth",
                                                block: "start",
                                            });
                                    }}
                                />
                            </div>
                        </>
                    )}

                    {!details.loading &&
                        !details.error &&
                        details.registration && (
                            <RegistrationDetailsBody
                                registration={details.registration}
                            />
                        )}

                    {!details.loading &&
                        !details.error &&
                        !details.resident &&
                        !details.registration && (
                            <p className="text-sm text-ink-muted">
                                No details are available for this record.
                            </p>
                        )}
                </div>

                <div className="flex justify-end border-t border-line-soft px-5 py-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg border border-line px-4 py-2 text-sm font-medium text-ink-muted hover:bg-canvas"
                    >
                        Close
                    </button>
                </div>
            </div>
        </ModalContainer>
    );
}

function ApplicationModal({
    application,
    approveError,
    onClose,
    onReject,
    onRequestCorrection,
    onApprove,
    processingApprove,
}: {
    application: PendingRegistration;
    approveError: string;
    onClose: () => void;
    onReject: () => void;
    onRequestCorrection: () => void;
    onApprove: (residentId: number) => void;
    processingApprove: boolean;
}) {
    const [candidateSearch, setCandidateSearch] = useState(
        `${application.first_name} ${application.last_name}`.trim(),
    );
    const [candidates, setCandidates] = useState<ResidentCandidate[]>([]);
    const [selectedCandidateId, setSelectedCandidateId] = useState<
        number | null
    >(null);
    const [loadingCandidates, setLoadingCandidates] = useState(false);
    const [candidateError, setCandidateError] = useState("");
    const [candidateRefresh, setCandidateRefresh] = useState(0);

    useEffect(() => {
        const query = candidateSearch.trim();
        if (query.length < 2) {
            setCandidates([]);
            setLoadingCandidates(false);
            setCandidateError(
                "Enter at least two characters to search this barangay's Admin-added Resident records.",
            );
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            setLoadingCandidates(true);
            setCandidateError("");
            fetch(
                `/admin/resident-registrations/${application.id}/candidates?q=${encodeURIComponent(query)}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                    signal: controller.signal,
                },
            )
                .then(async (response) => {
                    if (!response.ok) {
                        throw new Error("Unable to load Resident candidates.");
                    }
                    return (await response.json()) as {
                        data?: ResidentCandidate[];
                    };
                })
                .then((payload) =>
                    setCandidates(
                        Array.isArray(payload.data) ? payload.data : [],
                    ),
                )
                .catch((error: unknown) => {
                    if (
                        error instanceof DOMException &&
                        error.name === "AbortError"
                    ) {
                        return;
                    }
                    setCandidates([]);
                    setCandidateError(
                        "Unable to load candidates. Refresh the review and try again.",
                    );
                })
                .finally(() => setLoadingCandidates(false));
        }, 250);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [application.id, candidateSearch, candidateRefresh]);

    const selectedCandidate = candidates.find(
        (candidate) => candidate.id === selectedCandidateId,
    );

    return (
        <ModalContainer>
            <div className="w-full max-w-3xl overflow-hidden rounded-xl bg-white shadow-xl">
                <ModalHeader
                    title="Review Registration"
                    description="Verify the resident information before taking action"
                    onClose={onClose}
                />

                <div className="max-h-[75vh] overflow-y-auto p-6">
                    <div className="mb-5 flex flex-wrap gap-2">
                        <span className="rounded-full bg-[#fff4d8] px-3 py-1 text-xs font-medium text-[#946b00] capitalize">
                            {application.status.replace("_", " ")}
                        </span>

                        <SectorBadges sectors={application.sectors} />
                    </div>

                    <div className="grid grid-cols-1 gap-x-6 gap-y-5 sm:grid-cols-2">
                        <Info
                            label="Full Name"
                            value={getApplicantName(application)}
                        />
                        <Info
                            label="Birthdate"
                            value={application.birthdate || "—"}
                        />
                        <Info label="Sex" value={application.sex || "—"} />
                        <Info
                            label="Civil Status"
                            value={application.civil_status || "—"}
                        />
                        <Info
                            label="Mobile Number"
                            value={application.mobile || "—"}
                        />
                        <Info
                            label="Email"
                            value={application.email || "Not provided"}
                        />
                        <Info
                            label="Barangay"
                            value={application.barangay || "—"}
                        />
                        <Info label="Purok" value={application.purok || "—"} />

                        <div className="sm:col-span-2">
                            <Info
                                label="Local Address"
                                value={application.address_line || "—"}
                            />
                        </div>

                        <Info
                            label="Submitted"
                            value={application.submitted_at || "—"}
                        />
                        <Info
                            label="Application Reference"
                            value={application.reference}
                        />
                    </div>

                    <section className="mt-6 rounded-xl border border-[#d7e5d2] bg-[#f8fbf6] p-4">
                        <div className="mb-3">
                            <h2 className="text-sm font-semibold text-ink-strong">
                                Select the official Barangay Resident
                            </h2>
                            <p className="mt-1 text-xs leading-5 text-ink-muted">
                                Search suggestions do not link automatically.
                                Review the official record and explicitly select
                                one. If no correct record exists, leave this
                                application pending; approval will not create a
                                Resident.
                            </p>
                            <p className="mt-2 text-xs leading-5 text-blue-800">
                                A QR reference, when valid, adds a suggestion
                                only. It does not establish identity or select a
                                candidate automatically.
                            </p>
                        </div>

                        <label
                            htmlFor="resident-candidate-search"
                            className="mb-1 block text-xs font-medium text-ink-muted"
                        >
                            Search by Resident ID or name
                        </label>
                        <input
                            id="resident-candidate-search"
                            type="search"
                            value={candidateSearch}
                            onChange={(event) => {
                                setCandidateSearch(event.target.value);
                                setSelectedCandidateId(null);
                            }}
                            className="w-full rounded-lg border border-line bg-white px-3 py-2 text-sm text-ink-strong outline-none focus:border-[#6b9464] focus:ring-2 focus:ring-[#b7d8b2]"
                            placeholder="Resident number or name"
                            disabled={processingApprove}
                        />

                        {loadingCandidates && (
                            <p className="mt-3 text-xs text-ink-muted">
                                Searching this barangay…
                            </p>
                        )}
                        {!loadingCandidates && candidateError && (
                            <p className="mt-3 text-xs text-red-600">
                                {candidateError}
                            </p>
                        )}
                        <div className="mt-3 flex items-center justify-between gap-3">
                            <p className="text-xs text-ink-muted">
                                Bagong Admin-added residents ay inactive muna
                                hanggang ma-link at ma-approve ang account.
                            </p>
                            <button
                                type="button"
                                disabled={
                                    loadingCandidates || processingApprove
                                }
                                onClick={() =>
                                    setCandidateRefresh((value) => value + 1)
                                }
                                className="shrink-0 rounded-lg border px-3 py-2 text-xs font-semibold disabled:opacity-50"
                            >
                                {loadingCandidates
                                    ? "Refreshing…"
                                    : "Refresh matches"}
                            </button>
                        </div>
                        {!loadingCandidates &&
                            !candidateError &&
                            candidates.length === 0 && (
                                <p className="mt-3 rounded-lg border border-line-soft bg-white p-3 text-xs text-ink-muted">
                                    No Admin-added Resident matches this search.
                                    Add the official resident record first, then
                                    refresh the matches. The application remains
                                    pending.
                                </p>
                            )}

                        {candidates.length > 0 && (
                            <fieldset
                                className="mt-3 space-y-2"
                                disabled={processingApprove}
                            >
                                <legend className="sr-only">
                                    Official Resident candidate
                                </legend>
                                {candidates.map((candidate) => (
                                    <label
                                        key={candidate.id}
                                        className={`flex cursor-pointer items-start gap-3 rounded-lg border bg-white p-3 ${selectedCandidateId === candidate.id ? "border-[#6b9464] ring-1 ring-[#6b9464]" : "border-line-soft"}`}
                                    >
                                        <input
                                            type="radio"
                                            name="resident-candidate"
                                            value={candidate.id}
                                            checked={
                                                selectedCandidateId ===
                                                candidate.id
                                            }
                                            onChange={() =>
                                                setSelectedCandidateId(
                                                    candidate.id,
                                                )
                                            }
                                            className="mt-1 accent-[#3f6f3d]"
                                        />
                                        <span className="min-w-0 flex-1">
                                            <span className="block text-sm font-medium text-ink-strong">
                                                {candidate.full_name}
                                            </span>
                                            {candidate.qr_suggested && (
                                                <span className="mt-1 inline-flex rounded-full bg-blue-50 px-2 py-0.5 text-[10px] font-semibold text-blue-800">
                                                    Suggested by QR reference —
                                                    select explicitly to
                                                    continue
                                                </span>
                                            )}
                                            <span className="mt-0.5 block text-xs text-ink-muted">
                                                {candidate.resident_number} ·
                                                Born{" "}
                                                {candidate.birthdate || "—"} ·{" "}
                                                {candidate.purok ||
                                                    "Purok not recorded"}
                                            </span>
                                            {candidate.account_exists && (
                                                <span className="mt-1 block text-xs font-medium text-amber-700">
                                                    An account is already
                                                    linked. This candidate
                                                    cannot receive another
                                                    account.
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                ))}
                            </fieldset>
                        )}

                        {selectedCandidate && (
                            <div className="mt-3 rounded-lg border border-line-soft bg-white p-4">
                                <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                                    Official record selected
                                </p>
                                <div className="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <Info
                                        label="Resident ID"
                                        value={
                                            selectedCandidate.resident_number
                                        }
                                    />
                                    <Info
                                        label="Official Name"
                                        value={selectedCandidate.full_name}
                                    />
                                    <Info
                                        label="Birthdate"
                                        value={
                                            selectedCandidate.birthdate || "—"
                                        }
                                    />
                                    <Info
                                        label="Email on record"
                                        value={selectedCandidate.email || "—"}
                                    />
                                    <Info
                                        label="Account linkage"
                                        value={
                                            selectedCandidate.account_exists
                                                ? "Already linked"
                                                : "No account"
                                        }
                                    />
                                    <Info
                                        label="Resident status"
                                        value={selectedCandidate.status}
                                    />
                                </div>
                            </div>
                        )}
                    </section>

                    {approveError && (
                        <p
                            role="alert"
                            className="mt-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"
                        >
                            {approveError}
                        </p>
                    )}

                    <div className="mt-6">
                        <div className="mb-3">
                            <p className="text-xs font-semibold tracking-wide text-ink-muted uppercase">
                                Identity Verification
                            </p>
                            <p className="mt-1 text-xs text-ink-faint">
                                Private registration documents. Only authorized
                                barangay administrators can open these files.
                            </p>
                        </div>

                        <ApplicationDocuments
                            documents={
                                Array.isArray(application.documents)
                                    ? application.documents
                                    : []
                            }
                        />
                    </div>
                </div>

                <div className="flex flex-col-reverse gap-2 border-t border-line-soft px-5 py-3 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={processingApprove}
                        className="rounded-lg border border-line px-4 py-2.5 text-sm font-medium text-ink-muted hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        Close
                    </button>

                    <button
                        type="button"
                        onClick={onReject}
                        disabled={processingApprove}
                        className="rounded-lg border border-red-200 px-4 py-2.5 text-sm font-medium text-red-600 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        Reject
                    </button>

                    {application.status === "pending" && (
                        <button
                            type="button"
                            onClick={onRequestCorrection}
                            disabled={processingApprove}
                            className="rounded-lg border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm font-medium text-amber-900 hover:bg-amber-100 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            Request Correction
                        </button>
                    )}

                    <button
                        type="button"
                        onClick={() =>
                            selectedCandidate && onApprove(selectedCandidate.id)
                        }
                        disabled={
                            processingApprove ||
                            !selectedCandidate ||
                            selectedCandidate.account_exists
                        }
                        className="rounded-lg bg-brand px-4 py-2.5 text-sm font-medium text-white transition hover:bg-brand/90 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {processingApprove
                            ? "Approving..."
                            : "Confirm Resident Link"}
                    </button>
                </div>
            </div>
        </ModalContainer>
    );
}

const CORRECTION_FIELD_LABELS: Record<string, string> = {
    first_name: "First name",
    middle_name: "Middle name",
    last_name: "Last name",
    suffix: "Suffix",
    birthdate: "Birthdate",
    sex: "Sex",
    civil_status: "Civil status",
    address_line: "Address",
    mobile: "Mobile number",
    email: "Email address",
    purok_id: "Purok",
};

const CORRECTION_DOCUMENT_LABELS: Record<string, string> = {
    valid_id: "Valid ID",
    live_identity_photo: "Live Identity Photo",
    senior_proof: "Senior Citizen Proof",
    pwd_proof: "PWD Proof",
};

function CorrectionRequestModal({
    application,
    onClose,
}: {
    application: PendingRegistration;
    onClose: () => void;
}) {
    const form = useForm({
        instructions: "",
        field_targets: [] as string[],
        document_targets: [] as string[],
    });
    const availableFields = (application.correction_field_options ?? []).filter(
        (field) =>
            Object.prototype.hasOwnProperty.call(
                CORRECTION_FIELD_LABELS,
                field,
            ),
    );
    const availableDocuments = (
        application.correction_document_options ?? []
    ).filter((document) =>
        Object.prototype.hasOwnProperty.call(
            CORRECTION_DOCUMENT_LABELS,
            document,
        ),
    );
    const formErrors = form.errors as Record<string, string | undefined>;

    const toggle = (
        key: string,
        current: string[],
        setter: (value: string[]) => void,
    ) => {
        setter(
            current.includes(key)
                ? current.filter((item) => item !== key)
                : [...current, key],
        );
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.post(`/admin/residents/${application.id}/correction`, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <ModalContainer>
            <div className="my-auto w-full max-w-xl overflow-hidden rounded-xl bg-white shadow-xl">
                <ModalHeader
                    title="Request Applicant Correction"
                    description={`Select only the information or documents this applicant should correct (${application.reference}).`}
                    onClose={() => {
                        if (!form.processing) onClose();
                    }}
                />
                <form onSubmit={submit} className="space-y-5 px-5 py-5">
                    <div>
                        <label
                            htmlFor="correction-instructions"
                            className="mb-1 block text-sm font-medium text-ink"
                        >
                            Instructions for applicant
                        </label>
                        <textarea
                            id="correction-instructions"
                            value={form.data.instructions}
                            onChange={(event) =>
                                form.setData("instructions", event.target.value)
                            }
                            rows={4}
                            required
                            className="w-full rounded-lg border border-line px-3 py-2 text-sm"
                        />
                        {form.errors.instructions && (
                            <p
                                role="alert"
                                className="mt-1 text-xs text-red-700"
                            >
                                {form.errors.instructions}
                            </p>
                        )}
                    </div>

                    <fieldset className="space-y-2">
                        <legend className="text-sm font-semibold text-ink-strong">
                            Applicant fields
                        </legend>
                        <div className="grid gap-2 sm:grid-cols-2">
                            {availableFields.map((field) => (
                                <label
                                    key={field}
                                    className="flex items-center gap-2 text-sm text-ink"
                                >
                                    <input
                                        type="checkbox"
                                        checked={form.data.field_targets.includes(
                                            field,
                                        )}
                                        onChange={() =>
                                            toggle(
                                                field,
                                                form.data.field_targets,
                                                (value) =>
                                                    form.setData(
                                                        "field_targets",
                                                        value,
                                                    ),
                                            )
                                        }
                                    />
                                    {CORRECTION_FIELD_LABELS[field]}
                                </label>
                            ))}
                        </div>
                        {form.errors.field_targets && (
                            <p role="alert" className="text-xs text-red-700">
                                {form.errors.field_targets}
                            </p>
                        )}
                        {form.errors["field_targets.0"] && (
                            <p role="alert" className="text-xs text-red-700">
                                {form.errors["field_targets.0"]}
                            </p>
                        )}
                    </fieldset>

                    {availableDocuments.length > 0 && (
                        <fieldset className="space-y-2">
                            <legend className="text-sm font-semibold text-ink-strong">
                                Existing documents
                            </legend>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {availableDocuments.map((document) => (
                                    <label
                                        key={document}
                                        className="flex items-center gap-2 text-sm text-ink"
                                    >
                                        <input
                                            type="checkbox"
                                            checked={form.data.document_targets.includes(
                                                document,
                                            )}
                                            onChange={() =>
                                                toggle(
                                                    document,
                                                    form.data.document_targets,
                                                    (value) =>
                                                        form.setData(
                                                            "document_targets",
                                                            value,
                                                        ),
                                                )
                                            }
                                        />
                                        {CORRECTION_DOCUMENT_LABELS[document]}
                                    </label>
                                ))}
                            </div>
                            {form.errors.document_targets && (
                                <p
                                    role="alert"
                                    className="text-xs text-red-700"
                                >
                                    {form.errors.document_targets}
                                </p>
                            )}
                            {form.errors["document_targets.0"] && (
                                <p
                                    role="alert"
                                    className="text-xs text-red-700"
                                >
                                    {form.errors["document_targets.0"]}
                                </p>
                            )}
                        </fieldset>
                    )}

                    {formErrors.correction && (
                        <p role="alert" className="text-sm text-red-700">
                            {formErrors.correction}
                        </p>
                    )}
                    <p className="text-xs leading-5 text-ink-muted">
                        Sectors, Resident identity, account details, QR
                        credentials, and application status cannot be changed
                        through this request.
                    </p>
                    <div className="flex justify-end gap-2 border-t border-line-soft pt-4">
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={form.processing}
                            className="rounded-lg border border-line px-4 py-2 text-sm text-ink disabled:opacity-50"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                        >
                            {form.processing
                                ? "Saving…"
                                : "Send correction request"}
                        </button>
                    </div>
                </form>
            </div>
        </ModalContainer>
    );
}

function ApplicationDocuments({
    documents,
}: {
    documents: RegistrationDocument[];
}) {
    const [failedImages, setFailedImages] = useState<Record<number, boolean>>(
        {},
    );
    if (documents.length === 0) {
        return (
            <div className="rounded-lg border border-line-soft bg-canvas/60 p-4">
                <p className="text-sm font-medium text-ink-muted">
                    No registration documents found.
                </p>
            </div>
        );
    }

    return (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            {documents.map((document) => (
                <div
                    key={document.id}
                    className="overflow-hidden rounded-lg border border-line-soft bg-white"
                >
                    <div className="border-b border-line-soft bg-canvas/60 px-4 py-3">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <p className="text-sm font-semibold text-ink-strong">
                                    {document.label}
                                </p>
                                <p className="mt-0.5 text-[11px] text-ink-faint">
                                    {document.mime_type || "Document"}
                                    {document.file_size
                                        ? ` • ${formatFileSize(document.file_size)}`
                                        : ""}
                                </p>
                                {document.is_superseded && (
                                    <p className="mt-1 text-[11px] font-semibold text-amber-800">
                                        Superseded
                                        {document.superseded_at
                                            ? ` on ${document.superseded_at}`
                                            : ""}
                                    </p>
                                )}
                            </div>

                            <span className="rounded-full bg-[#fff4d8] px-2.5 py-1 text-[10px] font-medium text-[#946b00] capitalize">
                                {document.verification_status.replace("_", " ")}
                            </span>
                        </div>
                    </div>

                    {document.is_image && failedImages[document.id] ? (
                        <div
                            role="alert"
                            className="flex h-56 items-center justify-center bg-amber-50 p-4 text-center text-sm text-amber-900"
                        >
                            Hindi ma-load ang image. Buksan ang full image para
                            subukan ulit. Kung unavailable pa rin, mag-request
                            ng correction para ma-upload muli ang file.
                        </div>
                    ) : document.is_image ? (
                        <a
                            href={document.url}
                            target="_blank"
                            rel="noreferrer"
                            className="block bg-canvas"
                            title={`Open ${document.label}`}
                        >
                            <img
                                src={document.url}
                                alt={document.label}
                                loading="lazy"
                                decoding="async"
                                onError={() =>
                                    setFailedImages((current) => ({
                                        ...current,
                                        [document.id]: true,
                                    }))
                                }
                                className="h-56 w-full object-contain p-3"
                            />
                        </a>
                    ) : (
                        <div className="flex h-40 items-center justify-center bg-canvas p-4 text-center">
                            <div>
                                <p className="text-sm font-medium text-ink-muted">
                                    Document preview
                                </p>
                                <p className="mt-1 text-xs text-ink-faint">
                                    Open the file to review it securely.
                                </p>
                            </div>
                        </div>
                    )}

                    <div className="flex justify-end px-4 py-3">
                        <a
                            href={document.url}
                            target="_blank"
                            rel="noreferrer"
                            className="rounded-lg border border-[#b7d8b2] px-3 py-2 text-xs font-medium text-[#3f6f3d] transition hover:bg-[#edf4ea]"
                        >
                            {document.is_image
                                ? "View Full Image"
                                : "Open Document"}
                        </a>
                    </div>
                </div>
            ))}
        </div>
    );
}

function formatFileSize(bytes: number) {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function RejectModal({
    application,
    reason,
    setReason,
    emailSafeReason,
    setEmailSafeReason,
    error,
    processing,
    onCancel,
    onSubmit,
}: {
    application: PendingRegistration;
    reason: string;
    setReason: (value: string) => void;
    emailSafeReason: string;
    setEmailSafeReason: (value: string) => void;
    error: string;
    processing: boolean;
    onCancel: () => void;
    onSubmit: (event: FormEvent<HTMLFormElement>) => void;
}) {
    return (
        <ModalContainer>
            <div className="w-full max-w-md overflow-hidden rounded-xl bg-white shadow-xl">
                <ModalHeader
                    title="Reject Registration"
                    description={getApplicantName(application)}
                    onClose={onCancel}
                />

                <form onSubmit={onSubmit}>
                    <div className="p-5">
                        <div className="mb-4 rounded-lg border border-red-100 bg-red-50 p-3">
                            <p className="text-xs leading-5 text-red-700">
                                The internal review note is required and visible
                                to authorized staff. The separate
                                resident-facing explanation is optional and is
                                the only reason text included in the email.
                            </p>
                        </div>

                        <label className="mb-1.5 block text-xs font-medium text-ink">
                            Internal review note
                            <span className="ml-1 text-red-500">*</span>
                        </label>

                        <textarea
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                            rows={4}
                            maxLength={1000}
                            placeholder="Example: Valid ID is unclear. Please submit a clearer copy."
                            className={[
                                inputClass,
                                "resize-none",
                                error ? "border-red-300" : "",
                            ].join(" ")}
                            autoFocus
                        />

                        <div className="mt-1.5 flex items-start justify-between gap-3">
                            <div>
                                {error && (
                                    <p className="text-xs font-medium text-red-600">
                                        {error}
                                    </p>
                                )}
                            </div>
                            <p className="shrink-0 text-[11px] text-ink-faint">
                                {reason.length}/1000
                            </p>
                        </div>

                        <label className="mt-4 mb-1.5 block text-xs font-medium text-ink">
                            Resident-facing explanation (optional)
                        </label>
                        <textarea
                            value={emailSafeReason}
                            onChange={(event) =>
                                setEmailSafeReason(event.target.value)
                            }
                            rows={3}
                            maxLength={1000}
                            placeholder="Write only the explanation appropriate to send to the applicant."
                            className={[inputClass, "resize-none"].join(" ")}
                        />
                        <p className="mt-1 text-[11px] text-ink-muted">
                            If omitted, the rejection decision is still saved,
                            but no rejection email is sent.
                        </p>
                    </div>

                    <div className="flex justify-end gap-2 border-t border-line-soft px-5 py-4">
                        <button
                            type="button"
                            onClick={onCancel}
                            disabled={processing}
                            className="rounded-lg border border-line px-4 py-2.5 text-sm font-medium text-ink-muted hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            Cancel
                        </button>

                        <button
                            type="submit"
                            disabled={
                                processing || rejectionReasonIsInvalid(reason)
                            }
                            className="rounded-lg bg-red-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {processing
                                ? "Rejecting..."
                                : "Reject Registration"}
                        </button>
                    </div>
                </form>
            </div>
        </ModalContainer>
    );
}

const inputClass =
    "w-full rounded-lg border border-line bg-white px-3 py-2.5 text-sm text-ink-strong outline-none transition placeholder:text-ink-faint focus:border-[#3f6f3d] focus:ring-1 focus:ring-[#3f6f3d]";

function SummaryCard({
    icon: Icon,
    title,
    value,
    hint,
    tone = "brand",
}: {
    icon: LucideIcon;
    title: string;
    value: number;
    hint?: string;
    tone?: "brand" | "neutral";
}) {
    return (
        <div className="rounded-xl border border-line-soft bg-surface p-4 shadow-card transition-shadow hover:shadow-raised">
            <div className="flex items-start justify-between gap-3">
                <span
                    className={`grid size-9 place-items-center rounded-lg ${
                        tone === "brand"
                            ? "bg-brand-soft text-brand"
                            : "bg-canvas text-ink-muted"
                    }`}
                >
                    <Icon className="size-[18px]" />
                </span>
            </div>

            <p className="tnum mt-4 text-2xl font-semibold tracking-tight text-ink-strong">
                {value}
            </p>
            <p className="mt-0.5 text-[13px] text-ink-muted">{title}</p>
            {hint && <p className="mt-2 text-xs text-ink-faint">{hint}</p>}
        </div>
    );
}

function TabButton({
    label,
    count,
    active,
    onClick,
}: {
    label: string;
    count: number;
    active: boolean;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            role="tab"
            aria-selected={active}
            onClick={onClick}
            className={`inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md px-3 text-xs font-medium whitespace-nowrap transition-colors ${
                active
                    ? "bg-surface text-ink-strong shadow-card"
                    : "text-ink-muted hover:text-ink-strong"
            }`}
        >
            {label}
            <span
                className={`rounded-full px-1.5 py-0.5 text-[10px] leading-none tnum ${
                    active
                        ? "bg-brand-soft text-brand"
                        : "bg-surface text-ink-faint"
                }`}
            >
                {count}
            </span>
        </button>
    );
}

function TableHead({ children }: { children: ReactNode }) {
    return (
        <th className="px-5 py-3 text-left text-sm font-medium text-ink-muted">
            {children}
        </th>
    );
}

function SectorBadges({ sectors }: { sectors: Sector[] }) {
    const safeSectors = Array.isArray(sectors) ? sectors : [];

    if (safeSectors.length === 0) {
        return <span className="text-xs text-ink-faint">—</span>;
    }

    return (
        <div className="flex flex-wrap gap-1.5">
            {safeSectors.map((sector) => {
                if (sector.slug === "senior") {
                    return (
                        <span
                            key={sector.id}
                            className="rounded-full bg-success-soft px-2.5 py-1 text-xs font-medium text-success"
                        >
                            Senior
                        </span>
                    );
                }

                if (sector.slug === "pwd") {
                    return (
                        <span
                            key={sector.id}
                            className="rounded-full bg-info-soft px-2.5 py-1 text-xs font-medium text-info"
                        >
                            PWD
                        </span>
                    );
                }

                return (
                    <span
                        key={sector.id}
                        className="rounded-full bg-secondary px-2.5 py-1 text-xs font-medium text-ink-muted"
                    >
                        {sector.name}
                    </span>
                );
            })}
        </div>
    );
}

function Info({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <p className="text-[10px] font-semibold tracking-wide text-ink-faint uppercase">
                {label}
            </p>
            <p className="mt-1 text-sm font-medium break-words text-ink-strong">
                {value}
            </p>
        </div>
    );
}

function HouseholdFamiliesSection({
    household,
    summaries,
    onViewFamily,
    onEditFamily,
    onCreateFamily,
    onAssigned,
}: {
    household: HouseholdFullDetails;
    summaries: Record<number, { head: string | null; members_count: number }>;
    onViewFamily: (familyId: number) => void;
    onEditFamily: (familyId: number) => void;
    onCreateFamily: () => void;
    onAssigned?: () => Promise<void> | void;
}) {
    const [search, setSearch] = useState("");
    const [assignOpen, setAssignOpen] = useState(false);
    const [assignQ, setAssignQ] = useState("");
    const [assignResults, setAssignResults] = useState<
        Array<{
            id: number;
            family_code: string;
            family_name: string | null;
            head?: { full_name: string } | null;
            members_count?: number;
            household_code?: string | null;
        }>
    >([]);
    const [assignLoading, setAssignLoading] = useState(false);
    const [assigningId, setAssigningId] = useState<number | null>(null);
    const [confirmFamily, setConfirmFamily] = useState<any | null>(null);
    const families = household.families ?? [];
    const activeCount = families.filter((family) => !family.archived_at).length;
    const unassigned = household.members.filter((m) => !m.family_id).length;
    const q = search.trim().toLowerCase();
    const filtered = families.filter((f) => {
        if (!q) return true;
        const s = summaries[f.id];
        return [
            f.family_code,
            f.family_name,
            s?.head,
            ...household.members
                .filter((m) => m.family_id === f.id)
                .map((m) => m.name),
        ]
            .filter(Boolean)
            .join(" ")
            .toLowerCase()
            .includes(q);
    });

    useEffect(() => {
        if (!assignOpen) return;
        const t = window.setTimeout(async () => {
            setAssignLoading(true);
            try {
                const params = new URLSearchParams({
                    q: assignQ.trim(),
                    status: "active",
                    per_page: "10",
                });
                const res = await fetch(
                    `/admin/families?${params.toString()}`,
                    {
                        headers: {
                            Accept: "application/json",
                            "X-Requested-With": "XMLHttpRequest",
                        },
                    },
                );
                const data = await res.json().catch(() => null);
                if (res.ok)
                    setAssignResults(
                        (data?.data ?? []).filter(
                            (f: any) =>
                                Number(f.id) !== 0 &&
                                Number(f.household_id ?? 0) !== household.id,
                        ),
                    );
            } finally {
                setAssignLoading(false);
            }
        }, 250);
        return () => window.clearTimeout(t);
    }, [assignOpen, assignQ, household.id]);

    const assignFamily = async () => {
        if (!confirmFamily) return;
        setAssigningId(confirmFamily.id);
        try {
            const csrf =
                document
                    .querySelector('meta[name="csrf-token"]')
                    ?.getAttribute("content") ?? "";
            const res = await fetch(
                `/admin/families/${confirmFamily.id}/transfer-household`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-CSRF-TOKEN": csrf,
                    },
                    body: JSON.stringify({ target_household_id: household.id }),
                },
            );
            if (!res.ok) {
                const d = await res.json().catch(() => null);
                throw new Error(d?.message || "Unable to assign family.");
            }
            setConfirmFamily(null);
            setAssignOpen(false);
            setAssignQ("");
            await onAssigned?.();
        } catch (e: any) {
            window.alert(e?.message || "Unable to assign family.");
        } finally {
            setAssigningId(null);
        }
    };

    return (
        <div className="border-line-soft rounded-lg border p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p className="text-ink-faint text-[10px] font-semibold tracking-wide uppercase">
                        Registered Families
                    </p>
                    <p className="text-ink-muted mt-1 text-xs">
                        Total families: {families.length} · Active:{" "}
                        {activeCount} · Total members: {household.members_count}{" "}
                        · Unassigned residents: {unassigned}
                    </p>
                </div>
                <div className="flex gap-2">
                    <button
                        type="button"
                        onClick={() => setAssignOpen((v) => !v)}
                        className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 text-xs font-medium"
                    >
                        Assign Existing Family
                    </button>
                    <button
                        type="button"
                        onClick={onCreateFamily}
                        className="bg-brand rounded-lg px-3 py-1.5 text-xs font-medium text-white hover:opacity-90"
                    >
                        Create New Family
                    </button>
                </div>
            </div>
            {assignOpen && (
                <div className="border-line-soft bg-canvas mt-3 rounded-lg border p-3 text-xs">
                    <p className="text-ink-muted mb-2">
                        Search by family code, name, head, or member name.
                        Transferring moves the family and its current members to
                        this household.
                    </p>
                    <input
                        value={assignQ}
                        onChange={(e) => setAssignQ(e.target.value)}
                        placeholder="Search existing family..."
                        className="border-line w-full rounded-lg border px-3 py-2"
                    />
                    <div className="mt-2 max-h-48 overflow-y-auto">
                        {assignLoading ? (
                            <p className="text-ink-muted py-2">Loading...</p>
                        ) : assignResults.length === 0 ? (
                            <p className="text-ink-faint py-2">
                                No families found.
                            </p>
                        ) : (
                            assignResults.map((f) => (
                                <div
                                    key={f.id}
                                    className="border-line-soft flex items-center justify-between gap-2 border-b py-2"
                                >
                                    <div className="min-w-0">
                                        <p className="font-medium text-ink truncate">
                                            {f.family_code} ·{" "}
                                            {f.family_name || "Unnamed Family"}
                                        </p>
                                        <p className="text-ink-muted truncate">
                                            Head: {f.head?.full_name || "—"} ·
                                            Members: {f.members_count ?? 0} ·
                                            Current household:{" "}
                                            {f.household_code || "Unassigned"}
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setConfirmFamily(f)}
                                        className="text-brand font-medium hover:underline"
                                    >
                                        Assign
                                    </button>
                                </div>
                            ))
                        )}
                    </div>
                </div>
            )}
            {confirmFamily && (
                <div className="fixed inset-0 z-[70] flex items-center justify-center bg-black/40 p-4">
                    <div className="bg-surface w-full max-w-md rounded-xl border border-line p-5 text-xs">
                        <p className="text-sm font-semibold text-ink">
                            Confirm family transfer
                        </p>
                        <p className="text-ink-muted mt-2">
                            Assign{" "}
                            <span className="font-medium">
                                {confirmFamily.family_code}
                            </span>{" "}
                            to household {household.code}? This transfers the
                            family and its current members from{" "}
                            {confirmFamily.household_code ||
                                "its current household"}
                            .
                        </p>
                        <div className="mt-4 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setConfirmFamily(null)}
                                className="border-line rounded-lg border px-3 py-1.5"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                disabled={assigningId === confirmFamily.id}
                                onClick={() => void assignFamily()}
                                className="bg-brand rounded-lg px-3 py-1.5 text-white disabled:opacity-60"
                            >
                                {assigningId === confirmFamily.id
                                    ? "Assigning..."
                                    : "Confirm Assign"}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            <div className="mt-3 flex items-center gap-2">
                <input
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Search families by code, name, head, member..."
                    className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                />
            </div>
            {filtered.length === 0 ? (
                <p className="text-ink-muted mt-3 text-xs">
                    No families found.
                </p>
            ) : (
                <div className="border-line-soft mt-3 overflow-hidden rounded-lg border">
                    <table className="w-full text-left text-xs">
                        <thead className="border-line-soft bg-canvas text-ink-muted border-b font-semibold">
                            <tr>
                                <th className="px-3 py-2">Family ID</th>
                                <th className="px-3 py-2">Name</th>
                                <th className="px-3 py-2">Head</th>
                                <th className="px-3 py-2">Members</th>
                                <th className="px-3 py-2 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {filtered.map((family) => (
                                <tr key={family.id}>
                                    <td className="px-3 py-2 font-mono font-medium">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onViewFamily(family.id)
                                            }
                                            className="text-brand hover:underline"
                                        >
                                            {family.family_code}
                                        </button>
                                        {family.archived_at
                                            ? " · Archived"
                                            : ""}
                                    </td>
                                    <td className="text-ink px-3 py-2">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onViewFamily(family.id)
                                            }
                                            className="hover:underline"
                                        >
                                            {family.family_name ||
                                                "Unnamed Family"}
                                        </button>
                                    </td>
                                    <td className="text-ink-muted px-3 py-2">
                                        {family.head?.full_name ||
                                            summaries[family.id]?.head ||
                                            "No head"}
                                    </td>
                                    <td className="text-ink-muted px-3 py-2">
                                        {family.members_count ??
                                            summaries[family.id]?.members_count ??
                                            0}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        <div className="flex justify-end gap-2">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onViewFamily(family.id)
                                                }
                                                className="text-brand font-medium hover:underline"
                                            >
                                                View
                                            </button>
                                            {!family.archived_at && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onEditFamily(family.id)
                                                    }
                                                    className="text-ink-muted font-medium hover:underline"
                                                >
                                                    Edit
                                                </button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
function ModalContainer({
    children,
    label,
    onClose,
    zClass = "z-50",
}: {
    children: ReactNode;
    label?: string;
    onClose?: () => void;
    zClass?: string;
}) {
    useEffect(() => {
        if (!onClose) {
            return;
        }

        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === "Escape") {
                onClose();
            }
        };
        window.addEventListener("keydown", handleKeyDown);
        return () => window.removeEventListener("keydown", handleKeyDown);
    }, [onClose]);

    return (
        <div
            role={label ? "dialog" : undefined}
            aria-modal={label ? true : undefined}
            aria-label={label}
            className={`fixed inset-0 ${zClass} flex items-center justify-center overflow-y-auto bg-black/40 p-4`}
        >
            {children}
        </div>
    );
}

function ModalHeader({
    title,
    description,
    onClose,
    onBack,
}: {
    title: string;
    description: string;
    onClose: () => void;
    onBack?: () => void;
}) {
    return (
        <div className="flex items-center justify-between border-b border-line-soft px-5 py-4">
            <div className="flex items-start gap-2">
                {onBack && (
                    <button
                        type="button"
                        onClick={onBack}
                        className="mt-0.5 flex h-8 w-8 items-center justify-center rounded-full text-ink-muted hover:bg-secondary"
                        aria-label="Back"
                    >
                        <ChevronLeft className="size-4" />
                    </button>
                )}
                <div>
                    <h2 className="text-lg font-semibold text-ink-strong">
                        {title}
                    </h2>
                    <p className="mt-1 text-xs text-ink-muted">{description}</p>
                </div>
            </div>

            <button
                type="button"
                onClick={onClose}
                className="flex h-8 w-8 items-center justify-center rounded-full text-ink-muted hover:bg-secondary"
                aria-label="Close"
            ></button>
        </div>
    );
}

function getApplicantName(application: PendingRegistration) {
    return [
        application.first_name,
        application.middle_name,
        application.last_name,
        application.suffix,
    ]
        .filter(Boolean)
        .join(" ");
}

function rejectionReasonIsInvalid(reason: string) {
    return reason.trim().length < 5;
}
