<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { positionMessage, readPosition } from '@/lib/position';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

type Table = {
    id: number;
    label: string;
    number: number;
    floor_name: string;
    seats: number;
    active: boolean;
    takeaway: boolean;
    channel: string | null;
    qr_url: string;
};
type Change = { id: string; title: string; who: string | null; at: string; status: { key: string; label: string } };

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: {
        id: number;
        name: string;
        qr_ordering: boolean;
        bills_to_odoo: boolean;
        kitchen_tickets: boolean;
        has_cashier: boolean;
        coordinates: string | null;
        order_radius_m: number | null;
    } | null;
    defaultRadius: number;
    tables: Table[];
    channels: { key: string; label: string; dishes: number }[];
    lastSync: { at: string; warnings: string[] } | null;
    canManage: boolean;
    ready: boolean;
    totals: { tables: number; seats: number };
    nextNumber: number;
    maxSeats: number;
    changes: Change[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Meja & QR', href: '/meja' }];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);
const active = computed(() => props.tables.filter((t) => t.active).length);
const hasTakeaway = computed(() => props.tables.some((t) => t.takeaway && !t.channel && t.active));
// Ojol QRs for the platforms with prices here (koki:harga-ojol) that have none yet.
const missingChannels = computed(() => props.channels.filter((c) => c.dishes > 0 && !props.tables.some((t) => t.channel === c.key && t.active)));
const makeTakeaway = (channel: string | null = null) => {
    if (props.outlet) router.post(route('tables.takeaway', props.outlet.id), { channel }, { preserveScroll: true });
};

const pickOutlet = (e: Event) => router.get('/meja', { outlet: (e.target as HTMLSelectElement).value }, { preserveScroll: true });
const toggleBilling = () => {
    if (!props.outlet) return;
    const on = !props.outlet.bills_to_odoo;
    const ask = on
        ? `Kirim tagihan meja ${props.outlet.name} ke kasir Odoo? Pesanan yang dikonfirmasi setelah ini masuk tagihan kasir Odoo, bukan Rekap kasir.`
        : `Berhenti mengirim tagihan meja ${props.outlet.name} ke kasir Odoo? Kasir menyalin pesanan dari Rekap kasir.`;
    if (confirm(ask)) router.patch(route('tables.billing', props.outlet.id), { on }, { preserveScroll: true });
};
const toggleTickets = () => {
    if (!props.outlet) return;
    const on = !props.outlet.kitchen_tickets;
    const ask = on
        ? `Pakai printer tiket untuk dapur dan bar ${props.outlet.name}? Pesanan yang dikonfirmasi setelah ini dicetak di printer, tidak tampil di layar dapur/bar, dan langsung masuk Siap saji sebagai "Sedang dibuat". Pastikan halaman Printer dapur/bar sudah terbuka dengan printer tersambung.`
        : `Kembali memakai layar dapur dan bar di ${props.outlet.name}? Pesanan yang dikonfirmasi setelah ini tampil di layar dapur/bar dan tidak dicetak.`;
    if (confirm(ask)) router.patch(route('tables.tickets', props.outlet.id), { on }, { preserveScroll: true });
};
const toggleOrdering = () => {
    if (props.outlet) router.patch(route('tables.ordering', props.outlet.id), { on: !props.outlet.qr_ordering }, { preserveScroll: true });
};
// Where the outlet is: orders from the QR are taken only from phones within the radius (any internet, no Wi-Fi needed).
const place = useForm({ coordinates: props.outlet?.coordinates ?? '', radius: String(props.outlet?.order_radius_m ?? '') });
watch(
    () => props.outlet,
    (o) => {
        place.defaults({ coordinates: o?.coordinates ?? '', radius: String(o?.order_radius_m ?? '') });
        place.reset();
    },
);
const saveLocation = () => {
    if (props.outlet) place.patch(route('tables.location', props.outlet.id), { preserveScroll: true });
};
const locating = ref(false);
const locateError = ref<string | null>(null);
const useHere = async () => {
    locating.value = true;
    locateError.value = null;
    try {
        const here = await readPosition();
        place.coordinates = `${here.lat.toFixed(6)}, ${here.lng.toFixed(6)}`;
        if (here.accuracy > 50)
            locateError.value = `Lokasi perangkat ini kurang tepat (±${here.accuracy} m). Periksa titiknya di Google Maps sebelum menyimpan.`;
    } catch (problem) {
        locateError.value = positionMessage(problem);
    } finally {
        locating.value = false;
    }
};
const mapUrl = computed(() => (props.outlet?.coordinates ? `https://www.google.com/maps?q=${encodeURIComponent(props.outlet.coordinates)}` : null));

// Tables and seats: each change goes to the floor plan of the Odoo cashier at once; a new table gets its QR once copied.
const busy = ref(false);
const errors = ref<Record<string, string>>({});
const done = { preserveScroll: true, onFinish: () => (busy.value = false), onError: (e: Record<string, string>) => (errors.value = e) };
const start = () => {
    busy.value = true;
    errors.value = {};
};
const add = reactive({ open: false, number: '' as number | string, seats: 4 as number | string, ref: newClientRef() });
const openAdd = () => {
    editing.value = null;
    errors.value = {};
    Object.assign(add, { open: true, number: props.nextNumber, seats: 4, ref: newClientRef() });
};
const sendAdd = () => {
    if (!props.outlet) return;
    start();
    router.post(
        route('tables.store', props.outlet.id),
        { client_ref: add.ref, number: Number(add.number), seats: Number(add.seats) },
        { ...done, onSuccess: () => (add.open = false) },
    );
};
const editing = ref<{ table: Table; number: number | string; seats: number | string; ref: string } | null>(null);
const edit = (t: Table) => {
    add.open = false;
    errors.value = {};
    editing.value = { table: t, number: t.number, seats: t.seats, ref: newClientRef() };
};
const saveEdit = () => {
    const e = editing.value;
    if (!e) return;
    start();
    router.put(
        route('tables.update', e.table.id),
        { client_ref: e.ref, number: Number(e.number), seats: Number(e.seats) },
        { ...done, onSuccess: () => (editing.value = null) },
    );
};
const deactivate = (t: Table) => {
    if (!confirm(`Keluarkan ${t.label} dari denah kasir? Stiker QR-nya tidak bisa dipakai lagi.`)) return;
    start();
    router.post(route('tables.deactivate', t.id), { client_ref: newClientRef() }, { ...done, onSuccess: () => (editing.value = null) });
};

const regenerate = (t: Table) => {
    if (confirm(`Ganti kode QR ${t.label}? Stiker lama langsung tidak berlaku; cetak dan tempel stiker baru.`)) {
        router.post(route('tables.regenerate', t.id), {}, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Meja & QR" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-3xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Meja & QR</h1>
                    <p class="text-sm text-muted-foreground">
                        Meja disalin dari denah kasir restoran Odoo. Tempel stiker QR di tiap meja; pelanggan scan untuk melihat menu.
                        <template v-if="canManage">Tambah, ubah, atau keluarkan meja di sini; perubahan langsung dikirim ke denah kasir.</template>
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <select
                        v-if="outlets.length > 1"
                        :value="outlet?.id"
                        class="h-9 rounded-md border bg-transparent px-3 text-sm"
                        @change="pickOutlet"
                    >
                        <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                    <Button v-if="canManage && active" as-child>
                        <Link :href="route('tables.print', { outlet: outlet?.id })">Cetak QR</Link>
                    </Button>
                </div>
            </div>

            <p v-if="notice" class="text-sm">{{ notice }}</p>
            <p v-if="lastSync" class="text-sm text-muted-foreground">Sinkron terakhir {{ lastSync.at }}.</p>

            <div v-if="outlet" class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div class="min-w-0 flex-1">
                    <p class="font-medium">Pesan dari QR: {{ outlet.qr_ordering ? 'dibuka' : 'ditutup' }}</p>
                    <p class="text-sm text-muted-foreground">
                        <template v-if="outlet.qr_ordering">Pelanggan bisa memesan dari meja; pesanan menunggu konfirmasi pelayan.</template>
                        <template v-else>QR meja hanya menampilkan menu.</template>
                        Pesanan masuk ke layar service station: daftarkan perangkat jenis "Service station" di menu Perangkat.
                    </p>
                </div>
                <Button v-if="canManage" :variant="outlet.qr_ordering ? 'outline' : 'default'" @click="toggleOrdering">
                    {{ outlet.qr_ordering ? 'Tutup pesanan' : 'Buka pesanan' }}
                </Button>
            </div>

            <div v-if="outlet" class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div class="min-w-0 flex-1">
                    <p class="font-medium">Kirim tagihan ke kasir Odoo: {{ outlet.bills_to_odoo ? 'ya' : 'tidak, kasir menyalin' }}</p>
                    <p class="text-sm text-muted-foreground">
                        <template v-if="outlet.bills_to_odoo">
                            Menu yang sudah diantar ke meja masuk tagihan meja di kasir Odoo.
                            <template v-if="!outlet.has_cashier"
                                >Kasir Odoo outlet ini belum ditemukan saat sinkron, jadi belum ada tagihan.</template
                            >
                        </template>
                        <template v-else>
                            Kasir masih memakai sistem lain: pesanan yang sudah dikonfirmasi tampil di Rekap kasir per meja, dan kasir menyalinnya
                            lalu menekan "Sudah dimasukkan". Buka Rekap kasir dari beranda staf, atau daftarkan perangkat jenis "Layar kasir".
                        </template>
                    </p>
                </div>
                <Button v-if="canManage" variant="outline" @click="toggleBilling">
                    {{ outlet.bills_to_odoo ? 'Kasir menyalin pesanan' : 'Kirim ke kasir Odoo' }}
                </Button>
            </div>

            <div v-if="outlet" class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div class="min-w-0 flex-1">
                    <p class="font-medium">Dapur dan bar: {{ outlet.kitchen_tickets ? 'printer tiket' : 'layar' }}</p>
                    <p class="text-sm text-muted-foreground">
                        <template v-if="outlet.kitchen_tickets">
                            Pesanan yang dikonfirmasi dicetak di printer Bluetooth per stasiun (dapur, bar, barista, pastry) lewat halaman "Printer
                            dapur/bar" di HP/tablet dekat dapur. Menu langsung tampil di Siap saji sebagai "Sedang dibuat"; pelayan menekan Diantar
                            setelah mengantar. Service station memberi tanda merah bila printer terputus atau tiket belum tercetak.
                        </template>
                        <template v-else
                            >Pesanan yang dikonfirmasi tampil di layar dapur dan bar; dapur menekan Keluar lalu menu masuk Siap saji.</template
                        >
                    </p>
                </div>
                <Button v-if="canManage" variant="outline" @click="toggleTickets">
                    {{ outlet.kitchen_tickets ? 'Pakai layar' : 'Pakai printer tiket' }}
                </Button>
            </div>

            <form v-if="outlet" class="grid gap-3 rounded-xl border p-4" @submit.prevent="saveLocation">
                <div>
                    <p class="font-medium">Lokasi outlet</p>
                    <p class="text-sm text-muted-foreground">
                        Pelanggan memesan lewat internet apa saja (data seluler atau Wi-Fi). Bila lokasi diisi, pesanan hanya diterima dari HP yang
                        berada dalam radius ini; HP meminta izin lokasi saat pesanan dikirim.
                    </p>
                    <p v-if="outlet.qr_ordering && !outlet.coordinates" class="mt-1 text-sm text-amber-700 dark:text-amber-400">
                        Lokasi belum diisi: pesanan dari QR bisa dikirim dari mana saja.
                    </p>
                </div>
                <div class="grid gap-3 sm:grid-cols-[1fr_9rem]">
                    <div class="grid gap-1.5">
                        <Label for="coordinates">Koordinat</Label>
                        <Input
                            id="coordinates"
                            v-model="place.coordinates"
                            placeholder="-7.56772, 110.81153"
                            :disabled="!canManage"
                            inputmode="decimal"
                        />
                        <p class="text-xs text-muted-foreground">Di Google Maps, tekan lama titik outlet lalu salin angka koordinatnya.</p>
                        <p v-if="place.errors.coordinates" class="text-sm text-destructive">{{ place.errors.coordinates }}</p>
                    </div>
                    <div class="grid content-start gap-1.5">
                        <Label for="radius">Radius (meter)</Label>
                        <Input
                            id="radius"
                            v-model="place.radius"
                            type="number"
                            min="30"
                            max="2000"
                            :placeholder="String(defaultRadius)"
                            :disabled="!canManage"
                        />
                        <p v-if="place.errors.radius" class="text-sm text-destructive">{{ place.errors.radius }}</p>
                    </div>
                </div>
                <p v-if="locateError" class="text-sm text-amber-700 dark:text-amber-400">{{ locateError }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="canManage" type="submit" :disabled="place.processing">Simpan lokasi</Button>
                    <Button v-if="canManage" type="button" variant="outline" :disabled="locating" @click="useHere">
                        {{ locating ? 'Membaca lokasi…' : 'Pakai lokasi saya sekarang' }}
                    </Button>
                    <Button v-if="mapUrl" variant="ghost" as-child>
                        <a :href="mapUrl" target="_blank" rel="noopener">Lihat di Google Maps</a>
                    </Button>
                </div>
            </form>

            <div v-if="outlet" class="flex flex-wrap items-center justify-between gap-3">
                <p class="font-medium">{{ totals.tables }} meja · {{ totals.seats }} kursi</p>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canManage && !hasTakeaway" variant="outline" @click="makeTakeaway()">Buat QR Take Away</Button>
                    <Button v-for="c in canManage ? missingChannels : []" :key="c.key" variant="outline" @click="makeTakeaway(c.key)">
                        Buat QR {{ c.label }}
                    </Button>
                    <Button v-if="canManage && ready && !add.open" :disabled="busy" @click="openAdd">Tambah meja</Button>
                </div>
            </div>
            <form v-if="add.open" class="grid gap-3 rounded-xl border p-4" @submit.prevent="sendAdd">
                <p class="font-medium">Meja baru di {{ outlet?.name }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="grid gap-1.5">
                        <Label for="add-number">Nomor meja</Label>
                        <Input id="add-number" v-model="add.number" type="number" min="1" max="999" inputmode="numeric" />
                        <p v-if="errors.number" class="text-sm text-destructive">{{ errors.number }}</p>
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="add-seats">Jumlah kursi</Label>
                        <Input id="add-seats" v-model="add.seats" type="number" min="1" :max="maxSeats" inputmode="numeric" />
                        <p v-if="errors.seats" class="text-sm text-destructive">{{ errors.seats }}</p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" :disabled="busy || !add.number || !add.seats">Kirim ke kasir</Button>
                    <Button type="button" variant="outline" :disabled="busy" @click="add.open = false">Batal</Button>
                </div>
            </form>
            <p v-if="errors.table" class="text-sm text-destructive">{{ errors.table }}</p>

            <ul class="divide-y rounded-xl border">
                <li v-for="t in tables" :key="t.id" class="p-4" :class="{ 'opacity-50': !t.active }">
                    <form v-if="editing?.table.id === t.id" class="grid gap-3" @submit.prevent="saveEdit">
                        <p class="font-medium">{{ t.label }}</p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="grid gap-1.5">
                                <Label :for="`n-${t.id}`">Nomor meja</Label>
                                <Input :id="`n-${t.id}`" v-model="editing.number" type="number" min="1" max="999" inputmode="numeric" />
                                <p v-if="errors.number" class="text-sm text-destructive">{{ errors.number }}</p>
                            </div>
                            <div class="grid gap-1.5">
                                <Label :for="`s-${t.id}`">Jumlah kursi</Label>
                                <Input :id="`s-${t.id}`" v-model="editing.seats" type="number" min="1" :max="maxSeats" inputmode="numeric" />
                                <p v-if="errors.seats" class="text-sm text-destructive">{{ errors.seats }}</p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <Button type="submit" :disabled="busy">Simpan</Button>
                            <Button type="button" variant="outline" :disabled="busy" @click="editing = null">Batal</Button>
                            <Button type="button" variant="ghost" class="ml-auto text-destructive" :disabled="busy" @click="deactivate(t)">
                                Keluarkan dari denah
                            </Button>
                        </div>
                    </form>
                    <div v-else class="flex flex-wrap items-center gap-3">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">{{ t.label }}</p>
                            <p v-if="t.channel" class="text-sm text-muted-foreground">
                                Untuk staf: pindai untuk memasukkan pesanan {{ t.label }} dengan harga {{ t.label }} ({{
                                    channels.find((c) => c.key === t.channel)?.dishes ?? 0
                                }}
                                menu).
                            </p>
                            <p v-else-if="t.takeaway" class="text-sm text-muted-foreground">
                                Taruh di kasir. Setiap pesanan punya tagihan sendiri, harga sama dengan menu outlet.
                            </p>
                            <p v-else class="text-sm text-muted-foreground">
                                {{ t.floor_name }} · {{ t.seats }} kursi
                                <template v-if="!t.active"> · tidak dipakai (hilang dari Odoo), QR tidak berlaku</template>
                            </p>
                        </div>
                        <template v-if="t.active">
                            <Button variant="ghost" size="sm" as-child>
                                <a :href="t.qr_url" target="_blank" rel="noopener">Lihat menu</a>
                            </Button>
                            <Button v-if="canManage" variant="outline" size="sm" @click="regenerate(t)">Ganti kode</Button>
                            <Button v-if="canManage && ready && !t.takeaway" variant="outline" size="sm" :disabled="busy" @click="edit(t)"
                                >Ubah</Button
                            >
                        </template>
                    </div>
                </li>
                <li v-if="!tables.length" class="p-4 text-sm text-muted-foreground">
                    Belum ada meja. Buat denah dan meja di kasir restoran Odoo, lalu sinkron dari halaman Menu.
                </li>
            </ul>

            <section v-if="changes.length" class="rounded-xl border p-4">
                <h2 class="font-medium">Perubahan meja</h2>
                <ul class="mt-2 divide-y text-sm">
                    <li v-for="ch in changes" :key="ch.id" class="flex flex-wrap justify-between gap-2 py-2">
                        <span
                            >{{ ch.title }} <span class="text-muted-foreground">· {{ ch.who ?? '-' }}, {{ ch.at }}</span></span
                        >
                        <span :class="ch.status.key === 'bad' ? 'text-destructive' : 'text-muted-foreground'">{{ ch.status.label }}</span>
                    </li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>
