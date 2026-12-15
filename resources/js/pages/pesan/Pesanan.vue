<script setup lang="ts">
import { useLiveScreen } from '@/composables/useLiveScreen';
import CustomerLayout from '@/layouts/CustomerLayout.vue';
import { cartFromOrder, rememberOrder, rupiah, saveCart, settleCart } from '@/lib/guestCart';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

type Cancelled = { qty: number; by: 'dapur' | 'kasir'; reason: string | null };
type Line = {
    item_id: number;
    option_ids: number[];
    name: string;
    qty: number;
    ordered_qty: number | null;
    options: string[];
    note: string | null;
    subtotal: number;
    ready: boolean;
    served: boolean;
    cancelled: Cancelled[];
};

const props = defineProps<{
    outlet: { name: string; brand: string | null; theme: string; tax_included: boolean };
    table: string;
    code: string;
    order: {
        client_ref: string;
        status: string;
        reason: string | null;
        can_cancel: boolean;
        can_edit: boolean;
        revision: number;
        placed_at: string;
        item_count: number;
        total: number;
        lines: Line[];
    };
    errors?: Record<string, string>;
}>();

const obonk = computed(() => props.outlet.theme === 'obonk');
const waiting = computed(() => props.order.status === 'waiting');
const rejected = computed(() => props.order.status === 'rejected');
const cancelled = computed(() => props.order.status === 'cancelled');
// Dishes still coming: not every portion cancelled.
const active = computed(() => props.order.lines.filter((l) => l.qty > 0));
const cancelledQty = (l: Line) => l.cancelled.reduce((n, c) => n + c.qty, 0);
const confirmedQty = (l: Line) => l.qty + cancelledQty(l);

// The guest cancels the whole order while it waits for the service station.
const cancelling = ref(false);
const cancelOrder = () => {
    if (!confirm('Batalkan pesanan ini? Pesanan belum dimasak, jadi bisa dibatalkan sekarang.')) return;
    cancelling.value = true;
    router.post(route('guest.order.cancel', [props.code, props.order.client_ref]), {}, { onFinish: () => (cancelling.value = false) });
};
// Changing the order while it waits: it goes back in the cart on the menu page, and is sent again from there.
const editOrder = () => {
    saveCart(props.code, cartFromOrder(props.order.client_ref, props.order.revision, props.order.lines));
    router.visit(route('guest.menu', props.code));
};
const out = computed(() => active.value.filter((l) => l.ready).length);
const served = computed(() => active.value.filter((l) => l.served).length);

// The service station confirms the order with the guest; this page follows it without a reload. A missed check (weak
// signal, too many checks) is tried again on the next one, without an error window; after a while the guest is told.
const { stale, since, stop } = useLiveScreen(5000, ['order']);
// A refused order will not change any more.
watch([rejected, cancelled], ([r, c]) => (r || c) && stop(), { immediate: true });

onMounted(() => {
    settleCart(props.code, props.order.client_ref);
    rememberOrder(props.code, props.order.client_ref);
});
</script>

<template>
    <Head title="Pesanan Anda" />
    <CustomerLayout :title="outlet.name" :subtitle="table" :theme="outlet.theme">
        <section class="cover">
            <img v-if="obonk" src="/brand/obonk/emblem-emas.png" alt="" class="emblem" />
            <p class="tagline">Pesanan<br />{{ waiting ? 'terkirim' : cancelled ? 'dibatalkan' : rejected ? 'tidak diproses' : 'diterima' }}</p>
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
                <template v-else-if="cancelled">
                    <span class="dot bad" aria-hidden="true" />
                    <div>
                        <p class="status-title">Pesanan dibatalkan</p>
                        <p class="status-text">Anda membatalkan pesanan ini sebelum dimasak. Silakan pesan lagi bila perlu.</p>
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
                        <p class="status-title">
                            {{
                                !active.length
                                    ? 'Semua menu dibatalkan'
                                    : served === active.length
                                      ? 'Semua pesanan sudah diantar'
                                      : out === active.length
                                        ? 'Semua pesanan sudah keluar'
                                        : 'Pesanan dikonfirmasi'
                            }}
                        </p>
                        <p class="status-text">
                            <template v-if="!active.length">Dapur tidak bisa membuat pesanan ini. Silakan hubungi pelayan.</template>
                            <template v-else-if="served === active.length">Selamat menikmati.</template>
                            <template v-else-if="out === active.length">Pelayan sedang mengantar ke meja Anda.</template>
                            <template v-else-if="out">{{ out }} dari {{ active.length }} menu sudah keluar, sisanya sedang disiapkan.</template>
                            <template v-else>Pesanan Anda sedang disiapkan. Selamat menikmati.</template>
                        </p>
                    </div>
                </template>
            </div>

            <p v-if="stale" class="stale" role="status">
                Status belum diperbarui sejak {{ since }}. Cek sinyal internet; halaman ini diperbarui sendiri.
            </p>
            <p v-if="errors?.order" class="error" role="alert">{{ errors.order }}</p>
            <button v-if="order.can_edit" type="button" class="edit" @click="editOrder">Ubah pesanan</button>
            <button v-if="order.can_cancel" type="button" class="cancel" :disabled="cancelling" @click="cancelOrder">Batalkan pesanan</button>
            <p v-else-if="order.status === 'confirmed' && active.length" class="hint">
                Pesanan sudah masuk dapur. Untuk membatalkan, panggil pelayan.
            </p>

            <section class="receipt">
                <h2>Pesanan Anda</h2>
                <ul>
                    <li v-for="(l, i) in order.lines" :key="i" :class="{ gone: l.qty === 0 }">
                        <span class="qty">{{ l.qty }}×</span>
                        <div class="what">
                            <strong>{{ l.name }}</strong>
                            <small v-if="l.options.length">{{ l.options.join(' · ') }}</small>
                            <small v-if="l.note" class="note">“{{ l.note }}”</small>
                            <small v-if="l.ordered_qty && l.ordered_qty > confirmedQty(l)" class="note">
                                Dipesan {{ l.ordered_qty }}, dikonfirmasi {{ confirmedQty(l) }}
                            </small>
                            <small v-for="(c, n) in l.cancelled" :key="n" class="note cancelled">
                                {{ c.qty }} dibatalkan {{ c.by }}<template v-if="c.reason">: {{ c.reason }}</template>
                            </small>
                        </div>
                        <span class="price">
                            {{ rupiah(l.subtotal) }}
                            <small v-if="l.served" class="ready">Sudah diantar</small>
                            <small v-else-if="l.ready" class="ready">Sedang diantar</small>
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
.stale {
    margin-top: 10px;
    padding: 8px 12px;
    border-radius: 10px;
    background: #fef3c7;
    color: #92400e;
    font-size: 13px;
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
.gone .what strong,
.gone .qty {
    text-decoration: line-through;
    opacity: 0.6;
}
.cancelled {
    color: #b3261e !important;
}
.error {
    margin-top: 12px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #fde8e6;
    color: #b42318;
    font-size: 14px;
    font-weight: 600;
}
.cancel {
    width: 100%;
    margin-top: 12px;
    padding: 12px;
    border: 1.5px solid #b3261e;
    border-radius: 12px;
    background: var(--surface);
    color: #b3261e;
    font-weight: 700;
}
.edit {
    width: 100%;
    margin-top: 12px;
    padding: 12px;
    border: 1.5px solid currentColor;
    border-radius: 12px;
    background: var(--surface);
    color: var(--page-fg);
    font-weight: 700;
}
.cancel:disabled {
    opacity: 0.6;
}
.hint {
    margin-top: 12px;
    font-size: 13px;
    color: var(--page-muted);
    text-align: center;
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
