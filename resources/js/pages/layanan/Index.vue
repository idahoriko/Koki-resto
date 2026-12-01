<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';

type Stats = { count: number; median: number | null; p90: number | null; max: number | null };
type Station = Stats & { station: string; label: string; late: number; not_out: number };
type Row = {
    id: number;
    table: string | null;
    time: string;
    status: string;
    status_label: string;
    decide_minutes: number | null;
    out_minutes: number | null;
    all_out: boolean;
    total: number;
};

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: number | null;
    date: string;
    slowDecide: number;
    late: number;
    report: {
        orders: { placed: number; confirmed: number; rejected: number; cancelled: number; waiting: number };
        decide: Stats & { slow: number };
        stations: Station[];
        bills: { sent: number; pending: number; failed: number };
        cancelled: { qty: number; value: number };
        hours: { hour: string; orders: number }[];
        list: Row[];
    };
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Layanan meja', href: '/layanan' }];
const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
const min = (n: number | null) => (n === null ? '–' : `${n.toLocaleString('id-ID')} mnt`);
const query = computed(() => ({ ...(props.outlet ? { outlet: props.outlet } : {}), tanggal: props.date }));
const reload = (patch: Record<string, string | number | null>) =>
    router.get('/layanan', { ...query.value, ...patch }, { preserveScroll: true, preserveState: true });
const busiest = computed(() => Math.max(1, ...props.report.hours.map((h) => h.orders)));
const TONE: Record<string, string> = {
    waiting: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
    confirmed: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
    rejected: 'bg-muted text-muted-foreground',
    cancelled: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <Head title="Layanan meja" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Layanan meja</h1>
                    <p class="text-sm text-muted-foreground">
                        Seberapa cepat pesanan dari QR meja dilayani: sampai dikonfirmasi pelayan, sampai keluar dari dapur dan bar, dan masuk tagihan
                        kasir.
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
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">Pesanan dari QR</p>
                    <p class="text-2xl font-semibold tabular-nums">{{ report.orders.placed }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ report.orders.confirmed }} dikonfirmasi · {{ report.orders.rejected }} ditolak · {{ report.orders.cancelled }} batal
                        tamu<template v-if="report.orders.waiting">
                            · <b class="text-amber-700 dark:text-amber-400">{{ report.orders.waiting }} menunggu</b></template
                        >
                    </p>
                </div>
                <div class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">Sampai dikonfirmasi pelayan</p>
                    <p class="text-2xl font-semibold tabular-nums">{{ min(report.decide.median) }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        median · 9 dari 10 ≤ {{ min(report.decide.p90) }} · terlama {{ min(report.decide.max) }}
                    </p>
                    <p v-if="report.decide.slow" class="mt-1 text-xs font-medium text-red-700 dark:text-red-400">
                        {{ report.decide.slow }} pesanan menunggu lebih dari {{ slowDecide }} menit
                    </p>
                </div>
                <div class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">Tagihan ke kasir</p>
                    <p class="text-2xl font-semibold tabular-nums">{{ report.bills.sent }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">terkirim · {{ report.bills.pending }} menunggu</p>
                    <p v-if="report.bills.failed" class="mt-1 text-xs font-medium text-red-700 dark:text-red-400">
                        {{ report.bills.failed }} gagal · <Link href="/dashboard" class="underline">lihat Perlu perhatian</Link>
                    </p>
                </div>
                <div class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">Pembatalan</p>
                    <p class="text-2xl font-semibold tabular-nums">{{ report.cancelled.qty }} porsi</p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ rupiah(report.cancelled.value) }} ·
                        <Link :href="route('cancellations.index', query)" class="underline">lihat rincian</Link>
                    </p>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-2">
                <div v-for="s in report.stations" :key="s.station" class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">{{ s.label }}: dikonfirmasi sampai keluar</p>
                    <p class="text-2xl font-semibold tabular-nums">{{ min(s.median) }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ s.count }} menu keluar · median · 9 dari 10 ≤ {{ min(s.p90) }} · terlama {{ min(s.max) }}
                    </p>
                    <p v-if="s.late || s.not_out" class="mt-1 text-xs font-medium text-red-700 dark:text-red-400">
                        <template v-if="s.late">{{ s.late }} menu {{ late }} menit atau lebih</template>
                        <template v-if="s.late && s.not_out"> · </template>
                        <template v-if="s.not_out">{{ s.not_out }} menu belum keluar</template>
                    </p>
                </div>
            </div>

            <section v-if="report.hours.length" class="grid gap-2">
                <h2 class="font-medium">Pesanan per jam</h2>
                <div class="grid gap-1 rounded-xl border p-4">
                    <div v-for="h in report.hours" :key="h.hour" class="flex items-center gap-3 text-sm">
                        <span class="w-12 tabular-nums text-muted-foreground">{{ h.hour }}.00</span>
                        <span class="h-3 rounded-full bg-primary/70" :style="{ width: `${(h.orders / busiest) * 70}%` }" />
                        <span class="tabular-nums">{{ h.orders }}</span>
                    </div>
                </div>
            </section>

            <section class="grid gap-2">
                <h2 class="font-medium">Pesanan hari ini</h2>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="p-3 font-medium">Masuk</th>
                                <th class="p-3 font-medium">Meja</th>
                                <th class="p-3 font-medium">Status</th>
                                <th class="p-3 text-right font-medium">Sampai konfirmasi</th>
                                <th class="p-3 text-right font-medium">Sampai semua keluar</th>
                                <th class="p-3 text-right font-medium">Total</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="r in report.list" :key="r.id">
                                <td class="p-3 tabular-nums">{{ r.time }}</td>
                                <td class="whitespace-nowrap p-3">{{ r.table }}</td>
                                <td class="p-3">
                                    <span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium" :class="TONE[r.status]">{{
                                        r.status_label
                                    }}</span>
                                </td>
                                <td
                                    class="p-3 text-right tabular-nums"
                                    :class="{ 'text-red-700 dark:text-red-400': (r.decide_minutes ?? 0) > slowDecide }"
                                >
                                    {{ min(r.decide_minutes) }}
                                </td>
                                <td class="p-3 text-right tabular-nums" :class="{ 'text-red-700 dark:text-red-400': (r.out_minutes ?? 0) >= late }">
                                    <template v-if="r.all_out">{{ min(r.out_minutes) }}</template>
                                    <span v-else-if="r.status === 'confirmed'" class="text-muted-foreground">belum semua</span>
                                    <template v-else>–</template>
                                </td>
                                <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rupiah(r.total) }}</td>
                            </tr>
                            <tr v-if="!report.list.length">
                                <td colspan="6" class="p-4 text-muted-foreground">Belum ada pesanan dari QR pada hari ini.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
