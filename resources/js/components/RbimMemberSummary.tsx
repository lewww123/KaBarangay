import { useEffect, useState } from "react";

type RbimField = {
    state: string;
    value: unknown;
    display: string;
    source: string;
};
type Row = {
    id: number;
    resident_number: string | null;
    full_name: string;
    family_id: number | null;
    family_code: string | null;
    family_relationship: string | null;
    fields: Record<string, RbimField>;
};
type Meta = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
};
type FamilyOption = {
    id: number;
    family_code: string;
    family_name?: string | null;
};

export default function RbimMemberSummary({
    ownerType,
    ownerId,
    cacheIdentity = "",
    families = [],
    onOpenResident,
}: {
    ownerType: "family" | "household";
    ownerId: number;
    cacheIdentity?: string;
    refreshToken?: number;
    families?: FamilyOption[];
    onOpenResident?: (residentId: number) => void;
}) {
    const [search, setSearch] = useState("");
    const [debounced, setDebounced] = useState("");
    const [familyId, setFamilyId] = useState("all");
    const [page, setPage] = useState(1);
    const [rows, setRows] = useState<Row[]>([]);
    const [meta, setMeta] = useState<Meta | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const t = window.setTimeout(() => setDebounced(search.trim()), 300);
        return () => window.clearTimeout(t);
    }, [search]);
    useEffect(() => {
        setPage(1);
    }, [debounced, familyId, ownerId, ownerType, cacheIdentity]);
    useEffect(() => {
        setSearch("");
        setDebounced("");
        setFamilyId("all");
        setPage(1);
    }, [ownerId, ownerType]);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError(null);
        const params = new URLSearchParams({
            owner_type: ownerType,
            owner_id: String(ownerId),
            page: String(page),
            per_page: "10",
        });
        if (debounced) params.set("search", debounced);
        if (ownerType === "household" && familyId !== "all")
            params.set("family_id", familyId);
        fetch(`/admin/profiling/rbim-members?${params.toString()}`, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
            signal: controller.signal,
        })
            .then(async (r) => {
                const p = await r.json().catch(() => ({}));
                if (!r.ok)
                    throw new Error(
                        (p as any)?.message ||
                            "Unable to load RBIM member summary.",
                    );
                return p as { data?: Row[]; meta?: Meta };
            })
            .then((p) => {
                if (!controller.signal.aborted) {
                    setRows(Array.isArray(p.data) ? p.data : []);
                    setMeta(p.meta ?? null);
                }
            })
            .catch((e: unknown) => {
                if (
                    !controller.signal.aborted &&
                    !(e instanceof DOMException && e.name === "AbortError")
                )
                    setError(
                        e instanceof Error
                            ? e.message
                            : "Unable to load RBIM member summary.",
                    );
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
    }, [ownerType, ownerId, debounced, familyId, page, cacheIdentity]);

    const display = (f?: RbimField) => f?.display ?? "Not recorded";
    const cls = (s?: string) =>
        s === "recorded"
            ? "text-ink-strong"
            : s === "restricted"
              ? "text-amber-700"
              : s === "pending_configuration"
                ? "text-ink-faint"
                : "text-ink-muted";

    return (
        <div className="rounded-lg border border-line-soft p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="text-[10px] font-semibold uppercase tracking-wide text-ink-faint">
                        RBIM Member Summary
                    </p>
                    <p className="mt-1 text-xs text-ink-muted">
                        Read-only resident-owned values. Click a resident to
                        open Resident Details.
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {ownerType === "household" && (
                        <select
                            value={familyId}
                            onChange={(e) => setFamilyId(e.target.value)}
                            className="rounded-lg border border-line px-2 py-1.5 text-xs"
                        >
                            <option value="all">All families</option>
                            <option value="none">Unassigned</option>
                            {families.map((f) => (
                                <option key={f.id} value={String(f.id)}>
                                    {f.family_code}
                                    {f.family_name ? ` - ${f.family_name}` : ""}
                                </option>
                            ))}
                        </select>
                    )}
                    <input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search name, ID, family..."
                        className="w-56 rounded-lg border border-line px-2 py-1.5 text-xs"
                    />
                </div>
            </div>
            {error && <p className="mt-2 text-xs text-red-600">{error}</p>}
            <div className="mt-3 overflow-x-auto">
                <table className="w-full min-w-[920px] text-left text-xs">
                    <thead className="border-b border-line-soft bg-canvas text-ink-muted">
                        <tr>
                            <th className="px-2 py-2">Resident</th>
                            <th className="px-2 py-2">ID</th>
                            <th className="px-2 py-2">Family</th>
                            <th className="px-2 py-2">Civil Status</th>
                            <th className="px-2 py-2">Profession</th>
                            <th className="px-2 py-2">Education</th>
                            <th className="px-2 py-2">Solo Parent</th>
                            <th className="px-2 py-2">Residency Class Error</th>
                            <th className="px-2 py-2">Action</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-line-soft">
                        {loading && (
                            <tr>
                                <td
                                    colSpan={9}
                                    className="px-2 py-4 text-center text-ink-muted"
                                >
                                    Loading RBIM summary...
                                </td>
                            </tr>
                        )}
                        {!loading &&
                            rows.map((r) => (
                                <tr key={r.id}>
                                    <td className="px-2 py-2 font-medium">
                                        {onOpenResident ? (
                                            <button
                                                type="button"
                                                className="text-brand hover:underline"
                                                onClick={() =>
                                                    onOpenResident(r.id)
                                                }
                                            >
                                                {r.full_name}
                                            </button>
                                        ) : (
                                            r.full_name
                                        )}
                                    </td>
                                    <td className="px-2 py-2 font-mono text-[11px]">
                                        {onOpenResident ? (
                                            <button
                                                type="button"
                                                className="text-brand hover:underline"
                                                onClick={() =>
                                                    onOpenResident(r.id)
                                                }
                                            >
                                                {r.resident_number || r.id}
                                            </button>
                                        ) : (
                                            r.resident_number || r.id
                                        )}
                                    </td>
                                    <td className="px-2 py-2 text-ink-muted">
                                        {r.family_code || "Unassigned"}
                                    </td>
                                    <td
                                        className={`px-2 py-2 ${cls(r.fields.civil_status?.state)}`}
                                    >
                                        {display(r.fields.civil_status)}
                                    </td>
                                    <td
                                        className={`px-2 py-2 ${cls(r.fields.profession?.state)}`}
                                    >
                                        {display(r.fields.profession)}
                                    </td>
                                    <td
                                        className={`px-2 py-2 ${cls(r.fields.education?.state)}`}
                                    >
                                        {display(r.fields.education)}
                                    </td>
                                    <td
                                        className={`px-2 py-2 ${cls(r.fields.solo_parent?.state)}`}
                                    >
                                        {display(r.fields.solo_parent)}
                                    </td>
                                    <td
                                        className={`px-2 py-2 ${cls(r.fields.residency_class_error?.state)}`}
                                    >
                                        {display(
                                            r.fields.residency_class_error,
                                        )}
                                    </td>
                                    <td className="px-2 py-2">
                                        {onOpenResident && (
                                            <button
                                                type="button"
                                                className="text-brand hover:underline"
                                                onClick={() =>
                                                    onOpenResident(r.id)
                                                }
                                            >
                                                View Profile
                                            </button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        {!loading && rows.length === 0 && (
                            <tr>
                                <td
                                    colSpan={9}
                                    className="px-2 py-4 text-center text-ink-muted"
                                >
                                    No residents found.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {meta && meta.last_page > 1 && (
                <div className="mt-2 flex items-center justify-between text-[11px] text-ink-muted">
                    <button
                        type="button"
                        disabled={page <= 1 || loading}
                        onClick={() => setPage((p) => Math.max(1, p - 1))}
                        className="rounded border border-line px-2 py-1 disabled:opacity-40"
                    >
                        Previous
                    </button>
                    <span>
                        Page {meta.current_page} of {meta.last_page} (
                        {meta.total})
                    </span>
                    <button
                        type="button"
                        disabled={page >= meta.last_page || loading}
                        onClick={() =>
                            setPage((p) => Math.min(meta.last_page, p + 1))
                        }
                        className="rounded border border-line px-2 py-1 disabled:opacity-40"
                    >
                        Next
                    </button>
                </div>
            )}
        </div>
    );
}
