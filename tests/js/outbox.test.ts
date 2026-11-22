import { flush, list, resetForTests, submit, type OutboxItem } from '@/lib/outbox';
import { IDBFactory } from 'fake-indexeddb';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The device queue must never lose an input and never send one twice: what staff save without signal stays until the
// server has it, in the order it was recorded.

type Call = { url: string; headers: Record<string, string>; body: FormData | undefined };

const calls: Call[] = [];
let answers: Array<Response | Error> = [];

function json(status: number, body: unknown): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

const saved = (ref: string) => json(201, { client_ref: ref, status: 'pending', notice: 'Tercatat.', locked: false });

function item(ref: string, overrides: Partial<OutboxItem> = {}): OutboxItem {
    return {
        client_ref: ref,
        kind: 'waste',
        url: '/staf/waste',
        fields: { client_ref: ref, product_id: 7, quantity: 1.2, reason: 'Basi / busuk', note: null },
        photo: null,
        pass: 'pass-dewi',
        saved_at: Date.now(),
        label: `Waste ${ref}`,
        staff: 'Dewi',
        state: 'waiting',
        error: null,
        attempts: 0,
        ...overrides,
    };
}

/** Puts an item in the queue as if it had been saved without signal earlier. */
async function keptOffline(ref: string, overrides: Partial<OutboxItem> = {}) {
    answers.push(new TypeError('Failed to fetch'));
    await submit(item(ref, overrides));
}

beforeEach(() => {
    globalThis.indexedDB = new IDBFactory();
    resetForTests();
    calls.length = 0;
    answers = [];
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init?: RequestInit) => {
            calls.push({ url, headers: (init?.headers ?? {}) as Record<string, string>, body: init?.body as FormData | undefined });
            const next = answers.shift();
            if (!next) throw new Error(`no answer prepared for ${url}`);
            if (next instanceof Error) throw next;
            return next;
        }),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

describe('submit (staff are waiting on the form)', () => {
    it('sends the input with the staff pass and removes it once the server has it', async () => {
        answers.push(saved('a'));

        const { result, kept } = await submit(item('a', { fields: { client_ref: 'a', lines: [{ move_id: 70, received: 5 }] } }));

        expect(result.kind).toBe('saved');
        expect(kept).toBe(false);
        expect(await list()).toEqual([]);
        expect(calls[0].headers['X-Staff-Pass']).toBe('pass-dewi');
        expect(calls[0].headers['X-Outbox-Now']).toBe('1');
        expect(calls[0].headers.Accept).toBe('application/json');
        expect(calls[0].body?.get('lines[0][move_id]')).toBe('70');
        expect(calls[0].body?.get('age_seconds')).toBe('0');
    });

    it('keeps the input on the device when there is no signal', async () => {
        answers.push(new TypeError('Failed to fetch'));

        const { result, kept } = await submit(item('a'));

        expect(result.kind).toBe('offline');
        expect(kept).toBe(true);
        expect(await list()).toMatchObject([{ client_ref: 'a', state: 'waiting', attempts: 1 }]);
    });

    it('keeps the input when the server has a hiccup', async () => {
        answers.push(json(502, {}));

        expect((await submit(item('a'))).kept).toBe(true);
        expect(await list()).toHaveLength(1);
    });

    it('drops an input the server refuses as it is, with its field errors for the form', async () => {
        answers.push(json(422, { message: 'invalid', errors: { reason: ['Pilih alasan.'] } }));

        const { result, kept } = await submit(item('a'));

        expect(kept).toBe(false);
        expect(result).toEqual({ kind: 'invalid', message: 'Pilih alasan.', errors: { reason: 'Pilih alasan.' } });
        expect(await list()).toEqual([]);
    });

    it('keeps an input refused for good as failed, for staff to see', async () => {
        answers.push(json(401, { message: 'Kartu staf tidak berlaku lagi.' }));

        const { result } = await submit(item('a'));

        expect(result).toEqual({ kind: 'refused', message: 'Kartu staf tidak berlaku lagi.' });
        expect(await list()).toMatchObject([{ client_ref: 'a', state: 'failed', error: 'Kartu staf tidak berlaku lagi.' }]);
    });

    it('sends the photo kept with the input', async () => {
        answers.push(saved('a'));

        await submit(item('a', { photo: new Blob(['jpeg-bytes'], { type: 'image/jpeg' }) }));

        const photo = calls[0].body?.get('photo') as File;
        expect(await photo.text()).toBe('jpeg-bytes');
    });
});

describe('flush (sending what waits, in the background)', () => {
    it('sends waiting inputs in the order they were recorded, with their age', async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date('2026-11-23T03:00:00Z'));
        await keptOffline('first');
        vi.setSystemTime(new Date('2026-11-23T03:10:00Z'));
        await keptOffline('second');
        vi.setSystemTime(new Date('2026-11-23T04:00:00Z'));
        calls.length = 0;
        answers.push(saved('first'), saved('second'));

        await flush();

        expect(calls.map((c) => c.body?.get('client_ref'))).toEqual(['first', 'second']);
        expect(calls.map((c) => c.body?.get('age_seconds'))).toEqual(['3600', '3000']);
        expect(calls[0].headers['X-Outbox-Now']).toBeUndefined();
        expect(await list()).toEqual([]);
    });

    it('stops at the first input that finds no signal and keeps the rest', async () => {
        await keptOffline('first');
        await keptOffline('second');
        calls.length = 0;
        answers.push(new TypeError('Failed to fetch'));

        await flush();

        expect(calls).toHaveLength(1);
        expect((await list()).map((i) => i.client_ref)).toEqual(['first', 'second']);
    });

    it('marks an input the server refuses as failed and goes on with the next', async () => {
        await keptOffline('first');
        await keptOffline('second');
        answers.push(json(422, { message: 'x', errors: { receipt: ['Kiriman ini sudah dicatat oleh orang lain.'] } }), saved('second'));

        await flush();

        expect(await list()).toMatchObject([{ client_ref: 'first', state: 'failed', error: 'Kiriman ini sudah dicatat oleh orang lain.' }]);
    });

    it('leaves failed inputs alone', async () => {
        answers.push(json(401, { message: 'Kartu staf tidak berlaku lagi.' }));
        await submit(item('a'));
        calls.length = 0;

        await flush();

        expect(calls).toHaveLength(0);
    });

    it('gets a fresh session when the old one ran out, then sends once more', async () => {
        await keptOffline('a');
        calls.length = 0;
        answers.push(json(419, { message: 'CSRF token mismatch.' }), new Response(null, { status: 204 }), saved('a'));

        await flush();

        expect(calls.map((c) => c.url)).toEqual(['/staf/waste', '/staf/sinyal', '/staf/waste']);
        expect(await list()).toEqual([]);
    });

    it('sends each input once when two flushes start together', async () => {
        await keptOffline('a');
        calls.length = 0;
        answers.push(saved('a'));

        await Promise.all([flush(), flush()]);

        expect(calls).toHaveLength(1);
    });
});
