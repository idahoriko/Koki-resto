<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { bluetooth } from '@/lib/blePrinter';
import { PAPERS } from '@/lib/kitchenTicket';
import { choose, forget, reconnect, restore, setPaper, start, station, syncSlots, testPrint } from '@/lib/printerStation';
import { Head, router } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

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
}>();

const supported = !!bluetooth();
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

const who = computed(() => ({ outlet: props.outlet, device: props.device, staff: props.staff }));
const stateLabel = { none: 'Belum dipilih', busy: 'Sebentar…', on: 'Tersambung', off: 'Terputus' } as const;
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
            Agar tidak mudah putus: colokkan charger ke tablet dan printer, matikan mati otomatis (auto off) di printer bila ada, jarak printer ke
            tablet paling jauh 5 meter tanpa tembok, dan di Setelan Android → Aplikasi → Chrome → Baterai pilih "Tidak dibatasi".
        </p>

        <section class="card">
            <p class="flabel">Catatan</p>
            <ul v-if="station.log.length" class="log">
                <li v-for="(l, i) in station.log" :key="i" :class="{ bad: l.bad }">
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
