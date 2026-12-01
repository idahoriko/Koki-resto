<script setup lang="ts">
import CustomerLayout from '@/layouts/CustomerLayout.vue';
import { rememberOrder, rupiah, settleCart } from '@/lib/guestCart';
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';

type Line = { name: string; qty: number; ordered_qty: number | null; options: string[]; note: string | null; subtotal: number; ready: boolean };

const props = defineProps<{
    outlet: { name: string; brand: string | null; theme: string; tax_included: boolean };
    table: string;
    code: string;
    order: { client_ref: string; status: string; reason: string | null; placed_at: string; item_count: number; total: number; lines: Line[] };
}>();

const obonk = computed(() => props.outlet.theme === 'obonk');
const waiting = computed(() => props.order.status === 'waiting');
const rejected = computed(() => props.order.status === 'rejected');
const out = computed(() => props.order.lines.filter((l) => l.ready).length);

// The service station confirms the order with the guest; this page follows it without a reload.
const { stop } = usePoll(5000, { only: ['order'] }, { autoStart: true });
// A refused order will not change any more.
watch(rejected, (r) => r && stop(), { immediate: true });
// A missed check (weak signal, too many checks) is tried again on the next one, without an error window.
const offInvalid = router.on('invalid', (e) => e.preventDefault());
const offException = router.on('exception', (e) => e.preventDefault());

onMounted(() => {
    settleCart(props.code, props.order.client_ref);
    rememberOrder(props.code, props.order.client_ref);
});
onBeforeUnmount(() => {
    stop();
    offInvalid();
    offException();
});
</script>

<template>
    <Head title="Pesanan Anda" />
    <CustomerLayout :title="outlet.name" :subtitle="table" :theme="outlet.theme">
        <section class="cover">
            <img v-if="obonk" src="/brand/obonk/emblem-emas.png" alt="" class="emblem" />
            <p class="tagline">Pesanan<br />{{ waiting ? 'terkirim' : rejected ? 'tidak diproses' : 'diterima' }}</p>
            <p class="where">{{ outlet.name }} · {{ table }} · {{ order.placed_at }}</p>
        </section>

        <div class="wrap">
            <div class="status" role="status" aria-live="polite">
                <template v-if="waiting">
                    <span class="dot" aria-hidden="true" />
                    <div>
                        <p class="status-title">Menunggu konfirmasi pelayan</p>
                        <p class="status-text">Pelayan akan datang ke {{ table }} untuk memastikan pesanan Anda sebelum dimasak. Mohon ditunggu.</p>
                    </div>
                </template>
                <template v-else-if="rejected">
                    <span class="dot bad" aria-hidden="true" />
                    <div>
                        <p class="status-title">Pesanan tidak diproses</p>
                        <p class="status-text">
                            <template v-if="order.reason">Alasan: {{ order.reason }}. </template>Silakan hubungi pelayan bila ada yang perlu
                            ditanyakan.
                        </p>
                    </div>
                </template>
                <template v-else>
                    <span class="dot ok" aria-hidden="true" />
                    <div>
                        <p class="status-title">{{ out === order.lines.length ? 'Semua pesanan sudah keluar' : 'Pesanan dikonfirmasi' }}</p>
                        <p class="status-text">
                            <template v-if="out === order.lines.length">Selamat menikmati.</template>
                            <template v-else-if="out">{{ out }} dari {{ order.lines.length }} menu sudah keluar, sisanya sedang disiapkan.</template>
                            <template v-else>Pesanan Anda sedang disiapkan. Selamat menikmati.</template>
                        </p>
                    </div>
                </template>
            </div>

            <section class="receipt">
                <h2>Pesanan Anda</h2>
                <ul>
                    <li v-for="(l, i) in order.lines" :key="i">
                        <span class="qty">{{ l.qty }}×</span>
                        <div class="what">
                            <strong>{{ l.name }}</strong>
                            <small v-if="l.options.length">{{ l.options.join(' · ') }}</small>
                            <small v-if="l.note" class="note">“{{ l.note }}”</small>
                            <small v-if="l.ordered_qty && l.ordered_qty > l.qty" class="note"
                                >Dipesan {{ l.ordered_qty }}, dikonfirmasi {{ l.qty }}</small
                            >
                        </div>
                        <span class="price">
                            {{ rupiah(l.subtotal) }}
                            <small v-if="l.ready" class="ready">Sudah keluar</small>
                        </span>
                    </li>
                </ul>
                <div class="total">
                    <span>Total</span>
                    <strong>{{ rupiah(order.total) }}</strong>
                </div>
                <p class="fine">
                    {{ outlet.tax_included ? 'Sudah' : 'Belum' }} termasuk pajak. Pembayaran di kasir seperti biasa; tagihan akhir mengikuti kasir.
                </p>
            </section>

            <Link :href="route('guest.menu', code)" class="cta">Pesan menu lain</Link>
            <img v-if="obonk" src="/brand/obonk/logo-merah.png" alt="Obonk Steak & Ribs" class="sign" />
        </div>
    </CustomerLayout>
</template>

<style scoped>
.cover {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 24px 16px 28px;
    background: var(--texture), var(--band-bg);
    color: var(--band-fg);
    text-align: center;
}
.emblem {
    width: 72px;
    margin-bottom: 12px;
}
.tagline {
    font-family: var(--heading);
    font-size: 34px;
    font-weight: 800;
    line-height: 0.95;
    text-transform: uppercase;
    color: var(--band-accent);
}
.where {
    margin-top: 10px;
    font-size: 13px;
    color: var(--band-muted);
}
.wrap {
    max-width: 640px;
    margin: 0 auto;
    padding: 16px 16px 32px;
}
.status {
    display: flex;
    gap: 12px;
    padding: 16px;
    border-radius: 14px;
    background: var(--surface);
    border: 1px solid var(--line);
}
.dot {
    flex: none;
    width: 12px;
    height: 12px;
    margin-top: 6px;
    border-radius: 999px;
    background: var(--band-accent);
    box-shadow: 0 0 0 0 rgb(228 183 123 / 0.7);
    animation: pulse 1.6s infinite;
}
@keyframes pulse {
    to {
        box-shadow: 0 0 0 12px rgb(228 183 123 / 0);
    }
}
@media (prefers-reduced-motion: reduce) {
    .dot {
        animation: none;
    }
}
.dot.ok {
    background: #2c8a57;
    animation: none;
}
.dot.bad {
    background: #b3261e;
    animation: none;
}
.status-title {
    font-family: var(--heading);
    font-size: 18px;
    font-weight: 800;
    text-transform: uppercase;
    color: var(--page-accent);
}
.status-text {
    margin-top: 2px;
    font-size: 14px;
    color: var(--page-muted);
}
.receipt {
    margin-top: 16px;
    padding: 16px;
    border-radius: 14px;
    background: var(--surface);
    border: 1px solid var(--line);
}
.receipt h2 {
    font-family: var(--heading);
    font-size: 15px;
    font-weight: 700;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: var(--page-muted);
}
.receipt li {
    display: flex;
    gap: 10px;
    padding: 12px 0;
    border-bottom: 1px dashed var(--line);
}
.qty {
    font-weight: 700;
    color: var(--page-accent);
}
.what {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
}
.what strong {
    font-family: var(--heading);
    font-weight: 700;
    text-transform: uppercase;
}
.what small {
    font-size: 13px;
    color: var(--page-muted);
}
.note {
    font-style: italic;
}
.price {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.ready {
    margin-top: 2px;
    font-size: 12px;
    font-weight: 700;
    color: #2c8a57;
}
.total {
    display: flex;
    justify-content: space-between;
    padding-top: 12px;
    font-family: var(--heading);
    font-size: 20px;
    font-weight: 800;
    text-transform: uppercase;
}
.fine {
    margin-top: 6px;
    font-size: 12px;
    color: var(--page-muted);
}
.cta {
    display: block;
    margin-top: 16px;
    padding: 14px 16px;
    border-radius: 12px;
    background: var(--cta-bg);
    color: var(--cta-fg);
    font-family: var(--heading);
    font-size: 16px;
    font-weight: 700;
    letter-spacing: 0.03em;
    text-align: center;
    text-transform: uppercase;
}
.sign {
    width: 140px;
    margin: 24px auto 0;
    opacity: 0.9;
}
</style>
