<script setup lang="ts">
import { useOutbox } from '@/composables/useOutbox';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { type OutboxItem } from '@/lib/outbox';
import { type ShiftStatus } from '@/types/shift';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const STATION_ICONS: Record<string, string> = { dapur: 'DP', bar: 'BR', barista: 'KP', pastry: 'PS' };
const STATION_HINTS: Record<string, string> = {
    dapur: 'Pesanan meja untuk dapur',
    bar: 'Minuman pesanan meja',
    barista: 'Minuman Senyawa pesanan meja',
    pastry: 'Makanan Senyawa pesanan meja',
};

defineProps<{
    device: {
        name: string;
        kind: 'phone' | 'tablet' | 'station' | 'kitchen' | 'bar' | 'barista' | 'pastry' | 'cashier' | 'pass' | 'printer';
        outlet: string;
    };
    staff: { name: string; role: string | null };
    receipts: { open: number; next: string | null };
    guestOrders: { open: boolean; waiting: number };
    ready: { open: boolean; dishes: number };
    cashier: { open: boolean; tables: number };
    stations: { key: string; label: string }[];
    printer: boolean;
    canManage: boolean;
    shift: ShiftStatus;
    recent: { id: string; title: string; who: string | null; at: string; status: { key: string; label: string } }[];
}>();

// Inputs still on this device (lib/outbox.ts); StaffLayout sends them.
const outbox = useOutbox();
// Once some have reached the server, show them in today's list.
watch(
    () => outbox.items.value.length,
    (now, before) => {
        if (now < before) router.reload({ only: ['recent'] });
    },
);
// The outlet's manager opens the shift from here; closing goes through the shift page (what is still open first).
const opening = ref(false);
const openShift = () => {
    opening.value = true;
    router.post(route('staf.shift.open'), {}, { preserveScroll: true, onFinish: () => (opening.value = false) });
};

const time = (ms: number) => new Date(ms).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }).replace(':', '.');

function drop(item: OutboxItem) {
    if (confirm(`Hapus "${item.label}" dari HP ini? Input ini belum sampai ke server dan tidak bisa dikembalikan.`)) {
        void outbox.remove(item.client_ref);
    }
}
</script>

<template>
    <StaffLayout :outlet="device.outlet" :staff-name="staff.name">
        <Head title="Beranda" />

        <section class="card shift" :class="{ closed: !shift }">
            <div>
                <b>{{ shift ? `Shift dibuka ${shift.since}` : 'Shift belum dibuka' }}</b>
                <span>{{
                    shift ? `oleh ${shift.by ?? 'kepala outlet'}` : canManage ? 'Buka saat outlet mulai buka' : 'Kepala outlet membuka shift'
                }}</span>
            </div>
            <template v-if="canManage">
                <button v-if="!shift" type="button" class="shift-btn" :disabled="opening" @click="openShift">Buka shift</button>
                <Link v-else :href="route('staf.shift.index')" class="shift-btn">Tutup shift</Link>
            </template>
        </section>

        <div class="actions">
            <Link v-if="guestOrders.open" :href="route('staf.orders.index')" class="bigbtn" :class="{ primary: guestOrders.waiting }">
                <i class="ic">QR</i>
                <div>
                    <b>Pesanan meja</b>
                    <span>{{ guestOrders.waiting ? 'Konfirmasi ke tamu sebelum ke dapur' : 'Pesanan dari QR meja, menu habis' }}</span>
                </div>
                <em v-if="guestOrders.waiting" class="cnt">{{ guestOrders.waiting }}</em>
            </Link>
            <Link v-if="ready.open" :href="route('staf.ready.index')" class="bigbtn" :class="{ primary: ready.dishes }">
                <i class="ic">SS</i>
                <div>
                    <b>Siap saji</b>
                    <span>{{ ready.dishes ? 'Menu sudah keluar, antar ke meja' : 'Menu keluar dari dapur dan bar untuk diantar' }}</span>
                </div>
                <em v-if="ready.dishes" class="cnt">{{ ready.dishes }}</em>
            </Link>
            <Link v-if="printer" :href="route('staf.printer.index')" class="bigbtn">
                <i class="ic">P</i>
                <div><b>Printer dapur/bar</b><span>Cetak tiket pesanan ke printer Bluetooth</span></div>
            </Link>
            <Link v-for="st in guestOrders.open && !printer ? stations : []" :key="st.key" :href="route('staf.display.index', st.key)" class="bigbtn">
                <i class="ic">{{ STATION_ICONS[st.key] ?? st.label.slice(0, 2).toUpperCase() }}</i>
                <div>
                    <b>Layar {{ st.label.toLowerCase() }}</b
                    ><span>{{ STATION_HINTS[st.key] ?? 'Pesanan meja' }}</span>
                </div>
            </Link>
            <Link v-if="cashier.open" :href="route('staf.cashier.index')" class="bigbtn" :class="{ primary: cashier.tables }">
                <i class="ic">KS</i>
                <div>
                    <b>Rekap kasir</b>
                    <span>{{ cashier.tables ? 'Pesanan meja belum dimasukkan ke kasir' : 'Pesanan meja untuk disalin kasir' }}</span>
                </div>
                <em v-if="cashier.tables" class="cnt">{{ cashier.tables }}</em>
            </Link>
            <Link :href="route('staf.receipts.index')" class="bigbtn" :class="{ primary: receipts.open }">
                <i class="ic">IN</i>
                <div>
                    <b>Terima barang</b>
                    <span>{{ receipts.open ? `${receipts.next ?? 'Kiriman'} ditunggu` : 'Cocokkan kiriman dengan pesanan' }}</span>
                </div>
                <em v-if="receipts.open" class="cnt">{{ receipts.open }}</em>
            </Link>
            <Link :href="route('staf.waste.create')" class="bigbtn" :class="{ primary: !receipts.open }">
                <i class="ic">W</i>
                <div><b>Catat waste</b><span>Daging, saus, kentang, sisa prep</span></div>
            </Link>
            <Link :href="route('staf.count.create')" class="bigbtn">
                <i class="ic">#</i>
                <div><b>Hitung stok</b><span>Hitung buta, diperiksa back office</span></div>
            </Link>
            <Link :href="route('staf.request.create')" class="bigbtn">
                <i class="ic">M</i>
                <div><b>Minta barang</b><span>Ajukan ke purchasing</span></div>
            </Link>
            <Link v-if="canManage" :href="route('staf.menu.manage')" class="bigbtn">
                <i class="ic">MN</i>
                <div><b>Kelola menu</b><span>Menu kosong, harga, menu baru</span></div>
            </Link>
            <Link v-if="canManage" :href="route('staf.tables.index')" class="bigbtn">
                <i class="ic">MJ</i>
                <div><b>Kelola meja</b><span>Tambah meja, ubah kursi, kartu QR</span></div>
            </Link>
            <Link v-if="canManage" :href="route('staf.printer.test')" class="bigbtn">
                <i class="ic">P</i>
                <div><b>Uji printer</b><span>Coba printer struk Bluetooth dapur dan bar</span></div>
            </Link>
        </div>

        <section v-if="outbox.items.value.length" class="card">
            <div class="queue-head">
                <p class="flabel">Belum terkirim (tersimpan di perangkat ini)</p>
                <button v-if="outbox.waiting.value" type="button" class="chip" :disabled="outbox.sending.value" @click="outbox.sendNow">
                    {{ outbox.sending.value ? 'Mengirim…' : 'Kirim sekarang' }}
                </button>
            </div>
            <ul class="log">
                <li v-for="i in outbox.items.value" :key="i.client_ref">
                    <div>
                        {{ i.label }}<small>{{ i.staff }} · dicatat {{ time(i.saved_at) }}</small>
                        <small v-if="i.error" class="fail">{{ i.error }}</small>
                    </div>
                    <span v-if="i.state === 'waiting'" class="pill wait">Menunggu sinyal</span>
                    <button v-else type="button" class="pill bad" @click="drop(i)">Gagal · Hapus</button>
                </li>
            </ul>
        </section>

        <section class="card">
            <p class="flabel">Hari ini di outlet</p>
            <ul v-if="recent.length" class="log">
                <li v-for="r in recent" :key="r.id">
                    <div>
                        {{ r.title }}<small>{{ r.who ?? 'Back office' }} · {{ r.at }}</small>
                    </div>
                    <span class="pill" :class="r.status.key">{{ r.status.label }}</span>
                </li>
            </ul>
            <p v-else class="hint">Belum ada input hari ini.</p>
        </section>
    </StaffLayout>
</template>

<style scoped>
.shift {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 10px;
}
.shift b {
    display: block;
    font-size: 16px;
}
.shift span {
    font-size: 13px;
    color: var(--muted);
}
.shift.closed {
    border-color: var(--wait);
    background: var(--wait-soft);
}
.shift-btn {
    border: 0;
    border-radius: 12px;
    padding: 11px 16px;
    font-weight: 800;
    background: var(--arang);
    color: var(--arang-fg);
    white-space: nowrap;
}
.shift.closed .shift-btn {
    background: var(--api);
    color: #fff;
}
.shift-btn:disabled {
    opacity: 0.4;
}
.actions {
    display: grid;
    gap: 10px;
}
.bigbtn {
    display: grid;
    grid-template-columns: 48px minmax(0, 1fr) auto;
    gap: 14px;
    align-items: center;
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 16px;
    padding: 14px;
}
.bigbtn .ic {
    width: 48px;
    height: 48px;
    border-radius: 14px;
    background: var(--api-soft);
    color: var(--api);
    display: grid;
    place-items: center;
    font-weight: 900;
    font-size: 20px;
    font-style: normal;
}
.bigbtn b {
    display: block;
    font-size: 17px;
}
.bigbtn span {
    font-size: 13px;
    color: var(--muted);
}
.bigbtn.primary {
    background: var(--arang);
    color: var(--arang-fg);
    border-color: var(--arang);
}
.bigbtn.primary span {
    color: var(--arang-fg);
    opacity: 0.7;
}
.bigbtn.primary .ic {
    background: var(--api);
    color: #fff;
}
.bigbtn .cnt {
    min-width: 28px;
    height: 28px;
    padding: 0 8px;
    border-radius: 999px;
    background: var(--api);
    color: #fff;
    display: grid;
    place-items: center;
    font-size: 14px;
    font-weight: 800;
}
.bigbtn em {
    font-size: 12px;
    font-style: normal;
    font-weight: 700;
    color: var(--muted);
}
.log {
    display: grid;
    margin-top: 6px;
}
.log li {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 10px 0;
    border-top: 1px solid var(--line);
}
.log li:first-child {
    border-top: 0;
}
.queue-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
}
.log small.fail {
    color: var(--bad);
}
.log small {
    display: block;
    color: var(--muted);
    font-size: 12.5px;
}
</style>
