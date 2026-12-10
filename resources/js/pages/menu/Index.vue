<script setup lang="ts">
import CategoryPhotosForm, { type CategoryPhotos } from '@/components/menu/CategoryPhotosForm.vue';
import OptionsEditor from '@/components/menu/OptionsEditor.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { copy, incomplete, optionsError, type LibraryGroup, type PickedGroup } from '@/lib/dishOptions';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

type Station = 'dapur' | 'bar' | 'barista' | 'pastry';
const STATIONS: Station[] = ['dapur', 'bar', 'barista', 'pastry'];
type Item = {
    id: number;
    name: string;
    description: string | null;
    category_id: number;
    display_price: number;
    active: boolean;
    status: 'ok' | 'habis' | 'kosong';
    pending: string | null;
    options: { name: string; values: { name: string; extra: number }[] }[];
    option_groups: PickedGroup[];
    options_known: boolean;
};
type Category = { id: number; name: string; station: Station; photos: CategoryPhotos; items: Item[] };
type Change = { id: string; title: string; who: string | null; at: string; status: { key: string; label: string } };

const props = defineProps<{
    outlets: { id: number; name: string }[];
    outlet: { id: number; name: string; linked: boolean; tax_included: boolean } | null;
    categories: Category[];
    library: LibraryGroup[];
    lastSync: { at: string; warnings: string[] } | null;
    canManage: boolean;
    maxPrice: number;
    changes: Change[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Menu', href: '/menu' }];
const page = usePage<SharedData>();
const notice = computed(() => page.props.flash?.notice);
const rupiah = (n: number) => 'Rp ' + n.toLocaleString('id-ID');
const shown = computed(() => props.categories.filter((c) => c.items.length));
const empty = computed(() => props.categories.filter((c) => !c.items.length));
const editable = computed(() => props.canManage && !!props.outlet?.linked);
// Dishes whose choices a form may copy.
const withOptions = computed(() => props.categories.flatMap((c) => c.items).filter((i) => i.active && i.options_known && i.option_groups.length));
const priceLabel = computed(() => `Harga di menu (${props.outlet?.tax_included ? 'termasuk' : 'sebelum'} pajak)`);
const optionsHint = computed(
    () =>
        `Harga tambahan ${props.outlet?.tax_included ? 'termasuk' : 'sebelum'} pajak, seperti harga menu. Daftar kelompok dan isinya diatur di Pilihan menu.`,
);
const pilihanHref = computed(() => (props.outlet ? `/menu/pilihan?outlet=${props.outlet.id}` : '/menu/pilihan'));
const STATUS: Record<Item['status'], string> = { ok: '', habis: 'Habis hari ini', kosong: 'Kosong' };
const selectClass = 'h-10 w-full rounded-md border border-input bg-background px-3 text-sm';

const pickOutlet = (e: Event) => router.get('/menu', { outlet: (e.target as HTMLSelectElement).value }, { preserveScroll: true });
const setStation = (c: Category, station: Station) => {
    if (c.station !== station) router.patch(route('menu.station', c.id), { station }, { preserveScroll: true });
};
const sync = () => router.post(route('menu.sync'), {}, { preserveScroll: true });
// One category's guest-menu photos are open at a time.
const photosFor = ref<number | null>(null);
const photoCount = (c: Category) => [c.photos.photo, c.photos.side_photo].filter(Boolean).length;
const optionText = (i: Item) =>
    i.options.map((o) => `${o.name}: ${o.values.map((v) => (v.extra ? `${v.name} (+${rupiah(v.extra)})` : v.name)).join(', ')}`).join(' · ');

// Changes go to the Odoo cashier at once: back office approves the outlet manager's, so its own need no approval.
const busy = ref(false);
const errors = ref<Record<string, string>>({});
const done = { preserveScroll: true, onFinish: () => (busy.value = false), onError: (e: Record<string, string>) => (errors.value = e) };
const start = () => {
    busy.value = true;
    errors.value = {};
};

const toggle = (i: Item) => {
    start();
    router.post(route('menu.unavailable', i.id), { kosong: i.status !== 'kosong' }, done);
};

// One dish at a time is open for changes.
const editing = ref<{
    item: Item;
    name: string;
    description: string;
    menu_category_id: number;
    price: number | string;
    options: PickedGroup[];
    ref: string;
} | null>(null);
const edit = (i: Item) => {
    errors.value = {};
    add.open = false;
    editing.value = {
        item: i,
        name: i.name,
        description: i.description ?? '',
        menu_category_id: i.category_id,
        price: i.display_price,
        options: copy(i.option_groups),
        ref: newClientRef(),
    };
};
const save = () => {
    const e = editing.value;
    if (!e) return;
    start();
    router.put(
        route('menu.update', e.item.id),
        {
            client_ref: e.ref,
            name: e.name,
            description: e.description,
            menu_category_id: e.menu_category_id,
            price: Number(e.price),
            // Choices not yet matched with the list are left alone.
            ...(e.item.options_known ? { options: e.options } : {}),
        },
        { ...done, onSuccess: () => (editing.value = null) },
    );
};
const remove = (i: Item) => {
    if (!confirm(`Hapus ${i.name} dari menu? Menu ini hilang dari kasir Odoo dan halaman tamu.`)) return;
    start();
    router.post(route('menu.archive', i.id), { client_ref: newClientRef() }, { ...done, onSuccess: () => (editing.value = null) });
};

const add = reactive({
    open: false,
    name: '',
    description: '',
    menu_category_id: 0,
    price: '' as number | string,
    options: [] as PickedGroup[],
    ref: newClientRef(),
});
const openAdd = () => {
    editing.value = null;
    errors.value = {};
    Object.assign(add, {
        open: true,
        name: '',
        description: '',
        menu_category_id: props.categories[0]?.id ?? 0,
        price: '',
        options: [],
        ref: newClientRef(),
    });
};
const sendAdd = () => {
    if (!props.outlet) return;
    start();
    router.post(
        route('menu.store', props.outlet.id),
        {
            client_ref: add.ref,
            name: add.name,
            description: add.description,
            menu_category_id: add.menu_category_id,
            price: Number(add.price),
            options: add.options,
        },
        { ...done, onSuccess: () => (add.open = false) },
    );
};
</script>

<template>
    <Head title="Menu" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-4xl gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Menu</h1>
                    <p class="text-sm text-muted-foreground">
                        Disalin dari kasir restoran Odoo tiap 15 menit.
                        <template v-if="canManage">
                            Ubah nama, harga, kategori, deskripsi, pilihan (kematangan, saus, catatan cepat) dan harga tambahannya, tambah atau hapus
                            menu di sini; perubahan langsung dikirim ke kasir Odoo.
                        </template>
                        Pilih juga layar yang menyiapkan tiap kategori.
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
                    <Button variant="outline" as-child><Link :href="pilihanHref">Pilihan menu</Link></Button>
                    <Button v-if="canManage" variant="outline" @click="sync">Sinkron dari Odoo</Button>
                </div>
            </div>

            <p v-if="notice" class="text-sm">{{ notice }}</p>
            <p v-if="errors.menu" class="text-sm text-destructive">{{ errors.menu }}</p>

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

            <section v-if="editable" class="rounded-xl border p-4">
                <Button v-if="!add.open" :disabled="busy" @click="openAdd">Tambah menu</Button>
                <form v-else class="grid gap-3" @submit.prevent="sendAdd">
                    <p class="font-medium">Menu baru di {{ outlet?.name }}</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="add-name">Nama menu</Label>
                            <Input id="add-name" v-model="add.name" maxlength="60" />
                            <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name }}</p>
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="add-cat">Kategori</Label>
                            <select id="add-cat" v-model.number="add.menu_category_id" :class="selectClass">
                                <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                            <p v-if="errors.menu_category_id" class="text-sm text-destructive">{{ errors.menu_category_id }}</p>
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="add-price">{{ priceLabel }}</Label>
                            <Input id="add-price" v-model="add.price" type="number" min="1" :max="maxPrice" step="1000" inputmode="numeric" />
                            <p v-if="errors.price" class="text-sm text-destructive">{{ errors.price }}</p>
                        </div>
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="add-desc">Deskripsi untuk tamu</Label>
                        <textarea id="add-desc" v-model="add.description" rows="2" maxlength="300" :class="[selectClass, 'h-auto py-2']" />
                    </div>
                    <OptionsEditor
                        v-model="add.options"
                        :library="library"
                        variant="office"
                        id-prefix="add"
                        :max-price="maxPrice"
                        :hint="optionsHint"
                        :copy-from="withOptions"
                        :disabled="busy"
                        :error="optionsError(errors)"
                    />
                    <div class="flex flex-wrap gap-2">
                        <Button type="submit" :disabled="busy || !add.name || !add.price || incomplete(add.options)">Kirim ke kasir</Button>
                        <Button type="button" variant="outline" :disabled="busy" @click="add.open = false">Batal</Button>
                    </div>
                </form>
            </section>

            <section v-for="c in shown" :key="c.id" class="rounded-xl border">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                    <div class="flex items-center gap-3">
                        <img v-if="c.photos.photo" :src="c.photos.photo" alt="" class="h-9 w-14 rounded object-cover" />
                        <h2 class="font-medium">{{ c.name }}</h2>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <Button
                            v-if="canManage"
                            variant="outline"
                            size="sm"
                            :aria-expanded="photosFor === c.id"
                            @click="photosFor = photosFor === c.id ? null : c.id"
                        >
                            Foto di menu tamu{{ photoCount(c) ? ` (${photoCount(c)})` : '' }}
                        </Button>
                        <span class="text-muted-foreground">Disiapkan di</span>
                        <div class="inline-flex overflow-hidden rounded-md border" role="group" :aria-label="`Layar untuk ${c.name}`">
                            <button
                                v-for="s in STATIONS"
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
                <CategoryPhotosForm
                    v-if="photosFor === c.id"
                    :key="`foto-${c.id}`"
                    :category-id="c.id"
                    :category-name="c.name"
                    :photos="c.photos"
                    :dishes="c.items.filter((i) => i.active).map((i) => i.name)"
                    @close="photosFor = null"
                />
                <ul class="divide-y">
                    <li v-for="i in c.items" :key="i.id" class="px-4 py-3" :class="{ 'opacity-50': !i.active }">
                        <form v-if="editing?.item.id === i.id" class="grid gap-3" @submit.prevent="save">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="grid gap-1.5">
                                    <Label :for="`n-${i.id}`">Nama</Label>
                                    <Input :id="`n-${i.id}`" v-model="editing.name" maxlength="60" />
                                    <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name }}</p>
                                </div>
                                <div class="grid gap-1.5">
                                    <Label :for="`c-${i.id}`">Kategori</Label>
                                    <select :id="`c-${i.id}`" v-model.number="editing.menu_category_id" :class="selectClass">
                                        <option v-for="ch in categories" :key="ch.id" :value="ch.id">{{ ch.name }}</option>
                                    </select>
                                    <p v-if="errors.menu_category_id" class="text-sm text-destructive">{{ errors.menu_category_id }}</p>
                                </div>
                                <div class="grid gap-1.5">
                                    <Label :for="`p-${i.id}`">{{ priceLabel }}</Label>
                                    <Input
                                        :id="`p-${i.id}`"
                                        v-model="editing.price"
                                        type="number"
                                        min="1"
                                        :max="maxPrice"
                                        step="1000"
                                        inputmode="numeric"
                                    />
                                    <p v-if="errors.price" class="text-sm text-destructive">{{ errors.price }}</p>
                                </div>
                            </div>
                            <div class="grid gap-1.5">
                                <Label :for="`d-${i.id}`">Deskripsi untuk tamu</Label>
                                <textarea
                                    :id="`d-${i.id}`"
                                    v-model="editing.description"
                                    rows="2"
                                    maxlength="300"
                                    :class="[selectClass, 'h-auto py-2']"
                                />
                            </div>
                            <OptionsEditor
                                v-if="i.options_known"
                                v-model="editing.options"
                                :library="library"
                                variant="office"
                                :id-prefix="`o-${i.id}`"
                                :max-price="maxPrice"
                                :hint="optionsHint"
                                :copy-from="withOptions.filter((w) => w.id !== i.id)"
                                :disabled="busy"
                                :error="optionsError(errors)"
                            />
                            <p v-else class="text-sm text-muted-foreground">
                                Pilihan menu ini ({{ optionText(i) }}) belum tersalin dari Odoo. Ubah setelah sinkron menu.
                            </p>
                            <div class="flex flex-wrap items-center gap-2">
                                <Button type="submit" :disabled="busy || incomplete(editing.options)">Simpan</Button>
                                <Button type="button" variant="outline" :disabled="busy" @click="editing = null">Batal</Button>
                                <Button type="button" variant="ghost" class="ml-auto text-destructive" :disabled="busy" @click="remove(i)">
                                    Hapus menu ini
                                </Button>
                            </div>
                        </form>
                        <div v-else class="flex flex-wrap items-start gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="font-medium">
                                    <span :class="{ 'text-muted-foreground line-through': i.status !== 'ok' }">{{ i.name }}</span>
                                    <span v-if="!i.active" class="ml-1 text-xs font-normal text-muted-foreground"
                                        >tidak tampil (hilang dari Odoo)</span
                                    >
                                    <span
                                        v-else-if="i.status !== 'ok'"
                                        class="ml-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-normal text-amber-800 dark:bg-amber-950 dark:text-amber-300"
                                        >{{ STATUS[i.status] }}</span
                                    >
                                    <span v-if="i.pending" class="ml-2 rounded-full bg-muted px-2 py-0.5 text-xs font-normal text-muted-foreground">{{
                                        i.pending
                                    }}</span>
                                </p>
                                <p v-if="i.options.length" class="text-sm text-muted-foreground">{{ optionText(i) }}</p>
                            </div>
                            <p class="whitespace-nowrap tabular-nums">{{ rupiah(i.display_price) }}</p>
                            <div v-if="editable && i.active" class="flex w-full justify-end gap-2 sm:w-auto">
                                <Button variant="outline" size="sm" :disabled="busy" @click="toggle(i)">
                                    {{ i.status === 'ok' ? 'Kosongkan' : 'Buka lagi' }}
                                </Button>
                                <Button variant="outline" size="sm" :disabled="busy" @click="edit(i)">Ubah</Button>
                            </div>
                        </div>
                    </li>
                </ul>
            </section>

            <p v-if="outlet?.linked && !shown.length" class="text-sm text-muted-foreground">Belum ada menu untuk {{ outlet.name }}.</p>
            <p v-if="empty.length && shown.length" class="text-sm text-muted-foreground">
                Kategori tanpa menu di outlet ini: {{ empty.map((c) => c.name).join(', ') }}.
            </p>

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
