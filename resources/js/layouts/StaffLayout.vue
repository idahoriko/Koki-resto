<script setup lang="ts">
import DoubtfulTickets from '@/components/staf/DoubtfulTickets.vue';
import { useOutbox } from '@/composables/useOutbox';
import { resume, soundOn, station } from '@/lib/printerStation';
import { offlineLock } from '@/lib/staffLock';
import { type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

const props = defineProps<{
    outlet?: string;
    staffName?: string;
    title?: string;
    back?: string;
    /** The service station uses the width of a landscape tablet. */
    wide?: boolean;
}>();

const page = usePage<SharedData & { outletBrand?: { theme: string; name: string | null }; printing?: { key: string; label: string }[] }>();
// Outlet screens show the outlet's brand; brands without their own logo show their name, never the company's.
const brand = computed(() => page.props.outletBrand ?? null);
const obonk = computed(() => brand.value?.theme === 'obonk');
const notice = ref<string | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;

watch(
    () => page.props.flash?.notice,
    (value) => {
        if (!value) return;
        notice.value = value;
        clearTimeout(timer);
        timer = setTimeout(() => (notice.value = null), 5000);
    },
    { immediate: true },
);

// Inputs kept on this device are sent from every staff page, the sign-in screen included.
const { waiting, failed, sending } = useOutbox({ send: true });

// A printing device whose page was reloaded (a deploy reloads every open page) prints again by itself.
onMounted(() => {
    if (!route().current('staf.printer.index')) resume(page.props.printing ?? []);
});

// Printers connected on the printer page keep printing on every other staff page; a band says how they are.
const printers = computed(() => {
    if (route().current('staf.printer.index')) return null;
    const used = station.slots.filter((s) => s.printer);
    if (!used.length) {
        return station.slots.length
            ? { bad: true, text: `Printer ${station.slots.map((s) => s.label).join(', ')} belum tersambung · ketuk untuk memilih printer` }
            : null;
    }
    const off = used.filter((s) => s.state !== 'on');
    const waiting = station.waiting.reduce((n, w) => n + w.ids.length, 0);

    return off.length
        ? {
              bad: true,
              text: `Printer ${off.map((s) => s.label).join(', ')} terputus · ${waiting ? `${waiting} tiket menunggu · ` : ''}menyambung lagi`,
          }
        : { bad: false, text: `Printer ${used.map((s) => s.label).join(', ')} tersambung · tiket tetap dicetak` };
});
// Chrome plays the ticket sound only after a tap since the page was opened (a reload after a deploy, too): any tap
// turns it on; until then every staff page of a printing device says so.
const soundLocked = computed(() => station.slots.length > 0 && station.sound === 'locked' && !route().current('staf.printer.index'));

const unlockHint = ref<string | null>(null);
async function unlock() {
    unlockHint.value = null;
    try {
        const res = await fetch('/staf/sinyal', { credentials: 'same-origin' });
        if (!res.ok) throw new Error();
    } catch {
        unlockHint.value = 'Belum ada sinyal. Coba lagi sebentar lagi.';
        return;
    }
    offlineLock.value = null;
    router.post(route('staf.logout'));
}
</script>

<template>
    <Head v-if="obonk">
        <link rel="icon" type="image/png" href="/brand/obonk/emblem-emas.png" />
        <meta name="theme-color" content="#9c2826" />
    </Head>
    <div class="staff-app" :class="{ 'brand-obonk': obonk }">
        <header class="top">
            <Link v-if="props.back" :href="props.back" class="back" aria-label="Kembali">←</Link>
            <img v-if="obonk" src="/brand/obonk/logo-putih.png" alt="Obonk Steak & Ribs" class="logo" />
            <div class="where">
                <strong>{{ props.title ?? props.outlet ?? brand?.name ?? 'Perangkat outlet' }}</strong>
                <small v-if="props.title && props.outlet">{{ props.outlet }}</small>
            </div>
            <Link v-if="props.staffName" :href="route('staf.logout')" method="post" as="button" class="who"> {{ props.staffName }} · Keluar </Link>
        </header>

        <Link v-if="waiting || failed" :href="route('staf.home')" class="queue-band" :class="{ bad: failed && !waiting }" role="status">
            <template v-if="waiting">{{ waiting }} input belum terkirim · {{ sending ? 'mengirim…' : 'menunggu sinyal' }}</template>
            <template v-else>{{ failed }} input gagal terkirim · lihat di Beranda</template>
        </Link>

        <Link v-if="printers" :href="route('staf.printer.index')" class="queue-band" :class="{ bad: printers.bad, ok: !printers.bad }" role="status">
            {{ printers.text }}
        </Link>
        <button v-if="soundLocked" type="button" class="queue-band bad sound-band" @click="soundOn">
            Bunyi tiket di tablet ini mati · ketuk di sini untuk menyalakan
        </button>
        <DoubtfulTickets />

        <main class="body" :class="{ wide: props.wide }">
            <slot />
        </main>

        <div v-if="$slots.foot" class="foot">
            <slot name="foot" />
        </div>

        <div v-if="notice" class="toast" role="status" @click="notice = null">{{ notice }}</div>

        <div v-if="offlineLock" class="lock" role="alertdialog" aria-labelledby="lock-title">
            <div class="lock-card">
                <p id="lock-title" class="lock-title">Tersimpan di tablet</p>
                <p>{{ offlineLock }}</p>
                <p class="hint">Tablet terkunci supaya orang berikutnya masuk dengan PIN sendiri. Input dikirim otomatis saat ada sinyal.</p>
                <button type="button" class="btn" @click="unlock">Masuk</button>
                <p v-if="unlockHint" class="err">{{ unlockHint }}</p>
            </div>
        </div>
    </div>
</template>

<style>
.staff-app {
    --api: #e04e1b;
    --api-soft: #fbe5dc;
    --bara: #f2b33d;
    --arang: #1f1c1a;
    --arang-fg: #f3ede8;
    --bg: #f1eeeb;
    --surface: #ffffff;
    --line: #e0d9d3;
    --fg: #211c19;
    --muted: #6c625b;
    --ok: #2c8a57;
    --ok-soft: #dff2e7;
    --wait: #8f5406;
    --wait-soft: #fbeed8;
    --bad: #b3261e;
    --bad-soft: #fbe2df;
    min-height: 100dvh;
    display: flex;
    flex-direction: column;
    background: var(--bg);
    color: var(--fg);
    font-size: 15px;
    line-height: 1.5;
}
@media (prefers-color-scheme: dark) {
    .staff-app {
        --api-soft: #3a1d14;
        --arang: #0e0c0b;
        --bg: #151210;
        --surface: #1f1b18;
        --line: #3a332e;
        --fg: #efe8e2;
        --muted: #a89d94;
        --ok: #5cc58c;
        --ok-soft: #173326;
        --wait: #f0b04c;
        --wait-soft: #3a2a14;
        --bad: #f07068;
        --bad-soft: #3d1c1a;
    }
}
.staff-app .top {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    padding-top: calc(12px + env(safe-area-inset-top, 0px));
    background: var(--arang);
    color: var(--arang-fg);
}
.staff-app .logo {
    flex: none;
    height: 30px;
    width: auto;
}
.staff-app.brand-obonk {
    --api: #b83230;
    --api-soft: #f6dcd8;
}
.staff-app.brand-obonk .top {
    background: #9c2826;
}
.staff-app .back {
    font-size: 22px;
    width: 32px;
    text-align: center;
    color: inherit;
}
.staff-app .where {
    display: grid;
    min-width: 0;
    flex: 1;
}
.staff-app .where strong {
    font-size: 17px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.staff-app .where small {
    opacity: 0.7;
    font-size: 12.5px;
}
.staff-app .who {
    font-size: 13px;
    font-weight: 600;
    background: rgba(255, 255, 255, 0.1);
    border-radius: 999px;
    padding: 6px 12px;
    white-space: nowrap;
}
.staff-app .body {
    flex: 1;
    width: 100%;
    max-width: 640px;
    margin: 0 auto;
    padding: 16px;
    display: grid;
    gap: 16px;
    align-content: start;
}
.staff-app .body.wide {
    max-width: 1180px;
}
.staff-app .foot {
    position: sticky;
    bottom: 0;
    background: var(--bg);
    border-top: 1px solid var(--line);
    padding: 12px 16px calc(12px + env(safe-area-inset-bottom, 0px));
}
.staff-app .foot > * {
    max-width: 608px;
    margin: 0 auto;
}
.staff-app .btn {
    border: 0;
    border-radius: 12px;
    padding: 14px 16px;
    font-weight: 700;
    background: var(--api);
    color: #fff;
    width: 100%;
    font-size: 16px;
}
.staff-app .btn:disabled {
    opacity: 0.4;
}
.staff-app .field {
    display: grid;
    gap: 6px;
}
.staff-app .flabel {
    font-size: 13px;
    font-weight: 700;
    color: var(--muted);
}
.staff-app .input {
    border: 1px solid var(--line);
    background: var(--surface);
    color: var(--fg);
    border-radius: 10px;
    padding: 12px;
    width: 100%;
    font-size: 16px;
}
.staff-app input::placeholder,
.staff-app textarea::placeholder {
    color: var(--muted);
    opacity: 1;
}
.staff-app .err {
    color: var(--bad);
    font-size: 13px;
}
.staff-app .chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.staff-app .chip {
    border: 1px solid var(--line);
    background: var(--surface);
    padding: 9px 14px;
    border-radius: 999px;
    font-size: 14px;
    font-weight: 600;
}
.staff-app .chip[aria-pressed='true'] {
    background: var(--arang);
    color: var(--arang-fg);
    border-color: var(--arang);
}
.staff-app .card {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 16px;
    padding: 14px;
}
.staff-app .hint {
    color: var(--muted);
    font-size: 13.5px;
}
.staff-app .pill {
    font-size: 12px;
    font-weight: 700;
    padding: 3px 9px;
    border-radius: 999px;
    white-space: nowrap;
}
.staff-app .pill.ok {
    background: var(--ok-soft);
    color: var(--ok);
}
.staff-app .pill.sync,
.staff-app .pill.wait {
    background: var(--wait-soft);
    color: var(--wait);
}
.staff-app .pill.bad {
    background: var(--bad-soft);
    color: var(--bad);
}
.staff-app .note-kept,
.staff-app .note-fail {
    border-radius: 12px;
    padding: 12px 14px;
    font-size: 14px;
    font-weight: 600;
}
.staff-app .note-kept {
    background: var(--wait-soft);
    color: var(--wait);
}
.staff-app .note-fail {
    background: var(--bad-soft);
    color: var(--bad);
}
.staff-app .queue-band {
    display: block;
    padding: 8px 16px;
    background: var(--wait-soft);
    color: var(--wait);
    font-size: 13.5px;
    font-weight: 700;
    text-align: center;
}
.staff-app .queue-band.bad {
    background: var(--bad-soft);
    color: var(--bad);
}
.staff-app .sound-band {
    width: 100%;
    border: 0;
}
.staff-app .queue-band.ok {
    background: var(--ok-soft);
    color: var(--ok);
}
.staff-app .lock {
    position: fixed;
    inset: 0;
    z-index: 30;
    display: grid;
    place-items: center;
    padding: 16px;
    background: var(--arang);
}
.staff-app .lock-card {
    width: 100%;
    max-width: 420px;
    display: grid;
    gap: 12px;
    background: var(--surface);
    border-radius: 16px;
    padding: 20px;
    text-align: center;
}
.staff-app .lock-title {
    font-size: 20px;
    font-weight: 800;
}
.staff-app .toast {
    position: fixed;
    left: 50%;
    bottom: calc(88px + env(safe-area-inset-bottom, 0px));
    transform: translateX(-50%);
    background: var(--arang);
    color: var(--arang-fg);
    padding: 12px 18px;
    border-radius: 12px;
    font-size: 14px;
    width: max-content;
    max-width: calc(100% - 32px);
    box-shadow: 0 10px 30px -10px rgba(0, 0, 0, 0.5);
    border-left: 4px solid var(--api);
    z-index: 20;
}
</style>
