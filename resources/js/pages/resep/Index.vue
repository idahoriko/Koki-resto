<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Output = { id: number; name: string; unit: string; hpp: number | null; outlet_cost: number };
type Row = {
    id: number;
    name: string;
    sheet: string;
    variant: string | null;
    kind: 'menu' | 'olahan' | 'produksi';
    active: boolean;
    menu: string | null;
    hpp: number;
    per_unit: number | null;
    yield: string;
    yield_estimated: boolean;
    price: number | null;
    food_cost_pct: number | null;
    complete: boolean;
    issues: number;
    warnings: number;
    output: Output | null;
};

const props = defineProps<{
    outlets: { id: number; name: string; recipes: number }[];
    centralKitchen: number;
    scope: string;
    scopeName: string;
    summary: { recipes: number; complete: number; average_food_cost: number | null; unmatched: number };
    recipes: Row[];
    kinds: Record<string, string>;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Resep & food cost', href: '/resep' }];
const central = computed(() => props.scope === 'pusat');
const search = ref('');
const onlyIncomplete = ref(false);
const showOld = ref(false);
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.recipes.filter(
        (r) =>
            (showOld.value || r.active) &&
            (!onlyIncomplete.value || !r.complete) &&
            (!q || `${r.name} ${r.menu ?? ''} ${r.sheet}`.toLowerCase().includes(q)),
    );
});
const sheets = computed(() => {
    const groups = new Map<string, Row[]>();
    for (const r of shown.value) groups.set(r.sheet, [...(groups.get(r.sheet) ?? []), r]);
    return [...groups.entries()];
});
const oldCount = computed(() => props.recipes.filter((r) => !r.active).length);

const rp = (n: number | null) => (n === null ? '–' : `Rp${Math.round(n).toLocaleString('id-ID')}`);
const pct = (n: number | null) => (n === null ? '–' : `${n.toLocaleString('id-ID')}%`);
// Food cost of a dish: up to 35% is healthy for a steakhouse, above 40% needs a look at portion or price.
const pctClass = (n: number | null) =>
    n === null ? 'text-muted-foreground' : n > 40 ? 'font-medium text-red-600' : n > 35 ? 'text-amber-600' : 'text-emerald-700';
const go = (scope: string) => router.get('/resep', { outlet: scope }, { preserveScroll: true });
</script>

<template>
    <Head title="Resep & food cost" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Resep & food cost</h1>
                    <p class="max-w-3xl text-sm text-muted-foreground">
                        HPP setiap resep standar dari biaya bahan di Odoo (biaya rata-rata per perusahaan outlet; dapur pusat memakai biaya kantor
                        pusat), dibanding harga menu sebelum pajak. Saus dan olahan outlet dihitung dari resepnya sendiri. Resep belum ditulis ke
                        Odoo.
                    </p>
                </div>
                <Link href="/resep/bahan" class="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted">
                    Pencocokan bahan
                    <span v-if="summary.unmatched" class="ml-2 rounded-full bg-amber-100 px-2 text-xs text-amber-800"
                        >{{ summary.unmatched }} belum</span
                    >
                </Link>
            </div>

            <div class="flex flex-wrap gap-2" role="tablist" aria-label="Outlet">
                <button
                    v-for="o in outlets"
                    :key="o.id"
                    type="button"
                    role="tab"
                    :aria-selected="scope === String(o.id)"
                    class="rounded-full border px-3 py-1 text-sm"
                    :class="scope === String(o.id) ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'"
                    @click="go(String(o.id))"
                >
                    {{ o.name }} <span class="opacity-70">{{ o.recipes }}</span>
                </button>
                <button
                    type="button"
                    role="tab"
                    :aria-selected="central"
                    class="rounded-full border px-3 py-1 text-sm"
                    :class="central ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'"
                    @click="go('pusat')"
                >
                    Dapur pusat <span class="opacity-70">{{ centralKitchen }}</span>
                </button>
            </div>

            <div v-if="recipes.length === 0" class="rounded-xl border p-6 text-sm text-muted-foreground">
                Belum ada resep untuk {{ scopeName }}. Resep diimpor dari Excel standar resep dengan <code>php artisan koki:impor-resep</code>.
            </div>

            <template v-else>
                <div class="grid gap-3 sm:grid-cols-4">
                    <div class="rounded-xl border p-4">
                        <p class="text-xs text-muted-foreground">Resep dipakai</p>
                        <p class="text-2xl font-semibold tabular-nums">{{ summary.recipes }}</p>
                    </div>
                    <div class="rounded-xl border p-4">
                        <p class="text-xs text-muted-foreground">Lengkap (semua bahan terhitung)</p>
                        <p class="text-2xl font-semibold tabular-nums">
                            {{ summary.complete }} <span class="text-sm font-normal">dari {{ summary.recipes }}</span>
                        </p>
                    </div>
                    <div class="rounded-xl border p-4">
                        <p class="text-xs text-muted-foreground">{{ central ? 'Produk dapur pusat' : 'Rata-rata food cost menu' }}</p>
                        <p v-if="central" class="text-2xl font-semibold tabular-nums">{{ recipes.filter((r) => r.output).length }}</p>
                        <p v-else class="text-2xl font-semibold tabular-nums" :class="pctClass(summary.average_food_cost)">
                            {{ pct(summary.average_food_cost) }}
                        </p>
                    </div>
                    <Link href="/resep/bahan" class="rounded-xl border p-4 hover:bg-muted">
                        <p class="text-xs text-muted-foreground">Bahan belum dicocokkan</p>
                        <p class="text-2xl font-semibold tabular-nums" :class="summary.unmatched ? 'text-amber-600' : ''">{{ summary.unmatched }}</p>
                    </Link>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <input
                        v-model="search"
                        type="search"
                        placeholder="Cari resep atau menu"
                        class="h-9 w-72 rounded-md border bg-transparent px-3 text-sm"
                        aria-label="Cari resep"
                    />
                    <label class="flex items-center gap-2 text-sm"
                        ><input v-model="onlyIncomplete" type="checkbox" class="size-4" /> Hanya yang belum lengkap</label
                    >
                    <label v-if="oldCount" class="flex items-center gap-2 text-sm">
                        <input v-model="showOld" type="checkbox" class="size-4" /> Tampilkan versi lama ({{ oldCount }})
                    </label>
                    <span class="text-sm text-muted-foreground">{{ shown.length }} resep</span>
                </div>

                <div v-for="[sheet, rows] in sheets" :key="sheet" class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="p-3 font-medium">{{ sheet }}</th>
                                <th class="p-3 font-medium">Hasil</th>
                                <th class="p-3 text-right font-medium">HPP</th>
                                <template v-if="central">
                                    <th class="p-3 text-right font-medium">HPP per satuan produk</th>
                                    <th class="p-3 text-right font-medium">Biaya di outlet</th>
                                </template>
                                <template v-else>
                                    <th class="p-3 text-right font-medium">Harga menu</th>
                                    <th class="p-3 text-right font-medium">Food cost</th>
                                </template>
                                <th class="p-3 font-medium">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.id" class="border-t hover:bg-muted/30" :class="r.active ? '' : 'text-muted-foreground'">
                                <td class="p-3">
                                    <Link :href="`/resep/${r.id}`" class="font-medium hover:underline">{{ r.name }}</Link>
                                    <div class="mt-0.5 flex flex-wrap gap-x-2 text-xs text-muted-foreground">
                                        <span v-if="r.kind !== 'menu' && !central">{{ kinds[r.kind] }}</span>
                                        <span v-if="r.variant">{{ r.variant }}{{ r.active ? '' : ' (tidak dipakai)' }}</span>
                                        <span v-if="r.menu">Menu: {{ r.menu }}</span>
                                        <span v-if="r.output">Produk: {{ r.output.name }}</span>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap p-3 tabular-nums" :class="r.yield_estimated ? 'text-amber-600' : ''">
                                    {{ r.yield }}<span v-if="r.yield_estimated" title="Hasil belum diisi: perkiraan dari jumlah bahan">*</span>
                                </td>
                                <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(r.hpp) }}</td>
                                <template v-if="central">
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">
                                        <template v-if="r.output">{{ rp(r.output.hpp) }} / {{ r.output.unit }}</template>
                                        <template v-else>{{ rp(r.per_unit) }}</template>
                                    </td>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">
                                        <template v-if="r.output">{{ rp(r.output.outlet_cost) }} / {{ r.output.unit }}</template>
                                        <span v-else class="text-xs text-muted-foreground">tidak ada produk bernama sama</span>
                                    </td>
                                </template>
                                <template v-else>
                                    <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rp(r.price) }}</td>
                                    <td
                                        class="whitespace-nowrap p-3 text-right tabular-nums"
                                        :class="r.complete ? pctClass(r.food_cost_pct) : 'text-muted-foreground'"
                                    >
                                        {{ r.complete ? pct(r.food_cost_pct) : '–' }}
                                    </td>
                                </template>
                                <td class="whitespace-nowrap p-3 text-xs">
                                    <span v-if="!r.complete" class="rounded-full bg-amber-100 px-2 py-0.5 text-amber-800"
                                        >{{ r.issues }} bahan belum terhitung</span
                                    >
                                    <span v-else-if="r.warnings" class="text-muted-foreground">Lengkap · {{ r.warnings }} catatan</span>
                                    <span v-else class="text-emerald-700">Lengkap</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-muted-foreground">
                    * Hasil olahan belum diisi di resep, jadi diperkirakan dari jumlah bahannya (gram dan mililiter dihitung sama). Isi hasil
                    sebenarnya di halaman resep. Food cost hanya untuk resep yang semua bahannya terhitung, dibanding harga menu dengan pilihan yang
                    tertulis di resep.
                </p>
            </template>
        </div>
    </AppLayout>
</template>
