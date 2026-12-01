<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

type Table = { id: number; label: string; number: number; floor_name: string; seats: number; active: boolean; qr_url: string };

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: { id: number; name: string } | null;
    tables: Table[];
    lastSync: { at: string; warnings: string[] } | null;
    canManage: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Meja & QR', href: '/meja' }];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);
const active = computed(() => props.tables.filter((t) => t.active).length);

const pickOutlet = (e: Event) => router.get('/meja', { outlet: (e.target as HTMLSelectElement).value }, { preserveScroll: true });
const regenerate = (t: Table) => {
    if (confirm(`Ganti kode QR ${t.label}? Stiker lama langsung tidak berlaku; cetak dan tempel stiker baru.`)) {
        router.post(route('tables.regenerate', t.id), {}, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Meja & QR" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-3xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Meja & QR</h1>
                    <p class="text-sm text-muted-foreground">
                        Meja disalin dari denah kasir restoran Odoo. Tempel stiker QR di tiap meja; pelanggan scan untuk melihat menu.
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
                    <Button v-if="canManage && active" as-child>
                        <Link :href="route('tables.print', { outlet: outlet?.id })">Cetak QR</Link>
                    </Button>
                </div>
            </div>

            <p v-if="notice" class="text-sm">{{ notice }}</p>
            <p v-if="lastSync" class="text-sm text-muted-foreground">Sinkron terakhir {{ lastSync.at }}.</p>

            <ul class="divide-y rounded-xl border">
                <li v-for="t in tables" :key="t.id" class="flex flex-wrap items-center gap-3 p-4" :class="{ 'opacity-50': !t.active }">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">{{ t.label }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ t.floor_name }} · {{ t.seats }} kursi
                            <template v-if="!t.active"> · tidak dipakai (hilang dari Odoo), QR tidak berlaku</template>
                        </p>
                    </div>
                    <template v-if="t.active">
                        <Button variant="ghost" size="sm" as-child>
                            <a :href="t.qr_url" target="_blank" rel="noopener">Lihat menu</a>
                        </Button>
                        <Button v-if="canManage" variant="outline" size="sm" @click="regenerate(t)">Ganti kode</Button>
                    </template>
                </li>
                <li v-if="!tables.length" class="p-4 text-sm text-muted-foreground">
                    Belum ada meja. Buat denah dan meja di kasir restoran Odoo, lalu sinkron dari halaman Menu.
                </li>
            </ul>
        </div>
    </AppLayout>
</template>
