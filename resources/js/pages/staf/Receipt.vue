<script setup lang="ts">
import PhotoField from '@/components/staf/PhotoField.vue';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { submit } from '@/lib/outbox';
import { offlineLock } from '@/lib/staffLock';
import { type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Line = { move_id: number; product: string; uom: string; ordered: number };

const props = defineProps<{
    device: { name: string; kind: 'phone' | 'tablet' | 'station' | 'kitchen' | 'bar' | 'barista' | 'pastry' | 'cashier' | 'pass' | 'printer'; outlet: string };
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

const lineError = (i: number) => (form.errors as Record<string, string>)[`lines.${i}.received`];

const page = usePage<SharedData>();
const saving = ref(false);
const kept = ref<string | null>(null);
const failure = ref<string | null>(null);

/** Saved through the device queue (lib/outbox.ts), like Catat waste: kept on the device first, then sent. */
async function save() {
    if (saving.value || kept.value) return;
    saving.value = true;
    failure.value = null;
    form.clearErrors();

    const lines = props.receipt.lines.map((l) => ({ move_id: l.move_id, received: parse(received.value[l.move_id]) }));
    const { result, kept: stored } = await submit({
        client_ref: form.client_ref,
        kind: 'receipt',
        url: route('staf.receipts.store', props.receipt.id),
        fields: { client_ref: form.client_ref, lines, note: form.note || null },
        photo: form.photo,
        pass: page.props.staffPass ?? '',
        saved_at: Date.now(),
        label: `Terima ${props.receipt.origin} (${props.receipt.supplier})`,
        staff: props.staff.name,
        state: 'waiting',
        error: null,
        attempts: 0,
    });
    saving.value = false;

    if (result.kind === 'saved') {
        router.visit(result.body.locked ? route('staf.login') : route('staf.home'));
    } else if (result.kind === 'invalid') {
        // On failure the same client_ref is kept, so a retry cannot record the delivery twice.
        // Field names as the server sends them (also lines.0.received); the form shows the ones it knows.
        form.setError(result.errors as never);
        failure.value = result.message;
    } else if (result.kind === 'refused') {
        failure.value = result.message;
    } else if (stored) {
        kept.value = `Penerimaan ${props.receipt.origin} tersimpan di HP. Dikirim otomatis saat ada sinyal.`;
        if (props.device.kind === 'tablet') offlineLock.value = `Penerimaan ${props.receipt.origin}.`;
    } else {
        failure.value = 'Belum ada sinyal, dan perangkat ini tidak bisa menyimpan antrean. Coba lagi saat ada sinyal.';
    }
}
</script>

<template>
    <StaffLayout :title="receipt.supplier" :outlet="`Penerimaan ${receipt.origin}`" :staff-name="staff.name" :back="route('staf.receipts.index')">
        <Head :title="`Terima ${receipt.origin}`" />

        <div v-if="kept" class="note kept" role="status">{{ kept }}</div>
        <div v-if="failure" class="note fail" role="alert">{{ failure }}</div>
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
            <PhotoField
                id="f-nota"
                v-model="form.photo"
                label="Foto surat jalan / nota (wajib)"
                done-label="Foto surat jalan terlampir"
                :max-kb="photoMaxKb"
                :error="form.errors.photo"
            />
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
            <button class="btn" :disabled="!ready || saving || kept !== null" @click="save">
                {{ kept ? 'Tersimpan di HP' : saving ? 'Menyimpan…' : 'Simpan penerimaan' }}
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
.note.kept {
    background: var(--wait-soft);
    color: var(--wait);
    border-color: var(--wait);
    font-weight: 600;
}
.note.fail {
    background: var(--bad-soft);
    color: var(--bad);
    border-color: var(--bad);
    font-weight: 600;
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
</style>
