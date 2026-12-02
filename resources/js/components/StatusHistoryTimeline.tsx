import React from 'react';

export interface StatusHistoryItem {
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

export function StatusHistoryTimeline({
    history,
    internal = false,
    emptyMessage = 'No status history yet.',
}: {
    history: StatusHistoryItem[] | null | undefined;
    internal?: boolean;
    emptyMessage?: string;
}) {
    const items = history ?? [];

    return (
        <div className="rounded-xl border border-line-soft bg-canvas p-4">
            <div className="mb-3 flex items-center justify-between gap-3">
                <div>
                    <p className="text-sm font-semibold text-ink-strong">Status History</p>
                    <p className="text-xs text-ink-muted">
                        {internal ? 'Internal staff timeline' : 'Request progress timeline'}
                    </p>
                </div>
                {internal && (
                    <span className="rounded-full bg-amber-100 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wide text-amber-800">
                        Read-only
                    </span>
                )}
            </div>

            {items.length === 0 ? (
                <p className="text-sm text-ink-muted">{emptyMessage}</p>
            ) : (
                <ol className="space-y-3">
                    {items.map((item, index) => (
                        <li key={`${item.changed_at_iso ?? item.changed_at ?? index}-${item.new_status}-${item.action}-${index}`} className="relative pl-5">
                            <span className="absolute left-0 top-1.5 h-2.5 w-2.5 rounded-full bg-brand" />
                            {index < items.length - 1 && <span className="absolute left-[4px] top-4 h-[calc(100%+0.25rem)] w-px bg-line" />}
                            <div className="rounded-lg border border-line-soft bg-white px-3 py-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="text-sm font-semibold text-ink-strong">{item.new_status}</p>
                                    {item.previous_status && (
                                        <p className="text-xs text-ink-muted">from {item.previous_status}</p>
                                    )}
                                </div>
                                <p className="text-xs text-ink-muted">{item.changed_at ?? '—'}</p>
                                {internal ? (
                                    <div className="mt-1 space-y-0.5 text-xs text-ink-muted">
                                        {(item.actor_name || item.actor_role) && (
                                            <p>By {item.actor_name ?? 'System'}{item.actor_role ? ` (${item.actor_role})` : ''}</p>
                                        )}
                                        {item.source && <p>Source: {item.source}</p>}
                                        {item.remarks && <p className="whitespace-pre-wrap">Remarks: {item.remarks}</p>}
                                    </div>
                                ) : (
                                    item.resident_message && <p className="mt-1 text-xs text-ink-muted">{item.resident_message}</p>
                                )}
                            </div>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}
