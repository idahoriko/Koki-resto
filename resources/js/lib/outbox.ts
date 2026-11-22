/**
 * Inputs kept on the phone or tablet until they reach the server (mode offline, fase 1: Catat waste, Terima barang).
 *
 * Every save goes into IndexedDB first, then is sent. Without signal it stays and is sent later, in the order it was
 * recorded; the server stores an input once per client_ref, so sending again is always safe. Each item carries the
 * staff pass from the PIN sign-in (X-Staff-Pass), so it is recorded for whoever recorded it even after the tablet
 * locked, and its age by the device clock (age_seconds), so the server knows when it was recorded.
 *
 * Without IndexedDB (private mode, old browser) a save is sent straight away and is not kept.
 */

export type OutboxItem = {
    client_ref: string;
    kind: 'waste' | 'receipt';
    /** Where the save is posted, e.g. route('staf.waste.store'). */
    url: string;
    /** Form fields; arrays and objects are sent in bracket notation (lines[0][move_id]). */
    fields: Record<string, unknown>;
    photo: Blob | null;
    pass: string;
    /** Date.now() when staff pressed save. */
    saved_at: number;
    /** What staff see in the list, e.g. "Waste Tenderloin 1,2 kg". */
    label: string;
    staff: string;
    state: 'waiting' | 'failed';
    error: string | null;
    attempts: number;
};

export type Saved = { client_ref: string; status: string; notice: string; locked: boolean };

export type SendResult =
    | { kind: 'saved'; body: Saved }
    /** 422: the server refused the input as it is; errors per field. */
    | { kind: 'invalid'; message: string; errors: Record<string, string> }
    /** 401/403/404/409/410: will not get better by sending again (pass no longer good, delivery gone). */
    | { kind: 'refused'; message: string }
    /** No signal, timeout, or a server hiccup: keep and send later. */
    | { kind: 'offline' };

const DB_NAME = 'koki-outbox';
const STORE = 'items';
const TIMEOUT_MS = 30_000;
export const CHANGED_EVENT = 'koki-outbox';

let dbPromise: Promise<IDBDatabase | null> | null = null;

/** Gives up on a request after TIMEOUT_MS where the browser supports it (older browsers wait for the network). */
function timeout(): AbortSignal | undefined {
    return typeof AbortSignal !== 'undefined' && 'timeout' in AbortSignal ? AbortSignal.timeout(TIMEOUT_MS) : undefined;
}

function openDb(): Promise<IDBDatabase | null> {
    if (dbPromise) return dbPromise;
    dbPromise = new Promise((resolve) => {
        try {
            if (typeof indexedDB === 'undefined') return resolve(null);
            const req = indexedDB.open(DB_NAME, 1);
            req.onupgradeneeded = () => req.result.createObjectStore(STORE, { keyPath: 'client_ref' });
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => resolve(null);
            req.onblocked = () => resolve(null);
        } catch {
            resolve(null);
        }
    });
    return dbPromise;
}

/** For tests: forget the open database so the next call opens it again. */
export function resetForTests(): void {
    dbPromise = null;
    flushing = null;
}

function tx<T>(db: IDBDatabase, mode: IDBTransactionMode, run: (store: IDBObjectStore) => IDBRequest<T>): Promise<T> {
    return new Promise((resolve, reject) => {
        const t = db.transaction(STORE, mode);
        const req = run(t.objectStore(STORE));
        t.oncomplete = () => resolve(req.result);
        t.onerror = () => reject(t.error);
        t.onabort = () => reject(t.error);
    });
}

function changed(): void {
    if (typeof window !== 'undefined') window.dispatchEvent(new Event(CHANGED_EVENT));
}

export async function available(): Promise<boolean> {
    return (await openDb()) !== null;
}

/** Items in the order they were recorded. */
export async function list(): Promise<OutboxItem[]> {
    const db = await openDb();
    if (!db) return [];
    const items = await tx<OutboxItem[]>(db, 'readonly', (s) => s.getAll() as IDBRequest<OutboxItem[]>);
    return items.sort((a, b) => a.saved_at - b.saved_at);
}

async function put(item: OutboxItem): Promise<void> {
    const db = await openDb();
    if (!db) return;
    await tx(db, 'readwrite', (s) => s.put(item));
    changed();
}

export async function remove(clientRef: string): Promise<void> {
    const db = await openDb();
    if (!db) return;
    await tx(db, 'readwrite', (s) => s.delete(clientRef));
    changed();
}

function appendField(form: FormData, key: string, value: unknown): void {
    if (value === null || value === undefined) return;
    if (Array.isArray(value)) {
        value.forEach((v, i) => appendField(form, `${key}[${i}]`, v));
    } else if (typeof value === 'object') {
        Object.entries(value as Record<string, unknown>).forEach(([k, v]) => appendField(form, `${key}[${k}]`, v));
    } else {
        form.append(key, String(value));
    }
}

function xsrfToken(): string | null {
    if (typeof document === 'undefined') return null;
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : null;
}

/** A fresh session and CSRF token, for an item kept past the session lifetime (419). */
async function refreshSession(): Promise<boolean> {
    try {
        const res = await fetch('/staf/sinyal', { credentials: 'same-origin', signal: timeout() });
        return res.ok;
    } catch {
        return false;
    }
}

async function post(item: OutboxItem, now: boolean): Promise<Response> {
    const form = new FormData();
    Object.entries(item.fields).forEach(([k, v]) => appendField(form, k, v));
    form.append('age_seconds', String(Math.max(0, Math.round((Date.now() - item.saved_at) / 1000))));
    if (item.photo) form.append('photo', item.photo, 'foto.jpg');

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-Staff-Pass': item.pass,
    };
    const token = xsrfToken();
    if (token) headers['X-XSRF-TOKEN'] = token;
    // The staff member is waiting on the form: the server shows the saved notice on the next page.
    if (now) headers['X-Outbox-Now'] = '1';

    return fetch(item.url, { method: 'POST', body: form, headers, credentials: 'same-origin', signal: timeout() });
}

async function message(res: Response, fallback: string): Promise<{ message: string; errors: Record<string, string> }> {
    try {
        const body = await res.json();
        const errors: Record<string, string> = {};
        for (const [k, v] of Object.entries(body?.errors ?? {})) errors[k] = Array.isArray(v) ? String(v[0]) : String(v);
        return { message: Object.values(errors)[0] ?? body?.message ?? fallback, errors };
    } catch {
        return { message: fallback, errors: {} };
    }
}

/** Sends one item once (and once more after refreshing an expired session). Never throws. */
export async function send(item: OutboxItem, now = false): Promise<SendResult> {
    try {
        let res = await post(item, now);
        if (res.status === 419 && (await refreshSession())) res = await post(item, now);

        if (res.ok) return { kind: 'saved', body: (await res.json()) as Saved };
        if (res.status === 422) return { kind: 'invalid', ...(await message(res, 'Isian belum lengkap.')) };
        if ([401, 403, 404, 409, 410].includes(res.status)) {
            const fallback = res.status === 404 ? 'Data ini tidak ditemukan lagi di server.' : 'Ditolak server. Masuk ulang dengan PIN.';
            return { kind: 'refused', message: (await message(res, fallback)).message };
        }
        return { kind: 'offline' };
    } catch {
        return { kind: 'offline' };
    }
}

/**
 * A save staff are waiting for: kept first, then sent. Returns what happened and whether the item is still kept
 * (waiting for signal, or failed for staff to see). An input the server refused as it is (422) is not kept.
 */
export async function submit(item: OutboxItem): Promise<{ result: SendResult; kept: boolean }> {
    const db = await openDb();
    if (db) {
        await put(item);
        persist();
    }

    const result = await send(item, true);
    if (!db) return { result, kept: false };

    if (result.kind === 'saved' || result.kind === 'invalid') {
        await remove(item.client_ref);
        return { result, kept: false };
    }
    if (result.kind === 'refused') await put({ ...item, state: 'failed', error: result.message, attempts: item.attempts + 1 });
    else await put({ ...item, attempts: item.attempts + 1 });

    return { result, kept: true };
}

let flushing: Promise<void> | null = null;

/**
 * Sends waiting items in the order they were recorded; stops at the first one that finds no signal. One sender at a
 * time in this page (and across tabs where the browser has Web Locks).
 */
export function flush(): Promise<void> {
    if (flushing) return flushing;
    const run = async () => {
        for (const item of await list()) {
            if (item.state !== 'waiting') continue;
            const result = await send(item);
            if (result.kind === 'offline') {
                await put({ ...item, attempts: item.attempts + 1 });
                break;
            }
            if (result.kind === 'saved') await remove(item.client_ref);
            else await put({ ...item, state: 'failed', error: result.message, attempts: item.attempts + 1 });
        }
    };
    const locks = typeof navigator !== 'undefined' ? (navigator as Navigator & { locks?: LockManager }).locks : undefined;
    flushing = (locks ? locks.request(DB_NAME, run) : run()).finally(() => (flushing = null));
    return flushing;
}

let persistAsked = false;

/** Asks the browser not to clear the queue when storage runs low. */
function persist(): void {
    if (persistAsked) return;
    persistAsked = true;
    try {
        void navigator.storage?.persist?.();
    } catch {
        /* best effort */
    }
}
