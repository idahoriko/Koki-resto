<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Customer = {
    id: number;
    name: string;
    phone: string | null;
    age_group: string | null;
    gender: string | null;
    type: string | null;
    notes: string | null;
    promo: boolean;
    visits: number;
    spent: number;
    outlet: string | null;
    last: string | null;
};
type PageLink = { url: string | null; label: string; active: boolean };

const props = defineProps<{
    search: string;
    promo: boolean;
    total: number;
    consenting: number;
    customers: { data: Customer[]; links: PageLink[]; total: number };
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Pelanggan', href: '/pelanggan' }];
const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
const text = ref(props.search);
const query = computed(() => ({ ...(props.search ? { cari: props.search } : {}), ...(props.promo ? { promo: 1 } : {}) }));
const reload = (patch: Record<string, string | number | null>) =>
    router.get('/pelanggan', { ...query.value, ...patch }, { preserveScroll: true, preserveState: true });
let timer: ReturnType<typeof setTimeout> | undefined;
const typed = () => {
    clearTimeout(timer);
    timer = setTimeout(() => reload({ cari: text.value.trim() || null }), 350);
};
</script>

<template>
    <Head title="Pelanggan" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Pelanggan</h1>
                    <p class="text-sm text-muted-foreground">
                        Tamu yang memesan lewat QR meja (nama dan nomor HP dari tamu) beserta data yang dicatat pelayan. Hubungi untuk promo hanya
                        tamu yang <b>mau promo</b>.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        v-model="text"
                        type="search"
                        class="h-9 rounded-md border bg-transparent px-3 text-sm"
                        placeholder="Cari nama atau nomor HP"
                        aria-label="Cari"
                        @input="typed"
                    />
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" :checked="promo" @change="reload({ promo: ($event.target as HTMLInputElement).checked ? 1 : null })" />
                        Hanya yang mau promo
                    </label>
                    <Button variant="outline" as-child>
                        <a :href="route('customers.download', query)">Unduh CSV</a>
                    </Button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-3">
                <div class="rounded-xl border p-3">
                    <p class="text-xs text-muted-foreground">Semua pelanggan</p>
                    <p class="text-lg font-semibold tabular-nums">{{ total }}</p>
                </div>
                <div class="rounded-xl border p-3">
                    <p class="text-xs text-muted-foreground">Mau promo</p>
                    <p class="text-lg font-semibold tabular-nums">{{ consenting }}</p>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="p-3 font-medium">Nama</th>
                            <th class="p-3 font-medium">Nomor HP</th>
                            <th class="p-3 font-medium">Usia</th>
                            <th class="p-3 font-medium">Jenis kelamin</th>
                            <th class="p-3 font-medium">Jenis tamu</th>
                            <th class="p-3 font-medium">Catatan</th>
                            <th class="p-3 text-right font-medium">Kunjungan</th>
                            <th class="p-3 text-right font-medium">Belanja</th>
                            <th class="p-3 font-medium">Terakhir</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="c in customers.data" :key="c.id">
                            <td class="p-3">
                                {{ c.name }}
                                <span
                                    v-if="c.promo"
                                    class="ml-1 rounded-full bg-emerald-100 px-2 py-0.5 text-xs text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300"
                                    >promo</span
                                >
                            </td>
                            <td class="whitespace-nowrap p-3 tabular-nums">{{ c.phone }}</td>
                            <td class="p-3">{{ c.age_group }}</td>
                            <td class="p-3">{{ c.gender }}</td>
                            <td class="p-3">{{ c.type }}</td>
                            <td class="p-3">{{ c.notes }}</td>
                            <td class="p-3 text-right tabular-nums">{{ c.visits }}</td>
                            <td class="whitespace-nowrap p-3 text-right tabular-nums">{{ rupiah(c.spent) }}</td>
                            <td class="whitespace-nowrap p-3">
                                {{ c.last }}<br /><small class="text-muted-foreground">{{ c.outlet }}</small>
                            </td>
                        </tr>
                        <tr v-if="!customers.data.length">
                            <td colspan="9" class="p-4 text-muted-foreground">Belum ada pelanggan{{ search ? ' yang cocok' : '' }}.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <nav v-if="customers.links.length > 3" class="flex flex-wrap gap-1">
                <template v-for="(l, i) in customers.links" :key="i">
                    <Link
                        v-if="l.url"
                        :href="l.url"
                        preserve-scroll
                        class="rounded-md border px-3 py-1 text-sm"
                        :class="{ 'bg-muted font-semibold': l.active }"
                    >
                        <span v-html="l.label" />
                    </Link>
                </template>
            </nav>
        </div>
    </AppLayout>
</template>
