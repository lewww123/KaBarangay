export type OfflineSessionPayload = {
    identity?: unknown;
    scope?: unknown;
    owner?: unknown;
    csrfToken?: unknown;
    [key: string]: unknown;
};

let pending: Promise<OfflineSessionPayload | null> | null = null;

export function fetchOfflineSession(
    options: {
        signal?: AbortSignal;
        timeoutMs?: number;
        requireOk?: boolean;
    } = {},
): Promise<OfflineSessionPayload | null> {
    if (options.signal?.aborted) {
        return Promise.resolve(null);
    }
    if (pending) {
        return pending;
    }

    const controller = new AbortController();
    const timeoutMs = options.timeoutMs ?? 8000;
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    const onAbort = () => controller.abort();
    options.signal?.addEventListener('abort', onAbort, { once: true });

    let request: Promise<OfflineSessionPayload | null>;
    request = fetch('/offline/session', {
        credentials: 'same-origin',
        cache: 'no-store',
        signal: controller.signal,
        headers: { Accept: 'application/json' },
    })
        .then(async (response) => {
            if (options.requireOk !== false && !response.ok) return null;
            return (await response.json()) as OfflineSessionPayload;
        })
        .catch(() => null)
        .finally(() => {
            clearTimeout(timer);
            options.signal?.removeEventListener('abort', onAbort);
            if (pending === request) pending = null;
        });

    pending = request;
    return request;
}
