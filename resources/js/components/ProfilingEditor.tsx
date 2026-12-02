import { useCallback, useEffect, useMemo, useState } from 'react';

type OwnerType = 'resident' | 'family' | 'household';
type CategoryKey = 'rbim' | 'family_profile' | 'pdra';
type TabKey = CategoryKey | 'history';
type FieldState =
    | 'recorded'
    | 'unknown'
    | 'not_applicable'
    | 'not_recorded'
    | 'unassigned'
    | 'restricted'
    | 'pending_configuration';

type Draft = { state: FieldState; value: unknown };
type DraftMap = Record<string, Draft>;
type Notice = { type: 'success' | 'error'; message: string } | null;

type InputOption = {
    value: string;
    label: string;
    is_other: boolean;
    is_none: boolean;
};

type ProfilingInput = {
    input_type: string;
    status: string;
    searchable: boolean;
    allow_other: boolean;
    allow_none: boolean;
    supports_not_applicable: boolean;
    options: Record<string, InputOption[]>;
    groups: Record<string, { label: string; set: string }>;
    indicators: Record<string, { label: string; set: string }>;
    note: string | null;
};

type AggregateCount = {
    key: string;
    label: string;
    field_key: string;
    status: 'available' | 'restricted' | 'pending_configuration';
    count: number | null;
    coverage_note: string;
};

type ProfilingResident = {
    id: number;
    resident_number: string;
    full_name: string;
    status: string;
};

export type ResidentListPayload = {
    indicator: string;
    label: string;
    ownerType: 'family' | 'household';
    ownerId: number;
    residents: ProfilingResident[];
};

type FieldDefinition = {
    field_key: string;
    label: string;
    description: string | null;
    category_key: CategoryKey;
    owner_type: OwnerType;
    data_type:
        | 'short_text'
        | 'long_text'
        | 'integer'
        | 'decimal'
        | 'date'
        | 'boolean'
        | 'single_select'
        | 'multi_select';
    options: Array<string | { value: string; label: string }>;
    display_order: number;
    collection_enabled: boolean;
    availability_status:
        | 'available'
        | 'pending_configuration'
        | 'sensitive_collection_pending';
    clarification_required: string | null;
    pending_message: string | null;
    supports_not_applicable: boolean;
    source_type: 'profiling' | 'existing_resident';
    source_column: string | null;
    is_sensitive: boolean;
    can_edit: boolean;
    input: ProfilingInput;
};

type ProfilingField = {
    field_key: string;
    field: FieldDefinition;
    category_key: CategoryKey;
    owner_type: OwnerType;
    owner_id: number | null;
    inherited: boolean;
    state: FieldState;
    value: unknown;
    source_label: string;
    can_edit: boolean;
    can_clear: boolean;
};

type Completion = {
    applicable: number;
    recorded: number;
    not_recorded: number;
    status:
        | 'recorded'
        | 'partially_recorded'
        | 'not_recorded'
        | 'not_applicable'
        | 'unassigned';
    phase5_status: 'complete' | 'incomplete' | 'not_started' | 'not_applicable';
    label_status: string;
    percentage: number;
    missing_fields: Array<{
        field_key: string;
        label: string;
        category_key: CategoryKey;
        owner_type: OwnerType;
    }>;
    pending_field_count: number;
    coverage_note?: string;
    categories?: Partial<Record<CategoryKey, Completion>>;
};

type ProfilingSummary = {
    owner: { id: number; [key: string]: unknown };
    fields: ProfilingField[];
    completion: {
        owner?: Completion;
        individual?: Completion;
        family?: Completion;
        household?: Completion;
    };
    catalog: {
        categories: Array<{
            key: CategoryKey;
            label: string;
            description: string | null;
        }>;
        fields?: FieldDefinition[];
        permissions: {
            view_sensitive: boolean;
            edit_sensitive: boolean;
            health_collection_enabled: boolean;
        };
    };
    aggregates?: AggregateCount[];
};

type HistoryItem = {
    id: number;
    field_key: string;
    action: string;
    actor: { id: number; name: string } | null;
    metadata: Record<string, unknown>;
    occurred_at: string | null;
};

type BatchSaveResponse = {
    changes: Array<{ field_key: string }>;
    summary: ProfilingSummary;
};

const TABS: Array<{ key: TabKey; label: string }> = [
    { key: 'rbim', label: 'RBIM' },
    { key: 'family_profile', label: 'Family Profile' },
    { key: 'pdra', label: 'PDRA' },
    { key: 'history', label: 'History' },
];

const OWNER_LABELS: Record<OwnerType, string> = {
    resident: 'Resident',
    family: 'Family',
    household: 'Household',
};

const STATE_LABELS: Record<FieldState, string> = {
    recorded: 'Recorded',
    unknown: 'Unknown',
    not_applicable: 'Not Applicable',
    not_recorded: 'Not Recorded',
    unassigned: 'Unassigned',
    restricted: 'Restricted',
    pending_configuration: 'Definition pending',
};

const endpointFor = (ownerType: OwnerType, ownerId: number): string =>
    ownerType === 'resident'
        ? `/admin/profiling/residents/${ownerId}`
        : ownerType === 'family'
          ? `/admin/profiling/families/${ownerId}`
          : `/admin/profiling/households/${ownerId}`;

const inputSet = (definition: FieldDefinition, key = 'set'): InputOption[] => {
    const setKey = key === 'set' ? 'set' : key;
    const configured = definition.input?.options?.[setKey];

    if (configured && configured.length > 0) {
        return configured;
    }

    return Object.values(definition.input?.options ?? {}).flat();
};

const objectValue = (value: unknown): Record<string, unknown> =>
    value !== null && typeof value === 'object' && !Array.isArray(value)
        ? (value as Record<string, unknown>)
        : {};

const optionLabel = (definition: FieldDefinition, value: string): string =>
    inputSet(definition).find((option) => option.value === value)?.label ??
    Object.values(definition.input?.options ?? {})
        .flat()
        .find((option) => option.value === value)?.label ??
    value;

const formatValue = (value: unknown, definition?: FieldDefinition): string => {
    if (value === null || value === undefined) {
        return '';
    }

    const object = objectValue(value);
    const keys = Object.keys(object);

    if (keys.length > 0) {
        if (Array.isArray(object.legacy)) {
            return (object.legacy as unknown[]).map(displayValue).join(', ');
        }

        if (typeof object.option === 'string') {
            const label = definition
                ? optionLabel(definition, object.option)
                : object.option;
            const specification =
                typeof object.specification === 'string' &&
                object.specification !== ''
                    ? object.specification
                    : null;

            return specification !== null
                ? `${label} — ${specification}`
                : label;
        }

        if (Array.isArray(object.options)) {
            return (object.options as unknown[])
                .map((item) => {
                    const label =
                        typeof item === 'string' && definition
                            ? optionLabel(definition, item)
                            : item;
                    return label === 'other' &&
                        typeof object.specification === 'string'
                        ? `Other — ${object.specification}`
                        : label;
                })
                .join(', ');
        }

        const indicators = objectValue(object.indicators);
        if (Object.keys(indicators).length > 0) {
            return Object.entries(indicators)
                .map(
                    ([key, status]) =>
                        `${key.replaceAll('_', ' ')}: ${String(status)}`,
                )
                .join(', ');
        }

        const groups = objectValue(object.groups);
        if (Object.keys(groups).length > 0) {
            return Object.entries(groups)
                .map(([key, item]) => `${key}: ${String(item)}`)
                .join(', ');
        }

        return JSON.stringify(object);
    }

    if (Array.isArray(value)) {
        return value.map((item) => displayValue(item)).join(', ');
    }

    if (
        typeof value === 'string' ||
        typeof value === 'number' ||
        typeof value === 'boolean' ||
        typeof value === 'bigint'
    ) {
        return value.toString();
    }

    return '';
};

const initialDraft = (field: ProfilingField): Draft => ({
    state:
        field.state === 'unknown' || field.state === 'not_applicable'
            ? field.state
            : field.state === 'recorded'
              ? 'recorded'
              : 'not_recorded',
    value: field.state === 'recorded' ? field.value : null,
});

const buildDraftMap = (fields: ProfilingField[]): DraftMap =>
    Object.fromEntries(
        fields.map((field) => [field.field_key, initialDraft(field)]),
    );

const isBlank = (value: unknown): boolean =>
    value === null ||
    value === undefined ||
    value === '' ||
    (Array.isArray(value) && value.length === 0);

const displayValue = (value: unknown): string => {
    if (value === null || value === undefined) {
        return '';
    }

    if (Array.isArray(value)) {
        return value.map(displayValue).join(', ');
    }

    if (typeof value === 'object') {
        return JSON.stringify(value);
    }

    if (typeof value === 'string') {
        return value;
    }

    if (
        typeof value === 'number' ||
        typeof value === 'boolean' ||
        typeof value === 'bigint'
    ) {
        return value.toString();
    }

    return '';
};

const inputClass = 'border-line w-full rounded-lg border px-3 py-2 text-xs';

function SearchableSelect({
    label,
    value,
    options,
    onChange,
}: {
    label: string;
    value: string;
    options: InputOption[];
    onChange: (value: string) => void;
}) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [highlight, setHighlight] = useState(0);
    const selected = options.find((option) => option.value === value);
    const filtered = options.filter((option) =>
        option.label.toLowerCase().includes(query.trim().toLowerCase()),
    );

    const choose = (option: InputOption) => {
        onChange(option.value);
        setQuery('');
        setOpen(false);
    };

    return (
        <div className="relative">
            <button
                type="button"
                role="combobox"
                aria-label={label}
                aria-expanded={open}
                className={`${inputClass} flex items-center justify-between text-left`}
                onClick={() => {
                    setOpen((current) => !current);
                    setHighlight(0);
                }}
                onKeyDown={(event) => {
                    if (event.key === 'ArrowDown' && !open) {
                        event.preventDefault();
                        setOpen(true);
                    }
                    if (event.key === 'Escape') {
                        setOpen(false);
                    }
                }}
            >
                <span className={selected ? 'text-ink' : 'text-ink-muted'}>
                    {selected?.label ?? 'Select option'}
                </span>
                <span aria-hidden="true" className="text-ink-muted">
                    ▾
                </span>
            </button>
            {value !== '' && (
                <button
                    type="button"
                    onClick={() => onChange('')}
                    aria-label={`Clear ${label}`}
                    className="text-ink-muted absolute top-1.5 right-8 text-xs"
                >
                    ×
                </button>
            )}
            {open && (
                <div className="border-line absolute z-20 mt-1 w-full rounded-lg border bg-white shadow-sm">
                    <input
                        autoFocus
                        aria-label={`Search ${label}`}
                        value={query}
                        onChange={(event) => {
                            setQuery(event.target.value);
                            setHighlight(0);
                        }}
                        onKeyDown={(event) => {
                            if (event.key === 'ArrowDown') {
                                event.preventDefault();
                                setHighlight((current) =>
                                    Math.min(current + 1, filtered.length - 1),
                                );
                            } else if (event.key === 'ArrowUp') {
                                event.preventDefault();
                                setHighlight((current) =>
                                    Math.max(current - 1, 0),
                                );
                            } else if (
                                event.key === 'Enter' &&
                                filtered[highlight]
                            ) {
                                event.preventDefault();
                                choose(filtered[highlight]);
                            } else if (event.key === 'Escape') {
                                setOpen(false);
                            }
                        }}
                        className={`${inputClass} rounded-none border-x-0 border-t-0`}
                        placeholder="Search options"
                    />
                    <div
                        role="listbox"
                        className="scrollbar-slim max-h-40 overflow-y-auto"
                    >
                        {filtered.length === 0 && (
                            <p className="text-ink-muted px-3 py-2 text-[11px]">
                                No matching options.
                            </p>
                        )}
                        {filtered.map((option, index) => (
                            <button
                                key={option.value}
                                type="button"
                                role="option"
                                aria-selected={option.value === value}
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() => choose(option)}
                                className={`block w-full px-3 py-2 text-left text-xs ${
                                    index === highlight ? 'bg-slate-50' : ''
                                }`}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}

const CACHE_TTL_MS = 30_000;
let cacheGeneration = 0;

const summaryCache = new Map<
    string,
    { payload: ProfilingSummary; expiresAt: number }
>();
const historyCache = new Map<
    string,
    { payload: HistoryItem[]; expiresAt: number }
>();
const aggregateCache = new Map<
    string,
    { payload: { counts: AggregateCount[] }; expiresAt: number }
>();

type SharedRequest<T> = {
    promise: Promise<T>;
    controllers: Set<AbortController>;
    master: AbortController;
};

const summaryRequests = new Map<string, SharedRequest<ProfilingSummary>>();
const historyRequests = new Map<string, SharedRequest<HistoryItem[]>>();
const aggregateRequests = new Map<
    string,
    SharedRequest<{ counts: AggregateCount[] }>
>();

function registerController<T>(
    key: string,
    entry: SharedRequest<T>,
    controller: AbortController,
    requests: Map<string, SharedRequest<T>>,
): void {
    entry.controllers.add(controller);

    const detach = () => {
        entry.controllers.delete(controller);
        controller.signal.removeEventListener('abort', detach);

        if (entry.controllers.size === 0) {
            entry.master.abort();
            requests.delete(key);
        }
    };

    controller.signal.addEventListener('abort', detach, { once: true });
}

function acquireSummary(
    key: string,
    endpoint: string,
    controller: AbortController,
    generation: number,
): Promise<ProfilingSummary> {
    const existing = summaryRequests.get(key);

    if (existing) {
        registerController(key, existing, controller, summaryRequests);

        return existing.promise;
    }

    const master = new AbortController();
    const controllers = new Set<AbortController>([controller]);
    const entry: SharedRequest<ProfilingSummary> = {
        master,
        controllers,
        promise: Promise.resolve(null as unknown as ProfilingSummary),
    };

    registerController(key, entry, controller, summaryRequests);

    entry.promise = (async () => {
        const response = await fetch(endpoint, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: master.signal,
        });

        if (!response.ok) {
            throw new Error('Unable to load community profiling information.');
        }

        return (await response.json()) as ProfilingSummary;
    })();

    entry.promise
        .then((payload) => {
            if (generation === cacheGeneration) {
                summaryCache.set(key, {
                    payload,
                    expiresAt: Date.now() + CACHE_TTL_MS,
                });
            }
        })
        .catch(() => undefined)
        .finally(() => {
            summaryRequests.delete(key);
        });

    return entry.promise;
}

function acquireHistory(
    key: string,
    endpoint: string,
    controller: AbortController,
    generation: number,
): Promise<HistoryItem[]> {
    const existing = historyRequests.get(key);

    if (existing) {
        registerController(key, existing, controller, historyRequests);

        return existing.promise;
    }

    const master = new AbortController();
    const controllers = new Set<AbortController>([controller]);
    const entry: SharedRequest<HistoryItem[]> = {
        master,
        controllers,
        promise: Promise.resolve([]),
    };

    registerController(key, entry, controller, historyRequests);

    entry.promise = (async () => {
        const response = await fetch(endpoint, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: master.signal,
        });

        if (!response.ok) {
            throw new Error('Unable to load profiling history.');
        }

        const payload = (await response.json()) as { data?: HistoryItem[] };

        return Array.isArray(payload.data) ? payload.data : [];
    })();

    entry.promise
        .then((payload) => {
            if (generation === cacheGeneration) {
                historyCache.set(key, {
                    payload,
                    expiresAt: Date.now() + CACHE_TTL_MS,
                });
            }
        })
        .catch(() => undefined)
        .finally(() => {
            historyRequests.delete(key);
        });

    return entry.promise;
}

function acquireAggregates(
    key: string,
    endpoint: string,
    controller: AbortController,
    generation: number,
): Promise<{ counts: AggregateCount[] }> {
    const existing = aggregateRequests.get(key);

    if (existing) {
        registerController(key, existing, controller, aggregateRequests);
        return existing.promise;
    }

    const master = new AbortController();
    const controllers = new Set<AbortController>([controller]);
    const entry: SharedRequest<{ counts: AggregateCount[] }> = {
        master,
        controllers,
        promise: Promise.resolve({ counts: [] }),
    };

    registerController(key, entry, controller, aggregateRequests);

    entry.promise = (async () => {
        const response = await fetch(endpoint, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: master.signal,
        });

        if (!response.ok) {
            throw new Error('Unable to load profiling counts.');
        }

        const payload = (await response.json()) as {
            counts?: AggregateCount[];
        };

        return { counts: Array.isArray(payload.counts) ? payload.counts : [] };
    })();

    entry.promise
        .then((payload) => {
            if (generation === cacheGeneration) {
                aggregateCache.set(key, {
                    payload,
                    expiresAt: Date.now() + CACHE_TTL_MS,
                });
            }
        })
        .catch(() => undefined)
        .finally(() => {
            aggregateRequests.delete(key);
        });

    return entry.promise;
}

export function invalidateProfilingCache(): void {
    cacheGeneration += 1;
    summaryCache.clear();
    historyCache.clear();
    aggregateCache.clear();

    for (const request of summaryRequests.values()) {
        request.master.abort();
    }

    for (const request of historyRequests.values()) {
        request.master.abort();
    }

    for (const request of aggregateRequests.values()) {
        request.master.abort();
    }

    summaryRequests.clear();
    historyRequests.clear();
    aggregateRequests.clear();
}

export default function ProfilingEditor({
    ownerType,
    ownerId,
    available,
    initialTab = 'rbim',
    showTabs = true,
    onDirtyChange,
    onNavigate,
    onSaved,
    onOpenResidentList,
    cacheIdentity = '',
}: {
    ownerType: OwnerType;
    ownerId: number | null;
    available: boolean;
    initialTab?: TabKey;
    showTabs?: boolean;
    onDirtyChange?: (dirty: boolean) => void;
    onNavigate?: (targetType: OwnerType, targetId: number) => void;
    onSaved?: () => void;
    onOpenResidentList?: (payload: ResidentListPayload) => void;
    cacheIdentity?: string;
}) {
    const [tab, setTab] = useState<TabKey>(initialTab);
    const [summary, setSummary] = useState<ProfilingSummary | null>(null);
    const [history, setHistory] = useState<HistoryItem[]>([]);
    const [loading, setLoading] = useState(false);
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState<DraftMap>({});
    const [notice, setNotice] = useState<Notice>(null);
    const [saving, setSaving] = useState(false);
    const [historyLoading, setHistoryLoading] = useState(false);
    const [aggregates, setAggregates] = useState<AggregateCount[]>([]);

    const dirty = useMemo(() => {
        if (!summary || !editing) {
            return false;
        }

        const original = buildDraftMap(summary.fields);

        return summary.fields.some((field) => {
            if (!field.can_edit) {
                return false;
            }

            return (
                JSON.stringify(draft[field.field_key]) !==
                JSON.stringify(original[field.field_key])
            );
        });
    }, [draft, editing, summary]);

    useEffect(() => {
        onDirtyChange?.(dirty);
    }, [dirty, onDirtyChange]);

    useEffect(() => {
        const warn = (event: BeforeUnloadEvent) => {
            if (dirty) {
                event.preventDefault();
            }
        };

        window.addEventListener('beforeunload', warn);

        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    useEffect(() => {
        setTab(initialTab);
        setEditing(false);
        setDraft({});
        setNotice(null);
        setSummary(null);
        setHistory([]);
        setAggregates([]);
    }, [initialTab, ownerId, ownerType]);

    const setErrorNotice = (message: string) =>
        setNotice({ type: 'error', message });

    const requestKey = `${cacheIdentity}|${ownerType}:${ownerId ?? 'none'}`;

    const load = useCallback(
        async (controller?: AbortController): Promise<void> => {
            if (ownerId === null || !available) {
                setSummary(null);
                return;
            }

            const activeController = controller ?? new AbortController();
            const generation = cacheGeneration;
            const cached = summaryCache.get(requestKey);

            if (cached) {
                setSummary(cached.payload);
                setDraft(buildDraftMap(cached.payload.fields));

                if (cached.expiresAt > Date.now()) {
                    setLoading(false);

                    return;
                }
            }

            setLoading(true);

            try {
                const payload = await acquireSummary(
                    requestKey,
                    endpointFor(ownerType, ownerId),
                    activeController,
                    generation,
                );

                if (activeController.signal.aborted) {
                    return;
                }

                setSummary(payload);
                setDraft(buildDraftMap(payload.fields));
            } catch (error) {
                if (
                    error instanceof DOMException &&
                    error.name === 'AbortError'
                ) {
                    return;
                }

                setNotice({
                    type: 'error',
                    message: 'Unable to load community profiling information.',
                });
            } finally {
                if (!activeController.signal.aborted) {
                    setLoading(false);
                }
            }
        },
        [available, ownerId, ownerType, requestKey],
    );

    useEffect(() => {
        const controller = new AbortController();
        void load(controller);

        return () => controller.abort();
    }, [load]);

    useEffect(() => {
        if (tab !== 'history' || ownerId === null || !available) {
            return;
        }

        const controller = new AbortController();
        const generation = cacheGeneration;
        const historyKey = `${requestKey}|history`;
        const cached = historyCache.get(historyKey);

        if (cached) {
            setHistory(cached.payload);

            if (cached.expiresAt > Date.now()) {
                return;
            }
        }

        setHistoryLoading(true);

        void acquireHistory(
            historyKey,
            `/admin/profiling/history?owner_type=${ownerType}&owner_id=${ownerId}`,
            controller,
            generation,
        )
            .then((payload) => {
                if (!controller.signal.aborted) {
                    setHistory(payload);
                }
            })
            .catch((error: unknown) => {
                if (
                    error instanceof DOMException &&
                    error.name === 'AbortError'
                ) {
                    return;
                }

                setNotice({
                    type: 'error',
                    message: 'Unable to load profiling history.',
                });
            })
            .finally(() => {
                if (!controller.signal.aborted) {
                    setHistoryLoading(false);
                }
            });

        return () => controller.abort();
    }, [available, ownerId, ownerType, requestKey, tab]);

    useEffect(() => {
        if (
            !available ||
            ownerId === null ||
            (ownerType !== 'family' && ownerType !== 'household')
        ) {
            setAggregates([]);
            return;
        }

        const controller = new AbortController();
        const generation = cacheGeneration;
        const key = `${cacheIdentity}|aggregates:${ownerType}:${ownerId}`;
        const cached = aggregateCache.get(key);

        if (cached) {
            setAggregates(cached.payload.counts);
            if (cached.expiresAt > Date.now()) {
                return;
            }
        }

        void acquireAggregates(
            key,
            `/admin/profiling/aggregates?owner_type=${ownerType}&owner_id=${ownerId}`,
            controller,
            generation,
        )
            .then((payload) => {
                if (!controller.signal.aborted) {
                    setAggregates(payload.counts);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setAggregates([]);
                }
            });

        return () => controller.abort();
    }, [available, cacheIdentity, ownerId, ownerType]);

    const selectTab = (next: TabKey) => {
        if (
            dirty &&
            !window.confirm(
                'Discard unsaved profiling changes before leaving this tab?',
            )
        ) {
            return;
        }

        setTab(next);
        setEditing(false);
    };

    const startEditing = () => {
        if (!summary) {
            return;
        }

        setDraft(buildDraftMap(summary.fields));
        setEditing(true);
        setNotice(null);
    };

    const cancelEditing = () => {
        if (dirty && !window.confirm('Discard unsaved profiling changes?')) {
            return;
        }

        setDraft(summary === null ? {} : buildDraftMap(summary.fields));
        setEditing(false);
        onDirtyChange?.(false);
    };

    const updateDraft = (fieldKey: string, patch: Partial<Draft>) => {
        setDraft((current) => ({
            ...current,
            [fieldKey]: {
                state:
                    patch.state ?? current[fieldKey]?.state ?? 'not_recorded',
                value:
                    patch.value !== undefined
                        ? patch.value
                        : (current[fieldKey]?.value ?? null),
            },
        }));
    };

    const save = async () => {
        if (!summary || ownerId === null) {
            return;
        }

        const changes = summary.fields.filter((field) => {
            if (!field.can_edit) {
                return false;
            }

            const original = initialDraft(field);
            const current = draft[field.field_key];

            return JSON.stringify(current) !== JSON.stringify(original);
        });

        if (changes.length === 0) {
            setEditing(false);
            return;
        }

        for (const field of changes) {
            const current = draft[field.field_key];

            if (current.state === 'recorded' && isBlank(current.value)) {
                setErrorNotice(`Enter a value for ${field.field.label}.`);
                return;
            }
        }

        setSaving(true);
        setNotice(null);

        try {
            const response = await fetch('/admin/profiling/values/batch', {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN':
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content ?? '',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    owner_type: ownerType,
                    owner_id: ownerId,
                    changes: changes.map((field) => {
                        const current = draft[field.field_key];

                        return {
                            field_key: field.field_key,
                            state: current.state,
                            value:
                                current.state === 'recorded'
                                    ? current.value
                                    : null,
                        };
                    }),
                }),
            });

            const payload = (await response.json().catch(() => ({}))) as
                | BatchSaveResponse
                | {
                      message?: string;
                      errors?: Record<string, string[]>;
                  };

            if (!response.ok) {
                const errors = 'errors' in payload ? payload.errors : undefined;
                const firstError = errors
                    ? Object.values(errors).flat()[0]
                    : undefined;

                throw new Error(
                    firstError ??
                        ('message' in payload ? payload.message : undefined) ??
                        'Unable to save profiling information.',
                );
            }

            if ('summary' in payload) {
                cacheGeneration += 1;
                summaryCache.clear();
                historyCache.clear();
                summaryCache.set(requestKey, {
                    payload: payload.summary,
                    expiresAt: Date.now() + CACHE_TTL_MS,
                });
                setSummary(payload.summary);
                setDraft(buildDraftMap(payload.summary.fields));
            }

            setNotice({
                type: 'success',
                message: 'Profiling information saved.',
            });
            setEditing(false);
            onDirtyChange?.(false);
            onSaved?.();
        } catch (error) {
            setErrorNotice(
                error instanceof Error
                    ? error.message
                    : 'Unable to save profiling information.',
            );
        } finally {
            setSaving(false);
        }
    };

    const clearField = async (field: ProfilingField): Promise<void> => {
        if (saving || field.owner_id === null) {
            return;
        }

        setSaving(true);
        setNotice(null);

        try {
            const response = await fetch('/admin/profiling/values', {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN':
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content ?? '',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    owner_type: field.owner_type,
                    owner_id: field.owner_id,
                    field_key: field.field_key,
                }),
            });

            if (!response.ok) {
                const payload = (await response.json().catch(() => ({}))) as {
                    message?: string;
                };

                throw new Error(
                    payload.message ?? 'Unable to clear the field.',
                );
            }

            cacheGeneration += 1;
            summaryCache.delete(requestKey);
            historyCache.delete(requestKey);
            await load();

            setDraft((current) => ({
                ...current,
                [field.field_key]: { state: 'not_recorded', value: null },
            }));
            setNotice({
                type: 'success',
                message: `${field.field.label} cleared.`,
            });
        } catch (error) {
            setErrorNotice(
                error instanceof Error
                    ? error.message
                    : 'Unable to clear the field.',
            );
        } finally {
            setSaving(false);
        }
    };

    if (!available) {
        return (
            <section className="border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs text-amber-700">
                Community profiling is temporarily unavailable. Please try again
                later.
            </section>
        );
    }

    if (ownerId === null) {
        return (
            <section className="border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs text-slate-600">
                Profiling information is unavailable for an unassigned record.
            </section>
        );
    }

    if (loading && summary === null) {
        return (
            <section
                className="border-line-soft bg-canvas animate-pulse rounded-xl border px-4 py-4"
                data-profiling-loading
            >
                {[0, 1, 2].map((item) => (
                    <div
                        key={item}
                        className="border-line-soft mb-3 rounded-lg border bg-white px-3 py-3"
                    >
                        <div className="bg-line-soft h-3 w-1/3 rounded" />
                        <div className="bg-line-soft mt-3 h-2.5 w-2/3 rounded" />
                        <div className="bg-line-soft mt-2 h-2.5 w-1/2 rounded" />
                    </div>
                ))}
            </section>
        );
    }

    if (!summary) {
        return (
            <section className="border-line-soft bg-canvas rounded-lg border px-4 py-3 text-xs">
                <p className="text-red-600">
                    Unable to load community profiling information.
                </p>
                <button
                    type="button"
                    onClick={() => void load()}
                    className="border-line text-ink mt-2 rounded-lg border px-3 py-1.5 font-medium"
                >
                    Retry
                </button>
            </section>
        );
    }

    const fields = summary.fields.filter((field) => field.category_key === tab);
    const completion =
        summary.completion.owner ?? summary.completion.individual;
    const tabCompletion = (key: CategoryKey): Completion | undefined => {
        const items = summary.fields.filter(
            (field) => field.category_key === key,
        );
        const eligible = items.filter(
            (field) =>
                !['unassigned', 'restricted', 'pending_configuration'].includes(
                    field.state,
                ),
        );
        const recorded = eligible.filter((field) =>
            ['recorded', 'unknown', 'not_applicable'].includes(field.state),
        ).length;

        if (eligible.length === 0) {
            return undefined;
        }

        return {
            applicable: eligible.length,
            recorded,
            not_recorded: eligible.length - recorded,
            status:
                recorded === eligible.length
                    ? 'recorded'
                    : recorded > 0
                      ? 'partially_recorded'
                      : 'not_recorded',
            phase5_status:
                recorded === eligible.length
                    ? 'complete'
                    : recorded > 0
                      ? 'incomplete'
                      : 'not_started',
            label_status:
                recorded === eligible.length
                    ? 'Complete'
                    : recorded > 0
                      ? 'Incomplete'
                      : 'Not Started',
            percentage: Math.round((recorded / eligible.length) * 100),
            missing_fields: [],
            pending_field_count: 0,
        };
    };
    const completionLevels = Object.entries(summary.completion) as Array<
        [string, Completion]
    >;
    const completionLevelLabel = (key: string): string =>
        key === 'owner'
            ? OWNER_LABELS[ownerType]
            : key === 'individual'
              ? 'Resident'
              : key.charAt(0).toUpperCase() + key.slice(1);
    const allMissingFields = completionLevels.flatMap(
        ([, value]) => value.missing_fields ?? [],
    );
    const missingOwnerId = (
        fieldKey: string,
        fieldOwnerType: OwnerType,
    ): number | null =>
        summary.fields.find(
            (field) =>
                field.field_key === fieldKey &&
                field.owner_type === fieldOwnerType,
        )?.owner_id ?? null;

    const openResidentList = async (count: AggregateCount) => {
        if (
            !onOpenResidentList ||
            ownerId === null ||
            (ownerType !== 'family' && ownerType !== 'household') ||
            count.count === null
        ) {
            return;
        }

        const response = await fetch(
            `/admin/profiling/aggregates/residents?owner_type=${ownerType}&owner_id=${ownerId}&indicator=${count.key}`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );

        if (!response.ok) {
            setErrorNotice(
                'Unable to load the residents included in this count.',
            );
            return;
        }

        const payload = (await response.json()) as {
            residents?: ProfilingResident[];
        };

        onOpenResidentList({
            indicator: count.key,
            label: count.label,
            ownerType,
            ownerId,
            residents: Array.isArray(payload.residents)
                ? payload.residents
                : [],
        });
    };

    const valueInput = (
        field: ProfilingField,
        definition: FieldDefinition,
        current: Draft,
    ) => {
        const input: ProfilingInput = definition.input ?? {
            input_type: definition.data_type,
            status: 'authoritative',
            searchable: false,
            allow_other: false,
            allow_none: false,
            supports_not_applicable: false,
            options: {},
            groups: {},
            indicators: {},
            note: null,
        };
        const inputType = input.input_type;
        const currentObject = objectValue(current.value);
        const firstOptions = Object.values(input.options ?? {})[0] ?? [];
        const legacy = Array.isArray(currentObject.legacy)
            ? (currentObject.legacy as unknown[]).map(displayValue)
            : [];
        const specification =
            typeof currentObject.specification === 'string'
                ? currentObject.specification
                : '';
        const update = (value: unknown) =>
            updateDraft(field.field_key, { value });

        if (inputType === 'single_select') {
            const option =
                typeof currentObject.option === 'string'
                    ? currentObject.option
                    : '';

            return (
                <div className="space-y-2">
                    {input.searchable ? (
                        <SearchableSelect
                            label={definition.label}
                            value={option}
                            options={firstOptions}
                            onChange={(value) =>
                                update({
                                    option: value,
                                    specification:
                                        value === 'other'
                                            ? specification
                                            : null,
                                })
                            }
                        />
                    ) : (
                        <select
                            aria-label={definition.label}
                            value={option}
                            onChange={(event) => {
                                const value = event.target.value;
                                update({
                                    option: value,
                                    specification:
                                        value === 'other'
                                            ? specification
                                            : null,
                                });
                            }}
                            className={inputClass}
                        >
                            <option value="">Select option</option>
                            {firstOptions.map((item) => (
                                <option key={item.value} value={item.value}>
                                    {item.label}
                                </option>
                            ))}
                        </select>
                    )}
                    {option === 'other' && (
                        <input
                            aria-label={`${definition.label} specification`}
                            value={specification}
                            onChange={(event) =>
                                update({
                                    option,
                                    specification: event.target.value,
                                })
                            }
                            placeholder="Please specify"
                            className={inputClass}
                        />
                    )}
                    {legacy.length > 0 && (
                        <p className="text-ink-muted text-[11px]">
                            Previous value kept for review: {legacy.join(', ')}
                        </p>
                    )}
                </div>
            );
        }

        if (inputType === 'multi_select') {
            const selected = Array.isArray(currentObject.options)
                ? (currentObject.options as unknown[]).filter(
                      (item): item is string => typeof item === 'string',
                  )
                : [];
            const noneSelected = selected.includes('none');

            return (
                <div className="space-y-2">
                    <div className="flex flex-wrap gap-2">
                        {firstOptions.map((item) => {
                            const checked = selected.includes(item.value);

                            return (
                                <label
                                    key={item.value}
                                    className="border-line flex items-center gap-1.5 rounded-lg border px-2 py-1 text-[11px]"
                                >
                                    <input
                                        type="checkbox"
                                        checked={checked}
                                        disabled={
                                            noneSelected &&
                                            item.value !== 'none'
                                        }
                                        onChange={(event) => {
                                            let next = event.target.checked
                                                ? [...selected, item.value]
                                                : selected.filter(
                                                      (value) =>
                                                          value !== item.value,
                                                  );

                                            if (
                                                item.value === 'none' &&
                                                event.target.checked
                                            ) {
                                                next = ['none'];
                                            }

                                            update({
                                                options: next,
                                                specification: next.includes(
                                                    'other',
                                                )
                                                    ? specification
                                                    : null,
                                            });
                                        }}
                                    />
                                    {item.label}
                                </label>
                            );
                        })}
                    </div>
                    {selected.includes('other') && (
                        <input
                            aria-label={`${definition.label} specification`}
                            value={specification}
                            onChange={(event) =>
                                update({
                                    options: selected,
                                    specification: event.target.value,
                                })
                            }
                            placeholder="Please specify"
                            className={inputClass}
                        />
                    )}
                    {legacy.length > 0 && (
                        <p className="text-ink-muted text-[11px]">
                            Previous value kept for review: {legacy.join(', ')}
                        </p>
                    )}
                </div>
            );
        }

        if (inputType === 'classified_select') {
            const groups = objectValue(currentObject.groups);

            return (
                <div className="space-y-2">
                    {Object.entries(input.groups ?? {}).map(([key, group]) => {
                        const options = input.options?.[group.set] ?? [];
                        const value =
                            typeof groups[key] === 'string'
                                ? String(groups[key])
                                : '';

                        return (
                            <div key={key}>
                                <p className="text-ink-muted mb-1 text-[11px]">
                                    {group.label}
                                </p>
                                <select
                                    aria-label={`${definition.label} ${group.label}`}
                                    value={value}
                                    onChange={(event) => {
                                        const next = event.target.value;
                                        update({
                                            groups: { ...groups, [key]: next },
                                            specification: Object.values({
                                                ...groups,
                                                [key]: next,
                                            }).includes('other')
                                                ? specification
                                                : null,
                                        });
                                    }}
                                    className={inputClass}
                                >
                                    <option value="">Select option</option>
                                    {options.map((item) => (
                                        <option
                                            key={item.value}
                                            value={item.value}
                                        >
                                            {item.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        );
                    })}
                    {Object.values(groups).includes('other') && (
                        <input
                            aria-label={`${definition.label} specification`}
                            value={specification}
                            onChange={(event) =>
                                update({
                                    groups,
                                    specification: event.target.value,
                                })
                            }
                            placeholder="Please specify"
                            className={inputClass}
                        />
                    )}
                    {legacy.length > 0 && (
                        <p className="text-ink-muted text-[11px]">
                            Previous value kept for review: {legacy.join(', ')}
                        </p>
                    )}
                </div>
            );
        }

        if (inputType === 'indicator_group') {
            const indicators = objectValue(currentObject.indicators);

            return (
                <div className="space-y-2">
                    {Object.entries(input.indicators ?? {}).map(
                        ([key, indicator]) => {
                            const options =
                                input.options?.[indicator.set] ?? [];
                            const status =
                                typeof indicators[key] === 'string'
                                    ? String(indicators[key])
                                    : '';

                            return (
                                <div key={key}>
                                    <p className="text-ink-muted mb-1 text-[11px]">
                                        {indicator.label}
                                    </p>
                                    <select
                                        aria-label={indicator.label}
                                        value={status}
                                        onChange={(event) => {
                                            const next = {
                                                ...indicators,
                                                [key]: event.target.value,
                                            };

                                            if (
                                                key === 'isy' &&
                                                event.target.value === 'yes' &&
                                                next.osy === 'yes'
                                            ) {
                                                next.osy = 'no';
                                            }

                                            if (
                                                key === 'osy' &&
                                                event.target.value === 'yes' &&
                                                next.isy === 'yes'
                                            ) {
                                                next.isy = 'no';
                                            }

                                            update({ indicators: next });
                                        }}
                                        className={inputClass}
                                    >
                                        <option value="">Select status</option>
                                        {options.map((item) => (
                                            <option
                                                key={item.value}
                                                value={item.value}
                                            >
                                                {item.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            );
                        },
                    )}
                    {definition.field_key === 'isy_osy' && (
                        <p className="text-ink-muted text-[10px]">
                            Record ISY and OSY separately. A resident cannot be
                            both. Confirm official age and eligibility criteria
                            before activation.
                        </p>
                    )}
                    {definition.field_key === 'day_care_snp' && (
                        <p className="text-ink-muted text-[10px]">
                            Record Day Care and SNP separately; both may be Yes.
                            Confirm the official meaning of SNP before
                            activation.
                        </p>
                    )}
                    {legacy.length > 0 && (
                        <p className="text-ink-muted text-[11px]">
                            Previous value kept for review: {legacy.join(', ')}
                        </p>
                    )}
                </div>
            );
        }

        if (inputType === 'boolean') {
            const boolean =
                current.value === true
                    ? 'yes'
                    : current.value === false
                      ? 'no'
                      : '';

            return (
                <select
                    aria-label={definition.label}
                    value={boolean}
                    onChange={(event) => update(event.target.value === 'yes')}
                    className={inputClass}
                >
                    <option value="">Select answer</option>
                    <option value="yes">Yes</option>
                    <option value="no">No</option>
                </select>
            );
        }

        if (inputType === 'long_text') {
            return (
                <textarea
                    aria-label={definition.label}
                    value={
                        typeof current.value === 'string' ? current.value : ''
                    }
                    onChange={(event) => update(event.target.value)}
                    rows={3}
                    className={inputClass}
                />
            );
        }

        if (
            inputType === 'short_text' ||
            inputType === 'integer' ||
            inputType === 'decimal'
        ) {
            return (
                <input
                    aria-label={definition.label}
                    type={inputType === 'short_text' ? 'text' : 'number'}
                    value={
                        typeof current.value === 'string' ||
                        typeof current.value === 'number'
                            ? String(current.value)
                            : ''
                    }
                    onChange={(event) => update(event.target.value)}
                    className={inputClass}
                />
            );
        }

        return null;
    };

    const virtualAggregateFields: ProfilingField[] =
        aggregates.length === 0
            ? []
            : (summary.catalog.fields ?? [])
                  .filter(
                      (definition) =>
                          definition.owner_type === 'resident' &&
                          ['pregnancy', 'isy_osy', 'day_care_snp'].includes(
                              definition.field_key,
                          ) &&
                          !summary.fields.some(
                              (field) =>
                                  field.field_key === definition.field_key,
                          ),
                  )
                  .map((definition) => ({
                      field_key: definition.field_key,
                      field: definition,
                      category_key: 'family_profile',
                      owner_type: 'resident',
                      owner_id: ownerId,
                      inherited: true,
                      state: 'not_recorded',
                      value: null,
                      source_label: 'Calculated from residents',
                      can_edit: false,
                      can_clear: false,
                  }));

    const displayFields = [...summary.fields, ...virtualAggregateFields].sort(
        (left, right) => left.field.display_order - right.field.display_order,
    );
    const renderedFields = displayFields.filter(
        (field) => field.category_key === tab,
    );

    return (
        <section
            className="border-line-soft overflow-hidden rounded-xl border"
            data-profiling-editor
        >
            <div className="border-line-soft flex flex-wrap items-center justify-between gap-3 border-b bg-slate-50 px-4 py-3">
                <div>
                    <p className="text-ink-strong text-xs font-semibold">
                        Community Profiling
                    </p>
                    <p className="text-ink-muted mt-0.5 text-[11px]">
                        {completion === undefined
                            ? 'Information is organized by profiling category.'
                            : `${completion.label_status} · ${completion.percentage}% · ${completion.recorded} of ${completion.applicable} applicable fields recorded`}
                    </p>
                    {completionLevels.length > 0 && (
                        <div className="mt-1 flex flex-wrap gap-1.5">
                            {completionLevels.map(([key, value]) => (
                                <span
                                    key={key}
                                    className="border-line-soft rounded-full border bg-white px-2 py-0.5 text-[10px] text-slate-600"
                                >
                                    {completionLevelLabel(key)}:{' '}
                                    {value.label_status} ({value.percentage}%)
                                </span>
                            ))}
                        </div>
                    )}
                </div>
                <div className="flex items-center gap-2">
                    {!editing && (
                        <button
                            type="button"
                            onClick={startEditing}
                            disabled={!fields.some((field) => field.can_edit)}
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
                                {saving ? 'Saving…' : 'Save Changes'}
                            </button>
                        </>
                    )}
                </div>
            </div>

            {showTabs && (
                <div className="scrollbar-slim border-line-soft flex gap-1 overflow-x-auto border-b px-3 py-2">
                    {TABS.map((item) => {
                        const completionForTab =
                            item.key === 'history'
                                ? undefined
                                : tabCompletion(item.key);

                        return (
                            <button
                                key={item.key}
                                type="button"
                                onClick={() => selectTab(item.key)}
                                className={`rounded-lg px-3 py-1.5 text-xs font-medium ${
                                    tab === item.key
                                        ? 'bg-brand text-white'
                                        : 'text-ink-muted hover:bg-canvas'
                                }`}
                            >
                                {item.label}
                                {completionForTab &&
                                    completionForTab.applicable > 0 && (
                                        <span className="ml-1 opacity-75">
                                            {completionForTab.recorded}/
                                            {completionForTab.applicable}
                                        </span>
                                    )}
                            </button>
                        );
                    })}
                </div>
            )}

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

            {!editing && allMissingFields.length > 0 && (
                <div
                    className="border-line-soft bg-canvas border-b px-4 py-2"
                    data-profiling-missing
                >
                    <p className="text-ink-muted text-[11px]">
                        Missing information: {allMissingFields.length}{' '}
                        applicable field
                        {allMissingFields.length === 1 ? '' : 's'} still need
                        attention.
                    </p>
                    <div className="mt-1 flex flex-wrap gap-1.5">
                        {allMissingFields.slice(0, 6).map((missing) => {
                            const targetId = missingOwnerId(
                                missing.field_key,
                                missing.owner_type,
                            );

                            return (
                                <button
                                    key={`${missing.owner_type}-${missing.field_key}`}
                                    type="button"
                                    disabled={targetId === null || !onNavigate}
                                    onClick={() =>
                                        targetId !== null &&
                                        onNavigate?.(
                                            missing.owner_type,
                                            targetId,
                                        )
                                    }
                                    className="border-line rounded-full border bg-white px-2 py-0.5 text-[10px] text-slate-600 disabled:opacity-60"
                                >
                                    {missing.label}
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}

            {completion !== undefined && completion.pending_field_count > 0 && (
                <p className="border-line-soft border-b bg-amber-50 px-4 py-2 text-[11px] text-amber-800">
                    {completion.coverage_note ??
                        'Pending configurations are excluded from completion.'}
                </p>
            )}

            <div className="space-y-3 px-4 py-4">
                {tab === 'history' && (
                    <>
                        {historyLoading && (
                            <p className="text-ink-muted text-xs">
                                Loading history…
                            </p>
                        )}
                        {!historyLoading && history.length === 0 && (
                            <p className="text-ink-muted text-xs">
                                No profiling changes have been recorded.
                            </p>
                        )}
                        {!historyLoading && history.length > 0 && (
                            <ul className="divide-y divide-slate-100">
                                {history.map((item) => (
                                    <li
                                        key={item.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2 text-xs"
                                    >
                                        <span className="text-ink-strong font-medium">
                                            {item.field_key}
                                        </span>
                                        <span className="text-ink-muted">
                                            {item.action.replace('_', ' ')} ·{' '}
                                            {item.actor?.name ?? 'System'} ·{' '}
                                            {item.occurred_at === null
                                                ? ''
                                                : new Date(
                                                      item.occurred_at,
                                                  ).toLocaleString()}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </>
                )}

                {tab !== 'history' && renderedFields.length === 0 && (
                    <p className="text-ink-muted text-xs">
                        No {TABS.find((item) => item.key === tab)?.label} fields
                        apply to this profile.
                    </p>
                )}

                {tab !== 'history' &&
                    renderedFields.map((field) => {
                        const definition = field.field;
                        const current =
                            draft[field.field_key] ?? initialDraft(field);
                        const editable = editing && field.can_edit;
                        const fieldAggregates = aggregates.filter(
                            (count) => count.field_key === field.field_key,
                        );
                        const isVirtualAggregate = virtualAggregateFields.some(
                            (item) => item.field_key === field.field_key,
                        );

                        return (
                            <div
                                key={field.field_key}
                                className="border-line-soft rounded-lg border px-3 py-3"
                            >
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <p className="text-ink-strong text-xs font-semibold">
                                            {definition.label}
                                        </p>
                                        <p className="text-ink-muted mt-0.5 text-[11px]">
                                            {OWNER_LABELS[field.owner_type]} ·{' '}
                                            {field.source_label}
                                            {field.inherited && ' · inherited'}
                                        </p>
                                    </div>
                                    <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-600">
                                        {STATE_LABELS[field.state]}
                                    </span>
                                </div>

                                {definition.description && (
                                    <p className="text-ink-muted mt-2 text-[11px]">
                                        {definition.description}
                                    </p>
                                )}

                                {fieldAggregates.length > 0 && (
                                    <div
                                        className="mt-2 flex flex-wrap items-center gap-2"
                                        data-profiling-counts={field.field_key}
                                    >
                                        {fieldAggregates.map((count) => (
                                            <span
                                                key={count.key}
                                                className="border-line-soft rounded-full border bg-white px-2 py-1 text-[11px]"
                                            >
                                                <span className="text-ink-muted">
                                                    {count.label}:{' '}
                                                </span>
                                                {count.count === null ? (
                                                    <span className="text-ink-muted">
                                                        {count.status ===
                                                        'restricted'
                                                            ? 'Restricted'
                                                            : 'Definition pending'}
                                                    </span>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            void openResidentList(
                                                                count,
                                                            )
                                                        }
                                                        className="text-brand font-semibold underline"
                                                        aria-label={`View residents for ${count.label}`}
                                                    >
                                                        {count.count}
                                                    </button>
                                                )}
                                            </span>
                                        ))}
                                        {fieldAggregates.some(
                                            (count) => count.count === null,
                                        ) && (
                                            <span className="text-ink-muted text-[10px]">
                                                {
                                                    fieldAggregates.find(
                                                        (count) =>
                                                            count.count ===
                                                            null,
                                                    )?.coverage_note
                                                }
                                            </span>
                                        )}
                                    </div>
                                )}

                                {field.state === 'pending_configuration' && (
                                    <p className="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-[11px] text-amber-800">
                                        {definition.pending_message ??
                                            'Official definition not yet confirmed.'}
                                    </p>
                                )}

                                {definition.source_type ===
                                    'existing_resident' && (
                                    <p className="text-ink-muted mt-2 text-[11px]">
                                        Managed in the authoritative resident
                                        record.
                                    </p>
                                )}

                                {field.state === 'restricted' && (
                                    <p className="text-ink-muted mt-2 text-[11px]">
                                        Restricted. You are not authorized to
                                        view this value.
                                    </p>
                                )}

                                {field.inherited &&
                                    !isVirtualAggregate &&
                                    field.owner_id !== null &&
                                    onNavigate && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onNavigate(
                                                    field.owner_type,
                                                    field.owner_id!,
                                                )
                                            }
                                            className="border-line text-ink mt-2 rounded-lg border px-2.5 py-1 text-[11px] font-medium"
                                        >
                                            Open{' '}
                                            {OWNER_LABELS[field.owner_type]}{' '}
                                            Profile
                                        </button>
                                    )}

                                {!editable &&
                                    !isVirtualAggregate &&
                                    definition.availability_status ===
                                        'available' &&
                                    field.state !== 'restricted' && (
                                        <p className="text-ink mt-2 text-xs">
                                            {field.state === 'recorded'
                                                ? definition.data_type ===
                                                  'boolean'
                                                    ? field.value === true
                                                        ? 'Yes'
                                                        : 'No'
                                                    : formatValue(
                                                          field.value,
                                                          definition,
                                                      )
                                                : '—'}
                                        </p>
                                    )}

                                {editable && (
                                    <div className="mt-3 space-y-2">
                                        <select
                                            aria-label={`${definition.label} state`}
                                            value={current.state}
                                            onChange={(event) =>
                                                updateDraft(field.field_key, {
                                                    state: event.target
                                                        .value as FieldState,
                                                    value: null,
                                                })
                                            }
                                            className={inputClass}
                                        >
                                            <option value="recorded">
                                                Recorded
                                            </option>
                                            <option value="unknown">
                                                Unknown
                                            </option>
                                            {definition.supports_not_applicable && (
                                                <option value="not_applicable">
                                                    Not Applicable
                                                </option>
                                            )}
                                            <option value="not_recorded">
                                                Not Recorded
                                            </option>
                                        </select>

                                        {field.can_clear &&
                                            field.owner_id !== null &&
                                            current.state !==
                                                'not_recorded' && (
                                                <button
                                                    type="button"
                                                    disabled={saving}
                                                    onClick={() =>
                                                        void clearField(field)
                                                    }
                                                    className="border-line text-ink-muted rounded-lg border px-2.5 py-1 text-[11px] disabled:opacity-50"
                                                >
                                                    Clear
                                                </button>
                                            )}

                                        {current.state === 'recorded' &&
                                            valueInput(
                                                field,
                                                definition,
                                                current,
                                            )}
                                    </div>
                                )}
                            </div>
                        );
                    })}
            </div>
        </section>
    );
}
