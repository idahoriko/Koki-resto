<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { shrinkPhoto } from '@/lib/photo';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';

type Line = { move_id: number; product: string; uom: string; ordered: number };

const props = defineProps<{
    device: { name: string; kind: 'phone' | 'tablet'; outlet: string };
    staff: { name: string };
    receipt: { id: number; supplier: string; origin: string; lines: Line[] };
    photoMaxKb: number;
}>();

const fmt = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });
const parse = (v: string) => {
    const n = Number(String(v).trim().replace(',', '.'));
    return Number.isFinite(n) ? n : NaN;
};

// Starts at the ordered quantity: staff only change what differs from the order.
const received = ref<Record<number, string>>(Object.fromEntries(props.receipt.lines.map((l) => [l.move_id, fmt(l.ordered)])));

const form = useForm({
    client_ref: newClientRef(),
    lines: [] as { move_id: number; received: number }[],
    photo: null as File | null,
    note: '',
});

const diff = (l: Line) => {
    const v = parse(received.value[l.move_id]);
    return Number.isNaN(v) ? 0 : Math.round((v - l.ordered) * 1000) / 1000;
};
const differences = computed(() => props.receipt.lines.filter((l) => diff(l) !== 0).length);
const valid = computed(() => props.receipt.lines.every((l) => parse(received.value[l.move_id]) >= 0));
const anything = computed(() => props.receipt.lines.some((l) => parse(received.value[l.move_id]) > 0));
const ready = computed(() => valid.value && anything.value && form.photo !== null);

function step(l: Line, delta: number) {
    const v = parse(received.value[l.move_id]);
    received.value[l.move_id] = fmt(Math.max(0, Math.round(((Number.isNaN(v) ? 0 : v) + delta) * 1000) / 1000));
}

const preview = ref<string | null>(null);
const preparing = ref(false);
const photoError = ref<string | null>(null);

async function choose(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;

    preparing.value = true;
    photoError.value = null;
    const small = await shrinkPhoto(file);
    preparing.value = false;

    if (small.size > props.photoMaxKb * 1024) {
        photoError.value = 'Foto terlalu besar. Coba foto ulang.';
        return;
    }
    if (preview.value) URL.revokeObjectURL(preview.value);
    preview.value = URL.createObjectURL(small);
    form.photo = small;
}

onBeforeUnmount(() => {
    if (preview.value) URL.revokeObjectURL(preview.value);
});

const lineError = (i: number) => (form.errors as Record<string, string>)[`lines.${i}.received`];

function save() {
    form.transform((d) => ({
        ...d,
        lines: props.receipt.lines.map((l) => ({ move_id: l.move_id, received: parse(received.value[l.move_id]) })),
    })).post(route('staf.receipts.store', props.receipt.id), {
        preserveScroll: true,
        // On failure the same client_ref is kept, so a retry cannot record the delivery twice.
    });
}
</script>

<template>
    <StaffLayout :title="receipt.supplier" :outlet="`Penerimaan ${receipt.origin}`" :staff-name="staff.name" :back="route('staf.receipts.index')">
        <Head :title="`Terima ${receipt.origin}`" />

        <div class="note">Isi jumlah yang <b>benar-benar diterima</b>. Timbang daging sebelum masuk chiller.</div>

        <div class="card list">
            <div v-for="(l, i) in receipt.lines" :key="l.move_id" class="li">
                <div class="what">
                    <b>{{ l.product }}</b>
                    <small>Dipesan {{ fmt(l.ordered) }} {{ l.uom }}</small>
                    <small v-if="diff(l)" class="diff" :class="diff(l) < 0 ? 'less' : 'more'">
                        {{ diff(l) > 0 ? '+' : '' }}{{ fmt(diff(l)) }} {{ l.uom }} dari pesanan
                    </small>
                    <span v-if="lineError(i)" class="err">{{ lineError(i) }}</span>
                </div>
                <div class="qty">
                    <div class="stepper">
                        <button type="button" :aria-label="`Kurangi ${l.product}`" @click="step(l, -1)">−</button>
                        <input
                            v-model="received[l.move_id]"
                            class="input"
                            inputmode="decimal"
                            :aria-label="`Jumlah ${l.product} diterima (${l.uom})`"
                        />
                        <button type="button" :aria-label="`Tambah ${l.product}`" @click="step(l, 1)">+</button>
                    </div>
                    <span class="unit">{{ l.uom }}</span>
                </div>
            </div>
        </div>
        <span v-if="form.errors.lines" class="err">{{ form.errors.lines }}</span>
        <span v-if="form.errors.receipt" class="err">{{ form.errors.receipt }}</span>

        <section class="field">
            <label class="photo" :class="{ done: form.photo }" for="f-nota">
                <input id="f-nota" type="file" accept="image/*" capture="environment" @change="choose" />
                <img v-if="preview" :src="preview" alt="Foto surat jalan" />
                <span>{{
                    preparing
                        ? 'Menyiapkan foto…'
                        : form.photo
                          ? 'Foto surat jalan terlampir ✓ (ketuk untuk ganti)'
                          : 'Foto surat jalan / nota (wajib)'
                }}</span>
            </label>
            <span v-if="photoError || form.errors.photo" class="err">{{ photoError ?? form.errors.photo }}</span>
        </section>

        <div v-if="differences" class="note warn">
            <b>{{ differences }} barang berbeda dari pesanan.</b> Selisihnya dicatat di penerimaan untuk purchasing; kekurangan menjadi kiriman
            susulan.
        </div>

        <section class="field">
            <label class="flabel" for="r-note">Catatan (opsional)</label>
            <textarea id="r-note" v-model="form.note" class="input" rows="2" maxlength="500" placeholder="Misalnya: 1 dus kentang penyok" />
        </section>

        <template #foot>
            <button class="btn" :disabled="!ready || preparing || form.processing" @click="save">
                {{ form.processing ? 'Menyimpan…' : 'Simpan penerimaan' }}
            </button>
        </template>
    </StaffLayout>
</template>

<style scoped>
.note {
    background: var(--surface);
    border: 1px solid var(--line);
    border-left: 4px solid var(--bara);
    border-radius: 12px;
    padding: 10px 12px;
    font-size: 14px;
}
.note.warn {
    border-left-color: var(--api);
}
.list {
    padding: 4px 12px;
    display: grid;
}
.li {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 12px 0;
    border-top: 1px solid var(--line);
}
.li:first-child {
    border-top: 0;
}
.what {
    min-width: 0;
    flex: 1 1 140px;
}
.what b,
.what small {
    display: block;
}
.what small {
    color: var(--muted);
    font-size: 13px;
}
.what .diff {
    font-weight: 700;
}
.what .diff.less {
    color: var(--bad);
}
.what .diff.more {
    color: var(--wait);
}
.qty {
    display: flex;
    align-items: center;
    gap: 6px;
}
.unit {
    min-width: 2.5em;
    color: var(--muted);
    font-size: 13px;
}
.stepper {
    display: grid;
    grid-template-columns: 44px 84px 44px;
    gap: 6px;
}
.stepper button {
    border-radius: 10px;
    background: var(--bg);
    border: 1px solid var(--line);
    font-size: 22px;
    font-weight: 700;
    min-height: 44px;
}
.stepper .input {
    text-align: center;
    font-size: 18px;
    font-weight: 700;
    padding: 8px 4px;
}
.photo {
    display: grid;
    justify-items: center;
    gap: 8px;
    border: 2px dashed var(--line);
    border-radius: 14px;
    padding: 18px 12px;
    text-align: center;
    font-weight: 700;
    color: var(--muted);
    background: var(--surface);
    cursor: pointer;
}
.photo.done {
    border-style: solid;
    border-color: var(--ok);
    color: var(--ok);
}
.photo input {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
}
.photo img {
    max-height: 160px;
    border-radius: 8px;
}
</style>
