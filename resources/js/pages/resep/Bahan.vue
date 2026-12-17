<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

type Ingredient = {
    key: string;
    label: string;
    recipes: number;
    outlets: string[];
    units: string[];
    match: { type: 'product' | 'olahan' | 'ignored'; id: number | null; name: string | null; unit: string | null } | null;
    set: { by: string | null; at: string | null; factor: number | null; factor_unit: string | null } | null;
    suggestion: { id: number; name: string } | null;
};

const props = defineProps<{
    ingredients: Ingredient[];
    products: { id: number; name: string; unit: string }[];
    olahan: string[];
    units: Record<string, string>;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Resep & food cost', href: '/resep' },
    { title: 'Pencocokan bahan', href: '/resep/bahan' },
];
const errors = computed(() => usePage().props.errors as Record<string, string>);
const search = ref('');
const filter = ref<'belum' | 'semua' | 'back_office'>('belum');
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.ingredients.filter(
        (i) =>
            (filter.value === 'semua' || (filter.value === 'belum' ? !i.match : i.set !== null)) &&
            (!q || `${i.label} ${i.match?.name ?? ''} ${i.outlets.join(' ')}`.toLowerCase().includes(q)),
    );
});
const unmatched = computed(() => props.ingredients.filter((i) => !i.match).length);

// One open editor at a time: a product or olahan typed from the list, and the product amount per recipe unit when
// the recipe counts in units the product does not (butir, ikat ...).
const editing = ref<string | null>(null);
const draft = reactive({ choice: '', factor: null as number | null, factor_unit: 'kg' });
const byName = computed(() => new Map(props.products.map((p) => [p.name, p])));
const open = (i: Ingredient) => {
    editing.value = i.key;
    draft.choice = i.match?.type === 'olahan' ? `Olahan: ${i.match.name}` : (i.match?.name ?? i.suggestion?.name ?? '');
    draft.factor = i.set?.factor ?? null;
    draft.factor_unit = i.set?.factor_unit ?? 'kg';
};
const saving = ref<string | null>(null);
const send = (key: string, data: Record<string, unknown>) =>
    router.post(
        '/resep/bahan',
        { key, ...data },
        {
            preserveScroll: true,
            onStart: () => (saving.value = key),
            onFinish: () => (saving.value = null),
            onSuccess: () => (editing.value = null),
        },
    );
const choice = computed(() => {
    if (draft.choice.startsWith('Olahan: ')) return { recipe: draft.choice.slice(8) };
    const product = byName.value.get(draft.choice);
    return product ? { product_id: product.id } : null;
});
const save = (i: Ingredient) => {
    if (!choice.value) return;
    send(i.key, { ...choice.value, ...(choice.value.product_id && draft.factor ? { factor: draft.factor, factor_unit: draft.factor_unit } : {}) });
};
const matchLabel = (i: Ingredient) =>
    i.match?.type === 'ignored' ? 'Tidak dihitung' : i.match?.type === 'olahan' ? `Olahan: ${i.match.name}` : (i.match?.name ?? null);
</script>

<template>
    <Head title="Pencocokan bahan" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div>
                <h1 class="text-xl font-semibold">Pencocokan bahan</h1>
                <p class="max-w-3xl text-sm text-muted-foreground">
                    Setiap nama bahan di file resep dihitung dengan biaya produk Odoo bernama sama, atau dengan resep olahan outlet itu. Nama yang
                    berbeda (mis. "BAWANG BOMBY") dicocokkan di sini sekali untuk semua resep dan outlet. Air, es, dan bahan tanpa biaya bisa ditandai
                    "tidak dihitung". Bila resep memakai satuan yang tidak ada di produk (butir, ikat), isi jumlah produk per satuan itu. Olahan hanya
                    berlaku di outlet yang punya resep olahan itu.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <input
                    v-model="search"
                    type="search"
                    placeholder="Cari bahan, produk, atau outlet"
                    class="h-9 w-72 rounded-md border bg-transparent px-3 text-sm"
                    aria-label="Cari bahan"
                />
                <select v-model="filter" class="h-9 rounded-md border bg-transparent px-2 text-sm" aria-label="Tampilkan">
                    <option value="belum">Belum dicocokkan ({{ unmatched }})</option>
                    <option value="back_office">Dipilih back office</option>
                    <option value="semua">Semua bahan ({{ ingredients.length }})</option>
                </select>
                <span class="text-sm text-muted-foreground">{{ shown.length }} bahan</span>
            </div>
            <p v-if="errors.key || errors.product_id || errors.recipe" class="rounded-md bg-red-50 p-3 text-sm text-red-700">
                {{ errors.key || errors.product_id || errors.recipe }}
            </p>

            <datalist id="pilihan-bahan">
                <option v-for="p in products" :key="p.id" :value="p.name">{{ p.unit }}</option>
                <option v-for="o in olahan" :key="`o-${o}`" :value="`Olahan: ${o}`" />
            </datalist>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="p-3 font-medium">Nama di resep</th>
                            <th class="p-3 font-medium">Dipakai</th>
                            <th class="p-3 font-medium">Dihitung sebagai</th>
                            <th class="p-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="shown.length === 0">
                            <td colspan="4" class="p-6 text-center text-muted-foreground">Tidak ada bahan di sini.</td>
                        </tr>
                        <tr v-for="i in shown" :key="i.key" class="border-t align-top">
                            <td class="p-3">
                                <span class="font-medium">{{ i.label }}</span>
                                <span v-if="i.units.length" class="ml-1 text-xs text-muted-foreground">{{ i.units.join(', ') }}</span>
                            </td>
                            <td class="p-3 text-xs text-muted-foreground">{{ i.recipes }} resep · {{ i.outlets.join(', ') }}</td>
                            <td class="p-3">
                                <form v-if="editing === i.key" class="grid gap-2" @submit.prevent="save(i)">
                                    <input
                                        v-model="draft.choice"
                                        list="pilihan-bahan"
                                        placeholder="Ketik nama produk Odoo atau olahan"
                                        class="h-9 w-full min-w-56 rounded-md border bg-transparent px-2"
                                        aria-label="Produk atau olahan"
                                    />
                                    <span v-if="draft.choice && !choice" class="text-xs text-amber-700">Pilih dari daftar.</span>
                                    <span
                                        v-if="choice && 'product_id' in choice"
                                        class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
                                    >
                                        1 {{ i.units[0] ?? 'satuan resep' }} =
                                        <input
                                            v-model.number="draft.factor"
                                            type="number"
                                            min="0"
                                            step="any"
                                            placeholder="bila beda satuan"
                                            class="h-8 w-32 rounded-md border bg-transparent px-2"
                                            aria-label="Jumlah produk per satuan resep"
                                        />
                                        <select v-model="draft.factor_unit" class="h-8 rounded-md border bg-transparent px-1" aria-label="Satuan">
                                            <option v-for="(label, key) in units" :key="key" :value="key">{{ label }}</option>
                                        </select>
                                    </span>
                                    <span class="flex gap-2">
                                        <button
                                            type="submit"
                                            class="h-8 rounded-md bg-primary px-3 text-xs font-medium text-primary-foreground disabled:opacity-50"
                                            :disabled="!choice || saving === i.key"
                                        >
                                            Simpan
                                        </button>
                                        <button type="button" class="h-8 rounded-md border px-3 text-xs" @click="editing = null">Batal</button>
                                    </span>
                                </form>
                                <template v-else>
                                    <span v-if="matchLabel(i)">{{ matchLabel(i) }}</span>
                                    <span v-if="i.match?.unit" class="ml-1 text-xs text-muted-foreground">{{ i.match.unit }}</span>
                                    <span v-if="i.set?.factor" class="ml-1 text-xs text-muted-foreground">
                                        · 1 {{ i.units[0] ?? 'satuan' }} = {{ i.set.factor }} {{ i.set.factor_unit }}
                                    </span>
                                    <span v-if="!i.match" class="text-amber-700">Belum dicocokkan</span>
                                    <p v-if="!i.match && i.suggestion" class="text-xs text-muted-foreground">Mungkin: {{ i.suggestion.name }}</p>
                                    <p v-if="i.set" class="text-xs text-muted-foreground">Dipilih {{ i.set.by }}, {{ i.set.at }}</p>
                                    <p v-else-if="i.match" class="text-xs text-muted-foreground">Otomatis (nama sama)</p>
                                </template>
                            </td>
                            <td class="whitespace-nowrap p-3 text-right">
                                <span v-if="editing !== i.key" class="flex justify-end gap-2">
                                    <button
                                        v-if="!i.match && i.suggestion"
                                        type="button"
                                        class="h-8 rounded-md border px-3 text-xs hover:bg-muted"
                                        :disabled="saving === i.key"
                                        @click="send(i.key, { product_id: i.suggestion.id })"
                                    >
                                        Pakai saran
                                    </button>
                                    <button type="button" class="h-8 rounded-md border px-3 text-xs hover:bg-muted" @click="open(i)">Pilih</button>
                                    <button
                                        v-if="i.match?.type !== 'ignored'"
                                        type="button"
                                        class="h-8 rounded-md border px-3 text-xs hover:bg-muted"
                                        :disabled="saving === i.key"
                                        @click="send(i.key, { ignored: true })"
                                    >
                                        Tidak dihitung
                                    </button>
                                    <button
                                        v-if="i.set"
                                        type="button"
                                        class="h-8 rounded-md px-3 text-xs text-muted-foreground hover:underline"
                                        :disabled="saving === i.key"
                                        @click="send(i.key, {})"
                                    >
                                        Kembali otomatis
                                    </button>
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
