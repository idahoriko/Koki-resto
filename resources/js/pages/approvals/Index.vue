<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Item = {
    id: string;
    type: string;
    type_label: string;
    title: string;
    value: number | null;
    over_threshold: boolean;
    note: string | null;
    photo_url: string | null;
    outlet: string | null;
    who: string;
    /** When staff recorded it. */
    at: string;
    /** When it reached the server, if it waited on the device without signal. */
    arrived: string | null;
    /** Recorded before this approved count (an input that arrived late). */
    before_count: string | null;
    facts: [string, string][];
    needs_supplier: boolean;
    suppliers: { id: number; name: string }[] | null;
    request_lines: { product: string; quantity: number; uom: string; value: number | null }[] | null;
    ready: boolean;
    blocked_by: string[];
    count_adjustments: string[];
    count_lines: CountLine[] | null;
};

type CountLine = {
    product: string;
    uom: string;
    system: number | null;
    counted: number;
    difference: number | null;
    value: number | null;
    percent: number | null;
    flagged: boolean;
};

const props = defineProps<{ items: Item[]; threshold: number }>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Persetujuan', href: '/persetujuan' }];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);

// The back office home links here with ?pilih=<id> to open one input straight away.
const wanted = props.items.find((i) => i.id === new URLSearchParams(window.location.search).get('pilih'));
const selectedId = ref<string | null>(wanted?.id ?? props.items[0]?.id ?? null);
const selected = computed(() => props.items.find((i) => i.id === selectedId.value) ?? props.items[0] ?? null);
const showDetailOnMobile = ref(Boolean(wanted));

// After a decision the item leaves the list; move to the next one.
watch(
    () => props.items,
    (items) => {
        if (!items.some((i) => i.id === selectedId.value)) selectedId.value = items[0]?.id ?? null;
    },
);

const rupiah = (n: number) => (n < 0 ? '−Rp ' : 'Rp ') + Math.abs(n).toLocaleString('id-ID');
const qty = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });
const signed = (n: number) => (n > 0 ? '+' : n < 0 ? '−' : '') + qty(Math.abs(n));

const form = useForm({ note: '', odoo_partner_id: '' as string | number });
const errors = computed(() => page.props.errors as Record<string, string>);

const supplierSearch = ref('');
const supplierOptions = computed(() => {
    const q = supplierSearch.value.trim().toLowerCase();
    const all = selected.value?.suppliers ?? [];
    // Keep the chosen one visible while searching for another.
    return q ? all.filter((s) => s.name.toLowerCase().includes(q) || s.id === Number(form.odoo_partner_id)) : all;
});

function pick(i: Item) {
    selectedId.value = i.id;
    showDetailOnMobile.value = true;
    supplierSearch.value = '';
    form.reset();
    form.clearErrors();
}

function approve() {
    if (!selected.value) return;
    form.transform((d) => (selected.value?.needs_supplier ? { odoo_partner_id: d.odoo_partner_id } : {})).post(
        route('approvals.approve', selected.value.id),
        { preserveScroll: true, onSuccess: () => form.reset() },
    );
}

function reject() {
    if (!selected.value) return;
    form.transform((d) => ({ note: d.note })).post(route('approvals.reject', selected.value.id), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <Head title="Persetujuan" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid gap-4 p-4">
            <div>
                <h1 class="text-xl font-semibold">Kotak persetujuan</h1>
                <p class="text-sm text-muted-foreground">
                    Input outlet yang ditahan sistem. Waste di atas {{ rupiah(threshold) }}, hitung stok, dan permintaan barang menunggu keputusan di
                    sini.
                </p>
            </div>
            <p v-if="notice" class="rounded-lg bg-muted px-3 py-2 text-sm">{{ notice }}</p>
            <InputError :message="errors.submission" />

            <div v-if="!items.length" class="rounded-xl border p-10 text-center text-sm text-muted-foreground">
                Kotak persetujuan kosong. Permintaan baru dari outlet akan muncul di sini.
            </div>

            <div v-else class="grid overflow-hidden rounded-xl border md:grid-cols-[320px_minmax(0,1fr)]">
                <ul class="divide-y md:border-r" :class="{ 'hidden md:block': showDetailOnMobile }">
                    <li v-for="i in items" :key="i.id">
                        <button
                            type="button"
                            class="grid w-full gap-1 p-4 text-left hover:bg-muted/60"
                            :class="{ 'bg-muted': selected?.id === i.id }"
                            :aria-current="selected?.id === i.id"
                            @click="pick(i)"
                        >
                            <span class="flex justify-between gap-2 text-xs text-muted-foreground">
                                <span>{{ i.type_label }} · {{ i.outlet }}</span
                                ><span>{{ i.at }}</span>
                            </span>
                            <span class="font-medium">
                                {{ i.title }}<template v-if="i.value !== null"> · {{ rupiah(i.value) }}</template>
                            </span>
                            <span v-if="i.note" class="truncate text-sm text-muted-foreground">{{ i.note }}</span>
                        </button>
                    </li>
                </ul>

                <section v-if="selected" class="grid min-w-0 content-start gap-5 p-5" :class="{ 'hidden md:grid': !showDetailOnMobile }">
                    <button type="button" class="text-left text-sm text-muted-foreground md:hidden" @click="showDetailOnMobile = false">
                        ← Daftar
                    </button>
                    <div class="grid gap-1">
                        <span
                            class="w-fit rounded-full px-2.5 py-0.5 text-xs font-semibold"
                            :class="
                                selected.over_threshold
                                    ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300'
                                    : 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-300'
                            "
                        >
                            {{ selected.over_threshold ? `Di atas batas ${rupiah(threshold)}` : 'Perlu persetujuan' }}
                        </span>
                        <h2 class="text-2xl font-bold">{{ selected.type_label }} · {{ selected.title }}</h2>
                        <p class="text-sm text-muted-foreground">
                            {{ selected.outlet }} · dicatat {{ selected.who }}, {{ selected.at }}
                            <template v-if="selected.arrived"> · masuk {{ selected.arrived }} (tertahan di perangkat tanpa sinyal)</template>
                        </p>
                    </div>

                    <div
                        v-if="selected.before_count"
                        class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
                        role="alert"
                    >
                        <p class="font-semibold">Dicatat sebelum hitung stok yang sudah disetujui: {{ selected.before_count }}.</p>
                        <p class="mt-1">
                            Stok fisiknya sudah ikut terhitung, jadi menyetujui akan mengubah stok Odoo sekali lagi. Waste: biasanya ditolak. Terima
                            barang: setujui (PO tetap perlu diterima di Odoo), lalu hitung ulang barangnya.
                        </p>
                    </div>

                    <dl class="grid grid-cols-[repeat(auto-fit,minmax(150px,1fr))] gap-3">
                        <div v-for="[k, v] in selected.facts" :key="k" class="rounded-lg bg-muted/60 p-3">
                            <dt class="text-xs text-muted-foreground">{{ k }}</dt>
                            <dd class="font-semibold">{{ v }}</dd>
                        </div>
                    </dl>

                    <figure v-if="selected.photo_url" class="space-y-1">
                        <a :href="selected.photo_url" target="_blank" rel="noopener" class="block w-fit">
                            <img
                                :src="selected.photo_url"
                                :alt="`Foto ${selected.type_label.toLowerCase()} ${selected.title}`"
                                class="max-h-72 rounded-lg border bg-muted/40 object-contain"
                            />
                        </a>
                        <figcaption class="text-xs text-muted-foreground">Foto dari staf · klik untuk ukuran penuh</figcaption>
                    </figure>

                    <div v-if="selected.count_lines" class="overflow-x-auto rounded-lg border">
                        <table class="w-full text-sm">
                            <thead class="bg-muted/60 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th class="p-2 font-medium">Barang</th>
                                    <th class="p-2 text-right font-medium">Stok Odoo</th>
                                    <th class="p-2 text-right font-medium">Dihitung</th>
                                    <th class="p-2 text-right font-medium">Selisih</th>
                                    <th class="p-2 text-right font-medium">Nilai</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="l in selected.count_lines" :key="l.product" :class="{ 'bg-red-50 dark:bg-red-950/40': l.flagged }">
                                    <td class="p-2">
                                        {{ l.product }}
                                        <span v-if="l.flagged" class="ml-1 text-xs font-semibold text-red-700 dark:text-red-300">periksa</span>
                                    </td>
                                    <td class="p-2 text-right tabular-nums">{{ l.system === null ? '…' : `${qty(l.system)} ${l.uom}` }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ qty(l.counted) }} {{ l.uom }}</td>
                                    <td class="p-2 text-right font-semibold tabular-nums">
                                        <template v-if="l.difference !== null">
                                            {{ signed(l.difference) }} {{ l.uom
                                            }}<span v-if="l.percent !== null" class="font-normal text-muted-foreground">
                                                ({{ signed(l.percent) }}%)</span
                                            >
                                        </template>
                                    </td>
                                    <td class="p-2 text-right tabular-nums">{{ l.value === null ? '' : rupiah(l.value) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="selected.count_lines" class="text-xs text-muted-foreground">
                        Saat disetujui, selisih ini diterapkan ke stok Odoo saat ini, sehingga penjualan setelah jam hitung tetap terhitung.
                    </p>
                    <div v-if="selected.count_adjustments.length" class="rounded-lg bg-muted/40 p-3 text-xs">
                        <p class="font-medium">Stok Odoo di tabel sudah disesuaikan dengan input yang dicatat sebelum hitung:</p>
                        <ul class="mt-1 list-disc pl-4 text-muted-foreground">
                            <li v-for="a in selected.count_adjustments" :key="a">{{ a }}</li>
                        </ul>
                    </div>
                    <div
                        v-if="selected.blocked_by.length"
                        class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm dark:border-amber-800 dark:bg-amber-950/40"
                    >
                        <p class="font-medium">Putuskan dulu input yang dicatat sebelum hitung ini:</p>
                        <ul class="mt-1 list-disc pl-5">
                            <li v-for="b in selected.blocked_by" :key="b">{{ b }}</li>
                        </ul>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Selisih hitung baru bisa dihitung dengan benar setelah semuanya masuk Odoo atau ditolak.
                        </p>
                    </div>

                    <p v-if="selected.note" class="rounded-lg border-l-4 border-[#F2B33D] bg-muted/40 p-3 text-sm">
                        Catatan staf: {{ selected.note }}
                    </p>

                    <div v-if="selected.request_lines" class="overflow-x-auto rounded-lg border">
                        <table class="w-full text-sm">
                            <thead class="bg-muted/60 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th class="p-2 font-medium">Barang</th>
                                    <th class="p-2 text-right font-medium">Diminta</th>
                                    <th class="p-2 text-right font-medium">Perkiraan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="l in selected.request_lines" :key="l.product">
                                    <td class="p-2">{{ l.product }}</td>
                                    <td class="p-2 text-right font-semibold tabular-nums">{{ qty(l.quantity) }} {{ l.uom }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ l.value === null ? '' : rupiah(l.value) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="selected.request_lines" class="text-xs text-muted-foreground">
                        Perkiraan dari biaya terakhir di Odoo. Harga supplier diisi di RFQ Odoo saat memesan.
                    </p>

                    <div v-if="selected.needs_supplier" class="grid max-w-md gap-2">
                        <Label for="partner">Supplier</Label>
                        <template v-if="selected.suppliers?.length">
                            <Input
                                v-if="selected.suppliers.length > 8"
                                v-model="supplierSearch"
                                placeholder="Cari supplier…"
                                autocomplete="off"
                                aria-label="Cari supplier"
                            />
                            <select id="partner" v-model="form.odoo_partner_id" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                                <option value="" disabled>Pilih supplier</option>
                                <option v-for="s in supplierOptions" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                            <p class="text-xs text-muted-foreground">
                                Setelah disetujui, RFQ draft dibuat di Odoo untuk {{ selected.outlet }}. Konfirmasi pesanannya di Odoo.
                            </p>
                        </template>
                        <p v-else class="text-sm text-muted-foreground">
                            Belum ada supplier untuk {{ selected.outlet }}. Daftar ini disalin dari Odoo tiap jam; pastikan supplier sudah ada di Odoo
                            untuk perusahaan outlet ini.
                        </p>
                        <InputError :message="form.errors.odoo_partner_id" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="note">Catatan untuk outlet (wajib jika ditolak)</Label>
                        <textarea
                            id="note"
                            v-model="form.note"
                            rows="3"
                            maxlength="500"
                            class="rounded-md border bg-transparent px-3 py-2 text-sm"
                            placeholder="Misalnya: foto kurang jelas, mohon catat ulang"
                        />
                        <InputError :message="form.errors.note" />
                    </div>

                    <p v-if="!selected.ready && !selected.blocked_by.length" class="text-sm text-muted-foreground">
                        Stok Odoo saat hitung ini sedang dibaca. Muat ulang halaman sebentar lagi untuk melihat selisihnya.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            :disabled="form.processing || !selected.ready || (selected.needs_supplier && !form.odoo_partner_id)"
                            class="bg-[#E04E1B] text-white hover:bg-[#c8431a]"
                            @click="approve"
                        >
                            Setujui &amp; catat di Odoo
                        </Button>
                        <Button variant="outline" :disabled="form.processing || !form.note.trim()" @click="reject">Tolak</Button>
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
