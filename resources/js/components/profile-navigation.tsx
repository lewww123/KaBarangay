export type ProfileCrumb = {
    id: string;
    label: string;
    onNavigate?: () => void;
};

export function ProfileBreadcrumbs({ crumbs }: { crumbs: ProfileCrumb[] }) {
    if (crumbs.length === 0) {
        return null;
    }

    return (
        <nav
            aria-label="Profile breadcrumb"
            className="text-ink-muted mt-2 flex flex-wrap items-center gap-1 text-[11px]"
        >
            {crumbs.map((crumb, index) => (
                <span key={crumb.id} className="flex items-center gap-1">
                    {index > 0 && (
                        <span aria-hidden="true" className="text-ink-faint">
                            /
                        </span>
                    )}
                    {crumb.onNavigate ? (
                        <button
                            type="button"
                            onClick={crumb.onNavigate}
                            className="text-brand hover:underline"
                        >
                            {crumb.label}
                        </button>
                    ) : (
                        <span className="text-ink">{crumb.label}</span>
                    )}
                </span>
            ))}
        </nav>
    );
}

export function ProfileModalHeader({
    title,
    description,
    crumbs = [],
    onBack,
    onClose,
    showBack = true,
}: {
    title: string;
    description: string;
    crumbs?: ProfileCrumb[];
    onBack?: () => void;
    onClose: () => void;
    showBack?: boolean;
}) {
    return (
        <div className="border-line-soft border-b px-5 py-4">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-ink-strong text-lg font-semibold">
                        {title}
                    </h2>
                    <p className="text-ink-muted mt-1 text-xs">{description}</p>
                    <ProfileBreadcrumbs crumbs={crumbs} />
                </div>
                <div className="flex shrink-0 items-center gap-2">
                    {showBack && onBack && (
                        <button
                            type="button"
                            onClick={onBack}
                            className="border-line text-ink hover:bg-canvas rounded-lg border px-2.5 py-1.5 text-xs font-medium"
                        >
                            ← Back
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={onClose}
                        className="text-ink-muted hover:bg-secondary flex size-8 items-center justify-center rounded-full"
                        aria-label="Close"
                    >
                        ×
                    </button>
                </div>
            </div>
        </div>
    );
}
