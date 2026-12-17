<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

export type PnlRow = {
    key: string;
    label: string;
    kind: 'group' | 'line' | 'total' | 'profit';
    group: string | null;
    values: number[];
    pcts: (number | null)[];
};
export type Pnl = {
    columns: { key: string; label: string }[];
    compare: boolean;
    rows: PnlRow[];
    kpis: { key: string; label: string; value: number; pct: number | null }[];
    operations: {
        outlet: string;
        waste_app: number;
        waste_odoo: number;
        count_app: number;
        count_odoo: number;
        cancelled: number;
        cancelled_after_kitchen: number;
    }[];
};

const props = defineProps<{ pnl: Pnl; scopeLabel: string }>();

const rp = (n: number) => (Math.round(n) === 0 ? '–' : (n < 0 ? '−' : '') + Math.round(Math.abs(n)).toLocaleString('id-ID'));
const rupiah = (n: number) => `${n < 0 ? '−' : ''}Rp${Math.round(Math.abs(n)).toLocaleString('id-ID')}`;
const pct = (n: number | null) => (n === null ? '' : `${n.toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`);
// No % beside an empty figure.
const rowPct = (r: PnlRow, i: number) => (Math.round(r.values[i]) === 0 ? '' : pct(r.pcts[i]));
const hasFigures = computed(() => props.pnl.rows.some((r) => r.kind === 'line'));
const current = computed(() => (props.pnl.compare ? props.pnl.columns[0].label : 'Jumlah semua cabang'));
const change = (r: PnlRow) => r.values[0] - r.values[1];
// A rise in sales or profit is good; a rise in a cost is not.
const changeClass = (r: PnlRow) => {
    const d = change(r);
    if (Math.round(d) === 0 || r.kind === 'group') return 'text-muted-foreground';
    const good = r.group === 'penjualan' || r.kind === 'profit' ? d > 0 : d < 0;
    return good ? 'text-emerald-700 dark:text-emerald-400' : 'text-destructive';
};
const rowClass = (r: PnlRow) =>
    ({
        group: 'bg-muted/30 font-semibold',
        line: '',
        total: 'font-medium',
        profit: 'border-t-2 bg-muted/50 font-semibold',
    })[r.kind];
// The row names stay in view while the outlets scroll sideways.
const labelClass = (r: PnlRow) => [r.kind === 'line' ? 'pl-6' : '', r.kind === 'group' || r.kind === 'profit' ? 'bg-muted' : 'bg-background'];
</script>

<template>
    <section class="grid gap-4">
        <p v-if="!hasFigures" class="rounded-xl border p-4 text-sm text-muted-foreground">
            Belum ada jurnal pendapatan atau beban yang diposting untuk {{ scopeLabel.toLowerCase() }} pada bulan ini.
        </p>

        <template v-else>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <div v-for="k in pnl.kpis" :key="k.key" class="rounded-lg bg-muted/40 p-3">
                    <p class="text-xs text-muted-foreground">{{ k.label }}</p>
                    <p class="text-xl font-semibold tabular-nums">
                        <template v-if="k.key === 'penjualan' || k.key === 'laba_operasional'">{{ rupiah(k.value) }}</template>
                        <template v-else>{{ pct(k.pct) || '–' }}</template>
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        <template v-if="k.key === 'laba_operasional'">{{ pct(k.pct) }} dari penjualan · </template>
                        <template v-else-if="k.key !== 'penjualan'">{{ rupiah(k.value) }} · </template>{{ current }}
                    </p>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-xs text-muted-foreground">
                        <tr>
                            <th class="sticky left-0 z-10 bg-muted p-3 text-left font-medium"></th>
                            <template v-for="c in pnl.columns" :key="c.key">
                                <th class="whitespace-nowrap p-3 text-right font-medium">{{ c.label }}</th>
                                <th v-if="pnl.compare" class="p-3 text-right font-medium">%</th>
                            </template>
                            <th v-if="pnl.compare" class="p-3 text-right font-medium">Perubahan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in pnl.rows" :key="r.key" class="border-t" :class="rowClass(r)">
                            <td class="sticky left-0 z-10 min-w-52 p-3" :class="labelClass(r)">{{ r.label }}</td>
                            <template v-if="r.kind === 'group'">
                                <td :colspan="pnl.columns.length * (pnl.compare ? 2 : 1) + (pnl.compare ? 1 : 0)"></td>
                            </template>
                            <template v-else>
                                <template v-for="(v, i) in r.values" :key="i">
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">
                                        {{ rp(v) }}
                                        <span v-if="!pnl.compare && rowPct(r, i)" class="block text-xs font-normal text-muted-foreground">{{
                                            rowPct(r, i)
                                        }}</span>
                                    </td>
                                    <td v-if="pnl.compare" class="whitespace-nowrap p-3 text-right text-xs tabular-nums text-muted-foreground">
                                        {{ rowPct(r, i) }}
                                    </td>
                                </template>
                                <td v-if="pnl.compare" class="whitespace-nowrap p-3 text-right tabular-nums" :class="changeClass(r)">
                                    {{ Math.round(change(r)) > 0 ? '+' : '' }}{{ rp(change(r)) }}
                                </td>
                            </template>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-muted-foreground">
                Biaya ditulis positif; biaya negatif berarti pendapatan atau koreksi yang mengurangi biaya. % dihitung dari penjualan bersih. Laba
                operasional outlet = laba outlet sebelum biaya kantor pusat; biaya kantor pusat tercatat di PT Koki
                <template v-if="!pnl.compare">(kolom kantor pusat), dan kolom Jumlah sudah dikurangi biaya kantor pusat</template>. Setiap akun Odoo
                masuk ke satu baris:
                <Link href="/keuangan/akun" class="font-medium text-foreground underline underline-offset-2">atur pemetaan akun</Link>.
            </p>
        </template>

        <div v-if="pnl.operations.length" class="grid gap-2">
            <h2 class="text-base font-semibold">Dicatat di aplikasi bulan ini</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="p-3 font-medium">Outlet</th>
                            <th class="p-3 text-right font-medium">Waste (aplikasi)</th>
                            <th class="p-3 text-right font-medium">Waste di jurnal Odoo</th>
                            <th class="p-3 text-right font-medium">Selisih hitung stok (aplikasi)</th>
                            <th class="p-3 text-right font-medium">Selisih di jurnal Odoo</th>
                            <th class="p-3 text-right font-medium">Pembatalan</th>
                            <th class="p-3 text-right font-medium">Batal setelah masuk dapur</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="o in pnl.operations" :key="o.outlet" class="border-t">
                            <td class="p-3">{{ o.outlet }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(o.waste_app) }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(o.waste_odoo) }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(o.count_app) }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(o.count_odoo) }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(o.cancelled) }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(o.cancelled_after_kitchen) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-muted-foreground">
                Waste menurut waktu dicatat staf (tanpa yang ditolak), selisih hitung stok dari hitungan yang sudah disetujui (kurang = positif,
                seperti biaya). Odoo baru menjurnal waste dan selisih hitung stok untuk outlet dengan persediaan perpetual; di outlet lain angkanya
                hanya ada di aplikasi. Pembatalan = nilai penjualan yang batal (bukan biaya); yang batal setelah masuk dapur mungkin sudah dimasak.
            </p>
        </div>
    </section>
</template>
