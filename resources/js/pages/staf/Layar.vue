<script setup lang="ts">
import ConnectionBanner from '@/components/staf/ConnectionBanner.vue';
import { useLiveScreen } from '@/composables/useLiveScreen';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

type Line = { id: number; name: string; qty: number; options: string[]; note: string | null };
type Ticket = { id: number; table: string; confirmed_at: string; time: string; confirmed_by: string | null; lines: Line[] };
type Done = { id: number; table: string; time: string; billed: boolean; lines: { id: number; name: string; qty: number }[] };

const props = defineProps<{
    outlet: string;
    staff: string;
    station: 'dapur' | 'bar' | 'barista' | 'pastry';
    title: string;
    undoMinutes: number;
    manualBilling: boolean;
    cancelReasons: string[];
    canCancel: boolean;
    tickets: Ticket[];
    done: Done[];
}>();

const title = computed(() => props.title);
// Each station beeps at its own pitch, so screens side by side can be told apart.
const PITCH: Record<string, number> = { dapur: 660, bar: 1320, barista: 990, pastry: 520 };
const tab = ref<'antrian' | 'keluar'>('antrian');

const soundOn = ref(false);
let audio: AudioContext | null = null;
let wakeLock: { release: () => Promise<void> } | null = null;
const beep = () => {
    if (!audio) return;
    const t = audio.currentTime;
    [0, 0.3].forEach((d) => {
        const osc = audio!.createOscillator();
        const gain = audio!.createGain();
        osc.type = 'triangle';
        osc.frequency.value = PITCH[props.station] ?? 660;
        gain.gain.setValueAtTime(0.0001, t + d);
        gain.gain.exponentialRampToValueAtTime(0.6, t + d + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, t + d + 0.25);
        osc.connect(gain).connect(audio!.destination);
        osc.start(t + d);
        osc.stop(t + d + 0.28);
    });
};
// Browsers only play sound after a tap; the same tap keeps the screen awake.
const enableSound = async () => {
    audio = audio ?? new AudioContext();
    await audio.resume();
    soundOn.value = true;
    beep();
    try {
        const nav = navigator as unknown as { wakeLock?: { request: (t: string) => Promise<{ release: () => Promise<void> }> } };
        wakeLock = (await nav.wakeLock?.request('screen')) ?? null;
    } catch {
        /* the screen may dim; dishes still arrive */
    }
};
// A low falling tone, unlike the new-order sound: the screen stopped refreshing.
const alarm = () => {
    if (!audio) return;
    const t = audio.currentTime;
    [0, 0.45].forEach((d) => {
        const osc = audio!.createOscillator();
        const gain = audio!.createGain();
        osc.type = 'sawtooth';
        osc.frequency.setValueAtTime(520, t + d);
        osc.frequency.exponentialRampToValueAtTime(260, t + d + 0.4);
        gain.gain.setValueAtTime(0.0001, t + d);
        gain.gain.exponentialRampToValueAtTime(0.35, t + d + 0.03);
        gain.gain.exponentialRampToValueAtTime(0.0001, t + d + 0.42);
        osc.connect(gain).connect(audio!.destination);
        osc.start(t + d);
        osc.stop(t + d + 0.45);
    });
};

// Dishes confirmed by the service station arrive without a reload, with a sound. A screen that stopped refreshing
// says so with a red banner and, once sound is on, an alarm every half minute.
const { stale, since } = useLiveScreen(4000, ['tickets', 'done'], { onStale: alarm });

let known = new Set(props.tickets.map((t) => t.id));
watch(
    () => props.tickets,
    (list) => {
        const fresh = list.filter((t) => !known.has(t.id));
        known = new Set(list.map((t) => t.id));
        if (fresh.length) beep();
    },
);
watch([() => props.tickets.length, stale], ([n, off]) => (document.title = (off ? '⚠ ' : '') + (n ? `(${n}) ${title.value}` : title.value)), {
    immediate: true,
});

// Minutes since the service station confirmed each order.
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 15000)));
onBeforeUnmount(() => {
    clearInterval(clock);
    wakeLock?.release().catch(() => {});
    audio?.close().catch(() => {});
});
const waited = (t: Ticket) => Math.max(0, Math.floor((now.value - new Date(t.confirmed_at).getTime()) / 60000));

// A tapped dish leaves the screen at once; the list then follows the server.
const leaving = ref(new Set<number>());
const send = (url: string, ids: number[]) => {
    ids.forEach((id) => leaving.value.add(id));
    router.post(url, { line_ids: ids }, { preserveScroll: true, onFinish: () => ids.forEach((id) => leaving.value.delete(id)) });
};
const out = (ids: number[]) => send(route('staf.display.out', props.station), ids);
const putBack = (ids: number[]) => send(route('staf.display.back', props.station), ids);
const shown = (t: Ticket) => t.lines.filter((l) => !leaving.value.has(l.id));
// Cancelling portions the kitchen or bar will not make: how many, why, and whether the dish is now sold out.
const cancelling = ref<{ ticket: Ticket; line: Line } | null>(null);
const cancelQty = ref(1);
const cancelReason = ref('');
const cancelOther = ref('');
const cancelSoldOut = ref(false);
const cancelError = ref<string | null>(null);
const startCancel = (ticket: Ticket, line: Line) => {
    cancelling.value = { ticket, line };
    cancelQty.value = line.qty;
    cancelReason.value = '';
    cancelOther.value = '';
    cancelSoldOut.value = false;
    cancelError.value = null;
};
const sendCancel = () => {
    if (!cancelling.value) return;
    const reason = cancelReason.value === 'Lainnya' ? cancelOther.value.trim() : cancelReason.value;
    if (!reason) {
        cancelError.value = 'Pilih atau tulis alasan membatalkan.';
        return;
    }
    router.post(
        route('staf.display.cancel', props.station),
        { line_id: cancelling.value.line.id, qty: cancelQty.value, reason, sold_out: cancelSoldOut.value },
        { preserveScroll: true, onSuccess: () => (cancelling.value = null), onError: (e) => (cancelError.value = Object.values(e)[0] ?? null) },
    );
};

const dishCount = computed(() => props.tickets.reduce((n, t) => n + t.lines.reduce((m, l) => m + l.qty, 0), 0));
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" :title="title" wide>
        <Head :title="title" />
        <ConnectionBanner v-if="stale" :since="since" what="Pesanan" />

        <div class="bar">
            <div class="chips" role="tablist">
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'antrian'" @click="tab = 'antrian'">
                    Antrian <b v-if="tickets.length" class="count">{{ dishCount }}</b>
                </button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'keluar'" @click="tab = 'keluar'">Sudah keluar</button>
            </div>
            <button v-if="!soundOn" type="button" class="sound" @click="enableSound">Nyalakan suara</button>
            <span v-else class="sound on">Suara aktif</span>
        </div>

        <template v-if="tab === 'antrian'">
            <p v-if="!tickets.length" class="card hint">Belum ada pesanan. Pesanan muncul di sini setelah dikonfirmasi pelayan.</p>
            <div class="grid">
                <article
                    v-for="t in tickets"
                    v-show="shown(t).length"
                    :key="t.id"
                    class="card ticket"
                    :class="{ slow: waited(t) >= 10 && waited(t) < 20, late: waited(t) >= 20 }"
                >
                    <header class="ticket-head">
                        <strong class="table">{{ t.table }}</strong>
                        <span class="timer">{{ waited(t) }}′</span>
                    </header>
                    <p class="meta">
                        {{ t.time }}<template v-if="t.confirmed_by"> · dikonfirmasi {{ t.confirmed_by }}</template>
                    </p>
                    <ul class="dishes">
                        <li v-for="l in shown(t)" :key="l.id">
                            <button type="button" class="dish" :aria-label="`${l.qty} ${l.name} keluar`" @click="out([l.id])">
                                <span class="qty">{{ l.qty }}×</span>
                                <span class="what">
                                    <b>{{ l.name }}</b>
                                    <small v-if="l.options.length">{{ l.options.join(' · ') }}</small>
                                    <em v-if="l.note" class="note">{{ l.note }}</em>
                                </span>
                                <span class="tick" aria-hidden="true">✓</span>
                            </button>
                            <button v-if="canCancel" type="button" class="cancel-link" @click="startCancel(t, l)">Batalkan</button>
                        </li>
                    </ul>
                    <button type="button" class="btn" @click="out(shown(t).map((l) => l.id))">
                        {{ shown(t).length > 1 ? 'Semua keluar' : 'Keluar' }}
                    </button>
                </article>
            </div>
            <p v-if="tickets.length" class="hint">Ketuk satu menu bila keluar duluan, atau "Semua keluar" untuk seluruh meja.</p>
        </template>

        <template v-else>
            <p v-if="manualBilling" class="hint">Menu yang keluar {{ undoMinutes }} menit terakhir. Salah ketuk? Kembalikan ke antrian.</p>
            <p v-else class="hint">
                Menu yang keluar {{ undoMinutes }} menit terakhir. Salah ketuk? Kembalikan sebelum masuk tagihan kasir (sekitar 2 menit); setelah itu
                hapus di kasir.
            </p>
            <p v-if="!done.length" class="card hint">Belum ada menu yang keluar.</p>
            <ul v-else class="card done">
                <li v-for="d in done" :key="d.id">
                    <div class="what">
                        <b>{{ d.table }} · {{ d.time }}</b>
                        <small>{{ d.lines.map((l) => `${l.qty}× ${l.name}`).join(', ') }}</small>
                    </div>
                    <span v-if="d.billed" class="pill ok">Masuk tagihan</span>
                    <button v-else type="button" class="ghost" @click="putBack(d.lines.map((l) => l.id))">Kembalikan</button>
                </li>
            </ul>
        </template>

        <div v-if="cancelling" class="sheet-back" @click.self="cancelling = null">
            <div class="card sheet" role="dialog" aria-modal="true" :aria-label="`Batalkan ${cancelling.line.name}`">
                <p class="sheet-title">Batalkan {{ cancelling.line.name }}</p>
                <p class="hint">{{ cancelling.ticket.table }} · tamu dan pelayan akan melihat alasannya.</p>
                <div class="row">
                    <span class="flabel">Porsi dibatalkan</span>
                    <div class="stepper" role="group" aria-label="Porsi dibatalkan">
                        <button type="button" aria-label="Kurangi" :disabled="cancelQty <= 1" @click="cancelQty--">−</button>
                        <span>{{ cancelQty }}</span>
                        <button type="button" aria-label="Tambah" :disabled="cancelQty >= cancelling.line.qty" @click="cancelQty++">+</button>
                    </div>
                </div>
                <p class="flabel">Alasan</p>
                <div class="chips">
                    <button
                        v-for="r in [...cancelReasons, 'Lainnya']"
                        :key="r"
                        type="button"
                        class="chip"
                        :aria-pressed="cancelReason === r"
                        @click="cancelReason = r"
                    >
                        {{ r }}
                    </button>
                </div>
                <input v-if="cancelReason === 'Lainnya'" v-model="cancelOther" class="input" maxlength="200" placeholder="Tulis alasannya" />
                <label class="check"><input v-model="cancelSoldOut" type="checkbox" /> Tandai menu ini habis sampai tutup hari ini</label>
                <p v-if="cancelError" class="err" role="alert">{{ cancelError }}</p>
                <div class="sheet-actions">
                    <button type="button" class="ghost" @click="cancelling = null">Kembali</button>
                    <button type="button" class="btn bad" @click="sendCancel">Batalkan {{ cancelQty }} porsi</button>
                </div>
            </div>
        </div>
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
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 14px;
    align-items: start;
}
.ticket {
    display: grid;
    gap: 8px;
    border-width: 3px;
    border-color: var(--ok);
}
.ticket.slow {
    border-color: var(--bara);
}
.ticket.late {
    border-color: var(--bad);
}
.ticket-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
}
.table {
    font-size: 26px;
    line-height: 1;
}
.timer {
    font-size: 26px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    color: var(--ok);
}
.slow .timer {
    color: var(--wait);
}
.late .timer {
    color: var(--bad);
}
.meta {
    color: var(--muted);
    font-size: 13px;
}
.dishes li + li {
    border-top: 1px dashed var(--line);
}
.dish {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    width: 100%;
    padding: 10px 2px;
    text-align: left;
}
.dish:active {
    background: var(--ok-soft);
}
.qty {
    flex: none;
    min-width: 40px;
    font-size: 24px;
    font-weight: 800;
    line-height: 1.1;
    color: var(--api);
}
.what {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
    gap: 2px;
}
.what b {
    font-size: 19px;
    line-height: 1.2;
}
.what small {
    color: var(--muted);
    font-size: 15px;
}
.note {
    align-self: flex-start;
    margin-top: 2px;
    padding: 2px 8px;
    border-radius: 6px;
    background: var(--wait-soft);
    color: var(--wait);
    font-size: 15px;
    font-style: normal;
    font-weight: 700;
}
.tick {
    flex: none;
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border: 2px solid var(--line);
    border-radius: 999px;
    color: var(--muted);
    font-weight: 800;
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
.done small {
    color: var(--muted);
    font-size: 14px;
}
.cancel-link {
    margin: -4px 0 8px 50px;
    font-size: 13px;
    font-weight: 700;
    color: var(--bad);
}
.sheet-back {
    position: fixed;
    inset: 0;
    z-index: 30;
    display: grid;
    place-items: center;
    padding: 16px;
    background: rgb(0 0 0 / 0.45);
}
.sheet {
    display: grid;
    gap: 10px;
    width: 100%;
    max-width: 460px;
}
.sheet-title {
    font-size: 19px;
    font-weight: 800;
}
.row {
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.stepper {
    display: flex;
    align-items: center;
    border: 1px solid var(--line);
    border-radius: 10px;
}
.stepper button {
    width: 40px;
    height: 40px;
    font-size: 20px;
    color: var(--api);
}
.stepper button:disabled {
    opacity: 0.3;
}
.stepper span {
    min-width: 28px;
    text-align: center;
    font-weight: 800;
}
.check {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 14px;
}
.sheet-actions {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 8px;
}
.btn.bad {
    background: var(--bad);
}
.ghost {
    flex: none;
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 10px 14px;
    font-weight: 700;
    background: var(--surface);
}
</style>
