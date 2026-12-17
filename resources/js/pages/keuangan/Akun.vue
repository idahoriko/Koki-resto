<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Account = {
    id: number;
    code: string;
    name: string;
    type: string;
    active: boolean;
    line: string;
    auto: string;
    set_by: string | null;
    set_at: string | null;
};

const props = defineProps<{
    groups: Record<string, string>;
    lines: Record<string, { label: string; group: string }>;
    types: Record<string, string>;
    accounts: Account[];
    error: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Keuangan', href: '/keuangan' },
    { title: 'Pemetaan akun', href: '/keuangan/akun' },
];
const errors = computed(() => usePage().props.errors as Record<string, string>);
const search = ref('');
const onlySet = ref(false);
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.accounts.filter(
        (a) => (!onlySet.value || a.set_by !== null) && (!q || `${a.code} ${a.name} ${props.lines[a.line]?.label}`.toLowerCase().includes(q)),
    );
});
const setCount = computed(() => props.accounts.filter((a) => a.set_by !== null).length);
const linesOf = (group: string) => Object.entries(props.lines).filter(([, l]) => l.group === group);
const saving = ref<number | null>(null);
const choose = (a: Account, line: string) =>
    router.post(
        '/keuangan/akun',
        { account: a.id, line },
        { preserveScroll: true, onStart: () => (saving.value = a.id), onFinish: () => (saving.value = null) },
    );
</script>

<template>
    <Head title="Pemetaan akun" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-6xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Pemetaan akun laba rugi</h1>
                    <p class="max-w-3xl text-sm text-muted-foreground">
                        Setiap akun pendapatan dan beban Odoo masuk ke satu baris laba rugi restoran. Bawaannya dipilih otomatis dari kode akun (bagan
                        akun Indonesia Odoo) atau jenis akunnya; ganti bila finance memakai akun untuk hal lain. Pemetaan hanya disimpan di aplikasi,
                        tidak mengubah Odoo, dan berlaku untuk semua bulan.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Link href="/keuangan" class="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted">
                        Kembali ke laba rugi
                    </Link>
                    <Link
                        href="/keuangan/akun?segar=1"
                        class="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted"
                        preserve-scroll
                    >
                        Baca ulang dari Odoo
                    </Link>
                </div>
            </div>

            <div v-if="error" class="rounded-xl border border-destructive/40 bg-destructive/5 p-4 text-sm">
                <p class="font-medium text-destructive">Daftar akun Odoo tidak terbaca.</p>
                <p class="mt-1 text-muted-foreground">{{ error }}</p>
            </div>
            <p v-if="errors.account || errors.line" class="rounded-xl border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive">
                {{ errors.account || errors.line }}
            </p>

            <template v-if="!error">
                <div class="flex flex-wrap items-center gap-3">
                    <input
                        v-model="search"
                        type="search"
                        placeholder="Cari kode, akun, atau baris"
                        class="h-9 w-72 rounded-md border bg-transparent px-3 text-sm"
                        aria-label="Cari akun"
                    />
                    <label class="flex items-center gap-2 text-sm">
                        <input v-model="onlySet" type="checkbox" class="size-4" />
                        Hanya yang diatur ({{ setCount }})
                    </label>
                    <span class="text-sm text-muted-foreground">{{ shown.length }} dari {{ accounts.length }} akun</span>
                </div>

                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="p-3 font-medium">Kode</th>
                                <th class="p-3 font-medium">Akun Odoo</th>
                                <th class="p-3 font-medium">Jenis</th>
                                <th class="p-3 font-medium">Baris laba rugi</th>
                                <th class="p-3 font-medium">Diatur</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="a in shown" :key="a.id" class="border-t" :class="a.active ? '' : 'text-muted-foreground'">
                                <td class="whitespace-nowrap p-3 tabular-nums">{{ a.code }}</td>
                                <td class="p-3">{{ a.name }}<span v-if="!a.active" class="ml-1 text-xs">(diarsipkan)</span></td>
                                <td class="whitespace-nowrap p-3 text-muted-foreground">{{ types[a.type] ?? a.type }}</td>
                                <td class="p-3">
                                    <select
                                        :value="a.set_by !== null ? a.line : ''"
                                        class="h-9 w-full min-w-64 rounded-md border bg-transparent px-2 text-sm disabled:opacity-50"
                                        :class="a.set_by !== null ? 'border-primary font-medium' : ''"
                                        :aria-label="`Baris untuk ${a.code} ${a.name}`"
                                        :disabled="saving === a.id"
                                        @change="choose(a, ($event.target as HTMLSelectElement).value)"
                                    >
                                        <option value="">Otomatis: {{ lines[a.auto]?.label }}</option>
                                        <optgroup v-for="(label, group) in groups" :key="group" :label="label">
                                            <option v-for="[key, l] in linesOf(group)" :key="key" :value="key">{{ l.label }}</option>
                                        </optgroup>
                                    </select>
                                </td>
                                <td class="whitespace-nowrap p-3 text-xs text-muted-foreground">
                                    <template v-if="a.set_by">{{ a.set_by }}, {{ a.set_at }}</template>
                                    <template v-else>otomatis</template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
