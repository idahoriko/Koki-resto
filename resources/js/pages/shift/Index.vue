<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { minutes, rupiah, type ShiftReport } from '@/types/shift';
import { Head, router } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: number | null;
    date: string;
    shifts: ShiftReport[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Laporan shift', href: '/shift' }];
const query = computed(() => ({ ...(props.outlet ? { outlet: props.outlet } : {}), tanggal: props.date }));
const reload = (patch: Record<string, string | number | null>) =>
    router.get('/shift', { ...query.value, ...patch }, { preserveScroll: true, preserveState: true });
const csv = computed(() => route('shifts.download', query.value));
</script>

<template>
    <Head title="Laporan shift" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Laporan shift</h1>
                    <p class="text-sm text-muted-foreground">
                        Shift yang dibuka kepala outlet pada tanggal ini: pesanan, penjualan per kasir, pembatalan, waktu layanan, dan yang masih
                        terbuka saat shift ditutup.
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
                    <a :href="csv" class="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted">Unduh CSV</a>
                </div>
            </div>

            <p v-if="!shifts.length" class="rounded-xl border p-4 text-sm text-muted-foreground">
                Belum ada shift yang dibuka pada tanggal ini. Kepala outlet membuka shift dari Beranda di HP atau tablet outlet.
            </p>

            <section v-for="s in shifts" :key="s.id" class="grid gap-3 rounded-xl border p-4">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="text-lg font-semibold">{{ s.outlet }}</h2>
                    <p class="text-sm text-muted-foreground">
                        {{ s.opened_at }} – {{ s.closed_at ?? 'masih buka' }} · {{ s.hours.toLocaleString('id-ID') }} jam · dibuka
                        {{ s.opened_by ?? '–' }}<template v-if="s.closed_by"> · ditutup {{ s.closed_by }}</template>
                    </p>
                </div>
                <p v-if="s.open" class="text-sm font-medium text-amber-700 dark:text-amber-400">
                    Shift ini belum ditutup. Angka di bawah sampai sekarang.
                </p>
                <p v-if="s.note" class="text-sm"><span class="text-muted-foreground">Catatan:</span> {{ s.note }}</p>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-lg bg-muted/40 p-3">
                        <p class="text-xs text-muted-foreground">Penjualan (sudah di kasir)</p>
                        <p class="text-2xl font-semibold tabular-nums">{{ rupiah(s.sales.total) }}</p>
                        <p class="mt-1 text-xs text-muted-foreground">{{ s.sales.portions }} porsi</p>
                    </div>
                    <div class="rounded-lg bg-muted/40 p-3">
                        <p class="text-xs text-muted-foreground">Pesanan dari QR</p>
                        <p class="text-2xl font-semibold tabular-nums">{{ s.orders.placed }}</p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ s.orders.confirmed }} dikonfirmasi · {{ s.orders.rejected }} ditolak · {{ s.orders.cancelled }} batal tamu<template
                                v-if="s.orders.waiting"
                            >
                                · <b class="text-amber-700 dark:text-amber-400">{{ s.orders.waiting }} menunggu</b></template
                            >
                        </p>
                    </div>
                    <div class="rounded-lg bg-muted/40 p-3">
                        <p class="text-xs text-muted-foreground">Pembatalan</p>
                        <p class="text-2xl font-semibold tabular-nums">{{ s.cancelled.qty }} porsi</p>
                        <p class="mt-1 text-xs text-muted-foreground">{{ rupiah(s.cancelled.value) }}</p>
                    </div>
                    <div class="rounded-lg bg-muted/40 p-3">
                        <p class="text-xs text-muted-foreground">Waktu layanan (median · terlama)</p>
                        <p class="mt-1 text-xs">Konfirmasi: {{ minutes(s.times.decide.median) }} · {{ minutes(s.times.decide.max) }}</p>
                        <p class="text-xs">Keluar: {{ minutes(s.times.out.median) }} · {{ minutes(s.times.out.max) }}</p>
                        <p class="text-xs">Diantar: {{ minutes(s.times.served.median) }} · {{ minutes(s.times.served.max) }}</p>
                    </div>
                </div>

                <div class="grid gap-3 md:grid-cols-2">
                    <div class="overflow-x-auto rounded-lg border">
                        <table class="w-full text-sm">
                            <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th class="p-2 font-medium">Penjualan</th>
                                    <th class="p-2 text-right font-medium">Pesanan</th>
                                    <th class="p-2 text-right font-medium">Porsi</th>
                                    <th class="p-2 text-right font-medium">Nilai</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <template v-for="c in s.sales.counters" :key="c.key">
                                    <tr class="font-medium">
                                        <td class="p-2">{{ c.label }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ c.orders }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ c.portions }}</td>
                                        <td class="whitespace-nowrap p-2 text-right tabular-nums">{{ rupiah(c.total) }}</td>
                                    </tr>
                                    <tr v-for="g in c.groups" :key="`${c.key}-${g.key}`" class="text-muted-foreground">
                                        <td class="p-2 pl-5">{{ g.label }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ g.orders }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ g.portions }}</td>
                                        <td class="whitespace-nowrap p-2 text-right tabular-nums">{{ rupiah(g.total) }}</td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                    <div class="grid content-start gap-3">
                        <div v-if="s.cancelled.stages.length" class="rounded-lg border p-3 text-sm">
                            <p class="mb-1 text-xs text-muted-foreground">Pembatalan per tahap</p>
                            <p v-for="st in s.cancelled.stages" :key="st.stage" class="flex justify-between gap-2">
                                <span>{{ st.label }} · {{ st.qty }} porsi</span><span class="tabular-nums">{{ rupiah(st.value) }}</span>
                            </p>
                        </div>
                        <div v-if="s.printer" class="rounded-lg border p-3 text-sm">
                            <p class="mb-1 text-xs text-muted-foreground">Tiket printer dapur/bar</p>
                            <p>
                                {{ s.printer.tickets }} tiket · {{ s.printer.reprints }} cetak ulang ·
                                <span :class="{ 'font-medium text-red-700 dark:text-red-400': s.printer.late }">{{ s.printer.late }} terlambat</span>
                                ·
                                <span :class="{ 'font-medium text-red-700 dark:text-red-400': s.printer.unprinted }"
                                    >{{ s.printer.unprinted }} belum tercetak</span
                                >
                                <template v-if="s.printer.slowest_seconds !== null"> · terlama {{ s.printer.slowest_seconds }} detik</template>
                            </p>
                        </div>
                        <div v-if="s.warnings.length" class="rounded-lg border border-red-300 p-3 text-sm dark:border-red-900">
                            <p class="mb-1 text-xs font-medium text-red-700 dark:text-red-400">
                                {{ s.open ? 'Masih terbuka sekarang' : 'Masih terbuka saat shift ditutup' }}
                            </p>
                            <div v-for="w in s.warnings" :key="w.key" class="py-1">
                                <p class="font-medium">{{ w.label }} ({{ w.count }})</p>
                                <ul class="list-disc pl-5 text-muted-foreground">
                                    <li v-for="(i, n) in w.items" :key="n">{{ i }}</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
