<script setup lang="ts">
import ConnectionBanner from '@/components/staf/ConnectionBanner.vue';
import OccupiedTables, { type Occupied } from '@/components/staf/OccupiedTables.vue';
import { useAlertSound } from '@/composables/useAlertSound';
import { useLiveScreen } from '@/composables/useLiveScreen';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Line = {
    id: number;
    name: string;
    options: string[];
    note: string | null;
    unit: number;
    qty: number;
    enter: number;
    remove: number;
    served: string | null;
    time: string;
    reason: string | null;
    counter: string;
};
type Table = { key: string; table: string; since: string; channel: string | null; guest: string | null; lines: Line[] };
type Entered = {
    id: number;
    table: string;
    time: string;
    channel: string | null;
    guest: string | null;
    by: string | null;
    lines: string[];
    total: number;
};
type Counter = { key: string; label: string };

const props = defineProps<{
    outlet: string;
    staff: string;
    manual: boolean;
    counters: Counter[];
    tables: Table[];
    entered: Record<string, { orders: Entered[]; today: { orders: number; total: number } }>;
    occupied: Occupied[];
    freeTables: { id: number; label: string }[];
    managers: { id: number; name: string }[];
}>();

const TITLE = 'Rekap kasir';
// Obonk Solo: Obonk's dishes (kitchen, bar) and Senyawa's (barista, pastry) go to two cashiers. Each device keeps
// the cashier picked on it, so the PC next to each cashier stays on its own dishes.
const COUNTER_KEY = 'koki_kasir';
const saved = typeof localStorage === 'undefined' ? null : localStorage.getItem(COUNTER_KEY);
const counter = ref(props.counters.find((c) => c.key === saved)?.key ?? props.counters[0]?.key ?? '');
const counterLabel = computed(() => props.counters.find((c) => c.key === counter.value)?.label ?? 'kasir');
const pick = (key: string) => {
    counter.value = key;
    localStorage.setItem(COUNTER_KEY, key);
};
const tab = ref<'belum' | 'sudah' | 'meja'>('belum');
const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');

// A loud repeated ring when a table gets something new to copy, once sound is on (browsers need a tap first).
const { soundOn, vibrateOn, canVibrate, enable: enableSound, ring: chime, alarm, toggleVibrate } = useAlertSound(1046);

const { stale, since } = useLiveScreen(5000, ['tables', 'entered', 'occupied', 'freeTables'], { onStale: alarm });

// A line marked done leaves the screen at once; the list then follows the server.
const leaving = ref(new Set<number>());
const linesOf = (t: Table, key: string) => t.lines.filter((l) => l.counter === key && !leaving.value.has(l.id));
const shown = (t: Table) => linesOf(t, counter.value);
const visible = computed(() => props.tables.filter((t) => shown(t).length));
const waitingAt = (key: string) => props.tables.filter((t) => linesOf(t, key).length).length;
const day = computed(() => props.entered[counter.value] ?? { orders: [], today: { orders: 0, total: 0 } });

// Something new for this cashier to enter or remove (a new dish, or a dish cancelled after it was entered) chimes.
const work = (list: Table[]) =>
    new Set(list.flatMap((t) => t.lines.filter((l) => l.counter === counter.value).map((l) => `${l.id}:${l.enter}:${l.remove}`)));
let known = work(props.tables);
watch(
    () => props.tables,
    (list) => {
        const now = work(list);
        const fresh = [...now].some((k) => !known.has(k));
        known = now;
        if (fresh) chime();
    },
);
watch(counter, () => (known = work(props.tables)));
// The tab title says how many tables wait for this cashier, and ⚠ while the screen is out of date.
const title = computed(() => {
    const name = props.counters.length > 1 ? `${TITLE} · ${counterLabel.value}` : TITLE;
    const n = visible.value.length;
    return (stale.value ? '⚠ ' : '') + (n ? `(${n}) ${name}` : name);
});

const mark = (lines: Line[]) => {
    const ids = lines.map((l) => l.id);
    ids.forEach((id) => leaving.value.add(id));
    router.post(
        route('staf.cashier.record'),
        { lines: lines.map((l) => ({ id: l.id, qty: l.qty })) },
        { preserveScroll: true, onFinish: () => ids.forEach((id) => leaving.value.delete(id)) },
    );
};
const totalOf = (t: Table) => shown(t).reduce((n, l) => n + l.unit * l.enter, 0);
const allLabel = (t: Table) => {
    const lines = shown(t);
    const enter = lines.some((l) => l.enter);
    const remove = lines.some((l) => l.remove);
    return enter && remove ? 'Semua sudah sesuai di kasir' : remove ? 'Semua sudah dihapus' : 'Semua sudah dimasukkan';
};
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" :title="TITLE" wide>
        <Head :title="title" />
        <ConnectionBanner v-if="stale" :since="since" what="Pesanan" />

        <div v-if="counters.length > 1" class="counters" role="tablist" aria-label="Kasir">
            <button
                v-for="c in counters"
                :key="c.key"
                type="button"
                role="tab"
                class="counter"
                :aria-pressed="counter === c.key"
                @click="pick(c.key)"
            >
                {{ c.label }} <b v-if="waitingAt(c.key)" class="count">{{ waitingAt(c.key) }}</b>
            </button>
        </div>

        <div class="bar">
            <div class="chips" role="tablist">
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'belum'" @click="tab = 'belum'">
                    Belum dimasukkan <b v-if="visible.length" class="count">{{ visible.length }}</b>
                </button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'sudah'" @click="tab = 'sudah'">Sudah dimasukkan</button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'meja'" @click="tab = 'meja'">
                    Meja terisi <b v-if="occupied.length" class="count">{{ occupied.length }}</b>
                </button>
            </div>
            <button v-if="!soundOn" type="button" class="sound" @click="enableSound">Nyalakan suara</button>
            <span v-else class="sound on">Suara aktif</span>
            <button v-if="canVibrate" type="button" class="sound" :class="{ on: vibrateOn }" @click="toggleVibrate">
                {{ vibrateOn ? 'Getar nyala' : 'Getar mati' }}
            </button>
        </div>

        <p v-if="!manual" class="card hint">
            Tagihan meja outlet ini sekarang dikirim otomatis ke kasir Odoo. Rekap ini hanya berisi pesanan yang dikonfirmasi saat kasir masih
            menyalin pesanan.
        </p>

        <template v-if="tab === 'belum'">
            <p v-if="!visible.length" class="card hint">
                Semua pesanan meja untuk {{ counters.length > 1 ? counterLabel : 'kasir' }} sudah dimasukkan. Menu muncul di sini setelah diantar
                pelayan ke meja.
            </p>
            <div class="grid">
                <article v-for="t in visible" :key="t.key" class="card ticket">
                    <header class="ticket-head">
                        <strong class="table">{{ t.table }}</strong>
                        <span v-if="t.guest" class="guest">{{ t.guest }}</span>
                    </header>
                    <p v-if="t.channel" class="ojol ojol-row">Ojol {{ t.channel }} · pakai daftar harga {{ t.channel }}</p>
                    <ul class="dishes">
                        <li v-for="l in shown(t)" :key="l.id" :class="{ removal: l.remove }">
                            <div class="what">
                                <b v-if="l.remove">Hapus {{ l.remove }}× {{ l.name }}</b>
                                <b v-else>{{ l.enter }}× {{ l.name }}</b>
                                <small v-if="l.options.length">{{ l.options.join(' · ') }}</small>
                                <em v-if="l.note" class="note">{{ l.note }}</em>
                                <small v-if="l.remove" class="reason">{{ l.reason }}</small>
                                <small v-else class="meta">
                                    {{ rupiah(l.unit) }}<template v-if="l.enter > 1"> × {{ l.enter }} = {{ rupiah(l.unit * l.enter) }}</template> ·
                                    pesan {{ l.time }}<template v-if="l.served"> · diantar {{ l.served }}</template>
                                </small>
                            </div>
                            <button type="button" class="ghost" @click="mark([l])">{{ l.remove ? 'Sudah dihapus' : 'Sudah' }}</button>
                        </li>
                    </ul>
                    <p v-if="totalOf(t)" class="sum">
                        <span>Dimasukkan sekarang</span><b>{{ rupiah(totalOf(t)) }}</b>
                    </p>
                    <button type="button" class="btn" @click="mark(shown(t))">{{ allLabel(t) }}</button>
                </article>
            </div>
            <p v-if="visible.length" class="hint">
                Masukkan menu ke meja yang sama di kasir, lalu tekan "Sudah". Harga menurut menu aplikasi; kasir tetap memakai harga di kasir.
            </p>
        </template>

        <template v-else-if="tab === 'meja'">
            <OccupiedTables :tables="occupied" :free-tables="freeTables" :managers="managers" />
        </template>
        <template v-else>
            <div class="card day">
                <span>Hari ini {{ day.today.orders }} pesanan QR dimasukkan ke {{ counters.length > 1 ? counterLabel : 'kasir' }}</span>
                <b>{{ rupiah(day.today.total) }}</b>
            </div>
            <p class="hint">Cocokkan dengan penjualan di kasir saat tutup shift. Menu yang dibatalkan sesudahnya sudah dikurangi.</p>
            <p v-if="!day.orders.length" class="card hint">Belum ada pesanan yang dimasukkan hari ini.</p>
            <ul v-else class="card done">
                <li v-for="e in day.orders" :key="e.id">
                    <div class="what">
                        <b
                            >{{ e.table }} · {{ e.time }}<template v-if="e.guest"> · {{ e.guest }}</template
                            ><span v-if="e.channel" class="ojol">Ojol {{ e.channel }}</span></b
                        >
                        <small>{{ e.lines.join(', ') }}</small>
                        <small v-if="e.by">dimasukkan {{ e.by }}</small>
                    </div>
                    <b class="amount">{{ rupiah(e.total) }}</b>
                </li>
            </ul>
        </template>
    </StaffLayout>
</template>

<style scoped>
.counters {
    display: grid;
    grid-auto-columns: 1fr;
    grid-auto-flow: column;
    gap: 8px;
    margin-bottom: 12px;
}
.counter {
    padding: 12px 14px;
    border: 2px solid var(--line);
    border-radius: 14px;
    background: var(--surface);
    font-size: 17px;
    font-weight: 800;
}
.counter[aria-pressed='true'] {
    border-color: var(--api);
    background: var(--api);
    color: #fff;
}
.counter[aria-pressed='true'] .count {
    background: #fff;
    color: var(--api);
}
.bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.count {
    display: inline-grid;
    place-items: center;
    min-width: 22px;
    height: 22px;
    margin-left: 6px;
    padding: 0 6px;
    border-radius: 999px;
    background: var(--api);
    color: #fff;
    font-size: 12px;
}
.sound {
    padding: 9px 14px;
    border-radius: 999px;
    background: var(--bara);
    color: var(--arang);
    font-size: 14px;
    font-weight: 700;
}
.sound.on {
    background: var(--ok-soft);
    color: var(--ok);
}
.grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
    gap: 14px;
    align-items: start;
}
.ticket {
    display: grid;
    gap: 8px;
}
.ticket-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
}
.table {
    font-size: 26px;
    line-height: 1;
}
.ojol {
    display: inline-block;
    margin-left: 0.5rem;
    padding: 0.1rem 0.5rem;
    border-radius: 999px;
    background: #f2b33d;
    color: #1f1c1a;
    font-size: 0.8rem;
    font-weight: 700;
}
.ojol-row {
    justify-self: start;
    margin: -2px 0 0;
}
.guest {
    overflow: hidden;
    color: var(--muted);
    font-size: 14px;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.dishes li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 10px 2px;
}
.dishes li + li {
    border-top: 1px dashed var(--line);
}
.dishes li.removal {
    margin: 0 -8px;
    padding: 10px 8px;
    border-radius: 10px;
    background: var(--bad-soft);
}
.removal b,
.reason {
    color: var(--bad);
}
.what {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
    gap: 2px;
}
.what b {
    font-size: 18px;
    line-height: 1.2;
}
.what small {
    color: var(--muted);
    font-size: 14px;
}
.what small.reason {
    color: var(--bad);
    font-weight: 700;
}
.note {
    align-self: flex-start;
    margin-top: 2px;
    padding: 2px 8px;
    border-radius: 6px;
    background: var(--wait-soft);
    color: var(--wait);
    font-size: 14px;
    font-style: normal;
    font-weight: 700;
}
.ghost {
    flex: none;
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 10px 14px;
    font-weight: 700;
    background: var(--surface);
}
.sum {
    display: flex;
    justify-content: space-between;
    padding-top: 6px;
    border-top: 1px solid var(--line);
}
.day {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px;
    font-size: 16px;
}
.done li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 0;
    border-top: 1px solid var(--line);
}
.done li:first-child {
    border-top: 0;
}
.amount {
    flex: none;
}
</style>
