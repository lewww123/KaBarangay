import { Deferred, Head, router, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import AdminPageSkeleton from '@/components/AdminPageSkeleton';
import { FilterButton, FilterChips, FilterPopup, type FilterChip } from '@/components/FilterPopup';
import AdminLayout from '@/layouts/AdminLayout';

type Category = { key: string; label: string };
type Tab = 'overview' | 'demographics';
type TrendView = 'monthly' | 'yearly';
type DrilldownRecordType = 'resident' | 'household' | 'family';

type PurokRecord = {
    id: number;
    name: string;
    total: number;
    seniors: number;
    pwd: number;
    regular?: number;
    male?: number;
    female?: number;
    unknown_sex?: number;
    share?: number;
};

type PopulationStats = {
    totalResidents: number;
    seniorCitizens: number;
    pwdMembers: number;
    seniorAndPwd: number;
    regularResidents: number;
    households: number;
    families: number;
    inactiveResidents: number;
    pendingRegistrations: number;
    rejectedRegistrations: number;
    overallTotalResidents: number;
    showing: number;
    total: number;
};

type FilterOptions = {
    puroks: { id: number; name: string }[];
    sexes: { value: string; label: string }[];
    age_groups: { key: string; label: string; value?: string }[];
    sectors: { value: string; label: string }[];
};

type Filters = {
    purok_id: number | null;
    sex: string;
    age_group: string;
    sector: string;
};

type MetricItem = { label: string; count: number; key?: string };
type AgeItem = MetricItem & {
    male?: number;
    female?: number;
    other?: number;
    unknown_sex?: number;
};

type StatusBlock = {
    status?: string;
    label?: string;
    count?: number | null;
    items?: MetricItem[];
    message?: string | null;
    coverage_note?: string;
    owner_type?: string;
};

type ProfessionBlock = StatusBlock & {
    employment?: MetricItem[];
    occupation?: MetricItem[];
};

type IncomeSummary = {
    combined_monthly_income?: string | number | null;
    per_capita_monthly_income?: string | number | null;
    completeness_percentage?: number | null;
    recorded_count?: number | null;
};

type TrendPoint = {
    period_key: string;
    as_of: string;
    total_residents: number;
    senior_citizens: number;
    pwd_members: number;
    regular_residents: number;
    households: number;
    families: number;
    incomplete: boolean;
};

type Trends = {
    available: boolean;
    view?: string;
    message?: string | null;
    started_at?: string | null;
    series: TrendPoint[];
};

type AnalyticsError = {
    message: string;
    detail: string;
    sqlstate?: string | null;
    exception?: string;
    retryable?: boolean;
};

type AnalyticsSuccess = {
    error?: undefined;
    filters?: Filters;
    filter_options?: FilterOptions;
    demographics_categories?: Category[];
    overview: {
        total_residents: number;
        male?: number;
        female?: number;
        other_sex?: number;
        unknown_sex?: number;
        seniors?: number;
        pwd?: number;
        households?: number;
        families?: number;
    };
    demographics: {
        sex_distribution: MetricItem[];
        age_groups: AgeItem[];
    };
    education_youth: {
        education: StatusBlock;
        isy: StatusBlock;
        osy: StatusBlock;
        day_care?: StatusBlock;
        snp?: StatusBlock;
    };
    employment_livelihood: {
        profession: ProfessionBlock;
        livelihood: StatusBlock;
    };
    housing_environmental: Record<string, StatusBlock>;
    income_socioeconomic: {
        status?: string;
        message?: string | null;
        aggregate_only?: boolean;
        summary?: IncomeSummary;
        distribution?: MetricItem[];
        notes?: string[];
    };
    profiling_coverage: {
        available?: boolean;
        summary: {
            complete: number;
            incomplete: number;
            not_started: number;
            total: number;
        };
        categories: {
            key: string;
            label: string;
            completion_percentage: number;
            applicable: number;
            recorded: number;
            not_recorded: number;
        }[];
        pending_fields: { field_key: string; label: string; reason: string }[];
    };
    trends: Trends;
    meta: {
        generated_at?: string;
        total_matching_residents?: number;
        classification_notes?: Record<string, string>;
    };
};

type AnalyticsFailure = {
    error: AnalyticsError;
};

type Analytics = AnalyticsSuccess | AnalyticsFailure;

type DrilldownMeta = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
};

type DrilldownPayload = {
    metric: string;
    filters?: Filters;
    applied_filters?: Record<string, unknown>;
    record_type?: DrilldownRecordType;
    data: unknown[];
    meta: DrilldownMeta;
};

type ResidentRow = {
    id: string | number;
    name: string;
    sex: string | null;
    age: number | null;
    purok: string | null;
    address: string | null;
    sectors: string[];
};

type GroupRow = {
    id: string | number;
    code: string | null;
    name: string | null;
    head: string | null;
    purok: string | null;
    members_count: number | null;
};

type DrillState = {
    open: boolean;
    title: string;
    metric: string;
    recordType: DrilldownRecordType;
    loading: boolean;
    search: string;
    page: number;
    data?: DrilldownPayload;
    error?: string;
};

type Props = {
    stats?: PopulationStats;
    puroks?: PurokRecord[];
    analytics?: Analytics;
    filters: Filters;
    filter_options: FilterOptions;
    demographics_categories?: Category[];
};

type QueryPatch = {
    filters?: Filters;
    tab?: Tab;
    trendView?: TrendView;
    category?: string;
};

const DEFAULT_FILTERS: Filters = {
    purok_id: null,
    sex: 'all',
    age_group: 'all',
    sector: 'all',
};

const DEFAULT_CATEGORIES: Category[] = [
    { key: 'sex', label: 'Sex' },
    { key: 'age', label: 'Age groups' },
    { key: 'education_youth', label: 'Education & youth' },
    { key: 'employment_livelihood', label: 'Employment & livelihood' },
    { key: 'housing_environmental', label: 'Housing & environmental' },
    { key: 'income_socioeconomic', label: 'Income & socioeconomic' },
    { key: 'profiling_coverage', label: 'Profiling coverage' },
];

const DRILL_PER_PAGE = 15;

function analyticsErrorOf(value: Analytics | undefined): AnalyticsError | null {
    return value?.error ?? null;
}

function analyticsSuccessOf(
    value: Analytics | undefined,
): AnalyticsSuccess | null {
    if (!value || value.error) {
        return null;
    }

    return value;
}

const INITIAL_DRILL: DrillState = {
    open: false,
    title: '',
    metric: '',
    recordType: 'resident',
    loading: false,
    search: '',
    page: 1,
};

export default function Population(props: Props) {
    return (
        <Deferred
            data={['stats', 'puroks', 'analytics']}
            fallback={
                <AdminLayout active="population">
                    <AdminPageSkeleton metrics={4} />
                </AdminLayout>
            }
        >
            <PopulationContent {...props} />
        </Deferred>
    );
}

function PopulationContent({
    stats,
    puroks,
    analytics,
    filters: initialFilters,
    filter_options,
    demographics_categories,
}: Props) {
    const pageUrl = usePage().url;
    const analyticsError = useMemo(
        () => analyticsErrorOf(analytics),
        [analytics],
    );
    const rawAnalytics = analyticsSuccessOf(analytics);
    const [trendsOverride, setTrendsOverride] = useState<Trends | null>(null);
    const safeAnalytics = useMemo(() => {
        if (!rawAnalytics || !trendsOverride) {
            return rawAnalytics;
        }
        return { ...rawAnalytics, trends: trendsOverride };
    }, [rawAnalytics, trendsOverride]);
    const categories = useMemo<Category[]>(() => {
        const source =
            rawAnalytics?.demographics_categories ??
            demographics_categories ??
            DEFAULT_CATEGORIES;
        return source.length > 0 ? source : DEFAULT_CATEGORIES;
    }, [rawAnalytics?.demographics_categories, demographics_categories]);
    const categoryKeys = useMemo(
        () => categories.map((item) => item.key),
        [categories],
    );

    const [local, setLocal] = useState<Filters>(() =>
        filtersFromUrl(pageUrl, initialFilters),
    );
    const [draftFilters, setDraftFilters] = useState<Filters>(() =>
        filtersFromUrl(pageUrl, initialFilters),
    );
    const [filterOpen, setFilterOpen] = useState(false);
    const [tab, setTab] = useState<Tab>(() => parseTab(pageUrl));
    const [trendView, setTrendView] = useState<TrendView>(() =>
        parseTrendView(pageUrl),
    );
    const [category, setCategory] = useState<string>(() =>
        parseCategory(pageUrl, categoryKeys[0] ?? 'sex'),
    );
    const [analyticsLoading, setAnalyticsLoading] = useState(false);
    const [trendsLoading, setTrendsLoading] = useState(false);
    const [drill, setDrill] = useState<DrillState>(INITIAL_DRILL);
    const [debouncedSearch, setDebouncedSearch] = useState(drill.search);
    const analyticsSeq = useRef(0);
    const analyticsStale = useRef(false);
    const drillSeq = useRef(0);
    const trendSeq = useRef(0);
    const trendController = useRef<AbortController | null>(null);

    useEffect(() => {
        const params = searchParamsFromUrl(pageUrl);
        setTrendsOverride(null);
        setLocal(filtersFromParams(params, initialFilters));
        const nextTab = parseTabParam(params.get('tab'));
        const nextView = parseTrendViewParam(params.get('trend_view'));
        setTab(nextTab);
        setTrendView(nextView);
        const nextCategory = parseCategoryParam(
            params.get('category'),
            categoryKeys,
        );
        if (nextCategory) {
            setCategory(nextCategory);
        } else if (nextTab === 'demographics' && categoryKeys.length > 0) {
            setCategory(categoryKeys[0]);
        }
    }, [pageUrl]);

    useEffect(() => {
        if (
            categoryKeys.length > 0 &&
            !categoryKeys.includes(category) &&
            categoryKeys[0] !== undefined
        ) {
            setCategory(categoryKeys[0]);
        }
    }, [category, categoryKeys]);

    useEffect(() => {
        const closeOnBack = () => {
            setDrill((current) =>
                current.open ? { ...current, open: false } : current,
            );
        };
        if (typeof window !== 'undefined') {
            window.addEventListener('popstate', closeOnBack);
        }
        return () => {
            if (typeof window !== 'undefined') {
                window.removeEventListener('popstate', closeOnBack);
            }
        };
    }, []);

    useEffect(() => {
        const timer = window.setTimeout(() => {
            setDebouncedSearch(drill.search);
        }, 300);
        return () => window.clearTimeout(timer);
    }, [drill.search]);

    useEffect(() => {
        if (!drill.open) {
            return;
        }
        const controller = new AbortController();
        const requestId = ++drillSeq.current;
        setDrill((current) => ({
            ...current,
            loading: true,
            data: undefined,
            error: undefined,
        }));
        const params = new URLSearchParams();
        params.set('metric', drill.metric);
        params.set('record_type', drill.recordType);
        params.set('page', String(drill.page));
        params.set('per_page', String(DRILL_PER_PAGE));
        const search = debouncedSearch.trim();
        if (search !== '') {
            params.set('q', search);
        }
        appendFilterParams(params, local);

        fetch(`/admin/population/drilldown?${params.toString()}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error('Unable to load drill-down data.');
                }
                const json: unknown = await response.json();
                const payload = normalizeDrilldown(json);
                if (!payload) {
                    throw new Error('Unexpected drill-down response.');
                }
                if (requestId === drillSeq.current) {
                    setDrill((current) => ({
                        ...current,
                        loading: false,
                        data: payload,
                    }));
                }
            })
            .catch((error: unknown) => {
                if (requestId !== drillSeq.current) {
                    return;
                }
                if (
                    error instanceof DOMException &&
                    error.name === 'AbortError'
                ) {
                    return;
                }
                setDrill((current) => ({
                    ...current,
                    loading: false,
                    error:
                        error instanceof Error
                            ? error.message
                            : 'Unable to load drill-down data.',
                }));
            });

        return () => controller.abort();
    }, [
        drill.open,
        drill.metric,
        drill.recordType,
        debouncedSearch,
        drill.page,
        local,
    ]);

    const options = filter_options ?? safeAnalytics?.filter_options;
    const activeCategory =
        categoryKeys.includes(category) && categoryKeys[0] !== undefined
            ? category
            : (categoryKeys[0] ?? 'sex');

    const visibleFiltersFor = (t: Tab, cat: string): Array<keyof Filters> => {
        if (t === 'overview') return ['purok_id', 'sector', 'sex', 'age_group'];
        if (cat === 'sex') return ['purok_id', 'sector', 'age_group'];
        if (cat === 'age') return ['purok_id', 'sector', 'sex'];
        return ['purok_id', 'sector', 'sex', 'age_group'];
    };
    const isFilterDefault = (key: keyof Filters, value: Filters[keyof Filters]): boolean => {
        if (key === 'purok_id') return value === null;
        return value === 'all';
    };
    const visibleFilters = visibleFiltersFor(tab, activeCategory);
    const safeStats = stats ?? emptyStats();
    const rowData = puroks ?? [];
    const totalResidents = safeStats.totalResidents;
    const showingTotal =
        typeof safeStats.total === 'number' && Number.isFinite(safeStats.total)
            ? safeStats.total
            : safeStats.overallTotalResidents;
    const chartMax = Math.max(
        1,
        ...(safeAnalytics?.trends.series ?? []).map((point) =>
            Math.max(
                point.total_residents,
                point.senior_citizens,
                point.pwd_members,
                point.regular_residents,
            ),
        ),
    );

    const buildQuery = (patch: QueryPatch = {}) => {
        const nextFilters = patch.filters ?? local;
        const nextTab = patch.tab ?? tab;
        const nextView = patch.trendView ?? trendView;
        const nextCategory = patch.category ?? activeCategory;
        const query: Record<string, string | number> = {
            tab: nextTab,
            trend_view: nextView,
        };
        if (nextFilters.purok_id !== null) {
            query.purok_id = nextFilters.purok_id;
        }
        if (nextFilters.sex !== 'all') {
            query.sex = nextFilters.sex;
        }
        if (nextFilters.age_group !== 'all') {
            query.age_group = nextFilters.age_group;
        }
        if (nextFilters.sector !== 'all') {
            query.sector = nextFilters.sector;
        }
        if (nextTab === 'demographics' && nextCategory !== '') {
            query.category = nextCategory;
        }
        return query;
    };

    const syncUrl = (patch: QueryPatch) => {
        if (typeof window === 'undefined') {
            return;
        }
        const url = new URL(window.location.href);
        if (patch.tab) {
            url.searchParams.set('tab', patch.tab);
        }
        if (patch.category) {
            if ((patch.tab ?? tab) === 'demographics') {
                url.searchParams.set('category', patch.category);
            } else {
                url.searchParams.delete('category');
            }
        }
        if (patch.trendView) {
            url.searchParams.set('trend_view', patch.trendView);
        }
        window.history.replaceState(window.history.state, '', url);
    };

    const loadTrends = (view: TrendView) => {
        const requestId = ++trendSeq.current;
        trendController.current?.abort();
        const controller = new AbortController();
        trendController.current = controller;
        setTrendsLoading(true);
        const params = new URLSearchParams();
        params.set('trend_view', view);
        appendFilterParams(params, local);

        fetch(`/admin/population/trends?${params.toString()}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error('Unable to load population trends.');
                }
                const json = (await response.json()) as Trends;
                if (requestId === trendSeq.current) {
                    setTrendsOverride(json);
                }
            })
            .catch((error: unknown) => {
                if (
                    requestId !== trendSeq.current ||
                    (error instanceof DOMException &&
                        error.name === 'AbortError')
                ) {
                    return;
                }
                setTrendsOverride({
                    available: false,
                    view,
                    message:
                        'Historical population trends could not be loaded.',
                    started_at: null,
                    series: [],
                });
            })
            .finally(() => {
                if (requestId === trendSeq.current) {
                    setTrendsLoading(false);
                }
            });
    };

    const update = (patch: QueryPatch) => {
        syncUrl(patch);
        if (patch.filters) {
            setLocal(patch.filters);
        }
        if (patch.tab) {
            setTab(patch.tab);
        }
        if (patch.trendView) {
            setTrendView(patch.trendView);
        }
        if (patch.category) {
            setCategory(patch.category);
        }
        if (patch.trendView) {
            loadTrends(patch.trendView);
            return;
        }
        if (patch.tab === 'demographics' && analyticsStale.current) {
            const requestId = ++analyticsSeq.current;
            setAnalyticsLoading(true);
            router.get('/admin/population', buildQuery({ tab: patch.tab }), {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['analytics'],
                onStart: () => {
                    if (requestId === analyticsSeq.current) {
                        setAnalyticsLoading(true);
                    }
                },
                onFinish: () => {
                    if (requestId === analyticsSeq.current) {
                        analyticsStale.current = false;
                        setAnalyticsLoading(false);
                    }
                },
                onError: () => {
                    if (requestId === analyticsSeq.current) {
                        setAnalyticsLoading(false);
                    }
                },
            });
            return;
        }
        if (!patch.filters) {
            return;
        }
        if (tab !== 'demographics') {
            analyticsStale.current = true;
        }
        setTrendsOverride(null);
        loadTrends(trendView);
        const requestId = ++analyticsSeq.current;
        const includeAnalytics = tab === 'demographics';
        setAnalyticsLoading(includeAnalytics);
        router.get('/admin/population', buildQuery(patch), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: includeAnalytics
                ? ['stats', 'puroks', 'analytics', 'filters']
                : ['stats', 'puroks', 'filters'],
            onStart: () => {
                if (requestId === analyticsSeq.current) {
                    setAnalyticsLoading(includeAnalytics);
                }
            },
            onFinish: () => {
                if (requestId === analyticsSeq.current) {
                    if (includeAnalytics) {
                        analyticsStale.current = false;
                    }
                    setAnalyticsLoading(false);
                }
            },
            onError: () => {
                if (requestId === analyticsSeq.current) {
                    setAnalyticsLoading(false);
                }
            },
        });
    };

    const filterLabel = (key: keyof Filters): string =>
        ({ purok_id: 'Purok', sex: 'Sex', age_group: 'Age Group', sector: 'Sector' }[key]);

    const requestViewChange = (nextTab: Tab, nextCategory: string) => {
        const visible = visibleFiltersFor(nextTab, nextCategory);
        const incompatible = (Object.keys(local) as Array<keyof Filters>).filter(
            (key) => !visible.includes(key) && !isFilterDefault(key, local[key]),
        );
        let nextFilters = local;
        if (incompatible.length > 0) {
            const labels = incompatible.map(filterLabel).join(', ');
            const ok = window.confirm(
                `The active filter(s) ${labels} ${incompatible.length === 1 ? 'is' : 'are'} not applicable to this view. Clear ${incompatible.length === 1 ? 'it' : 'them'} and keep other compatible filters?`,
            );
            if (!ok) return;
            nextFilters = { ...local };
            for (const key of incompatible) {
                (nextFilters as Record<string, unknown>)[key] = DEFAULT_FILTERS[key];
            }
            setDraftFilters(nextFilters);
        }
        update({ tab: nextTab, category: nextCategory, filters: nextFilters !== local ? nextFilters : undefined });
    };

    const applyPopulationFilters = () => {
        setFilterOpen(false);
        update({ filters: { ...draftFilters } });
    };
    const resetPopulationFilters = () => {
        const next = { ...DEFAULT_FILTERS };
        setDraftFilters(next);
        setFilterOpen(false);
        update({ filters: next });
    };
    const closePopulationFilters = () => {
        setDraftFilters({ ...local });
        setFilterOpen(false);
    };

    const openDrill = (
        metric: string,
        title: string,
        recordType: DrilldownRecordType = 'resident',
    ) => {
        drillSeq.current += 1;
        setDebouncedSearch('');
        setDrill({
            open: true,
            title,
            metric,
            recordType,
            loading: true,
            search: '',
            page: 1,
            data: undefined,
            error: undefined,
        });
    };

    const closeDrill = () => {
        drillSeq.current += 1;
        setDrill((current) => ({ ...current, open: false, loading: false }));
    };

    const retryAnalytics = () => {
        const requestId = ++analyticsSeq.current;
        setAnalyticsLoading(true);
        router.reload({
            only: ['analytics'],
            onFinish: () => {
                if (requestId === analyticsSeq.current) {
                    analyticsStale.current = false;
                    setAnalyticsLoading(false);
                }
            },
            onError: () => {
                if (requestId === analyticsSeq.current) {
                    setAnalyticsLoading(false);
                }
            },
        });
    };

    const populationFilterChips: FilterChip[] = (Object.keys(local) as Array<keyof Filters>)
        .filter((key) => !isFilterDefault(key, local[key]))
        .map((key) => {
            const value = local[key];
            let display = String(value ?? '');
            if (key === 'purok_id') display = options?.puroks?.find((p) => p.id === value)?.name ?? `Purok ${value}`;
            if (key === 'sex') display = options?.sexes?.find((s) => s.value === value)?.label ?? display;
            if (key === 'age_group') display = options?.age_groups?.find((g) => (g.key ?? g.value) === value)?.label ?? display;
            if (key === 'sector') display = options?.sectors?.find((s) => s.value === value)?.label ?? display;
            return { key, label: filterLabel(key), value: display };
        });

    return (
        <>
            <Head title="Population Monitoring" />
            <AdminLayout active="population">
                <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-brand-deep text-2xl font-semibold">
                            Population Monitoring
                        </h1>
                        <p className="mt-1 text-sm text-[#9b765a]">
                            Authoritative population analytics, coverage, and
                            drill-downs for the current barangay.
                        </p>
                    </div>
                    {safeAnalytics?.meta?.generated_at && (
                        <p className="text-ink-faint text-xs">
                            As of {formatDate(safeAnalytics.meta.generated_at)}
                        </p>
                    )}
                </div>

                <div className="mb-4 flex flex-wrap items-center gap-2">
                    <FilterButton
                        onClick={() => {
                            setDraftFilters({ ...local });
                            setFilterOpen(true);
                        }}
                        activeCount={populationFilterChips.length}
                        busy={analyticsLoading}
                    />
                    <FilterChips
                        chips={populationFilterChips}
                        onRemove={(key) => {
                            const next = { ...local, [key]: (DEFAULT_FILTERS as any)[key] };
                            setDraftFilters(next);
                            update({ filters: next });
                        }}
                        onClearAll={() => {
                            const next = { ...DEFAULT_FILTERS };
                            setDraftFilters(next);
                            update({ filters: next });
                        }}
                    />
                </div>

                <FilterPopup
                    open={filterOpen}
                    onClose={closePopulationFilters}
                    onApply={applyPopulationFilters}
                    onReset={resetPopulationFilters}
                    title="Population Filters"
                    description="Select applicable filters for the current view, then apply."
                    busy={analyticsLoading}
                >
                    {visibleFilters.includes('purok_id') ? (
                        <FilterSelect
                            label="Purok"
                            value={String(draftFilters.purok_id ?? 'all')}
                            onChange={(value) => setDraftFilters({ ...draftFilters, purok_id: value === 'all' ? null : Number(value) })}
                            options={[{ value: 'all', label: 'All puroks' }, ...(options?.puroks ?? []).map((purok) => ({ value: String(purok.id), label: purok.name }))]}
                        />
                    ) : null}
                    {visibleFilters.includes('sex') ? (
                        <FilterSelect
                            label="Sex"
                            value={draftFilters.sex}
                            onChange={(value) => setDraftFilters({ ...draftFilters, sex: value })}
                            options={options?.sexes ?? [{ value: 'all', label: 'All sexes' }]}
                        />
                    ) : null}
                    {visibleFilters.includes('age_group') ? (
                        <FilterSelect
                            label="Age Group"
                            value={draftFilters.age_group}
                            onChange={(value) => setDraftFilters({ ...draftFilters, age_group: value })}
                            options={(options?.age_groups ?? []).map((item) => ({ value: item.key ?? item.value ?? 'all', label: item.label }))}
                        />
                    ) : null}
                    {visibleFilters.includes('sector') ? (
                        <FilterSelect
                            label="Sector"
                            value={draftFilters.sector}
                            onChange={(value) => setDraftFilters({ ...draftFilters, sector: value })}
                            options={options?.sectors ?? [{ value: 'all', label: 'All residents' }]}
                        />
                    ) : null}
                </FilterPopup>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <SummaryCard
                        title="Total Residents"
                        value={totalResidents}
                        type="residents"
                        onClick={() => openDrill('total', 'Total Residents')}
                    />
                    <SummaryCard
                        title="Senior Citizens"
                        value={safeStats.seniorCitizens}
                        type="senior"
                        onClick={() => openDrill('senior', 'Senior Citizens')}
                    />
                    <SummaryCard
                        title="PWD Members"
                        value={safeStats.pwdMembers}
                        type="pwd"
                        onClick={() => openDrill('pwd', 'PWD Members')}
                    />
                    <SummaryCard
                        title="Regular Residents"
                        value={safeStats.regularResidents}
                        type="regular"
                        onClick={() =>
                            openDrill('regular', 'Regular Residents')
                        }
                    />
                </div>

                {analyticsError && (
                    <div
                        role="alert"
                        className="mt-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p className="font-semibold">
                                    {analyticsError.message}
                                </p>
                                <p className="mt-1 text-xs text-red-700">
                                    {analyticsError.detail}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={retryAnalytics}
                                disabled={analyticsLoading}
                                className="rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-medium text-red-700 hover:bg-red-100 disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                {analyticsLoading
                                    ? 'Retrying…'
                                    : 'Retry analytics'}
                            </button>
                        </div>
                    </div>
                )}

                <div className="text-ink-faint mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
                    <span>
                        Showing {safeStats.showing} of {showingTotal} residents.
                    </span>
                    {analyticsLoading && (
                        <span className="text-[#a7846b]">Updating...</span>
                    )}
                </div>

                <div className="mt-5 border-b border-[#c2cbd4]">
                    <div className="flex gap-1" role="tablist">
                        <TabButton
                            active={tab === 'overview'}
                            label="Overview"
                            onClick={() => requestViewChange('overview', activeCategory)}
                        />
                        <TabButton
                            active={tab === 'demographics'}
                            label="Demographics"
                            onClick={() => requestViewChange('demographics', activeCategory)}
                        />
                    </div>
                </div>

                {tab === 'overview' ? (
                    <div className="mt-5 space-y-5">
                        <p className="text-ink-muted text-sm">
                            Households{' '}
                            <button
                                type="button"
                                onClick={() =>
                                    openDrill(
                                        'households',
                                        'Households',
                                        'household',
                                    )
                                }
                                className="text-brand-deep font-semibold underline"
                            >
                                {safeStats.households}
                            </button>{' '}
                            • Families{' '}
                            <button
                                type="button"
                                onClick={() =>
                                    openDrill('families', 'Families', 'family')
                                }
                                className="text-brand-deep font-semibold underline"
                            >
                                {safeStats.families}
                            </button>
                        </p>

                        <section>
                            <h2 className="text-brand-deep mb-3 text-lg font-semibold">
                                Purok Breakdown
                            </h2>
                            <div className="overflow-hidden rounded-xl border border-[#c2cbd4] bg-white">
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[700px]">
                                        <thead className="bg-[#eee7dc]">
                                            <tr>
                                                <TableHead>Purok</TableHead>
                                                <TableHead>Total</TableHead>
                                                <TableHead>Seniors</TableHead>
                                                <TableHead>PWD</TableHead>
                                                <TableHead>
                                                    Distribution
                                                </TableHead>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rowData.map((purok) => {
                                                const share = sharePercent(
                                                    purok.share,
                                                );
                                                return (
                                                    <tr
                                                        key={purok.id}
                                                        className="border-b border-[#eee9e2] last:border-0"
                                                    >
                                                        <td className="text-ink-strong px-4 py-3 text-sm font-semibold">
                                                            {purok.name}
                                                        </td>
                                                        <td className="text-brand-deep px-4 py-3 text-sm font-semibold">
                                                            {purok.total}
                                                        </td>
                                                        <td className="text-ink-muted px-4 py-3 text-sm">
                                                            {purok.seniors}
                                                        </td>
                                                        <td className="text-ink-muted px-4 py-3 text-sm">
                                                            {purok.pwd}
                                                        </td>
                                                        <td className="px-4 py-3">
                                                            <div className="flex items-center gap-3">
                                                                <div className="h-2 flex-1 overflow-hidden rounded-full bg-[#e8e1d7]">
                                                                    <div
                                                                        className="h-full rounded-full bg-[#6fbd5f]"
                                                                        style={{
                                                                            width: `${share}%`,
                                                                        }}
                                                                    />
                                                                </div>
                                                                <span className="text-ink-muted w-12 text-right text-xs">
                                                                    {share.toFixed(
                                                                        1,
                                                                    )}
                                                                    %
                                                                </span>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                            {rowData.length === 0 && (
                                                <tr>
                                                    <td
                                                        colSpan={5}
                                                        className="text-ink-faint px-4 py-8 text-center text-sm"
                                                    >
                                                        No puroks have been
                                                        defined for this
                                                        barangay yet.
                                                    </td>
                                                </tr>
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </section>

                        <TrendChart
                            trends={safeAnalytics?.trends}
                            view={trendView}
                            max={chartMax}
                            loading={trendsLoading || analyticsLoading}
                            onViewChange={(nextView) => {
                                if (nextView !== trendView) {
                                    update({ trendView: nextView });
                                }
                            }}
                        />

                        <p className="text-ink-faint text-xs">
                            Excluded from totals: inactive{' '}
                            {safeStats.inactiveResidents} • pending{' '}
                            {safeStats.pendingRegistrations} • rejected{' '}
                            {safeStats.rejectedRegistrations}
                        </p>
                    </div>
                ) : (
                    <div className="mt-5 space-y-5">
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="flex flex-wrap gap-1 rounded-xl border border-line-soft bg-surface p-1" role="tablist" aria-label="Demographic categories">
                                {categories.map((item) => (
                                    <button
                                        key={item.key}
                                        type="button"
                                        role="tab"
                                        aria-selected={activeCategory === item.key}
                                        onClick={() => requestViewChange('demographics', item.key)}
                                        className={`rounded-lg px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition ${activeCategory === item.key ? 'bg-brand text-white' : 'text-ink-muted hover:bg-white hover:text-ink-strong'}`}
                                    >
                                        {item.label}
                                    </button>
                                ))}
                            </div>
                            {analyticsLoading && (
                                <span className="text-ink-faint text-xs">Updating...</span>
                            )}
                        </div>

                        {analyticsError ? (
                            <div className="text-ink-faint rounded-xl border border-[#c2cbd4] bg-white px-5 py-4 text-sm">
                                Analytics are unavailable. Use Retry analytics
                                above after the underlying issue is resolved.
                            </div>
                        ) : !safeAnalytics ? (
                            <div className="text-ink-faint rounded-xl border border-[#c2cbd4] bg-white px-5 py-4 text-sm">
                                Loading analytics...
                            </div>
                        ) : (
                            <DemographicsContent
                                analytics={safeAnalytics}
                                category={activeCategory}
                                demographicsTotal={Math.max(
                                    1,
                                    safeAnalytics.overview.total_residents ||
                                        totalResidents,
                                )}
                                onDrill={openDrill}
                            />
                        )}
                    </div>
                )}

                <DrilldownModal
                    state={drill}
                    onClose={closeDrill}
                    onUpdate={(patch) =>
                        setDrill((current) => ({ ...current, ...patch }))
                    }
                />
            </AdminLayout>
        </>
    );
}

function DemographicsContent({
    analytics,
    category,
    demographicsTotal,
    onDrill,
}: {
    analytics: AnalyticsSuccess;
    category: string;
    demographicsTotal: number;
    onDrill: (
        metric: string,
        title: string,
        recordType?: DrilldownRecordType,
    ) => void;
}) {
    if (category === 'sex') {
        return (
            <Card title="Sex Distribution">
                {analytics.demographics.sex_distribution.map((item) => (
                    <BarRow
                        key={item.label}
                        label={item.label}
                        value={item.count}
                        max={demographicsTotal}
                        onClick={() =>
                            onDrill(sexMetric(item), `${item.label} residents`)
                        }
                    />
                ))}
            </Card>
        );
    }

    if (category === 'age') {
        return (
            <Card title="Age Groups">
                <div className="space-y-2">
                    {analytics.demographics.age_groups.map((item) => (
                        <BarRow
                            key={item.label}
                            label={item.label}
                            value={item.count}
                            max={demographicsTotal}
                            onClick={() =>
                                onDrill(
                                    `age:${item.key ?? item.label}`,
                                    `${item.label} residents`,
                                )
                            }
                        />
                    ))}
                </div>
                {analytics.meta.classification_notes?.age_groups && (
                    <p className="text-ink-faint mt-3 text-xs">
                        {analytics.meta.classification_notes.age_groups}
                    </p>
                )}
            </Card>
        );
    }

    if (category === 'education_youth') {
        return (
            <div className="grid grid-cols-1 gap-4 xl:grid-cols-3">
                <Card title="Educational Attainment">
                    <StatusList block={analytics.education_youth.education} />
                </Card>
                <Card title="Youth &amp; Child Indicators">
                    <Indicator block={analytics.education_youth.isy} />
                    <div className="mt-3">
                        <Indicator block={analytics.education_youth.osy} />
                    </div>
                    <div className="mt-3">
                        <Indicator block={analytics.education_youth.day_care} />
                    </div>
                    <div className="mt-3">
                        <Indicator block={analytics.education_youth.snp} />
                    </div>
                </Card>
                <Card title="Coverage Notes">
                    <p className="text-ink-muted text-sm">
                        Indicators count only confirmed Yes statuses from
                        matching active residents with enabled/authorized
                        configuration. Pending or unavailable fields are not
                        fabricated.
                    </p>
                </Card>
            </div>
        );
    }

    if (category === 'employment_livelihood') {
        const profession = analytics.employment_livelihood.profession;
        return (
            <div className="grid grid-cols-1 gap-4 xl:grid-cols-3">
                <Card title="Employment Status">
                    <StatusList
                        block={{
                            ...profession,
                            items: profession.employment ?? [],
                        }}
                    />
                </Card>
                <Card title="Occupation">
                    <StatusList
                        block={{
                            ...profession,
                            items: profession.occupation ?? [],
                        }}
                    />
                </Card>
                <Card title="Livelihood">
                    <StatusList
                        block={analytics.employment_livelihood.livelihood}
                    />
                </Card>
            </div>
        );
    }

    if (category === 'housing_environmental') {
        return (
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                {Object.entries(analytics.housing_environmental).map(
                    ([key, block]) => (
                        <Card key={key} title={labelize(key)}>
                            <StatusList block={block} />
                        </Card>
                    ),
                )}
            </div>
        );
    }

    if (category === 'income_socioeconomic') {
        const income = analytics.income_socioeconomic;
        return (
            <Card title="Authorized Aggregates">
                {income.status !== 'available' ? (
                    <Pending message={income.message ?? 'Restricted'} />
                ) : (
                    <div className="space-y-3">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <Metric
                                label="Combined Monthly"
                                value={formatMoney(
                                    income.summary?.combined_monthly_income,
                                )}
                            />
                            <Metric
                                label="Per Capita Monthly"
                                value={formatMoney(
                                    income.summary?.per_capita_monthly_income,
                                )}
                            />
                            <Metric
                                label="Completeness"
                                value={`${income.summary?.completeness_percentage ?? 0}%`}
                            />
                            <Metric
                                label="Recorded"
                                value={String(
                                    income.summary?.recorded_count ?? 0,
                                )}
                            />
                        </div>
                        <StatusList
                            block={{
                                status: 'available',
                                items: income.distribution ?? [],
                            }}
                        />
                        <ul className="text-ink-faint list-disc pl-5 text-xs">
                            {(income.notes ?? []).map((note) => (
                                <li key={note}>{note}</li>
                            ))}
                        </ul>
                    </div>
                )}
            </Card>
        );
    }

    if (category === 'profiling_coverage') {
        const coverage = analytics.profiling_coverage;
        return (
            <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
                <Card title="Overall Status">
                    <BarRow
                        label="Complete"
                        value={coverage.summary.complete}
                        max={Math.max(1, coverage.summary.total)}
                    />
                    <BarRow
                        label="Incomplete"
                        value={coverage.summary.incomplete}
                        max={Math.max(1, coverage.summary.total)}
                    />
                    <BarRow
                        label="Not started"
                        value={coverage.summary.not_started}
                        max={Math.max(1, coverage.summary.total)}
                    />
                </Card>
                <Card title="Category Coverage">
                    <div className="space-y-2">
                        {coverage.categories.map((item) => (
                            <BarRow
                                key={item.key}
                                label={item.label}
                                value={item.completion_percentage}
                                max={100}
                                suffix="%"
                            />
                        ))}
                    </div>
                    {coverage.pending_fields.length > 0 && (
                        <p className="text-ink-faint mt-3 text-xs">
                            Pending/restricted fields excluded:{' '}
                            {coverage.pending_fields
                                .map((field) => field.label)
                                .join(', ')}
                        </p>
                    )}
                </Card>
            </div>
        );
    }

    return <Pending message="This category is not available." />;
}

function TrendChart({
    trends,
    view,
    max,
    loading,
    onViewChange,
}: {
    trends: Trends | undefined;
    view: TrendView;
    max: number;
    loading: boolean;
    onViewChange: (view: TrendView) => void;
}) {
    const series = trends?.series ?? [];
    const width = 640;
    const height = 180;
    const left = 42;
    const right = 18;
    const top = 14;
    const bottom = 34;
    const plotWidth = width - left - right;
    const plotHeight = height - top - bottom;
    const step = series.length > 1 ? plotWidth / (series.length - 1) : 0;
    const x = (index: number) =>
        series.length === 1 ? left + plotWidth / 2 : left + index * step;
    const y = (value: number) =>
        top + (1 - Math.min(value, max) / max) * plotHeight;
    const linePoints = (
        key:
            | 'total_residents'
            | 'senior_citizens'
            | 'pwd_members'
            | 'regular_residents',
    ) => series.map((point, index) => `${x(index)},${y(point[key])}`).join(' ');

    return (
        <div className="rounded-xl border border-[#c2cbd4] bg-white p-4">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="text-brand-deep text-lg font-semibold">
                        Population Trend
                    </h2>
                    <p className="text-ink-faint text-xs">
                        Authoritative historical snapshots only.
                    </p>
                </div>
                <div className="flex gap-1 rounded-lg bg-[#f3eee6] p-1">
                    <button
                        type="button"
                        onClick={() => onViewChange('monthly')}
                        className={`rounded px-3 py-1 text-xs font-semibold ${view === 'monthly' ? 'text-brand-deep bg-white shadow-sm' : 'text-ink-muted'}`}
                    >
                        Monthly
                    </button>
                    <button
                        type="button"
                        onClick={() => onViewChange('yearly')}
                        className={`rounded px-3 py-1 text-xs font-semibold ${view === 'yearly' ? 'text-brand-deep bg-white shadow-sm' : 'text-ink-muted'}`}
                    >
                        Yearly
                    </button>
                </div>
            </div>
            {loading ? (
                <p className="text-ink-faint text-sm">Loading trend data...</p>
            ) : !trends?.available || series.length === 0 ? (
                <Pending
                    message={
                        trends?.message ??
                        'Trend data is unavailable for this selection.'
                    }
                />
            ) : (
                <>
                    <div className="overflow-x-auto">
                        <svg
                            viewBox={`0 0 ${width} ${height}`}
                            className="h-44 w-full min-w-[520px]"
                            role="img"
                            aria-label="Population trend chart"
                        >
                            {[0, 0.5, 1].map((ratio) => (
                                <line
                                    key={ratio}
                                    x1={left}
                                    x2={width - right}
                                    y1={top + ratio * plotHeight}
                                    y2={top + ratio * plotHeight}
                                    stroke="#e8e1d7"
                                    strokeWidth={1}
                                />
                            ))}
                            <text
                                x={4}
                                y={top + 4}
                                className="text-ink-faint text-[10px]"
                            >
                                {max}
                            </text>
                            <text
                                x={4}
                                y={top + plotHeight + 4}
                                className="text-ink-faint text-[10px]"
                            >
                                0
                            </text>
                            <polyline
                                points={linePoints('total_residents')}
                                fill="none"
                                stroke="#3db85a"
                                strokeWidth={3}
                            />
                            <polyline
                                points={linePoints('senior_citizens')}
                                fill="none"
                                stroke="#579fea"
                                strokeWidth={2}
                            />
                            <polyline
                                points={linePoints('pwd_members')}
                                fill="none"
                                stroke="#e4ad25"
                                strokeWidth={2}
                            />
                            <polyline
                                points={linePoints('regular_residents')}
                                fill="none"
                                stroke="#9b8065"
                                strokeWidth={2}
                            />
                            {series.map((point, index) => (
                                <circle
                                    key={point.period_key}
                                    cx={x(index)}
                                    cy={y(point.total_residents)}
                                    r={4}
                                    fill="#ffffff"
                                    stroke="#3db85a"
                                    strokeWidth={2}
                                    strokeDasharray={
                                        point.incomplete ? '3 2' : undefined
                                    }
                                />
                            ))}
                            {series.length > 0 && (
                                <>
                                    <text
                                        x={x(0)}
                                        y={height - 10}
                                        textAnchor="start"
                                        className="text-ink-faint text-[10px]"
                                    >
                                        {series[0]?.period_key ?? ''}
                                    </text>
                                    <text
                                        x={x(series.length - 1)}
                                        y={height - 10}
                                        textAnchor="end"
                                        className="text-ink-faint text-[10px]"
                                    >
                                        {series[series.length - 1]
                                            ?.period_key ?? ''}
                                    </text>
                                </>
                            )}
                        </svg>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-4 text-xs">
                        <Legend color="#3db85a" label="Total residents" />
                        <Legend color="#579fea" label="Senior citizens" />
                        <Legend color="#e4ad25" label="PWD members" />
                        <Legend color="#9b8065" label="Regular residents" />
                        {trends.started_at && (
                            <span className="text-ink-faint">
                                Snapshots since {formatDate(trends.started_at)}
                            </span>
                        )}
                        {series.some((point) => point.incomplete) && (
                            <span className="text-[#8a6500]">
                                Current period is incomplete.
                            </span>
                        )}
                    </div>
                </>
            )}
        </div>
    );
}

function DrilldownModal({
    state,
    onClose,
    onUpdate,
}: {
    state: DrillState;
    onClose: () => void;
    onUpdate: (patch: Partial<DrillState>) => void;
}) {
    if (!state.open) {
        return null;
    }
    const meta = state.data?.meta;
    const currentPage = meta?.current_page ?? state.page;
    const lastPage = Math.max(1, meta?.last_page ?? 1);
    const recordLabel = recordTypeLabel(state.recordType);
    const appliedFilters = appliedFilterEntries(state.data);

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4"
            role="dialog"
            aria-modal="true"
            aria-label={`${state.title} drill-down`}
        >
            <div className="max-h-[85vh] w-full max-w-5xl overflow-hidden rounded-xl bg-white shadow-xl">
                <div className="flex items-start justify-between gap-3 border-b px-4 py-3">
                    <div>
                        <h3 className="text-brand-deep text-lg font-semibold">
                            {state.title}
                        </h3>
                        <p className="text-ink-faint text-xs">
                            {recordLabel} drill-down; sensitive income and
                            health details are not exposed.
                        </p>
                        {appliedFilters.length > 0 && (
                            <div className="mt-2 flex flex-wrap gap-1">
                                {appliedFilters.map((filter) => (
                                    <span
                                        key={filter.label}
                                        className="bg-surface text-ink-muted rounded px-2 py-1 text-[11px]"
                                    >
                                        {filter.label}: {filter.value}
                                    </span>
                                ))}
                            </div>
                        )}
                    </div>
                    <div className="flex shrink-0 gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="border-line rounded border px-3 py-1 text-sm"
                        >
                            Back
                        </button>
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded bg-[#2f6f4e] px-3 py-1 text-sm font-semibold text-white"
                        >
                            Close
                        </button>
                    </div>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3">
                    <input
                        type="search"
                        value={state.search}
                        onChange={(event) =>
                            onUpdate({ search: event.target.value, page: 1 })
                        }
                        placeholder="Search records"
                        className="text-ink w-full max-w-sm rounded-lg border border-[#c2cbd4] px-3 py-2 text-sm"
                    />
                    <div className="flex items-center gap-2 text-xs">
                        <button
                            type="button"
                            disabled={state.loading || currentPage <= 1}
                            onClick={() =>
                                onUpdate({ page: Math.max(1, currentPage - 1) })
                            }
                            className="border-line rounded border px-3 py-1 disabled:opacity-50"
                        >
                            Previous
                        </button>
                        <span className="text-ink-muted">
                            page {currentPage} of {lastPage}
                        </span>
                        <button
                            type="button"
                            disabled={state.loading || currentPage >= lastPage}
                            onClick={() => onUpdate({ page: currentPage + 1 })}
                            className="border-line rounded border px-3 py-1 disabled:opacity-50"
                        >
                            Next
                        </button>
                    </div>
                </div>
                <div className="max-h-[58vh] overflow-auto p-4">
                    {state.loading ? (
                        <p className="text-ink-faint text-sm">Loading...</p>
                    ) : state.error ? (
                        <p className="text-sm text-red-700">{state.error}</p>
                    ) : state.recordType === 'resident' ? (
                        <table className="w-full min-w-[700px] text-sm">
                            <thead>
                                <tr className="text-ink-faint border-b text-left text-xs uppercase">
                                    <th className="py-2 pr-2">Name</th>
                                    <th className="py-2 pr-2">Sex</th>
                                    <th className="py-2 pr-2">Age</th>
                                    <th className="py-2 pr-2">Purok</th>
                                    <th className="py-2 pr-2">Address</th>
                                    <th className="py-2">Sectors</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(state.data?.data ?? []).map(
                                    (value, index) => {
                                        const row = residentFrom(value);
                                        return (
                                            <tr
                                                key={`${row.id}-${index}`}
                                                className="border-b last:border-0"
                                            >
                                                <td className="py-2 pr-2">
                                                    <a
                                                        href={`/admin/residents?tab=all&resident_id=${row.id}`}
                                                        className="text-brand-deep underline"
                                                    >
                                                        {row.name}
                                                    </a>
                                                </td>
                                                <td className="py-2 pr-2">
                                                    {row.sex ?? '—'}
                                                </td>
                                                <td className="py-2 pr-2">
                                                    {row.age ?? '—'}
                                                </td>
                                                <td className="py-2 pr-2">
                                                    {row.purok ?? '—'}
                                                </td>
                                                <td className="py-2 pr-2">
                                                    {row.address ?? '—'}
                                                </td>
                                                <td className="py-2">
                                                    {row.sectors.join(', ') ||
                                                        '—'}
                                                </td>
                                            </tr>
                                        );
                                    },
                                )}
                                {(state.data?.data ?? []).length === 0 && (
                                    <tr>
                                        <td
                                            className="text-ink-faint py-4"
                                            colSpan={6}
                                        >
                                            No matching residents.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    ) : (
                        <table className="w-full min-w-[620px] text-sm">
                            <thead>
                                <tr className="text-ink-faint border-b text-left text-xs uppercase">
                                    <th className="py-2 pr-2">Code</th>
                                    <th className="py-2 pr-2">Name</th>
                                    <th className="py-2 pr-2">Head</th>
                                    <th className="py-2 pr-2">Purok</th>
                                    <th className="py-2">Members</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(state.data?.data ?? []).map(
                                    (value, index) => {
                                        const row = groupFrom(value);
                                        return (
                                            <tr
                                                key={`${row.id}-${index}`}
                                                className="border-b last:border-0"
                                            >
                                                <td className="py-2 pr-2">
                                                    {row.code ?? '—'}
                                                </td>
                                                <td className="py-2 pr-2">
                                                    {row.name ?? row.id}
                                                </td>
                                                <td className="py-2 pr-2">
                                                    {row.head ?? '—'}
                                                </td>
                                                <td className="py-2 pr-2">
                                                    {row.purok ?? '—'}
                                                </td>
                                                <td className="py-2">
                                                    {row.members_count ?? '—'}
                                                </td>
                                            </tr>
                                        );
                                    },
                                )}
                                {(state.data?.data ?? []).length === 0 && (
                                    <tr>
                                        <td
                                            className="text-ink-faint py-4"
                                            colSpan={5}
                                        >
                                            No matching{' '}
                                            {recordLabel.toLowerCase()} records.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    )}
                </div>
                <div className="text-ink-faint border-t px-4 py-2 text-xs">
                    {meta?.total ?? 0} matching {recordLabel.toLowerCase()}{' '}
                    records
                </div>
            </div>
        </div>
    );
}

function TabButton({
    active,
    label,
    onClick,
}: {
    active: boolean;
    label: string;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            role="tab"
            aria-selected={active}
            onClick={onClick}
            className={`-mb-px border-b-2 px-4 py-2 text-sm font-semibold ${active ? 'text-brand-deep border-[#3db85a]' : 'border-transparent text-[#9b765a]'}`}
        >
            {label}
        </button>
    );
}

function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="rounded-xl border border-[#c2cbd4] bg-white p-4">
            <h3 className="text-brand-deep mb-3 text-sm font-semibold">
                {title}
            </h3>
            {children}
        </div>
    );
}

function Metric({ label, value }: { label: string; value: string }) {
    return (
        <div className="bg-surface rounded-lg p-3">
            <p className="text-ink-faint text-xs tracking-wide uppercase">
                {label}
            </p>
            <p className="text-brand-deep mt-1 text-sm font-semibold">
                {value}
            </p>
        </div>
    );
}

function Pending({ message }: { message: string }) {
    return (
        <p className="rounded-lg bg-[#fff7ea] px-3 py-2 text-sm text-[#8a6500]">
            {message}
        </p>
    );
}

function Legend({ color, label }: { color: string; label: string }) {
    return (
        <span className="text-ink-muted flex items-center gap-1">
            <span
                className="inline-block h-2 w-2 rounded-full"
                style={{ backgroundColor: color }}
            />
            {label}
        </span>
    );
}

function StatusList({ block }: { block?: StatusBlock | null }) {
    if (!block || block.status !== 'available') {
        return <Pending message={block?.message ?? 'Data unavailable.'} />;
    }
    const items = block.items ?? [];
    if (items.length === 0) {
        return <p className="text-ink-faint text-sm">No records available.</p>;
    }
    const max = Math.max(1, ...items.map((item) => Math.max(0, item.count)));
    return (
        <div className="space-y-2">
            {items.map((item) => (
                <BarRow
                    key={item.label}
                    label={item.label}
                    value={Math.max(0, item.count)}
                    max={max}
                />
            ))}
        </div>
    );
}

function Indicator({ block }: { block?: StatusBlock | null }) {
    if (!block) {
        return <Pending message="Data unavailable." />;
    }
    const tone =
        block.status === 'available' ? 'text-brand-deep' : 'text-[#8a6500]';
    return (
        <div className="bg-surface rounded-lg p-3">
            <p className="text-ink-faint text-xs tracking-wide uppercase">
                {block.label ?? 'Indicator'}
            </p>
            <p className={`mt-1 text-lg font-semibold ${tone}`}>
                {block.status === 'available'
                    ? (block.count ?? '—')
                    : (block.status ?? 'unavailable')}
            </p>
            {block.message && (
                <p className="text-ink-faint mt-1 text-xs">{block.message}</p>
            )}
            {block.coverage_note && (
                <p className="text-ink-faint mt-1 text-xs">
                    {block.coverage_note}
                </p>
            )}
        </div>
    );
}

function BarRow({
    label,
    value,
    max,
    onClick,
    suffix = '',
}: {
    label: string;
    value: number;
    max: number;
    onClick?: () => void;
    suffix?: string;
}) {
    const pct = max > 0 ? Math.min((value / max) * 100, 100) : 0;
    const inner = (
        <div className="py-1">
            <div className="mb-1 flex items-center justify-between gap-3 text-xs">
                <span className="text-ink">{label}</span>
                <span className="text-brand-deep font-semibold">
                    {value}
                    {suffix}
                </span>
            </div>
            <div className="h-2 overflow-hidden rounded-full bg-[#e8e1d7]">
                <div
                    className="h-full rounded-full bg-[#6fbd5f]"
                    style={{ width: `${pct}%` }}
                />
            </div>
        </div>
    );
    return onClick ? (
        <button
            type="button"
            onClick={onClick}
            className="hover:bg-surface/60 block w-full rounded-md px-1 text-left"
        >
            {inner}
        </button>
    ) : (
        inner
    );
}

function FilterSelect({
    label,
    value,
    onChange,
    options,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    options: { value: string; label: string }[];
}) {
    return (
        <label className="text-ink-faint block text-xs">
            <span className="mb-1 block font-semibold tracking-wide uppercase">
                {label}
            </span>
            <select
                value={value}
                onChange={(event) => onChange(event.target.value)}
                className="text-ink w-full rounded-lg border border-[#c2cbd4] bg-white px-3 py-2 text-sm"
            >
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
        </label>
    );
}

function SummaryCard({
    title,
    value,
    type,
    onClick,
}: {
    title: string;
    value: number;
    type: 'residents' | 'senior' | 'pwd' | 'regular';
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="rounded-xl border border-line-soft bg-white p-4 text-left shadow-sm transition hover:border-brand/30 hover:bg-brand-soft/20"
        >
            <p className="text-[11px] font-semibold tracking-wide text-ink-muted uppercase">
                {title}
            </p>
            <p className="mt-1 text-2xl font-semibold text-brand-deep">{value.toLocaleString()}</p>
            <p className="mt-1 text-xs font-medium text-brand">View residents</p>
        </button>
    );
}

function TableHead({ children }: { children: ReactNode }) {
    return (
        <th className="px-4 py-3 text-left text-xs font-semibold tracking-wide text-[#a7846b] uppercase">
            {children}
        </th>
    );
}

function searchParamsFromUrl(url: string): URLSearchParams {
    const base =
        typeof window === 'undefined'
            ? 'http://localhost'
            : window.location.origin;
    return new URL(url, base).searchParams;
}

function filtersFromUrl(
    url: string,
    fallback: Filters = DEFAULT_FILTERS,
): Filters {
    return filtersFromParams(searchParamsFromUrl(url), fallback);
}

function filtersFromParams(
    params: URLSearchParams,
    fallback: Filters = DEFAULT_FILTERS,
): Filters {
    return {
        purok_id: params.has('purok_id')
            ? parsePositiveInt(params.get('purok_id'))
            : fallback.purok_id,
        sex: params.get('sex') ?? fallback.sex,
        age_group: params.get('age_group') ?? fallback.age_group,
        sector: params.get('sector') ?? fallback.sector,
    };
}

function parsePositiveInt(value: string | null): number | null {
    if (value === null || value === '') {
        return null;
    }
    const parsed = Number(value);
    return Number.isFinite(parsed) && parsed > 0 ? Math.floor(parsed) : null;
}

function parseTab(url: string): Tab {
    return parseTabParam(searchParamsFromUrl(url).get('tab'));
}

function parseTabParam(value: string | null): Tab {
    return value === 'demographics' ? 'demographics' : 'overview';
}

function parseTrendView(url: string): TrendView {
    return parseTrendViewParam(searchParamsFromUrl(url).get('trend_view'));
}

function parseTrendViewParam(value: string | null): TrendView {
    return value === 'yearly' ? 'yearly' : 'monthly';
}

function parseCategory(url: string, fallback: string): string {
    const params = searchParamsFromUrl(url);
    return parseCategoryParam(params.get('category'), [fallback]) ?? fallback;
}

function parseCategoryParam(
    value: string | null,
    keys: string[],
): string | null {
    return value !== null && keys.includes(value) ? value : null;
}

function appendFilterParams(params: URLSearchParams, filters: Filters) {
    if (filters.purok_id !== null) {
        params.set('purok_id', String(filters.purok_id));
    }
    if (filters.sex !== 'all') {
        params.set('sex', filters.sex);
    }
    if (filters.age_group !== 'all') {
        params.set('age_group', filters.age_group);
    }
    if (filters.sector !== 'all') {
        params.set('sector', filters.sector);
    }
}

function emptyStats(): PopulationStats {
    return {
        totalResidents: 0,
        seniorCitizens: 0,
        pwdMembers: 0,
        seniorAndPwd: 0,
        regularResidents: 0,
        households: 0,
        families: 0,
        inactiveResidents: 0,
        pendingRegistrations: 0,
        rejectedRegistrations: 0,
        overallTotalResidents: 0,
        showing: 0,
        total: 0,
    };
}

function sexMetric(item: MetricItem): string {
    const key = item.key ?? item.label.toLowerCase();
    if (key === 'unknown') {
        return 'unknown_sex';
    }
    if (key === 'other' || key === 'other/unspecified') {
        return 'other_sex';
    }
    return key;
}

function sharePercent(share: number | undefined): number {
    const value = Number.isFinite(share) ? (share as number) : 0;
    if (value > 0 && value <= 1) {
        return value * 100;
    }
    return Math.max(0, Math.min(value, 100));
}

function formatMoney(value: string | number | null | undefined): string {
    if (value === null || value === undefined) {
        return 'Suppressed/Unavailable';
    }
    if (typeof value === 'number' && !Number.isFinite(value)) {
        return 'Suppressed/Unavailable';
    }
    if (typeof value === 'string' && value.trim() === '') {
        return 'Suppressed/Unavailable';
    }
    return `PHP ${value}`;
}

function formatDate(value: string | null | undefined): string {
    if (!value) {
        return '';
    }
    const parsed = new Date(value);
    return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString();
}

function labelize(key: string): string {
    return key
        .replace(/_/g, ' ')
        .replace(/\b\w/g, (match) => match.toUpperCase());
}

function asRecord(value: unknown): Record<string, unknown> | null {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return null;
    }
    return value as Record<string, unknown>;
}

function text(value: unknown, fallback = ''): string {
    if (typeof value === 'string') {
        return value;
    }
    if (typeof value === 'number' && Number.isFinite(value)) {
        return String(value);
    }
    return fallback;
}

function nullableText(value: unknown): string | null {
    if (typeof value !== 'string' || value.trim() === '') {
        return null;
    }
    return value;
}

function numberValue(value: unknown, fallback: number): number {
    if (typeof value === 'number' && Number.isFinite(value)) {
        return Math.round(value);
    }
    if (typeof value === 'string' && value.trim() !== '') {
        const parsed = Number(value);
        if (Number.isFinite(parsed)) {
            return Math.round(parsed);
        }
    }
    return fallback;
}

function nullableNumber(value: unknown): number | null {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    const parsed = typeof value === 'number' ? value : Number(value);
    return Number.isFinite(parsed) ? Math.round(parsed) : null;
}

function parseRecordType(value: unknown): DrilldownRecordType {
    return value === 'household' || value === 'family' ? value : 'resident';
}

function recordTypeLabel(type: DrilldownRecordType): string {
    if (type === 'household') {
        return 'Household';
    }
    if (type === 'family') {
        return 'Family';
    }
    return 'Resident';
}

function normalizeDrilldown(value: unknown): DrilldownPayload | null {
    const record = asRecord(value);
    if (
        !record ||
        typeof record.metric !== 'string' ||
        !Array.isArray(record.data)
    ) {
        return null;
    }
    const meta = asRecord(record.meta) ?? {};
    const rawFilters = asRecord(record.filters);
    const applied = asRecord(record.applied_filters);
    const filters: Filters | undefined = rawFilters
        ? {
              purok_id: nullableNumber(rawFilters.purok_id),
              sex: text(rawFilters.sex, 'all'),
              age_group: text(rawFilters.age_group, 'all'),
              sector: text(rawFilters.sector, 'all'),
          }
        : undefined;

    return {
        metric: record.metric,
        filters,
        applied_filters: applied ?? undefined,
        record_type: parseRecordType(record.record_type),
        data: record.data,
        meta: {
            current_page: Math.max(1, numberValue(meta.current_page, 1)),
            last_page: Math.max(1, numberValue(meta.last_page, 1)),
            per_page: Math.max(1, numberValue(meta.per_page, DRILL_PER_PAGE)),
            total: Math.max(0, numberValue(meta.total, 0)),
        },
    };
}

function appliedFilterEntries(
    payload: DrilldownPayload | undefined,
): { label: string; value: string }[] {
    if (!payload) {
        return [];
    }
    const labels: Record<string, string> = {
        purok_id: 'Purok',
        sex: 'Sex',
        age_group: 'Age group',
        sector: 'Sector',
        q: 'Search',
    };
    const entries: { label: string; value: string }[] = [];
    for (const [key, label] of Object.entries(labels)) {
        const raw = payload.applied_filters?.[key];
        const valueText = text(raw, '');
        if (valueText !== '' && valueText !== 'all') {
            entries.push({ label, value: valueText });
        }
    }
    return entries;
}

function idValue(value: unknown): string | number {
    if (typeof value === 'number' && Number.isFinite(value)) {
        return value;
    }
    if (typeof value === 'string' && value !== '') {
        return value;
    }
    return '';
}

function residentFrom(value: unknown): ResidentRow {
    const record = asRecord(value) ?? {};
    const sectors = Array.isArray(record.sectors)
        ? record.sectors.map((item) => text(item)).filter((item) => item !== '')
        : [];
    return {
        id: idValue(record.id),
        name: text(record.name, '—'),
        sex: nullableText(record.sex),
        age: nullableNumber(record.age),
        purok: nullableText(record.purok),
        address: nullableText(record.address),
        sectors,
    };
}

function groupFrom(value: unknown): GroupRow {
    const record = asRecord(value) ?? {};
    return {
        id: idValue(record.id),
        code: nullableText(record.code),
        name: nullableText(record.name),
        head: nullableText(record.head) ?? nullableText(record.head_name),
        purok: nullableText(record.purok),
        members_count:
            nullableNumber(record.members_count) ??
            nullableNumber(record.total_members),
    };
}
