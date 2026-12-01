<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { positionMessage, readPosition } from '@/lib/position';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Table = { id: number; label: string; number: number; floor_name: string; seats: number; active: boolean; qr_url: string };

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: { id: number; name: string; qr_ordering: boolean; coordinates: string | null; order_radius_m: number | null } | null;
    defaultRadius: number;
    tables: Table[];
    lastSync: { at: string; warnings: string[] } | null;
    canManage: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Meja & QR', href: '/meja' }];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);
const active = computed(() => props.tables.filter((t) => t.active).length);

const pickOutlet = (e: Event) => router.get('/meja', { outlet: (e.target as HTMLSelectElement).value }, { preserveScroll: true });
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

            <ul class="divide-y rounded-xl border">
                <li v-for="t in tables" :key="t.id" class="flex flex-wrap items-center gap-3 p-4" :class="{ 'opacity-50': !t.active }">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">{{ t.label }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ t.floor_name }} · {{ t.seats }} kursi
                            <template v-if="!t.active"> · tidak dipakai (hilang dari Odoo), QR tidak berlaku</template>
                        </p>
                    </div>
                    <template v-if="t.active">
                        <Button variant="ghost" size="sm" as-child>
                            <a :href="t.qr_url" target="_blank" rel="noopener">Lihat menu</a>
                        </Button>
                        <Button v-if="canManage" variant="outline" size="sm" @click="regenerate(t)">Ganti kode</Button>
                    </template>
                </li>
                <li v-if="!tables.length" class="p-4 text-sm text-muted-foreground">
                    Belum ada meja. Buat denah dan meja di kasir restoran Odoo, lalu sinkron dari halaman Menu.
                </li>
            </ul>
        </div>
    </AppLayout>
</template>
