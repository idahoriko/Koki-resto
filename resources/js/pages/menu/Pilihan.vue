<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

type Value = { id: number; name: string };
type Group = { id: number; name: string; multi: boolean; dishes: number; values: Value[] };
type Change = { id: string; title: string; who: string | null; at: string; status: { key: string; label: string } };

const props = defineProps<{
    groups: Group[];
    outlet: number | null;
    maxValues: number;
    canManage: boolean;
    changes: Change[];
}>();

const menuHref = computed(() => (props.outlet ? `/menu?outlet=${props.outlet}` : '/menu'));
const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Menu', href: '/menu' },
    { title: 'Pilihan menu', href: '/menu/pilihan' },
];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);
const selectClass = 'w-full rounded-md border border-input bg-background px-3 py-2 text-sm';
// The outlet the change is recorded under, as picked on the Menu page.
const withOutlet = (data: Record<string, unknown>) => (props.outlet ? { ...data, outlet: props.outlet } : data);

const busy = ref(false);
const errors = ref<Record<string, string>>({});
const done = { preserveScroll: true, onFinish: () => (busy.value = false), onError: (e: Record<string, string>) => (errors.value = e) };
const start = () => {
    busy.value = true;
    errors.value = {};
};

// A new group with its values, one per line.
const add = reactive({ open: false, name: '', multi: false, values: '', ref: newClientRef() });
const openAdd = () => {
    editing.value = null;
    errors.value = {};
    Object.assign(add, { open: true, name: '', multi: false, values: '', ref: newClientRef() });
};
const sendAdd = () => {
    start();
    router.post(route('menu.options.store'), withOutlet({ client_ref: add.ref, name: add.name, multi: add.multi, values: add.values }), {
        ...done,
        onSuccess: () => (add.open = false),
    });
};

// One thing at a time is open for changes: a group's name, a value's name, a new value, or the order of a group.
type Editing =
    | { kind: 'group'; group: Group; name: string; ref: string }
    | { kind: 'value'; group: Group; value: Value; name: string; ref: string }
    | { kind: 'add'; group: Group; name: string; ref: string }
    | { kind: 'order'; group: Group; order: Value[]; ref: string };
const editing = ref<Editing | null>(null);
const open = (e: Editing) => {
    add.open = false;
    errors.value = {};
    editing.value = e;
};
const is = (kind: Editing['kind'], group: Group, value?: Value) =>
    editing.value?.kind === kind &&
    editing.value.group.id === group.id &&
    (!value || (editing.value.kind === 'value' && editing.value.value.id === value.id));
const close = { onSuccess: () => (editing.value = null) };

const save = () => {
    const e = editing.value;
    if (!e) return;
    start();
    if (e.kind === 'group') {
        router.put(route('menu.options.rename', e.group.id), withOutlet({ client_ref: e.ref, name: e.name }), { ...done, ...close });
    } else if (e.kind === 'value') {
        router.put(route('menu.options.rename-value', e.value.id), withOutlet({ client_ref: e.ref, name: e.name }), { ...done, ...close });
    } else if (e.kind === 'add') {
        router.post(route('menu.options.add-value', e.group.id), withOutlet({ client_ref: e.ref, name: e.name }), { ...done, ...close });
    } else {
        router.post(route('menu.options.reorder', e.group.id), withOutlet({ client_ref: e.ref, value_ids: e.order.map((v) => v.id) }), {
            ...done,
            ...close,
        });
    }
};
const move = (index: number, by: number) => {
    if (editing.value?.kind !== 'order') return;
    const order = editing.value.order;
    const to = index + by;
    if (to < 0 || to >= order.length) return;
    [order[index], order[to]] = [order[to], order[index]];
};
</script>

<template>
    <Head title="Pilihan menu" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-3xl gap-6 p-4">
            <div>
                <h1 class="text-xl font-semibold">Pilihan menu</h1>
                <p class="text-sm text-muted-foreground">
                    Daftar pilihan yang bisa dipasang di menu: kematangan, saus, catatan cepat. Daftar ini dipakai bersama semua outlet dan brand.
                    Pilihan mana yang ada di satu menu, dan harga tambahannya, diatur di
                    <Link :href="menuHref" class="underline">halaman Menu</Link> atau Kelola menu di layar staf.
                </p>
            </div>

            <p v-if="notice" class="text-sm">{{ notice }}</p>

            <section v-if="canManage" class="rounded-xl border p-4">
                <Button v-if="!add.open" :disabled="busy" @click="openAdd">Tambah kelompok</Button>
                <form v-else class="grid gap-3" @submit.prevent="sendAdd">
                    <p class="font-medium">Kelompok baru</p>
                    <div class="grid gap-1.5">
                        <Label for="g-name">Nama kelompok</Label>
                        <Input id="g-name" v-model="add.name" maxlength="60" placeholder="mis. Catatan" />
                        <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name }}</p>
                    </div>
                    <fieldset class="grid gap-1.5">
                        <legend class="mb-1 text-sm font-medium">Tamu memilih</legend>
                        <label class="flex items-start gap-2 text-sm">
                            <input v-model="add.multi" type="radio" :value="false" class="mt-1" />
                            <span><b>Pilih satu</b>: wajib tepat satu, mis. kematangan atau saus.</span>
                        </label>
                        <label class="flex items-start gap-2 text-sm">
                            <input v-model="add.multi" type="radio" :value="true" class="mt-1" />
                            <span><b>Boleh beberapa</b>: boleh tidak memilih atau lebih dari satu, mis. catatan cepat atau tambahan.</span>
                        </label>
                        <p class="text-xs text-muted-foreground">Jenis ini tidak bisa diubah setelah kelompok dibuat.</p>
                    </fieldset>
                    <div class="grid gap-1.5">
                        <Label for="g-values">Isi, satu per baris</Label>
                        <textarea
                            id="g-values"
                            v-model="add.values"
                            rows="5"
                            :class="selectClass"
                            :placeholder="add.multi ? 'Saus dipisah\nTanpa sayur\nTidak pedas' : 'Medium Rare\nMedium\nWell Done'"
                        />
                        <p class="text-xs text-muted-foreground">Urutan di sini menjadi urutan yang dilihat tamu. Paling banyak {{ maxValues }}.</p>
                        <p v-if="errors.values" class="text-sm text-destructive">{{ errors.values }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button type="submit" :disabled="busy || !add.name || !add.values.trim()">Kirim ke Odoo</Button>
                        <Button type="button" variant="outline" :disabled="busy" @click="add.open = false">Batal</Button>
                    </div>
                </form>
            </section>

            <p v-if="!groups.length" class="text-sm text-muted-foreground">
                Belum ada pilihan. Kelompok baru muncul di sini setelah tersalin dari Odoo.
            </p>

            <section v-for="g in groups" :key="g.id" class="rounded-xl border">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                    <form v-if="is('group', g) && editing?.kind === 'group'" class="flex w-full flex-wrap items-end gap-2" @submit.prevent="save">
                        <div class="grid min-w-48 flex-1 gap-1.5">
                            <Label :for="`gn-${g.id}`">Nama kelompok</Label>
                            <Input :id="`gn-${g.id}`" v-model="editing.name" maxlength="60" />
                            <p class="text-xs text-muted-foreground">Nama baru tampil di semua menu dan outlet yang memakai kelompok ini.</p>
                            <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name }}</p>
                        </div>
                        <Button type="submit" :disabled="busy || !editing.name">Simpan</Button>
                        <Button type="button" variant="outline" :disabled="busy" @click="editing = null">Batal</Button>
                    </form>
                    <template v-else>
                        <div>
                            <h2 class="font-medium">{{ g.name }}</h2>
                            <p class="text-sm text-muted-foreground">
                                {{ g.multi ? 'Boleh beberapa' : 'Pilih satu' }} ·
                                {{ g.dishes ? `dipakai ${g.dishes} menu` : 'belum dipakai menu' }}
                            </p>
                        </div>
                        <div v-if="canManage" class="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="open({ kind: 'group', group: g, name: g.name, ref: newClientRef() })"
                            >
                                Ganti nama
                            </Button>
                            <Button
                                v-if="g.values.length > 1"
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="open({ kind: 'order', group: g, order: [...g.values], ref: newClientRef() })"
                            >
                                Ubah urutan
                            </Button>
                        </div>
                    </template>
                </header>

                <form v-if="is('order', g) && editing?.kind === 'order'" class="grid gap-3 p-4" @submit.prevent="save">
                    <p class="text-sm text-muted-foreground">Urutan ini yang dilihat tamu di semua menu.</p>
                    <ol class="divide-y rounded-md border">
                        <li v-for="(v, idx) in editing.order" :key="v.id" class="flex items-center gap-2 px-3 py-2 text-sm">
                            <span class="w-6 tabular-nums text-muted-foreground">{{ idx + 1 }}.</span>
                            <span class="flex-1">{{ v.name }}</span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                :disabled="idx === 0"
                                :aria-label="`Naikkan ${v.name}`"
                                @click="move(idx, -1)"
                                >↑</Button
                            >
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                :disabled="idx === editing.order.length - 1"
                                :aria-label="`Turunkan ${v.name}`"
                                @click="move(idx, 1)"
                                >↓</Button
                            >
                        </li>
                    </ol>
                    <p v-if="errors.value_ids" class="text-sm text-destructive">{{ errors.value_ids }}</p>
                    <div class="flex flex-wrap gap-2">
                        <Button type="submit" :disabled="busy">Simpan urutan</Button>
                        <Button type="button" variant="outline" :disabled="busy" @click="editing = null">Batal</Button>
                    </div>
                </form>

                <ul v-else class="divide-y">
                    <li v-for="v in g.values" :key="v.id" class="px-4 py-2 text-sm">
                        <form v-if="is('value', g, v) && editing?.kind === 'value'" class="flex flex-wrap items-end gap-2" @submit.prevent="save">
                            <div class="grid min-w-48 flex-1 gap-1.5">
                                <Label :for="`vn-${v.id}`">Nama</Label>
                                <Input :id="`vn-${v.id}`" v-model="editing.name" maxlength="60" />
                                <p class="text-xs text-muted-foreground">Nama baru tampil di semua menu dan outlet yang memakainya.</p>
                                <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name }}</p>
                            </div>
                            <Button type="submit" :disabled="busy || !editing.name">Simpan</Button>
                            <Button type="button" variant="outline" :disabled="busy" @click="editing = null">Batal</Button>
                        </form>
                        <div v-else class="flex items-center justify-between gap-2">
                            <span>{{ v.name }}</span>
                            <Button
                                v-if="canManage"
                                variant="ghost"
                                size="sm"
                                :disabled="busy"
                                @click="open({ kind: 'value', group: g, value: v, name: v.name, ref: newClientRef() })"
                            >
                                Ganti nama
                            </Button>
                        </div>
                    </li>
                    <li v-if="canManage" class="px-4 py-2">
                        <form v-if="is('add', g) && editing?.kind === 'add'" class="flex flex-wrap items-end gap-2" @submit.prevent="save">
                            <div class="grid min-w-48 flex-1 gap-1.5">
                                <Label :for="`va-${g.id}`">Isi baru di {{ g.name }}</Label>
                                <Input :id="`va-${g.id}`" v-model="editing.name" maxlength="60" />
                                <p class="text-xs text-muted-foreground">Ditambahkan di urutan terakhir. Muncul setelah tersalin dari Odoo.</p>
                                <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name }}</p>
                            </div>
                            <Button type="submit" :disabled="busy || !editing.name">Kirim ke Odoo</Button>
                            <Button type="button" variant="outline" :disabled="busy" @click="editing = null">Batal</Button>
                        </form>
                        <Button
                            v-else-if="g.values.length < maxValues"
                            variant="ghost"
                            size="sm"
                            :disabled="busy"
                            @click="open({ kind: 'add', group: g, name: '', ref: newClientRef() })"
                        >
                            + Tambah isi
                        </Button>
                    </li>
                </ul>
            </section>

            <section v-if="changes.length" class="rounded-xl border p-4">
                <h2 class="font-medium">Perubahan terakhir</h2>
                <ul class="mt-2 divide-y text-sm">
                    <li v-for="ch in changes" :key="ch.id" class="flex flex-wrap justify-between gap-2 py-2">
                        <span
                            >{{ ch.title }} <span class="text-muted-foreground">· {{ ch.who ?? '-' }}, {{ ch.at }}</span></span
                        >
                        <span :class="ch.status.key === 'bad' ? 'text-destructive' : 'text-muted-foreground'">{{ ch.status.label }}</span>
                    </li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>
