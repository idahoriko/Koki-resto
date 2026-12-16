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
    // Outlet dates from the server (Y-m-d), so a wrong device clock still offers the right days.
    dates: { today: string; tomorrow: string; max: string };
}>();

// Kept on the device until sent, with its client_ref, so the tablet lock does not lose a half-filled request.
type Draft = { client_ref: string; quantities: Record<string, string>; needed_by: string; note: string };
const draftKey = `koki-minta:${props.device.outlet}`;
const draft = loadDraft<Draft>(draftKey);
const known = new Set(props.products.map((p) => String(p.id)));
const quantities = ref<Record<string, string>>(
    Object.fromEntries(Object.entries(draft?.quantities ?? {}).filter(([id, v]) => known.has(id) && v !== '')),
);
const restored = Object.keys(quantities.value).length > 0;

const inRange = (d: string | undefined) => !!d && d >= props.dates.today && d <= props.dates.max;

const form = useForm({
    client_ref: draft?.client_ref ?? newClientRef(),
    lines: [] as { product_id: number; quantity: number }[],
    needed_by: inRange(draft?.needed_by) ? draft!.needed_by : props.dates.tomorrow,
    note: draft?.note ?? '',
});

watch(
    [quantities, () => form.needed_by, () => form.note],
    () => saveDraft(draftKey, { client_ref: form.client_ref, quantities: quantities.value, needed_by: form.needed_by, note: form.note }),
    { deep: true },
);

// Dates are handled as plain Y-m-d strings; noon UTC keeps the day the same in any device timezone.
const asDate = (d: string) => new Date(`${d}T12:00:00Z`);
const addDays = (d: string, n: number) => new Date(asDate(d).getTime() + n * 86400000).toISOString().slice(0, 10);
const dayLabel = (d: string) => asDate(d).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });
const quickDays = computed(() =>
    [
        { label: 'Besok', date: props.dates.tomorrow },
        { label: 'Lusa', date: addDays(props.dates.tomorrow, 1) },
    ].filter((d) => inRange(d.date)),
);

const parse = (v: string | undefined) => (v === undefined || v.trim() === '' ? null : Number(v.trim().replace(',', '.')));
const chosen = computed(() => props.products.filter((p) => parse(quantities.value[p.id]) !== null));
const invalid = computed(() => chosen.value.filter((p) => !(Number(parse(quantities.value[p.id])) > 0)));

const PICKED = 'Dipilih';
const categories = computed(() => [...new Set(props.products.map((p) => p.category ?? 'Lainnya'))]);
const category = ref<string>(restored ? PICKED : (categories.value[0] ?? 'Lainnya'));
// The picked view is fixed when opened, so a row does not vanish while its amount is being retyped.
const pickedIds = ref<number[]>(chosen.value.map((p) => p.id));
function showPicked() {
    pickedIds.value = chosen.value.map((p) => p.id);
    category.value = PICKED;
}
const search = ref('');
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (q) return props.products.filter((p) => p.name.toLowerCase().includes(q)).slice(0, 50);
    if (category.value === PICKED) return props.products.filter((p) => pickedIds.value.includes(p.id));
    return props.products.filter((p) => (p.category ?? 'Lainnya') === category.value);
});

const errors = computed(() => [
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
        offline.value = 'Belum terkirim karena sinyal putus. Permintaan tetap tersimpan di HP; tekan Kirim lagi saat ada sinyal.';
        event.preventDefault();
    });
    const lines = chosen.value.map((p) => ({ product_id: p.id, quantity: Number(parse(quantities.value[p.id])) }));
    form.transform((d) => ({ ...d, lines })).post(route('staf.request.store'), {
        preserveScroll: true,
        onFinish: () => stop(),
        onSuccess: (visit) => {
            // Only drop the draft when the server confirms this exact request was stored (not when the PIN lock
            // sent us to the login screen instead).
            if ((visit.props as unknown as SharedData).flash?.saved === form.client_ref) clearDraft(draftKey);
        },
    });
}
</script>

<template>
    <StaffLayout title="Minta barang" :outlet="device.outlet" :staff-name="staff.name" :back="route('staf.home')">
        <Head title="Minta barang" />

        <div v-if="offline" class="note-fail" role="alert">{{ offline }}</div>

        <p class="hint">Isi barang dan jumlah yang dibutuhkan. Purchasing memilih supplier dan memesannya.</p>
        <p v-if="restored" class="hint">Melanjutkan permintaan yang belum terkirim di perangkat ini.</p>

        <section class="field">
            <span class="flabel">Dibutuhkan</span>
            <div class="chips">
                <button
                    v-for="d in quickDays"
                    :key="d.date"
                    type="button"
                    class="chip"
                    :aria-pressed="form.needed_by === d.date"
                    @click="form.needed_by = d.date"
                >
                    {{ d.label }}
                </button>
                <input v-model="form.needed_by" type="date" class="input date" :min="dates.today" :max="dates.max" aria-label="Tanggal lain" />
            </div>
            <span class="when">{{ form.needed_by ? dayLabel(form.needed_by) : 'Pilih tanggal' }}</span>
            <span v-if="form.errors.needed_by" class="err">{{ form.errors.needed_by }}</span>
        </section>

        <input v-model="search" class="input" placeholder="Cari barang…" autocomplete="off" aria-label="Cari barang" />

        <div v-if="!search.trim()" class="chips">
            <button v-if="chosen.length" type="button" class="chip" :aria-pressed="category === PICKED" @click="showPicked">
                {{ PICKED }} <small>{{ chosen.length }}</small>
            </button>
            <button v-for="c in categories" :key="c" type="button" class="chip" :aria-pressed="category === c" @click="category = c">
                {{ c }}
            </button>
        </div>

        <div class="card list">
            <div v-for="p in shown" :key="p.id" class="li">
                <div class="what">
                    <b>{{ p.name }}</b>
                    <small v-if="parse(quantities[p.id]) !== null" class="ok">Diminta</small>
                </div>
                <div class="qty">
                    <input
                        v-model="quantities[p.id]"
                        class="input mono"
                        inputmode="decimal"
                        placeholder="–"
                        :aria-label="`Jumlah ${p.name} (${p.uom})`"
                        :aria-invalid="invalid.includes(p)"
                    />
                    <span class="unit">{{ p.uom }}</span>
                </div>
            </div>
            <p v-if="!shown.length" class="hint pad">
                {{ category === PICKED && !search.trim() ? 'Belum ada barang dipilih.' : 'Barang tidak ditemukan.' }}
            </p>
        </div>

        <span v-for="e in errors" :key="e" class="err">{{ e }}</span>

        <section class="field">
            <label class="flabel" for="m-note">Catatan untuk purchasing (opsional)</label>
            <textarea id="m-note" v-model="form.note" class="input" rows="2" maxlength="500" placeholder="Misalnya: untuk acara Sabtu" />
        </section>

        <template #foot>
            <button class="btn" :disabled="!chosen.length || invalid.length > 0 || !form.needed_by || form.processing" @click="save">
                {{ form.processing ? 'Mengirim…' : chosen.length ? `Kirim permintaan (${chosen.length} barang)` : 'Isi jumlah barang yang diminta' }}
            </button>
        </template>
    </StaffLayout>
</template>

<style scoped>
.date {
    width: auto;
    padding: 8px 10px;
}
.when {
    font-weight: 700;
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
.what small.ok {
    color: var(--ok);
    font-size: 12.5px;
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
