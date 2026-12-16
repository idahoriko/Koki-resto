<script setup lang="ts">
import ConnectionBanner from '@/components/staf/ConnectionBanner.vue';
import { useAlertSound } from '@/composables/useAlertSound';
import { useLiveScreen } from '@/composables/useLiveScreen';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

type Line = {
    id: number;
    name: string;
    qty: number;
    options: string[];
    note: string | null;
    station: string | null;
    out_at: string;
    making: boolean;
};
type Ticket = { key: string; table: string; guest: string | null; out_at: string; time: string; making: boolean; lines: Line[] };
type Done = { id: number; table: string; time: string; locked: string | null; lines: { id: number; name: string; qty: number }[] };

const props = defineProps<{
    outlet: string;
    staff: string;
    title: string;
    undoMinutes: number;
    manualBilling: boolean;
    back: string | null;
    tickets: Ticket[];
    done: Done[];
}>();

const tab = ref<'antar' | 'sudah'>('antar');

const { soundOn, vibrateOn, canVibrate, enable, ring: beep, alarm, toggleVibrate } = useAlertSound(1100);
let wakeLock: { release: () => Promise<void> } | null = null;
// Browsers only play sound after a tap; the same tap keeps the screen awake.
const enableSound = async () => {
    await enable();
    try {
        const nav = navigator as unknown as { wakeLock?: { request: (t: string) => Promise<{ release: () => Promise<void> }> } };
        wakeLock = (await nav.wakeLock?.request('screen')) ?? null;
    } catch {
        /* the screen may dim; dishes still arrive */
    }
};

// Dishes the kitchen and bar mark out arrive without a reload, with a sound. A screen that stopped refreshing says so
// with a red banner and, once sound is on, an alarm every half minute.
const { stale, since } = useLiveScreen(4000, ['tickets', 'done'], { onStale: alarm });

const lineIds = (list: Ticket[]) => new Set(list.flatMap((t) => t.lines.map((l) => l.id)));
let known = lineIds(props.tickets);
watch(
    () => props.tickets,
    (list) => {
        const now = lineIds(list);
        const fresh = [...now].some((id) => !known.has(id));
        known = now;
        if (fresh) beep();
    },
);
const dishCount = computed(() => props.tickets.reduce((n, t) => n + t.lines.reduce((m, l) => m + l.qty, 0), 0));
watch([dishCount, stale], ([n, off]) => (document.title = (off ? '⚠ ' : '') + (n ? `(${n}) ${props.title}` : props.title)), { immediate: true });

// Minutes since the first dish of the table came out.
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 15000)));
onBeforeUnmount(() => {
    clearInterval(clock);
    wakeLock?.release().catch(() => {});
});
const minutes = (iso: string) => Math.max(0, Math.floor((now.value - new Date(iso).getTime()) / 60000));
// Out of the kitchen: yellow after 3 minutes, red after 6. Still being made (printed tickets): like the kitchen, 10 and 20.
const late = (t: Ticket) => {
    const m = minutes(t.out_at);
    const [slow, bad] = t.making ? [10, 20] : [3, 6];

    return { slow: m >= slow && m < bad, late: m >= bad };
};

// A tapped dish leaves the screen at once; the list then follows the server.
const leaving = ref(new Set<number>());
const send = (url: string, ids: number[]) => {
    ids.forEach((id) => leaving.value.add(id));
    router.post(url, { line_ids: ids }, { preserveScroll: true, onFinish: () => ids.forEach((id) => leaving.value.delete(id)) });
};
const serve = (ids: number[]) => send(route('staf.ready.serve'), ids);
const putBack = (ids: number[]) => send(route('staf.ready.back'), ids);
const shown = (t: Ticket) => t.lines.filter((l) => !leaving.value.has(l.id));
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" :title="title" :back="back ?? undefined" wide>
        <Head :title="title" />
        <ConnectionBanner v-if="stale" :since="since" what="Menu" />

        <div class="bar">
            <div class="chips" role="tablist">
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'antar'" @click="tab = 'antar'">
                    Perlu diantar <b v-if="dishCount" class="count">{{ dishCount }}</b>
                </button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'sudah'" @click="tab = 'sudah'">Sudah diantar</button>
            </div>
            <button v-if="!soundOn" type="button" class="sound" @click="enableSound">Nyalakan suara</button>
            <span v-else class="sound on">Suara aktif</span>
            <button v-if="canVibrate" type="button" class="sound" :class="{ on: vibrateOn }" @click="toggleVibrate">
                {{ vibrateOn ? 'Getar nyala' : 'Getar mati' }}
            </button>
        </div>

        <template v-if="tab === 'antar'">
            <p v-if="!tickets.length" class="card hint">
                Belum ada menu yang perlu diantar. Menu muncul di sini setelah keluar dari dapur atau bar, atau setelah tiketnya dicetak.
            </p>
            <div class="grid">
                <article v-for="t in tickets" v-show="shown(t).length" :key="t.key" class="card ticket" :class="late(t)">
                    <header class="ticket-head">
                        <strong class="table">{{ t.table }}</strong>
                        <span class="timer">{{ minutes(t.out_at) }}′</span>
                    </header>
                    <p class="meta">
                        {{ t.making ? 'dipesan' : 'keluar' }} {{ t.time }}<template v-if="t.guest"> · {{ t.guest }}</template>
                    </p>
                    <ul class="dishes">
                        <li v-for="l in shown(t)" :key="l.id">
                            <button type="button" class="dish" :aria-label="`${l.qty} ${l.name} diantar`" @click="serve([l.id])">
                                <span class="qty">{{ l.qty }}×</span>
                                <span class="what">
                                    <b>{{ l.name }}</b>
                                    <small v-if="l.options.length">{{ l.options.join(' · ') }}</small>
                                    <em v-if="l.note" class="note">{{ l.note }}</em>
                                    <small v-if="l.making" class="from making">sedang dibuat di {{ (l.station ?? 'dapur').toLowerCase() }}</small>
                                    <small v-else-if="l.station" class="from">dari {{ l.station.toLowerCase() }}</small>
                                </span>
                                <span class="tick" aria-hidden="true">✓</span>
                            </button>
                        </li>
                    </ul>
                    <button type="button" class="btn" @click="serve(shown(t).map((l) => l.id))">
                        {{ shown(t).length > 1 ? 'Semua diantar' : 'Diantar' }}
                    </button>
                </article>
            </div>
            <p v-if="tickets.length" class="hint">
                Antar ke meja, lalu ketuk menu yang sudah diantar, atau "Semua diantar" untuk seluruh meja. Setelah itu menu masuk
                {{ manualBilling ? 'Rekap kasir' : 'tagihan kasir' }}.
            </p>
        </template>

        <template v-else>
            <p class="hint">
                Menu yang diantar {{ undoMinutes }} menit terakhir. Salah ketuk? Kembalikan sebelum
                {{ manualBilling ? 'kasir memasukkannya' : 'masuk tagihan kasir (sekitar 2 menit)' }}; setelah itu hapus di kasir.
            </p>
            <p v-if="!done.length" class="card hint">Belum ada menu yang diantar.</p>
            <ul v-else class="card done">
                <li v-for="d in done" :key="d.id">
                    <div class="what">
                        <b>{{ d.table }} · {{ d.time }}</b>
                        <small>{{ d.lines.map((l) => `${l.qty}× ${l.name}`).join(', ') }}</small>
                    </div>
                    <span v-if="d.locked" class="pill ok">{{ d.locked }}</span>
                    <button v-else type="button" class="ghost" @click="putBack(d.lines.map((l) => l.id))">Kembalikan</button>
                </li>
            </ul>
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
.from.making {
    color: var(--wait);
    font-weight: 700;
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
.what .from {
    font-size: 13px;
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
.ghost {
    flex: none;
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 10px 14px;
    font-weight: 700;
    background: var(--surface);
}
</style>
