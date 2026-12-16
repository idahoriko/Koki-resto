<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

type Device = {
    id: number;
    name: string;
    kind: 'phone' | 'tablet' | 'station' | 'kitchen' | 'bar' | 'barista' | 'pastry' | 'cashier' | 'pass' | 'printer';
    outlet: string;
    state: 'paired' | 'waiting' | 'expired' | 'revoked';
    last_seen_at: string | null;
};

const props = defineProps<{ outlets: { id: number; name: string }[]; devices: Device[] }>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Perangkat', href: '/perangkat' }];
const page = usePage<SharedData>();
const pairing = computed(() => page.props.flash?.pairing);
const notice = computed(() => page.props.flash?.notice);

const form = useForm({ name: '', kind: 'tablet', outlet_id: props.outlets[0]?.id ?? null });
const submit = () => form.post(route('devices.store'), { onSuccess: () => form.reset('name') });

const KIND: Record<Device['kind'], string> = {
    tablet: 'Tablet bersama',
    phone: 'HP',
    station: 'Service station',
    kitchen: 'Layar dapur',
    bar: 'Layar bar',
    barista: 'Layar barista',
    pastry: 'Layar pastry',
    cashier: 'Layar kasir',
    pass: 'Layar siap saji',
    printer: 'Printer dapur/bar',
};
const STATE: Record<Device['state'], string> = {
    paired: 'Terpasang',
    waiting: 'Menunggu kode',
    expired: 'Kode kedaluwarsa',
    revoked: 'Dicabut',
};

const newCode = (d: Device) => {
    // A new code logs the device out at once; a working device should not be cut off by a stray tap.
    if (
        d.state === 'paired' &&
        !confirm(`Pasang ulang ${d.name}? Perangkat ini langsung keluar dan baru bisa dipakai lagi setelah kode baru diketik di perangkat itu.`)
    ) {
        return;
    }
    router.post(route('devices.code', d.id), {}, { preserveScroll: true });
};
const revoke = (d: Device) => {
    if (confirm(`Cabut akses ${d.name}? Staf tidak bisa memakai perangkat ini sampai dipasang ulang.`)) {
        router.delete(route('devices.destroy', d.id), { preserveScroll: true });
    }
};
const pretty = (code: string) => `${code.slice(0, 4)}-${code.slice(4)}`;
</script>

<template>
    <Head title="Perangkat" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-3xl gap-6 p-4">
            <div>
                <h1 class="text-xl font-semibold">Perangkat outlet</h1>
                <p class="text-sm text-muted-foreground">
                    HP dan tablet yang boleh dipakai staf. Staf masuk dengan PIN, jadi perangkat harus didaftarkan dulu di sini.
                </p>
            </div>

            <div v-if="pairing" class="rounded-xl border-2 border-[#E04E1B] bg-[#E04E1B]/5 p-4">
                <p class="text-sm">
                    Kode untuk <b>{{ pairing.device }}</b
                    >. Buka <code>/staf</code> di perangkat itu lalu ketik:
                </p>
                <p class="my-2 font-mono text-4xl font-bold tracking-widest">{{ pretty(pairing.code) }}</p>
                <p class="text-xs text-muted-foreground">
                    Berlaku {{ pairing.minutes }} menit, hanya bisa dipakai sekali, dan hanya ditampilkan sekali.
                </p>
            </div>
            <p v-else-if="notice" class="text-sm">{{ notice }}</p>

            <form class="grid gap-4 rounded-xl border p-4 sm:grid-cols-[1fr_auto_1fr_auto] sm:items-end" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="name">Nama perangkat</Label>
                    <Input id="name" v-model="form.name" placeholder="Tablet dapur" required />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="kind">Jenis</Label>
                    <select id="kind" v-model="form.kind" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                        <option value="tablet">Tablet bersama</option>
                        <option value="phone">HP</option>
                        <option value="station">Service station (pesanan meja)</option>
                        <option value="kitchen">Layar dapur</option>
                        <option value="bar">Layar bar</option>
                        <option value="barista">Layar barista (minuman Senyawa)</option>
                        <option value="pastry">Layar pastry (makanan Senyawa)</option>
                        <option value="cashier">Layar kasir (rekap pesanan untuk kasir)</option>
                        <option value="pass">Layar siap saji (menu keluar dapur, untuk diantar)</option>
                        <option value="printer">Printer dapur/bar (HP/tablet yang mencetak tiket ke printer Bluetooth)</option>
                    </select>
                </div>
                <div class="grid gap-2">
                    <Label for="outlet">Outlet</Label>
                    <select id="outlet" v-model="form.outlet_id" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                        <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                    <InputError :message="form.errors.outlet_id" />
                </div>
                <Button type="submit" :disabled="form.processing">Daftarkan</Button>
            </form>

            <ul class="divide-y rounded-xl border">
                <li v-for="d in devices" :key="d.id" class="flex flex-wrap items-center gap-3 p-4">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">{{ d.name }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ d.outlet }} · {{ KIND[d.kind] }} · {{ STATE[d.state] }}
                            <template v-if="d.last_seen_at"> · aktif {{ d.last_seen_at }}</template>
                        </p>
                    </div>
                    <Button variant="outline" size="sm" @click="newCode(d)">{{ d.state === 'paired' ? 'Pasang ulang' : 'Kode baru' }}</Button>
                    <Button v-if="d.state !== 'revoked'" variant="ghost" size="sm" @click="revoke(d)">Cabut</Button>
                </li>
                <li v-if="!devices.length" class="p-4 text-sm text-muted-foreground">Belum ada perangkat.</li>
            </ul>
        </div>
    </AppLayout>
</template>
