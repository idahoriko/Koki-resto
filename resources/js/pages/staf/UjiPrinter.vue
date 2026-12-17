<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { BlePrinter, bluetooth, Ticket } from '@/lib/blePrinter';
import { buzzerTest, type Buzzer } from '@/lib/kitchenTicket';
import { Head } from '@inertiajs/vue3';
import { markRaw, onBeforeUnmount, reactive, ref, shallowRef, toRaw } from 'vue';

const props = defineProps<{ outlet: string; staff: string }>();

// A trial before kitchen and bar tickets: can this phone reach both receipt printers, at the same time?
type Slot = { key: string; label: string; printer: BlePrinter | null; state: 'none' | 'busy' | 'on' | 'off'; error: string | null };

const supported = !!bluetooth();
const slots = reactive<Slot[]>([
    { key: 'dapur', label: 'Printer 1 · Dapur', printer: null, state: 'none', error: null },
    { key: 'bar', label: 'Printer 2 · Bar', printer: null, state: 'none', error: null },
]);
const log = ref<{ at: string; text: string; bad: boolean }[]>([]);
const both = shallowRef(false);

const now = () => new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
const note = (text: string, bad = false) => log.value.unshift({ at: now(), text, bad });

const message = (e: unknown): string => {
    const err = e as { name?: string; message?: string };
    if (err?.name === 'NotFoundError') return 'Tidak ada printer yang dipilih.';
    if (err?.name === 'SecurityError') return 'Chrome menolak akses Bluetooth. Pastikan Bluetooth dan lokasi HP menyala.';
    if (err?.name === 'NetworkError') return 'Printer tidak menjawab. Nyalakan printer, dekatkan, lalu coba lagi.';

    return err?.message || 'Gagal.';
};

const watchDrop = (slot: Slot, printer: BlePrinter) => {
    printer.device.addEventListener('gattserverdisconnected', () => {
        // Vue wraps what it stores; compare the plain printer, or every drop goes unnoticed.
        if (toRaw(slot.printer) !== printer) return;
        slot.state = 'off';
        note(`${slot.label}: sambungan terputus (${printer.name}).`, true);
    });
};

async function choose(slot: Slot) {
    slot.state = 'busy';
    slot.error = null;
    try {
        // Kept raw: Bluetooth objects must not sit behind Vue's proxies.
        const printer = markRaw(await BlePrinter.choose());
        const other = slots.find((s) => s !== slot && s.printer?.device.id === printer.device.id);
        if (other) note(`${printer.name} juga dipakai sebagai ${other.label}.`, true);
        const previous = slot.printer;
        slot.printer = printer;
        if (previous && previous.device.id !== printer.device.id) previous.disconnect();
        watchDrop(slot, printer);
        slot.state = 'on';
        note(`${slot.label}: tersambung ke ${printer.name} (jalur ${printer.path}).`);
    } catch (e) {
        slot.state = slot.printer?.connected ? 'on' : slot.printer ? 'off' : 'none';
        slot.error = message(e);
        note(`${slot.label}: ${slot.error}`, true);
    }
}

async function reconnect(slot: Slot) {
    if (!slot.printer) return;
    slot.state = 'busy';
    slot.error = null;
    try {
        await slot.printer.connect();
        slot.state = 'on';
        note(`${slot.label}: tersambung lagi tanpa memilih ulang.`);
    } catch (e) {
        slot.state = 'off';
        slot.error = message(e);
        note(`${slot.label}: ${slot.error}`, true);
    }
}

function ticket(slot: Slot): Uint8Array {
    const t = new Ticket().center(true).bold(true).line('UJI PRINTER').bold(false).line(props.outlet).line(now());
    t.center(false)
        .rule()
        .big(true)
        .line(slot.key === 'bar' ? 'BAR' : 'DAPUR')
        .line('Meja 5')
        .big(false)
        .rule();
    if (slot.key === 'bar') t.bold(true).line('3x Teh Manis').bold(false).line('   - Es, Less sugar').line('1x Jus Alpukat');
    else t.bold(true).line('2x Sirloin Wagyu').bold(false).line('   - Medium Well, Saus BBQ').line('   ! saus dipisah').line('1x Nasi Putih');

    return t
        .rule()
        .line(`Dicetak oleh ${props.staff}`)
        .line(slot.printer?.name ?? '')
        .feed(4)
        .bytes();
}

async function printOn(slot: Slot) {
    if (!slot.printer) return;
    slot.state = 'busy';
    slot.error = null;
    const started = performance.now();
    try {
        await slot.printer.print(ticket(slot));
        slot.state = 'on';
        note(`${slot.label}: tiket contoh terkirim (${Math.round(performance.now() - started)} ms).`);
    } catch (e) {
        slot.state = slot.printer.connected ? 'on' : 'off';
        slot.error = message(e);
        note(`${slot.label}: gagal mencetak. ${slot.error}`, true);
    }
}

// Does this printer have a buzzer (ESC B), or a bell on its drawer port? Only the command is sent: nothing prints.
async function tryBuzzer(slot: Slot, buzzer: Buzzer) {
    if (!slot.printer) return;
    try {
        await slot.printer.print(buzzerTest(buzzer));
        note(
            buzzer === 'beep'
                ? `${slot.label}: perintah buzzer terkirim. Tidak berbunyi? Printer ini tanpa buzzer.`
                : `${slot.label}: denyut colokan laci terkirim. Hanya berbunyi bila ada bel yang dicolok ke lubang laci printer.`,
        );
    } catch (e) {
        slot.state = slot.printer.connected ? 'on' : 'off';
        slot.error = message(e);
        note(`${slot.label}: gagal. ${slot.error}`, true);
    }
}

async function printBoth() {
    both.value = true;
    note('Mencetak ke kedua printer bersamaan…');
    await Promise.all(slots.filter((s) => s.printer).map(printOn));
    both.value = false;
}

function drop(slot: Slot) {
    const printer = slot.printer;
    slot.printer = null;
    printer?.disconnect();
    slot.state = 'none';
    slot.error = null;
    note(`${slot.label}: diputuskan.`);
}

onBeforeUnmount(() => slots.forEach((s) => s.printer?.disconnect()));

const stateLabel = { none: 'Belum dipilih', busy: 'Sebentar…', on: 'Tersambung', off: 'Terputus' } as const;
const statePill = { none: 'wait', busy: 'wait', on: 'ok', off: 'bad' } as const;
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Uji printer" :back="route('staf.home')">
        <Head title="Uji printer" />

        <p v-if="!supported" class="note-fail">
            Browser ini tidak bisa memakai Bluetooth. Buka halaman ini di <b>Chrome di HP/tablet Android</b>. iPhone dan iPad tidak bisa.
        </p>

        <section class="card intro">
            <p>
                Uji apakah HP ini bisa mencetak ke dua printer struk Bluetooth sekaligus, sebelum tiket dapur dan bar dibuat. Nyalakan printer,
                nyalakan Bluetooth dan lokasi HP, lalu tekan <b>Pilih printer</b>.
            </p>
            <p class="hint">
                Printer yang tidak muncul di daftar kemungkinan hanya memakai Bluetooth klasik, yang tidak bisa dipakai dari Chrome. Bila printer
                sedang tersambung ke aplikasi lain, putuskan dulu dari aplikasi itu.
            </p>
        </section>

        <section v-for="slot in slots" :key="slot.key" class="card slot">
            <div class="head">
                <b>{{ slot.label }}</b>
                <span class="pill" :class="statePill[slot.state]">{{ stateLabel[slot.state] }}</span>
            </div>
            <p v-if="slot.printer" class="name">
                {{ slot.printer.name }}<small v-if="slot.printer.path"> · jalur {{ slot.printer.path }}</small>
            </p>
            <p v-if="slot.error" class="err">{{ slot.error }}</p>
            <div class="chips">
                <button type="button" class="chip" :disabled="!supported || slot.state === 'busy'" @click="choose(slot)">
                    {{ slot.printer ? 'Ganti printer' : 'Pilih printer' }}
                </button>
                <button v-if="slot.printer && slot.state === 'off'" type="button" class="chip" @click="reconnect(slot)">Sambung lagi</button>
                <button v-if="slot.printer" type="button" class="chip" :disabled="slot.state === 'busy'" @click="printOn(slot)">Cetak contoh</button>
                <button v-if="slot.printer" type="button" class="chip" :disabled="slot.state === 'busy'" @click="tryBuzzer(slot, 'beep')">
                    Coba buzzer
                </button>
                <button v-if="slot.printer" type="button" class="chip" :disabled="slot.state === 'busy'" @click="tryBuzzer(slot, 'drawer')">
                    Coba bel laci
                </button>
                <button v-if="slot.printer" type="button" class="chip" :disabled="slot.state === 'busy'" @click="drop(slot)">Putuskan</button>
            </div>
        </section>

        <button type="button" class="btn" :disabled="both || slots.filter((s) => s.printer).length < 2" @click="printBoth">
            Cetak ke kedua printer bersamaan
        </button>

        <section class="card">
            <p class="flabel">Catatan uji</p>
            <ul v-if="log.length" class="log">
                <li v-for="(l, i) in log" :key="i" :class="{ bad: l.bad }">
                    <small>{{ l.at }}</small> {{ l.text }}
                </li>
            </ul>
            <p v-else class="hint">Belum ada percobaan.</p>
        </section>
    </StaffLayout>
</template>

<style scoped>
.intro {
    display: grid;
    gap: 8px;
}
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
.name small {
    color: var(--muted);
    font-weight: 400;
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
