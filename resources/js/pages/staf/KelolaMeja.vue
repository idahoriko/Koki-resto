<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

type Table = { id: number; number: number; seats: number; floor: string | null };
type Change = { id: string; title: string; who: string | null; at: string; status: { key: string; label: string } };

const props = defineProps<{
    outlet: string;
    staff: string;
    ready: boolean;
    tables: Table[];
    totals: { tables: number; seats: number };
    nextNumber: number;
    maxSeats: number;
    changes: Change[];
}>();

// The floor's name only helps where an outlet has more than one.
const manyFloors = computed(() => new Set(props.tables.map((t) => t.floor)).size > 1);
const busy = ref(false);
const errors = ref<Record<string, string>>({});
const done = { preserveScroll: true, onFinish: () => (busy.value = false), onError: (e: Record<string, string>) => (errors.value = e) };

// A new table: the next free number, four seats unless changed.
const add = reactive({ open: false, number: props.nextNumber, seats: 4, ref: newClientRef() });
const openAdd = () => Object.assign(add, { open: true, number: props.nextNumber, seats: 4, ref: newClientRef() });
const sendAdd = () => {
    busy.value = true;
    errors.value = {};
    router.post(
        route('staf.tables.store'),
        { client_ref: add.ref, number: add.number, seats: add.seats },
        {
            ...done,
            onSuccess: () => (add.open = false),
        },
    );
};

// One table at a time is open for changes.
const editing = ref<{ table: Table; number: number; seats: number; ref: string } | null>(null);
const edit = (t: Table) => {
    errors.value = {};
    editing.value = { table: t, number: t.number, seats: t.seats, ref: newClientRef() };
};
const saveEdit = () => {
    const e = editing.value;
    if (!e) return;
    busy.value = true;
    errors.value = {};
    router.put(
        route('staf.tables.update', e.table.id),
        { client_ref: e.ref, number: e.number, seats: e.seats },
        {
            ...done,
            onSuccess: () => (editing.value = null),
        },
    );
};
const deactivate = (t: Table) => {
    if (!confirm(`Keluarkan Meja ${t.number} dari denah kasir? Kartu QR-nya tidak bisa dipakai lagi.`)) return;
    busy.value = true;
    errors.value = {};
    router.post(route('staf.tables.deactivate', t.id), { client_ref: newClientRef() }, { ...done, onSuccess: () => (editing.value = null) });
};
const step = (target: { seats: number }, by: number) => (target.seats = Math.min(props.maxSeats, Math.max(1, target.seats + by)));
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Kelola meja" :back="route('staf.home')">
        <Head title="Kelola meja" />

        <section class="card summary">
            <div>
                <p class="big">{{ totals.tables }} meja · {{ totals.seats }} kursi</p>
                <p class="hint">Perubahan langsung dikirim ke denah kasir. Meja baru mendapat kartu QR setelah tersalin.</p>
            </div>
            <Link :href="route('staf.tables.print')" class="chip">Cetak kartu QR</Link>
        </section>

        <p v-if="!ready" class="err">Outlet ini belum punya kasir restoran dengan denah meja di Odoo. Hubungi back office.</p>
        <p v-if="errors.table" class="err">{{ errors.table }}</p>

        <ul class="tables">
            <li v-for="t in tables" :key="t.id" class="card table" :class="{ open: editing?.table.id === t.id }">
                <template v-if="editing?.table.id !== t.id">
                    <div class="row">
                        <div>
                            <b class="num">Meja {{ t.number }}</b>
                            <span class="hint"
                                >{{ t.seats }} kursi<template v-if="manyFloors && t.floor"> · {{ t.floor }}</template></span
                            >
                        </div>
                        <button type="button" class="chip" :disabled="busy" @click="edit(t)">Ubah</button>
                    </div>
                </template>
                <template v-else>
                    <div class="form">
                        <label class="flabel" :for="`n-${t.id}`">Nomor meja</label>
                        <input :id="`n-${t.id}`" v-model.number="editing.number" class="input" type="number" min="1" max="999" inputmode="numeric" />
                        <p v-if="errors.number" class="err">{{ errors.number }}</p>
                        <span class="flabel">Jumlah kursi</span>
                        <div class="stepper">
                            <button type="button" aria-label="Kurangi kursi" @click="step(editing, -1)">−</button>
                            <b>{{ editing.seats }}</b>
                            <button type="button" aria-label="Tambah kursi" @click="step(editing, 1)">+</button>
                        </div>
                        <p v-if="errors.seats" class="err">{{ errors.seats }}</p>
                        <div class="actions">
                            <button type="button" class="btn" :disabled="busy" @click="saveEdit">Simpan</button>
                            <button type="button" class="chip" :disabled="busy" @click="editing = null">Batal</button>
                        </div>
                        <button type="button" class="link-bad" :disabled="busy" @click="deactivate(t)">Keluarkan meja ini dari denah</button>
                    </div>
                </template>
            </li>
        </ul>

        <section v-if="ready" class="card">
            <button v-if="!add.open" type="button" class="btn" :disabled="busy" @click="openAdd">Tambah meja</button>
            <div v-else class="form">
                <label class="flabel" for="add-number">Nomor meja baru</label>
                <input id="add-number" v-model.number="add.number" class="input" type="number" min="1" max="999" inputmode="numeric" />
                <p v-if="errors.number" class="err">{{ errors.number }}</p>
                <span class="flabel">Jumlah kursi</span>
                <div class="stepper">
                    <button type="button" aria-label="Kurangi kursi" @click="step(add, -1)">−</button>
                    <b>{{ add.seats }}</b>
                    <button type="button" aria-label="Tambah kursi" @click="step(add, 1)">+</button>
                </div>
                <p v-if="errors.seats" class="err">{{ errors.seats }}</p>
                <div class="actions">
                    <button type="button" class="btn" :disabled="busy" @click="sendAdd">Tambahkan</button>
                    <button type="button" class="chip" :disabled="busy" @click="add.open = false">Batal</button>
                </div>
            </div>
        </section>

        <section v-if="changes.length" class="card">
            <p class="flabel">Perubahan hari ini</p>
            <ul class="changes">
                <li v-for="c in changes" :key="c.id">
                    <span
                        >{{ c.title }}<small> · {{ c.who }}, {{ c.at }}</small></span
                    >
                    <span class="pill" :class="c.status.key">{{ c.status.label }}</span>
                </li>
            </ul>
        </section>
    </StaffLayout>
</template>

<style scoped>
.summary {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.big {
    font-size: 20px;
    font-weight: 800;
}
.tables {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 10px;
    margin: 12px 0;
}
.table.open {
    grid-column: 1 / -1;
}
.row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.num {
    display: block;
    font-size: 18px;
}
.form {
    display: grid;
    gap: 8px;
}
.stepper {
    display: flex;
    align-items: center;
    gap: 16px;
}
.stepper button {
    width: 48px;
    height: 48px;
    border-radius: 12px;
    border: 1px solid #d9d4cf;
    background: #fff;
    font-size: 22px;
    font-weight: 700;
}
.stepper b {
    min-width: 40px;
    text-align: center;
    font-size: 22px;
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
