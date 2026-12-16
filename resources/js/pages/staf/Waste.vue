<script setup lang="ts">
import PhotoField from '@/components/staf/PhotoField.vue';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { submit } from '@/lib/outbox';
import { offlineLock } from '@/lib/staffLock';
import { type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Product = { id: number; name: string; uom: string; unit_cost: number; category: string | null };

const props = defineProps<{
    device: { name: string; kind: 'phone' | 'tablet' | 'station' | 'kitchen' | 'bar' | 'barista' | 'pastry' | 'cashier' | 'pass' | 'printer'; outlet: string };
    staff: { name: string };
    products: Product[];
    reasons: string[];
    approvalThreshold: number;
    photoThreshold: number;
    photoMaxKb: number;
}>();

const search = ref('');
const form = useForm({
    client_ref: newClientRef(),
    product_id: null as number | null,
    quantity: '' as string,
    reason: null as string | null,
    note: '',
    photo: null as File | null,
});

const product = computed(() => props.products.find((p) => p.id === form.product_id));
const matches = computed(() => {
    const q = search.value.trim().toLowerCase();
    const list = q ? props.products.filter((p) => p.name.toLowerCase().includes(q) || p.category?.toLowerCase().includes(q)) : props.products;
    return list.slice(0, 30);
});
const qty = computed(() => Number(String(form.quantity).replace(',', '.')) || 0);
// Display only. The server recalculates the value from the product cost when saving.
const estimate = computed(() => (product.value ? Math.round(qty.value * product.value.unit_cost) : 0));
const rupiah = (n: number) => 'Rp ' + n.toLocaleString('id-ID');
// The server checks the photo rule again on its own value.
const needsPhoto = computed(() => estimate.value > props.photoThreshold);
const ready = computed(() => product.value && qty.value > 0 && form.reason && (!needsPhoto.value || form.photo));

function step(delta: number) {
    const next = Math.max(0, Math.round((qty.value + delta) * 1000) / 1000);
    form.quantity = String(next).replace('.', ',');
}

function pick(p: Product) {
    form.product_id = p.id;
    search.value = '';
    if (!form.quantity) form.quantity = '1';
}

const page = usePage<SharedData>();
const saving = ref(false);
const kept = ref<string | null>(null);
const failure = ref<string | null>(null);
const fmtQty = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });

/**
 * Saved through the device queue (lib/outbox.ts): kept on the device first, then sent. Without signal it stays and
 * goes later; the same client_ref makes sending again safe.
 */
async function save() {
    if (!product.value || saving.value) return;
    saving.value = true;
    kept.value = failure.value = null;
    form.clearErrors();

    const label = `Waste ${product.value.name} ${fmtQty(qty.value)} ${product.value.uom}`;
    const { result, kept: stored } = await submit({
        client_ref: form.client_ref,
        kind: 'waste',
        url: route('staf.waste.store'),
        fields: { client_ref: form.client_ref, product_id: form.product_id, quantity: qty.value, reason: form.reason, note: form.note || null },
        photo: form.photo,
        pass: page.props.staffPass ?? '',
        saved_at: Date.now(),
        label,
        staff: props.staff.name,
        state: 'waiting',
        error: null,
        attempts: 0,
    });
    saving.value = false;

    if (result.kind === 'saved') {
        // The server put the notice in the session; the tablet is locked when it says so.
        router.visit(result.body.locked ? route('staf.login') : route('staf.home'));
    } else if (result.kind === 'invalid') {
        // Same client_ref on purpose: fixing and saving again cannot make a second record.
        // Field names as the server sends them (also lines.0.received); the form shows the ones it knows.
        form.setError(result.errors as never);
        failure.value = result.message;
    } else if (result.kind === 'refused') {
        failure.value = result.message;
    } else if (stored) {
        kept.value = `${label} tersimpan di HP. Dikirim otomatis saat ada sinyal.`;
        form.reset();
        form.client_ref = newClientRef();
        if (props.device.kind === 'tablet') offlineLock.value = `${label}.`;
    } else {
        failure.value = 'Belum ada sinyal, dan perangkat ini tidak bisa menyimpan antrean. Coba lagi saat ada sinyal.';
    }
}
</script>

<template>
    <StaffLayout title="Catat waste" :outlet="device.outlet" :staff-name="staff.name" :back="route('staf.home')">
        <Head title="Catat waste" />

        <div v-if="kept" class="note-kept" role="status">{{ kept }}</div>
        <div v-if="failure" class="note-fail" role="alert">{{ failure }}</div>

        <section class="field">
            <label class="flabel" for="w-search">Bahan apa?</label>
            <div v-if="product" class="card picked">
                <div>
                    <b>{{ product.name }}</b
                    ><small>{{ [product.category, `per ${product.uom}`].filter(Boolean).join(' · ') }}</small>
                </div>
                <button type="button" class="chip" @click="form.product_id = null">Ganti</button>
            </div>
            <template v-else>
                <input id="w-search" v-model="search" class="input" placeholder="Cari bahan…" autocomplete="off" />
                <ul class="card list">
                    <li v-for="p in matches" :key="p.id">
                        <button type="button" @click="pick(p)">
                            {{ p.name }}<small>{{ [p.category, p.uom].filter(Boolean).join(' · ') }}</small>
                        </button>
                    </li>
                    <li v-if="!matches.length" class="hint">Bahan tidak ditemukan.</li>
                </ul>
            </template>
            <span v-if="form.errors.product_id" class="err">{{ form.errors.product_id }}</span>
        </section>

        <section class="field">
            <label class="flabel" for="w-qty">Jumlah{{ product ? ` (${product.uom})` : '' }}</label>
            <div class="stepper">
                <button type="button" aria-label="Kurangi" @click="step(-1)">−</button>
                <input id="w-qty" v-model="form.quantity" class="input" inputmode="decimal" placeholder="0" />
                <button type="button" aria-label="Tambah" @click="step(1)">+</button>
            </div>
            <span v-if="form.errors.quantity" class="err">{{ form.errors.quantity }}</span>
            <p v-if="estimate" class="hint">
                Perkiraan nilai <b>{{ rupiah(estimate) }}</b>
                <template v-if="estimate > approvalThreshold"> · di atas batas, perlu persetujuan back office</template>
            </p>
        </section>

        <section v-if="product" class="field">
            <PhotoField
                id="w-photo"
                v-model="form.photo"
                :label="needsPhoto ? `Foto bahan (wajib di atas ${rupiah(photoThreshold)})` : 'Foto bahan (opsional)'"
                done-label="Foto bahan terlampir"
                :max-kb="photoMaxKb"
                :error="form.errors.photo"
            />
        </section>

        <section class="field">
            <span class="flabel">Alasan</span>
            <div class="chips">
                <button v-for="r in reasons" :key="r" type="button" class="chip" :aria-pressed="form.reason === r" @click="form.reason = r">
                    {{ r }}
                </button>
            </div>
            <span v-if="form.errors.reason" class="err">{{ form.errors.reason }}</span>
        </section>

        <section class="field">
            <label class="flabel" for="w-note">Catatan (opsional)</label>
            <textarea id="w-note" v-model="form.note" class="input" rows="2" maxlength="500" placeholder="Misalnya: meja 7, kematangan kurang" />
        </section>

        <template #foot>
            <button class="btn" :disabled="!ready || saving" @click="save">
                {{ saving ? 'Menyimpan…' : 'Simpan waste' }}
            </button>
        </template>
    </StaffLayout>
</template>

<style scoped>
.picked {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
}
.picked small,
.list small {
    display: block;
    color: var(--muted);
    font-size: 12.5px;
}
.list {
    padding: 4px;
    max-height: 300px;
    overflow: auto;
}
.list button {
    width: 100%;
    text-align: left;
    padding: 10px;
    border-radius: 10px;
}
.list button:active {
    background: var(--bg);
}
.list .hint {
    padding: 10px;
}
.stepper {
    display: grid;
    grid-template-columns: 56px minmax(0, 1fr) 56px;
    gap: 8px;
}
.stepper button {
    border-radius: 10px;
    background: var(--surface);
    border: 1px solid var(--line);
    font-size: 24px;
    font-weight: 700;
}
.stepper .input {
    text-align: center;
    font-size: 20px;
    font-weight: 700;
}
</style>
