<script setup lang="ts">
import { minutes, rupiah, type ShiftReport } from '@/types/shift';

// The shift report on a staff screen: what the manager checks before going home.
defineProps<{ report: ShiftReport }>();
</script>

<template>
    <div class="report">
        <section class="card">
            <p class="flabel">Penjualan (sudah di kasir)</p>
            <p class="big">{{ rupiah(report.sales.total) }}</p>
            <p class="hint">
                {{ report.sales.portions }} porsi. Pesanan yang dicatat manual dihitung dari porsi yang sudah dimasukkan di Rekap kasir.
            </p>
            <div v-for="c in report.sales.counters" :key="c.key" class="counter">
                <div class="row head">
                    <b>{{ c.label }}</b
                    ><b>{{ rupiah(c.total) }}</b>
                </div>
                <div v-for="g in c.groups" :key="g.key" class="row">
                    <span>{{ g.label }} · {{ g.orders }} pesanan, {{ g.portions }} porsi</span><span>{{ rupiah(g.total) }}</span>
                </div>
                <p v-if="!c.groups.length" class="hint">Belum ada penjualan.</p>
            </div>
        </section>

        <section class="card">
            <p class="flabel">Pesanan dari QR</p>
            <p class="big">{{ report.orders.placed }}</p>
            <p class="hint">
                {{ report.orders.confirmed }} dikonfirmasi · {{ report.orders.rejected }} ditolak · {{ report.orders.cancelled }} batal tamu<template
                    v-if="report.orders.waiting"
                >
                    · <b class="bad">{{ report.orders.waiting }} belum dikonfirmasi</b></template
                >
            </p>
        </section>

        <section class="card">
            <p class="flabel">Pembatalan</p>
            <p class="big">{{ report.cancelled.qty }} porsi · {{ rupiah(report.cancelled.value) }}</p>
            <div v-for="s in report.cancelled.stages" :key="s.stage" class="row">
                <span>{{ s.label }} · {{ s.qty }} porsi</span><span>{{ rupiah(s.value) }}</span>
            </div>
        </section>

        <section class="card">
            <p class="flabel">Waktu layanan (median · terlama)</p>
            <div class="row">
                <span>Sampai dikonfirmasi pelayan</span
                ><span>{{ minutes(report.times.decide.median) }} · {{ minutes(report.times.decide.max) }}</span>
            </div>
            <div class="row">
                <span>Sampai keluar dari dapur/bar</span><span>{{ minutes(report.times.out.median) }} · {{ minutes(report.times.out.max) }}</span>
            </div>
            <div class="row">
                <span>Sampai diantar ke meja</span><span>{{ minutes(report.times.served.median) }} · {{ minutes(report.times.served.max) }}</span>
            </div>
        </section>

        <section v-if="report.printer" class="card">
            <p class="flabel">Tiket printer dapur/bar</p>
            <div class="row">
                <span>Tiket dicetak</span><span>{{ report.printer.tickets }}</span>
            </div>
            <div class="row" :class="{ bad: report.printer.late }">
                <span>Tercetak terlambat (lebih dari 45 detik)</span><span>{{ report.printer.late }}</span>
            </div>
            <div class="row" :class="{ bad: report.printer.unprinted }">
                <span>Belum tercetak</span><span>{{ report.printer.unprinted }}</span>
            </div>
            <div class="row">
                <span>Cetak ulang</span><span>{{ report.printer.reprints }}</span>
            </div>
        </section>

        <section v-if="report.warnings.length" class="card warn">
            <p class="flabel">{{ report.open ? 'Masih terbuka sekarang' : 'Masih terbuka saat shift ditutup' }}</p>
            <div v-for="w in report.warnings" :key="w.key" class="warning">
                <b>{{ w.label }} ({{ w.count }})</b>
                <ul>
                    <li v-for="(i, n) in w.items" :key="n">{{ i }}</li>
                </ul>
            </div>
        </section>
    </div>
</template>

<style scoped>
.report {
    display: grid;
    gap: 10px;
}
.big {
    font-size: 24px;
    font-weight: 800;
    margin: 2px 0;
}
.row {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 7px 0;
    border-top: 1px solid var(--line);
    font-size: 14.5px;
}
.row span:last-child,
.row b:last-child {
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.counter {
    margin-top: 10px;
}
.counter .head {
    border-top: 0;
}
.bad,
.row.bad {
    color: var(--bad);
}
.warn {
    border-color: var(--bad);
}
.warning {
    padding: 8px 0;
    border-top: 1px solid var(--line);
}
.warning:first-of-type {
    border-top: 0;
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
</style>
