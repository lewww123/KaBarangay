import { Search } from "lucide-react";
import { useEffect, useId, useRef, useState } from "react";
import type { FormEvent, ReactNode, RefObject } from "react";
import ProfilingEditor, {
    invalidateProfilingCache,
    type ResidentListPayload,
} from "@/components/ProfilingEditor";
import {
    IncomeSummary,
    invalidateIncomeCache,
} from "@/components/IncomeProfileEditor";
import RbimMemberSummary from "@/components/RbimMemberSummary";
import {
    ProfileModalHeader,
    type ProfileCrumb,
} from "@/components/profile-navigation";

export type ProfilingSummary = {
    complete?: number;
    incomplete?: number;
    not_started?: number;
};

export type CommunityProfileStats = {
    official_resident_records?: number;
    active_residents?: number;
    inactive_residents?: number;
    residents_with_online_accounts?: number;
    residents_without_online_accounts?: number;
    households?: number;
    families?: number;
    archived_families?: number;
    residents_without_household_assignments?: number;
    residents_without_family_assignments?: number;
};

export type FamilyRow = {
    id: number;
    barangay_id: number;
    household_id: number | null;
    household_code: string | null;
    purok_name: string | null;
    family_code: string;
    family_name: string | null;
    archived_at: string | null;
    head: {
        id: number;
        full_name: string;
        resident_number: string;
    } | null;
    members: FamilyMember[];
    members_count: number;
};

export type FamilyPaginator = {
    data: FamilyRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
};

type FamilyMemberPaginator = PaginatorShape<FamilyMember>;

type PaginatorShape<T> = {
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

type FamilyMember = {
    id: number;
    full_name: string;
    resident_number: string;
    family_id?: number | null;
    family_code?: string | null;
    family_name?: string | null;
    family_relationship: string | null;
    household_relationship: string | null;
    purok?: string | null;
    address_line?: string | null;
};

type FamilyDetails = FamilyRow;

type HistoryRecord = {
    id: number;
    family_id?: number;
    household_id?: number;
    resident_id?: number;
    relationship?: string | null;
    started_at: string | null;
    ended_at: string | null;
    family?: {
        id: number;
        family_code: string;
        family_name: string | null;
    } | null;
    household?: { id: number; household_code: string } | null;
    resident?: {
        id: number;
        resident_number?: string;
        first_name?: string;
        middle_name?: string | null;
        last_name?: string;
        suffix?: string | null;
    } | null;
};

type FamilyHistory = {
    family_household_history: HistoryRecord[];
    family_memberships: HistoryRecord[];
    household_memberships: HistoryRecord[];
};

type HouseholdOption = {
    id: number;
    code: string;
    head: string;
    purok: string | null;
    members_count: number;
    families?: Array<{
        id: number;
        family_code: string;
        family_name: string | null;
        archived_at: string | null;
    }>;
};

type ResidentOption = {
    id: number;
    resident_number?: string;
    full_name: string;
    purok?: string | null;
    household_id?: number | null;
    household_code?: string | null;
    family_id?: number | null;
    family_code?: string | null;
};

type Notice = { type: "success" | "error"; message: string } | null;
type FamilyStatus = "active" | "archived" | "all";
type ProfileCategory =
    "Members" | "RBIM" | "Family Profile" | "PDRA" | "History";

const CATEGORIES: ProfileCategory[] = [
    "Members",
    "RBIM",
    "Family Profile",
    "PDRA",
    "History",
];

const emptyPaginator = (): FamilyPaginator => ({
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

const familyDetailCache = new Map<
    number,
    { expiresAt: number; family: FamilyDetails }
>();

export function invalidateFamilyDetailCache(familyId?: number): void {
    if (familyId === undefined) {
        familyDetailCache.clear();
        return;
    }

    familyDetailCache.delete(familyId);
}

function csrfToken(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ""
    );
}

function errorMessage(payload: unknown, fallback: string): string {
    if (payload && typeof payload === "object") {
        const value = payload as {
            message?: unknown;
            errors?: Record<string, unknown>;
        };

        if (typeof value.message === "string" && value.message !== "") {
            return value.message;
        }

        for (const fieldErrors of Object.values(value.errors ?? {})) {
            if (
                Array.isArray(fieldErrors) &&
                typeof fieldErrors[0] === "string"
            ) {
                return fieldErrors[0];
            }
        }
    }

    return fallback;
}

type JsonRequestOptions = Omit<RequestInit, "headers"> & {
    headers?: Record<string, string>;
};

async function jsonRequest<T>(
    url: string,
    options: JsonRequestOptions = {},
): Promise<T> {
    const headers: Record<string, string> = {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
        "X-CSRF-TOKEN": csrfToken(),
        ...options.headers,
    };
    const response = await fetch(url, { ...options, headers });
    const payload: unknown = await response.json().catch(() => null);

    if (!response.ok) {
        throw new Error(
            errorMessage(payload, "The request could not be completed."),
        );
    }

    return payload as T;
}

function formatDate(value: string | null | undefined): string {
    if (!value) {
        return "—";
    }

    const parsed = new Date(value);

    return Number.isNaN(parsed.getTime()) ? "—" : parsed.toLocaleDateString();
}

function residentLabel(resident: {
    first_name?: string;
    middle_name?: string | null;
    last_name?: string;
    suffix?: string | null;
}): string {
    return [
        resident.first_name,
        resident.middle_name,
        resident.last_name,
        resident.suffix,
    ]
        .filter(Boolean)
        .join(" ");
}

function readResidentOptions(payload: unknown): ResidentOption[] {
    if (!payload || typeof payload !== "object") {
        return [];
    }

    const value = payload as { residents?: unknown; data?: unknown };
    const rows = Array.isArray(value.residents)
        ? value.residents
        : Array.isArray(value.data)
          ? value.data
          : [];

    return rows.filter((row): row is ResidentOption =>
        Boolean(
            row && typeof row === "object" && "id" in row && "full_name" in row,
        ),
    );
}

export function CommunityProfilePanel({
    stats,
    profilingSummary,
}: {
    stats?: CommunityProfileStats | null;
    profilingSummary?: ProfilingSummary | null;
}) {
    const cards = [
        {
            label: "Resident Records",
            value: stats?.official_resident_records,
            hint: "All permanent resident records",
        },
        {
            label: "Households",
            value: stats?.households,
            hint: "Registered household groups",
        },
        {
            label: "Active Families",
            value: stats?.families,
            hint: `${stats?.archived_families ?? 0} archived families`,
        },
        {
            label: "Active Residents",
            value: stats?.active_residents,
            hint: `${stats?.inactive_residents ?? 0} inactive records`,
        },
        {
            label: "Unassigned Residents",
            value: stats?.residents_without_household_assignments,
            hint: "No household assignment",
        },
        {
            label: "Without Families",
            value: stats?.residents_without_family_assignments,
            hint: "No current family assignment",
        },
    ];

    return (
        <>
            <div className="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                {cards.map((card) => (
                    <div
                        key={card.label}
                        className="border-line-soft rounded-xl border bg-white px-4 py-3"
                    >
                        <p className="text-ink-faint text-[10px] font-semibold tracking-wide uppercase">
                            {card.label}
                        </p>
                        <p className="text-ink-strong mt-1 text-xl font-semibold">
                            {card.value ?? "—"}
                        </p>
                        <p className="text-ink-muted mt-1 text-[11px]">
                            {card.hint}
                        </p>
                    </div>
                ))}
            </div>
            {profilingSummary && (
                <p className="text-ink-muted mb-6 text-xs">
                    Profiling: Complete{" "}
                    <span className="text-ink-strong font-semibold">
                        {profilingSummary.complete ?? "—"}
                    </span>
                    {" · "}Incomplete{" "}
                    <span className="text-ink-strong font-semibold">
                        {profilingSummary.incomplete ?? "—"}
                    </span>
                    {" · "}Not started{" "}
                    <span className="text-ink-strong font-semibold">
                        {profilingSummary.not_started ?? "—"}
                    </span>
                </p>
            )}
        </>
    );
}

type FamiliesTabProps = {
    puroks?: Array<{ id: number; name: string }>;
    selectedPurokId?: number | null;
    requestedFamilyId?: number | null;
    requestedFamilyEditId?: number | null;
    familyViewDismissToken?: number;
    onFamilyProfileHandled?: () => void;
    onFamilyProfileLoaded?: (family: FamilyDetails) => void;
    onOpenFamilyProfile?: (
        familyId: number,
        options?: { edit?: boolean },
    ) => void;
    onRegisterFamilyMember?: (family: FamilyDetails) => void;
    onOpenResident?: (residentId: number) => void;
    onOpenHousehold?: (householdId: number) => void;
    profileCrumbs?: ProfileCrumb[];
    onProfileBack?: () => void;
    onProfileClose?: () => void;
    profileBodyRef?: RefObject<HTMLDivElement | null>;
    onProfileScroll?: (scrollTop: number) => void;
    profilingAvailable?: boolean;
    onProfilingDirtyChange?: (dirty: boolean) => void;
    onOpenProfilingResidents?: (payload: ResidentListPayload) => void;
    cacheIdentity?: string;
    incomeAvailable?: boolean;
    incomeCanView?: boolean;
};

export function FamiliesTab({
    puroks = [],
    selectedPurokId = null,
    requestedFamilyId = null,
    requestedFamilyEditId = null,
    familyViewDismissToken = 0,
    onFamilyProfileHandled,
    onFamilyProfileLoaded,
    onOpenFamilyProfile,
    onRegisterFamilyMember,
    onOpenResident,
    onOpenHousehold,
    profileCrumbs,
    onProfileBack,
    onProfileClose,
    profileBodyRef,
    onProfileScroll,
    profilingAvailable = false,
    onProfilingDirtyChange,
    onOpenProfilingResidents,
    cacheIdentity = "",
    incomeAvailable = false,
    incomeCanView = false,
}: FamiliesTabProps) {
    const [paginator, setPaginator] = useState<FamilyPaginator>(emptyPaginator);
    const [search, setSearch] = useState("");
    const [appliedSearch, setAppliedSearch] = useState("");
    const [status, setStatus] = useState<FamilyStatus>("active");
    const [purokId, setPurokId] = useState(
        selectedPurokId === null ? "" : String(selectedPurokId),
    );
    const [page, setPage] = useState(1);
    const [refreshToken, setRefreshToken] = useState(0);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<Notice>(null);

    const [viewing, setViewing] = useState<FamilyDetails | null>(null);
    const [viewLoading, setViewLoading] = useState(false);
    const [viewError, setViewError] = useState<string | null>(null);
    const [category, setCategory] = useState<ProfileCategory>("Members");
    const [history, setHistory] = useState<FamilyHistory | null>(null);
    const [showCreate, setShowCreate] = useState(false);
    const [showEdit, setShowEdit] = useState(false);
    const [showAddMember, setShowAddMember] = useState(false);
    const [addMemberMode, setAddMemberMode] = useState<"choose" | "assign">("choose");
    const [showTransferMember, setShowTransferMember] = useState(false);
    const [showTransferHousehold, setShowTransferHousehold] = useState(false);
    const [confirmation, setConfirmation] = useState<
        "archive" | "restore" | null
    >(null);
    const [busy, setBusy] = useState(false);
    const [editingRelationshipId, setEditingRelationshipId] = useState<
        number | null
    >(null);
    const [relationshipValue, setRelationshipValue] = useState("");

    const [createForm, setCreateForm] = useState({
        household_id: "",
        family_name: "",
        head_resident_id: "",
    });
    const [editForm, setEditForm] = useState({
        family_name: "",
        head_resident_id: "",
    });
    const [addForm, setAddForm] = useState({
        resident_id: "",
        family_relationship: "",
    });
    const [transferForm, setTransferForm] = useState({
        resident_id: "",
        target_family_id: "",
        family_relationship: "",
        household_relationship: "",
    });
    const [householdTransferForm, setHouseholdTransferForm] = useState({
        target_household_id: "",
    });

    const [householdSearch, setHouseholdSearch] = useState("");
    const [householdMatches, setHouseholdMatches] = useState<HouseholdOption[]>(
        [],
    );
    const [headSearch, setHeadSearch] = useState("");
    const [headMatches, setHeadMatches] = useState<ResidentOption[]>([]);
    const [memberSearch, setMemberSearch] = useState("");
    const [memberMatches, setMemberMatches] = useState<ResidentOption[]>([]);
    const [familySearch, setFamilySearch] = useState("");
    const [familyMatches, setFamilyMatches] = useState<FamilyRow[]>([]);
    const [memberListSearch, setMemberListSearch] = useState("");
    const [memberListPage, setMemberListPage] = useState(1);
    const [memberList, setMemberList] = useState<FamilyMemberPaginator | null>(
        null,
    );
    const [memberListLoading, setMemberListLoading] = useState(false);
    const [memberListError, setMemberListError] = useState<string | null>(null);

    const handledRef = useRef(onFamilyProfileHandled);
    handledRef.current = onFamilyProfileHandled;
    const loadedRef = useRef(onFamilyProfileLoaded);
    loadedRef.current = onFamilyProfileLoaded;
    const dismissTokenRef = useRef(familyViewDismissToken);
    const familyDetailGeneration = useRef(0);
    const familyDetailAbort = useRef<AbortController | null>(null);
    const memberListGeneration = useRef(0);
    const memberListAbort = useRef<AbortController | null>(null);
    const requestedProfileId = requestedFamilyId ?? requestedFamilyEditId;

    async function fetchFamilyDetails(
        familyId: number,
        options?: { signal?: AbortSignal; force?: boolean },
    ): Promise<FamilyDetails> {
        const cached = familyDetailCache.get(familyId);
        if (!options?.force && cached && cached.expiresAt > Date.now()) {
            return cached.family;
        }

        const payload = await jsonRequest<{ family: FamilyDetails }>(
            `/admin/families/${familyId}`,
            { signal: options?.signal },
        );
        familyDetailCache.set(familyId, {
            expiresAt: Date.now() + 15000,
            family: payload.family,
        });
        return payload.family;
    }

    useEffect(() => {
        return () => {
            familyDetailGeneration.current++;
            familyDetailAbort.current?.abort();
            memberListGeneration.current++;
            memberListAbort.current?.abort();
        };
    }, []);

    useEffect(() => {
        setPurokId(selectedPurokId === null ? "" : String(selectedPurokId));
        setPage(1);
    }, [selectedPurokId]);

    useEffect(() => {
        const timer = window.setTimeout(() => {
            setAppliedSearch(search.trim());
            setPage(1);
        }, 300);

        return () => window.clearTimeout(timer);
    }, [search]);

    useEffect(() => {
        const controller = new AbortController();
        let active = true;
        const params = new URLSearchParams({
            status,
            q: appliedSearch,
            page: String(page),
            per_page: "15",
        });

        if (purokId !== "") {
            params.set("purok", purokId);
        }

        setLoading(true);
        setError(null);

        jsonRequest<FamilyPaginator>(`/admin/families?${params.toString()}`, {
            signal: controller.signal,
        })
            .then((payload) => {
                if (active) {
                    setPaginator(payload);
                }
            })
            .catch((requestError: unknown) => {
                if (active && !controller.signal.aborted) {
                    setError(
                        requestError instanceof Error
                            ? requestError.message
                            : "Unable to load families.",
                    );
                }
            })
            .finally(() => {
                if (active) {
                    setLoading(false);
                }
            });

        return () => {
            active = false;
            controller.abort();
        };
    }, [appliedSearch, page, purokId, refreshToken, status]);

    useEffect(() => {
        if (!showCreate && !showTransferHousehold) {
            setHouseholdMatches([]);
            return;
        }

        if (householdSearch.trim().length < 2) {
            setHouseholdMatches([]);
            return;
        }

        const controller = new AbortController();
        let active = true;

        jsonRequest<{ data: HouseholdOption[] }>(
            `/admin/residents/households/search?q=${encodeURIComponent(householdSearch.trim())}`,
            { signal: controller.signal },
        )
            .then((payload) => {
                if (active) {
                    setHouseholdMatches(
                        Array.isArray(payload.data) ? payload.data : [],
                    );
                }
            })
            .catch(() => {
                if (active) {
                    setHouseholdMatches([]);
                }
            });

        return () => {
            active = false;
            controller.abort();
        };
    }, [householdSearch, showCreate, showTransferHousehold]);

    useEffect(() => {
        if (!showCreate || headSearch.trim().length < 2) {
            setHeadMatches([]);
            return;
        }

        const controller = new AbortController();
        let active = true;

        jsonRequest<unknown>(
            `/admin/residents/search?q=${encodeURIComponent(headSearch.trim())}`,
            { signal: controller.signal },
        )
            .then((payload) => {
                if (active) {
                    setHeadMatches(readResidentOptions(payload));
                }
            })
            .catch(() => {
                if (active) {
                    setHeadMatches([]);
                }
            });

        return () => {
            active = false;
            controller.abort();
        };
    }, [headSearch, showCreate]);

    useEffect(() => {
        if (!showAddMember || memberSearch.trim().length < 2) {
            setMemberMatches([]);
            return;
        }

        const controller = new AbortController();
        let active = true;

        jsonRequest<unknown>(
            `/admin/residents/search?q=${encodeURIComponent(memberSearch.trim())}`,
            { signal: controller.signal },
        )
            .then((payload) => {
                if (active) {
                    setMemberMatches(readResidentOptions(payload));
                }
            })
            .catch(() => {
                if (active) {
                    setMemberMatches([]);
                }
            });

        return () => {
            active = false;
            controller.abort();
        };
    }, [memberSearch, showAddMember]);

    useEffect(() => {
        if (!showTransferMember || familySearch.trim().length < 2) {
            setFamilyMatches([]);
            return;
        }

        const controller = new AbortController();
        let active = true;

        jsonRequest<FamilyPaginator>(
            `/admin/families?status=active&q=${encodeURIComponent(familySearch.trim())}&per_page=15`,
            { signal: controller.signal },
        )
            .then((payload) => {
                if (active) {
                    setFamilyMatches(
                        Array.isArray(payload.data) ? payload.data : [],
                    );
                }
            })
            .catch(() => {
                if (active) {
                    setFamilyMatches([]);
                }
            });

        return () => {
            active = false;
            controller.abort();
        };
    }, [familySearch, showTransferMember]);

    useEffect(() => {
        if (requestedProfileId === null) {
            return;
        }

        familyDetailAbort.current?.abort();
        const controller = new AbortController();
        familyDetailAbort.current = controller;
        const generation = ++familyDetailGeneration.current;
        setViewLoading(true);
        setViewError(null);

        fetchFamilyDetails(requestedProfileId, { signal: controller.signal })
            .then((family) => {
                if (generation !== familyDetailGeneration.current) {
                    return;
                }
                setViewing(family);
                if (requestedFamilyEditId === requestedProfileId) {
                    setEditForm({
                        family_name: family.family_name ?? "",
                        head_resident_id: family.head
                            ? String(family.head.id)
                            : "",
                    });
                }
                loadedRef.current?.(family);
                setCategory("Members");
                setHistory(null);
                setShowEdit(requestedFamilyEditId === requestedProfileId);
            })
            .catch((requestError: unknown) => {
                if (generation !== familyDetailGeneration.current) {
                    return;
                }
                setViewError(
                    requestError instanceof Error
                        ? requestError.message
                        : "Unable to load this family.",
                );
            })
            .finally(() => {
                if (generation !== familyDetailGeneration.current) {
                    return;
                }
                setViewLoading(false);
                handledRef.current?.();
            });

        return () => {
            controller.abort();
        };
    }, [requestedFamilyEditId, requestedProfileId]);

    useEffect(() => {
        if (dismissTokenRef.current === familyViewDismissToken) {
            return;
        }
        dismissTokenRef.current = familyViewDismissToken;
        setViewing(null);
        setShowEdit(false);
        setShowAddMember(false); setAddMemberMode("choose");
        setShowTransferMember(false);
        setShowTransferHousehold(false);
        setConfirmation(null);
        setCategory("Members");
        setHistory(null);
    }, [familyViewDismissToken]);

    const loadFamily = async (
        familyId: number,
        options?: { force?: boolean },
    ) => {
        familyDetailAbort.current?.abort();
        const controller = new AbortController();
        familyDetailAbort.current = controller;
        const generation = ++familyDetailGeneration.current;
        setViewLoading(true);
        setViewError(null);

        try {
            const family = await fetchFamilyDetails(familyId, {
                signal: controller.signal,
                force: options?.force,
            });
            if (generation !== familyDetailGeneration.current) {
                return;
            }
            setViewing(family);
        } catch (requestError) {
            if (generation !== familyDetailGeneration.current) {
                return;
            }
            setViewError(
                requestError instanceof Error
                    ? requestError.message
                    : "Unable to load this family.",
            );
        } finally {
            if (generation === familyDetailGeneration.current) {
                setViewLoading(false);
            }
        }
    };

    useEffect(() => {
        setMemberListSearch("");
        setMemberListPage(1);
    }, [viewing?.id]);

    useEffect(() => {
        if (!viewing) {
            setMemberList(null);
            setMemberListLoading(false);
            setMemberListError(null);
            return;
        }

        memberListAbort.current?.abort();
        const controller = new AbortController();
        memberListAbort.current = controller;
        const generation = ++memberListGeneration.current;
        setMemberListLoading(true);
        setMemberListError(null);

        const timer = window.setTimeout(
            () => {
                const params = new URLSearchParams({
                    search: memberListSearch.trim(),
                    page: String(memberListPage),
                });

                jsonRequest<unknown>(
                    `/admin/families/${viewing.id}/members?${params.toString()}`,
                    { signal: controller.signal },
                )
                    .then((payload) => {
                        if (generation !== memberListGeneration.current) {
                            return;
                        }
                        const wrapper =
                            payload && typeof payload === "object"
                                ? (payload as Record<string, unknown>)
                                : {};
                        const source =
                            wrapper.data && typeof wrapper.data === "object"
                                ? (wrapper.data as Record<string, unknown>)
                                : wrapper;
                        const rows = Array.isArray(source.data)
                            ? source.data
                            : [];
                        const members: FamilyMember[] = rows.map((row) => {
                            const item =
                                row && typeof row === "object"
                                    ? (row as Record<string, unknown>)
                                    : {};
                            const existing = viewing.members.find(
                                (member) => member.id === item.id,
                            );
                            const relationship =
                                typeof item.relationship_to_head === "string"
                                    ? item.relationship_to_head
                                    : (existing?.family_relationship ?? null);
                            return {
                                id: Number(item.id),
                                full_name:
                                    typeof item.full_name === "string"
                                        ? item.full_name
                                        : (existing?.full_name ?? ""),
                                resident_number:
                                    typeof item.resident_number === "string"
                                        ? item.resident_number
                                        : (existing?.resident_number ?? ""),
                                family_id:
                                    typeof item.family_id === "number"
                                        ? item.family_id
                                        : viewing.id,
                                family_code:
                                    typeof item.family_code === "string"
                                        ? item.family_code
                                        : viewing.family_code,
                                family_name:
                                    typeof item.family_name === "string"
                                        ? item.family_name
                                        : viewing.family_name,
                                family_relationship: relationship,
                                household_relationship:
                                    existing?.household_relationship ?? null,
                                purok:
                                    typeof item.purok === "string"
                                        ? item.purok
                                        : null,
                                address_line:
                                    typeof item.address_line === "string"
                                        ? item.address_line
                                        : null,
                            };
                        });

                        const numberValue = (key: string, fallback: number) =>
                            typeof source[key] === "number"
                                ? Number(source[key])
                                : fallback;
                        setMemberList({
                            data: members,
                            current_page: numberValue(
                                "current_page",
                                memberListPage,
                            ),
                            last_page: numberValue("last_page", 1),
                            per_page: numberValue("per_page", 15),
                            total: numberValue("total", members.length),
                            from:
                                typeof source.from === "number"
                                    ? source.from
                                    : null,
                            to:
                                typeof source.to === "number"
                                    ? source.to
                                    : null,
                            prev_page_url:
                                typeof source.prev_page_url === "string"
                                    ? source.prev_page_url
                                    : null,
                            next_page_url:
                                typeof source.next_page_url === "string"
                                    ? source.next_page_url
                                    : null,
                        });
                    })
                    .catch((requestError: unknown) => {
                        if (generation !== memberListGeneration.current) {
                            return;
                        }
                        setMemberListError(
                            requestError instanceof Error
                                ? requestError.message
                                : "Unable to load family members.",
                        );
                    })
                    .finally(() => {
                        if (generation === memberListGeneration.current) {
                            setMemberListLoading(false);
                        }
                    });
            },
            memberListSearch.trim() ? 350 : 0,
        );

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [viewing?.id, memberListSearch, memberListPage, refreshToken]);

    const loadHistory = async (familyId: number) => {
        setViewLoading(true);
        setViewError(null);

        try {
            const payload = await jsonRequest<FamilyHistory>(
                `/admin/families/${familyId}/history`,
            );
            setHistory(payload);
        } catch (requestError) {
            setViewError(
                requestError instanceof Error
                    ? requestError.message
                    : "Unable to load family history.",
            );
        } finally {
            setViewLoading(false);
        }
    };

    const editFormDirty = () =>
        viewing !== null &&
        (editForm.family_name !== (viewing.family_name ?? "") ||
            editForm.head_resident_id !==
                (viewing.head ? String(viewing.head.id) : ""));

    const closeEdit = () => {
        if (editFormDirty() && !window.confirm("Discard unsaved changes?")) {
            return;
        }

        if (requestedFamilyEditId !== null && onProfileBack) {
            onProfileBack();
            return;
        }
        setShowEdit(false);
    };

    const openFamily = (familyId: number) => {
        if (onOpenFamilyProfile) {
            onOpenFamilyProfile(familyId);
            return;
        }

        setHistory(null);
        setCategory("Members");
        void loadFamily(familyId);
    };

    const mutate = async (
        url: string,
        method: "POST" | "PATCH" | "DELETE",
        body: unknown,
        successMessage: string,
    ): Promise<boolean> => {
        setBusy(true);
        setNotice(null);

        try {
            await jsonRequest(url, {
                method,
                headers:
                    body === undefined
                        ? {}
                        : { "Content-Type": "application/json" },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            invalidateProfilingCache();
            invalidateIncomeCache("all");
            invalidateFamilyDetailCache(viewing?.id);
            setNotice({ type: "success", message: successMessage });
            setRefreshToken((token) => token + 1);
            return true;
        } catch (requestError) {
            setNotice({
                type: "error",
                message:
                    requestError instanceof Error
                        ? requestError.message
                        : "The request could not be completed.",
            });
            return false;
        } finally {
            setBusy(false);
        }
    };

    const submitCreate = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const payload: Record<string, string | null> = {
            household_id: createForm.household_id,
            family_name: createForm.family_name || null,
        };

        if (createForm.head_resident_id !== "") {
            payload.head_resident_id = createForm.head_resident_id;
        }

        const created = await mutate(
            "/admin/families",
            "POST",
            payload,
            "Family created.",
        );

        if (created) {
            setShowCreate(false);
            setCreateForm({
                household_id: "",
                family_name: "",
                head_resident_id: "",
            });
            setHouseholdSearch("");
            setHeadSearch("");
        }
    };

    const submitEdit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (viewing === null) {
            return;
        }

        const updated = await mutate(
            `/admin/families/${viewing.id}`,
            "PATCH",
            {
                family_name: editForm.family_name || null,
                head_resident_id: editForm.head_resident_id || null,
            },
            "Family profile updated.",
        );

        if (updated) {
            if (requestedFamilyEditId !== null && onProfileBack) {
                onProfileBack();
            } else {
                setShowEdit(false);
                await loadFamily(viewing.id, { force: true });
            }
        }
    };

    const submitAddMember = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (viewing === null) {
            return;
        }

        const added = await mutate(
            `/admin/families/${viewing.id}/members`,
            "POST",
            {
                resident_id: Number(addForm.resident_id),
                family_relationship: addForm.family_relationship,
            },
            "Family member added.",
        );

        if (added) {
            setShowAddMember(false); setAddMemberMode("choose");
            setAddForm({ resident_id: "", family_relationship: "" });
            setMemberSearch("");
            await loadFamily(viewing.id, { force: true });
        }
    };

    const submitRelationship = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (viewing === null || editingRelationshipId === null) {
            return;
        }

        const updated = await mutate(
            `/admin/families/${viewing.id}/members/${editingRelationshipId}/relationship`,
            "PATCH",
            { family_relationship: relationshipValue },
            "Relationship updated.",
        );

        if (updated) {
            setEditingRelationshipId(null);
            setRelationshipValue("");
            await loadFamily(viewing.id, { force: true });
        }
    };

    const submitTransferMember = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (viewing === null) {
            return;
        }

        const transferred = await mutate(
            `/admin/families/${viewing.id}/members/${transferForm.resident_id}/transfer`,
            "POST",
            {
                target_family_id: Number(transferForm.target_family_id),
                family_relationship: transferForm.family_relationship,
                household_relationship: transferForm.household_relationship,
            },
            "Family member transferred.",
        );

        if (transferred) {
            setShowTransferMember(false);
            setTransferForm({
                resident_id: "",
                target_family_id: "",
                family_relationship: "",
                household_relationship: "",
            });
            setFamilySearch("");
            await loadFamily(viewing.id, { force: true });
        }
    };

    const submitHouseholdTransfer = async (
        event: FormEvent<HTMLFormElement>,
    ) => {
        event.preventDefault();
        if (viewing === null) {
            return;
        }

        const transferred = await mutate(
            `/admin/families/${viewing.id}/transfer-household`,
            "POST",
            {
                target_household_id: Number(
                    householdTransferForm.target_household_id,
                ),
            },
            "Family transferred to the selected household.",
        );

        if (transferred) {
            setShowTransferHousehold(false);
            setHouseholdTransferForm({ target_household_id: "" });
            setHouseholdSearch("");
            await loadFamily(viewing.id, { force: true });
        }
    };

    const submitConfirmation = async () => {
        if (viewing === null || confirmation === null) {
            return;
        }

        const completed = await mutate(
            `/admin/families/${viewing.id}/${confirmation}`,
            "POST",
            undefined,
            confirmation === "archive"
                ? "Family archived."
                : "Family restored.",
        );

        if (completed) {
            setConfirmation(null);
            await loadFamily(viewing.id, { force: true });
        }
    };

    const removeMember = async (member: FamilyMember) => {
        if (viewing === null) {
            return;
        }

        if (
            !window.confirm(
                `Remove ${member.full_name} from ${viewing.family_code}?`,
            )
        ) {
            return;
        }

        const removed = await mutate(
            `/admin/families/${viewing.id}/members/${member.id}`,
            "DELETE",
            undefined,
            "Family member removed.",
        );

        if (removed) {
            await loadFamily(viewing.id, { force: true });
        }
    };

    const selectCategory = (nextCategory: ProfileCategory) => {
        setCategory(nextCategory);
        if (
            nextCategory === "History" &&
            viewing !== null &&
            history === null
        ) {
            void loadHistory(viewing.id);
        }
    };

    const purokOptions = puroks.map((purok) => ({
        id: purok.id,
        name: purok.name,
    }));
    const headOptions = headMatches.filter(
        (resident) =>
            createForm.household_id === "" ||
            resident.household_id === null ||
            String(resident.household_id) === createForm.household_id,
    );
    const memberOptions = memberMatches.filter(
        (resident) =>
            (viewing === null ||
                resident.household_id === null ||
                resident.household_id === viewing.household_id) &&
            !viewing?.members.some((member) => member.id === resident.id),
    );
    const familyMemberRows: FamilyMember[] =
        memberList?.data ?? viewing?.members ?? [];

    return (
        <div className="space-y-4">
            <div className="border-line-soft flex flex-col gap-3 rounded-xl border bg-white px-4 py-3 lg:flex-row lg:items-center lg:justify-between">
                <div className="relative w-full lg:max-w-sm">
                    <Search className="text-ink-faint pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                    <input
                        type="search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search family code, name, household, or head..."
                        className="border-line-soft bg-surface text-ink placeholder:text-ink-faint focus:border-brand focus:ring-brand/20 h-9 w-full rounded-lg border pr-3 pl-9 text-sm outline-none focus:ring-2"
                    />
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <select
                        value={purokId}
                        onChange={(event) => {
                            setPurokId(event.target.value);
                            setPage(1);
                        }}
                        className="border-line-soft text-ink h-9 rounded-lg border bg-white px-3 text-xs"
                    >
                        <option value="">All Puroks</option>
                        {purokOptions.map((purok) => (
                            <option key={purok.id} value={purok.id}>
                                {purok.name}
                            </option>
                        ))}
                    </select>
                    <select
                        value={status}
                        onChange={(event) => {
                            setStatus(event.target.value as FamilyStatus);
                            setPage(1);
                        }}
                        className="border-line-soft text-ink h-9 rounded-lg border bg-white px-3 text-xs"
                    >
                        <option value="active">Active Families</option>
                        <option value="archived">Archived Families</option>
                        <option value="all">All Families</option>
                    </select>
                    <button
                        type="button"
                        onClick={() => {
                            setCreateForm({
                                household_id: "",
                                family_name: "",
                                head_resident_id: "",
                            });
                            setHouseholdSearch("");
                            setHeadSearch("");
                            setShowCreate(true);
                        }}
                        className="bg-brand hover:bg-brand/90 inline-flex h-9 items-center rounded-lg px-3.5 text-xs font-semibold text-white"
                    >
                        + Add Family
                    </button>
                </div>
            </div>

            {notice && (
                <div
                    className={`fixed top-4 right-4 z-[80] max-w-sm rounded-lg border px-4 py-3 text-xs shadow-lg ${
                        notice.type === "success"
                            ? "border-success/30 bg-white text-success"
                            : "border-red-200 bg-white text-red-700"
                    }`}
                >
                    {notice.message}
                </div>
            )}

            {error && (
                <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-xs text-red-700">
                    {error}
                </div>
            )}

            {viewLoading && !viewing && (
                <div className="text-ink-muted rounded-xl bg-white px-5 py-10 text-center text-sm">
                    Loading family profile...
                </div>
            )}

            {viewError && !viewing && (
                <div className="rounded-xl border border-red-200 bg-red-50 px-5 py-4 text-sm text-red-700">
                    {viewError}
                </div>
            )}

            <div className="overflow-hidden rounded-xl bg-white">
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[980px]">
                        <thead className="border-line-soft bg-surface border-b">
                            <tr>
                                <FamilyTableHead>Family ID</FamilyTableHead>
                                <FamilyTableHead>Family Name</FamilyTableHead>
                                <FamilyTableHead>Household ID</FamilyTableHead>
                                <FamilyTableHead>Purok</FamilyTableHead>
                                <FamilyTableHead>Head</FamilyTableHead>
                                <FamilyTableHead>Members</FamilyTableHead>
                                <FamilyTableHead>Status</FamilyTableHead>
                                <th className="text-ink-muted px-5 py-3 text-right text-sm font-medium">
                                    Action
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {paginator.data.map((family, index) => (
                                <tr
                                    key={family.id}
                                    className={
                                        index !== paginator.data.length - 1
                                            ? "border-line-soft hover:bg-canvas/60 border-b transition-colors"
                                            : "hover:bg-canvas/60 transition-colors"
                                    }
                                >
                                    <td className="px-5 py-4">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                openFamily(family.id)
                                            }
                                            className="text-brand font-mono text-xs font-semibold hover:underline"
                                        >
                                            {family.family_code}
                                        </button>
                                    </td>
                                    <td className="text-ink-strong px-5 py-4 text-sm font-medium">
                                        {family.family_name || "Unnamed Family"}
                                    </td>
                                    <td className="px-5 py-4">
                                        {family.household_id !== null &&
                                        onOpenHousehold ? (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onOpenHousehold(
                                                        family.household_id!,
                                                    )
                                                }
                                                className="text-ink-muted hover:text-brand font-mono text-xs hover:underline"
                                            >
                                                {family.household_code ??
                                                    "Unassigned"}
                                            </button>
                                        ) : (
                                            <span className="text-ink-muted text-sm">
                                                {family.household_code ??
                                                    "Unassigned"}
                                            </span>
                                        )}
                                    </td>
                                    <td className="text-ink-muted px-5 py-4 text-sm">
                                        {family.purok_name ?? "Unassigned"}
                                    </td>
                                    <td className="text-ink-muted px-5 py-4 text-sm">
                                        {family.head?.full_name ??
                                            "No head assigned"}
                                    </td>
                                    <td className="text-ink-muted px-5 py-4 text-sm">
                                        {family.members_count}
                                    </td>
                                    <td className="px-5 py-4">
                                        <span
                                            className={`inline-flex rounded-full px-3 py-1 text-xs font-medium ${
                                                family.archived_at
                                                    ? "bg-secondary text-ink-muted"
                                                    : "bg-success-soft text-success"
                                            }`}
                                        >
                                            {family.archived_at
                                                ? "Archived"
                                                : "Active"}
                                        </span>
                                    </td>
                                    <td className="px-5 py-4">
                                        <div className="flex justify-end gap-3">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    openFamily(family.id)
                                                }
                                                className="border-line text-ink-muted hover:bg-canvas rounded-lg border px-3 py-1.5 text-xs font-medium"
                                            >
                                                View
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setEditForm({
                                                        family_name:
                                                            family.family_name ??
                                                            "",
                                                        head_resident_id:
                                                            family.head === null
                                                                ? ""
                                                                : String(
                                                                      family
                                                                          .head
                                                                          .id,
                                                                  ),
                                                    });
                                                    if (onOpenFamilyProfile) {
                                                        onOpenFamilyProfile(
                                                            family.id,
                                                            { edit: true },
                                                        );
                                                    } else {
                                                        void loadFamily(
                                                            family.id,
                                                        ).then(() =>
                                                            setShowEdit(true),
                                                        );
                                                    }
                                                }}
                                                className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 text-xs font-medium"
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
                                        colSpan={8}
                                        className="px-5 py-12 text-center"
                                    >
                                        <p className="text-ink-muted text-sm font-medium">
                                            {loading
                                                ? "Loading families..."
                                                : "No families match this filter."}
                                        </p>
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
                <div className="border-line-soft flex items-center justify-between border-t px-5 py-3">
                    <p className="text-ink-muted text-xs">
                        {paginator.total} families
                    </p>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            disabled={page <= 1 || loading}
                            onClick={() =>
                                setPage((current) => Math.max(1, current - 1))
                            }
                            className="border-line text-ink rounded-lg border px-3 py-1.5 text-xs font-medium disabled:opacity-40"
                        >
                            Previous
                        </button>
                        <span className="text-ink-muted text-xs">
                            Page {paginator.current_page} of{" "}
                            {paginator.last_page}
                        </span>
                        <button
                            type="button"
                            disabled={page >= paginator.last_page || loading}
                            onClick={() =>
                                setPage((current) =>
                                    Math.min(paginator.last_page, current + 1),
                                )
                            }
                            className="border-line text-ink rounded-lg border px-3 py-1.5 text-xs font-medium disabled:opacity-40"
                        >
                            Next
                        </button>
                    </div>
                </div>
            </div>

            {showCreate && (
                <ModalContainer
                    title="Add Family"
                    description="Create a family within an existing household."
                    onClose={() => setShowCreate(false)}
                >
                    <form
                        onSubmit={submitCreate}
                        className="space-y-4 px-5 py-5 text-xs"
                    >
                        <Field label="Household" required>
                            <input
                                type="search"
                                value={householdSearch}
                                onChange={(event) => {
                                    setHouseholdSearch(event.target.value);
                                    setCreateForm((form) => ({
                                        ...form,
                                        household_id: "",
                                    }));
                                }}
                                placeholder="Search household code or head..."
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            />
                            {householdMatches.length > 0 && (
                                <div className="border-line-soft mt-1 max-h-36 overflow-y-auto rounded-lg border bg-white shadow-lg">
                                    {householdMatches.map((household) => (
                                        <button
                                            key={household.id}
                                            type="button"
                                            onClick={() => {
                                                setCreateForm((form) => ({
                                                    ...form,
                                                    household_id: String(
                                                        household.id,
                                                    ),
                                                }));
                                                setHouseholdSearch(
                                                    `${household.code} (${household.head})`,
                                                );
                                                setHouseholdMatches([]);
                                            }}
                                            className="hover:bg-canvas flex w-full items-center justify-between px-3 py-2 text-left"
                                        >
                                            <span className="text-brand font-mono font-medium">
                                                {household.code}
                                            </span>
                                            <span className="text-ink-muted">
                                                {household.head} ·{" "}
                                                {household.purok ??
                                                    "Unassigned"}
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            )}
                            {createForm.household_id === "" && (
                                <p className="mt-1 text-[11px] text-red-600">
                                    Select a household from the search results.
                                </p>
                            )}
                        </Field>

                        <Field label="Family Name">
                            <input
                                type="text"
                                value={createForm.family_name}
                                onChange={(event) =>
                                    setCreateForm((form) => ({
                                        ...form,
                                        family_name: event.target.value,
                                    }))
                                }
                                maxLength={100}
                                placeholder="Optional"
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                            />
                        </Field>

                        <Field label="Family Head">
                            <input
                                type="search"
                                value={headSearch}
                                onChange={(event) => {
                                    setHeadSearch(event.target.value);
                                    setCreateForm((form) => ({
                                        ...form,
                                        head_resident_id: "",
                                    }));
                                }}
                                placeholder="Search resident by name..."
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                            />
                            {headOptions.length > 0 && (
                                <div className="border-line-soft mt-1 max-h-36 overflow-y-auto rounded-lg border bg-white shadow-lg">
                                    {headOptions.map((resident) => (
                                        <button
                                            key={resident.id}
                                            type="button"
                                            onClick={() => {
                                                setCreateForm((form) => ({
                                                    ...form,
                                                    head_resident_id: String(
                                                        resident.id,
                                                    ),
                                                }));
                                                setHeadSearch(
                                                    resident.full_name,
                                                );
                                                setHeadMatches([]);
                                            }}
                                            className="hover:bg-canvas flex w-full items-center justify-between px-3 py-2 text-left"
                                        >
                                            <span className="text-ink-strong font-medium">
                                                {resident.full_name}
                                            </span>
                                            <span className="text-ink-muted">
                                                {resident.household_code ??
                                                    "Unassigned"}
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            )}
                            <p className="text-ink-muted mt-1 text-[11px]">
                                Optional. The head must already belong to the
                                selected household and have no current family.
                            </p>
                        </Field>

                        <div className="border-line-soft flex justify-end gap-2 border-t pt-3">
                            <button
                                type="button"
                                onClick={() => setShowCreate(false)}
                                className="border-line text-ink-muted rounded-lg border px-3 py-1.5"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    busy || createForm.household_id === ""
                                }
                                className="bg-brand rounded-lg px-3 py-1.5 font-medium text-white disabled:opacity-50"
                            >
                                {busy ? "Saving..." : "Create Family"}
                            </button>
                        </div>
                    </form>
                </ModalContainer>
            )}

            {viewing && !showEdit && (
                <ModalContainer
                    title={`Family ${viewing.family_code}`}
                    description={`${viewing.family_name || "Unnamed Family"} · ${viewing.purok_name ?? "Unassigned"}`}
                    onClose={onProfileClose ?? (() => setViewing(null))}
                    onBack={onProfileBack ?? (() => setViewing(null))}
                    crumbs={profileCrumbs ?? []}
                    wide
                >
                    <div className="border-line-soft border-b px-5 py-3">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="grid grid-cols-2 gap-x-4 gap-y-1 text-xs sm:grid-cols-3">
                                <div><span className="text-ink-faint uppercase tracking-wide text-[10px] font-semibold">Family</span><p className="font-medium text-ink-strong">{viewing.family_name || "Unnamed Family"}</p></div>
                                <div><span className="text-ink-faint uppercase tracking-wide text-[10px] font-semibold">Family Code</span><p className="font-medium text-ink-strong">{viewing.family_code}</p></div>
                                <div><span className="text-ink-faint uppercase tracking-wide text-[10px] font-semibold">Household</span><p className="font-medium text-ink-strong">{viewing.household_code ?? "Unassigned"}</p></div>
                                <div><span className="text-ink-faint uppercase tracking-wide text-[10px] font-semibold">Head</span><p className="font-medium text-ink-strong">{viewing.head?.full_name ?? "No head assigned"}</p></div>
                                <div><span className="text-ink-faint uppercase tracking-wide text-[10px] font-semibold">Total Members</span><p className="font-medium text-ink-strong">{viewing.members_count}</p></div>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <button type="button" onClick={() => setShowAddMember(true)} className="border-brand text-brand hover:bg-brand/5 rounded-lg border px-2.5 py-1 text-[11px] font-medium">Add Member</button>
                                <button type="button" onClick={() => { setEditForm({ family_name: viewing.family_name ?? "", head_resident_id: viewing.head?.id ? String(viewing.head.id) : "" }); setShowEdit(true); }} className="border-line text-ink hover:bg-canvas rounded-lg border px-2.5 py-1 text-[11px] font-medium">Edit Family</button>
                                <button type="button" onClick={() => { setHouseholdSearch(""); setHouseholdTransferForm({ target_household_id: "" }); setShowTransferHousehold(true); }} className="border-line text-ink hover:bg-canvas rounded-lg border px-2.5 py-1 text-[11px] font-medium">Transfer Family</button>
                            </div>
                        </div>
                    </div>
                    <div className="border-line-soft border-b px-5">
                        <div className="flex gap-1 overflow-x-auto py-2">
                            {CATEGORIES.map((item) => (
                                <button
                                    key={item}
                                    type="button"
                                    onClick={() => selectCategory(item)}
                                    className={`rounded-lg px-3 py-1.5 text-xs font-medium whitespace-nowrap ${
                                        category === item
                                            ? "bg-brand text-white"
                                            : "text-ink-muted hover:bg-canvas"
                                    }`}
                                >
                                    {item}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div
                        ref={profileBodyRef}
                        onScroll={(event) =>
                            onProfileScroll?.(event.currentTarget.scrollTop)
                        }
                        className="max-h-[65vh] overflow-y-auto px-5 py-5 text-xs"
                    >
                        {viewLoading && (
                            <p className="text-ink-muted">Loading...</p>
                        )}
                        {viewError && (
                            <p className="text-red-600">{viewError}</p>
                        )}

                        {!viewLoading && category === "Members" && (
                            <div className="space-y-4">
                                <IncomeSummary
                                    ownerType="family"
                                    ownerId={viewing.id}
                                    available={incomeAvailable}
                                    canView={incomeCanView}
                                />

                                <div className="border-line-soft overflow-hidden rounded-lg border">
                                    <div className="border-line-soft flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2">
                                        <div className="relative w-full sm:max-w-xs">
                                            <Search className="text-ink-faint pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2" />
                                            <input
                                                type="search"
                                                value={memberListSearch}
                                                onChange={(event) => {
                                                    setMemberListSearch(
                                                        event.target.value,
                                                    );
                                                    setMemberListPage(1);
                                                }}
                                                placeholder="Search resident number or name..."
                                                className="border-line-soft bg-surface text-ink placeholder:text-ink-faint focus:border-brand focus:ring-brand/20 h-8 w-full rounded-lg border pr-7 pl-8 text-xs outline-none focus:ring-2"
                                            />
                                            {memberListSearch !== "" && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setMemberListSearch("");
                                                        setMemberListPage(1);
                                                    }}
                                                    className="text-ink-muted absolute top-1/2 right-2 -translate-y-1/2 text-sm"
                                                    aria-label="Clear member search"
                                                >
                                                    ×
                                                </button>
                                            )}
                                        </div>
                                        <p className="text-ink-muted text-[11px]">
                                            Showing{" "}
                                            {memberList?.total ??
                                                familyMemberRows.length}{" "}
                                            of {viewing.members_count} members
                                        </p>
                                    </div>
                                    {memberListLoading && (
                                        <p className="text-ink-muted px-3 py-2 text-[11px]">
                                            Loading members...
                                        </p>
                                    )}
                                    {memberListError && (
                                        <p className="px-3 py-2 text-[11px] text-red-600">
                                            {memberListError}
                                        </p>
                                    )}
                                    <table className="w-full text-left">
                                        <thead className="border-line-soft bg-canvas text-ink-muted border-b font-semibold">
                                            <tr>
                                                <th className="px-3 py-2">
                                                    Member
                                                </th>
                                                <th className="px-3 py-2">
                                                    Resident ID
                                                </th>
                                                <th className="px-3 py-2">
                                                    Family ID
                                                </th>
                                                <th className="px-3 py-2">
                                                    Family Association
                                                </th>
                                                <th className="px-3 py-2">
                                                    Family Relationship
                                                </th>
                                                <th className="px-3 py-2">
                                                    Household Relationship
                                                </th>
                                                <th className="px-3 py-2 text-right">
                                                    Actions
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-line-soft divide-y">
                                            {familyMemberRows.map((member) => (
                                                <tr key={member.id}>
                                                    <td className="text-ink-strong px-3 py-2 font-medium">
                                                        {member.full_name}
                                                        {member.purok && (
                                                            <span className="text-ink-faint ml-1 text-[10px]">
                                                                ·{" "}
                                                                {member.purok}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 font-mono text-[11px]">
                                                        {onOpenResident ? (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    onOpenResident(
                                                                        member.id,
                                                                    )
                                                                }
                                                                className="text-brand hover:underline"
                                                            >
                                                                {
                                                                    member.resident_number
                                                                }
                                                            </button>
                                                        ) : (
                                                            <span className="text-ink-muted">
                                                                {
                                                                    member.resident_number
                                                                }
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 font-mono text-[11px]">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                onOpenFamilyProfile?.(
                                                                    member.family_id ??
                                                                        viewing.id,
                                                                )
                                                            }
                                                            className="text-brand hover:underline"
                                                        >
                                                            {member.family_code ??
                                                                viewing.family_code}
                                                        </button>
                                                    </td>
                                                    <td className="text-ink-muted px-3 py-2">
                                                        {member.family_name ??
                                                            viewing.family_name ??
                                                            "Current family"}
                                                    </td>
                                                    <td className="text-ink-muted px-3 py-2">
                                                        {editingRelationshipId ===
                                                        member.id ? (
                                                            <form
                                                                onSubmit={
                                                                    submitRelationship
                                                                }
                                                                className="flex items-center gap-2"
                                                            >
                                                                <input
                                                                    type="text"
                                                                    value={
                                                                        relationshipValue
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setRelationshipValue(
                                                                            event
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                    className="border-line w-32 rounded border px-2 py-1 text-xs"
                                                                    required
                                                                />
                                                                <button
                                                                    type="submit"
                                                                    disabled={
                                                                        busy
                                                                    }
                                                                    className="text-brand font-medium hover:underline"
                                                                >
                                                                    Save
                                                                </button>
                                                            </form>
                                                        ) : (
                                                            (member.family_relationship ??
                                                            "—")
                                                        )}
                                                    </td>
                                                    <td className="text-ink-muted px-3 py-2">
                                                        {member.household_relationship ??
                                                            "—"}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <div className="flex justify-end gap-2">
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setEditingRelationshipId(
                                                                        member.id,
                                                                    );
                                                                    setRelationshipValue(
                                                                        member.family_relationship ??
                                                                            "",
                                                                    );
                                                                }}
                                                                className="text-ink-muted font-medium hover:underline"
                                                            >
                                                                Relationship
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    void removeMember(
                                                                        member,
                                                                    )
                                                                }
                                                                className="font-medium text-red-600 hover:underline"
                                                            >
                                                                Remove
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))}
                                            {familyMemberRows.length === 0 && (
                                                <tr>
                                                    <td
                                                        colSpan={7}
                                                        className="text-ink-faint px-3 py-6 text-center"
                                                    >
                                                        {memberListLoading
                                                            ? "Loading members..."
                                                            : memberListError
                                                              ? "Members could not be loaded."
                                                              : "No current members."}
                                                    </td>
                                                </tr>
                                            )}
                                        </tbody>
                                    </table>
                                    {(memberList?.last_page ?? 1) > 1 && (
                                        <div className="border-line-soft text-ink-muted flex items-center justify-between border-t px-3 py-2 text-[11px]">
                                            <button
                                                type="button"
                                                disabled={
                                                    memberListPage <= 1 ||
                                                    memberListLoading
                                                }
                                                onClick={() =>
                                                    setMemberListPage((page) =>
                                                        Math.max(1, page - 1),
                                                    )
                                                }
                                                className="border-line rounded border px-2 py-1 disabled:opacity-40"
                                            >
                                                Previous
                                            </button>
                                            <span>
                                                Page {memberListPage} of{" "}
                                                {memberList?.last_page ?? 1}
                                            </span>
                                            <button
                                                type="button"
                                                disabled={
                                                    memberListPage >=
                                                        (memberList?.last_page ??
                                                            1) ||
                                                    memberListLoading
                                                }
                                                onClick={() =>
                                                    setMemberListPage((page) =>
                                                        Math.min(
                                                            memberList?.last_page ??
                                                                1,
                                                            page + 1,
                                                        ),
                                                    )
                                                }
                                                className="border-line rounded border px-2 py-1 disabled:opacity-40"
                                            >
                                                Next
                                            </button>
                                        </div>
                                    )}
                                </div>

                                <div className="border-line-soft flex flex-wrap gap-2 border-t pt-4">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setEditForm({
                                                family_name:
                                                    viewing.family_name ?? "",
                                                head_resident_id:
                                                    viewing.head === null
                                                        ? ""
                                                        : String(
                                                              viewing.head.id,
                                                          ),
                                            });
                                            setShowEdit(true);
                                        }}
                                        className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 font-medium"
                                    >
                                        Edit Profile
                                    </button>
                                    {viewing.archived_at === null && (
                                        <>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setAddForm({
                                                        resident_id: "",
                                                        family_relationship: "",
                                                    });
                                                    setMemberSearch("");
                                                    setShowAddMember(true);
                                                }}
                                                className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 font-medium"
                                            >
                                                Add Existing Resident
                                            </button>
                                            {onRegisterFamilyMember && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onRegisterFamilyMember(
                                                            viewing,
                                                        )
                                                    }
                                                    className="border-brand text-brand hover:bg-brand/5 rounded-lg border px-3 py-1.5 font-medium"
                                                >
                                                    Register New Family Member
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setTransferForm((form) => ({
                                                        ...form,
                                                        resident_id: "",
                                                    }));
                                                    setShowTransferMember(true);
                                                }}
                                                disabled={
                                                    viewing.members.length === 0
                                                }
                                                className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 font-medium disabled:opacity-40"
                                            >
                                                Transfer Member
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowTransferHousehold(
                                                        true,
                                                    )
                                                }
                                                className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 font-medium"
                                            >
                                                Transfer Household
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setConfirmation("archive")
                                                }
                                                disabled={
                                                    viewing.members_count > 0
                                                }
                                                className="rounded-lg border border-red-200 px-3 py-1.5 font-medium text-red-600 hover:bg-red-50 disabled:opacity-40"
                                            >
                                                Archive
                                            </button>
                                        </>
                                    )}
                                    {viewing.archived_at !== null && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setConfirmation("restore")
                                            }
                                            className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 font-medium"
                                        >
                                            Restore
                                        </button>
                                    )}
                                    {viewing.household_id !== null &&
                                        onOpenHousehold && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onOpenHousehold(
                                                        viewing.household_id!,
                                                    )
                                                }
                                                className="border-line text-ink hover:bg-canvas rounded-lg border px-3 py-1.5 font-medium"
                                            >
                                                Open Household
                                            </button>
                                        )}
                                </div>
                            </div>
                        )}

                        {!viewLoading && category === "RBIM" && (
                            <div className="space-y-4">
                                <RbimMemberSummary
                                    ownerType="family"
                                    ownerId={viewing.id}
                                    cacheIdentity={`${cacheIdentity}|rbim|${refreshToken}`}
                                    onOpenResident={onOpenResident}
                                />
                                <ProfilingEditor
                                    ownerType="family"
                                    ownerId={viewing.id}
                                    available={profilingAvailable}
                                    cacheIdentity={cacheIdentity}
                                    initialTab="rbim"
                                    onDirtyChange={onProfilingDirtyChange}
                                    onOpenResidentList={
                                        onOpenProfilingResidents
                                    }
                                    onNavigate={(targetType, targetId) => {
                                        if (targetType === "household") {
                                            onOpenHousehold?.(targetId);
                                        } else if (targetType === "resident") {
                                            onOpenResident?.(targetId);
                                        } else {
                                            onOpenFamilyProfile?.(targetId);
                                        }
                                    }}
                                    onSaved={() =>
                                        setRefreshToken((token) => token + 1)
                                    }
                                />
                            </div>
                        )}
                        {!viewLoading &&
                            (category === "Family Profile" ||
                                category === "PDRA") && (
                                <ProfilingEditor
                                    ownerType="family"
                                    ownerId={viewing.id}
                                    available={profilingAvailable}
                                    cacheIdentity={cacheIdentity}
                                    initialTab={
                                        category === "Family Profile"
                                            ? "family_profile"
                                            : "pdra"
                                    }
                                    onDirtyChange={onProfilingDirtyChange}
                                    onOpenResidentList={
                                        onOpenProfilingResidents
                                    }
                                    onNavigate={(targetType, targetId) => {
                                        if (targetType === "household") {
                                            onOpenHousehold?.(targetId);
                                        } else if (targetType === "resident") {
                                            onOpenResident?.(targetId);
                                        } else {
                                            onOpenFamilyProfile?.(targetId);
                                        }
                                    }}
                                    onSaved={() =>
                                        setRefreshToken((token) => token + 1)
                                    }
                                />
                            )}

                        {!viewLoading && category === "History" && (
                            <HistoryPanel history={history} />
                        )}
                    </div>
                </ModalContainer>
            )}

            {viewing && showEdit && (
                <ModalContainer
                    title={`Edit Family — ${viewing.family_code}`}
                    description="Update the family name or current head."
                    onClose={closeEdit}
                    onBack={
                        requestedFamilyEditId !== null
                            ? (onProfileBack ?? closeEdit)
                            : undefined
                    }
                    crumbs={
                        requestedFamilyEditId !== null
                            ? (profileCrumbs ?? [])
                            : []
                    }
                >
                    <form
                        onSubmit={submitEdit}
                        className="space-y-4 px-5 py-5 text-xs"
                    >
                        <Field label="Family Name">
                            <input
                                type="text"
                                value={editForm.family_name}
                                onChange={(event) =>
                                    setEditForm((form) => ({
                                        ...form,
                                        family_name: event.target.value,
                                    }))
                                }
                                maxLength={100}
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                            />
                        </Field>
                        <Field label="Family Head">
                            <select
                                value={editForm.head_resident_id}
                                onChange={(event) =>
                                    setEditForm((form) => ({
                                        ...form,
                                        head_resident_id: event.target.value,
                                    }))
                                }
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                            >
                                <option value="">No head assigned</option>
                                {viewing.members.map((member) => (
                                    <option key={member.id} value={member.id}>
                                        {member.full_name}
                                    </option>
                                ))}
                            </select>
                        </Field>
                        <div className="border-line-soft flex justify-end gap-2 border-t pt-3">
                            <button
                                type="button"
                                onClick={closeEdit}
                                className="border-line text-ink-muted rounded-lg border px-3 py-1.5"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={busy}
                                className="bg-brand rounded-lg px-3 py-1.5 font-medium text-white disabled:opacity-50"
                            >
                                {busy ? "Saving..." : "Save Changes"}
                            </button>
                        </div>
                    </form>

                    <div className="border-line-soft border-t px-5 py-5">
                        <ProfilingEditor
                            ownerType="family"
                            ownerId={viewing.id}
                            available={profilingAvailable}
                            cacheIdentity={cacheIdentity}
                            onDirtyChange={onProfilingDirtyChange}
                            onOpenResidentList={onOpenProfilingResidents}
                            onNavigate={(targetType, targetId) => {
                                if (targetType === "household") {
                                    onOpenHousehold?.(targetId);
                                } else if (targetType === "resident") {
                                    onOpenResident?.(targetId);
                                } else {
                                    onOpenFamilyProfile?.(targetId);
                                }
                            }}
                            onSaved={() =>
                                setRefreshToken((token) => token + 1)
                            }
                        />
                    </div>
                </ModalContainer>
            )}

            {viewing && showAddMember && (
                <ModalContainer
                    title={`Add Member — ${viewing.family_code}`}
                    description="Register a new resident or assign an existing resident to this family."
                    overlayClassName="z-[60]"
                    onClose={() => { setShowAddMember(false); setAddMemberMode("choose"); }}
                >
                    {addMemberMode === "choose" ? (
                        <div className="grid gap-3 px-5 py-5 text-xs sm:grid-cols-2">
                            <button type="button" onClick={() => { setShowAddMember(false); setAddMemberMode("choose"); onRegisterFamilyMember?.(viewing); }} className="border-line-soft hover:bg-canvas rounded-lg border p-4 text-left">
                                <p className="text-ink-strong font-semibold">Register New Resident</p>
                                <p className="text-ink-muted mt-1">Create a new resident record preselected for this household and family.</p>
                            </button>
                            <button type="button" onClick={() => setAddMemberMode("assign")} className="border-line-soft hover:bg-canvas rounded-lg border p-4 text-left">
                                <p className="text-ink-strong font-semibold">Assign Existing Resident</p>
                                <p className="text-ink-muted mt-1">Search an existing resident and assign them to this family.</p>
                            </button>
                        </div>
                    ) : (
                    <form
                        onSubmit={submitAddMember}
                        className="space-y-4 px-5 py-5 text-xs"
                    >
                        <Field label="Resident" required>
                            <input
                                type="search"
                                value={memberSearch}
                                onChange={(event) => {
                                    setMemberSearch(event.target.value);
                                    setAddForm((form) => ({
                                        ...form,
                                        resident_id: "",
                                    }));
                                }}
                                placeholder="Search resident by name..."
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            />
                            {memberOptions.length > 0 && (
                                <div className="border-line-soft mt-1 max-h-36 overflow-y-auto rounded-lg border bg-white shadow-lg">
                                    {memberOptions.map((resident) => (
                                        <button
                                            key={resident.id}
                                            type="button"
                                            onClick={() => {
                                                setAddForm((form) => ({
                                                    ...form,
                                                    resident_id: String(
                                                        resident.id,
                                                    ),
                                                }));
                                                setMemberSearch(
                                                    resident.full_name,
                                                );
                                                setMemberMatches([]);
                                            }}
                                            className="hover:bg-canvas flex w-full items-center justify-between px-3 py-2 text-left"
                                        >
                                            <span className="text-ink-strong font-medium">
                                                {resident.full_name}
                                            </span>
                                            <span className="text-ink-muted">
                                                {resident.household_code ??
                                                    "Unassigned"}
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            )}
                            {viewing.household_id === null && (
                                <p className="mt-1 text-[11px] text-red-600">
                                    This family has no household, so no resident
                                    can be added yet.
                                </p>
                            )}
                        </Field>
                        <Field label="Family Relationship" required>
                            <input
                                type="text"
                                value={addForm.family_relationship}
                                onChange={(event) =>
                                    setAddForm((form) => ({
                                        ...form,
                                        family_relationship: event.target.value,
                                    }))
                                }
                                placeholder="e.g. Spouse, Child"
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            />
                        </Field>
                        <div className="border-line-soft flex justify-end gap-2 border-t pt-3">
                            <button
                                type="button"
                                onClick={() => setAddMemberMode("choose")}
                                className="border-line text-ink-muted rounded-lg border px-3 py-1.5"
                            >
                                Back
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    busy ||
                                    addForm.resident_id === "" ||
                                    viewing.household_id === null
                                }
                                className="bg-brand rounded-lg px-3 py-1.5 font-medium text-white disabled:opacity-50"
                            >
                                {busy ? "Adding..." : "Assign Resident"}
                            </button>
                        </div>
                    </form>
                    )}
                </ModalContainer>
            )}

            {viewing && showTransferMember && (
                <ModalContainer
                    title={`Transfer Member — ${viewing.family_code}`}
                    description="Move one member to another active family."
                    onClose={() => setShowTransferMember(false)}
                >
                    <form
                        onSubmit={submitTransferMember}
                        className="space-y-4 px-5 py-5 text-xs"
                    >
                        <Field label="Member" required>
                            <select
                                value={transferForm.resident_id}
                                onChange={(event) =>
                                    setTransferForm((form) => ({
                                        ...form,
                                        resident_id: event.target.value,
                                    }))
                                }
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            >
                                <option value="">Select member</option>
                                {viewing.members.map((member) => (
                                    <option key={member.id} value={member.id}>
                                        {member.full_name}
                                    </option>
                                ))}
                            </select>
                        </Field>
                        <Field label="Target Family" required>
                            <input
                                type="search"
                                value={familySearch}
                                onChange={(event) => {
                                    setFamilySearch(event.target.value);
                                    setTransferForm((form) => ({
                                        ...form,
                                        target_family_id: "",
                                    }));
                                }}
                                placeholder="Search family code or name..."
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            />
                            {familyMatches.length > 0 && (
                                <div className="border-line-soft mt-1 max-h-36 overflow-y-auto rounded-lg border bg-white shadow-lg">
                                    {familyMatches
                                        .filter(
                                            (family) =>
                                                family.id !== viewing.id,
                                        )
                                        .map((family) => (
                                            <button
                                                key={family.id}
                                                type="button"
                                                onClick={() => {
                                                    setTransferForm((form) => ({
                                                        ...form,
                                                        target_family_id:
                                                            String(family.id),
                                                    }));
                                                    setFamilySearch(
                                                        `${family.family_code} ${family.family_name ?? ""}`.trim(),
                                                    );
                                                    setFamilyMatches([]);
                                                }}
                                                className="hover:bg-canvas flex w-full items-center justify-between px-3 py-2 text-left"
                                            >
                                                <span className="text-brand font-mono font-medium">
                                                    {family.family_code}
                                                </span>
                                                <span className="text-ink-muted">
                                                    {family.family_name ??
                                                        "Unnamed Family"}
                                                </span>
                                            </button>
                                        ))}
                                </div>
                            )}
                        </Field>
                        <Field label="Relationship in Target Family" required>
                            <input
                                type="text"
                                value={transferForm.family_relationship}
                                onChange={(event) =>
                                    setTransferForm((form) => ({
                                        ...form,
                                        family_relationship: event.target.value,
                                    }))
                                }
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            />
                        </Field>
                        <Field
                            label="Relationship in Target Household"
                            required
                        >
                            <input
                                type="text"
                                value={transferForm.household_relationship}
                                onChange={(event) =>
                                    setTransferForm((form) => ({
                                        ...form,
                                        household_relationship:
                                            event.target.value,
                                    }))
                                }
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            />
                        </Field>
                        <div className="border-line-soft flex justify-end gap-2 border-t pt-3">
                            <button
                                type="button"
                                onClick={() => setShowTransferMember(false)}
                                className="border-line text-ink-muted rounded-lg border px-3 py-1.5"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    busy ||
                                    transferForm.resident_id === "" ||
                                    transferForm.target_family_id === ""
                                }
                                className="bg-brand rounded-lg px-3 py-1.5 font-medium text-white disabled:opacity-50"
                            >
                                {busy ? "Transferring..." : "Confirm Transfer"}
                            </button>
                        </div>
                    </form>
                </ModalContainer>
            )}

            {viewing && showTransferHousehold && (
                <ModalContainer
                    title={`Transfer Household — ${viewing.family_code}`}
                    description="Move the family and its current members to another household."
                    onClose={() => setShowTransferHousehold(false)}
                >
                    <form
                        onSubmit={submitHouseholdTransfer}
                        className="space-y-4 px-5 py-5 text-xs"
                    >
                        <Field label="Target Household" required>
                            <input
                                type="search"
                                value={householdSearch}
                                onChange={(event) => {
                                    setHouseholdSearch(event.target.value);
                                    setHouseholdTransferForm({
                                        target_household_id: "",
                                    });
                                }}
                                placeholder="Search household code or head..."
                                className="border-line w-full rounded-lg border px-3 py-2 text-xs"
                                required
                            />
                            {householdMatches.length > 0 && (
                                <div className="border-line-soft mt-1 max-h-36 overflow-y-auto rounded-lg border bg-white shadow-lg">
                                    {householdMatches
                                        .filter(
                                            (household) =>
                                                household.id !==
                                                viewing.household_id,
                                        )
                                        .map((household) => (
                                            <button
                                                key={household.id}
                                                type="button"
                                                onClick={() => {
                                                    setHouseholdTransferForm({
                                                        target_household_id:
                                                            String(
                                                                household.id,
                                                            ),
                                                    });
                                                    setHouseholdSearch(
                                                        `${household.code} (${household.head})`,
                                                    );
                                                    setHouseholdMatches([]);
                                                }}
                                                className="hover:bg-canvas flex w-full items-center justify-between px-3 py-2 text-left"
                                            >
                                                <span className="text-brand font-mono font-medium">
                                                    {household.code}
                                                </span>
                                                <span className="text-ink-muted">
                                                    {household.head} ·{" "}
                                                    {household.purok ??
                                                        "Unassigned"}
                                                </span>
                                            </button>
                                        ))}
                                </div>
                            )}
                        </Field>
                        <div className="border-line-soft flex justify-end gap-2 border-t pt-3">
                            <button
                                type="button"
                                onClick={() => setShowTransferHousehold(false)}
                                className="border-line text-ink-muted rounded-lg border px-3 py-1.5"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    busy ||
                                    householdTransferForm.target_household_id ===
                                        ""
                                }
                                className="bg-brand rounded-lg px-3 py-1.5 font-medium text-white disabled:opacity-50"
                            >
                                {busy ? "Transferring..." : "Confirm Transfer"}
                            </button>
                        </div>
                    </form>
                </ModalContainer>
            )}

            {viewing && confirmation !== null && (
                <ModalContainer
                    title={
                        confirmation === "archive"
                            ? `Archive ${viewing.family_code}`
                            : `Restore ${viewing.family_code}`
                    }
                    description={
                        confirmation === "archive"
                            ? "Archive this family after all current members are removed."
                            : "Return this family to the active list."
                    }
                    onClose={() => setConfirmation(null)}
                >
                    <div className="text-ink-muted px-5 py-5 text-xs">
                        <p>
                            {confirmation === "archive"
                                ? "The family code remains reserved and cannot be reused."
                                : "The family will be available for new assignments again."}
                        </p>
                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setConfirmation(null)}
                                className="border-line text-ink-muted rounded-lg border px-3 py-1.5"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                onClick={() => void submitConfirmation()}
                                disabled={busy}
                                className="bg-brand rounded-lg px-3 py-1.5 font-medium text-white disabled:opacity-50"
                            >
                                {busy
                                    ? "Working..."
                                    : confirmation === "archive"
                                      ? "Archive Family"
                                      : "Restore Family"}
                            </button>
                        </div>
                    </div>
                </ModalContainer>
            )}
        </div>
    );
}

function FamilyTableHead({ children }: { children: ReactNode }) {
    return (
        <th className="text-ink-muted px-5 py-3 text-left text-sm font-medium">
            {children}
        </th>
    );
}

function Field({
    label,
    required = false,
    children,
}: {
    label: string;
    required?: boolean;
    children: ReactNode;
}) {
    return (
        <label className="block">
            <span className="text-ink mb-1 block font-semibold">
                {label}
                {required ? " *" : ""}
            </span>
            {children}
        </label>
    );
}

function ProfileInfo({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <p className="text-ink-faint text-[10px] font-semibold tracking-wide uppercase">
                {label}
            </p>
            <p className="text-ink-strong mt-1 font-medium break-words">
                {value}
            </p>
        </div>
    );
}

function HistoryPanel({ history }: { history: FamilyHistory | null }) {
    if (history === null) {
        return <p className="text-ink-muted">Loading history...</p>;
    }

    const groups = [
        {
            title: "Family / Household History",
            rows: history.family_household_history,
            value: (row: HistoryRecord) =>
                `${row.household?.household_code ?? `#${row.household_id ?? "—"}`} · ${formatDate(row.started_at)} to ${row.ended_at ? formatDate(row.ended_at) : "present"}`,
        },
        {
            title: "Family Memberships",
            rows: history.family_memberships,
            value: (row: HistoryRecord) =>
                `${residentLabel(row.resident ?? {})} · ${row.relationship ?? "No relationship"} · ${formatDate(row.started_at)} to ${row.ended_at ? formatDate(row.ended_at) : "present"}`,
        },
        {
            title: "Household Memberships",
            rows: history.household_memberships,
            value: (row: HistoryRecord) =>
                `${residentLabel(row.resident ?? {})} · ${row.relationship ?? "No relationship"} · ${formatDate(row.started_at)} to ${row.ended_at ? formatDate(row.ended_at) : "present"}`,
        },
    ];

    return (
        <div className="space-y-4">
            {groups.map((group) => (
                <div key={group.title}>
                    <p className="text-ink-faint mb-2 text-[10px] font-semibold tracking-wide uppercase">
                        {group.title}
                    </p>
                    <div className="border-line-soft bg-canvas space-y-1 rounded-lg border p-3">
                        {group.rows.map((row) => (
                            <p key={row.id} className="text-ink-muted text-xs">
                                {group.value(row)}
                            </p>
                        ))}
                        {group.rows.length === 0 && (
                            <p className="text-ink-faint text-xs">
                                No records.
                            </p>
                        )}
                    </div>
                </div>
            ))}
        </div>
    );
}

function ModalContainer({
    title,
    description,
    onClose,
    onBack,
    crumbs = [],
    wide = false,
    overlayClassName = "z-50",
    children,
}: {
    title: string;
    description: string;
    onClose: () => void;
    onBack?: () => void;
    crumbs?: ProfileCrumb[];
    wide?: boolean;
    overlayClassName?: string;
    children: ReactNode;
}) {
    const titleId = useId();
    const descriptionId = useId();

    useEffect(() => {
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === "Escape") {
                onClose();
            }
        };
        window.addEventListener("keydown", handleKeyDown);
        return () => window.removeEventListener("keydown", handleKeyDown);
    }, [onClose]);

    return (
        <div className={`fixed inset-0 ${overlayClassName} flex items-center justify-center overflow-y-auto bg-black/40 p-4`}>
            <div
                role="dialog"
                aria-modal="true"
                aria-label={onBack ? title : undefined}
                aria-labelledby={onBack ? undefined : titleId}
                aria-describedby={onBack ? undefined : descriptionId}
                className={`my-auto flex max-h-[calc(100dvh-2rem)] w-full flex-col overflow-hidden rounded-xl bg-white shadow-xl ${wide ? "max-w-4xl" : "max-w-lg"}`}
            >
                {onBack ? (
                    <ProfileModalHeader
                        title={title}
                        description={description}
                        crumbs={crumbs}
                        onBack={onBack}
                        onClose={onClose}
                    />
                ) : (
                    <div className="border-line-soft flex shrink-0 items-center justify-between border-b px-5 py-4">
                        <div>
                            <h2
                                id={titleId}
                                className="text-ink-strong text-lg font-semibold"
                            >
                                {title}
                            </h2>
                            <p
                                id={descriptionId}
                                className="text-ink-muted mt-1 text-xs"
                            >
                                {description}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            className="text-ink-muted hover:bg-secondary flex size-8 items-center justify-center rounded-full"
                            aria-label="Close"
                        >
                            ×
                        </button>
                    </div>
                )}
                <div className="min-h-0 overflow-y-auto">{children}</div>
            </div>
        </div>
    );
}
