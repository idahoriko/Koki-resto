<script setup lang="ts">
import ShiftReportView from '@/components/staf/ShiftReportView.vue';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { type ShiftReport } from '@/types/shift';
import { Head } from '@inertiajs/vue3';

defineProps<{ outlet: string; staff: string; report: ShiftReport }>();
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Ringkasan shift" :back="route('staf.shift.index')">
        <Head title="Ringkasan shift" />

        <section class="card head">
            <p class="big">{{ report.opened_at }} – {{ report.closed_at ?? 'sekarang' }}</p>
            <p class="hint">
                Dibuka {{ report.opened_by ?? '–' }}<template v-if="report.closed_by"> · ditutup {{ report.closed_by }}</template> ·
                {{ report.hours.toLocaleString('id-ID') }} jam
            </p>
            <p v-if="report.note" class="note">Catatan: {{ report.note }}</p>
            <p class="hint">Cocokkan penjualan per kasir dengan laporan kasir sebelum pulang.</p>
        </section>

        <ShiftReportView :report="report" />
    </StaffLayout>
</template>

<style scoped>
.head {
    margin-bottom: 10px;
}
.big {
    font-size: 20px;
    font-weight: 800;
}
.note {
    margin: 6px 0;
    font-weight: 600;
}
</style>
