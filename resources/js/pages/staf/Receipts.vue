<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    device: { name: string; kind: 'phone' | 'tablet' | 'station' | 'kitchen' | 'bar' | 'barista' | 'pastry' | 'cashier' | 'pass' | 'printer'; outlet: string };
    staff: { name: string };
    receipts: { id: number; supplier: string; origin: string; items: number; expected: string | null }[];
    syncedAt: string | null;
}>();
</script>

<template>
    <StaffLayout title="Terima barang" :outlet="device.outlet" :staff-name="staff.name" :back="route('staf.home')">
        <Head title="Terima barang" />

        <p class="flabel">Pilih kiriman yang datang</p>

        <div v-if="receipts.length" class="card list">
            <Link v-for="r in receipts" :key="r.id" :href="route('staf.receipts.show', r.id)" class="li">
                <div>
                    <b>{{ r.supplier }}</b>
                    <small>
                        <span class="mono">{{ r.origin }}</span> · {{ r.items }} barang<template v-if="r.expected"> · {{ r.expected }}</template>
                    </small>
                </div>
                <span aria-hidden="true" class="go">›</span>
            </Link>
        </div>
        <div v-else class="card empty">
            <b>Belum ada kiriman yang ditunggu.</b>
            <p class="hint">Kiriman muncul di sini setelah purchasing mengonfirmasi pesanan ke supplier.</p>
        </div>

        <p class="hint">
            Hanya kiriman untuk outlet ini yang muncul. Barang datang tanpa pesanan? Hubungi purchasing.
            <template v-if="syncedAt"> Daftar diperbarui pukul {{ syncedAt }}.</template>
        </p>
    </StaffLayout>
</template>

<style scoped>
.list {
    padding: 4px;
    display: grid;
}
.li {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 12px 10px;
    border-radius: 10px;
    border-top: 1px solid var(--line);
}
.li:first-child {
    border-top: 0;
}
.li:active {
    background: var(--bg);
}
.li b {
    display: block;
    font-size: 16px;
}
.li small {
    color: var(--muted);
    font-size: 13px;
}
.mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}
.go {
    font-size: 22px;
    color: var(--muted);
}
.empty {
    display: grid;
    gap: 4px;
}
</style>
