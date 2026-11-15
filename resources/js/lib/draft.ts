// Drafts kept on the device while staff fill a long form: the shared tablet locks after a few idle minutes.
// Storage can be unavailable (private mode, full); the form still works, it just is not kept across a lock.

export function loadDraft<T>(key: string): T | null {
    try {
        const raw = localStorage.getItem(key);
        return raw ? (JSON.parse(raw) as T) : null;
    } catch {
        return null;
    }
}

export function saveDraft(key: string, value: unknown): void {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        /* not kept */
    }
}

export function clearDraft(key: string): void {
    try {
        localStorage.removeItem(key);
    } catch {
        /* nothing to clean up */
    }
}
