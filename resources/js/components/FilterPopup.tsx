import { useEffect, useId, type ReactNode } from 'react';
import { SlidersHorizontal, X } from 'lucide-react';

import { cn } from '@/lib/utils';

type FilterPopupProps = {
    open: boolean;
    onClose: () => void;
    onApply: () => void;
    onReset: () => void;
    title?: string;
    description?: string;
    children: ReactNode;
    busy?: boolean;
};

export function FilterPopup({
    open,
    onClose,
    onApply,
    onReset,
    title = 'Filters',
    description = 'Refine the results shown below.',
    children,
    busy = false,
}: FilterPopupProps) {
    const titleId = useId();

    useEffect(() => {
        if (!open) return;
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') onClose();
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [open, onClose]);

    if (!open) return null;

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby={titleId}
            onMouseDown={(event) => {
                if (event.target === event.currentTarget) onClose();
            }}
        >
            <div className="flex max-h-[min(85vh,720px)] w-full max-w-2xl flex-col overflow-hidden rounded-xl border border-line-soft bg-white shadow-xl">
                <div className="flex shrink-0 items-start justify-between gap-4 border-b border-line-soft px-5 py-4">
                    <div>
                        <h2 id={titleId} className="text-ink-strong text-base font-semibold">
                            {title}
                        </h2>
                        {description ? (
                            <p className="text-ink-muted mt-0.5 text-sm">{description}</p>
                        ) : null}
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close filters"
                        className="rounded-lg border border-line-soft p-2 text-ink-muted transition hover:bg-canvas"
                    >
                        <X className="size-4" />
                    </button>
                </div>

                <div className="flex-1 overflow-y-auto px-5 py-4">
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">{children}</div>
                </div>

                <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-line-soft bg-canvas/40 px-5 py-3">
                    <button
                        type="button"
                        onClick={onReset}
                        disabled={busy}
                        className="rounded-lg border border-line-soft bg-white px-4 py-2 text-sm font-semibold text-ink transition hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        Reset
                    </button>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={busy}
                            className="rounded-lg border border-line-soft bg-white px-4 py-2 text-sm font-semibold text-ink transition hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={onApply}
                            disabled={busy}
                            className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition hover:bg-brand-deep disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            Apply Filters
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}

type FilterButtonProps = {
    onClick: () => void;
    activeCount?: number;
    busy?: boolean;
    className?: string;
    label?: string;
};

export function FilterButton({
    onClick,
    activeCount = 0,
    busy = false,
    className,
    label = 'Filters',
}: FilterButtonProps) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={busy}
            className={cn(
                'inline-flex items-center gap-2 rounded-lg border border-line-soft bg-white px-3 py-2 text-sm font-semibold text-ink transition hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-60',
                className,
            )}
        >
            <SlidersHorizontal className="size-4 text-brand" />
            <span>{label}</span>
            {activeCount > 0 ? (
                <span className="inline-flex min-w-5 items-center justify-center rounded-full bg-brand px-1.5 py-0.5 text-[11px] font-semibold leading-none text-white">
                    {activeCount}
                </span>
            ) : null}
        </button>
    );
}

export type FilterChip = {
    key: string;
    label: string;
    value: string;
};

type FilterChipsProps = {
    chips: FilterChip[];
    onRemove: (key: string) => void;
    onClearAll: () => void;
    className?: string;
};

export function FilterChips({ chips, onRemove, onClearAll, className }: FilterChipsProps) {
    if (chips.length === 0) return null;
    return (
        <div className={cn('flex flex-wrap items-center gap-2', className)}>
            {chips.map((chip) => (
                <span
                    key={chip.key}
                    className="inline-flex items-center gap-1 rounded-full border border-brand-muted bg-brand-soft px-2.5 py-1 text-xs text-brand-deep"
                >
                    <span className="font-semibold">{chip.label}:</span>
                    <span className="max-w-[180px] truncate">{chip.value}</span>
                    <button
                        type="button"
                        onClick={() => onRemove(chip.key)}
                        aria-label={`Remove ${chip.label} filter`}
                        className="ml-0.5 rounded-full p-0.5 text-brand hover:bg-brand/10"
                    >
                        <X className="size-3" />
                    </button>
                </span>
            ))}
            <button
                type="button"
                onClick={onClearAll}
                className="text-xs font-semibold text-brand hover:text-brand-deep"
            >
                Clear All
            </button>
        </div>
    );
}
