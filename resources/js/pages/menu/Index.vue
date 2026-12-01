<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

type Station = 'dapur' | 'bar';
type Item = {
    id: number;
    name: string;
    display_price: number;
    active: boolean;
    options: { name: string; values: { name: string; extra: number }[] }[];
};
type Category = { id: number; name: string; station: Station; items: Item[] };

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: { id: number; name: string; linked: boolean; tax_included: boolean } | null;
    categories: Category[];
    lastSync: { at: string; warnings: string[] } | null;
    canManage: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Menu', href: '/menu' }];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);
const rupiah = (n: number) => 'Rp ' + n.toLocaleString('id-ID');
const shown = computed(() => props.categories.filter((c) => c.items.length));
const empty = computed(() => props.categories.filter((c) => !c.items.length));

const pickOutlet = (e: Event) => router.get('/menu', { outlet: (e.target as HTMLSelectElement).value }, { preserveScroll: true });
const setStation = (c: Category, station: Station) => {
    if (c.station !== station) router.patch(route('menu.station', c.id), { station }, { preserveScroll: true });
};
const sync = () => router.post(route('menu.sync'), {}, { preserveScroll: true });
const optionText = (i: Item) =>
    i.options.map((o) => `${o.name}: ${o.values.map((v) => (v.extra ? `${v.name} (+${rupiah(v.extra)})` : v.name)).join(', ')}`).join(' · ');
</script>

<template>
    <Head title="Menu" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-4xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Menu</h1>
                    <p class="text-sm text-muted-foreground">
                        Disalin dari kasir restoran Odoo tiap 15 menit. Menu, harga, dan pilihan diubah di Odoo; di sini pilih layar yang menyiapkan
                        tiap kategori.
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
                    <Button v-if="canManage" variant="outline" @click="sync">Sinkron dari Odoo</Button>
                </div>
            </div>

            <p v-if="notice" class="text-sm">{{ notice }}</p>

            <div class="text-sm text-muted-foreground">
                <template v-if="lastSync">Sinkron terakhir {{ lastSync.at }}.</template>
                <template v-else>Belum pernah disinkron.</template>
                <template v-if="outlet?.linked"> Harga tampil {{ outlet.tax_included ? 'sudah' : 'belum' }} termasuk pajak, sesuai kasir.</template>
                <ul v-if="lastSync?.warnings.length" class="mt-2 list-disc space-y-0.5 pl-5 text-amber-700 dark:text-amber-400">
                    <li v-for="w in lastSync.warnings" :key="w">{{ w }}</li>
                </ul>
            </div>

            <p v-if="outlet && !outlet.linked" class="rounded-xl border p-4 text-sm">
                {{ outlet.name }} belum punya kasir mode restoran di Odoo, jadi belum ada menu dan meja.
            </p>

            <section v-for="c in shown" :key="c.id" class="rounded-xl border">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                    <h2 class="font-medium">{{ c.name }}</h2>
                    <div class="flex items-center gap-2 text-sm">
                        <span class="text-muted-foreground">Disiapkan di</span>
                        <div class="inline-flex overflow-hidden rounded-md border" role="group" :aria-label="`Layar untuk ${c.name}`">
                            <button
                                v-for="s in ['dapur', 'bar'] as Station[]"
                                :key="s"
                                type="button"
                                class="px-3 py-1 capitalize"
                                :class="c.station === s ? 'bg-[#E04E1B] text-white' : 'hover:bg-muted'"
                                :aria-pressed="c.station === s"
                                :disabled="!canManage"
                                @click="setStation(c, s)"
                            >
                                {{ s }}
                            </button>
                        </div>
                    </div>
                </header>
                <ul class="divide-y">
                    <li v-for="i in c.items" :key="i.id" class="flex gap-3 px-4 py-3" :class="{ 'opacity-50': !i.active }">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">
                                {{ i.name }}
                                <span v-if="!i.active" class="ml-1 text-xs font-normal text-muted-foreground">tidak tampil (hilang dari Odoo)</span>
                            </p>
                            <p v-if="i.options.length" class="text-sm text-muted-foreground">{{ optionText(i) }}</p>
                        </div>
                        <p class="whitespace-nowrap tabular-nums">{{ rupiah(i.display_price) }}</p>
                    </li>
                </ul>
            </section>

            <p v-if="outlet?.linked && !shown.length" class="text-sm text-muted-foreground">Belum ada menu untuk {{ outlet.name }}.</p>
            <p v-if="empty.length && shown.length" class="text-sm text-muted-foreground">
                Kategori tanpa menu di outlet ini: {{ empty.map((c) => c.name).join(', ') }}.
            </p>
        </div>
    </AppLayout>
</template>
