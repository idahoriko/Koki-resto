<script setup lang="ts">
import ShiftReportView from '@/components/staf/ShiftReportView.vue';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { type ShiftReport, type ShiftStatus, type ShiftWarning } from '@/types/shift';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps<{
    outlet: string;
    staff: string;
    shift: ShiftStatus;
    openItems: ShiftWarning[];
    report: ShiftReport | null;
    past: { id: number; opened: string; closed: string; by: string | null; warnings: number }[];
}>();

const page = usePage<{ errors: Record<string, string> }>();
const busy = ref(false);
const note = ref('');
const showSoFar = ref(false);
const done = { preserveScroll: true, onFinish: () => (busy.value = false) };

const open = () => {
    busy.value = true;
    router.post(route('staf.shift.open'), {}, done);
};
const close = () => {
    const left = props.openItems.map((w) => `${w.label} (${w.count})`).join(', ');
    const ask = left
        ? `Masih ada yang terbuka: ${left}. Tetap tutup shift? Semuanya dicatat di laporan shift.`
        : 'Tutup shift sekarang? Ringkasan shift tampil sesudahnya.';
    if (!confirm(ask)) return;
    busy.value = true;
    router.post(route('staf.shift.close'), { note: note.value }, done);
};
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Shift outlet" :back="route('staf.home')">
        <Head title="Shift outlet" />

        <p v-if="page.props.errors.shift" class="note-fail">{{ page.props.errors.shift }}</p>

        <section v-if="!shift" class="card status">
            <p class="big">Shift belum dibuka</p>
            <p class="hint">Buka shift saat outlet mulai buka. Laporan shift menghitung pesanan, penjualan, dan pembatalan sampai shift ditutup.</p>
            <button type="button" class="btn" :disabled="busy" @click="open">Buka shift</button>
        </section>

        <template v-else>
            <section class="card status">
                <p class="big">Shift dibuka {{ shift.since }}</p>
                <p class="hint">oleh {{ shift.by ?? 'kepala outlet' }}</p>
            </section>

            <section class="card" :class="{ warn: openItems.length }">
                <p class="flabel">Sebelum menutup shift</p>
                <p v-if="!openItems.length" class="ok">Tidak ada yang masih terbuka. Shift siap ditutup.</p>
                <template v-else>
                    <p class="hint">Selesaikan dulu bila bisa. Shift tetap boleh ditutup; yang masih terbuka dicatat di laporan shift.</p>
                    <div v-for="w in openItems" :key="w.key" class="warning">
                        <b>{{ w.label }} ({{ w.count }})</b>
                        <ul>
                            <li v-for="(i, n) in w.items" :key="n">{{ i }}</li>
                        </ul>
                    </div>
                </template>
                <label class="field note">
                    <span class="flabel">Catatan shift (boleh kosong)</span>
                    <textarea v-model="note" class="input" rows="2" maxlength="300" placeholder="Mis. listrik mati 15 menit, printer bar macet" />
                </label>
                <p v-if="page.props.errors.note" class="err">{{ page.props.errors.note }}</p>
                <button type="button" class="btn" :class="{ dark: openItems.length }" :disabled="busy" @click="close">
                    {{ openItems.length ? 'Tetap tutup shift' : 'Tutup shift' }}
                </button>
            </section>

            <section v-if="report">
                <button type="button" class="chip" :aria-pressed="showSoFar" @click="showSoFar = !showSoFar">
                    {{ showSoFar ? 'Sembunyikan' : 'Lihat' }} shift sejauh ini
                </button>
                <ShiftReportView v-if="showSoFar" :report="report" class="so-far" />
            </section>
        </template>

        <section v-if="past.length" class="card">
            <p class="flabel">Shift sebelumnya</p>
            <ul class="log">
                <li v-for="p in past" :key="p.id">
                    <Link :href="route('staf.shift.show', p.id)">
                        {{ p.opened }} – {{ p.closed }}<small>ditutup {{ p.by ?? '' }}</small>
                    </Link>
                    <span v-if="p.warnings" class="pill wait">{{ p.warnings }} catatan</span>
                </li>
            </ul>
        </section>
    </StaffLayout>
</template>

<style scoped>
.card + .card,
section + section {
    margin-top: 10px;
}
.status .big {
    font-size: 22px;
    font-weight: 800;
}
.status .btn {
    margin-top: 12px;
}
.ok {
    color: var(--ok);
    font-weight: 700;
    margin: 6px 0;
}
.warn {
    border-color: var(--bad);
}
.warning {
    padding: 8px 0;
    border-top: 1px solid var(--line);
}
.warning b {
    color: var(--bad);
}
.warning ul {
    margin: 4px 0 0;
    padding-left: 18px;
    list-style: disc;
    font-size: 14px;
}
.note {
    margin: 12px 0;
}
.btn.dark {
    background: var(--arang);
    color: var(--arang-fg);
}
.so-far {
    margin-top: 10px;
}
.log li {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 10px 0;
    border-top: 1px solid var(--line);
}
.log li:first-child {
    border-top: 0;
}
.log small {
    display: block;
    color: var(--muted);
    font-size: 12.5px;
}
</style>
