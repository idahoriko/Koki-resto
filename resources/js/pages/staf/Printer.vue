<script setup lang="ts">
import ManagerPin from '@/components/staf/ManagerPin.vue';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { bluetooth } from '@/lib/blePrinter';
import { BUZZERS, PAPERS } from '@/lib/kitchenTicket';
import {
    choose,
    forget,
    reconnect,
    restore,
    setBuzzer,
    setPaper,
    soundOff,
    soundOn,
    start,
    station,
    syncSlots,
    testBuzzer,
    testPrint,
} from '@/lib/printerStation';
import { Head, router } from '@inertiajs/vue3';
import { computed, onMounted, reactive, ref, watch } from 'vue';

// The phone or tablet next to the kitchen and bar: it prints their tickets on Bluetooth receipt printers. The server
// keeps every ticket until this device prints it, so a printer off for a while prints what it missed. The printing
// itself lives in lib/printerStation.ts: it goes on while the staff open other staff pages.
const props = defineProps<{
    outlet: string;
    staff: string;
    device: string;
    back: string | null;
    ticketsOn: boolean;
    stations: { key: string; label: string; other: string | null }[];
    mine: string[];
    managers: { id: number; name: string }[];
    recent?: Recent[];
}>();

type Recent = { order_id: number; station: string; label: string; place: string; time: string; dishes: string; waiting: number };

const supported = !!bluetooth();
// getDevices() is how Chrome remembers printers after a reload. Chrome on Android offers it only with the
// "new permissions backend for Web Bluetooth" flag on; without it, printers are chosen again after every reload.
const remembers = supported && typeof bluetooth()?.getDevices === 'function';
const slots = computed(() => station.slots);
syncSlots(props.mine, props.stations);
watch(
    () => props.mine,
    (m) => syncSlots(m, props.stations),
);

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

onMounted(() => {
    start();
    void restore();
});

// A lost or unreadable ticket printed again: the staff pick it from this device's recent tickets, the manager
// approves with their PIN.
const listing = ref(false);
const loading = ref(false);
const openReprint = () => {
    listing.value = true;
    loading.value = true;
    router.reload({ only: ['recent'], onFinish: () => (loading.value = false) });
};
const picking = ref<Recent | null>(null);
const reprintForm = reactive({ manager_id: null as number | null, pin: '' });
const reprintErrors = ref<Record<string, string>>({});
const reprintBusy = ref(false);
const pickTicket = (t: Recent) => {
    picking.value = t;
    Object.assign(reprintForm, { manager_id: props.managers.length === 1 ? props.managers[0].id : null, pin: '' });
    reprintErrors.value = {};
};
const sendReprint = () => {
    if (!picking.value) return;
    reprintBusy.value = true;
    router.post(
        route('staf.printer.reprint'),
        { order_id: picking.value.order_id, station: picking.value.station, ...reprintForm },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                picking.value = null;
                listing.value = false;
            },
            onError: (e) => {
                reprintErrors.value = e;
                reprintForm.pin = '';
            },
            onFinish: () => (reprintBusy.value = false),
        },
    );
};

const who = computed(() => ({ outlet: props.outlet, device: props.device, staff: props.staff }));
const stateLabel = { none: 'Belum dipilih', busy: 'Sebentar…', on: 'Tersambung', off: 'Terputus' } as const;
const buzzerLabel = { off: 'Mati', beep: 'Buzzer printer', drawer: 'Bel di colokan laci' } as const;
const waitingCount = computed(() => station.waiting.reduce((n, w) => n + w.ids.length, 0));
const statePill = { none: 'bad', busy: 'wait', on: 'ok', off: 'bad' } as const;
const since = computed(() =>
    station.lastContact ? new Date(station.lastContact).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : '-',
);
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Printer dapur/bar" :back="back ?? undefined">
        <Head title="Printer dapur/bar" />

        <p v-if="!supported" class="note-fail">
            Browser ini tidak bisa memakai Bluetooth. Buka halaman ini di <b>Chrome di HP/tablet Android</b>. iPhone dan iPad tidak bisa.
        </p>
        <p v-if="station.server === 'signed-out'" class="note-fail">Sesi berakhir. Masuk lagi dengan PIN; printer tetap tersambung.</p>
        <p v-else-if="station.server === 'down'" class="note-fail">
            Tidak tersambung ke server sejak {{ since }}. Tiket tetap tersimpan dan tercetak setelah sinyal kembali.
        </p>
        <p v-if="!ticketsOn" class="note-kept">
            Outlet ini masih memakai layar dapur/bar. Tiket baru dicetak setelah back office memilih "Pakai printer tiket" di Meja &amp; QR.
        </p>

        <p v-if="waitingCount" class="note-fail">
            {{ waitingCount }} tiket {{ station.waiting.map((w) => w.label).join(', ') }} menunggu printer tersambung. Tablet berbunyi tiap setengah
            menit sampai tiketnya tercetak.
        </p>

        <section v-if="slots.length" class="card sound">
            <p class="flabel">Bunyi tablet saat tiket masuk</p>
            <div class="chips">
                <button type="button" class="chip" :aria-pressed="station.sound !== 'off'" @click="soundOn">Nyala</button>
                <button type="button" class="chip" :aria-pressed="station.sound === 'off'" @click="soundOff">Mati</button>
                <button v-if="station.sound !== 'off'" type="button" class="chip" @click="soundOn">Coba bunyi</button>
            </div>
            <p v-if="station.sound === 'locked'" class="note-fail">
                Bunyi belum menyala. Ketuk Coba bunyi (Chrome baru bersuara setelah layar disentuh).
            </p>
            <p v-if="station.sound !== 'off'" class="hint">
                Berbunyi untuk setiap tiket baru, dan tiap setengah menit selama ada tiket yang menunggu printer terputus. Bunyi memakai volume media:
                naikkan dengan tombol volume tablet saat halaman ini terbuka. Tablet hanya berbunyi selama layarnya menyala dan Chrome terbuka di
                halaman staf; layar dijaga tetap menyala, jadi jangan tekan tombol daya.
            </p>
        </section>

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
            <div class="chips">
                <span class="hint">Bunyi printer</span>
                <button v-for="b in BUZZERS" :key="b" type="button" class="chip" :aria-pressed="slot.buzzer === b" @click="setBuzzer(slot, b)">
                    {{ buzzerLabel[b] }}
                </button>
                <button v-if="slot.buzzer !== 'off' && slot.state === 'on'" type="button" class="chip" @click="testBuzzer(slot)">Coba bunyi</button>
            </div>
            <p v-if="slot.error" class="err">{{ slot.error }}</p>
            <div class="chips">
                <button type="button" class="chip" :disabled="!supported || slot.state === 'busy'" @click="choose(slot)">
                    {{ slot.printer ? 'Ganti printer' : 'Pilih printer' }}
                </button>
                <button v-if="slot.printer && slot.state === 'off'" type="button" class="chip" @click="reconnect(slot)">Sambung lagi</button>
                <button v-if="slot.printer && slot.state === 'on'" type="button" class="chip" @click="testPrint(slot, who)">Tes cetak</button>
                <button v-if="slot.printer" type="button" class="chip" @click="forget(slot)">Lepas</button>
            </div>
        </section>

        <p v-if="slots.length" class="hint">
            Printer tetap tersambung dan tetap mencetak saat membuka halaman staf lain, selama Chrome tidak ditutup dan halaman tidak dimuat ulang.
            Printer yang terputus disambung lagi sendiri. Setelah dimuat ulang, bila printer tidak tersambung sendiri, pilih lagi. Sudah dicetak di
            perangkat ini: {{ station.printedToday }} tiket.
        </p>
        <p v-if="slots.length" class="hint">
            Bunyi printer: pilih <b>Buzzer printer</b>, lalu <b>Coba bunyi</b>. Banyak printer kecil 58 mm tidak punya buzzer; bila tidak terdengar
            apa-apa, pilih <b>Mati</b>. <b>Bel di colokan laci</b> hanya untuk bel tambahan yang dicolok ke lubang laci uang (RJ11) di belakang
            printer. Bila sesudahnya tiket tercetak huruf aneh, pilih Mati.
        </p>
        <div v-if="supported && !remembers" class="note-kept remember">
            <p><b>Agar Chrome mengingat printer</b> (tidak perlu memilih lagi setelah halaman dimuat ulang atau ada pembaruan aplikasi):</p>
            <ol>
                <li>Di tablet ini, buka tab Chrome baru dan ketik <code>chrome://flags/#enable-web-bluetooth-new-permissions-backend</code></li>
                <li>Pada "Use the new permissions backend for Web Bluetooth", pilih <b>Enabled</b>.</li>
                <li>Ketuk <b>Relaunch</b>, buka lagi halaman ini, lalu pilih printer sekali lagi.</li>
            </ol>
        </div>
        <p v-else-if="remembers && slots.length" class="hint">
            Chrome di tablet ini mengingat printer: setelah dimuat ulang, printer disambung lagi sendiri.
        </p>
        <p v-if="slots.length" class="hint">
            Agar tidak mudah putus: colokkan charger ke tablet dan printer, matikan mati otomatis (auto off) di printer bila ada, jarak printer ke
            tablet paling jauh 5 meter tanpa tembok, dan di Setelan Android → Aplikasi → Chrome → Baterai pilih "Tidak dibatasi".
        </p>

        <button v-if="mine.length" type="button" class="ghost wide" @click="openReprint">Cetak ulang tiket…</button>

        <section class="card">
            <p class="flabel">Catatan</p>
            <ul v-if="station.log.length" class="log">
                <li v-for="(l, i) in station.log" :key="i" :class="{ bad: l.bad }">
                    <small>{{ l.at }}</small> {{ l.text }}
                </li>
            </ul>
            <p v-else class="hint">Belum ada tiket.</p>
        </section>

        <div v-if="listing" class="sheet-back" @click.self="listing = picking = null">
            <div class="card sheet" role="dialog" aria-modal="true" aria-label="Cetak ulang tiket">
                <template v-if="!picking">
                    <p class="sheet-title">Cetak ulang tiket</p>
                    <p class="hint">Pilih tiket yang hilang atau tidak terbaca. Yang dicetak lagi hanya menu yang belum diantar.</p>
                    <p v-if="loading && !recent" class="hint">Memuat…</p>
                    <p v-else-if="!recent?.length" class="hint">Belum ada tiket dalam 6 jam terakhir.</p>
                    <ul v-else class="tickets">
                        <li v-for="t in recent" :key="`${t.order_id}-${t.station}`">
                            <button type="button" class="ticket" :disabled="!t.waiting" @click="pickTicket(t)">
                                <b>{{ t.place }} · {{ t.label }}</b>
                                <small>{{ t.time }} · {{ t.dishes }}</small>
                                <small v-if="!t.waiting" class="done">Sudah diantar semua</small>
                            </button>
                        </li>
                    </ul>
                    <div class="sheet-actions one">
                        <button type="button" class="ghost" @click="listing = false">Tutup</button>
                    </div>
                </template>
                <template v-else>
                    <p class="sheet-title">Cetak ulang {{ picking.place }} · {{ picking.label }}</p>
                    <p class="hint">{{ picking.dishes }}</p>
                    <ManagerPin
                        v-model:manager-id="reprintForm.manager_id"
                        v-model:pin="reprintForm.pin"
                        :managers="managers"
                        :errors="reprintErrors"
                    />
                    <p v-if="reprintErrors.station || reprintErrors.order_id" class="err">{{ reprintErrors.station || reprintErrors.order_id }}</p>
                    <div class="sheet-actions">
                        <button type="button" class="ghost" @click="picking = null">Kembali</button>
                        <button
                            type="button"
                            class="btn"
                            :disabled="reprintBusy || !managers.length || !reprintForm.manager_id || !reprintForm.pin"
                            @click="sendReprint"
                        >
                            Cetak ulang
                        </button>
                    </div>
                </template>
            </div>
        </div>
    </StaffLayout>
</template>

<style scoped>
.ghost {
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 12px 18px;
    font-weight: 700;
    background: var(--surface);
}
.ghost.wide {
    width: 100%;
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
    max-height: 90vh;
    overflow: auto;
}
.sheet-title {
    font-size: 19px;
    font-weight: 800;
}
.sheet-actions {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 8px;
}
.sheet-actions.one {
    grid-template-columns: 1fr;
}
.tickets {
    display: grid;
    gap: 8px;
}
.ticket {
    display: grid;
    gap: 2px;
    width: 100%;
    padding: 10px 12px;
    border: 1px solid var(--line);
    border-radius: 12px;
    text-align: left;
}
.ticket:disabled {
    opacity: 0.5;
}
.ticket small {
    color: var(--muted);
}
.ticket .done {
    color: var(--ok);
}
.pick,
.slot,
.sound {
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
.remember ol {
    margin: 6px 0 0 18px;
    list-style: decimal;
}
.remember code {
    word-break: break-all;
    font-size: 13px;
}
</style>
