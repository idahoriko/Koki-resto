<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { BlePrinter, bluetooth } from '@/lib/blePrinter';
import { PAPERS, ticketBytes, type KitchenTicket, type Paper } from '@/lib/kitchenTicket';
import { Head, router } from '@inertiajs/vue3';
import { computed, markRaw, onBeforeUnmount, onMounted, reactive, ref, toRaw, watch } from 'vue';

// The phone or tablet next to the kitchen and bar: it prints their tickets on Bluetooth receipt printers. The server
// keeps every ticket until this page says it printed it, so a printer off for a while prints what it missed.
const props = defineProps<{
    outlet: string;
    staff: string;
    device: string;
    back: string | null;
    ticketsOn: boolean;
    stations: { key: string; label: string; other: string | null }[];
    mine: string[];
}>();

type Slot = {
    key: string;
    label: string;
    printer: BlePrinter | null;
    state: 'none' | 'busy' | 'on' | 'off';
    error: string | null;
    paper: Paper;
};

// The paper width of each station's printer, remembered on this device.
const PAPER_KEY = 'koki_printer_kertas';
const papers = (): Record<string, Paper> => {
    try {
        return JSON.parse(localStorage.getItem(PAPER_KEY) ?? '{}');
    } catch {
        return {};
    }
};
const setPaper = (slot: Slot, paper: Paper) => {
    slot.paper = paper;
    localStorage.setItem(PAPER_KEY, JSON.stringify({ ...papers(), [slot.key]: paper }));
};

const supported = !!bluetooth();
const slots = reactive<Slot[]>([]);
const syncSlots = () => {
    for (const key of props.mine) {
        if (!slots.some((s) => s.key === key)) {
            slots.push({
                key,
                label: props.stations.find((s) => s.key === key)?.label ?? key,
                printer: null,
                state: 'none',
                error: null,
                paper: papers()[key] === 80 ? 80 : 58,
            });
        }
    }
    for (let i = slots.length - 1; i >= 0; i--) {
        if (!props.mine.includes(slots[i].key)) {
            slots[i].printer?.disconnect();
            slots.splice(i, 1);
        }
    }
};
syncSlots();
watch(() => props.mine, syncSlots);

// Which stations this device prints: saved on the server, so only one device prints each station.
const picked = ref<string[]>([...props.mine]);
watch(
    () => props.mine,
    (m) => (picked.value = [...m]),
);
const pickChanged = computed(() => [...picked.value].sort().join() !== [...props.mine].sort().join());
const togglePick = (key: string) => {
    picked.value = picked.value.includes(key) ? picked.value.filter((k) => k !== key) : [...picked.value, key];
};
const savePick = () => router.post(route('staf.printer.stations'), { stations: picked.value }, { preserveScroll: true });

const log = ref<{ at: string; text: string; bad: boolean }[]>([]);
const clock = () => new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
const note = (text: string, bad = false) => {
    log.value.unshift({ at: clock(), text, bad });
    log.value.splice(30);
};

const message = (e: unknown): string => {
    const err = e as { name?: string; message?: string };
    if (err?.name === 'NotFoundError') return 'Tidak ada printer yang dipilih.';
    if (err?.name === 'SecurityError') return 'Chrome menolak akses Bluetooth. Pastikan Bluetooth dan lokasi HP menyala.';
    if (err?.name === 'NetworkError') return 'Printer tidak menjawab. Nyalakan printer, dekatkan, lalu coba lagi.';

    return err?.message || 'Gagal.';
};

// The screen stays on while this page prints (asked on a tap, as browsers require).
let wakeLock: { release: () => Promise<void> } | null = null;
const keepAwake = async () => {
    try {
        const nav = navigator as unknown as { wakeLock?: { request: (t: string) => Promise<{ release: () => Promise<void> }> } };
        wakeLock = (await nav.wakeLock?.request('screen')) ?? null;
    } catch {
        /* the screen may dim; Bluetooth keeps working while the page is open */
    }
};

const watchDrop = (slot: Slot, printer: BlePrinter) => {
    printer.device.addEventListener('gattserverdisconnected', () => {
        if (toRaw(slot.printer) !== printer) return;
        slot.state = 'off';
        note(`Printer ${slot.label} terputus (${printer.name}).`, true);
    });
};

async function choose(slot: Slot) {
    slot.state = 'busy';
    slot.error = null;
    void keepAwake();
    try {
        const printer = markRaw(await BlePrinter.choose());
        const previous = toRaw(slot.printer);
        slot.printer = printer;
        // The same printer may serve two stations; only another one is let go.
        if (previous && previous.device.id !== printer.device.id && !slots.some((s) => s !== slot && toRaw(s.printer) === previous)) {
            previous.disconnect();
        }
        watchDrop(slot, printer);
        slot.state = 'on';
        note(`Printer ${slot.label}: ${printer.name} tersambung.`);
        void poll();
    } catch (e) {
        slot.state = slot.printer?.connected ? 'on' : slot.printer ? 'off' : 'none';
        slot.error = message(e);
        note(`Printer ${slot.label}: ${slot.error}`, true);
    }
}

async function reconnect(slot: Slot) {
    if (!slot.printer) return;
    slot.state = 'busy';
    slot.error = null;
    try {
        await toRaw(slot.printer).connect();
        slot.state = 'on';
        note(`Printer ${slot.label} tersambung lagi.`);
        void poll();
    } catch (e) {
        slot.state = 'off';
        slot.error = message(e);
        note(`Printer ${slot.label}: ${slot.error}`, true);
    }
}

async function testPrint(slot: Slot) {
    if (!slot.printer) return;
    try {
        // A sample ticket in the real layout, so the staff see the size on this paper.
        const sample: KitchenTicket = {
            id: 0,
            station: slot.key,
            label: slot.label,
            kind: 'order',
            place: 'Tes printer',
            channel: null,
            guest: `${props.outlet} - ${props.device}`,
            number: 0,
            time: clock().slice(0, 5),
            waiter: props.staff,
            reason: null,
            lines: [{ name: 'Contoh menu', qty: 2, options: [`Kertas ${slot.paper} mm`], note: 'contoh catatan tamu' }],
        };
        await toRaw(slot.printer).print(ticketBytes(sample, slot.paper));
        note(`Printer ${slot.label}: tes tercetak (${slot.paper} mm).`);
    } catch (e) {
        slot.error = message(e);
        note(`Printer ${slot.label}: tes gagal. ${slot.error}`, true);
    }
}

function forget(slot: Slot) {
    const printer = toRaw(slot.printer);
    slot.printer = null;
    slot.state = 'none';
    if (printer && !slots.some((s) => toRaw(s.printer) === printer)) printer.disconnect();
}

// The queue: every few seconds, the server gets the stations with a connected printer and answers with the tickets
// to print. Each printed ticket is reported; until the server has it, it is not printed twice.
const POLL_MS = 3000;
const printedHere = new Set<number>();
let unreported: number[] = [];
const server = ref<'ok' | 'down' | 'signed-out'>('ok');
const lastContact = ref<number | null>(null);
const printedToday = ref(0);
let busy = false;
let timer: ReturnType<typeof setInterval> | undefined;

const xsrf = () => decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '');
async function send(url: string, body: unknown, retry = true): Promise<Response> {
    const res = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        body: JSON.stringify(body),
    });
    // A new session token after a long while: fetch it and try once more.
    if (res.status === 419 && retry) {
        await fetch(route('staf.signal'), { credentials: 'same-origin' });

        return send(url, body, false);
    }

    return res;
}

async function poll() {
    if (busy || server.value === 'signed-out') return;
    busy = true;
    try {
        if (unreported.length) await report();
        const connected = slots.filter((s) => s.printer && s.state === 'on' && toRaw(s.printer)?.connected).map((s) => s.key);
        const res = await send(route('staf.printer.queue'), { connected });
        if (res.redirected || res.status === 401 || res.status === 403 || !res.headers.get('content-type')?.includes('json')) {
            server.value = 'signed-out';

            return;
        }
        if (!res.ok) throw new Error(String(res.status));
        server.value = 'ok';
        lastContact.value = Date.now();
        const data = (await res.json()) as { on: boolean; tickets: KitchenTicket[] };
        for (const t of data.tickets) {
            if (printedHere.has(t.id)) {
                unreported.push(t.id);
                continue;
            }
            const slot = slots.find((s) => s.key === t.station);
            const printer = slot?.printer ? toRaw(slot.printer) : null;
            if (!slot || !printer) continue;
            try {
                await printer.print(ticketBytes(t, slot.paper));
                printedHere.add(t.id);
                unreported.push(t.id);
                printedToday.value++;
                note(
                    `${t.kind === 'cancel' ? 'BATAL ' : t.kind === 'reprint' ? 'Cetak ulang ' : ''}${t.label}: ${t.place} (${t.lines.length} menu).`,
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
        server.value = 'down';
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

onMounted(() => {
    timer = setInterval(poll, POLL_MS);
    void poll();
    document.addEventListener('visibilitychange', onVisible);
});
const onVisible = () => {
    if (document.visibilityState === 'visible') {
        if (wakeLock) void keepAwake();
        void poll();
    }
};
onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', onVisible);
    void wakeLock?.release();
    const seen = new Set<BlePrinter>();
    slots.forEach((s) => {
        const p = toRaw(s.printer);
        if (p && !seen.has(p)) {
            seen.add(p);
            p.disconnect();
        }
    });
});

const stateLabel = { none: 'Belum dipilih', busy: 'Sebentar…', on: 'Tersambung', off: 'Terputus' } as const;
const statePill = { none: 'bad', busy: 'wait', on: 'ok', off: 'bad' } as const;
const since = computed(() =>
    lastContact.value ? new Date(lastContact.value).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : '-',
);
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Printer dapur/bar" :back="back ?? undefined">
        <Head title="Printer dapur/bar" />

        <p v-if="!supported" class="note-fail">
            Browser ini tidak bisa memakai Bluetooth. Buka halaman ini di <b>Chrome di HP/tablet Android</b>. iPhone dan iPad tidak bisa.
        </p>
        <p v-if="server === 'signed-out'" class="note-fail">Sesi berakhir. Muat ulang halaman, masuk lagi, lalu sambungkan printer.</p>
        <p v-else-if="server === 'down'" class="note-fail">
            Tidak tersambung ke server sejak {{ since }}. Tiket tetap tersimpan dan tercetak setelah sinyal kembali.
        </p>
        <p v-if="!ticketsOn" class="note-kept">
            Outlet ini masih memakai layar dapur/bar. Tiket baru dicetak setelah back office memilih "Pakai printer tiket" di Meja &amp; QR.
        </p>

        <section class="card pick">
            <p class="flabel">Tiket yang dicetak {{ device }}</p>
            <div class="chips">
                <button
                    v-for="s in stations"
                    :key="s.key"
                    type="button"
                    class="chip"
                    :aria-pressed="picked.includes(s.key)"
                    @click="togglePick(s.key)"
                >
                    {{ s.label }}
                </button>
            </div>
            <p v-for="s in stations.filter((x) => x.other && picked.includes(x.key))" :key="s.key" class="hint">
                {{ s.label }} sekarang dicetak {{ s.other }}; menyimpan memindahkannya ke perangkat ini.
            </p>
            <button v-if="pickChanged" type="button" class="btn" @click="savePick">Simpan pilihan</button>
            <p v-else-if="!mine.length" class="hint">Pilih stasiun yang tiketnya dicetak dari perangkat ini, lalu simpan.</p>
        </section>

        <section v-for="slot in slots" :key="slot.key" class="card slot">
            <div class="head">
                <b>Printer {{ slot.label }}</b>
                <span class="pill" :class="statePill[slot.state]">{{ stateLabel[slot.state] }}</span>
            </div>
            <p v-if="slot.printer" class="name">{{ slot.printer.name }}</p>
            <div class="chips">
                <span class="hint">Kertas</span>
                <button v-for="mm in PAPERS" :key="mm" type="button" class="chip" :aria-pressed="slot.paper === mm" @click="setPaper(slot, mm)">
                    {{ mm }} mm
                </button>
            </div>
            <p v-if="slot.error" class="err">{{ slot.error }}</p>
            <div class="chips">
                <button type="button" class="chip" :disabled="!supported || slot.state === 'busy'" @click="choose(slot)">
                    {{ slot.printer ? 'Ganti printer' : 'Pilih printer' }}
                </button>
                <button v-if="slot.printer && slot.state === 'off'" type="button" class="chip" @click="reconnect(slot)">Sambung lagi</button>
                <button v-if="slot.printer && slot.state === 'on'" type="button" class="chip" @click="testPrint(slot)">Tes cetak</button>
                <button v-if="slot.printer" type="button" class="chip" @click="forget(slot)">Lepas</button>
            </div>
        </section>

        <p v-if="slots.length" class="hint">
            Biarkan halaman ini terbuka dan layar menyala. Setelah HP dinyalakan ulang atau halaman dimuat ulang, pilih printer lagi. Sudah dicetak di
            perangkat ini: {{ printedToday }} tiket.
        </p>

        <section class="card">
            <p class="flabel">Catatan</p>
            <ul v-if="log.length" class="log">
                <li v-for="(l, i) in log" :key="i" :class="{ bad: l.bad }">
                    <small>{{ l.at }}</small> {{ l.text }}
                </li>
            </ul>
            <p v-else class="hint">Belum ada tiket.</p>
        </section>
    </StaffLayout>
</template>

<style scoped>
.pick,
.slot {
    display: grid;
    gap: 10px;
}
.head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-size: 17px;
}
.name {
    font-weight: 600;
}
.chip:disabled {
    opacity: 0.4;
}
.log {
    display: grid;
    gap: 6px;
    margin-top: 8px;
    font-size: 14px;
}
.log small {
    color: var(--muted);
    margin-right: 4px;
}
.log .bad {
    color: var(--bad);
}
</style>
