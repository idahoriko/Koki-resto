<script setup lang="ts">
import CustomerLayout from '@/layouts/CustomerLayout.vue';
import { newClientRef } from '@/lib/clientRef';
import {
    addToCart,
    cartCount,
    cartTotal,
    loadCart,
    MAX_QTY,
    missingChoices,
    ribu,
    rupiah,
    saveCart,
    sentOrders,
    setQty,
    stopEditing,
    unitPrice,
    type Cart,
    type MenuDish,
    type MenuOption,
} from '@/lib/guestCart';
import { positionMessage, readPosition, type Reading } from '@/lib/position';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps<{
    outlet: { name: string; brand: string | null; theme: string; tax_included: boolean };
    table: string;
    code: string;
    ordering: boolean;
    nearby: boolean;
    /** An ojol QR ("GoFood"): staff enter the platform's order with its number, at the platform's prices. */
    channel: string | null;
    categories: {
        id: number;
        name: string;
        // The printed e-menu's layout: a featured dish's photo with its name on a ribbon, a story box, a small photo.
        feature: { photo: string; title: string | null; subtitle: string | null; dish_id: number | null } | null;
        story: { title: string | null; text: string } | null;
        side: { photo: string; caption: string | null; dish_id: number | null } | null;
        items: MenuDish[];
    }[];
}>();

const obonk = computed(() => props.outlet.theme === 'obonk');
const dishes = computed(() => props.categories.flatMap((c) => c.items));
// A photo whose label names a dish opens that dish.
const dishById = (id: number | null) => (id ? (dishes.value.find((d) => d.id === id) ?? null) : null);
const openPhoto = (id: number | null) => {
    const d = dishById(id);
    if (d) open(d);
};

// Cart, kept on the phone for this table.
const cart = ref<Cart>({ client_ref: null, lines: [], saved_at: Date.now() });
const lastOrder = ref<string | null>(null);
const count = computed(() => cartCount(cart.value));
const total = computed(() => cartTotal(cart.value));
const inCart = (id: number) => cart.value.lines.filter((l) => l.item_id === id).reduce((sum, l) => sum + l.qty, 0);
watch(cart, (c) => saveCart(props.code, c), { deep: true });

// A short confirmation above the cart bar.
const toast = ref<string | null>(null);
let toastTimer: ReturnType<typeof setTimeout> | undefined;
const say = (text: string) => {
    toast.value = text;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (toast.value = null), 1800);
};

// One dish: choices, note, portions.
const dish = ref<MenuDish | null>(null);
const picked = ref<number[]>([]);
const note = ref('');
const qty = ref(1);
const tried = ref(false);
const missing = computed(() => (dish.value ? missingChoices(dish.value, picked.value) : []));

const open = (d: MenuDish) => {
    dish.value = d;
    picked.value = d.options.filter((o) => !o.multiple && o.values.length === 1).map((o) => o.values[0].id);
    note.value = '';
    qty.value = 1;
    tried.value = false;
};
const toggle = (o: MenuOption, id: number) => {
    if (!props.ordering) return;
    const ids = o.values.map((v) => v.id);
    if (o.multiple) picked.value = picked.value.includes(id) ? picked.value.filter((x) => x !== id) : [...picked.value, id];
    else picked.value = [...picked.value.filter((x) => !ids.includes(x)), id];
};
const add = () => {
    tried.value = true;
    if (!dish.value || missing.value.length) return;
    cart.value = addToCart(cart.value, dish.value, picked.value, note.value, qty.value);
    say(`${dish.value.name} masuk pesanan`);
    dish.value = null;
};
const quickAdd = (d: MenuDish) => {
    if (d.sold_out) return;
    if (d.options.length) return open(d);
    cart.value = addToCart(cart.value, d, [], '', 1);
    say(`${d.name} masuk pesanan`);
};

// Who orders: name and phone are required (the outlet's guest list); promotions only with the guest's yes.
// Remembered on this phone for the next order.
const GUEST_KEY = 'koki_guest';
const guest = ref<{ name: string; phone: string; consent: boolean }>({ name: '', phone: '', consent: false });
try {
    guest.value = { ...guest.value, ...JSON.parse(localStorage.getItem(GUEST_KEY) ?? '{}') };
} catch {
    /* nothing remembered */
}
const guestErrors = ref<Record<string, string>>({});
// Ojol: the platform's order number (or the driver's name) instead of the guest's own data; not remembered.
const ojolRef = ref('');
const phoneOk = (p: string) => /^(\+?62|0)?8\d{7,12}$/.test(p.replace(/[\s-]/g, ''));

// Sending the cart. The server prices it again from the menu.
const showCart = ref(false);
const sending = ref(false);
const error = ref<string | null>(null);
const locating = ref(false);
// Changing an order already sent (it still waits for the service station): the whole cart replaces it.
const editing = computed(() => cart.value.editing ?? null);
const leaveEdit = () => {
    cart.value = stopEditing(props.code);
    showCart.value = false;
};
const saveEdit = () => {
    const target = editing.value!;
    const offInvalid = router.on('invalid', (e) => {
        e.preventDefault();
        error.value =
            e.detail.response.status === 429 ? 'Terlalu sering mengirim. Tunggu sebentar, lalu kirim lagi.' : 'Perubahan belum terkirim. Coba lagi.';
    });
    const offException = router.on('exception', (e) => {
        e.preventDefault();
        error.value = 'Sinyal terputus, perubahan belum terkirim. Coba lagi.';
    });
    router.put(
        route('guest.order.update', [props.code, target.ref]),
        {
            revision: target.revision,
            lines: cart.value.lines.map((l) => ({ item_id: l.item_id, qty: l.qty, option_ids: l.option_ids, note: l.note || null })),
        },
        {
            preserveScroll: (page) => Object.keys(page.props.errors ?? {}).length > 0,
            onStart: () => (sending.value = true),
            onError: (errors) => (error.value = errors.order ?? Object.values(errors)[0] ?? 'Perubahan belum terkirim. Coba lagi.'),
            onFinish: () => {
                sending.value = false;
                offInvalid();
                offException();
            },
        },
    );
};

const send = async () => {
    if (!cart.value.lines.length || sending.value || locating.value) return;
    error.value = null;
    if (editing.value) return saveEdit();
    guestErrors.value = {};
    if (props.channel) {
        if (ojolRef.value.trim().length < 2) guestErrors.value.name = `Isi nomor pesanan ${props.channel}.`;
    } else {
        if (guest.value.name.trim().length < 2) guestErrors.value.name = 'Isi nama Anda.';
        if (!phoneOk(guest.value.phone)) guestErrors.value.phone = 'Isi nomor HP yang aktif, mis. 0812 3456 7890.';
    }
    if (Object.keys(guestErrors.value).length) return;
    try {
        if (!props.channel) localStorage.setItem(GUEST_KEY, JSON.stringify(guest.value));
    } catch {
        /* private browsing */
    }

    // The outlet takes orders only from phones nearby: read this one's location first.
    let location: Reading | null = null;
    if (props.nearby && !props.channel) {
        locating.value = true;
        try {
            location = await readPosition();
        } catch (problem) {
            error.value = positionMessage(problem);
            return;
        } finally {
            locating.value = false;
        }
    }

    if (!cart.value.client_ref) cart.value = { ...cart.value, client_ref: newClientRef() };
    saveCart(props.code, cart.value);

    // Answers that are not a page (too many tries, no signal) must not open Inertia's error window.
    const offInvalid = router.on('invalid', (e) => {
        e.preventDefault();
        error.value =
            e.detail.response.status === 429
                ? 'Terlalu sering mengirim. Tunggu sebentar, lalu kirim lagi.'
                : 'Pesanan belum terkirim. Coba kirim lagi.';
    });
    const offException = router.on('exception', (e) => {
        e.preventDefault();
        error.value = 'Sinyal terputus, pesanan belum terkirim. Coba kirim lagi.';
    });
    router.post(
        route('guest.order.store', props.code),
        {
            client_ref: cart.value.client_ref,
            guest: props.channel
                ? { name: ojolRef.value.trim() }
                : { name: guest.value.name.trim(), phone: guest.value.phone, consent: guest.value.consent },
            lines: cart.value.lines.map((l) => ({ item_id: l.item_id, qty: l.qty, option_ids: l.option_ids, note: l.note || null })),
            location,
        },
        {
            // Stay put on a refusal; the order page itself opens at the top.
            preserveScroll: (page) => Object.keys(page.props.errors ?? {}).length > 0,
            onStart: () => (sending.value = true),
            onError: (errors) => {
                guestErrors.value = { name: errors['guest.name'], phone: errors['guest.phone'] ?? errors.guest };
                error.value = errors.order ?? errors.location ?? Object.values(errors)[0] ?? 'Pesanan belum terkirim. Coba kirim lagi.';
            },
            onFinish: () => {
                sending.value = false;
                offInvalid();
                offException();
            },
        },
    );
};

// No scrolling the menu behind an open sheet.
watch([dish, showCart], ([d, c]) => (document.body.style.overflow = d || c ? 'hidden' : ''));

// Category chips follow the scroll.
const active = ref<number | null>(props.categories[0]?.id ?? null);
const chips = ref<HTMLElement | null>(null);
let observer: IntersectionObserver | undefined;
const jump = (id: number) => {
    active.value = id;
    document.getElementById(`kategori-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
};
watch(active, async (id) => {
    await nextTick();
    chips.value?.querySelector<HTMLElement>(`[data-cat="${id}"]`)?.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'smooth' });
});

onMounted(() => {
    cart.value = loadCart(props.code, dishes.value);
    lastOrder.value = sentOrders(props.code)[0]?.ref ?? null;
    if ('IntersectionObserver' in window) {
        observer = new IntersectionObserver(
            (entries) => {
                const seen = entries.filter((e) => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)[0];
                if (seen) active.value = Number((seen.target as HTMLElement).dataset.cat);
            },
            { rootMargin: '-120px 0px -65% 0px' },
        );
        document.querySelectorAll('section[data-cat]').forEach((s) => observer!.observe(s));
    }
});
onBeforeUnmount(() => {
    observer?.disconnect();
    document.body.style.overflow = '';
});

const optionSummary = (d: MenuDish) => d.options.map((o) => o.name).join(' · ');
</script>

<template>
    <Head :title="`Menu ${outlet.name}`" />
    <CustomerLayout :title="outlet.name" :subtitle="table" :theme="outlet.theme">
        <section class="cover">
            <template v-if="obonk">
                <img src="/brand/obonk/emblem-emas.png" alt="" class="emblem" />
                <p class="tagline">Steak bakar<br />beneran</p>
            </template>
            <p v-else class="tagline">{{ outlet.name }}</p>
            <p class="where">{{ outlet.name }} · {{ table }}</p>
        </section>

        <Link v-if="lastOrder" :href="route('guest.order', [code, lastOrder])" class="last-order">
            <span>Pesanan Anda sudah terkirim</span>
            <strong>Lihat status →</strong>
        </Link>

        <nav v-if="categories.length > 1" ref="chips" class="chips" aria-label="Kategori">
            <button
                v-for="c in categories"
                :key="c.id"
                type="button"
                class="chip"
                :data-cat="c.id"
                :class="{ on: active === c.id }"
                :aria-current="active === c.id ? 'true' : undefined"
                @click="jump(c.id)"
            >
                {{ c.name }}
            </button>
        </nav>

        <section
            v-for="(c, n) in categories"
            :id="`kategori-${c.id}`"
            :key="c.id"
            :data-cat="c.id"
            class="cat"
            :class="n % 2 === 0 ? 'on-band' : 'on-paper'"
        >
            <div class="wrap">
                <component
                    :is="dishById(c.feature.dish_id) ? 'button' : 'figure'"
                    v-if="c.feature"
                    :type="dishById(c.feature.dish_id) ? 'button' : undefined"
                    class="feature"
                    :aria-label="dishById(c.feature.dish_id) ? `Lihat ${c.feature.title}` : undefined"
                    @click="openPhoto(c.feature.dish_id)"
                >
                    <img :src="c.feature.photo" :alt="c.feature.title ?? c.name" :loading="n < 2 ? 'eager' : 'lazy'" decoding="async" />
                    <span v-if="c.feature.title" class="ribbon">
                        <strong>{{ c.feature.title }}</strong>
                        <small v-if="c.feature.subtitle">{{ c.feature.subtitle }}</small>
                    </span>
                </component>
                <div v-if="c.story" class="story" :class="{ joined: c.feature }">
                    <span v-if="c.story.title" class="story-tag">
                        <img v-if="obonk" src="/brand/obonk/emblem-emas.png" alt="" />
                        {{ c.story.title }}
                    </span>
                    <p>{{ c.story.text }}</p>
                </div>
                <h2 class="cat-title">{{ c.name }}</h2>
                <ul class="dishes">
                    <li v-for="d in c.items" :key="d.id" class="dish" :class="{ out: d.sold_out }">
                        <button type="button" class="dish-info" @click="open(d)">
                            <span class="dish-name">{{ d.name }}</span>
                            <span v-if="d.description" class="dish-desc">{{ d.description }}</span>
                            <span v-if="d.options.length" class="dish-opts">Pilih {{ optionSummary(d) }}</span>
                        </button>
                        <div class="dish-side">
                            <span class="dish-price">{{ ribu(d.price) }}</span>
                            <span v-if="d.sold_out" class="sold-out">Habis</span>
                            <button
                                v-else-if="ordering"
                                type="button"
                                class="add"
                                :class="{ has: inCart(d.id) }"
                                :aria-label="inCart(d.id) ? `${d.name}, ${inCart(d.id)} di pesanan. Tambah lagi` : `Tambah ${d.name}`"
                                @click="quickAdd(d)"
                            >
                                {{ inCart(d.id) || '+' }}
                            </button>
                        </div>
                    </li>
                </ul>
                <component
                    :is="dishById(c.side.dish_id) ? 'button' : 'figure'"
                    v-if="c.side"
                    :type="dishById(c.side.dish_id) ? 'button' : undefined"
                    class="side"
                    :aria-label="dishById(c.side.dish_id) ? `Lihat ${c.side.caption}` : undefined"
                    @click="openPhoto(c.side.dish_id)"
                >
                    <img :src="c.side.photo" :alt="c.side.caption ?? ''" loading="lazy" decoding="async" />
                    <span v-if="c.side.caption" class="caption">{{ c.side.caption }}</span>
                </component>
            </div>
        </section>

        <div class="wrap closing">
            <p v-if="!categories.length" class="empty">Menu belum tersedia. Silakan minta bantuan pelayan.</p>
            <p v-else class="fine">*Harga dalam ribu rupiah, {{ outlet.tax_included ? 'sudah' : 'belum' }} termasuk pajak.</p>
            <img v-if="obonk" src="/brand/obonk/logo-merah.png" alt="Obonk Steak & Ribs" class="sign" />
        </div>

        <div v-if="ordering && count" class="bar-space" />
        <div v-if="toast" class="toast" role="status">{{ toast }}</div>
        <div v-if="ordering && editing" class="editing-bar" role="status">
            <span>Mengubah pesanan yang sudah dikirim. Tambah atau kurangi menu, lalu simpan.</span>
            <button type="button" @click="leaveEdit">Batal ubah</button>
        </div>
        <button v-if="ordering && (count || editing)" type="button" class="cart-bar" @click="showCart = true">
            <span class="count">{{ count }}</span>
            <span class="label">{{ editing ? 'Simpan perubahan' : 'Lihat pesanan' }}</span>
            <strong>{{ rupiah(total) }}</strong>
        </button>

        <template v-if="!ordering" #foot>Untuk memesan, panggil pelayan. Tunjukkan menu ini bila perlu.</template>

        <!-- One dish -->
        <div v-if="dish" class="sheet-back" @click.self="dish = null">
            <div class="sheet" role="dialog" aria-modal="true" :aria-label="dish.name">
                <button type="button" class="close" aria-label="Tutup" @click="dish = null">×</button>
                <p class="sheet-title">{{ dish.name }}</p>
                <p class="sheet-price">{{ rupiah(dish.price) }}</p>
                <p v-if="dish.description" class="sheet-desc">{{ dish.description }}</p>

                <div v-for="o in dish.options" :key="o.name" class="opt">
                    <p class="opt-name">
                        {{ o.name }}
                        <small>{{ o.multiple ? 'boleh lebih dari satu' : 'pilih satu' }}</small>
                    </p>
                    <div class="choices" :role="o.multiple ? 'group' : 'radiogroup'" :aria-label="o.name">
                        <button
                            v-for="v in o.values"
                            :key="v.id"
                            type="button"
                            class="choice"
                            :class="{ on: picked.includes(v.id) }"
                            :role="o.multiple ? 'checkbox' : 'radio'"
                            :aria-checked="picked.includes(v.id)"
                            :disabled="!ordering"
                            @click="toggle(o, v.id)"
                        >
                            {{ v.name }}
                            <small v-if="v.extra">+{{ rupiah(v.extra) }}</small>
                        </button>
                    </div>
                    <p v-if="tried && missing.includes(o.name)" class="need">Pilih {{ o.name.toLowerCase() }} dulu.</p>
                </div>

                <p v-if="dish.sold_out" class="need">Menu ini sedang habis hari ini.</p>
                <template v-if="ordering && !dish.sold_out">
                    <label class="note-field">
                        <!-- A dish with quick notes (a group guests may tick several of) still takes a note of the guest's own. -->
                        <span v-if="dish.options.some((o) => o.multiple)">Catatan lain <small>(boleh kosong)</small></span>
                        <span v-else>Catatan untuk dapur <small>(boleh kosong)</small></span>
                        <textarea v-model="note" maxlength="200" rows="2" placeholder="Mis. saus dipisah, tanpa jagung" />
                    </label>
                    <div class="sheet-actions">
                        <div class="stepper" role="group" aria-label="Jumlah porsi">
                            <button type="button" aria-label="Kurangi" :disabled="qty <= 1" @click="qty--">−</button>
                            <span aria-live="polite">{{ qty }}</span>
                            <button type="button" aria-label="Tambah" :disabled="qty >= MAX_QTY" @click="qty++">+</button>
                        </div>
                        <button type="button" class="cta" @click="add">Tambah · {{ rupiah(unitPrice(dish, picked) * qty) }}</button>
                    </div>
                </template>
                <button v-else type="button" class="cta wide" @click="dish = null">Tutup</button>
            </div>
        </div>

        <!-- The cart -->
        <div v-if="showCart" class="sheet-back" @click.self="showCart = false">
            <div class="sheet" role="dialog" aria-modal="true" aria-label="Pesanan Anda">
                <button type="button" class="close" aria-label="Tutup" @click="showCart = false">×</button>
                <p class="sheet-title">{{ editing ? 'Ubah pesanan' : 'Pesanan' }} {{ table }}</p>
                <ul class="lines">
                    <li v-for="l in cart.lines" :key="l.key">
                        <div class="line-main">
                            <strong>{{ l.name }}</strong>
                            <small v-if="l.option_names.length">{{ l.option_names.join(' · ') }}</small>
                            <small v-if="l.note" class="line-note">“{{ l.note }}”</small>
                        </div>
                        <div class="line-side">
                            <span class="line-price">{{ rupiah(l.unit * l.qty) }}</span>
                            <div class="stepper small" role="group" :aria-label="`Jumlah ${l.name}`">
                                <button
                                    type="button"
                                    :aria-label="l.qty === 1 ? `Hapus ${l.name}` : 'Kurangi'"
                                    @click="cart = setQty(cart, l.key, l.qty - 1)"
                                >
                                    −
                                </button>
                                <span>{{ l.qty }}</span>
                                <button type="button" aria-label="Tambah" :disabled="l.qty >= MAX_QTY" @click="cart = setQty(cart, l.key, l.qty + 1)">
                                    +
                                </button>
                            </div>
                        </div>
                    </li>
                </ul>
                <p v-if="!cart.lines.length" class="sheet-desc">
                    {{
                        editing ? 'Semua menu dihapus. Bila tidak jadi memesan, pakai Batalkan pesanan di halaman pesanan.' : 'Pesanan masih kosong.'
                    }}
                </p>
                <div class="total">
                    <span>Total</span>
                    <strong>{{ rupiah(total) }}</strong>
                </div>
                <p v-if="channel" class="sheet-desc">
                    Pesanan {{ channel }} dengan harga {{ channel }}. Setelah dikirim, konfirmasi di service station lalu masuk dapur dan bar.
                </p>
                <div v-if="channel && cart.lines.length && !editing" class="guest-form">
                    <label class="field">
                        <span>Nomor pesanan {{ channel }}</span>
                        <input v-model="ojolRef" type="text" maxlength="60" :placeholder="`Nomor pesanan / nama di aplikasi ${channel}`" />
                        <small v-if="guestErrors.name" class="error">{{ guestErrors.name }}</small>
                    </label>
                </div>
                <p v-else-if="!channel" class="sheet-desc">
                    {{ outlet.tax_included ? 'Sudah' : 'Belum' }} termasuk pajak. Setelah dikirim, pelayan datang ke meja untuk mengonfirmasi pesanan
                    sebelum dimasak.
                    <template v-if="nearby && !editing"
                        >Saat mengirim, HP meminta izin lokasi untuk memastikan Anda berada di {{ outlet.name }}.</template
                    >
                </p>
                <div v-if="!channel && cart.lines.length && !editing" class="guest-form">
                    <p class="field-title">Data pemesan</p>
                    <label class="field">
                        <span>Nama</span>
                        <input v-model="guest.name" type="text" autocomplete="name" maxlength="60" placeholder="Nama Anda" />
                        <small v-if="guestErrors.name" class="error">{{ guestErrors.name }}</small>
                    </label>
                    <label class="field">
                        <span>Nomor HP (WhatsApp)</span>
                        <input v-model="guest.phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="0812 3456 7890" />
                        <small v-if="guestErrors.phone" class="error">{{ guestErrors.phone }}</small>
                    </label>
                    <label class="consent">
                        <input v-model="guest.consent" type="checkbox" />
                        <span>Saya mau menerima info promo {{ outlet.brand ?? outlet.name }} lewat WhatsApp.</span>
                    </label>
                    <small class="privacy"
                        >Nama dan nomor HP dipakai untuk pesanan ini dan disimpan sebagai data pelanggan {{ outlet.brand ?? outlet.name }}.</small
                    >
                </div>
                <p v-if="error && !guestErrors.name && !guestErrors.phone" class="error" role="alert">{{ error }}</p>
                <button type="button" class="cta wide" :disabled="sending || locating || !cart.lines.length" @click="send">
                    {{ locating ? 'Memeriksa lokasi…' : sending ? 'Mengirim…' : editing ? 'Simpan perubahan' : 'Kirim pesanan' }}
                </button>
                <button type="button" class="ghost" @click="showCart = false">Tambah menu lain</button>
                <button v-if="editing" type="button" class="ghost" @click="leaveEdit">Batal ubah, pesanan tetap seperti semula</button>
            </div>
        </div>
    </CustomerLayout>
</template>

<style scoped>
.wrap {
    width: 100%;
    max-width: 640px;
    margin: 0 auto;
    padding: 0 16px;
}

/* Cover: the printed menu's front page */
.cover {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 20px 16px 24px;
    background: var(--texture), var(--band-bg);
    color: var(--band-fg);
    text-align: center;
}
.emblem {
    width: 68px;
    height: auto;
    margin-bottom: 12px;
}
.tagline {
    font-family: var(--heading);
    font-size: 34px;
    font-weight: 800;
    line-height: 0.95;
    letter-spacing: 0.01em;
    text-transform: uppercase;
    color: var(--band-accent);
}
.where {
    margin-top: 12px;
    font-size: 13px;
    letter-spacing: 0.04em;
    color: var(--band-muted);
}

.last-order {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    max-width: 608px;
    margin: 12px auto 0;
    padding: 12px 16px;
    border-radius: 12px;
    background: var(--surface);
    border: 1px solid var(--line);
    font-size: 14px;
    width: calc(100% - 32px);
}
.last-order strong {
    color: var(--page-accent);
    white-space: nowrap;
}

/* Category chips */
.chips {
    position: sticky;
    top: 56px;
    z-index: 5;
    display: flex;
    gap: 8px;
    overflow-x: auto;
    /* Chips start where the menu column starts, also on a tablet */
    padding: 10px max(16px, calc((100% - 608px) / 2));
    background: var(--texture), var(--page-bg);
    border-bottom: 1px solid var(--line);
    scrollbar-width: none;
}
.chips::-webkit-scrollbar {
    display: none;
}
.chip {
    flex: none;
    padding: 7px 14px 5px;
    border: 1.5px solid var(--page-accent);
    border-radius: 999px;
    font-family: var(--heading);
    font-size: 13px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--page-accent);
}
.chip.on {
    background: var(--page-accent);
    color: var(--cta-fg);
}

/* A category: alternating red band and paper, like the printed spreads */
.cat {
    scroll-margin-top: 104px;
    padding: 28px 0 20px;
}
.on-band {
    background: var(--texture), var(--band-bg);
    color: var(--band-fg);
    --title: var(--band-accent);
    --name: var(--band-fg);
    --desc: var(--band-muted);
    --price: var(--band-fg);
    --rule: rgb(255 255 255 / 0.16);
    --add-bg: var(--band-accent);
    --add-fg: #2b1d1a;
    --story-bg: rgb(0 0 0 / 0.22);
    --story-fg: var(--band-fg);
}
.on-paper {
    color: var(--page-fg);
    --title: var(--page-accent);
    --name: var(--page-accent);
    --desc: var(--page-muted);
    --price: var(--page-accent);
    --rule: var(--line);
    --add-bg: var(--page-accent);
    --add-fg: var(--cta-fg);
    --story-bg: var(--band-bg);
    --story-fg: var(--band-fg);
}
/* The e-menu's photos: a featured dish with its name on a ribbon, a story box, a small captioned photo */
.feature {
    position: relative;
    display: block;
    width: 100%;
    margin: 0 0 18px;
    padding: 0;
    overflow: hidden;
    border-radius: 14px;
    background: rgb(0 0 0 / 0.12);
    text-align: left;
    cursor: default;
}
button.feature,
button.side {
    cursor: pointer;
}
.feature img {
    display: block;
    width: 100%;
    aspect-ratio: 16 / 10;
    object-fit: cover;
}
.ribbon {
    position: absolute;
    top: 14px;
    left: 0;
    max-width: 82%;
    padding: 7px 14px 5px 16px;
    background: var(--page-accent);
    color: #fff;
    box-shadow: 0 2px 10px rgb(0 0 0 / 0.25);
}
.ribbon strong {
    display: block;
    font-family: var(--heading);
    font-size: 20px;
    font-weight: 800;
    line-height: 1;
    letter-spacing: 0.01em;
    text-transform: uppercase;
}
.ribbon small {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    opacity: 0.92;
}
.story {
    margin: 0 0 20px;
    padding: 14px 16px;
    border-radius: 12px;
    background: var(--story-bg);
    color: var(--story-fg);
    font-size: 14px;
    line-height: 1.45;
}
.story.joined {
    position: relative;
    z-index: 1;
    margin: -34px 12px 20px;
}
.story-tag {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 8px;
    padding: 4px 10px 2px;
    border: 1px solid var(--band-accent);
    border-radius: 6px;
    font-family: var(--heading);
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: var(--band-accent);
}
.story-tag img {
    width: 14px;
    height: auto;
    margin-top: -2px;
}
.side {
    position: relative;
    display: block;
    width: 52%;
    max-width: 260px;
    margin: 18px 0 4px auto;
    padding: 0;
    overflow: hidden;
    border-radius: 12px;
    background: rgb(0 0 0 / 0.12);
    cursor: default;
}
.side img {
    display: block;
    width: 100%;
    aspect-ratio: 1;
    object-fit: cover;
}
.caption {
    position: absolute;
    left: 50%;
    bottom: 8px;
    transform: translateX(-50%);
    max-width: 90%;
    padding: 3px 10px 1px;
    border: 1px solid #fff;
    background: var(--page-accent);
    color: #fff;
    font-family: var(--heading);
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.cat-title {
    margin-bottom: 10px;
    font-family: var(--heading);
    font-size: 30px;
    font-weight: 800;
    line-height: 1;
    letter-spacing: 0.01em;
    text-transform: uppercase;
    color: var(--title);
}
.dish {
    display: flex;
    gap: 12px;
    padding: 14px 0;
    border-bottom: 1px solid var(--rule);
}
.dish:last-child {
    border-bottom: 0;
}
.dish-info {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
    gap: 3px;
    text-align: left;
}
.dish-name {
    font-family: var(--heading);
    font-size: 19px;
    font-weight: 800;
    line-height: 1.1;
    letter-spacing: 0.01em;
    text-transform: uppercase;
    color: var(--name);
}
.dish-desc {
    font-size: 13px;
    line-height: 1.4;
    color: var(--desc);
}
.dish-opts {
    font-size: 12px;
    font-style: italic;
    color: var(--desc);
}
.dish-side {
    display: flex;
    flex: none;
    align-items: flex-start;
    gap: 12px;
}
.dish-price {
    padding-top: 1px;
    font-family: var(--heading);
    font-size: 22px;
    font-weight: 800;
    line-height: 1;
    color: var(--price);
    font-variant-numeric: tabular-nums;
}
.add {
    display: grid;
    flex: none;
    place-items: center;
    width: 36px;
    height: 36px;
    margin-top: -8px;
    border-radius: 999px;
    background: var(--add-bg);
    color: var(--add-fg);
    font-family: var(--heading);
    font-size: 22px;
    font-weight: 700;
    line-height: 1;
    box-shadow: 0 1px 2px rgb(0 0 0 / 0.2);
}
.add.has {
    font-size: 16px;
    outline: 2px solid var(--name);
    outline-offset: 2px;
}

.dish.out .dish-info,
.dish.out .dish-price {
    opacity: 0.5;
}
.sold-out {
    flex: none;
    margin-top: -4px;
    padding: 5px 10px 3px;
    border-radius: 999px;
    background: var(--title);
    color: var(--on-title, #2b1d1a);
    font-family: var(--heading);
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.05em;
    text-transform: uppercase;
}
.on-paper .sold-out {
    color: #fff;
}
.closing {
    padding-top: 20px;
    padding-bottom: 28px;
    text-align: center;
}
.fine,
.empty {
    font-size: 12px;
    font-style: italic;
    color: var(--page-muted);
}
.sign {
    width: 150px;
    margin: 18px auto 0;
    opacity: 0.9;
}

/* Cart bar */
.bar-space {
    height: 88px;
}
.editing-bar {
    position: fixed;
    left: 50%;
    bottom: calc(84px + env(safe-area-inset-bottom));
    width: calc(100% - 24px);
    max-width: 616px;
    transform: translateX(-50%);
    z-index: 20;
    display: flex;
    gap: 10px;
    align-items: center;
    padding: 10px 12px;
    border-radius: 12px;
    background: var(--band-bg);
    color: var(--band-fg);
    font-size: 13px;
    box-shadow: 0 4px 14px rgb(0 0 0 / 0.2);
}
.editing-bar button {
    flex: none;
    padding: 6px 10px;
    border: 1px solid var(--band-muted);
    border-radius: 8px;
    background: transparent;
    color: inherit;
    font-weight: 700;
}
.cart-bar {
    position: fixed;
    left: 50%;
    bottom: calc(12px + env(safe-area-inset-bottom));
    z-index: 15;
    display: flex;
    align-items: center;
    gap: 12px;
    width: calc(100% - 24px);
    max-width: 616px;
    padding: 12px 16px;
    border-radius: 14px;
    background: #241917;
    color: #fff;
    transform: translateX(-50%);
    box-shadow: 0 8px 24px rgb(0 0 0 / 0.28);
}
.cart-bar .count {
    display: grid;
    place-items: center;
    min-width: 28px;
    height: 28px;
    padding: 0 6px;
    border-radius: 999px;
    background: var(--band-accent);
    color: #241917;
    font-weight: 700;
}
.cart-bar .label {
    flex: 1;
    text-align: left;
    font-family: var(--heading);
    font-weight: 700;
    letter-spacing: 0.03em;
    text-transform: uppercase;
}
.toast {
    position: fixed;
    left: 50%;
    bottom: calc(80px + env(safe-area-inset-bottom));
    z-index: 16;
    max-width: calc(100% - 32px);
    padding: 8px 14px;
    border-radius: 999px;
    background: rgb(36 25 23 / 0.92);
    color: #fff;
    font-size: 14px;
    transform: translateX(-50%);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* Sheets */
.guest-form {
    display: grid;
    gap: 10px;
    margin: 14px 0 6px;
}
.field-title {
    font-weight: 700;
    margin: 0;
}
.field {
    display: grid;
    gap: 4px;
}
.field span {
    font-size: 13px;
    opacity: 0.8;
}
.field input {
    border: 1px solid currentColor;
    border-radius: 10px;
    padding: 10px 12px;
    font-size: 16px;
    background: transparent;
    color: inherit;
}
.consent {
    display: flex;
    gap: 8px;
    align-items: flex-start;
    font-size: 14px;
}
.consent input {
    margin-top: 3px;
}
.privacy {
    font-size: 12px;
    opacity: 0.7;
}
.sheet-back {
    position: fixed;
    inset: 0;
    z-index: 30;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    background: rgb(20 10 8 / 0.55);
}
.sheet {
    position: relative;
    width: 100%;
    max-width: 640px;
    max-height: 90dvh;
    overflow-y: auto;
    padding: 22px 16px calc(16px + env(safe-area-inset-bottom));
    border-radius: 20px 20px 0 0;
    background: var(--texture), var(--page-bg);
    color: var(--page-fg);
}
.close {
    position: absolute;
    top: 10px;
    right: 12px;
    width: 36px;
    height: 36px;
    border-radius: 999px;
    font-size: 26px;
    line-height: 1;
    color: var(--page-muted);
}
.sheet-title {
    padding-right: 40px;
    font-family: var(--heading);
    font-size: 26px;
    font-weight: 800;
    line-height: 1.05;
    text-transform: uppercase;
    color: var(--page-accent);
}
.sheet-price {
    margin-top: 4px;
    font-family: var(--heading);
    font-size: 18px;
    font-weight: 700;
}
.sheet-desc {
    margin-top: 8px;
    font-size: 14px;
    color: var(--page-muted);
}
.opt {
    margin-top: 18px;
}
.opt-name {
    margin-bottom: 8px;
    font-family: var(--heading);
    font-size: 15px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}
.opt-name small {
    margin-left: 6px;
    font-family: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif;
    font-size: 12px;
    font-weight: 400;
    letter-spacing: 0;
    text-transform: none;
    color: var(--page-muted);
}
.choices {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.choice {
    padding: 9px 14px;
    border: 1.5px solid var(--line);
    border-radius: 999px;
    background: var(--surface);
    font-size: 14px;
    font-weight: 500;
}
.choice small {
    margin-left: 4px;
    color: var(--page-muted);
}
.choice.on {
    border-color: var(--page-accent);
    background: var(--page-accent);
    color: var(--cta-fg);
}
.choice.on small {
    color: inherit;
    opacity: 0.85;
}
.choice:disabled {
    cursor: default;
}
.need,
.error {
    margin-top: 6px;
    font-size: 13px;
    font-weight: 600;
    color: #b42318;
}
.error {
    margin-top: 12px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #fde8e6;
}
.note-field {
    display: grid;
    gap: 6px;
    margin-top: 18px;
    font-size: 14px;
    font-weight: 600;
}
.note-field small {
    font-weight: 400;
    color: var(--page-muted);
}
.note-field textarea {
    width: 100%;
    padding: 10px 12px;
    border: 1.5px solid var(--line);
    border-radius: 10px;
    background: var(--surface);
    font-size: 15px;
    font-weight: 400;
    resize: none;
}
.sheet-actions {
    display: flex;
    gap: 12px;
    margin-top: 20px;
}
.stepper {
    display: flex;
    flex: none;
    align-items: center;
    border: 1.5px solid var(--line);
    border-radius: 12px;
    background: var(--surface);
}
.stepper button {
    width: 44px;
    height: 48px;
    font-size: 22px;
    color: var(--page-accent);
}
.stepper button:disabled {
    opacity: 0.35;
}
.stepper span {
    min-width: 24px;
    text-align: center;
    font-weight: 700;
}
.stepper.small button {
    width: 34px;
    height: 34px;
    font-size: 18px;
}
.cta {
    flex: 1;
    min-height: 48px;
    padding: 12px 16px;
    border-radius: 12px;
    background: var(--cta-bg);
    color: var(--cta-fg);
    font-family: var(--heading);
    font-size: 16px;
    font-weight: 700;
    letter-spacing: 0.03em;
    text-transform: uppercase;
}
.cta:disabled {
    opacity: 0.6;
}
.cta.wide {
    width: 100%;
    margin-top: 16px;
}
.ghost {
    width: 100%;
    margin-top: 8px;
    padding: 12px;
    font-weight: 600;
    color: var(--page-accent);
}
.lines {
    margin-top: 12px;
}
.lines li {
    display: flex;
    gap: 12px;
    padding: 12px 0;
    border-bottom: 1px solid var(--line);
}
.line-main {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
    gap: 2px;
}
.line-main strong {
    font-family: var(--heading);
    font-size: 16px;
    font-weight: 700;
    text-transform: uppercase;
}
.line-main small {
    font-size: 13px;
    color: var(--page-muted);
}
.line-note {
    font-style: italic;
}
.line-side {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 6px;
}
.line-price {
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.total {
    display: flex;
    justify-content: space-between;
    margin-top: 14px;
    font-family: var(--heading);
    font-size: 20px;
    font-weight: 800;
    text-transform: uppercase;
}
</style>
