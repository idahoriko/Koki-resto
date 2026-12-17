import { AlertSound } from '@/lib/alertSound';
import { BlePrinter, bluetooth } from '@/lib/blePrinter';
import { BUZZERS, buzzerTest, ticketBytes, type Buzzer, type KitchenTicket, type Paper } from '@/lib/kitchenTicket';
import { queueAnswer } from '@/lib/serverAnswer';
import { STATION_PITCH, TicketAlerts, type WaitingTickets } from '@/lib/ticketAlert';
import { markRaw, reactive, toRaw } from 'vue';

// The printing of a printer device (staf/Printer.vue), kept outside the page: the staff can open another staff page
// and come back while the printers stay connected and tickets keep printing. Only a page reload ends it (a Chrome
// rule: printers chosen in the chooser are forgotten); after a reload, printers Chrome still allows are found again.

export type Slot = {
    key: string;
    label: string;
    printer: BlePrinter | null;
    state: 'none' | 'busy' | 'on' | 'off';
    error: string | null;
    paper: Paper;
    /** The printer's own buzzer or a bell on its drawer port, after every ticket. */
    buzzer: Buzzer;
};

export const station = reactive({
    slots: [] as Slot[],
    log: [] as { at: string; text: string; bad: boolean }[],
    server: 'ok' as 'ok' | 'down' | 'signed-out',
    lastContact: null as number | null,
    printedToday: 0,
    /** Tickets sent to a printer just before it dropped: they may not have come out. The staff print them again or not. */
    doubtful: [] as Doubtful[],
    /** Tickets waiting for a printer of this device that is not connected. */
    waiting: [] as WaitingTickets[],
    /** The tablet's sound for new tickets: playing, waiting for a tap (a browser rule), or turned off on this device. */
    sound: 'locked' as 'on' | 'locked' | 'off',
});

export type Doubtful = { id: number; label: string; place: string; time: string; dishes: string; printer: string; at: number };

// Remembered on the device, per station: the paper width, the printer's buzzer and the printer last chosen.
const PAPER_KEY = 'koki_printer_kertas';
const BUZZER_KEY = 'koki_printer_bunyi';
const DEVICE_KEY = 'koki_printer_perangkat';
const stored = <T>(key: string): Record<string, T> => {
    try {
        return JSON.parse(localStorage.getItem(key) ?? '{}');
    } catch {
        return {};
    }
};
const store = (key: string, station: string, value: unknown) => localStorage.setItem(key, JSON.stringify({ ...stored(key), [station]: value }));

export function setPaper(slot: Slot, paper: Paper) {
    slot.paper = paper;
    store(PAPER_KEY, slot.key, paper);
}

export function setBuzzer(slot: Slot, buzzer: Buzzer) {
    slot.buzzer = buzzer;
    store(BUZZER_KEY, slot.key, buzzer);
}

export const clock = () => new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
export function note(text: string, bad = false) {
    station.log.unshift({ at: clock(), text, bad });
    station.log.splice(30);
}

export function message(e: unknown): string {
    const err = e as { name?: string; message?: string };
    if (err?.name === 'NotFoundError') return 'Tidak ada printer yang dipilih.';
    if (err?.name === 'SecurityError') return 'Chrome menolak akses Bluetooth. Pastikan Bluetooth dan lokasi HP menyala.';
    if (err?.name === 'NetworkError') return 'Printer tidak menjawab. Nyalakan printer, dekatkan, lalu coba lagi.';

    return err?.message || 'Gagal.';
}

const raw = (s: Slot) => toRaw(s.printer);
const sharing = (printer: BlePrinter) => station.slots.filter((s) => raw(s) === printer);

/** The slots for the stations this device prints, keeping the printers of the stations it still prints. */
export function syncSlots(mine: string[], labels: { key: string; label: string }[]) {
    for (const key of mine) {
        if (!station.slots.some((s) => s.key === key)) {
            station.slots.push({
                key,
                label: labels.find((s) => s.key === key)?.label ?? key,
                printer: null,
                state: 'none',
                error: null,
                paper: stored<Paper>(PAPER_KEY)[key] === 80 ? 80 : 58,
                buzzer: BUZZERS.find((b) => b === stored<Buzzer>(BUZZER_KEY)[key]) ?? 'off',
            });
        }
    }
    for (let i = station.slots.length - 1; i >= 0; i--) {
        if (!mine.includes(station.slots[i].key)) {
            const [gone] = station.slots.splice(i, 1);
            const p = raw(gone);
            if (p && !sharing(p).length) p.disconnect();
        }
    }
}

// Every printer gets one listener; a drop marks all its stations, and heal() connects it again.
const watched = new WeakSet<BlePrinter>();
function watchDrop(printer: BlePrinter) {
    if (watched.has(printer)) return;
    watched.add(printer);
    printer.device.addEventListener('gattserverdisconnected', () => {
        const mine = sharing(printer);
        if (!mine.length) return;
        mine.forEach((s) => (s.state = 'off'));
        retry.delete(printer);
        note(`Printer ${mine.map((s) => s.label).join(' dan ')} terputus (${printer.name}). Menyambung lagi…`, true);
        doubt(printer);
    });
    printer.device.addEventListener('advertisementreceived', () => {
        if (sharing(printer).some((s) => s.state === 'off')) retry.delete(printer);
    });
}

function attach(slot: Slot, printer: BlePrinter) {
    const previous = raw(slot);
    slot.printer = printer;
    // The same printer may serve two stations; only a printer no station uses any more is let go.
    if (previous && previous !== printer && !sharing(previous).length) previous.disconnect();
    watchDrop(printer);
    store(DEVICE_KEY, slot.key, printer.device.id);
}

export async function choose(slot: Slot) {
    slot.state = 'busy';
    slot.error = null;
    void keepAwake();
    try {
        const chosen = await BlePrinter.choose();
        // A printer already connected for another station is shared, not connected twice.
        const same = station.slots.map(raw).find((p) => p && p.device.id === chosen.device.id);
        if (same && same !== chosen) chosen.disconnect();
        const printer = same ?? markRaw(chosen);
        if (!printer.connected) await printer.connect();
        attach(slot, printer);
        slot.state = 'on';
        note(`Printer ${slot.label}: ${printer.name} tersambung.`);
        void poll();
    } catch (e) {
        slot.state = slot.printer?.connected ? 'on' : slot.printer ? 'off' : 'none';
        slot.error = message(e);
        note(`Printer ${slot.label}: ${slot.error}`, true);
    }
}

export async function reconnect(slot: Slot) {
    const printer = raw(slot);
    if (!printer) return;
    slot.state = 'busy';
    slot.error = null;
    try {
        await printer.connect();
        retry.delete(printer);
        sharing(printer).forEach((s) => {
            s.state = 'on';
            s.error = null;
        });
        note(`Printer ${slot.label} tersambung lagi.`);
        void poll();
    } catch (e) {
        slot.state = 'off';
        slot.error = message(e);
        note(`Printer ${slot.label}: ${slot.error}`, true);
    }
}

export function forget(slot: Slot) {
    const printer = raw(slot);
    slot.printer = null;
    slot.state = 'none';
    slot.error = null;
    store(DEVICE_KEY, slot.key, null);
    if (printer && !sharing(printer).length) printer.disconnect();
}

export async function testPrint(slot: Slot, who: { outlet: string; device: string; staff: string }) {
    const printer = raw(slot);
    if (!printer) return;
    try {
        // A sample ticket in the real layout, so the staff see the size on this paper.
        const sample: KitchenTicket = {
            id: 0,
            station: slot.key,
            label: slot.label,
            kind: 'order',
            place: 'Tes printer',
            channel: null,
            guest: `${who.outlet} - ${who.device}`,
            number: 0,
            time: clock().slice(0, 5),
            waiter: who.staff,
            reason: null,
            lines: [{ name: 'Contoh menu', qty: 2, options: [`Kertas ${slot.paper} mm`], note: 'contoh catatan tamu' }],
        };
        await printer.print(ticketBytes(sample, slot.paper, slot.buzzer));
        note(`Printer ${slot.label}: tes tercetak (${slot.paper} mm).`);
    } catch (e) {
        slot.error = message(e);
        note(`Printer ${slot.label}: tes gagal. ${slot.error}`, true);
    }
}

/** Only the printer's buzzer, to hear whether this printer has one: nothing is printed. */
export async function testBuzzer(slot: Slot) {
    const printer = raw(slot);
    if (!printer || slot.buzzer === 'off') return;
    try {
        await printer.print(buzzerTest(slot.buzzer));
        note(`Printer ${slot.label}: perintah bunyi terkirim. Tidak terdengar? Printer ini tanpa buzzer; pilih Mati.`);
    } catch (e) {
        slot.error = message(e);
        note(`Printer ${slot.label}: coba bunyi gagal. ${slot.error}`, true);
    }
}

// The tablet's sound: a ring for every new ticket (also one that waits for its printer), and an alarm every half
// minute while tickets wait for a printer that is not connected. Chrome plays sound only once the page was tapped
// since it was opened; any tap on any staff page turns it on, and every staff page shows a band until then. It plays
// while the screen is on and Chrome shows a staff page: a screen turned off or Chrome in the background is silent.
const SOUND_KEY = 'koki_printer_suara';
const sound = new AlertSound();
const alerts = new TicketAlerts();
const wanted = () => station.sound !== 'off';
const tappedBefore = () => (navigator as unknown as { userActivation?: { hasBeenActive: boolean } }).userActivation?.hasBeenActive ?? true;
try {
    if (localStorage.getItem(SOUND_KEY) === '0') station.sound = 'off';
} catch {
    /* on by default */
}
sound.onChange = (running) => {
    if (wanted()) station.sound = running ? 'on' : 'locked';
};

/** The sound again where Chrome allows it without a tap (the page was tapped before): after a hidden tab, a call. */
function wakeSound() {
    if (!wanted()) return;
    if (tappedBefore()) sound.wake();
    station.sound = sound.running ? 'on' : 'locked';
}

/** From a tap: the tablet's sound on, with a ring to hear it. */
export async function soundOn(): Promise<boolean> {
    localStorage.setItem(SOUND_KEY, '1');
    station.sound = 'locked';
    const ok = await sound.unlock();
    if (!wanted()) return false;
    station.sound = ok ? 'on' : 'locked';
    if (ok) sound.ring(STATION_PITCH[station.slots[0]?.key] ?? 880);

    return ok;
}

export function soundOff() {
    localStorage.setItem(SOUND_KEY, '0');
    station.sound = 'off';
}

/** A sound the browser stopped since (another app took the speaker) is started again first, where Chrome allows it. */
async function chime(kind: 'ring' | 'alarm', pitch = 880) {
    if (!wanted()) return;
    if (!sound.running && tappedBefore()) await sound.unlock();
    if (!wanted()) return;
    station.sound = sound.running ? 'on' : 'locked';
    if (kind === 'ring') sound.ring(pitch);
    else sound.alarm();
}

// Chrome allows sound from a tap (a touch ends with pointerup): the first tap on any staff page turns it on.
if (typeof document !== 'undefined') {
    const tapped = () => {
        if (!station.slots.length || station.sound !== 'locked') return;
        void sound.unlock().then((ok) => {
            if (wanted()) station.sound = ok ? 'on' : 'locked';
        });
    };
    for (const type of ['pointerup', 'touchend', 'click', 'keydown']) document.addEventListener(type, tapped, { capture: true, passive: true });
}

/**
 * After a page reload: the printers Chrome still allows this site (getDevices, where Chrome offers it) are matched
 * to their stations again and connected without the chooser. Where Chrome does not offer it, printers are chosen again.
 */
let restored = false;
export async function restore() {
    if (restored) return;
    restored = true;
    const bt = bluetooth();
    if (!bt?.getDevices) return;
    try {
        const devices = await bt.getDevices();
        const ids = stored<string | null>(DEVICE_KEY);
        const made = new Map<string, BlePrinter>();
        for (const slot of station.slots) {
            const device = devices.find((d) => d.id === ids[slot.key]);
            if (!device || slot.printer) continue;
            const printer = made.get(device.id) ?? markRaw(new BlePrinter(device));
            made.set(device.id, printer);
            attach(slot, printer);
            slot.state = 'off';
            note(`Printer ${slot.label}: menyambung lagi ke ${printer.name}…`);
        }
        void poll();
    } catch {
        /* the printers are chosen again by hand */
    }
}

/**
 * After a page reload on any staff page (a deploy reloads every open page): a device that prints tickets and had
 * printers chosen takes up printing again without the staff opening the printer page. Printers Chrome no longer
 * allows stay to be chosen again there; the band on every staff page says so.
 */
export function resume(stations: { key: string; label: string }[]) {
    if (station.slots.length || !stations.length) return;
    const ids = stored<string | null>(DEVICE_KEY);
    if (!stations.some((s) => ids[s.key])) return;
    syncSlots(
        stations.map((s) => s.key),
        stations,
    );
    start();
    void restore();
}

// A ticket goes out over Bluetooth in pieces the printer keeps in its buffer; a printer that drops a few seconds later
// (switched off, out of reach, flat battery) may never print it, while the page already counted it printed. Those
// tickets are kept here until the staff say whether they came out; "Cetak lagi" asks the server for a copy
// (KitchenTickets::again, within AGAIN_MINUTES), which prints once the printer is back.
const LOST_MS = 20000;
const DOUBT_KEY = 'koki_printer_ragu';
const DOUBT_MS = 14 * 60000;
const sent: { printer: BlePrinter; at: number; ticket: KitchenTicket }[] = [];

function keepDoubts() {
    localStorage.setItem(DOUBT_KEY, JSON.stringify(station.doubtful));
}
try {
    const kept = JSON.parse(localStorage.getItem(DOUBT_KEY) ?? '[]') as Doubtful[];
    station.doubtful = kept.filter((d) => Date.now() - d.at < DOUBT_MS);
} catch {
    /* nothing kept */
}

function doubt(printer: BlePrinter) {
    const now = Date.now();
    for (let i = sent.length - 1; i >= 0; i--) {
        const s = sent[i];
        if (now - s.at > LOST_MS) sent.splice(i, 1);
        else if (s.printer === printer) {
            sent.splice(i, 1);
            if (s.ticket.id && !station.doubtful.some((d) => d.id === s.ticket.id)) {
                station.doubtful.push({
                    id: s.ticket.id,
                    label: s.ticket.label,
                    place: s.ticket.place,
                    time: s.ticket.time,
                    dishes: s.ticket.lines.map((l) => `${l.qty}x ${l.name}`).join(', '),
                    printer: printer.name,
                    at: now,
                });
            }
        }
    }
    keepDoubts();
}

/** The staff say these tickets came out after all (no id: all of them). */
export function dismissDoubt(ids?: number[]) {
    station.doubtful = ids ? station.doubtful.filter((d) => !ids.includes(d.id)) : [];
    keepDoubts();
}

/** These tickets are printed once more, marked "CETAK LAGI", as soon as their printer is connected. */
export async function printAgain(ids: number[]): Promise<boolean> {
    try {
        const res = await send(route('staf.printer.again'), { ids });
        if (!res.ok) throw new Error(String(res.status));
        const { made } = (await res.json()) as { made: number };
        const gone = station.doubtful.filter((d) => ids.includes(d.id));
        dismissDoubt(ids);
        note(
            made
                ? `Cetak lagi: ${gone.map((d) => `${d.label} ${d.place}`).join(', ')}.`
                : 'Tiket itu sudah pernah dicetak lagi atau sudah lebih dari 15 menit; pakai Cetak ulang tiket dengan PIN manager.',
            !made,
        );
        void poll();

        return true;
    } catch {
        note('Cetak lagi gagal terkirim ke server. Coba lagi.', true);

        return false;
    }
}

// A dropped printer is connected again without a tap: first after a few seconds, then less often, never giving up.
// One printer at a time, between tickets.
const RETRY_SECONDS = [2, 4, 8, 15, 30];
const retry = new Map<BlePrinter, { at: number; tries: number }>();
async function heal() {
    const dropped = new Set<BlePrinter>();
    station.slots.forEach((s) => {
        const p = raw(s);
        if (p && s.state === 'off') dropped.add(p);
    });
    for (const printer of dropped) {
        const r = retry.get(printer) ?? { at: 0, tries: 0 };
        if (Date.now() < r.at) continue;
        const mine = sharing(printer);
        try {
            // A printer found again after a reload may need to be heard first (Chrome's advertisement watch).
            if (printer.device.watchAdvertisements && !printer.device.watchingAdvertisements) {
                await printer.device.watchAdvertisements().catch(() => undefined);
            }
            if (!printer.connected) await printer.connect();
            retry.delete(printer);
            mine.forEach((s) => {
                s.state = 'on';
                s.error = null;
            });
            note(`Printer ${mine.map((s) => s.label).join(' dan ')} tersambung lagi (${printer.name}).`);
        } catch (e) {
            const tries = r.tries + 1;
            retry.set(printer, { at: Date.now() + RETRY_SECONDS[Math.min(tries, RETRY_SECONDS.length) - 1] * 1000, tries });
            mine.forEach((s) => (s.error = `${message(e)} Dicoba lagi otomatis (${tries}×).`));
        }
    }
}

// Every 25 seconds without a ticket, a status request that prints nothing keeps the printer from dropping the link.
const KEEPALIVE_MS = 25000;
async function keepAlive() {
    const live = new Set<BlePrinter>();
    station.slots.forEach((s) => {
        const p = raw(s);
        if (p && s.state === 'on') live.add(p);
    });
    for (const printer of live) {
        if (Date.now() - printer.lastWrite < KEEPALIVE_MS) continue;
        try {
            await printer.ping();
        } catch {
            if (!printer.connected) {
                sharing(printer).forEach((s) => (s.state = 'off'));
                doubt(printer);
            }
        }
    }
}

// The screen stays on while this device prints.
type Lock = { released?: boolean; release: () => Promise<void> };
let wakeLock: Lock | null = null;
export async function keepAwake() {
    if (wakeLock && !wakeLock.released) return;
    try {
        const nav = navigator as unknown as { wakeLock?: { request: (t: string) => Promise<Lock> } };
        wakeLock = (await nav.wakeLock?.request('screen')) ?? null;
    } catch {
        /* the screen may dim; Bluetooth keeps working while the page is open */
    }
}

// The queue: every few seconds, the server gets the stations with a connected printer and answers with the tickets
// to print. Each printed ticket is reported; until the server has it, it is not printed twice.
const POLL_MS = 3000;
const printedHere = new Set<number>();
let unreported: number[] = [];
let busy = false;
let timer: ReturnType<typeof setInterval> | undefined;

const xsrf = () => decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '');
async function send(url: string, body: unknown, again = true): Promise<Response> {
    const res = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        body: JSON.stringify(body),
    });
    // A new session token after a long while: fetch it and try once more.
    if (res.status === 419 && again) {
        await fetch(route('staf.signal'), { credentials: 'same-origin' });

        return send(url, body, false);
    }

    return res;
}

export async function poll() {
    if (busy) return;
    busy = true;
    try {
        // The screen lock again where Android let go of it (battery saver, a call).
        if (document.visibilityState === 'visible') void keepAwake();
        await heal();
        await keepAlive();
        if (station.server === 'signed-out') return;
        if (unreported.length) await report();
        const connected = station.slots.filter((s) => s.state === 'on' && raw(s)?.connected).map((s) => s.key);
        const res = await send(route('staf.printer.queue'), { connected });
        const answer = queueAnswer({ redirected: res.redirected, status: res.status, contentType: res.headers.get('content-type') });
        if (answer === 'signed-out') {
            station.server = 'signed-out';

            return;
        }
        if (answer === 'down') throw new Error(String(res.status));
        station.server = 'ok';
        station.lastContact = Date.now();
        const data = (await res.json()) as { on: boolean; tickets: KitchenTicket[]; waiting?: WaitingTickets[] };
        const waiting = (data.waiting ?? []).filter((w) => w.ids.length);
        const alert = alerts.check(data.tickets, waiting, Date.now());
        if (alert.ring) void chime('ring', alert.ring);
        else if (alert.alarm) void chime('alarm');
        for (const w of waiting) {
            if (!station.waiting.some((x) => x.station === w.station)) {
                note(`Tiket ${w.label} masuk, tapi printer ${w.label} belum tersambung. Tiket menunggu dan tercetak setelah tersambung.`, true);
            }
        }
        station.waiting = waiting;
        for (const t of data.tickets) {
            if (printedHere.has(t.id)) {
                unreported.push(t.id);
                continue;
            }
            const slot = station.slots.find((s) => s.key === t.station);
            const printer = slot ? raw(slot) : null;
            if (!slot || !printer) continue;
            try {
                await printer.print(ticketBytes(t, slot.paper, slot.buzzer));
                sent.push({ printer, at: Date.now(), ticket: t });
                printedHere.add(t.id);
                unreported.push(t.id);
                station.printedToday++;
                note(
                    `${t.again_of ? 'Cetak lagi ' : t.kind === 'cancel' ? 'BATAL ' : t.kind === 'reprint' ? 'Cetak ulang ' : ''}${t.label}: ${t.place} (${t.lines.length} menu).`,
                );
            } catch (e) {
                slot.state = printer.connected ? 'on' : 'off';
                slot.error = message(e);
                note(`Tiket ${t.label} ${t.place} gagal dicetak: ${slot.error}`, true);
                break;
            }
        }
        await report();
    } catch {
        station.server = 'down';
    } finally {
        busy = false;
    }
}

async function report() {
    if (!unreported.length) return;
    const ids = [...new Set(unreported)];
    const res = await send(route('staf.printer.printed'), { ids });
    if (res.ok) unreported = unreported.filter((id) => !ids.includes(id));
}

/** Starts printing (once per page load) and asks the server again, e.g. after signing in once more. */
export function start() {
    if (station.server === 'signed-out') station.server = 'ok';
    if (!timer) {
        timer = setInterval(poll, POLL_MS);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                // Chrome lets go of the screen lock when the page is hidden; it is asked for again.
                void keepAwake();
                wakeSound();
                void poll();
            }
        });
    }
    void keepAwake();
    wakeSound();
    void poll();
}
