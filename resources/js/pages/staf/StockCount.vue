<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import { clearDraft, loadDraft, saveDraft } from '@/lib/draft';
import { type SharedData } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Product = { id: number; name: string; uom: string; category: string | null };

const props = defineProps<{
    device: { name: string; kind: 'phone' | 'tablet' | 'station' | 'kitchen' | 'bar' | 'barista' | 'pastry' | 'cashier' | 'pass' | 'printer'; outlet: string };
    staff: { name: string };
    products: Product[];
}>();

// Counting a chiller takes longer than the tablet's idle lock, so the count lives on the device until it is sent.
// The draft keeps its client_ref: sending it again after a lost answer cannot record it twice.
type Draft = { client_ref: string; counts: Record<string, string>; note: string };
const draftKey = `koki-hitung:${props.device.outlet}`;

const draft = loadDraft<Draft>(draftKey);
const known = new Set(props.products.map((p) => String(p.id)));
const counts = ref<Record<string, string>>(Object.fromEntries(Object.entries(draft?.counts ?? {}).filter(([id, v]) => known.has(id) && v !== '')));
const restored = Object.keys(counts.value).length > 0;

const form = useForm({
    client_ref: draft?.client_ref ?? newClientRef(),
    lines: [] as { product_id: number; counted: number }[],
    note: draft?.note ?? '',
});

watch([counts, () => form.note], () => saveDraft(draftKey, { client_ref: form.client_ref, counts: counts.value, note: form.note }), { deep: true });

const parse = (v: string | undefined) => (v === undefined || v.trim() === '' ? null : Number(v.trim().replace(',', '.')));
const filled = computed(() => props.products.filter((p) => parse(counts.value[p.id]) !== null));
const invalid = computed(() => filled.value.filter((p) => !(Number(parse(counts.value[p.id])) >= 0)));

const categories = computed(() => [...new Set(props.products.map((p) => p.category ?? 'Lainnya'))]);
const category = ref<string>(categories.value[0] ?? 'Lainnya');
const search = ref('');
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    return q
        ? props.products.filter((p) => p.name.toLowerCase().includes(q)).slice(0, 50)
        : props.products.filter((p) => (p.category ?? 'Lainnya') === category.value);
});
const doneIn = (c: string) => props.products.filter((p) => (p.category ?? 'Lainnya') === c && parse(counts.value[p.id]) !== null).length;

const lineErrors = computed(() => [
    ...new Set(
        Object.entries(form.errors as Record<string, string>)
            .filter(([k]) => k.startsWith('lines'))
            .map(([, v]) => v),
    ),
]);

const offline = ref<string | null>(null);

function save() {
    offline.value = null;
    // Without signal Inertia raises an exception instead of a response; the draft stays on the device.
    const stop = router.on('exception', (event) => {
        offline.value = 'Belum terkirim karena sinyal putus. Hitungan tetap tersimpan di HP; tekan Kirim lagi saat ada sinyal.';
        event.preventDefault();
    });
    const lines = filled.value.map((p) => ({ product_id: p.id, counted: Number(parse(counts.value[p.id])) }));
    form.transform((d) => ({ ...d, lines })).post(route('staf.count.store'), {
        preserveScroll: true,
        onFinish: () => stop(),
        onSuccess: (visit) => {
            // Only drop the draft when the server confirms this exact count was stored (not when the PIN lock
            // sent us to the login screen instead).
            if ((visit.props as unknown as SharedData).flash?.saved === form.client_ref) clearDraft(draftKey);
        },
    });
}
</script>

<template>
    <StaffLayout title="Hitung stok" :outlet="device.outlet" :staff-name="staff.name" :back="route('staf.home')">
        <Head title="Hitung stok" />

        <div v-if="offline" class="note-fail" role="alert">{{ offline }}</div>

        <div class="note"><b>Hitung buta.</b> Stok di sistem sengaja disembunyikan. Selisihnya diperiksa back office.</div>
        <p v-if="restored" class="hint">Melanjutkan hitungan yang belum terkirim di perangkat ini.</p>

        <section class="field">
            <span class="flabel">{{ filled.length }} dari {{ products.length }} barang sudah dihitung</span>
            <div class="prog" aria-hidden="true"><i :style="{ width: `${products.length ? (filled.length / products.length) * 100 : 0}%` }" /></div>
        </section>

        <input v-model="search" class="input" placeholder="Cari barang…" autocomplete="off" aria-label="Cari barang" />

        <div v-if="!search.trim()" class="chips">
            <button v-for="c in categories" :key="c" type="button" class="chip" :aria-pressed="category === c" @click="category = c">
                {{ c }} <small>{{ doneIn(c) }}/{{ products.filter((p) => (p.category ?? 'Lainnya') === c).length }}</small>
            </button>
        </div>

        <div class="card list">
            <div v-for="p in shown" :key="p.id" class="li">
                <div class="what">
                    <b>{{ p.name }}</b>
                    <small :class="{ ok: parse(counts[p.id]) !== null }">{{ parse(counts[p.id]) !== null ? 'Sudah dihitung' : 'Belum' }}</small>
                </div>
                <div class="qty">
                    <input
                        v-model="counts[p.id]"
                        class="input mono"
                        inputmode="decimal"
                        placeholder="–"
                        :aria-label="`Jumlah ${p.name} (${p.uom})`"
                        :aria-invalid="invalid.includes(p)"
                    />
                    <span class="unit">{{ p.uom }}</span>
                </div>
            </div>
            <p v-if="!shown.length" class="hint pad">Barang tidak ditemukan.</p>
        </div>

        <p class="hint">Kosongkan barang yang tidak dihitung; stoknya tidak diubah. Isi 0 bila barangnya habis.</p>
        <span v-for="e in lineErrors" :key="e" class="err">{{ e }}</span>

        <section class="field">
            <label class="flabel" for="c-note">Catatan (opsional)</label>
            <textarea id="c-note" v-model="form.note" class="input" rows="2" maxlength="500" placeholder="Misalnya: chiller 2 belum dihitung" />
        </section>

        <template #foot>
            <button class="btn" :disabled="!filled.length || invalid.length > 0 || form.processing" @click="save">
                {{
                    form.processing ? 'Mengirim…' : filled.length ? `Kirim hasil hitung (${filled.length} barang)` : 'Isi jumlah barang yang dihitung'
                }}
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
.prog {
    height: 8px;
    border-radius: 999px;
    background: var(--line);
    overflow: hidden;
}
.prog i {
    display: block;
    height: 100%;
    background: var(--ok);
    transition: width 0.2s;
}
.chip small {
    color: var(--muted);
    font-weight: 600;
}
.chip[aria-pressed='true'] small {
    color: inherit;
    opacity: 0.75;
}
.list {
    padding: 4px 12px;
    display: grid;
}
.li {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 10px 0;
    border-top: 1px solid var(--line);
}
.li:first-child {
    border-top: 0;
}
.what {
    min-width: 0;
}
.what b,
.what small {
    display: block;
}
.what small {
    color: var(--muted);
    font-size: 12.5px;
}
.what small.ok {
    color: var(--ok);
    font-weight: 700;
}
.qty {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: none;
}
.qty .input {
    width: 96px;
    text-align: right;
    font-size: 18px;
    font-weight: 700;
    padding: 10px;
}
.qty .input[aria-invalid='true'] {
    border-color: var(--bad);
}
.mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}
.unit {
    min-width: 2.2em;
    color: var(--muted);
    font-size: 13px;
}
.pad {
    padding: 10px 0;
}
</style>
