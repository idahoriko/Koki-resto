<script setup lang="ts">
import ProfitAndLoss, { type Pnl } from '@/components/keuangan/ProfitAndLoss.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Row = { code: string | null; name: string; opening: number; debit: number; credit: number; closing: number };
type Totals = { opening: number; debit: number; credit: number; closing: number };
type Pb1Row = { label: string; opening: number; base: number; collected: number; paid: number; closing: number };

const props = defineProps<{
    month: string;
    cabang: string | null;
    scopes: { value: string; label: string }[];
    trial: { sections: { key: string; label: string; rows: Row[]; totals: Totals }[]; totals: Totals; balanced: boolean } | null;
    pb1: { taxes: string[]; accounts: string[]; rows: Pb1Row[]; totals: Omit<Pb1Row, 'label'> } | null;
    pnl: Pnl | null;
    warnings: { key: string; label: string; items: string[] }[];
    period: { from: string; to: string; fiscal_year_start: string; read_at: string } | null;
    error: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Keuangan', href: '/keuangan' }];
type Tab = 'laba-rugi' | 'neraca' | 'pb1';
const tabs: { key: Tab; label: string; csv: string }[] = [
    { key: 'laba-rugi', label: 'Laba rugi', csv: 'laba rugi' },
    { key: 'neraca', label: 'Neraca saldo', csv: 'neraca saldo' },
    { key: 'pb1', label: 'PB1 per outlet', csv: 'PB1' },
];
const tab = ref<Tab>('laba-rugi');
const query = computed(() => ({ bulan: props.month, ...(props.cabang ? { cabang: props.cabang } : {}) }));
const reload = (patch: Record<string, string | number | null>) =>
    router.get('/keuangan', { ...query.value, ...patch }, { preserveScroll: true, preserveState: true });
const reading = ref(false);
const readAgain = () =>
    router.get(
        '/keuangan',
        { ...query.value, segar: 1 },
        { preserveScroll: true, preserveState: true, onStart: () => (reading.value = true), onFinish: () => (reading.value = false) },
    );
const csv = (jenis: Tab) => route('finance.download', { ...query.value, jenis });

const scopeLabel = computed(() => props.scopes.find((s) => s.value === (props.cabang ?? ''))?.label ?? 'Semua cabang');
const rp = (n: number) => Math.round(Math.abs(n)).toLocaleString('id-ID');
const amount = (n: number) => (Math.round(n) === 0 ? '–' : rp(n));
// Balances as accountants read them: D = debit balance, K = credit balance.
const balance = (n: number) => (Math.round(n) === 0 ? '–' : `${rp(n)} ${n > 0 ? 'D' : 'K'}`);
const date = (iso: string) => new Date(`${iso}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
const readAt = computed(() =>
    props.period
        ? new Date(props.period.read_at).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta' })
        : null,
);

const closeSteps = [
    'Semua sesi kasir ditutup, dan setoran kas dicatat sebagai kas keluar saat tutup sesi.',
    'QRIS dan transfer dicocokkan dengan mutasi rekening.',
    'Tagihan supplier bulan ini diposting (barang yang sudah diterima tapi tagihannya belum diposting belum masuk persediaan di buku).',
    'Hitung stok akhir bulan disetujui di aplikasi.',
    'Biaya di luar Odoo (gaji, sewa, listrik) dijurnal per cabang; biaya kantor pusat di PT Koki.',
    'Pencairan ojol dicocokkan dengan piutang per platform, dan komisinya dibebankan.',
    'PB1 per outlet dilaporkan dan disetor ke pemda masing-masing (tab PB1).',
    'Tanggal kunci buku diisi di Odoo.',
];
</script>

<template>
    <Head title="Keuangan" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Keuangan</h1>
                    <p class="max-w-2xl text-sm text-muted-foreground">
                        Laba rugi per outlet, neraca saldo, dan PB1 dari jurnal Odoo yang sudah diposting. Odoo tetap satu-satunya buku: halaman ini
                        hanya membaca, dan angkanya harus sama dengan Journal Items di Odoo.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        type="month"
                        :value="month"
                        class="h-9 rounded-md border bg-transparent px-3 text-sm"
                        aria-label="Bulan"
                        @change="reload({ bulan: ($event.target as HTMLInputElement).value || null })"
                    />
                    <select
                        :value="cabang ?? ''"
                        class="h-9 rounded-md border bg-transparent px-3 text-sm"
                        aria-label="Cabang"
                        @change="reload({ cabang: ($event.target as HTMLSelectElement).value || null })"
                    >
                        <option v-for="s in scopes" :key="s.value" :value="s.value">{{ s.label }}</option>
                    </select>
                    <button
                        type="button"
                        class="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted disabled:opacity-50"
                        :disabled="reading"
                        @click="readAgain"
                    >
                        {{ reading ? 'Membaca…' : 'Baca ulang dari Odoo' }}
                    </button>
                </div>
            </div>

            <div v-if="error" class="rounded-xl border border-destructive/40 bg-destructive/5 p-4 text-sm">
                <p class="font-medium text-destructive">Jurnal Odoo tidak terbaca.</p>
                <p class="mt-1 text-muted-foreground">{{ error }}</p>
            </div>

            <template v-else-if="trial && pb1 && pnl && period">
                <p class="text-sm text-muted-foreground">
                    {{ scopeLabel }} · {{ date(period.from) }} – {{ date(period.to) }} · dibaca dari Odoo pukul {{ readAt }} WIB
                </p>

                <div
                    v-if="warnings.length"
                    class="grid gap-2 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-900 dark:bg-amber-950/40"
                >
                    <p class="font-medium text-amber-800 dark:text-amber-300">Angka bulan ini belum final</p>
                    <div v-for="w in warnings" :key="w.key">
                        <p class="font-medium">{{ w.label }}</p>
                        <ul class="list-disc pl-5 text-muted-foreground">
                            <li v-for="item in w.items" :key="item">{{ item }}</li>
                        </ul>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="inline-flex rounded-lg border p-1 text-sm" role="tablist">
                        <button
                            v-for="t in tabs"
                            :key="t.key"
                            type="button"
                            role="tab"
                            :aria-selected="tab === t.key"
                            class="rounded-md px-3 py-1.5 font-medium"
                            :class="tab === t.key ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
                            @click="tab = t.key"
                        >
                            {{ t.label }}
                        </button>
                    </div>
                    <a :href="csv(tab)" class="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted">
                        Unduh CSV {{ tabs.find((t) => t.key === tab)?.csv }}
                    </a>
                </div>

                <ProfitAndLoss v-if="tab === 'laba-rugi'" :pnl="pnl" :scope-label="scopeLabel" />

                <section v-else-if="tab === 'neraca'" class="grid gap-3">
                    <p v-if="!trial.sections.length" class="rounded-xl border p-4 text-sm text-muted-foreground">
                        Belum ada jurnal yang diposting untuk {{ scopeLabel.toLowerCase() }} sampai bulan ini.
                    </p>
                    <template v-else>
                        <p class="text-sm" :class="trial.balanced ? 'text-emerald-700 dark:text-emerald-400' : 'font-medium text-destructive'">
                            <template v-if="trial.balanced"
                                >Seimbang: debit dan kredit bulan ini sama, saldo akhir semua akun berjumlah nol.</template
                            >
                            <template v-else>
                                Tidak seimbang. Biasanya karena satu cabang dipilih sendiri sementara jurnal antarcabang ada di cabang lain; pilih
                                "Semua cabang" untuk memeriksa.
                            </template>
                        </p>
                        <div class="overflow-x-auto rounded-xl border">
                            <table class="w-full text-sm">
                                <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th class="p-3 font-medium">Akun</th>
                                        <th class="p-3 text-right font-medium">Saldo awal</th>
                                        <th class="p-3 text-right font-medium">Debit</th>
                                        <th class="p-3 text-right font-medium">Kredit</th>
                                        <th class="p-3 text-right font-medium">Saldo akhir</th>
                                    </tr>
                                </thead>
                                <tbody v-for="s in trial.sections" :key="s.key" class="border-t">
                                    <tr class="bg-muted/20">
                                        <th colspan="5" class="p-3 text-left font-semibold">{{ s.label }}</th>
                                    </tr>
                                    <tr v-for="r in s.rows" :key="r.code ?? r.name" class="border-t">
                                        <td class="p-3">
                                            <span v-if="r.code" class="mr-2 tabular-nums text-muted-foreground">{{ r.code }}</span
                                            >{{ r.name }}
                                        </td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ balance(r.opening) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(r.debit) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(r.credit) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right font-medium tabular-nums">{{ balance(r.closing) }}</td>
                                    </tr>
                                    <tr class="border-t text-muted-foreground">
                                        <td class="p-3 text-right text-xs">Jumlah {{ s.label.toLowerCase() }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ balance(s.totals.opening) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(s.totals.debit) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(s.totals.credit) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ balance(s.totals.closing) }}</td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t-2 font-semibold">
                                    <tr>
                                        <td class="p-3">Jumlah</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ balance(trial.totals.opening) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(trial.totals.debit) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(trial.totals.credit) }}</td>
                                        <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ balance(trial.totals.closing) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            D = saldo debit, K = saldo kredit. Pendapatan dan beban dihitung sejak awal tahun buku ({{
                                date(period.fiscal_year_start)
                            }}); laba rugi tahun sebelumnya tampil di Ekuitas sampai finance menutup tahun buku di Odoo. CSV berisi satu neraca saldo
                            per cabang, angka kredit bertanda minus.
                        </p>
                    </template>
                </section>

                <section v-else class="grid gap-3">
                    <p class="text-sm text-muted-foreground">
                        PB1 dipungut dari penjualan kasir Odoo
                        <template v-if="pb1.taxes.length">(pajak {{ pb1.taxes.join(', ') }})</template>. Terutang dibaca dari akun
                        {{ pb1.accounts.length ? pb1.accounts.join(', ') : 'hutang PB1 (belum dipasang di pajak)' }}; setoran ke pemda dicatat finance
                        di akun yang sama.
                    </p>
                    <p v-if="!pb1.rows.length" class="rounded-xl border p-4 text-sm text-muted-foreground">
                        Belum ada PB1 untuk {{ scopeLabel.toLowerCase() }} pada bulan ini.
                    </p>
                    <div v-else class="overflow-x-auto rounded-xl border">
                        <table class="w-full text-sm">
                            <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th class="p-3 font-medium">Outlet</th>
                                    <th class="p-3 text-right font-medium">Terutang awal bulan</th>
                                    <th class="p-3 text-right font-medium">Penjualan kena PB1</th>
                                    <th class="p-3 text-right font-medium">PB1 dipungut</th>
                                    <th class="p-3 text-right font-medium">Disetor atau koreksi</th>
                                    <th class="p-3 text-right font-medium">Terutang akhir bulan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in pb1.rows" :key="r.label" class="border-t">
                                    <td class="p-3">{{ r.label }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(r.opening) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(r.base) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(r.collected) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(r.paid) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right font-medium tabular-nums">{{ amount(r.closing) }}</td>
                                </tr>
                            </tbody>
                            <tfoot v-if="pb1.rows.length > 1" class="border-t-2 font-semibold">
                                <tr>
                                    <td class="p-3">Jumlah</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(pb1.totals.opening) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(pb1.totals.base) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(pb1.totals.collected) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(pb1.totals.paid) }}</td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ amount(pb1.totals.closing) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            </template>

            <details class="rounded-xl border p-4 text-sm">
                <summary class="cursor-pointer font-medium">Daftar periksa tutup bulan</summary>
                <ol class="mt-3 list-decimal space-y-1 pl-5 text-muted-foreground">
                    <li v-for="step in closeSteps" :key="step">{{ step }}</li>
                </ol>
                <p class="mt-3 text-muted-foreground">
                    Setelah semuanya selesai, baca ulang halaman ini: peringatan "belum final" harus sudah hilang.
                </p>
            </details>
        </div>
    </AppLayout>
</template>
