<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { computed } from 'vue';

type Stage = { stage: string; label: string; qty: number; value: number };
type Row = {
    id: number;
    time: string;
    outlet: string | null;
    table: string | null;
    name: string;
    qty: number;
    value: number;
    stage: string;
    stage_label: string;
    reason: string | null;
    by: string | null;
    approved_by: string | null;
};
type NotOut = { id: number; outlet: string | null; table: string | null; name: string; qty: number; confirmed: string; minutes: number };

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: number | null;
    date: string;
    stages: Stage[];
    total: number;
    rows: Row[];
    notOut: NotOut[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Pembatalan', href: '/pembatalan' }];
const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
const query = computed(() => ({ ...(props.outlet ? { outlet: props.outlet } : {}), tanggal: props.date }));
const downloadUrl = computed(() => route('cancellations.download', query.value));
const reload = (patch: Record<string, string | number | null>) =>
    router.get('/pembatalan', { ...query.value, ...patch }, { preserveScroll: true, preserveState: true });
const TONE: Record<string, string> = {
    tamu: 'bg-muted text-muted-foreground',
    pelayan: 'bg-muted text-muted-foreground',
    dapur: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
    kasir: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
    kasir_odoo: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300',
};
</script>

<template>
    <Head title="Pembatalan" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Pembatalan</h1>
                    <p class="text-sm text-muted-foreground">
                        Pesanan dan menu dari QR meja yang dibatalkan: oleh tamu, pelayan, dapur atau bar, dan kasir. Penjualan di Odoo sudah tidak
                        memuat menu yang batal; laporan ini menunjukkan apa yang batal, nilainya, dan alasannya.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <select
                        :value="outlet ?? ''"
                        class="h-9 rounded-md border bg-transparent px-3 text-sm"
                        aria-label="Outlet"
                        @change="reload({ outlet: ($event.target as HTMLSelectElement).value || null })"
                    >
                        <option value="">Semua outlet</option>
                        <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                    <input
                        type="date"
                        :value="date"
                        class="h-9 rounded-md border bg-transparent px-3 text-sm"
                        aria-label="Tanggal"
                        @change="reload({ tanggal: ($event.target as HTMLInputElement).value })"
                    />
                    <Button variant="outline" as-child>
                        <a :href="downloadUrl">Unduh CSV</a>
                    </Button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                <div class="rounded-xl border p-3">
                    <p class="text-xs text-muted-foreground">Total nilai batal</p>
                    <p class="text-lg font-semibold tabular-nums">{{ rupiah(total) }}</p>
                </div>
                <div
                    v-for="s in stages"
                    :key="s.stage"
                    class="rounded-xl border p-3"
                    :class="{ 'border-red-300 dark:border-red-800': s.stage === 'kasir_odoo' && s.qty }"
                >
                    <p class="text-xs text-muted-foreground">{{ s.label }}</p>
                    <p class="font-semibold tabular-nums">{{ s.qty }} porsi · {{ rupiah(s.value) }}</p>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="p-3 font-medium">Jam</th>
                            <th v-if="!outlet" class="p-3 font-medium">Outlet</th>
                            <th class="p-3 font-medium">Meja</th>
                            <th class="p-3 font-medium">Menu</th>
                            <th class="p-3 text-right font-medium">Porsi</th>
                            <th class="p-3 text-right font-medium">Nilai</th>
                            <th class="p-3 font-medium">Tahap</th>
                            <th class="p-3 font-medium">Alasan</th>
                            <th class="p-3 font-medium">Oleh</th>
                            <th class="p-3 font-medium">Disetujui</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="r in rows" :key="r.id" :class="{ 'bg-red-50 dark:bg-red-950/30': r.stage === 'kasir_odoo' }">
                            <td class="p-3 tabular-nums">{{ r.time }}</td>
                            <td v-if="!outlet" class="p-3">{{ r.outlet }}</td>
                            <td class="whitespace-nowrap p-3">{{ r.table }}</td>
                            <td class="p-3">{{ r.name }}</td>
                            <td class="p-3 text-right tabular-nums">{{ r.qty }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rupiah(r.value) }}</td>
                            <td class="p-3">
                                <span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium" :class="TONE[r.stage]">{{
                                    r.stage_label
                                }}</span>
                            </td>
                            <td class="p-3">{{ r.reason }}</td>
                            <td class="p-3">{{ r.by }}</td>
                            <td class="p-3">{{ r.approved_by }}</td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td :colspan="outlet ? 9 : 10" class="p-4 text-muted-foreground">Tidak ada pembatalan pada hari ini.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <section class="grid gap-2">
                <h2 class="font-medium">Belum keluar</h2>
                <p class="text-sm text-muted-foreground">
                    Menu yang sudah dikonfirmasi lebih dari satu jam tetapi belum ditandai keluar atau dibatalkan dapur. Menu ini belum masuk tagihan.
                </p>
                <ul class="divide-y rounded-xl border">
                    <li v-for="n in notOut" :key="n.id" class="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                        <span>
                            <b>{{ n.table }}</b> · {{ n.qty }}× {{ n.name }}<template v-if="!outlet"> · {{ n.outlet }}</template>
                        </span>
                        <span class="text-muted-foreground">dikonfirmasi {{ n.confirmed }} · {{ n.minutes }} menit</span>
                    </li>
                    <li v-if="!notOut.length" class="p-3 text-sm text-muted-foreground">Tidak ada.</li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>
