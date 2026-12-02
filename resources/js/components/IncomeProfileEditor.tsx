import { useEffect, useRef, useState } from 'react';

export type IncomeOwnerType = 'resident' | 'family' | 'household';

export type IncomeStatus =
    | 'Recorded'
    | 'No Income'
    | 'Unknown'
    | 'Not Recorded'
    | 'Not Applicable'
    | 'Prefer Not to Answer'
    | (string & {});

export type IncomeOption = {
    value: string;
    label: string;
    is_other?: boolean;
    is_none?: boolean;
};

export type IncomeProfileOptions = {
    sources: IncomeOption[] | string[];
    other_source: string;
    frequencies: IncomeOption[] | string[];
    frequency_labels: Record<string, string>;
    statuses: string[];
    status_labels: Record<string, string>;
};

export type IncomeProfile = {
    sources?: string[] | null;
    other_text?: string | null;
    amount?: number | string | null;
    bracket?: string | null;
    frequency?: string | null;
    reporting_period?: string | null;
    status?: string | null;
    is_shared_income?: boolean | null;
    shared_income_owner_resident_id?: number | string | null;
};

export type IncomeCalculation = {
    [key: string]: unknown;
};

export type IncomePermissions = {
    collection_enabled?: boolean;
    can_view?: boolean;
    can_edit?: boolean;
    can_view_aggregate?: boolean;
};

export type IncomeRelatedProfession = {
    available?: boolean;
    recorded?: boolean;
    employment?: string | null;
    occupation?: string | null;
    specification?: string | null;
};

export type IncomeProfilePayload = {
    resident_id: number;
    profile: IncomeProfile | null;
    options: IncomeProfileOptions;
    calculation: IncomeCalculation;
    related?: {
        profession?: IncomeRelatedProfession | null;
    } | null;
    permissions: IncomePermissions;
};

export type IncomeSavePayload = {
    resident_id: number;
    sources: string[];
    amount: string | null;
    bracket: string | null;
    frequency: string | null;
    reporting_period: string | null;
    status: IncomeStatus;
    other_text: string | null;
    is_shared_income: boolean;
    shared_income_owner_resident_id: number | null;
};

export type IncomeSummaryCountValue =
    | number
    | string
    | null
    | undefined
    | Record<string, number | string | null | undefined>;

export type IncomeSummaryCounts = Record<string, IncomeSummaryCountValue>;

export type IncomeSummaryPayload = {
    combined_monthly_income?: number | string | null;
    applicable_shared_income?: number | string | null;
    recipient_count?: number | string | null;
    total_residents?: number | string | null;
    per_capita_monthly_income?: number | string | null;
    completeness?: { status?: string | null } | null;
    counts?: IncomeSummaryCounts;
};

export type IncomeProfileEditorProps = {
    residentId: number;
    available: boolean;
    canView: boolean;
    canEdit: boolean;
    cacheIdentity?: string;
    onDirtyChange?: (dirty: boolean) => void;
    onSaved?: (residentId: number) => void;
    onOpenProfiling?: () => void;
};

export type IncomeSummaryProps = {
    ownerType: 'family' | 'household';
    ownerId: number;
    available: boolean;
    canView: boolean;
    refreshToken?: number;
    className?: string;
};

type IncomeDraft = {
    sources: string[];
    other_text: string;
    amount: string;
    bracket: string;
    frequency: string;
    reporting_period: string;
    status: IncomeStatus;
    is_shared_income: boolean;
    shared_income_owner_resident_id: string;
};

type IncomeNotice = { type: 'success' | 'error'; message: string } | null;

const INPUT_CLASS = 'border-line w-full rounded-lg border px-3 py-2 text-xs';
const SUMMARY_TTL_MS = 30_000;

const STATUS_KEYS: IncomeStatus[] = [
    'Recorded',
    'No Income',
    'Unknown',
    'Not Recorded',
    'Not Applicable',
    'Prefer Not to Answer',
];

const STATUS_FALLBACKS: Record<string, string> = {
    Recorded: 'Recorded',
    'No Income': 'No Income',
    Unknown: 'Unknown',
    'Not Recorded': 'Not Recorded',
    'Not Applicable': 'Not Applicable',
    'Prefer Not to Answer': 'Prefer Not to Answer',
};

const STATUS_ALIASES: Record<string, string> = {
    recorded: 'Recorded',
    no_income: 'No Income',
    'no income': 'No Income',
    unknown: 'Unknown',
    not_recorded: 'Not Recorded',
    'not recorded': 'Not Recorded',
    not_applicable: 'Not Applicable',
    'not applicable': 'Not Applicable',
    prefer_not_to_answer: 'Prefer Not to Answer',
    'prefer not to answer': 'Prefer Not to Answer',
};

const DEFAULT_FREQUENCIES = [
    'monthly',
    'weekly',
    'daily',
    'annual',
    'irregular',
];

const countLabels: Record<string, string> = {
    ...STATUS_FALLBACKS,
    profiles: 'Profiles',
    recorded_profiles: 'Recorded Profiles',
    status_counts: 'Status Counts',
    missing_amount: 'Missing Amount',
    bracket_only: 'Bracket Only',
    unnormalizable: 'Unnormalizable',
    shared_duplicates_excluded: 'Shared Duplicates Excluded',
};

const profileCache = new Map<
    string,
    { expiresAt: number; payload: IncomeProfilePayload }
>();
const summaryCache = new Map<
    string,
    { expiresAt: number; payload: IncomeSummaryPayload }
>();
const summaryRequests = new Map<string, Promise<IncomeSummaryPayload>>();
let incomeGeneration = 0;

export function invalidateIncomeCache(
    ownerType: 'resident' | 'family' | 'household' | 'all' = 'all',
    ownerId?: number,
): void {
    incomeGeneration += 1;

    if (ownerType === 'all' || ownerId === undefined) {
        profileCache.clear();
        summaryCache.clear();
        summaryRequests.clear();
        return;
    }

    const prefix = `${ownerType}:`;
    summaryCache.delete(`${ownerType}:${ownerId}`);
    summaryRequests.delete(`${ownerType}:${ownerId}`);

    if (ownerType === 'resident') {
        for (const key of profileCache.keys()) {
            if (key.endsWith(`:${ownerId}`)) {
                profileCache.delete(key);
            }
        }
    }

    for (const key of summaryCache.keys()) {
        if (key.startsWith(prefix)) {
            summaryCache.delete(key);
        }
    }
    for (const key of summaryRequests.keys()) {
        if (key.startsWith(prefix)) {
            summaryRequests.delete(key);
        }
    }
}

function csrfToken(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

function readText(value: unknown): string {
    if (typeof value === 'string') {
        return value;
    }

    if (typeof value === 'number' && Number.isFinite(value)) {
        return String(value);
    }

    return '';
}

function readBool(value: unknown): boolean {
    return value === true || value === 1 || value === '1';
}

function readStringArray(value: unknown): string[] {
    if (!Array.isArray(value)) {
        return [];
    }

    return value.filter((item): item is string => typeof item === 'string');
}

function normalizeOptions(value: unknown): IncomeOption[] {
    if (!Array.isArray(value)) {
        return [];
    }

    return value.flatMap((item) => {
        if (typeof item === 'string') {
            return [{ value: item, label: item }];
        }

        if (item === null || typeof item !== 'object') {
            return [];
        }

        const record = item as Record<string, unknown>;
        const optionValue = readText(record.value);

        if (optionValue === '') {
            return [];
        }

        return [
            {
                value: optionValue,
                label: readText(record.label) || optionValue,
                is_other: record.is_other === true,
                is_none: record.is_none === true,
            },
        ];
    });
}

function normalizeStatus(value: unknown): IncomeStatus {
    const text = readText(value).trim();

    if (text === '') {
        return 'Not Recorded';
    }

    return STATUS_ALIASES[text.toLowerCase()] ?? text;
}

function labelFor(value: string): string {
    return value
        .split('_')
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join(' ');
}

function statusLabel(options: IncomeProfileOptions | undefined, key: string) {
    return (
        options?.status_labels?.[key] ?? STATUS_FALLBACKS[key] ?? labelFor(key)
    );
}

function otherSourceKey(options: IncomeProfileOptions | undefined): string {
    const configured = readText(options?.other_source);

    if (configured !== '') {
        return configured;
    }

    const sources = normalizeOptions(options?.sources);
    return (
        sources.find((option) => option.is_other)?.value ??
        sources.find((option) => option.value.toLowerCase() === 'other')
            ?.value ??
        'other'
    );
}

function frequencyOptions(options: IncomeProfileOptions | undefined) {
    const configured = normalizeOptions(options?.frequencies);

    if (configured.length > 0) {
        return configured;
    }

    return DEFAULT_FREQUENCIES.map((value) => ({
        value,
        label: options?.frequency_labels?.[value] ?? labelFor(value),
    }));
}

function emptyDraft(): IncomeDraft {
    return {
        sources: [],
        other_text: '',
        amount: '',
        bracket: '',
        frequency: '',
        reporting_period: '',
        status: 'Not Recorded',
        is_shared_income: false,
        shared_income_owner_resident_id: '',
    };
}

function buildDraft(profile: IncomeProfile | null): IncomeDraft {
    if (!profile || typeof profile !== 'object') {
        return emptyDraft();
    }

    return {
        sources: readStringArray(profile.sources),
        other_text: readText(profile.other_text),
        amount: readText(profile.amount),
        bracket: readText(profile.bracket),
        frequency: readText(profile.frequency),
        reporting_period: readText(profile.reporting_period),
        status: normalizeStatus(profile.status),
        is_shared_income: readBool(profile.is_shared_income),
        shared_income_owner_resident_id: readText(
            profile.shared_income_owner_resident_id,
        ),
    };
}

function isProfileEmpty(profile: IncomeProfile | null): boolean {
    if (!profile || typeof profile !== 'object') {
        return true;
    }

    const draft = buildDraft(profile);

    return (
        draft.status === 'Not Recorded' &&
        draft.sources.length === 0 &&
        draft.other_text === '' &&
        draft.amount === '' &&
        draft.bracket === '' &&
        draft.frequency === '' &&
        draft.reporting_period === '' &&
        !draft.is_shared_income
    );
}

function moneyText(value: unknown): string {
    const amount =
        typeof value === 'number'
            ? value
            : typeof value === 'string' && value.trim() !== ''
              ? Number(value)
              : Number.NaN;

    if (!Number.isFinite(amount)) {
        return 'No data';
    }

    return new Intl.NumberFormat(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(amount);
}

function countText(value: unknown): string {
    const count =
        typeof value === 'number'
            ? value
            : typeof value === 'string' && value.trim() !== ''
              ? Number(value)
              : Number.NaN;

    return Number.isFinite(count) ? String(count) : 'No data';
}

function calculationText(calculation: IncomeCalculation | undefined): string {
    if (!calculation) {
        return 'No data';
    }

    for (const key of [
        'combined_monthly_income',
        'monthly_income',
        'exact_monthly_income',
    ]) {
        if (calculation[key] !== null && calculation[key] !== undefined) {
            return moneyText(calculation[key]);
        }
    }

    return 'No data';
}

function professionText(
    profession: IncomeRelatedProfession | null | undefined,
): string {
    if (!profession?.available || !profession.recorded) {
        return '';
    }

    return [
        profession.employment,
        profession.occupation,
        profession.specification,
    ]
        .map((value) => readText(value))
        .filter((value) => value !== '')
        .join(' · ');
}

function parseErrors(payload: unknown): Record<string, string[]> {
    const errors: Record<string, string[]> = {};

    if (!payload || typeof payload !== 'object') {
        return errors;
    }

    const value = (payload as Record<string, unknown>).errors;

    if (!value || typeof value !== 'object' || Array.isArray(value)) {
        return errors;
    }

    for (const [field, messages] of Object.entries(
        value as Record<string, unknown>,
    )) {
        const list = Array.isArray(messages)
            ? messages.map(readText)
            : [readText(messages)];
        const valid = list.filter((message) => message !== '');

        if (valid.length > 0) {
            errors[field] = valid;
        }
    }

    return errors;
}

function errorMessage(payload: unknown, fallback: string): string {
    if (payload && typeof payload === 'object') {
        const value = payload as Record<string, unknown>;

        if (typeof value.message === 'string' && value.message !== '') {
            return value.message;
        }

        const firstError = Object.values(parseErrors(payload)).flat()[0];

        if (firstError) {
            return firstError;
        }
    }

    return fallback;
}

class IncomeRequestError extends Error {
    readonly status: number;
    readonly errors: Record<string, string[]>;

    constructor(
        message: string,
        status: number,
        errors: Record<string, string[]>,
    ) {
        super(message);
        this.status = status;
        this.errors = errors;
    }
}

async function requestJson<T>(
    url: string,
    options: RequestInit = {},
): Promise<T> {
    const headers = new Headers(options.headers);
    headers.set('Accept', 'application/json');
    headers.set('X-Requested-With', 'XMLHttpRequest');
    headers.set('X-CSRF-TOKEN', csrfToken());

    const response = await fetch(url, {
        ...options,
        headers,
        credentials: 'same-origin',
        cache: 'no-store',
    });
    const payload: unknown = await response.json().catch(() => null);

    if (!response.ok) {
        throw new IncomeRequestError(
            errorMessage(payload, `The request failed (${response.status}).`),
            response.status,
            parseErrors(payload),
        );
    }

    return payload as T;
}

function loadSummary(
    key: string,
    url: string,
    generation: number,
    force: boolean,
): Promise<IncomeSummaryPayload> {
    const cached = summaryCache.get(key);

    if (!force && cached && cached.expiresAt > Date.now()) {
        return Promise.resolve(cached.payload);
    }

    const pending = summaryRequests.get(key);

    if (pending) {
        return pending;
    }

    const request = requestJson<IncomeSummaryPayload>(url)
        .then((payload) => {
            if (generation === incomeGeneration) {
                summaryCache.set(key, {
                    payload,
                    expiresAt: Date.now() + SUMMARY_TTL_MS,
                });
            }

            return payload;
        })
        .finally(() => {
            summaryRequests.delete(key);
        });

    summaryRequests.set(key, request);

    return request;
}

function IncomeDetail({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <p className="text-ink-faint text-[10px] font-semibold tracking-wide uppercase">
                {label}
            </p>
            <p className="text-ink-strong mt-1 font-medium break-words">
                {value === '' ? 'No data' : value}
            </p>
        </div>
    );
}

function SummaryItem({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <p className="text-ink-faint text-[10px] font-semibold tracking-wide uppercase">
                {label}
            </p>
            <p className="text-ink-strong mt-1 font-medium">{value}</p>
        </div>
    );
}

export function IncomeProfileEditor({
    residentId,
    available,
    canView,
    canEdit,
    cacheIdentity = '',
    onDirtyChange,
    onSaved,
    onOpenProfiling,
}: IncomeProfileEditorProps) {
    const [payload, setPayload] = useState<IncomeProfilePayload | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [refreshToken, setRefreshToken] = useState(0);
    const [editing, setEditing] = useState(false);
    const [saving, setSaving] = useState(false);
    const [draft, setDraft] = useState<IncomeDraft>(emptyDraft);
    const [baseline, setBaseline] = useState<IncomeDraft>(emptyDraft);
    const [notice, setNotice] = useState<IncomeNotice>(null);
    const [fieldErrors, setFieldErrors] = useState<string[]>([]);
    const dirty = JSON.stringify(draft) !== JSON.stringify(baseline);
    const previousDirty = useRef(false);
    const onDirtyChangeRef = useRef(onDirtyChange);
    onDirtyChangeRef.current = onDirtyChange;

    useEffect(() => {
        if (previousDirty.current !== dirty) {
            previousDirty.current = dirty;
            onDirtyChangeRef.current?.(dirty);
        }
    }, [dirty]);

    useEffect(() => {
        if (!available || !canView) {
            setPayload(null);
            setError(null);
            setLoading(false);
            setEditing(false);
            setDraft(emptyDraft());
            setBaseline(emptyDraft());
            return;
        }

        const controller = new AbortController();
        const cacheKey = `${cacheIdentity}:${residentId}`;
        const cached = profileCache.get(cacheKey);
        setLoading(true);
        setError(null);

        if (cached && cached.expiresAt > Date.now()) {
            const nextDraft = buildDraft(cached.payload.profile);
            setPayload(cached.payload);
            setDraft(nextDraft);
            setBaseline(nextDraft);
            setEditing(false);
            setNotice(null);
            setFieldErrors([]);
            setLoading(false);
            return;
        }

        requestJson<IncomeProfilePayload>(
            `/admin/income/residents/${residentId}/profile`,
            { signal: controller.signal },
        )
            .then((data) => {
                if (controller.signal.aborted) {
                    return;
                }

                profileCache.set(cacheKey, {
                    payload: data,
                    expiresAt: Date.now() + SUMMARY_TTL_MS,
                });
                const nextDraft = buildDraft(data.profile);
                setPayload(data);
                setDraft(nextDraft);
                setBaseline(nextDraft);
                setEditing(false);
                setNotice(null);
                setFieldErrors([]);
            })
            .catch((requestError: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }

                setPayload(null);
                setError(
                    requestError instanceof Error
                        ? requestError.message
                        : 'Unable to load income information.',
                );
            })
            .finally(() => {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            });

        return () => controller.abort();
    }, [available, cacheIdentity, canView, refreshToken, residentId]);

    if (!available) {
        return (
            <section className="border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs text-slate-600">
                Income profiling is not enabled for this deployment.
            </section>
        );
    }

    if (!canView) {
        return (
            <section className="border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs text-slate-600">
                You do not have permission to view income information.
            </section>
        );
    }

    if (loading && payload === null) {
        return (
            <section
                className="border-line-soft bg-canvas animate-pulse rounded-xl border px-4 py-4"
                data-income-loading
            >
                {[0, 1].map((item) => (
                    <div
                        key={item}
                        className="border-line-soft mb-3 rounded-lg border bg-white px-3 py-3"
                    >
                        <div className="bg-line-soft h-3 w-1/3 rounded" />
                        <div className="bg-line-soft mt-3 h-2.5 w-2/3 rounded" />
                    </div>
                ))}
            </section>
        );
    }

    if (error !== null && payload === null) {
        return (
            <section className="border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs">
                <p className="text-red-600">{error}</p>
                <button
                    type="button"
                    onClick={() => setRefreshToken((token) => token + 1)}
                    className="border-line text-ink mt-2 rounded-lg border px-3 py-1.5 font-medium"
                >
                    Retry
                </button>
            </section>
        );
    }

    if (payload === null) {
        return (
            <section className="border-line-soft bg-canvas text-ink-muted rounded-lg border px-4 py-3 text-xs">
                No income information is available for this resident.
            </section>
        );
    }

    if (payload.permissions.can_view === false) {
        return (
            <section className="border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs text-slate-600">
                Income information is restricted for this record.
            </section>
        );
    }

    const editable = canEdit && payload.permissions.can_edit !== false;
    const sources = normalizeOptions(payload.options?.sources);
    const frequencies = frequencyOptions(payload.options);
    const otherKey = otherSourceKey(payload.options);
    const amountText = moneyText(draft.amount);
    const sharedIncomeText = moneyText(payload.profile?.amount);
    const calculatedText = calculationText(payload.calculation);
    const displayIncome =
        calculatedText !== 'No data'
            ? calculatedText
            : draft.status === 'Recorded'
              ? amountText
              : 'No data';

    const startEditing = () => {
        setDraft(baseline);
        setFieldErrors([]);
        setNotice(null);
        setEditing(true);
    };

    const cancelEditing = () => {
        if (dirty && !window.confirm('Discard unsaved income changes?')) {
            return;
        }

        setDraft(baseline);
        setEditing(false);
        setFieldErrors([]);
        setNotice(null);
    };

    const updateDraft = (patch: Partial<IncomeDraft>) => {
        setDraft((current) => ({ ...current, ...patch }));
        setFieldErrors([]);
    };

    const save = async () => {
        const validationErrors: string[] = [];

        if (
            draft.sources.includes(otherKey) &&
            draft.other_text.trim() === ''
        ) {
            validationErrors.push('Specify the other income source.');
        }

        const amount = draft.amount.trim() === '' ? null : draft.amount.trim();

        if (amount !== null && !/^\d{1,12}(?:\.\d{1,2})?$/.test(amount)) {
            validationErrors.push(
                'Enter a valid exact amount with at most two decimal places.',
            );
        }

        const sharedOwnerId =
            draft.shared_income_owner_resident_id.trim() === ''
                ? null
                : Number(draft.shared_income_owner_resident_id);

        if (
            draft.is_shared_income &&
            (sharedOwnerId === null ||
                !Number.isInteger(sharedOwnerId) ||
                sharedOwnerId <= 0)
        ) {
            validationErrors.push('Enter the shared income owner resident ID.');
        } else if (draft.is_shared_income && sharedOwnerId === residentId) {
            validationErrors.push(
                'The shared income owner must be another resident.',
            );
        }

        if (validationErrors.length > 0) {
            setFieldErrors(validationErrors);
            return;
        }

        const savePayload: IncomeSavePayload = {
            resident_id: residentId,
            sources: draft.sources,
            amount,
            bracket: draft.bracket.trim() === '' ? null : draft.bracket.trim(),
            frequency: draft.frequency === '' ? null : draft.frequency,
            reporting_period:
                draft.reporting_period.trim() === ''
                    ? null
                    : draft.reporting_period.trim(),
            status: draft.status,
            other_text: draft.sources.includes(otherKey)
                ? draft.other_text.trim()
                : null,
            is_shared_income: draft.is_shared_income,
            shared_income_owner_resident_id: draft.is_shared_income
                ? sharedOwnerId
                : null,
        };

        setSaving(true);
        setNotice(null);
        setFieldErrors([]);

        try {
            await requestJson('/admin/income/profiles', {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(savePayload),
            });

            invalidateIncomeCache('all');
            setBaseline(draft);
            setEditing(false);
            setNotice({ type: 'success', message: 'Income profile saved.' });
            setRefreshToken((token) => token + 1);
            onSaved?.(residentId);
        } catch (requestError) {
            if (requestError instanceof IncomeRequestError) {
                const errors = Object.values(requestError.errors).flat();
                setFieldErrors(errors);
                setNotice({
                    type: 'error',
                    message:
                        errors[0] ??
                        requestError.message ??
                        'Unable to save the income profile.',
                });
            } else {
                setNotice({
                    type: 'error',
                    message:
                        requestError instanceof Error
                            ? requestError.message
                            : 'Unable to save the income profile.',
                });
            }
        } finally {
            setSaving(false);
        }
    };

    return (
        <section
            className="border-line-soft overflow-hidden rounded-xl border"
            data-income-editor
        >
            <div className="border-line-soft flex flex-wrap items-center justify-between gap-3 border-b bg-slate-50 px-4 py-3">
                <div>
                    <p className="text-ink-strong text-xs font-semibold">
                        Income Profiling
                    </p>
                    <p className="text-ink-muted mt-0.5 text-[11px]">
                        {statusLabel(payload.options, draft.status)} ·
                        Calculated monthly income: {displayIncome}
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    {!editing && (
                        <button
                            type="button"
                            onClick={startEditing}
                            disabled={!editable}
                            className="border-line text-ink rounded-lg border px-3 py-1.5 text-xs font-medium disabled:opacity-40"
                        >
                            Edit
                        </button>
                    )}
                    {editing && (
                        <>
                            <button
                                type="button"
                                onClick={cancelEditing}
                                className="border-line text-ink-muted rounded-lg border px-3 py-1.5 text-xs"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                onClick={() => void save()}
                                disabled={saving || !dirty}
                                className="bg-brand rounded-lg px-3 py-1.5 text-xs font-medium text-white disabled:opacity-50"
                            >
                                {saving ? 'Saving…' : 'Save'}
                            </button>
                        </>
                    )}
                </div>
            </div>

            {notice && (
                <p
                    className={`border-b px-4 py-2 text-xs ${
                        notice.type === 'success'
                            ? 'bg-emerald-50 text-emerald-700'
                            : 'bg-red-50 text-red-700'
                    }`}
                >
                    {notice.message}
                </p>
            )}

            {fieldErrors.length > 0 && (
                <ul className="border-b bg-red-50 px-4 py-2 text-xs text-red-700">
                    {fieldErrors.map((message, index) => (
                        <li key={`${message}-${index}`}>{message}</li>
                    ))}
                </ul>
            )}

            <div className="px-4 py-4 text-xs">
                {isProfileEmpty(payload.profile) && !editing && (
                    <p className="border-line-soft bg-canvas text-ink-muted mb-3 rounded-lg border px-3 py-2">
                        No income information recorded yet.
                    </p>
                )}

                {!editing ? (
                    <div className="border-line-soft bg-canvas grid grid-cols-1 gap-3 rounded-lg border p-3 sm:grid-cols-2">
                        <IncomeDetail
                            label="Status"
                            value={statusLabel(payload.options, draft.status)}
                        />
                        <IncomeDetail
                            label="Sources"
                            value={draft.sources
                                .map(
                                    (value) =>
                                        sources.find(
                                            (option) => option.value === value,
                                        )?.label ?? labelFor(value),
                                )
                                .join(', ')}
                        />
                        <IncomeDetail label="Exact Amount" value={amountText} />
                        <IncomeDetail label="Bracket" value={draft.bracket} />
                        <IncomeDetail
                            label="Frequency"
                            value={
                                frequencies.find(
                                    (option) =>
                                        option.value === draft.frequency,
                                )?.label ?? ''
                            }
                        />
                        <IncomeDetail
                            label="Reporting Period"
                            value={draft.reporting_period}
                        />
                        <IncomeDetail
                            label="Shared Income"
                            value={
                                draft.is_shared_income
                                    ? `Yes · Owner resident #${draft.shared_income_owner_resident_id || '—'} · ${sharedIncomeText}`
                                    : 'No'
                            }
                        />
                        <IncomeDetail
                            label="Other Source"
                            value={draft.other_text}
                        />
                        <IncomeDetail
                            label="Profession (Profiling)"
                            value={professionText(payload.related?.profession)}
                        />
                    </div>
                ) : (
                    <div className="border-line-soft space-y-3 rounded-lg border px-3 py-3">
                        <label className="block">
                            <span className="text-ink-muted mb-1 block text-[11px] font-semibold uppercase">
                                Status
                            </span>
                            <select
                                aria-label="Income status"
                                value={draft.status}
                                onChange={(event) =>
                                    updateDraft({
                                        status: normalizeStatus(
                                            event.target.value,
                                        ),
                                    })
                                }
                                className={INPUT_CLASS}
                            >
                                {STATUS_KEYS.map((key) => (
                                    <option key={key} value={key}>
                                        {statusLabel(payload.options, key)}
                                    </option>
                                ))}
                            </select>
                        </label>

                        <div>
                            <p className="text-ink-muted mb-1 text-[11px] font-semibold uppercase">
                                Income Sources
                            </p>
                            <div className="flex flex-wrap gap-2">
                                {sources.map((option) => {
                                    const checked = draft.sources.includes(
                                        option.value,
                                    );

                                    return (
                                        <label
                                            key={option.value}
                                            className="border-line flex items-center gap-1.5 rounded-lg border px-2 py-1 text-[11px]"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={checked}
                                                onChange={(event) =>
                                                    updateDraft({
                                                        sources: event.target
                                                            .checked
                                                            ? [
                                                                  ...draft.sources,
                                                                  option.value,
                                                              ]
                                                            : draft.sources.filter(
                                                                  (value) =>
                                                                      value !==
                                                                      option.value,
                                                              ),
                                                    })
                                                }
                                            />
                                            {option.label}
                                        </label>
                                    );
                                })}
                            </div>
                            {draft.sources.includes(otherKey) && (
                                <input
                                    aria-label="Other income source"
                                    value={draft.other_text}
                                    onChange={(event) =>
                                        updateDraft({
                                            other_text: event.target.value,
                                        })
                                    }
                                    placeholder="Please specify"
                                    className={`${INPUT_CLASS} mt-2`}
                                />
                            )}
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label className="block">
                                <span className="text-ink-muted mb-1 block text-[11px] font-semibold uppercase">
                                    Exact Amount
                                </span>
                                <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    aria-label="Exact income amount"
                                    value={draft.amount}
                                    onChange={(event) =>
                                        updateDraft({
                                            amount: event.target.value,
                                        })
                                    }
                                    className={INPUT_CLASS}
                                />
                            </label>
                            <label className="block">
                                <span className="text-ink-muted mb-1 block text-[11px] font-semibold uppercase">
                                    Bracket
                                </span>
                                <input
                                    type="text"
                                    aria-label="Income bracket"
                                    value={draft.bracket}
                                    onChange={(event) =>
                                        updateDraft({
                                            bracket: event.target.value,
                                        })
                                    }
                                    className={INPUT_CLASS}
                                />
                            </label>
                            <label className="block">
                                <span className="text-ink-muted mb-1 block text-[11px] font-semibold uppercase">
                                    Frequency
                                </span>
                                <select
                                    aria-label="Income frequency"
                                    value={draft.frequency}
                                    onChange={(event) =>
                                        updateDraft({
                                            frequency: event.target.value,
                                        })
                                    }
                                    className={INPUT_CLASS}
                                >
                                    <option value="">Select frequency</option>
                                    {frequencies.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {payload.options
                                                ?.frequency_labels?.[
                                                option.value
                                            ] ?? option.label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block">
                                <span className="text-ink-muted mb-1 block text-[11px] font-semibold uppercase">
                                    Reporting Period
                                </span>
                                <input
                                    type="text"
                                    aria-label="Income reporting period"
                                    value={draft.reporting_period}
                                    onChange={(event) =>
                                        updateDraft({
                                            reporting_period:
                                                event.target.value,
                                        })
                                    }
                                    className={INPUT_CLASS}
                                />
                            </label>
                        </div>

                        <label className="text-ink flex items-center gap-2">
                            <input
                                type="checkbox"
                                checked={draft.is_shared_income}
                                onChange={(event) =>
                                    updateDraft({
                                        is_shared_income: event.target.checked,
                                    })
                                }
                            />
                            Shared family income
                        </label>

                        {draft.is_shared_income && (
                            <label className="block">
                                <span className="text-ink-muted mb-1 block text-[11px] font-semibold uppercase">
                                    Shared Income Owner Resident ID
                                </span>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    aria-label="Shared income owner resident ID"
                                    value={
                                        draft.shared_income_owner_resident_id
                                    }
                                    onChange={(event) =>
                                        updateDraft({
                                            shared_income_owner_resident_id:
                                                event.target.value,
                                        })
                                    }
                                    className={INPUT_CLASS}
                                />
                            </label>
                        )}
                    </div>
                )}

                <p className="text-ink-muted mt-3 text-[11px]">
                    Brackets are categorical labels only and are never converted
                    to exact amounts. Unknown and not recorded statuses are
                    never treated as zero.
                </p>

                <div className="border-line-soft text-ink-muted mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2 text-[11px]">
                    <span>
                        Profession and employment information remains in
                        Community Profiling.
                    </span>
                    {onOpenProfiling && (
                        <button
                            type="button"
                            onClick={onOpenProfiling}
                            className="text-brand hover:underline"
                        >
                            Open Profiling
                        </button>
                    )}
                </div>
            </div>
        </section>
    );
}

export function IncomeSummary({
    ownerType,
    ownerId,
    available,
    canView,
    refreshToken = 0,
    className = '',
}: IncomeSummaryProps) {
    const [payload, setPayload] = useState<IncomeSummaryPayload | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [retryToken, setRetryToken] = useState(0);

    useEffect(() => {
        if (!available || !canView) {
            setPayload(null);
            setError(null);
            setLoading(false);
            return;
        }

        const key = `${ownerType}:${ownerId}`;
        const url =
            ownerType === 'family'
                ? `/admin/income/families/${ownerId}/summary`
                : `/admin/income/households/${ownerId}/summary`;
        const generation = incomeGeneration;

        setLoading(true);
        setError(null);

        loadSummary(key, url, generation, refreshToken !== 0)
            .then((data) => {
                if (generation === incomeGeneration) {
                    setPayload(data);
                }
            })
            .catch((requestError: unknown) => {
                if (generation !== incomeGeneration) {
                    return;
                }

                setPayload(null);
                setError(
                    requestError instanceof Error
                        ? requestError.message
                        : 'Unable to load the income summary.',
                );
            })
            .finally(() => {
                if (generation === incomeGeneration) {
                    setLoading(false);
                }
            });
    }, [available, canView, ownerId, ownerType, refreshToken, retryToken]);

    if (!available || !canView) {
        return null;
    }

    const countEntries: Array<[string, unknown]> = Object.entries(
        payload?.counts ?? {},
    ).flatMap<[string, unknown]>(([key, value]) => {
        if (
            value !== null &&
            typeof value === 'object' &&
            !Array.isArray(value)
        ) {
            return Object.entries(value as Record<string, unknown>).map(
                ([status, count]): [string, unknown] => [
                    `${key}.${status}`,
                    count,
                ],
            );
        }

        return [[key, value]];
    });

    return (
        <section
            className={`border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs ${className}`}
            data-income-summary
        >
            <p className="text-ink-strong mb-3 text-xs font-semibold">
                Income Summary
            </p>

            {loading && payload === null && (
                <p className="text-ink-muted text-[11px]">
                    Loading income summary…
                </p>
            )}

            {error !== null && payload === null && loading === false && (
                <div>
                    <p className="text-red-600">{error}</p>
                    <button
                        type="button"
                        onClick={() => {
                            invalidateIncomeCache(ownerType, ownerId);
                            setRetryToken((token) => token + 1);
                        }}
                        className="border-line text-ink mt-2 rounded-lg border px-3 py-1.5 font-medium"
                    >
                        Retry
                    </button>
                </div>
            )}

            {payload === null && !loading && error === null && (
                <p className="text-ink-muted text-[11px]">No data</p>
            )}

            {payload !== null && (
                <>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <SummaryItem
                            label="Combined Recorded Monthly Income"
                            value={moneyText(payload.combined_monthly_income)}
                        />
                        {ownerType === 'family' && (
                            <SummaryItem
                                label="Applicable Shared Family Income"
                                value={moneyText(
                                    payload.applicable_shared_income,
                                )}
                            />
                        )}
                        <SummaryItem
                            label="Income Recipients"
                            value={countText(payload.recipient_count)}
                        />
                        <SummaryItem
                            label="Total Members"
                            value={countText(payload.total_residents)}
                        />
                        <SummaryItem
                            label="Monthly Per Capita"
                            value={moneyText(payload.per_capita_monthly_income)}
                        />
                        <SummaryItem
                            label="Completeness"
                            value={
                                payload.completeness?.status
                                    ? labelFor(payload.completeness.status)
                                    : 'No data'
                            }
                        />
                    </div>

                    {countEntries.length > 0 && (
                        <div className="border-line-soft mt-3 flex flex-wrap gap-1.5 border-t pt-3">
                            {countEntries.map(([key, value]) => {
                                const lastKey = key.split('.').pop() ?? key;

                                return (
                                    <span
                                        key={key}
                                        className="border-line-soft rounded-full border bg-white px-2 py-0.5 text-[10px] text-slate-600"
                                    >
                                        {countLabels[lastKey] ??
                                            countLabels[key] ??
                                            labelFor(lastKey)}
                                        : {countText(value)}
                                    </span>
                                );
                            })}
                        </div>
                    )}
                </>
            )}
        </section>
    );
}
