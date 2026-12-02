import { Deferred, Head, router } from '@inertiajs/react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { toPng } from 'html-to-image';
import { jsPDF } from 'jspdf';
import AdminPageSkeleton from '@/components/AdminPageSkeleton';
import AdminLayout from '@/layouts/AdminLayout';

type CountPoint = { label: string; count: number };
type Filters = {
    period: string;
    date: string;
    date_from: string;
    date_to: string;
    category: string;
};
type ProfilingFilter = {
    purok_id: number | null;
    sex: string;
    age_group: string;
    sector: string;
    paper_size: string;
    orientation: string;
    date_from: string | null;
    date_to: string | null;
    search?: string;
};
type ProfilingTable = {
    report_key: string;
    title: string;
    filters: ProfilingFilter;
    metrics: { label: string; value: string | number }[];
    tables: {
        key: string;
        title: string;
        columns: string[];
        rows: (string | number)[][];
        paginator: { current_page: number; last_page: number; per_page: number; total: number; from: number; to: number };
    }[];
    notes?: string[];
};
type ProfilingReport = {
    report_key: string;
    title: string;
    generated_at_display: string;
    as_of: string;
    filters: ProfilingFilter;
    barangay: {
        name: string;
        municipality?: string;
        province?: string;
        barangay_logo_url?: string | null;
        city_logo_url?: string | null;
    };
    signatories: { role: string; name: string; position: string }[];
    paper: { size: string; orientation: string };
    sections: any[];
    notes?: string[];
};
type AmountPoint = { label: string; amount: number; count: number };
type Paginator<T> = { data: T[]; current_page: number; last_page: number; total: number; links?: any[]; prev_page_url: string | null; next_page_url: string | null };
type RevenueRow = { id: string | number; reference: string; resident_name: string; certificate_type: string; amount: number; payment_status: string; confirmation_date: string; or_number: string; request_status: string };
type ReleasedRow = { id: number; reference: string; resident_name: string; certificate_type: string; date_requested: string; date_released: string; payment_amount: number; payment_status: string; or_number: string; issuance_id?: number | null };
type Props = {
    filters: Filters;
    window: { from: string; to: string; label: string; timezone: string; boundary: string };
    population?: { metrics: Record<string, number>; sectors: CountPoint[]; distribution_note: string };
    certificates?: { count: number; trend: CountPoint[]; by_type: CountPoint[]; meaning: string };
    lupon?: { count: number; trend: CountPoint[]; by_type: CountPoint[]; meaning: string };
    programs?: { count: number; trend: CountPoint[]; by_category: CountPoint[]; attendance: CountPoint[] };
    financial?: { available: boolean; revenue: { amount: number; paid_count: number; waived_count: number; recorded_count: number; by_certificate_type: AmountPoint[]; trend: AmountPoint[] }; released: { count: number; by_type: CountPoint[]; trend: CountPoint[]; basis: string }; meaning: string };
    revenueDetails?: { paginator: Paginator<RevenueRow> };
    releasedDetails?: { paginator: Paginator<ReleasedRow> };
    certificateReportFilters?: { search: string; certificate_type: string; payment_status: string };
    profiling?: { report_types: { key: string; label: string }[]; selected_report_type: string; filters: ProfilingFilter; filter_options?: { puroks: { id: number; name: string }[]; age_groups: { key: string; label: string }[] }; preview?: ProfilingReport };
    profilingTable?: ProfilingTable;
};

const categoryLabels: Record<string, string> = {
    all: 'All reports',
    population: 'Population reports',
    certificates: 'Certificate reports',
    lupon: 'Lupon reports',
    programs: 'Programs & attendance reports',
    financial: 'Financial reports',
};

export default function Reports({
    filters: initialFilters,
    window: reportWindow,
    population = { metrics: {}, sectors: [], distribution_note: '' },
    certificates = { count: 0, trend: [], by_type: [], meaning: '' },
    lupon = { count: 0, trend: [], by_type: [], meaning: '' },
    programs = { count: 0, trend: [], by_category: [], attendance: [] },
    financial = { available: true, revenue: { amount: 0, paid_count: 0, waived_count: 0, recorded_count: 0, by_certificate_type: [], trend: [] }, released: { count: 0, by_type: [], trend: [], basis: '' }, meaning: '' },
    revenueDetails,
    releasedDetails,
    certificateReportFilters,
    profiling,
    profilingTable,
}: Props) {
    const [filters, setFilters] = useState(initialFilters);
    const [loading, setLoading] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [certFilters, setCertFilters] = useState({ search: certificateReportFilters?.search ?? '', certificate_type: certificateReportFilters?.certificate_type ?? '', payment_status: certificateReportFilters?.payment_status ?? 'all' });
    const [pFilters, setPFilters] = useState<ProfilingFilter>(profiling?.filters ?? { purok_id: null, sex: 'all', age_group: 'all', sector: 'all', paper_size: 'A4', orientation: 'portrait', date_from: null, date_to: null, search: '' });
    const [reportType, setReportType] = useState(profiling?.selected_report_type ?? 'barangay_population');
    const [reportSearch, setReportSearch] = useState(profiling?.filters?.search ?? '');
    const [reportPage, setReportPage] = useState(profilingTable?.tables?.[0]?.paginator?.current_page ?? 1);
    const [preview, setPreview] = useState<ProfilingReport | undefined>(undefined);
    const [previewOpen, setPreviewOpen] = useState(false);
    const [pLoading, setPLoading] = useState(false);
    const [pError, setPError] = useState<string | null>(null);
    const [tableLoading, setTableLoading] = useState(false);
    const [tableError, setTableError] = useState<string | null>(null);
    const printRef = useRef<HTMLDivElement>(null);
    const certPrintRef = useRef<HTMLDivElement>(null);
    const [certPreview, setCertPreview] = useState<ProfilingReport | undefined>(undefined);
    const [certPreviewKind, setCertPreviewKind] = useState<'revenue' | 'released'>('revenue');
    const [certPLoading, setCertPLoading] = useState(false);
    const [certPError, setCertPError] = useState<string | null>(null);
    const [actionModal, setActionModal] = useState<{ title: string; body: any } | null>(null);
    const tableReqId = useRef(0);
    const didMount = useRef(false);

    const profilingQuery = (next: { reportType?: string; pFilters?: ProfilingFilter; reportPage?: number; reportSearch?: string }) => {
        const type = next.reportType ?? reportType;
        const pf = next.pFilters ?? pFilters;
        const page = next.reportPage ?? reportPage;
        const search = (next.reportSearch ?? reportSearch).trim();
        const qs: Record<string, any> = { ...filters, ...certFilters, report_type: type, report_page: page };
        Object.entries(pf).forEach(([k, v]) => {
            if (k === 'search') return;
            if (v !== null && v !== '' && v !== 'all') qs[k] = v;
        });
        if (search !== '') qs.search = search;
        return qs;
    };

    const loadProfilingTable = (next: { reportType?: string; pFilters?: ProfilingFilter; reportPage?: number; reportSearch?: string }) => {
        const req = ++tableReqId.current;
        setTableError(null);
        router.get('/admin/reports', profilingQuery(next), {
            only: ['profilingTable', 'profiling'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
            onStart: () => setTableLoading(true),
            onFinish: () => { if (req === tableReqId.current) setTableLoading(false); },
            onError: () => { if (req === tableReqId.current) { setTableLoading(false); setTableError('Unable to load report data.'); } },
        });
    };

    useEffect(() => {
        if (!didMount.current) { didMount.current = true; return; }
        const timer = window.setTimeout(() => {
            setReportPage(1);
            loadProfilingTable({ reportSearch, reportPage: 1 });
        }, 350);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [reportSearch]);

    const onReportTypeChange = (nextType: string) => {
        setReportType(nextType); setReportPage(1); setReportSearch('');
        loadProfilingTable({ reportType: nextType, reportPage: 1, reportSearch: '' });
    };
    const onReportFilterChange = (key: keyof ProfilingFilter, value: any) => {
        const next = { ...pFilters, [key]: value };
        setPFilters(next); setReportPage(1);
        loadProfilingTable({ pFilters: next, reportPage: 1 });
    };
    const clearReportFilters = () => {
        const next = { ...pFilters, purok_id: null, sex: 'all', age_group: 'all', sector: 'all' };
        setPFilters(next); setReportSearch(''); setReportPage(1);
        loadProfilingTable({ pFilters: next, reportSearch: '', reportPage: 1 });
    };

    const applyFilters = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        setErrors({});
        router.get('/admin/reports', profilingQuery({ reportPage }), {
            only: ['filters', 'window', 'population', 'certificates', 'lupon', 'programs', 'financial', 'revenueDetails', 'releasedDetails', 'certificateReportFilters', 'profilingTable', 'profiling'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
            onError: (validationErrors) => setErrors(validationErrors as Record<string, string>),
        });
    };

    const applyCertFilters = () => {
        router.get('/admin/reports', profilingQuery({ reportPage }), {
            only: ['filters', 'window', 'financial', 'revenueDetails', 'releasedDetails', 'certificateReportFilters', 'profilingTable', 'profiling'],
            preserveScroll: true, preserveState: true, replace: true,
        });
    };

    const exportUrl = '/admin/reports/export?' + new URLSearchParams(filters as any).toString();
    const certParams = (extra: Record<string, string> = {}) => {
        const qs = new URLSearchParams({ ...(filters as any), ...certFilters, ...extra });
        return qs.toString();
    };
    const visible = (category: string) => filters.category === 'all' || filters.category === category;
    const loadPreview = async (nextType = reportType, nextFilters = pFilters, nextSearch = reportSearch) => {
        setPLoading(true);
        setPError(null);
        try {
            const qs = new URLSearchParams({ report_type: nextType });
            Object.entries(nextFilters).forEach(([k, v]) => {
                if (k === 'search') return;
                if (v !== null && v !== '' && v !== 'all') qs.set(k, String(v));
            });
            if (nextSearch.trim() !== '') qs.set('search', nextSearch.trim());
            const res = await fetch(`/admin/reports/profiling/preview?${qs.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!res.ok) throw new Error('Unable to load report preview.');
            const data = await res.json();
            setPreview(data);
            return data;
        } catch (e: any) {
            setPError(e?.message ?? 'Unable to load report preview.');
            return null;
        } finally {
            setPLoading(false);
        }
    };

    const exportExcel = () => {
        const qs = new URLSearchParams({ report_type: reportType });
        Object.entries(pFilters).forEach(([k, v]) => {
            if (k === 'search') return;
            if (v !== null && v !== '' && v !== 'all') qs.set(k, String(v));
        });
        if (reportSearch.trim() !== '') qs.set('search', reportSearch.trim());
        window.location.href = `/admin/reports/profiling/export-excel?${qs.toString()}`;
    };

    const loadCertPreview = async (kind: 'revenue' | 'released') => {
        setCertPLoading(true); setCertPError(null); setCertPreviewKind(kind);
        try {
            const res = await fetch(`/admin/reports/certificates/${kind}/preview?${certParams()}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!res.ok) throw new Error('Unable to load report preview.');
            setCertPreview(await res.json());
        } catch (e: any) { setCertPError(e?.message ?? 'Unable to load report preview.'); }
        finally { setCertPLoading(false); }
    };
    const exportCertExcel = (kind: 'revenue' | 'released') => { window.location.href = `/admin/reports/certificates/${kind}/export-excel?${certParams()}`; };
    const printCertReport = () => window.print();
    const downloadCertPdf = async () => {
        if (!certPrintRef.current) return;
        const paper = (certPreview?.filters as any)?.paper_size ?? 'A4';
        const orientation = ((certPreview?.filters as any)?.orientation ?? 'landscape') === 'landscape' ? 'l' : 'p';
        const [w, h] = paperSize(paper);
        const pdf = new jsPDF({ orientation, unit: 'mm', format: orientation === 'l' ? [h, w] : [w, h] });
        const dataUrl = await toPng(certPrintRef.current, { cacheBust: true, pixelRatio: 2, backgroundColor: '#ffffff' });
        const pageW = pdf.internal.pageSize.getWidth(); const pageH = pdf.internal.pageSize.getHeight();
        const imgProps = pdf.getImageProperties(dataUrl); const imgH = (imgProps.height * pageW) / imgProps.width;
        let y = 0; let remaining = imgH;
        pdf.addImage(dataUrl, 'PNG', 0, y, pageW, imgH); remaining -= pageH;
        while (remaining > 0) { y -= pageH; pdf.addPage(); pdf.addImage(dataUrl, 'PNG', 0, y, pageW, imgH); remaining -= pageH; }
        const pageCount = pdf.getNumberOfPages();
        for (let i = 1; i <= pageCount; i++) { pdf.setPage(i); pdf.setFontSize(9); pdf.setTextColor(90); pdf.text(`Page ${i} of ${pageCount}`, pageW - 10, pageH - 6, { align: 'right' }); }
        pdf.save(`${certPreviewKind}-certificate-report.pdf`);
    };
    const openAction = async (url: string, title: string) => {
        const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!res.ok) { setActionModal({ title, body: { error: 'Unable to load details.' } }); return; }
        setActionModal({ title, body: await res.json() });
    };

    const paperSize = (size: string) =>
        size === 'LONG'
            ? [215.9, 330.2]
            : size === 'SHORT'
              ? [215.9, 279.4]
              : [210, 297];
    const downloadPdf = async () => {
        let report = preview;
        if (!report || !previewOpen) {
            setPreviewOpen(true);
            report = await loadPreview() ?? undefined;
        }
        await new Promise((r) => window.setTimeout(r, 50));
        if (!printRef.current || !report) return;
        const [w, h] = paperSize(pFilters.paper_size);
        const orientation = pFilters.orientation === 'landscape' ? 'l' : 'p';
        const pdf = new jsPDF({
            orientation,
            unit: 'mm',
            format: orientation === 'l' ? [h, w] : [w, h],
        });
        const dataUrl = await toPng(printRef.current, { cacheBust: true, pixelRatio: 2, backgroundColor: '#ffffff' });
        const pageW = pdf.internal.pageSize.getWidth();
        const pageH = pdf.internal.pageSize.getHeight();
        const imgProps = pdf.getImageProperties(dataUrl);
        const imgH = (imgProps.height * pageW) / imgProps.width;
        let y = 0;
        let remaining = imgH;
        pdf.addImage(dataUrl, 'PNG', 0, y, pageW, imgH);
        remaining -= pageH;
        while (remaining > 0) { y -= pageH; pdf.addPage(); pdf.addImage(dataUrl, 'PNG', 0, y, pageW, imgH); remaining -= pageH; }
        const pageCount = pdf.getNumberOfPages();
        for (let i = 1; i <= pageCount; i++) {
            pdf.setPage(i);
            pdf.setFontSize(9);
            pdf.setTextColor(90);
            pdf.text(`Page ${i} of ${pageCount}`, pageW - 10, pageH - 6, { align: 'right' });
        }
        pdf.save(`${reportType}.pdf`);
    };

    return (
        <>
            <Head title="Admin Reports" />
            <AdminLayout active="reports">
                <div className="mb-6">
                    <p className="text-brand text-sm font-medium">
                        Management overview
                    </p>
                    <h1 className="text-ink-strong mt-1 text-2xl font-semibold">
                        Admin Reports
                    </h1>
                    <p className="text-ink-muted mt-1 text-sm">
                        Barangay-scoped summaries, profiling reports, and
                        authorized exports.
                    </p>
                </div>
                <form
                    onSubmit={applyFilters}
                    className="bg-surface mb-6 rounded-xl border border-[#dfe4ea] p-4"
                >
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <label className="text-ink text-sm font-medium">
                            Reporting period
                            <select
                                value={filters.period}
                                onChange={(e) =>
                                    setFilters({
                                        ...filters,
                                        period: e.target.value,
                                    })
                                }
                                className="border-line mt-1 block w-full rounded-lg bg-white text-sm"
                            >
                                <option value="daily">Daily</option>
                                <option value="weekly">Weekly</option>
                                <option value="monthly">Monthly</option>
                                <option value="yearly">Yearly</option>
                                <option value="range">Date range</option>
                            </select>
                        </label>
                        {filters.period === 'range' ? (
                            <>
                                <label className="text-ink text-sm font-medium">
                                    From
                                    <input
                                        type="date"
                                        value={filters.date_from}
                                        onChange={(e) =>
                                            setFilters({
                                                ...filters,
                                                date_from: e.target.value,
                                            })
                                        }
                                        className="border-line mt-1 block w-full rounded-lg bg-white text-sm"
                                    />
                                    {errors.date_from && (
                                        <span className="mt-1 block text-xs text-red-700">
                                            {errors.date_from}
                                        </span>
                                    )}
                                </label>
                                <label className="text-ink text-sm font-medium">
                                    To
                                    <input
                                        type="date"
                                        value={filters.date_to}
                                        onChange={(e) =>
                                            setFilters({
                                                ...filters,
                                                date_to: e.target.value,
                                            })
                                        }
                                        className="border-line mt-1 block w-full rounded-lg bg-white text-sm"
                                    />
                                    {errors.date_to && (
                                        <span className="mt-1 block text-xs text-red-700">
                                            {errors.date_to}
                                        </span>
                                    )}
                                </label>
                            </>
                        ) : (
                            <label className="text-ink text-sm font-medium">
                                {filters.period === 'daily'
                                    ? 'Day'
                                    : filters.period === 'weekly'
                                      ? 'Any day in week'
                                      : filters.period === 'yearly'
                                        ? 'Year'
                                        : 'Month'}
                                <input
                                    type={
                                        filters.period === 'yearly'
                                            ? 'number'
                                            : filters.period === 'monthly'
                                              ? 'month'
                                              : 'date'
                                    }
                                    min={
                                        filters.period === 'yearly'
                                            ? '2000'
                                            : undefined
                                    }
                                    max={
                                        filters.period === 'yearly'
                                            ? '2100'
                                            : undefined
                                    }
                                    value={
                                        filters.period === 'yearly'
                                            ? filters.date.slice(0, 4)
                                            : filters.period === 'monthly'
                                              ? filters.date.slice(0, 7)
                                              : filters.date
                                    }
                                    onChange={(e) => {
                                        const date =
                                            filters.period === 'yearly'
                                                ? e.target.value + '-01-01'
                                                : filters.period === 'monthly'
                                                  ? e.target.value + '-01'
                                                  : e.target.value;
                                        setFilters({ ...filters, date });
                                    }}
                                    className="border-line mt-1 block w-full rounded-lg bg-white text-sm"
                                />
                                {errors.date && (
                                    <span className="mt-1 block text-xs text-red-700">
                                        {errors.date}
                                    </span>
                                )}
                            </label>
                        )}
                        <label className="text-ink text-sm font-medium">
                            Report category
                            <select
                                value={filters.category}
                                onChange={(e) =>
                                    setFilters({
                                        ...filters,
                                        category: e.target.value,
                                    })
                                }
                                className="border-line mt-1 block w-full rounded-lg bg-white text-sm"
                            >
                                {Object.entries(categoryLabels).map(
                                    ([value, label]) => (
                                        <option key={value} value={value}>
                                            {label}
                                        </option>
                                    ),
                                )}
                            </select>
                        </label>
                    </div>
                    {errors.period && (
                        <p role="alert" className="mt-3 text-sm text-red-700">
                            {errors.period}
                        </p>
                    )}
                    <div className="mt-4 flex flex-wrap items-center gap-3">
                        <button
                            type="submit"
                            disabled={loading}
                            className="bg-brand rounded-lg px-4 py-2 text-sm font-semibold text-white hover:bg-[#345b32] disabled:opacity-60"
                        >
                            {loading ? 'Generating…' : 'Generate report'}
                        </button>
                        <a
                            href={exportUrl}
                            className="border-brand text-brand rounded-lg border px-4 py-2 text-sm font-semibold hover:bg-white"
                        >
                            Export aggregate CSV
                        </a>
                        <span className="text-ink-muted text-xs">
                            Activity: {reportWindow.label} ·{' '}
                            {reportWindow.timezone}. Population cards are
                            current snapshots.
                        </span>
                    </div>
                </form>
                <section className="mb-7 rounded-xl border border-[#dfe4ea] bg-white p-4">
                    <div className="mb-3 flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 className="text-ink-strong text-base font-semibold">Reports</h2>
                            <p className="text-ink-muted text-xs">Select a report, review data in table view, then open Print Preview only when needed.</p>
                        </div>
                    </div>
                    <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-6">
                        <label className="text-ink text-xs font-medium xl:col-span-2">Report type
                            <select value={reportType} onChange={(e) => onReportTypeChange(e.target.value)} className="border-line mt-1 block w-full rounded-lg bg-white text-sm">
                                {(profiling?.report_types ?? []).map((t) => <option key={t.key} value={t.key}>{t.label}</option>)}
                            </select>
                        </label>
                        <label className="text-ink text-xs font-medium xl:col-span-2">Search
                            <input value={reportSearch} onChange={(e) => setReportSearch(e.target.value)} placeholder="Search current report data" className="border-line mt-1 block w-full rounded-lg bg-white text-sm" />
                        </label>
                        <label className="text-ink text-xs font-medium">Purok
                            <select value={String(pFilters.purok_id ?? 'all')} onChange={(e) => onReportFilterChange('purok_id', e.target.value === 'all' ? null : Number(e.target.value))} className="border-line mt-1 block w-full rounded-lg bg-white text-sm">
                                <option value="all">All</option>
                                {(profiling?.filter_options?.puroks ?? []).map((p) => <option key={p.id} value={String(p.id)}>{p.name}</option>)}
                            </select>
                        </label>
                        <label className="text-ink text-xs font-medium">Sex
                            <select value={pFilters.sex} onChange={(e) => onReportFilterChange('sex', e.target.value)} className="border-line mt-1 block w-full rounded-lg bg-white text-sm">
                                <option value="all">All</option><option value="male">Male</option><option value="female">Female</option><option value="other">Other</option><option value="unknown">Unknown</option>
                            </select>
                        </label>
                        <label className="text-ink text-xs font-medium">Age group
                            <select value={pFilters.age_group} onChange={(e) => onReportFilterChange('age_group', e.target.value)} className="border-line mt-1 block w-full rounded-lg bg-white text-sm">
                                {(profiling?.filter_options?.age_groups ?? [{ key: 'all', label: 'All age groups' }]).map((g) => <option key={g.key} value={g.key}>{g.label}</option>)}
                            </select>
                        </label>
                        <label className="text-ink text-xs font-medium">Sector
                            <select value={pFilters.sector} onChange={(e) => onReportFilterChange('sector', e.target.value)} className="border-line mt-1 block w-full rounded-lg bg-white text-sm">
                                <option value="all">All</option><option value="senior">Senior</option><option value="pwd">PWD</option><option value="regular">Regular</option>
                            </select>
                        </label>
                        <label className="text-ink text-xs font-medium">Paper
                            <select value={pFilters.paper_size} onChange={(e) => setPFilters({ ...pFilters, paper_size: e.target.value })} className="border-line mt-1 block w-full rounded-lg bg-white text-sm">
                                <option value="A4">A4</option><option value="SHORT">Short</option><option value="LONG">Long</option>
                            </select>
                        </label>
                        <label className="text-ink text-xs font-medium">Orientation
                            <select value={pFilters.orientation} onChange={(e) => setPFilters({ ...pFilters, orientation: e.target.value })} className="border-line mt-1 block w-full rounded-lg bg-white text-sm">
                                <option value="portrait">Portrait</option><option value="landscape">Landscape</option>
                            </select>
                        </label>
                    </div>
                    <div className="mt-4 flex flex-wrap items-center gap-2">
                        <button type="button" onClick={clearReportFilters} className="border-line rounded-lg border px-3 py-2 text-sm">Clear Filters</button>
                        <button type="button" onClick={() => { setPreviewOpen(true); void loadPreview(); }} className="bg-brand rounded-lg px-3 py-2 text-sm font-semibold text-white">Print Preview</button>
                        <button type="button" onClick={downloadPdf} className="border-line rounded-lg border px-3 py-2 text-sm">Download PDF</button>
                        <button type="button" onClick={exportExcel} className="border-line rounded-lg border px-3 py-2 text-sm">Export Excel</button>
                        {tableLoading && <span className="text-ink-muted text-xs">Loading data?</span>}
                        {tableError && <span className="text-xs text-red-700">{tableError}</span>}
                    </div>

                    <div className="mt-4 space-y-4">
                        {(profilingTable?.metrics?.length ?? 0) > 0 && (
                            <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                                {profilingTable!.metrics.map((m) => (
                                    <div key={m.label} className="rounded-lg border border-line-soft bg-surface px-3 py-2">
                                        <div className="text-ink-muted text-[11px]">{m.label}</div>
                                        <div className="text-ink-strong text-sm font-semibold">{String(m.value)}</div>
                                    </div>
                                ))}
                            </div>
                        )}
                        {(profilingTable?.tables ?? []).map((table) => (
                            <div key={table.key} className="overflow-hidden rounded-lg border border-line-soft">
                                <div className="flex items-center justify-between border-b border-line-soft bg-surface px-4 py-2">
                                    <h3 className="text-ink-strong text-sm font-semibold">{table.title}</h3>
                                    <span className="text-ink-muted text-xs">{table.paginator.total.toLocaleString()} records</span>
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[720px] text-left text-xs">
                                        <thead className="bg-white text-ink-muted"><tr className="border-b border-line-soft">{table.columns.map((c) => <th key={c} className="px-3 py-2 font-medium">{c}</th>)}</tr></thead>
                                        <tbody>
                                            {table.rows.map((row, i) => (
                                                <tr key={i} className="border-b border-line-soft last:border-b-0">
                                                    {row.map((cell, c) => <td key={c} className="px-3 py-2 align-top text-ink">{String(cell ?? '')}</td>)}
                                                </tr>
                                            ))}
                                            {table.rows.length === 0 && <tr><td colSpan={Math.max(1, table.columns.length)} className="px-3 py-8 text-center text-ink-muted">{tableLoading ? 'Loading records?' : 'No records found for the selected filters.'}</td></tr>}
                                        </tbody>
                                    </table>
                                </div>
                                <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-xs text-ink-muted">
                                    <span>Showing {table.paginator.from}-{table.paginator.to} of {table.paginator.total}</span>
                                    <div className="flex gap-2">
                                        <button type="button" disabled={table.paginator.current_page <= 1 || tableLoading} onClick={() => { const p = Math.max(1, table.paginator.current_page - 1); setReportPage(p); loadProfilingTable({ reportPage: p }); }} className="border-line rounded border px-2 py-1 disabled:opacity-50">Previous</button>
                                        <span className="self-center">Page {table.paginator.current_page} / {table.paginator.last_page}</span>
                                        <button type="button" disabled={table.paginator.current_page >= table.paginator.last_page || tableLoading} onClick={() => { const p = Math.min(table.paginator.last_page, table.paginator.current_page + 1); setReportPage(p); loadProfilingTable({ reportPage: p }); }} className="border-line rounded border px-2 py-1 disabled:opacity-50">Next</button>
                                    </div>
                                </div>
                            </div>
                        ))}
                        {!profilingTable && <div className="rounded-lg border border-line-soft px-4 py-8 text-center text-sm text-ink-muted">Loading report data?</div>}
                    </div>

                    {previewOpen && (
                        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" onClick={() => setPreviewOpen(false)}>
                            <div className="max-h-[92vh] w-full max-w-6xl overflow-auto rounded-xl bg-white p-4" onClick={(e) => e.stopPropagation()}>
                                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h3 className="text-sm font-semibold text-ink-strong">Print Preview</h3>
                                        <p className="text-xs text-ink-muted">Preview reflects current report type and filters.</p>
                                    </div>
                                    <div className="flex flex-wrap gap-2">
                                        <button type="button" onClick={() => window.print()} className="border-line rounded border px-3 py-1.5 text-xs">Print</button>
                                        <button type="button" onClick={async () => { if (!preview) await loadPreview(); window.setTimeout(() => window.print(), 50); }} className="border-line rounded border px-3 py-1.5 text-xs">Print</button>
                                        <button type="button" onClick={downloadPdf} className="border-line rounded border px-3 py-1.5 text-xs">Download PDF</button>
                                        <button type="button" onClick={() => setPreviewOpen(false)} className="border-line rounded border px-3 py-1.5 text-xs">Close</button>
                                    </div>
                                </div>
                                {pLoading && <p className="text-xs text-ink-muted">Loading preview?</p>}
                                {pError && <p className="text-xs text-red-700">{pError}</p>}
                                <style>{`@page { size: ${pFilters.paper_size === 'LONG' ? '8.5in 13in' : pFilters.paper_size === 'SHORT' ? '8.5in 11in' : 'A4'} ${pFilters.orientation}; margin: 12mm; } @media print { html, body { background: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; } body * { visibility: hidden !important; } #profiling-report-print, #profiling-report-print * { visibility: visible !important; } #profiling-report-print { position: absolute; left: 0; top: 0; width: 100% !important; max-width: none !important; margin: 0 !important; padding: 0 !important; box-shadow: none !important; } table { width: 100%; border-collapse: collapse; page-break-inside: auto; } thead { display: table-header-group; } tr, td, th { break-inside: avoid; page-break-inside: avoid; } .report-section { break-inside: avoid-page; } .report-footer { position: fixed; bottom: 0; left: 0; right: 0; font-size: 10px; color: #555; } }`}</style>
                                <div className="overflow-auto rounded-lg border bg-[#f8f8f8] p-3 print:border-0 print:p-0">
                                    <div id="profiling-report-print" ref={printRef} className="mx-auto bg-white p-6 text-black shadow print:shadow-none" style={{ width: pFilters.orientation === 'landscape' ? '297mm' : '210mm', minHeight: pFilters.paper_size === 'LONG' ? '330mm' : pFilters.paper_size === 'SHORT' ? '279mm' : '297mm' }}>
                                        {preview ? <ReportDocument report={preview} /> : <p className="text-sm text-gray-500">Loading report preview?</p>}
                                    </div>
                                </div>
                            </div>
                        </div>
                    )}
                </section>

                <Deferred
                    data={[
                        'population',
                        'certificates',
                        'lupon',
                        'programs',
                        'financial',
                    ]}
                    fallback={
                        <AdminPageSkeleton metrics={6} rows={5} columns={3} />
                    }
                >
                    <section aria-labelledby="summary-heading">
                        <div className="mb-3 flex flex-wrap items-end justify-between gap-2">
                            <div>
                                <h2
                                    id="summary-heading"
                                    className="text-ink-strong text-base font-semibold"
                                >
                                    Management summary
                                </h2>
                                <p className="text-ink-muted text-xs">
                                    Resident totals match the approved Residents
                                    directory; service totals use the selected
                                    period.
                                </p>
                            </div>
                            <span className="text-ink-muted text-xs">
                                {categoryLabels[filters.category]}
                            </span>
                        </div>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            <Metric
                                title="Total active Residents"
                                value={
                                    population.metrics['Total active Residents']
                                }
                                note="Approved residents with active accounts"
                            />
                            <Metric
                                title="General Residents"
                                value={population.metrics['General Residents']}
                                note="Approved residents with no sector membership"
                            />
                            <Metric
                                title="PWD"
                                value={population.metrics.PWD}
                                note="Distinct approved resident members"
                            />
                            <Metric
                                title="Senior Citizens"
                                value={population.metrics['Senior Citizens']}
                                note="Distinct approved resident members"
                            />
                            <Metric
                                title="Certificate issuances"
                                value={certificates.count}
                                note="Generated/recorded in period"
                            />
                            <Metric
                                title="Lupon cases filed"
                                value={lupon.count}
                                note="By filed date in period"
                            />
                            {visible('financial') && (
                                <>
                                    <Metric
                                        title="Certificate revenue"
                                        value={financial.revenue.amount}
                                        note="Verified paid collections in period"
                                        currency
                                    />
                                    <Metric
                                        title="Released certificates"
                                        value={financial.released.count}
                                        note="Authoritative release records in period"
                                    />
                                </>
                            )}
                        </div>
                        <p className="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-900">
                            {population.distribution_note}
                        </p>
                    </section>
                    {visible('population') && (
                        <section
                            className="mt-7"
                            aria-labelledby="population-heading"
                        >
                            <SectionHeading
                                id="population-heading"
                                title="Population reports"
                                subtitle="Current approved residents with active accounts; not affected by activity date filters."
                            />
                            <Chart
                                title="Sector membership breakdown"
                                points={population.sectors}
                                empty="No sectors are configured."
                            />
                        </section>
                    )}
                    {visible('certificates') && (
                        <section
                            className="mt-7"
                            aria-labelledby="certificate-heading"
                        >
                            <SectionHeading
                                id="certificate-heading"
                                title="Certificate reports"
                                subtitle={certificates.meaning}
                            />
                            <div className="grid gap-4 xl:grid-cols-2">
                                <Chart
                                    title="Certificate issuance activity"
                                    points={certificates.trend}
                                    empty="No certificate issuances in this period."
                                />
                                <Chart
                                    title="Generated issuances by certificate type"
                                    points={certificates.by_type}
                                    empty="No certificate types were issued in this period."
                                />
                            </div>
                        </section>
                    )}
                    {visible('lupon') && (
                        <section
                            className="mt-7"
                            aria-labelledby="lupon-heading"
                        >
                            <SectionHeading
                                id="lupon-heading"
                                title="Lupon reports"
                                subtitle={lupon.meaning}
                            />
                            <div className="grid gap-4 xl:grid-cols-2">
                                <Chart
                                    title="Cases filed activity"
                                    points={lupon.trend}
                                    empty="No cases were filed in this period."
                                />
                                <Chart
                                    title="Cases by type"
                                    points={lupon.by_type}
                                    empty="No case types were filed in this period."
                                />
                            </div>
                        </section>
                    )}
                    {visible('programs') && (
                        <section
                            className="mt-7"
                            aria-labelledby="program-heading"
                        >
                            <SectionHeading
                                id="program-heading"
                                title="Programs & attendance reports"
                                subtitle="Only approved, published Event or attendance-required announcements with an event date are included."
                            />
                            <div className="text-ink mb-4 rounded-xl border border-[#dfe4ea] bg-white p-4 text-sm">
                                <span className="text-brand font-semibold">
                                    {programs.count.toLocaleString()}
                                </span>{' '}
                                approved and published programs in the selected
                                period.
                            </div>
                            <div className="grid gap-4 xl:grid-cols-2">
                                <Chart
                                    title="Program activity by event date"
                                    points={programs.trend}
                                    empty="No eligible programs in this period."
                                />
                                <Chart
                                    title="Programs by category"
                                    points={programs.by_category}
                                    empty="No program categories in this period."
                                />
                                <Chart
                                    title="Attendance records by status"
                                    points={programs.attendance}
                                    empty="No attendance records for eligible programs in this period."
                                />
                            </div>
                        </section>
                    )}
                    {visible('financial') && (
                        <section className="mt-7" aria-labelledby="financial-heading">
                            <SectionHeading id="financial-heading" title="Financial reports" subtitle={financial.meaning} />
                            <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                <Metric title="Certificate revenue" value={financial.revenue.amount} note="Verified paid collections" currency />
                                <Metric title="Paid collections" value={financial.revenue.paid_count} note="Verified, not voided, not waived" />
                                <Metric title="Waived collections" value={financial.revenue.waived_count} note="Verified waived records" />
                                <Metric title="Released certificates" value={financial.released.count} note="Authoritative release records" />
                            </div>
                            <div className="grid gap-4 xl:grid-cols-2">
                                <AmountChart title="Revenue by certificate type" points={financial.revenue.by_certificate_type} empty="No authoritative paid collections in this period." />
                                <AmountChart title="Revenue trend" points={financial.revenue.trend} empty="No authoritative paid collections in this period." />
                                <Chart title="Released certificates by type" points={financial.released.by_type} empty="No authoritative released certificates in this period." />
                                <Chart title="Released certificates trend" points={financial.released.trend} empty="No authoritative released certificates in this period." />
                            </div>
                            <p className="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-900">{financial.released.basis}</p>

                            <div className="mt-6 rounded-xl border border-[#dfe4ea] bg-white p-4">
                                <div className="mb-3 flex flex-wrap items-end justify-between gap-3">
                                    <div><h3 className="text-ink-strong text-sm font-semibold">Certificate Revenue Details</h3><p className="text-ink-muted text-xs">Authoritative confirmed payment records. Search, filter, paginate, preview, print, PDF, or Excel.</p></div>
                                    <div className="flex flex-wrap gap-2">
                                        <button type="button" onClick={() => loadCertPreview('revenue')} className="bg-brand rounded px-3 py-1.5 text-xs font-semibold text-white">View</button>
                                        <button type="button" onClick={() => { loadCertPreview('revenue'); setTimeout(printCertReport, 300); }} className="border-line rounded border px-3 py-1.5 text-xs">Print Preview</button>
                                        <button type="button" onClick={() => { loadCertPreview('revenue'); setTimeout(printCertReport, 300); }} className="border-line rounded border px-3 py-1.5 text-xs">Print</button>
                                        <button type="button" onClick={async () => { if (certPreviewKind !== 'revenue' || !certPreview) await loadCertPreview('revenue'); setTimeout(downloadCertPdf, 250); }} className="border-line rounded border px-3 py-1.5 text-xs">Download PDF</button>
                                        <button type="button" onClick={() => exportCertExcel('revenue')} className="border-line rounded border px-3 py-1.5 text-xs">Export Excel</button>
                                    </div>
                                </div>
                                <div className="mb-3 grid gap-2 md:grid-cols-4">
                                    <input value={certFilters.search} onChange={(e) => setCertFilters({ ...certFilters, search: e.target.value })} placeholder="Search reference, applicant, OR" className="border-line rounded-lg text-sm" />
                                    <input value={certFilters.certificate_type} onChange={(e) => setCertFilters({ ...certFilters, certificate_type: e.target.value })} placeholder="Certificate type" className="border-line rounded-lg text-sm" />
                                    <select value={certFilters.payment_status} onChange={(e) => setCertFilters({ ...certFilters, payment_status: e.target.value })} className="border-line rounded-lg text-sm"><option value="all">All payment status</option><option value="paid">Paid</option><option value="waived">Waived</option></select>
                                    <div className="flex gap-2"><button type="button" onClick={applyCertFilters} className="bg-brand rounded px-3 py-2 text-xs font-semibold text-white">Apply</button><button type="button" onClick={() => { const next = { search: '', certificate_type: '', payment_status: 'all' }; setCertFilters(next); router.get('/admin/reports', { ...filters, ...next }, { only: ['financial', 'revenueDetails', 'releasedDetails', 'certificateReportFilters'], preserveScroll: true, preserveState: true, replace: true }); }} className="border-line rounded border px-3 py-2 text-xs">Clear Filters</button></div>
                                </div>
                                <div className="overflow-auto">
                                    <table className="w-full min-w-[900px] text-left text-xs"><thead><tr className="border-b text-gray-600"><th className="px-2 py-2">Reference No.</th><th className="px-2 py-2">Applicant</th><th className="px-2 py-2">Certificate Type</th><th className="px-2 py-2">Confirmed Amount</th><th className="px-2 py-2">Payment Status</th><th className="px-2 py-2">Confirmation Date</th><th className="px-2 py-2">OR No.</th><th className="px-2 py-2">Request Status</th></tr></thead>
                                        <tbody>{(revenueDetails?.paginator?.data ?? []).map((r) => (<tr key={String(r.id)} className="border-b align-top"><td className="px-2 py-2">{r.reference}</td><td className="px-2 py-2">{r.resident_name}</td><td className="px-2 py-2">{r.certificate_type}</td><td className="px-2 py-2">PHP {r.amount.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}</td><td className="px-2 py-2">{r.payment_status}</td><td className="px-2 py-2">{r.confirmation_date}</td><td className="px-2 py-2">{r.or_number || '—'}</td><td className="px-2 py-2">{r.request_status}</td></tr>))}
                                            {!(revenueDetails?.paginator?.data?.length) && <tr><td colSpan={8} className="px-2 py-4 text-center text-gray-500">No revenue records found for the selected filters.</td></tr>}</tbody></table>
                                </div>
                                <Pagination paginator={revenueDetails?.paginator} param="revenue_page" filters={{ ...filters, ...certFilters }} only={['financial', 'revenueDetails', 'releasedDetails', 'certificateReportFilters']} />
                            </div>

                            <div className="mt-6 rounded-xl border border-[#dfe4ea] bg-white p-4">
                                <div className="mb-3 flex flex-wrap items-end justify-between gap-3">
                                    <div><h3 className="text-ink-strong text-sm font-semibold">Released Certificates Master List</h3><p className="text-ink-muted text-xs">Authoritative released certificate records. Read-only per-row actions are audited.</p></div>
                                    <div className="flex flex-wrap gap-2">
                                        <button type="button" onClick={() => loadCertPreview('released')} className="bg-brand rounded px-3 py-1.5 text-xs font-semibold text-white">View</button>
                                        <button type="button" onClick={() => { loadCertPreview('released'); setTimeout(printCertReport, 300); }} className="border-line rounded border px-3 py-1.5 text-xs">Print Preview</button>
                                        <button type="button" onClick={() => { loadCertPreview('released'); setTimeout(printCertReport, 300); }} className="border-line rounded border px-3 py-1.5 text-xs">Print</button>
                                        <button type="button" onClick={async () => { if (certPreviewKind !== 'released' || !certPreview) await loadCertPreview('released'); setTimeout(downloadCertPdf, 250); }} className="border-line rounded border px-3 py-1.5 text-xs">Download PDF</button>
                                        <button type="button" onClick={() => exportCertExcel('released')} className="border-line rounded border px-3 py-1.5 text-xs">Export Excel</button>
                                    </div>
                                </div>
                                <div className="overflow-auto">
                                    <table className="w-full min-w-[1100px] text-left text-xs"><thead><tr className="border-b text-gray-600"><th className="px-2 py-2">Reference No.</th><th className="px-2 py-2">Applicant</th><th className="px-2 py-2">Certificate Type</th><th className="px-2 py-2">Date Requested</th><th className="px-2 py-2">Date Released</th><th className="px-2 py-2">Amount</th><th className="px-2 py-2">Payment</th><th className="px-2 py-2">OR No.</th><th className="px-2 py-2">Actions</th></tr></thead>
                                        <tbody>{(releasedDetails?.paginator?.data ?? []).map((r) => (<tr key={r.id} className="border-b align-top"><td className="px-2 py-2">{r.reference}</td><td className="px-2 py-2">{r.resident_name}</td><td className="px-2 py-2">{r.certificate_type}</td><td className="px-2 py-2">{r.date_requested}</td><td className="px-2 py-2">{r.date_released}</td><td className="px-2 py-2">PHP {r.payment_amount.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}</td><td className="px-2 py-2">{r.payment_status}</td><td className="px-2 py-2">{r.or_number || '—'}</td><td className="px-2 py-2"><div className="flex flex-wrap gap-1"><button className="text-brand underline" onClick={() => openAction(`/admin/reports/certificates/released/${r.id}/certificate`, 'View Certificate')}>View Certificate</button><button className="text-brand underline" onClick={() => window.open(`/admin/reports/certificates/released/${r.id}/reprint`, '_blank')}>Reprint Certificate</button><button className="text-brand underline" onClick={() => window.open(`/admin/reports/certificates/released/${r.id}/pdf`, '_blank')}>Download Certificate PDF</button><button className="text-brand underline" onClick={() => openAction(`/admin/reports/certificates/released/${r.id}/payment`, 'View Payment Details')}>View Payment Details</button><button className="text-brand underline" onClick={() => openAction(`/admin/reports/certificates/released/${r.id}/status-history`, 'View Status History')}>View Status History</button></div></td></tr>))}
                                            {!(releasedDetails?.paginator?.data?.length) && <tr><td colSpan={9} className="px-2 py-4 text-center text-gray-500">No released certificate records found for the selected filters.</td></tr>}</tbody></table>
                                </div>
                                <Pagination paginator={releasedDetails?.paginator} param="released_page" filters={{ ...filters, ...certFilters }} only={['financial', 'revenueDetails', 'releasedDetails', 'certificateReportFilters']} />
                            </div>

                            <div className="mt-6 overflow-auto rounded-lg border bg-[#f8f8f8] p-3 print:border-0 print:p-0">
                                {certPLoading && <p className="text-xs text-gray-500">Loading certificate report preview…</p>}
                                {certPError && <p className="text-xs text-red-700">{certPError}</p>}
                                <div id="certificate-report-print" ref={certPrintRef} className="mx-auto bg-white p-6 text-black shadow print:shadow-none" style={{ width: '297mm', minHeight: '210mm' }}>
                                    {certPreview ? <ReportDocument report={certPreview} /> : <p className="text-sm text-gray-500">Select View on Certificate Revenue or Released Certificates report to load a formal preview.</p>}
                                </div>
                            </div>
                            <style>{`@media print { #certificate-report-print, #certificate-report-print * { visibility: visible !important; } #certificate-report-print { position: absolute; left: 0; top: 0; width: 100% !important; max-width: none !important; } }`}</style>
                        </section>
                    )}

                    {actionModal && (
                        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" onClick={() => setActionModal(null)}>
                            <div className="max-h-[85vh] w-full max-w-3xl overflow-auto rounded-xl bg-white p-4" onClick={(e) => e.stopPropagation()}>
                                <div className="mb-3 flex items-center justify-between"><h3 className="text-sm font-semibold">{actionModal.title}</h3><button className="border-line rounded border px-2 py-1 text-xs" onClick={() => setActionModal(null)}>Close</button></div>
                                <pre className="whitespace-pre-wrap break-words text-xs text-gray-700">{JSON.stringify(actionModal.body, null, 2)}</pre>
                            </div>
                        </div>
                    )}
                </Deferred>
            </AdminLayout>
        </>
    );
}
function Pagination({ paginator, param, filters, only }: { paginator?: any; param: string; filters: Record<string, any>; only: string[] }) {
    if (!paginator || (paginator.last_page ?? 1) <= 1) return null;
    return (
        <div className="mt-3 flex items-center justify-between text-xs text-gray-600">
            <span>Page {paginator.current_page} of {paginator.last_page} · {paginator.total} records</span>
            <div className="flex gap-2">
                <button disabled={!paginator.prev_page_url} className="border-line rounded border px-2 py-1 disabled:opacity-50" onClick={() => router.get('/admin/reports', { ...filters, [param]: paginator.current_page - 1 }, { preserveScroll: true, preserveState: true, replace: true, only })}>Previous</button>
                <button disabled={!paginator.next_page_url} className="border-line rounded border px-2 py-1 disabled:opacity-50" onClick={() => router.get('/admin/reports', { ...filters, [param]: paginator.current_page + 1 }, { preserveScroll: true, preserveState: true, replace: true, only })}>Next</button>
            </div>
        </div>
    );
}

function ReportDocument({ report }: { report: ProfilingReport }) {
    return (
        <div className="text-[11px] leading-5">
            <div className="mb-4 border-b-2 border-black pb-3 text-center">
                <div className="flex items-center justify-center gap-4">
                    {report.barangay.city_logo_url ? (
                        <img
                            src={report.barangay.city_logo_url}
                            alt=""
                            className="h-14 w-14 object-contain"
                        />
                    ) : (
                        <div className="h-14 w-14" />
                    )}
                    <div>
                        <div className="text-xs">
                            Republic of the Philippines
                        </div>
                        <div className="text-sm font-semibold">
                            Barangay {report.barangay.name}
                        </div>
                        {(report.barangay.municipality ||
                            report.barangay.province) && (
                            <div className="text-xs">
                                {[
                                    report.barangay.municipality,
                                    report.barangay.province,
                                ]
                                    .filter(Boolean)
                                    .join(', ')}
                            </div>
                        )}
                        <div className="mt-2 text-base font-bold uppercase">
                            {report.title}
                        </div>
                        <div className="text-xs">
                            As of {report.as_of} · Generated{' '}
                            {report.generated_at_display}
                        </div>
                    </div>
                    {report.barangay.barangay_logo_url ? (
                        <img
                            src={report.barangay.barangay_logo_url}
                            alt=""
                            className="h-14 w-14 object-contain"
                        />
                    ) : (
                        <div className="h-14 w-14" />
                    )}
                </div>
            </div>

            {report.sections.map((section, idx) => (
                <div
                    key={idx}
                    className="report-section mb-4 break-inside-avoid"
                >
                    <h3 className="mb-2 border-b pb-1 text-xs font-semibold uppercase">
                        {section.title}
                    </h3>
                    {section.type === 'metrics' ? (
                        <table className="w-full border-collapse text-[11px]">
                            <thead className="hidden">
                                <tr>
                                    <th className="text-left">Metric</th>
                                    <th className="text-right">Value</th>
                                </tr>
                            </thead>
                            <tbody>
                                {section.items.map((item: any, i: number) => (
                                    <tr key={i}>
                                        <td className="border px-2 py-1 font-medium">
                                            {item.label}
                                        </td>
                                        <td className="border px-2 py-1">
                                            {String(item.value)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    ) : (
                        <table className="w-full border-collapse text-[10px]">
                            <thead className="table-header-group">
                                <tr>
                                    {(section.columns ?? []).map(
                                        (c: string, i: number) => (
                                            <th
                                                key={i}
                                                className="border bg-gray-100 px-2 py-1 text-left font-semibold"
                                            >
                                                {c}
                                            </th>
                                        ),
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {(section.rows ?? []).map(
                                    (row: any[], r: number) => (
                                        <tr key={r}>
                                            {row.map((cell, c) => (
                                                <td
                                                    key={c}
                                                    className="border px-2 py-1 align-top"
                                                >
                                                    {String(cell ?? '')}
                                                </td>
                                            ))}
                                        </tr>
                                    ),
                                )}
                                {(!section.rows ||
                                    section.rows.length === 0) && (
                                    <tr>
                                        <td
                                            className="border px-2 py-2 text-gray-500"
                                            colSpan={
                                                (section.columns ?? [])
                                                    .length || 1
                                            }
                                        >
                                            No data available.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    )}
                </div>
            ))}
            {report.notes?.length ? (
                <div className="mb-4 text-[10px] text-gray-600">
                    <div className="font-semibold">Notes</div>
                    <ul className="list-disc pl-4">
                        {report.notes.map((n, i) => (
                            <li key={i}>{n}</li>
                        ))}
                    </ul>
                </div>
            ) : null}
            <div className="report-footer mt-4 flex justify-between border-t pt-1 text-[10px] text-gray-500"><span>{(report.report_key==='record_verification_official'||report.report_key==='record_verification_derogatory') ? 'CONFIDENTIAL - For official barangay use only' : 'System-generated report'}</span><span></span></div>
            <div className="mt-8 grid grid-cols-2 gap-8">
                {report.signatories.map((s, i) => (
                    <div key={i} className="text-center">
                        <div className="mb-8 text-xs">{s.role}</div>
                        <div className="border-t border-black pt-1 font-semibold">
                            {s.name || '__________________________'}
                        </div>
                        <div className="text-[10px]">{s.position}</div>
                    </div>
                ))}
            </div>
        </div>
    );
}

function Metric({
    title,
    value,
    note,
    currency = false,
}: {
    title: string;
    value: number;
    note: string;
    currency?: boolean;
}) {
    const display = currency
        ? `PHP ${(value ?? 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
        : (value ?? 0).toLocaleString();
    return (
        <div className="bg-brand shadow-card rounded-xl p-5 text-white">
            <p className="text-xs font-medium text-white/80">{title}</p>
            <p className="mt-2 text-3xl font-semibold tabular-nums">{display}</p>
            <p className="mt-1 text-xs text-white/70">{note}</p>
        </div>
    );
}
function SectionHeading({
    id,
    title,
    subtitle,
}: {
    id: string;
    title: string;
    subtitle: string;
}) {
    return (
        <div className="mb-3">
            <h2 id={id} className="text-ink-strong text-base font-semibold">
                {title}
            </h2>
            <p className="text-ink-muted mt-1 text-xs leading-5">{subtitle}</p>
        </div>
    );
}
function AmountChart({
    title,
    points,
    empty,
}: {
    title: string;
    points: AmountPoint[];
    empty: string;
}) {
    const maximum = Math.max(1, ...points.map((point) => point.amount));
    return (
        <div className="rounded-xl border border-[#dfe4ea] bg-white p-4">
            <h3 className="text-ink-strong mb-3 text-sm font-semibold">{title}</h3>
            {points.every((point) => point.amount === 0 && point.count === 0) ? (
                <p className="bg-surface text-ink-muted rounded-lg px-3 py-4 text-sm">{empty}</p>
            ) : (
                <ol aria-label={title} className="max-h-72 space-y-2 overflow-auto pr-1">
                    {points.map((point) => (
                        <li key={point.label} className="grid grid-cols-[minmax(5rem,8rem)_1fr_7rem] items-center gap-2 text-xs">
                            <span className="text-ink-muted truncate" title={point.label}>{point.label}</span>
                            <span className="h-2 overflow-hidden rounded-full bg-[#eef0e8]" aria-hidden="true">
                                <span className="block h-full rounded-full bg-[#6f9668]" style={{ width: (point.amount / maximum) * 100 + '%' }} />
                            </span>
                            <span className="text-ink-strong text-right font-semibold tabular-nums">PHP {point.amount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}

function Chart({
    title,
    points,
    empty,
}: {
    title: string;
    points: CountPoint[];
    empty: string;
}) {
    const maximum = Math.max(1, ...points.map((point) => point.count));
    return (
        <div className="rounded-xl border border-[#dfe4ea] bg-white p-4">
            <h3 className="text-ink-strong mb-3 text-sm font-semibold">
                {title}
            </h3>
            {points.every((point) => point.count === 0) ? (
                <p className="bg-surface text-ink-muted rounded-lg px-3 py-4 text-sm">
                    {empty}
                </p>
            ) : (
                <ol
                    aria-label={title}
                    className="max-h-72 space-y-2 overflow-auto pr-1"
                >
                    {points.map((point) => (
                        <li
                            key={point.label}
                            className="grid grid-cols-[minmax(5rem,8rem)_1fr_3rem] items-center gap-2 text-xs"
                        >
                            <span
                                className="text-ink-muted truncate"
                                title={point.label}
                            >
                                {point.label}
                            </span>
                            <span
                                className="h-2 overflow-hidden rounded-full bg-[#eef0e8]"
                                aria-hidden="true"
                            >
                                <span
                                    className="block h-full rounded-full bg-[#6f9668]"
                                    style={{
                                        width:
                                            (point.count / maximum) * 100 + '%',
                                    }}
                                />
                            </span>
                            <span className="text-ink-strong text-right font-semibold tabular-nums">
                                {point.count.toLocaleString()}
                            </span>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}
