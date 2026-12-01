<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { Head, router, usePoll } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

type Line = { id: number; name: string; qty: number; options: string[]; note: string | null; unit: number };
type Waiting = { id: number; table: string; placed_at: string; time: string; total: number; lines: Line[] };
type Recent = {
    id: number;
    table: string;
    status: 'confirmed' | 'rejected';
    decided_by: string | null;
    time: string;
    reason: string | null;
    total: number;
    summary: string;
    out: number;
    dishes: number;
};

const props = defineProps<{
    outlet: string;
    staff: string;
    ordering: boolean;
    reasons: string[];
    waiting: Waiting[];
    recent: Recent[];
    menu: { id: number; name: string; items: { id: number; name: string; sold_out: boolean }[] }[];
}>();

const tab = ref<'baru' | 'selesai' | 'habis'>('baru');
const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
const soldOutCount = computed(() => props.menu.reduce((n, c) => n + c.items.filter((i) => i.sold_out).length, 0));

// New orders arrive without a reload; a sound and the tab title tell staff across the counter.
const { stop } = usePoll(4000, { only: ['waiting', 'recent'] });
const offInvalid = router.on('invalid', (e) => e.preventDefault());
const offException = router.on('exception', (e) => e.preventDefault());

const soundOn = ref(false);
let audio: AudioContext | null = null;
let wakeLock: { release: () => Promise<void> } | null = null;
const beep = () => {
    if (!audio) return;
    const t = audio.currentTime;
    [0, 0.28, 0.56].forEach((d) => {
        const osc = audio!.createOscillator();
        const gain = audio!.createGain();
        osc.type = 'sine';
        osc.frequency.value = d === 0.28 ? 1175 : 880;
        gain.gain.setValueAtTime(0.0001, t + d);
        gain.gain.exponentialRampToValueAtTime(0.5, t + d + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, t + d + 0.22);
        osc.connect(gain).connect(audio!.destination);
        osc.start(t + d);
        osc.stop(t + d + 0.25);
    });
};
// Browsers only play sound after a tap; the same tap keeps the screen awake.
const enableSound = async () => {
    audio = audio ?? new AudioContext();
    await audio.resume();
    soundOn.value = true;
    beep();
    try {
        wakeLock =
            (await (navigator as unknown as { wakeLock?: { request: (t: string) => Promise<{ release: () => Promise<void> }> } }).wakeLock?.request(
                'screen',
            )) ?? null;
    } catch {
        /* the screen may dim; orders still arrive */
    }
};

let known = new Set(props.waiting.map((o) => o.id));
watch(
    () => props.waiting,
    (list) => {
        const fresh = list.filter((o) => !known.has(o.id));
        known = new Set(list.map((o) => o.id));
        if (fresh.length) {
            beep();
            navigator.vibrate?.([200, 100, 200]);
        }
    },
);
watch(
    () => props.waiting.length,
    (n) => (document.title = n ? `(${n}) Pesanan baru - Service station` : 'Service station'),
    { immediate: true },
);

// Minutes each order has waited, refreshed every half minute.
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 30000)));
onBeforeUnmount(() => {
    stop();
    offInvalid();
    offException();
    clearInterval(clock);
    wakeLock?.release().catch(() => {});
    audio?.close().catch(() => {});
});
const waited = (o: Waiting) => Math.max(0, Math.floor((now.value - new Date(o.placed_at).getTime()) / 60000));

// Portions changed after checking with the guest, per order and line; kept while the list refreshes.
const edits = reactive<Record<number, Record<number, number>>>({});
const qtyOf = (o: Waiting, l: Line) => edits[o.id]?.[l.id] ?? l.qty;
const setQty = (o: Waiting, l: Line, qty: number) => {
    edits[o.id] = { ...(edits[o.id] ?? {}), [l.id]: Math.max(0, Math.min(l.qty, qty)) };
};
const changed = (o: Waiting) => o.lines.some((l) => qtyOf(o, l) !== l.qty);
const totalOf = (o: Waiting) => o.lines.reduce((sum, l) => sum + l.unit * qtyOf(o, l), 0);
const empty = (o: Waiting) => o.lines.every((l) => qtyOf(o, l) === 0);

const busy = ref<number | null>(null);
const errors = reactive<Record<number, string>>({});
const done = (id: number) => {
    delete edits[id];
    delete errors[id];
    if (rejecting.value === id) rejecting.value = null;
};

const confirm = (o: Waiting) => {
    busy.value = o.id;
    const lines = o.lines.filter((l) => qtyOf(o, l) !== l.qty).map((l) => ({ id: l.id, qty: qtyOf(o, l) }));
    router.post(
        route('staf.orders.confirm', o.id),
        { lines },
        {
            preserveScroll: true,
            onSuccess: () => done(o.id),
            onError: (e) => (errors[o.id] = Object.values(e)[0] ?? 'Belum tersimpan. Coba lagi.'),
            onFinish: () => (busy.value = null),
        },
    );
};

// Refusing: a reason the guest will read.
const rejecting = ref<number | null>(null);
const reason = ref('');
const other = ref('');
const startReject = (o: Waiting) => {
    rejecting.value = o.id;
    reason.value = '';
    other.value = '';
};
const reject = (o: Waiting) => {
    const text = reason.value === 'Lainnya' ? other.value.trim() : reason.value;
    if (!text) {
        errors[o.id] = 'Pilih atau tulis alasan menolak.';
        return;
    }
    busy.value = o.id;
    router.post(
        route('staf.orders.reject', o.id),
        { reason: text },
        {
            preserveScroll: true,
            onSuccess: () => done(o.id),
            onError: (e) => (errors[o.id] = Object.values(e)[0] ?? 'Belum tersimpan. Coba lagi.'),
            onFinish: () => (busy.value = null),
        },
    );
};

const toggleSoldOut = (item: { id: number; sold_out: boolean }) =>
    router.post(route('staf.menu.soldout', item.id), { sold_out: !item.sold_out }, { preserveScroll: true });
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Service station" wide>
        <Head title="Service station" />

        <div class="bar">
            <div class="chips" role="tablist">
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'baru'" @click="tab = 'baru'">
                    Pesanan baru <b v-if="waiting.length" class="count">{{ waiting.length }}</b>
                </button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'selesai'" @click="tab = 'selesai'">Sudah diputuskan</button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'habis'" @click="tab = 'habis'">
                    Menu habis <b v-if="soldOutCount" class="count dim">{{ soldOutCount }}</b>
                </button>
            </div>
            <button v-if="!soundOn" type="button" class="sound" @click="enableSound">Nyalakan suara</button>
            <span v-else class="sound on">Suara aktif</span>
        </div>

        <p v-if="!ordering" class="note-fail">Pesan dari QR sedang ditutup di back office (Meja & QR). Pesanan baru tidak masuk ke layar ini.</p>

        <!-- Waiting for the service station -->
        <template v-if="tab === 'baru'">
            <p v-if="!waiting.length" class="card hint">Belum ada pesanan baru. Layar ini memeriksa pesanan masuk tiap beberapa detik.</p>
            <div class="grid">
                <article
                    v-for="o in waiting"
                    :key="o.id"
                    class="card order"
                    :class="{ late: waited(o) >= 10, slow: waited(o) >= 5 && waited(o) < 10 }"
                >
                    <header class="order-head">
                        <strong class="table">{{ o.table }}</strong>
                        <span class="age">{{ o.time }} · {{ waited(o) ? `${waited(o)} menit` : 'baru saja' }}</span>
                    </header>
                    <ul class="lines">
                        <li v-for="l in o.lines" :key="l.id" :class="{ removed: qtyOf(o, l) === 0 }">
                            <div class="line-main">
                                <b>{{ l.name }}</b>
                                <small v-if="l.options.length">{{ l.options.join(' · ') }}</small>
                                <small v-if="l.note" class="line-note">“{{ l.note }}”</small>
                            </div>
                            <div class="stepper" role="group" :aria-label="`Jumlah ${l.name} untuk ${o.table}`">
                                <button type="button" aria-label="Kurangi" :disabled="qtyOf(o, l) === 0" @click="setQty(o, l, qtyOf(o, l) - 1)">
                                    −
                                </button>
                                <span :class="{ edited: qtyOf(o, l) !== l.qty }">{{ qtyOf(o, l) }}</span>
                                <button type="button" aria-label="Kembalikan" :disabled="qtyOf(o, l) >= l.qty" @click="setQty(o, l, qtyOf(o, l) + 1)">
                                    +
                                </button>
                            </div>
                        </li>
                    </ul>
                    <div class="order-total">
                        <span>Total{{ changed(o) ? ' (diubah)' : '' }}</span>
                        <b>{{ rupiah(totalOf(o)) }}</b>
                    </div>

                    <div v-if="rejecting === o.id" class="reject">
                        <p class="flabel">Alasan menolak (dibaca tamu)</p>
                        <div class="chips">
                            <button
                                v-for="r in [...reasons, 'Lainnya']"
                                :key="r"
                                type="button"
                                class="chip"
                                :aria-pressed="reason === r"
                                @click="reason = r"
                            >
                                {{ r }}
                            </button>
                        </div>
                        <input v-if="reason === 'Lainnya'" v-model="other" class="input" maxlength="200" placeholder="Tulis alasannya" />
                    </div>
                    <p v-if="errors[o.id]" class="err" role="alert">{{ errors[o.id] }}</p>

                    <div class="actions">
                        <template v-if="rejecting === o.id">
                            <button type="button" class="ghost" @click="rejecting = null">Batal</button>
                            <button type="button" class="btn bad" :disabled="busy === o.id" @click="reject(o)">Tolak pesanan</button>
                        </template>
                        <template v-else>
                            <button type="button" class="ghost danger" :disabled="busy === o.id" @click="startReject(o)">Tolak</button>
                            <button type="button" class="btn" :disabled="busy === o.id || empty(o)" @click="confirm(o)">
                                {{ changed(o) ? 'Konfirmasi perubahan' : 'Konfirmasi' }}
                            </button>
                        </template>
                    </div>
                </article>
            </div>
        </template>

        <!-- Decided in the last hours -->
        <template v-else-if="tab === 'selesai'">
            <p v-if="!recent.length" class="card hint">Belum ada pesanan yang diputuskan dalam 3 jam terakhir.</p>
            <ul v-else class="card recent">
                <li v-for="o in recent" :key="o.id">
                    <div class="line-main">
                        <b>{{ o.table }} · {{ o.time }}</b>
                        <small>{{ o.summary }}</small>
                        <small v-if="o.status === 'rejected' && o.reason" class="line-note">Alasan: {{ o.reason }}</small>
                    </div>
                    <div class="recent-side">
                        <span class="pill" :class="o.status === 'confirmed' ? 'ok' : 'bad'">{{
                            o.status === 'confirmed' ? 'Dikonfirmasi' : 'Ditolak'
                        }}</span>
                        <small>{{ o.decided_by }}</small>
                        <small v-if="o.status === 'confirmed'">{{ o.out === o.dishes ? 'semua keluar' : `${o.out}/${o.dishes} keluar` }}</small>
                    </div>
                </li>
            </ul>
        </template>

        <!-- Sold out today -->
        <template v-else>
            <p class="hint">Menu yang ditandai habis tidak bisa dipesan dari QR sampai tutup hari ini, lalu tersedia lagi sendiri.</p>
            <section v-for="c in menu" :key="c.id" class="card">
                <p class="flabel">{{ c.name }}</p>
                <ul class="soldout">
                    <li v-for="i in c.items" :key="i.id">
                        <span :class="{ out: i.sold_out }">{{ i.name }}</span>
                        <button type="button" class="chip" :aria-pressed="i.sold_out" @click="toggleSoldOut(i)">
                            {{ i.sold_out ? 'Habis' : 'Tersedia' }}
                        </button>
                    </li>
                </ul>
            </section>
            <p v-if="!menu.length" class="card hint">Belum ada menu untuk outlet ini.</p>
        </template>
    </StaffLayout>
</template>

<style scoped>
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
.count.dim {
    background: var(--muted);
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
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 14px;
    align-items: start;
}
.order {
    display: grid;
    gap: 10px;
    border-width: 2px;
}
.order.slow {
    border-color: var(--bara);
}
.order.late {
    border-color: var(--bad);
}
.order-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
}
.table {
    font-size: 22px;
}
.age {
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}
.late .age {
    color: var(--bad);
}
.lines li,
.recent li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 0;
    border-top: 1px solid var(--line);
}
.lines li.removed .line-main {
    opacity: 0.45;
    text-decoration: line-through;
}
.line-main {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
}
.line-main small {
    color: var(--muted);
    font-size: 13px;
}
.line-note {
    font-style: italic;
    color: var(--fg) !important;
}
.stepper {
    display: flex;
    align-items: center;
    border: 1px solid var(--line);
    border-radius: 10px;
}
.stepper button {
    width: 38px;
    height: 38px;
    font-size: 20px;
    color: var(--api);
}
.stepper button:disabled {
    opacity: 0.3;
}
.stepper span {
    min-width: 26px;
    text-align: center;
    font-size: 17px;
    font-weight: 800;
}
.stepper span.edited {
    color: var(--api);
}
.order-total {
    display: flex;
    justify-content: space-between;
    padding-top: 8px;
    border-top: 1px solid var(--line);
    font-size: 15px;
}
.reject {
    display: grid;
    gap: 8px;
}
.actions {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 8px;
}
.ghost {
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 12px 18px;
    font-weight: 700;
    background: var(--surface);
}
.ghost.danger {
    color: var(--bad);
}
.btn.bad {
    background: var(--bad);
}
.recent {
    padding-top: 4px;
    padding-bottom: 4px;
}
.recent li:first-child {
    border-top: 0;
}
.recent-side {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 4px;
}
.recent-side small {
    color: var(--muted);
}
.soldout li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 0;
    border-top: 1px solid var(--line);
}
.soldout li:first-child {
    border-top: 0;
}
.soldout .out {
    color: var(--muted);
    text-decoration: line-through;
}
.soldout .chip[aria-pressed='true'] {
    background: var(--bad);
    border-color: var(--bad);
    color: #fff;
}
</style>
