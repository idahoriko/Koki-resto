<script setup lang="ts">
import OptionsEditor from '@/components/menu/OptionsEditor.vue';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { copy, incomplete, optionsError, type LibraryGroup, type PickedGroup } from '@/lib/dishOptions';
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

type Item = {
    id: number;
    name: string;
    description: string | null;
    category_id: number;
    price: number;
    status: 'ok' | 'habis' | 'kosong';
    options: string[];
    option_groups: PickedGroup[];
    options_known: boolean;
    pending: string | null;
};
type Category = { id: number; name: string; items: Item[] };
type Change = { id: string; title: string; who: string | null; at: string; status: { key: string; label: string } };

const props = defineProps<{
    outlet: string;
    staff: string;
    ready: boolean;
    taxIncluded: boolean;
    maxPrice: number;
    choices: { id: number; name: string }[];
    library: LibraryGroup[];
    categories: Category[];
    changes: Change[];
}>();

const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
const priceLabel = computed(() => `Harga di menu (${props.taxIncluded ? 'termasuk' : 'sebelum'} pajak)`);
const allItems = computed(() => props.categories.flatMap((c) => c.items));
// Dishes whose choices a form may copy.
const withOptions = computed(() => allItems.value.filter((i) => i.options_known && i.option_groups.length));
const optionsHint = computed(
    () =>
        `Pasang, lepas, dan centang pilihan langsung berlaku. Harga tambahan (${props.taxIncluded ? 'termasuk' : 'sebelum'} pajak) yang baru atau berubah menunggu persetujuan back office.`,
);
const closed = computed(() => allItems.value.filter((i) => i.status !== 'ok').length);

// Typing a few letters narrows a long menu.
const search = ref('');
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.categories;
    return props.categories.map((c) => ({ ...c, items: c.items.filter((i) => i.name.toLowerCase().includes(q)) })).filter((c) => c.items.length);
});

const busy = ref(false);
const errors = ref<Record<string, string>>({});
const done = { preserveScroll: true, onFinish: () => (busy.value = false), onError: (e: Record<string, string>) => (errors.value = e) };
const start = () => {
    busy.value = true;
    errors.value = {};
};

const toggle = (i: Item) => {
    start();
    router.post(route('staf.menu.unavailable', i.id), { kosong: i.status !== 'kosong' }, done);
};

// One dish at a time is open for changes.
const editing = ref<{
    item: Item;
    name: string;
    description: string;
    menu_category_id: number;
    price: number;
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
        price: i.price,
        options: copy(i.option_groups),
        ref: newClientRef(),
    };
};
const save = () => {
    const e = editing.value;
    if (!e) return;
    start();
    router.put(
        route('staf.menu.update', e.item.id),
        {
            client_ref: e.ref,
            name: e.name,
            description: e.description,
            menu_category_id: e.menu_category_id,
            price: e.price,
            // Choices not yet matched with the list are left alone.
            ...(e.item.options_known ? { options: e.options } : {}),
        },
        { ...done, onSuccess: () => (editing.value = null) },
    );
};
const remove = (i: Item) => {
    if (!confirm(`Hapus ${i.name} dari menu? Setelah disetujui back office, menu ini hilang dari kasir dan halaman tamu.`)) return;
    start();
    router.post(route('staf.menu.archive', i.id), { client_ref: newClientRef() }, { ...done, onSuccess: () => (editing.value = null) });
};

const add = reactive({
    open: false,
    name: '',
    description: '',
    menu_category_id: 0,
    price: 0,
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
        menu_category_id: props.choices[0]?.id ?? 0,
        price: 0,
        options: [],
        ref: newClientRef(),
    });
};
const sendAdd = () => {
    start();
    router.post(
        route('staf.menu.store'),
        {
            client_ref: add.ref,
            name: add.name,
            description: add.description,
            menu_category_id: add.menu_category_id,
            price: add.price,
            options: add.options,
        },
        { ...done, onSuccess: () => (add.open = false) },
    );
};
const STATUS: Record<Item['status'], string> = { ok: 'Tersedia', habis: 'Habis hari ini', kosong: 'Kosong' };
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Kelola menu" :back="route('staf.home')">
        <Head title="Kelola menu" />

        <section class="card summary">
            <p class="big">
                {{ allItems.length }} menu<template v-if="closed"> · {{ closed }} tidak bisa dipesan</template>
            </p>
            <p class="hint">
                Kosong dan buka langsung berlaku. Nama, deskripsi, kategori, dan pilihan langsung dikirim ke kasir. Harga baru, harga tambahan
                pilihan, menu baru, dan hapus menu menunggu persetujuan back office.
            </p>
        </section>

        <p v-if="!ready" class="err">Outlet ini belum punya kasir restoran di Odoo. Hubungi back office.</p>
        <p v-if="errors.menu" class="err">{{ errors.menu }}</p>

        <section v-if="ready" class="card">
            <button v-if="!add.open" type="button" class="btn" :disabled="busy" @click="openAdd">Tambah menu</button>
            <div v-else class="form">
                <label class="flabel" for="add-name">Nama menu baru</label>
                <input id="add-name" v-model="add.name" class="input" maxlength="60" />
                <p v-if="errors.name" class="err">{{ errors.name }}</p>
                <label class="flabel" for="add-cat">Kategori</label>
                <select id="add-cat" v-model.number="add.menu_category_id" class="input">
                    <option v-for="c in choices" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <p v-if="errors.menu_category_id" class="err">{{ errors.menu_category_id }}</p>
                <label class="flabel" for="add-price">{{ priceLabel }}</label>
                <input
                    id="add-price"
                    v-model.number="add.price"
                    class="input"
                    type="number"
                    min="1"
                    :max="maxPrice"
                    step="1000"
                    inputmode="numeric"
                />
                <p v-if="errors.price" class="err">{{ errors.price }}</p>
                <label class="flabel" for="add-desc">Deskripsi untuk tamu</label>
                <textarea id="add-desc" v-model="add.description" class="input" rows="3" maxlength="300" />
                <OptionsEditor
                    v-model="add.options"
                    :library="library"
                    variant="staff"
                    id-prefix="add"
                    :max-price="maxPrice"
                    :hint="optionsHint"
                    :copy-from="withOptions"
                    :disabled="busy"
                    :error="optionsError(errors)"
                />
                <div class="actions">
                    <button type="button" class="btn" :disabled="busy || !add.name || !add.price || incomplete(add.options)" @click="sendAdd">
                        Ajukan menu baru
                    </button>
                    <button type="button" class="chip" :disabled="busy" @click="add.open = false">Batal</button>
                </div>
            </div>
        </section>

        <input v-model="search" class="input search" placeholder="Cari menu…" aria-label="Cari menu" />

        <section v-for="c in shown" :key="c.id" class="card">
            <p class="flabel">{{ c.name }}</p>
            <ul class="items">
                <li v-for="i in c.items" :key="i.id" :class="{ off: i.status !== 'ok' }">
                    <template v-if="editing?.item.id !== i.id">
                        <div class="row">
                            <div class="what">
                                <b>{{ i.name }}</b>
                                <span class="hint">{{ rupiah(i.price) }} · {{ STATUS[i.status] }}</span>
                                <span v-if="i.pending" class="pill wait">{{ i.pending }}</span>
                            </div>
                            <div class="buttons">
                                <button type="button" class="chip" :aria-pressed="i.status === 'kosong'" :disabled="busy" @click="toggle(i)">
                                    {{ i.status === 'ok' ? 'Kosongkan' : 'Buka lagi' }}
                                </button>
                                <button type="button" class="chip" :disabled="busy" @click="edit(i)">Ubah</button>
                            </div>
                        </div>
                    </template>
                    <div v-else class="form">
                        <label class="flabel" :for="`n-${i.id}`">Nama</label>
                        <input :id="`n-${i.id}`" v-model="editing.name" class="input" maxlength="60" />
                        <p v-if="errors.name" class="err">{{ errors.name }}</p>
                        <label class="flabel" :for="`c-${i.id}`">Kategori</label>
                        <select :id="`c-${i.id}`" v-model.number="editing.menu_category_id" class="input">
                            <option v-for="ch in choices" :key="ch.id" :value="ch.id">{{ ch.name }}</option>
                        </select>
                        <label class="flabel" :for="`p-${i.id}`">{{ priceLabel }}</label>
                        <input
                            :id="`p-${i.id}`"
                            v-model.number="editing.price"
                            class="input"
                            type="number"
                            min="1"
                            :max="maxPrice"
                            step="1000"
                            inputmode="numeric"
                        />
                        <p v-if="errors.price" class="err">{{ errors.price }}</p>
                        <p v-if="editing.price !== i.price" class="hint">Harga baru berlaku setelah disetujui back office.</p>
                        <label class="flabel" :for="`d-${i.id}`">Deskripsi untuk tamu</label>
                        <textarea :id="`d-${i.id}`" v-model="editing.description" class="input" rows="3" maxlength="300" />
                        <OptionsEditor
                            v-if="i.options_known"
                            v-model="editing.options"
                            :library="library"
                            variant="staff"
                            :id-prefix="`o-${i.id}`"
                            :max-price="maxPrice"
                            :hint="optionsHint"
                            :copy-from="withOptions.filter((w) => w.id !== i.id)"
                            :disabled="busy"
                            :error="optionsError(errors)"
                        />
                        <p v-else class="hint">Pilihan menu ini ({{ i.options.join(', ') }}) belum tersalin dari Odoo. Ubah setelah sinkron menu.</p>
                        <div class="actions">
                            <button type="button" class="btn" :disabled="busy || incomplete(editing.options)" @click="save">Simpan</button>
                            <button type="button" class="chip" :disabled="busy" @click="editing = null">Batal</button>
                        </div>
                        <button type="button" class="link-bad" :disabled="busy" @click="remove(i)">Hapus menu ini</button>
                    </div>
                </li>
            </ul>
        </section>
        <p v-if="!shown.length" class="card hint">Tidak ada menu yang cocok.</p>

        <section v-if="changes.length" class="card">
            <p class="flabel">Perubahan terakhir</p>
            <ul class="changes">
                <li v-for="ch in changes" :key="ch.id">
                    <span
                        >{{ ch.title }}<small> · {{ ch.who }}, {{ ch.at }}</small></span
                    >
                    <span class="pill" :class="ch.status.key">{{ ch.status.label }}</span>
                </li>
            </ul>
        </section>
    </StaffLayout>
</template>

<style scoped>
.big {
    font-size: 20px;
    font-weight: 800;
}
.summary .hint {
    margin-top: 4px;
}
.search {
    margin: 12px 0;
}
.items {
    display: grid;
}
.items li {
    padding: 10px 0;
    border-top: 1px solid #eee8e3;
}
.items li:first-child {
    border-top: 0;
}
.items li.off .what b {
    color: #8a817a;
    text-decoration: line-through;
}
.row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.what {
    display: grid;
    gap: 2px;
    min-width: 0;
}
.what .pill {
    justify-self: start;
}
.buttons {
    display: flex;
    gap: 6px;
}
.form {
    display: grid;
    gap: 8px;
}
textarea.input {
    resize: vertical;
}
.actions {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 8px;
    align-items: center;
}
.link-bad {
    justify-self: start;
    border: 0;
    background: none;
    padding: 6px 0;
    color: #b42318;
    font-weight: 600;
    text-decoration: underline;
}
.changes {
    display: grid;
    gap: 8px;
    margin-top: 6px;
}
.changes li {
    display: flex;
    justify-content: space-between;
    gap: 8px;
    font-size: 14px;
}
.changes small {
    color: #6b625b;
}
</style>
