<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import QRCode from 'qrcode';
import { computed, onMounted, ref } from 'vue';

type Table = { id: number; label: string; floor_name: string; qr_url: string };

const props = defineProps<{
    outlet: { id: number; name: string; brand: string | null } | null;
    tables: Table[];
    // Back office's Meja & QR, or the manager's Kelola meja on a staff device.
    back: { href: string; label: string };
}>();

// QR images are drawn in the browser; the code never leaves the page.
const images = ref<Record<number, string>>({});
onMounted(async () => {
    for (const t of props.tables) {
        images.value[t.id] = await QRCode.toDataURL(t.qr_url, {
            margin: 1,
            width: 600,
            errorCorrectionLevel: 'M',
            color: { dark: '#1F1C1A', light: '#FFFFFF' },
        });
    }
});
const print = () => window.print();

// Six cards per A4 sheet (2 x 3): each sheet is its own block so the printer breaks the page between sheets.
const PER_SHEET = 6;
const sheets = computed(() => {
    const out: Table[][] = [];
    for (let i = 0; i < props.tables.length; i += PER_SHEET) out.push(props.tables.slice(i, i + PER_SHEET));
    return out;
});
</script>

<template>
    <Head :title="`QR meja ${outlet?.name ?? ''}`" />
    <div class="sheet-page">
        <div class="toolbar no-print">
            <Link :href="back.href">← {{ back.label }}</Link>
            <span>{{ tables.length }} QR · {{ outlet?.name }} · {{ sheets.length }} lembar A4 (6 per lembar)</span>
            <button type="button" class="print" @click="print">Cetak</button>
        </div>

        <p v-if="!tables.length" class="no-print empty">Belum ada meja aktif untuk dicetak.</p>

        <div v-for="(sheet, i) in sheets" :key="i" class="cards">
            <article v-for="t in sheet" :key="t.id" class="card">
                <p class="brand">{{ outlet?.brand ?? outlet?.name }}</p>
                <img v-if="images[t.id]" :src="images[t.id]" :alt="`QR ${t.label}`" class="qr" />
                <div v-else class="qr" />
                <p class="label">{{ t.label }}</p>
                <p class="hint">Scan untuk lihat menu</p>
                <p class="outlet">{{ outlet?.name }} · {{ t.floor_name }}</p>
            </article>
        </div>
    </div>
</template>

<style scoped>
.sheet-page {
    min-height: 100dvh;
    background: #f1eeeb;
    color: #1f1c1a;
    padding: 16px;
}
.toolbar {
    display: flex;
    align-items: center;
    gap: 16px;
    max-width: 190mm;
    margin: 0 auto 16px;
    font-size: 14px;
}
.toolbar span {
    flex: 1;
    color: #6c625b;
}
.print {
    background: #e04e1b;
    color: #fff;
    border-radius: 8px;
    padding: 8px 20px;
    font-weight: 600;
}
.empty {
    text-align: center;
    color: #6c625b;
}
.cards {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 5mm;
    max-width: 190mm;
    margin: 0 auto 5mm;
}
.card {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    background: #fff;
    border: 1px dashed #c9bfb7;
    border-radius: 6mm;
    padding: 4mm;
    text-align: center;
    break-inside: avoid;
}
.brand {
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #e04e1b;
}
.qr {
    display: block;
    width: 48mm;
    height: 48mm;
    margin: 2mm auto;
}
.label {
    font-size: 24px;
    font-weight: 800;
    line-height: 1.2;
}
.hint {
    font-size: 14px;
    line-height: 1.3;
}
.outlet {
    margin-top: 2mm;
    font-size: 11px;
    color: #6c625b;
}
@media (max-width: 640px) {
    .cards {
        grid-template-columns: 1fr;
    }
}
@media print {
    @page {
        size: A4;
        margin: 10mm;
    }
    .no-print {
        display: none;
    }
    .sheet-page {
        background: #fff;
        padding: 0;
    }
    /* A4 minus margins = 190 x 277 mm: three rows of 88 mm with two 5 mm gaps (274 mm, a little to spare). */
    .cards {
        grid-template-columns: repeat(2, 1fr);
        grid-template-rows: repeat(3, 88mm);
        margin: 0;
        break-after: page;
    }
    .cards:last-child {
        break-after: auto;
    }
    .card {
        height: 88mm;
        overflow: hidden;
    }
}
</style>
