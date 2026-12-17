<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

type Line = {
    id: number;
    name: string;
    qty: number | null;
    unit: string | null;
    section: string | null;
    note: string | null;
    source: 'product' | 'olahan' | 'ignored' | 'missing';
    target: string | null;
    target_qty: number | null;
    target_unit: string | null;
    unit_cost: number | null;
    cost: number;
    issue: string | null;
    warning: string | null;
    matched_by: 'otomatis' | 'back_office';
};
type Cost = {
    total: number;
    yield_label: string;
    yield_estimated: boolean;
    per_unit: number | null;
    complete: boolean;
    warnings: string[];
    lines: Line[];
    price: number | null;
    food_cost_pct: number | null;
    output: { name: string; unit: string; hpp: number | null; outlet_cost: number } | null;
};
type OptionGroup = { id: number; name: string; values: { id: number; name: string; price_extra?: number }[] };
type MenuItem = { id: number; name: string; price: number; options: OptionGroup[] };

const props = defineProps<{
    recipe: {
        id: number;
        name: string;
        sheet: string;
        variant: string | null;
        note: string | null;
        kind: string;
        active: boolean;
        yield_qty: number | null;
        yield_unit: string | null;
        menu_item_id: number | null;
        menu_options: number[];
        source_file: string | null;
        outlet: { id: number; name: string } | null;
        reviewed: string | null;
        cost: Cost;
    };
    menuItems: MenuItem[];
    kinds: Record<string, string>;
    units: Record<string, string>;
}>();

const scope = computed(() => (props.recipe.outlet ? String(props.recipe.outlet.id) : 'pusat'));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: 'Resep & food cost', href: `/resep?outlet=${scope.value}` },
    { title: props.recipe.name, href: `/resep/${props.recipe.id}` },
]);
const flash = computed(() => (usePage().props.flash as { success?: string } | undefined)?.success);

const form = useForm({
    kind: props.recipe.kind,
    active: props.recipe.active,
    menu_item_id: props.recipe.menu_item_id,
    menu_options: [...props.recipe.menu_options],
    yield_qty: props.recipe.yield_qty,
    yield_unit: props.recipe.yield_unit ?? 'porsi',
});
const menu = computed(() => props.menuItems.find((m) => m.id === form.menu_item_id) ?? null);
// A different menu has different choices: drop the ones it does not have.
watch(
    () => form.menu_item_id,
    () => {
        const known = new Set(menu.value?.options.flatMap((g) => g.values.map((v) => v.id)) ?? []);
        form.menu_options = form.menu_options.filter((id) => known.has(id));
    },
);
const choose = (group: OptionGroup, id: number | null) => {
    const others = new Set(group.values.map((v) => v.id));
    form.menu_options = [...form.menu_options.filter((v) => !others.has(v)), ...(id ? [id] : [])];
};
const chosen = (group: OptionGroup) => group.values.find((v) => form.menu_options.includes(v.id))?.id ?? null;
const save = () =>
    form
        .transform((d) => ({ ...d, yield_qty: d.yield_qty || null, yield_unit: d.yield_qty ? d.yield_unit : null }))
        .post(`/resep/${props.recipe.id}`, { preserveScroll: true });

const rp = (n: number | null) => (n === null ? '–' : `Rp${Math.round(n).toLocaleString('id-ID')}`);
const qty = (n: number | null) => (n === null ? '–' : n.toLocaleString('id-ID', { maximumFractionDigits: 4 }));
const sourceLabel: Record<Line['source'], string> = {
    product: 'Produk Odoo',
    olahan: 'Olahan',
    ignored: 'Tidak dihitung',
    missing: 'Belum dicocokkan',
};
const sections = computed(() => {
    const groups: [string | null, Line[]][] = [];
    for (const l of props.recipe.cost.lines) {
        const last = groups[groups.length - 1];
        if (last && last[0] === l.section) last[1].push(l);
        else groups.push([l.section, [l]]);
    }
    return groups;
});
const central = computed(() => props.recipe.kind === 'produksi');
</script>

<template>
    <Head :title="recipe.name" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ recipe.outlet?.name ?? 'Dapur pusat' }} · {{ recipe.sheet }}<template v-if="recipe.variant"> · {{ recipe.variant }}</template>
                </p>
                <h1 class="text-xl font-semibold">{{ recipe.name }}</h1>
                <p v-if="recipe.note" class="mt-1 text-sm text-muted-foreground">Catatan di file: {{ recipe.note }}</p>
            </div>

            <p v-if="flash" class="rounded-md bg-emerald-50 p-3 text-sm text-emerald-800">{{ flash }}</p>

            <div class="grid gap-3 sm:grid-cols-4">
                <div class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">HPP satu resep</p>
                    <p class="text-2xl font-semibold tabular-nums">{{ rp(recipe.cost.total) }}</p>
                </div>
                <div class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">Hasil</p>
                    <p class="text-2xl font-semibold tabular-nums" :class="recipe.cost.yield_estimated ? 'text-amber-600' : ''">
                        {{ recipe.cost.yield_label }}
                    </p>
                    <p v-if="recipe.cost.yield_estimated" class="text-xs text-amber-700">perkiraan dari jumlah bahan</p>
                </div>
                <div class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">
                        {{ central && recipe.cost.output ? `HPP per ${recipe.cost.output.unit}` : 'HPP per satuan hasil' }}
                    </p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{ rp(central && recipe.cost.output ? recipe.cost.output.hpp : recipe.cost.per_unit) }}
                    </p>
                    <p v-if="central && recipe.cost.output" class="text-xs text-muted-foreground">
                        outlet membayar {{ rp(recipe.cost.output.outlet_cost) }} / {{ recipe.cost.output.unit }} ({{ recipe.cost.output.name }})
                    </p>
                </div>
                <div v-if="!central" class="rounded-xl border p-4">
                    <p class="text-xs text-muted-foreground">Food cost (harga {{ rp(recipe.cost.price) }})</p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{
                            recipe.cost.complete && recipe.cost.food_cost_pct !== null ? `${recipe.cost.food_cost_pct.toLocaleString('id-ID')}%` : '–'
                        }}
                    </p>
                    <p v-if="!recipe.cost.complete" class="text-xs text-amber-700">menunggu semua bahan terhitung</p>
                </div>
            </div>

            <ul v-if="recipe.cost.warnings.length" class="grid gap-1 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <li v-for="w in recipe.cost.warnings" :key="w">{{ w }}</li>
            </ul>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="p-3 font-medium">Bahan di resep</th>
                            <th class="p-3 text-right font-medium">Jumlah</th>
                            <th class="p-3 font-medium">Dihitung sebagai</th>
                            <th class="p-3 text-right font-medium">Jumlah produk</th>
                            <th class="p-3 text-right font-medium">Biaya per satuan</th>
                            <th class="p-3 text-right font-medium">Biaya</th>
                        </tr>
                    </thead>
                    <tbody v-for="[section, lines] in sections" :key="section ?? 'tanpa'">
                        <tr v-if="section" class="border-t bg-muted/20">
                            <td colspan="6" class="px-3 py-1.5 text-xs font-medium text-muted-foreground">{{ section }}</td>
                        </tr>
                        <tr v-for="l in lines" :key="l.id" class="border-t align-top">
                            <td class="p-3">
                                {{ l.name }}
                                <p v-if="l.note" class="text-xs text-muted-foreground">{{ l.note }}</p>
                            </td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ qty(l.qty) }} {{ l.unit }}</td>
                            <td class="p-3">
                                <span v-if="l.target">{{ l.target }}</span>
                                <span class="block text-xs" :class="l.source === 'missing' ? 'text-amber-700' : 'text-muted-foreground'">
                                    {{ sourceLabel[l.source]
                                    }}{{ l.matched_by === 'back_office' && l.source !== 'missing' ? ' · dipilih back office' : '' }}
                                </span>
                                <p v-if="l.issue" class="text-xs text-red-600">{{ l.issue }}</p>
                                <p v-else-if="l.warning" class="text-xs text-amber-700">{{ l.warning }}</p>
                            </td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">
                                <template v-if="l.target_qty !== null">{{ qty(l.target_qty) }} {{ l.target_unit }}</template>
                            </td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">
                                <template v-if="l.unit_cost !== null"
                                    >{{ rp(l.unit_cost) }}<span v-if="l.target_unit"> / {{ l.target_unit }}</span></template
                                >
                            </td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ l.source === 'ignored' ? '–' : rp(l.cost) }}</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="border-t font-medium">
                            <td colspan="5" class="p-3">HPP satu resep</td>
                            <td class="p-3 text-right tabular-nums">{{ rp(recipe.cost.total) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="-mt-3 text-sm text-muted-foreground">
                Bahan yang salah atau belum cocok diubah di <Link href="/resep/bahan" class="underline">Pencocokan bahan</Link> (berlaku untuk semua
                resep yang memakai nama bahan itu).
            </p>

            <form class="grid gap-4 rounded-xl border p-4" @submit.prevent="save">
                <div>
                    <h2 class="font-medium">Pengaturan resep</h2>
                    <p class="text-sm text-muted-foreground">
                        Disimpan di aplikasi dan tidak ditimpa saat file resep diimpor ulang (isi bahan tetap mengikuti file).
                        <template v-if="recipe.reviewed"> Terakhir diubah {{ recipe.reviewed }}.</template>
                    </p>
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <label class="grid gap-1 text-sm">
                        Jenis
                        <select v-model="form.kind" class="h-9 rounded-md border bg-transparent px-2">
                            <option v-for="(label, key) in kinds" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">
                        Hasil satu resep
                        <span class="flex gap-2">
                            <input
                                v-model.number="form.yield_qty"
                                type="number"
                                min="0"
                                step="any"
                                :placeholder="recipe.kind === 'menu' ? '1' : 'belum diisi'"
                                class="h-9 w-28 rounded-md border bg-transparent px-2"
                            />
                            <select v-model="form.yield_unit" class="h-9 rounded-md border bg-transparent px-2" aria-label="Satuan hasil">
                                <option v-for="(label, key) in units" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </span>
                        <span v-if="form.errors.yield_qty || form.errors.yield_unit" class="text-xs text-red-600">{{
                            form.errors.yield_qty || form.errors.yield_unit
                        }}</span>
                    </label>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm">
                        <input v-model="form.active" type="checkbox" class="size-4" /> Resep dipakai
                        <span v-if="recipe.variant" class="text-muted-foreground">({{ recipe.variant }})</span>
                    </label>
                </div>
                <div v-if="!central" class="grid gap-3">
                    <label class="grid gap-1 text-sm sm:max-w-md">
                        Menu di kasir
                        <select v-model="form.menu_item_id" class="h-9 rounded-md border bg-transparent px-2">
                            <option :value="null">Tidak dijual sebagai menu</option>
                            <option v-for="m in menuItems" :key="m.id" :value="m.id">{{ m.name }} · {{ rp(m.price) }}</option>
                        </select>
                        <span v-if="form.errors.menu_item_id" class="text-xs text-red-600">{{ form.errors.menu_item_id }}</span>
                    </label>
                    <div v-if="menu?.options.length" class="grid gap-3 sm:grid-cols-3">
                        <label v-for="g in menu.options" :key="g.id" class="grid gap-1 text-sm">
                            {{ g.name }}
                            <select
                                :value="chosen(g)"
                                class="h-9 rounded-md border bg-transparent px-2"
                                @change="choose(g, Number(($event.target as HTMLSelectElement).value) || null)"
                            >
                                <option :value="null">Semua / tidak berpengaruh</option>
                                <option v-for="v in g.values" :key="v.id" :value="v.id">
                                    {{ v.name }}{{ v.price_extra ? ` (+${rp(v.price_extra)})` : '' }}
                                </option>
                            </select>
                        </label>
                    </div>
                    <span v-if="form.errors.menu_options" class="text-xs text-red-600">{{ form.errors.menu_options }}</span>
                    <p class="text-xs text-muted-foreground">
                        Pilihan menentukan harga pembanding (harga menu + tambahan pilihan, sebelum pajak). Nanti dipakai juga untuk resep di Odoo:
                        bahan saus hanya terpotong bila tamu memilih saus itu.
                    </p>
                </div>
                <div>
                    <button
                        type="submit"
                        class="h-9 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground disabled:opacity-50"
                        :disabled="form.processing"
                    >
                        Simpan
                    </button>
                </div>
            </form>
            <p v-if="recipe.source_file" class="text-xs text-muted-foreground">Sumber: {{ recipe.source_file }}</p>
        </div>
    </AppLayout>
</template>
