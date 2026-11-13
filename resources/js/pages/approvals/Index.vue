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
    outlet: string | null;
    who: string;
    at: string;
    facts: [string, string][];
    needs_supplier: boolean;
};

const props = defineProps<{ items: Item[]; threshold: number }>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Persetujuan', href: '/persetujuan' }];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);

const selectedId = ref<string | null>(props.items[0]?.id ?? null);
const selected = computed(() => props.items.find((i) => i.id === selectedId.value) ?? props.items[0] ?? null);
const showDetailOnMobile = ref(false);

// After a decision the item leaves the list; move to the next one.
watch(
    () => props.items,
    (items) => {
        if (!items.some((i) => i.id === selectedId.value)) selectedId.value = items[0]?.id ?? null;
    },
);

const rupiah = (n: number) => 'Rp ' + n.toLocaleString('id-ID');

const form = useForm({ note: '', odoo_partner_id: '' as string | number });
const errors = computed(() => page.props.errors as Record<string, string>);

function pick(i: Item) {
    selectedId.value = i.id;
    showDetailOnMobile.value = true;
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
                    Input outlet yang ditahan sistem. Waste di atas {{ rupiah(threshold) }}, hitung stok, dan permintaan barang menunggu keputusan di sini.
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
                                <span>{{ i.type_label }} · {{ i.outlet }}</span><span>{{ i.at }}</span>
                            </span>
                            <span class="font-medium">
                                {{ i.title }}<template v-if="i.value !== null"> · {{ rupiah(i.value) }}</template>
                            </span>
                            <span v-if="i.note" class="truncate text-sm text-muted-foreground">{{ i.note }}</span>
                        </button>
                    </li>
                </ul>

                <section v-if="selected" class="grid min-w-0 content-start gap-5 p-5" :class="{ 'hidden md:grid': !showDetailOnMobile }">
                    <button type="button" class="text-left text-sm text-muted-foreground md:hidden" @click="showDetailOnMobile = false">← Daftar</button>
                    <div class="grid gap-1">
                        <span
                            class="w-fit rounded-full px-2.5 py-0.5 text-xs font-semibold"
                            :class="selected.over_threshold ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' : 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-300'"
                        >
                            {{ selected.over_threshold ? `Di atas batas ${rupiah(threshold)}` : 'Perlu persetujuan' }}
                        </span>
                        <h2 class="text-2xl font-bold">{{ selected.type_label }} · {{ selected.title }}</h2>
                        <p class="text-sm text-muted-foreground">{{ selected.outlet }} · dicatat {{ selected.who }}, {{ selected.at }}</p>
                    </div>

                    <dl class="grid grid-cols-[repeat(auto-fit,minmax(150px,1fr))] gap-3">
                        <div v-for="[k, v] in selected.facts" :key="k" class="rounded-lg bg-muted/60 p-3">
                            <dt class="text-xs text-muted-foreground">{{ k }}</dt>
                            <dd class="font-semibold">{{ v }}</dd>
                        </div>
                    </dl>

                    <p v-if="selected.note" class="rounded-lg border-l-4 border-[#F2B33D] bg-muted/40 p-3 text-sm">
                        Catatan staf: {{ selected.note }}
                    </p>

                    <div v-if="selected.needs_supplier" class="grid max-w-xs gap-2">
                        <Label for="partner">ID supplier di Odoo</Label>
                        <Input id="partner" v-model="form.odoo_partner_id" inputmode="numeric" placeholder="mis. 7" />
                        <p class="text-xs text-muted-foreground">Sementara diisi manual. Nanti dipilih dari daftar supplier.</p>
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

                    <div class="flex flex-wrap gap-2">
                        <Button :disabled="form.processing" class="bg-[#E04E1B] text-white hover:bg-[#c8431a]" @click="approve">
                            Setujui &amp; catat di Odoo
                        </Button>
                        <Button variant="outline" :disabled="form.processing || !form.note.trim()" @click="reject">Tolak</Button>
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
