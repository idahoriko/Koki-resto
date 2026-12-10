<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';

export type OccupiedBill = { id: number; label: string; guests: string[]; items: number; total: number; paid: boolean };
export type Occupied = { id: number; table_id: number; table: string; takeaway: boolean; since: string; bills: OccupiedBill[] };

const props = defineProps<{
    tables: Occupied[];
    freeTables: { id: number; label: string }[];
    managers: { id: number; name: string }[];
}>();

const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
const busy = ref(false);
const error = reactive<Record<number, string>>({});
const post = (url: string, data: Record<string, unknown>, id: number, after: () => void) => {
    busy.value = true;
    delete error[id];
    router.post(url, data, {
        preserveScroll: true,
        onSuccess: after,
        onError: (e) => (error[id] = Object.values(e)[0] ?? 'Belum tersimpan. Coba lagi.'),
        onFinish: () => (busy.value = false),
    });
};

// Paid: one tap asks again, so a bill is not marked paid by a stray touch.
const paying = ref<number | null>(null);
const pay = (t: Occupied, b: OccupiedBill) => {
    if (paying.value !== b.id) return (paying.value = b.id);
    post(route('staf.occupied.pay', b.id), {}, t.id, () => (paying.value = null));
};

const open = ref<{ id: number; what: 'pindah' | 'buka' } | null>(null);
const target = ref<number | null>(null);
const picked = ref<number[]>([]);
const manager = ref<number | null>(null);
const pin = ref('');
const reason = ref('');
const start = (t: Occupied, what: 'pindah' | 'buka') => {
    open.value = open.value?.id === t.id && open.value.what === what ? null : { id: t.id, what };
    target.value = null;
    picked.value = t.bills.filter((b) => !b.paid).map((b) => b.id);
    manager.value = props.managers.length === 1 ? props.managers[0].id : null;
    pin.value = '';
    reason.value = '';
};
const unpaid = (t: Occupied) => t.bills.filter((b) => !b.paid);
const move = (t: Occupied) => {
    const all = picked.value.length === unpaid(t).length;
    post(route('staf.occupied.move', t.id), { table_id: target.value, bill_ids: all ? null : picked.value }, t.id, () => (open.value = null));
};
const unlock = (t: Occupied) =>
    post(route('staf.occupied.unlock', t.id), { manager_id: manager.value, pin: pin.value, reason: reason.value }, t.id, () => (open.value = null));
</script>

<template>
    <p v-if="!tables.length" class="card hint">
        Belum ada meja terisi. Meja terisi sejak pesanan pertamanya dikonfirmasi sampai semua tagihannya lunas.
    </p>
    <div v-else class="occ-grid">
        <article v-for="t in tables" :key="t.id" class="card occ">
            <header>
                <b>{{ t.table }}</b>
                <small>{{ t.takeaway ? 'dipesan' : 'terisi sejak' }} {{ t.since }}</small>
            </header>
            <ul>
                <li v-for="b in t.bills" :key="b.id" :class="{ paid: b.paid }">
                    <div>
                        <b>{{ b.label }}</b>
                        <small>{{ [b.guests.join(', '), `${b.items} porsi`].filter(Boolean).join(' · ') }}</small>
                    </div>
                    <span class="sum">{{ rupiah(b.total) }}</span>
                    <span v-if="b.paid" class="tag">Lunas</span>
                    <button v-else type="button" class="occ-btn ok" :disabled="busy" @click="pay(t, b)">
                        {{ paying === b.id ? 'Yakin lunas?' : 'Sudah bayar' }}
                    </button>
                </li>
            </ul>

            <div v-if="open?.id === t.id && open.what === 'pindah'" class="occ-form">
                <p class="flabel">Pindah ke meja kosong</p>
                <select v-model="target" class="input" aria-label="Meja tujuan">
                    <option :value="null" disabled>Pilih meja</option>
                    <option v-for="f in freeTables" :key="f.id" :value="f.id">{{ f.label }}</option>
                </select>
                <template v-if="unpaid(t).length > 1">
                    <p class="flabel">Tagihan yang pindah</p>
                    <label v-for="b in unpaid(t)" :key="b.id" class="check">
                        <input v-model="picked" type="checkbox" :value="b.id" />
                        {{ b.label }}<template v-if="b.guests.length"> ({{ b.guests.join(', ') }})</template>
                    </label>
                </template>
                <button type="button" class="btn" :disabled="busy || !target || !picked.length" @click="move(t)">Pindahkan</button>
            </div>

            <div v-if="open?.id === t.id && open.what === 'buka'" class="occ-form">
                <p class="flabel">Buka kunci meja (persetujuan manager)</p>
                <input v-model="reason" class="input" maxlength="200" placeholder="Alasan, mis. sudah bayar di kasir" />
                <select v-model="manager" class="input" aria-label="Manager">
                    <option :value="null" disabled>Pilih manager</option>
                    <option v-for="m in managers" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
                <input v-model="pin" class="input" type="password" inputmode="numeric" maxlength="12" placeholder="PIN manager" autocomplete="off" />
                <button type="button" class="btn bad" :disabled="busy || !manager || !pin || !reason.trim()" @click="unlock(t)">Buka kunci</button>
            </div>

            <p v-if="error[t.id]" class="err" role="alert">{{ error[t.id] }}</p>
            <div class="occ-actions">
                <button v-if="!t.takeaway" type="button" class="occ-btn" @click="start(t, 'pindah')">Pindah meja</button>
                <button v-if="managers.length" type="button" class="occ-btn" @click="start(t, 'buka')">Buka kunci</button>
            </div>
        </article>
    </div>
</template>

<style scoped>
.occ-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
    gap: 14px;
    align-items: start;
}
.occ {
    display: grid;
    gap: 10px;
}
.occ header {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    font-size: 18px;
}
.occ small {
    display: block;
    color: var(--muted);
    font-size: 13px;
}
.occ ul {
    display: grid;
    gap: 8px;
}
.occ li {
    display: grid;
    grid-template-columns: 1fr auto auto;
    gap: 10px;
    align-items: center;
    padding-top: 8px;
    border-top: 1px solid var(--line);
}
.occ li.paid {
    opacity: 0.55;
}
.sum {
    font-weight: 700;
}
.tag {
    font-size: 12px;
    font-weight: 700;
    color: var(--ok);
}
.occ-btn {
    border: 1px solid var(--line);
    border-radius: 10px;
    padding: 8px 12px;
    font-weight: 700;
    background: var(--surface);
}
.occ-btn.ok {
    background: var(--ok-soft);
    color: var(--ok);
    border-color: transparent;
}
.occ-form {
    display: grid;
    gap: 8px;
}
.check {
    display: flex;
    gap: 8px;
    align-items: center;
}
.occ-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
</style>
